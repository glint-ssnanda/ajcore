<?php
/**
 * "Find from mail": building policies (Owners & Ours tab) read from the insurance mailbox the Mail Pipeline already
 * stores and parses (aj_mail_items, pipeline "insurance"; parser AJCore_RA_Mail_Insurance). No mailbox or AI call here:
 * each email's facts already carry the Rentec property id, policy numbers, carrier and term.
 *
 * One proposal per building + policy number, built from all its emails (newest term wins). Staff see the list first
 * (apply=false) and then apply it: a new policy is created, or an existing one with that number gets its empty fields
 * and a newer term filled. Nothing is cancelled or deleted from mail.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_Mail {

	const PIPELINE = 'insurance';

	/** Parser categories that are about a building (renters, auto, workers comp, personal are not). '' = not decided. */
	const BUILDING_CATS = array( 'landlord', 'commercial', '' );

	/** Email kinds that show a policy exists (an application is not yet a policy; agency / promo mail says nothing). */
	const POLICY_KINDS = array( 'renewal', 'bill', 'past_due', 'cancel_notice', 'payment', 'reinstatement', 'policy_change', 'audit', 'policy_notice', 'underwriting' );

	/** Parser policy_type text -> our type key. */
	private static function type_of( $text ) {
		$t = strtolower( (string) $text );
		if ( false !== strpos( $t, 'homeowner' ) ) {
			return 'homeowners';
		}
		if ( false !== strpos( $t, 'condo' ) ) {
			return 'condo';
		}
		if ( false !== strpos( $t, 'commercial' ) ) {
			return 'property';
		}
		return 'landlord';
	}

	private static function table() {
		$db = AJCore_Insurance_Store::db();
		return $db->prefix . 'aj_mail_items';
	}

	/**
	 * @param bool $apply false = only list what would change.
	 * @return array|WP_Error { rows: [ property_key, property_label, grp, policy_no, carrier, policy_type, effective_date,
	 *   expiry_date, emails, last_at, last_subject, last_kind, action: create|update|same, policy_id ], unmatched, scanned, applied }
	 */
	public static function sweep( $apply = false ) {
		$db  = AJCore_Insurance_Store::db();
		$tbl = self::table();
		if ( ! $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) ) {
			return new WP_Error( 'ajcore_insurance_mail', 'The insurance mailbox has not been read yet (Pipeline → Insurance).', array( 'status' => 409 ) );
		}
		$s     = AJCore_Insurance_Store::settings();
		$props = array(); // Rentec id (building or unit) => building row
		foreach ( AJCore_Insurance_Store::parties()['properties'] as $p ) {
			foreach ( (array) ( $p['ids'] ?? array() ) as $rid ) {
				$props[ (string) $rid ] = $p;
			}
		}
		$items = (array) $db->get_results( $db->prepare( "SELECT id, subject, received_at, kind, ref_no, facts FROM `{$tbl}` WHERE pipeline = %s AND label NOT IN ('marketing', 'notice') AND facts IS NOT NULL AND facts <> '' ORDER BY received_at ASC", self::PIPELINE ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$found     = array();
		$unmatched = 0;
		foreach ( $items as $it ) {
			$f = json_decode( (string) $it['facts'], true );
			if ( ! is_array( $f ) || ! in_array( (string) ( $f['category'] ?? '' ), self::BUILDING_CATS, true ) || ! in_array( (string) $it['kind'], self::POLICY_KINDS, true ) ) {
				continue;
			}
			$nos = array_values( array_filter( (array) ( $f['policy_nos'] ?? array() ) ) );
			$no  = in_array( (string) $it['ref_no'], $nos, true ) ? (string) $it['ref_no'] : (string) ( $nos[0] ?? '' );
			if ( '' === $no ) {
				continue;
			}
			$prop = $props[ (string) ( $f['property_id'] ?? '' ) ] ?? null;
			if ( ! $prop ) {
				$unmatched++;
				continue;
			}
			$k = $prop['key'] . '|' . $no;
			if ( ! isset( $found[ $k ] ) ) {
				$ours        = in_array( (string) ( $prop['owner_key'] ?? '' ), $s['our_owners'], true );
				$found[ $k ] = array(
					'property_key'   => (string) $prop['key'],
					'property_label' => (string) $prop['label'],
					'owner_key'      => (string) ( $prop['owner_key'] ?? '' ),
					'grp'            => $ours ? 'ours' : 'owners',
					'policy_no'      => $no,
					'carrier'        => '',
					'policy_type'    => 'landlord',
					'effective_date' => '',
					'expiry_date'    => '',
					'emails'         => 0,
				);
			}
			$r = &$found[ $k ];
			$r['emails']++;
			$r['last_at']      = (string) $it['received_at'];
			$r['last_subject'] = (string) $it['subject'];
			$r['last_kind']    = (string) $it['kind'];
			if ( ! empty( $f['carrier'] ) ) {
				$r['carrier'] = (string) $f['carrier'];
			}
			if ( ! empty( $f['policy_type'] ) ) {
				$r['policy_type'] = self::type_of( $f['policy_type'] );
			}
			$term = (array) ( $f['term'] ?? array() );
			if ( 2 === count( $term ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $term[1] ) && (string) $term[1] > $r['expiry_date'] ) {
				$r['effective_date'] = (string) $term[0];
				$r['expiry_date']    = (string) $term[1];
			} elseif ( '' === $r['expiry_date'] && ! empty( $f['effective'] ) && (string) $f['effective'] > $r['effective_date'] ) {
				$r['effective_date'] = (string) $f['effective'];
			}
			unset( $r );
		}

		$applied = 0;
		$rows    = array();
		foreach ( $found as $r ) {
			$cur = $db->get_row( $db->prepare( 'SELECT * FROM `' . AJCore_Insurance_Store::t( 'policies' ) . '` WHERE deleted_at IS NULL AND policy_no = %s AND grp IN (\'ours\', \'owners\') ORDER BY id DESC LIMIT 1', $r['policy_no'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			$set = array();
			if ( $cur ) {
				foreach ( array( 'carrier', 'property_key', 'property_label', 'effective_date' ) as $c ) {
					if ( '' === (string) $cur[ $c ] && '' !== $r[ $c ] ) {
						$set[ $c ] = $r[ $c ];
					}
				}
				if ( '' !== $r['expiry_date'] && $r['expiry_date'] > (string) $cur['expiry_date'] ) { // a renewal: the newer term
					$set['effective_date'] = $r['effective_date'];
					$set['expiry_date']    = $r['expiry_date'];
				}
			}
			$r['action']    = $cur ? ( $set ? 'update' : 'same' ) : 'create';
			$r['policy_id'] = $cur ? (int) $cur['id'] : 0;
			$r['changes']   = array_keys( $set );
			if ( $apply && 'same' !== $r['action'] ) {
				$note = sprintf( 'From insurance mail: %d email(s), last %s "%s".', $r['emails'], substr( $r['last_at'], 0, 10 ), $r['last_subject'] );
				$in   = $cur ? $set : array(
					'grp'            => $r['grp'],
					'party_key'      => 'owners' === $r['grp'] ? $r['owner_key'] : '',
					'property_key'   => $r['property_key'],
					'property_label' => $r['property_label'],
					'policy_no'      => $r['policy_no'],
					'carrier'        => $r['carrier'],
					'policy_type'    => $r['policy_type'],
					'effective_date' => $r['effective_date'],
					'expiry_date'    => $r['expiry_date'],
					'notes'          => $note,
					'source'         => 'mail',
				);
				$out  = AJCore_Insurance_Store::save_policy( $in, $cur ? (int) $cur['id'] : 0 );
				if ( ! is_wp_error( $out ) ) {
					$applied++;
					$r['policy_id'] = (int) $out['id'];
				}
			}
			unset( $r['owner_key'] );
			$rows[] = $r;
		}
		usort( $rows, static function ( $a, $b ) {
			return strcmp( $a['property_label'], $b['property_label'] );
		} );
		return array(
			'rows'      => $rows,
			'unmatched' => $unmatched,
			'scanned'   => count( $items ),
			'applied'   => $applied,
		);
	}
}
