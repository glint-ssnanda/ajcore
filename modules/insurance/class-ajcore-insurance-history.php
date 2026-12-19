<?php
/**
 * One policy's history, always computed from what is stored: every email and file that names it, its terms with what each
 * cost and what was paid, payments with their receipt, and the older policies of the same property (also those only seen
 * in emails and never filed).
 *
 * Payments come from payment emails, from the Finance module's bank transactions (same insurer, exactly the amount of a
 * bill, around its due date) and from staff (kept in the policy's data column).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_History {

	private static function days( $a, $b ) {
		return abs( strtotime( $a . ' UTC' ) - strtotime( $b . ' UTC' ) ) / DAY_IN_SECONDS;
	}

	private static function plus( $date, $days ) {
		return gmdate( 'Y-m-d', strtotime( $date . ' UTC' ) + $days * DAY_IN_SECONDS );
	}

	private static function data( $pol ) {
		return $pol ? AJCore_Insurance_Store::unjson( $pol['data'] ?? '' ) : array();
	}

	/** @return array|WP_Error events, payments, paid, terms, older, changes */
	public static function get( $id ) {
		$pol = AJCore_Insurance_Store::policy( $id );
		if ( ! $pol ) {
			return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
		}
		$db             = AJCore_Insurance_Store::db();
		$out            = self::sum( AJCore_Insurance_Mail::no_key( $pol['policy_no'] ), $pol );
		$out['older']   = self::older( $pol );
		$out['changes'] = array_map( static function ( $c ) {
			$c['detail'] = AJCore_Insurance_Store::unjson( $c['detail'] );
			return $c;
		}, (array) $db->get_results( $db->prepare( 'SELECT action, detail, user_login, created_at FROM `' . AJCore_Insurance_Store::t( 'changes' ) . '` WHERE policy_id = %d ORDER BY id DESC LIMIT 50', (int) $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $out;
	}

	/** Events, payments and terms of one policy number. $pol: its record, or null when it was never filed. */
	private static function sum( $key, $pol ) {
		$events = '' === $key ? array() : ( AJCore_Insurance_Mail::mentions()[ $key ] ?? array() );
		$terms  = array();
		foreach ( $events as $e ) { // newest first: the latest paper about a term gives its premium
			if ( '' === $e['expiry_date'] ) {
				continue;
			}
			$t = $terms[ $e['expiry_date'] ] ?? array( 'effective_date' => '', 'expiry_date' => $e['expiry_date'], 'premium' => null, 'paid' => 0.0 );
			$t['effective_date']        = '' !== $t['effective_date'] ? $t['effective_date'] : $e['effective_date'];
			$t['premium']               = $t['premium'] ?? ( null === $e['premium'] ? null : (float) $e['premium'] );
			$terms[ $e['expiry_date'] ] = $t;
		}
		if ( $pol && ! empty( $pol['expiry_date'] ) ) { // what staff see on the record wins for the current term
			$x           = $pol['expiry_date'];
			$t           = $terms[ $x ] ?? array( 'effective_date' => '', 'expiry_date' => $x, 'premium' => null, 'paid' => 0.0 );
			$t['effective_date'] = (string) ( $pol['effective_date'] ?? '' ) ?: $t['effective_date'];
			$t['premium']        = null !== $pol['premium'] ? (float) $pol['premium'] : $t['premium'];
			$terms[ $x ] = $t;
		}
		ksort( $terms );
		$terms    = array_values( $terms );
		$payments = self::payments( $key, $events, $pol );
		$paid     = 0.0;
		foreach ( $payments as $p ) {
			if ( $p['shared'] ) {
				continue;
			}
			$paid += $p['amount'];
			$i     = self::term_of( $p, $terms );
			if ( null !== $i ) {
				$terms[ $i ]['paid'] = round( $terms[ $i ]['paid'] + $p['amount'], 2 );
			}
		}
		return array( 'events' => $events, 'payments' => $payments, 'paid' => round( $paid, 2 ), 'terms' => array_reverse( $terms ) );
	}

	/** The term a payment is for: the one it falls in, or the next one when it pays that premium in full before it starts. */
	private static function term_of( array $p, array $terms ) {
		foreach ( $terms as $i => $t ) {
			$from = '' !== $t['effective_date'] ? $t['effective_date'] : self::plus( $t['expiry_date'], -365 );
			if ( $p['date'] < $from && $p['date'] >= self::plus( $from, -60 ) && ( 0 === $i || ( null !== $t['premium'] && abs( $t['premium'] - $p['amount'] ) < 1 ) ) ) {
				return $i;
			}
			$next = $terms[ $i + 1 ] ?? null;
			$full = $next && null !== $next['premium'] && abs( $next['premium'] - $p['amount'] ) < 1 && ! ( null !== $t['premium'] && abs( $t['premium'] - $p['amount'] ) < 1 );
			if ( $p['date'] >= $from && $p['date'] < $t['expiry_date'] && ! ( $full && $p['date'] >= self::plus( $t['expiry_date'], -60 ) ) ) {
				return $i;
			}
		}
		return null;
	}

	/** Newest first. The same payment seen twice (a notice and a receipt, an email and the bank) is listed once. */
	private static function payments( $key, array $events, $pol ) {
		$out = array();
		$add = static function ( array $p, $days ) use ( &$out ) {
			foreach ( $out as $i => $o ) {
				$same_no = '' !== $p['receipt_no'] && $p['receipt_no'] === $o['receipt_no'];
				$other   = '' !== $p['receipt_no'] && '' !== $o['receipt_no'] && ! $same_no;
				if ( abs( $o['amount'] - $p['amount'] ) < 0.005 && ! $other && ( $same_no || self::days( $o['date'], $p['date'] ) <= $days ) ) {
					foreach ( array( 'receipt_no', 'item_id', 'subject', 'bank' ) as $k ) {
						$out[ $i ][ $k ] = $o[ $k ] ? $o[ $k ] : $p[ $k ];
					}
					return;
				}
			}
			$out[] = $p;
		};
		foreach ( (array) ( self::data( $pol )['payments'] ?? array() ) as $p ) {
			$out[] = array( 'id' => (string) $p['id'], 'source' => 'staff', 'date' => (string) $p['date'], 'amount' => (float) $p['amount'], 'receipt_no' => (string) $p['receipt_no'], 'item_id' => '', 'subject' => '', 'bank' => '', 'shared' => false );
		}
		foreach ( $events as $e ) {
			if ( null !== $e['amount_paid'] && '' !== $e['paid_date'] ) {
				$add( array( 'id' => '', 'source' => 'email', 'date' => $e['paid_date'], 'amount' => (float) $e['amount_paid'], 'receipt_no' => (string) $e['receipt_no'], 'item_id' => (string) $e['item_id'], 'subject' => $e['subject'], 'bank' => '', 'shared' => $e['shared'] ), 5 );
			}
		}
		foreach ( self::bank( $key, $events ) as $p ) {
			$add( $p, 10 );
		}
		usort( $out, static function ( $a, $b ) {
			return strcmp( $b['date'], $a['date'] );
		} );
		return $out;
	}

	/** Bank transactions to this insurer for exactly the amount of a bill, from the bill's date until 45 days after it was due. */
	private static function bank( $key, array $events ) {
		static $there = null;
		$db = AJCore_Insurance_Store::db();
		$t  = $db->prefix . 'aj_fin_transactions';
		if ( null === $there ) {
			$there = (bool) $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $t ) ) );
		}
		if ( ! $there ) {
			return array();
		}
		$bare = static function ( $s ) {
			return preg_replace( '/[^a-z]/', '', strtolower( (string) $s ) );
		};
		$out  = array();
		foreach ( $events as $e ) {
			$who = preg_replace( '/(insurance|company|group|mutual)/', '', $bare( $e['carrier'] ) );
			if ( null === $e['amount_due'] || $e['amount_due'] <= 0 || strlen( $who ) < 3 ) {
				continue;
			}
			$to   = self::plus( '' !== $e['due_date'] ? $e['due_date'] : $e['notice_date'], 45 );
			$rows = (array) $db->get_results( $db->prepare( "SELECT id, posted_date, name, merchant FROM `{$t}` WHERE amount = %s AND posted_date BETWEEN %s AND %s AND pending = 0 AND removed_at IS NULL AND kind <> 'ignore' ORDER BY posted_date", number_format( -$e['amount_due'], 2, '.', '' ), $e['notice_date'], $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $r ) {
				if ( false === strpos( $bare( $r['name'] . $r['merchant'] ), $who ) ) {
					continue;
				}
				$out[ $r['id'] ] = array( 'id' => '', 'source' => 'bank', 'date' => (string) $r['posted_date'], 'amount' => (float) $e['amount_due'], 'receipt_no' => '', 'item_id' => '', 'subject' => '', 'bank' => (string) $r['name'], 'shared' => $e['shared'] || self::same_bill( $key, $e ) );
				break; // one bill, one payment
			}
		}
		return array_values( $out );
	}

	/** Another policy of this insurer was billed the same amount at the same time: which one was paid is not certain. */
	private static function same_bill( $key, array $bill ) {
		foreach ( AJCore_Insurance_Mail::mentions() as $k => $list ) {
			if ( (string) $k === (string) $key ) {
				continue;
			}
			foreach ( $list as $e ) {
				if ( null !== $e['amount_due'] && abs( $e['amount_due'] - $bill['amount_due'] ) < 0.005 && $e['carrier'] === $bill['carrier'] && self::days( $e['notice_date'], $bill['notice_date'] ) <= 60 ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Other policies of the same property (renters apart from building policies), newest first. A company policy: the same kind. */
	private static function older( array $pol ) {
		$me   = AJCore_Insurance_Mail::no_key( $pol['policy_no'] );
		$prop = (string) $pol['property_key'];
		$rent = 'renters' === $pol['grp'];
		$out  = array();
		$add  = static function ( $key, $row, array $w ) use ( &$out ) {
			$s     = self::sum( $key, $row );
			$out[] = array(
				'policy_id'      => $row ? (int) $row['id'] : 0,
				'policy_no'      => (string) ( $row['policy_no'] ?? ( $s['events'][0]['policy_no'] ?? $key ) ),
				'carrier'        => (string) ( $row['carrier'] ?? $w['carrier'] ),
				'named_insured'  => (string) ( $row['named_insured'] ?? $w['named_insured'] ),
				'party_name'     => (string) ( $row['party_name'] ?? $w['named_insured'] ),
				'former'         => $row && 'renters' === $row['grp'] && ! AJCore_Insurance_Store::party( (string) $row['party_key'] ),
				'policy_type'    => (string) ( $row['policy_type'] ?? $w['policy_type'] ),
				'effective_date' => (string) ( $row['effective_date'] ?? $w['effective_date'] ?? '' ),
				'expiry_date'    => (string) ( $row['expiry_date'] ?? $w['expiry_date'] ?? '' ),
				'premium'        => $row ? ( null === $row['premium'] ? null : (float) $row['premium'] ) : ( $s['terms'][0]['premium'] ?? null ),
				'paid'           => $s['paid'],
				'emails'         => count( $s['events'] ),
				'last_notice'    => (string) ( $s['events'][0]['notice_date'] ?? '' ),
				'mail_id'        => (string) ( $s['events'][0]['item_id'] ?? '' ),
			);
		};
		$seen = array( $me => true );
		foreach ( AJCore_Insurance_Store::policies() as $p ) {
			$k = AJCore_Insurance_Mail::no_key( $p['policy_no'] );
			if ( '' !== $k ) {
				$seen[ $k ] = true; // on file somewhere: never listed as "only in emails"
			}
			$same = '' !== $prop ? $p['property_key'] === $prop && ( 'renters' === $p['grp'] ) === $rent : '' === $p['property_key'] && $p['grp'] === $pol['grp'] && $p['party_key'] === $pol['party_key'] && $p['policy_type'] === $pol['policy_type'];
			if ( (int) $p['id'] !== (int) $pol['id'] && $same ) {
				$add( $k, AJCore_Insurance_Store::policy( $p['id'] ), array() );
			}
		}
		if ( '' !== $prop ) {
			$ix = AJCore_Insurance_Mail::index();
			foreach ( AJCore_Insurance_Mail::known() as $k => $w ) {
				if ( isset( $seen[ $k ] ) || in_array( $w['policy_type'], array( 'auto', 'workers_comp', 'umbrella' ), true ) || ( 'renters' === $w['policy_type'] ) !== $rent ) {
					continue;
				}
				$at = $rent ? AJCore_Insurance_Mail::home_key( $w['renter_id'], $w['property_id'] ) : ( $ix['building'][ $w['property_id'] ]['key'] ?? '' );
				if ( (string) $at === $prop ) {
					$add( (string) $k, null, $w );
				}
			}
		}
		usort( $out, static function ( $a, $b ) {
			return strcmp( $b['expiry_date'] . $b['last_notice'], $a['expiry_date'] . $a['last_notice'] );
		} );
		return $out;
	}

	/** Staff add a payment (date, amount, receipt_no) or take one back (remove = its id). */
	public static function payment( $id, array $b ) {
		$pol = AJCore_Insurance_Store::policy( $id );
		if ( ! $pol ) {
			return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
		}
		$data = self::data( $pol );
		$list = (array) ( $data['payments'] ?? array() );
		$gone = is_scalar( $b['remove'] ?? '' ) ? (string) ( $b['remove'] ?? '' ) : '';
		if ( '' !== $gone ) {
			$hit  = array_values( array_filter( $list, static function ( $p ) use ( $gone ) {
				return $p['id'] === $gone;
			} ) );
			$list = array_filter( $list, static function ( $p ) use ( $gone ) {
				return $p['id'] !== $gone;
			} );
			$log  = array( 'payment_removed', $hit[0] ?? null );
		} else {
			$date = is_string( $b['date'] ?? null ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $b['date'], $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $b['date'] : '';
			$amt  = round( (float) preg_replace( '/[^0-9.]/', '', is_scalar( $b['amount'] ?? '' ) ? (string) ( $b['amount'] ?? '' ) : '' ), 2 );
			if ( '' === $date || $amt <= 0 ) {
				return new WP_Error( 'ajcore_insurance_payment', 'Enter the date and the amount.', array( 'status' => 400 ) );
			}
			$p      = array( 'id' => wp_generate_uuid4(), 'date' => $date, 'amount' => $amt, 'receipt_no' => mb_substr( sanitize_text_field( is_scalar( $b['receipt_no'] ?? '' ) ? (string) ( $b['receipt_no'] ?? '' ) : '' ), 0, 64 ) );
			$list[] = $p;
			$log    = array( 'payment_added', $p );
		}
		$data['payments'] = array_values( $list );
		if ( false === AJCore_Insurance_Store::db()->update( AJCore_Insurance_Store::t( 'policies' ), array( 'data' => wp_json_encode( $data ) ), array( 'id' => (int) $id ) ) ) {
			return new WP_Error( 'ajcore_insurance_payment', 'The payment could not be saved.', array( 'status' => 500 ) );
		}
		AJCore_Insurance_Store::log( $log[0], (int) $id, 0, $log[1] );
		return self::get( $id );
	}
}
