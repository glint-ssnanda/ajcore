<?php
/**
 * Insurance → Inbox: the insurance mailbox, and the insurance files stored in Rentec, as policies to file.
 *
 * Rentec files (filter ajcore_insurance_files, AJCore-RA) are items like emails, with id "rentec-<account>-<file id>" and
 * their own table (aj_ins_files). The tenant or property a file is attached to in Rentec decides the match, not the AI.
 *
 * The Mail Pipeline (pipeline "insurance") stays the mailbox reader: it stores each email in aj_mail_items and its rule
 * parser (AJCore-RA) writes the facts. Here one row per email (aj_ins_mail) adds what reading the files gave:
 *   1. fetch(): the email's text and its PDFs, saved as private insurance documents (source "email").
 *   2. AJOps reads the PDFs (pdftotext / OCR) and asks AJMCP for the policies in them, then posts them to save_read().
 *      The AI only extracts what the papers say. Tenants and properties are matched here, so no tenant list is sent out.
 *   3. proposals(): always computed from what was read (else from the rule parser's facts) against the policies on file
 *      now, so filing one email settles every other email about the same policy.
 * Nothing is created until staff file it, and mail never cancels a policy: a cancellation notice is shown as an alert.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_Mail {

	const PIPELINE  = 'insurance';
	const MAX_FILES = 6;
	const MIN_PHOTO = 20480; // bytes
	const MAX_MAIL_FILE = 26214400; // 25 MB, the most a mail attachment can be
	const AUTO_OPTION = 'ajcore_insurance_auto_read_last';
	const ALERT_DAYS = 45; // a cancellation / past-due notice older than this is no longer shown as an alert

	/** Rule-parser kinds that show a policy exists (an application is not a policy yet). */
	const POLICY_KINDS = array( 'renewal', 'bill', 'past_due', 'cancel_notice', 'payment', 'reinstatement', 'policy_change', 'audit', 'policy_notice', 'underwriting', 'renters_proof', 'interested_party' );

	/** Kinds never worth an AI call: logins, marketing, agency talk, our own reminders. */
	const SKIP_KINDS = array( 'info', 'promo', 'account', 'renters_required' );

	/** Fields of a read policy that go onto the policy record. */
	const FIELDS = array( 'carrier', 'policy_no', 'policy_type', 'named_insured', 'effective_date', 'expiry_date', 'premium', 'liability_limit', 'dwelling_limit', 'deductible', 'interested_party' );

	/** Fields that belong to one term of a policy. */
	const TERM_FIELDS = array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible', 'interested_party' );

	/** What an email or paper is (what AJOps may return as "event"). */
	const EVENTS = array( 'declarations', 'renewal', 'bill', 'payment', 'past_due', 'cancellation', 'reinstatement', 'change', 'certificate', 'application', 'inspection', 'audit', 'other' );

	/** The same for the rule parser's kinds. */
	const KIND_EVENTS = array( 'renewal' => 'renewal', 'bill' => 'bill', 'payment' => 'payment', 'past_due' => 'past_due', 'cancel_notice' => 'cancellation', 'reinstatement' => 'reinstatement', 'policy_change' => 'change', 'renters_proof' => 'certificate', 'interested_party' => 'certificate', 'application' => 'application', 'underwriting' => 'inspection', 'audit' => 'audit' );

	private static $mentions = null;
	private static $index = null;
	private static $known = null;

	private static function items_table() {
		return AJCore_Insurance_Store::db()->prefix . 'aj_mail_items';
	}

	private static function ready() {
		if ( ! class_exists( 'AJCore_Mail_Pipelines' ) || ! isset( AJCore_Mail_Pipelines::pipelines()[ self::PIPELINE ] ) || ! AJCore_Mail_Pipelines::instance()->ensure_table() ) {
			return new WP_Error( 'ajcore_insurance_mail', 'The insurance mailbox pipeline is not available on this site.', array( 'status' => 409 ) );
		}
		AJCore_Insurance_Store::ensure_schema();
		return true;
	}

	// ── loading ─────────────────────────────────────────────────────────────────

	/** Emails (newest first) joined with what was read from them. $id = one email. */
	private static function load( $id = 0 ) {
		$db  = AJCore_Insurance_Store::db();
		$sql = 'SELECT i.id, i.message_id, i.subject, i.sender, i.received_at, i.kind, i.ref_no, i.amount, i.due_date, i.property_name, i.tenant, i.facts, m.read_at, m.docs, m.ai, m.error, m.note, m.done, m.done_by
			FROM `' . self::items_table() . '` i LEFT JOIN `' . AJCore_Insurance_Store::t( 'mail' ) . "` m ON m.item_id = i.id
			WHERE i.pipeline = %s AND i.label = ''";
		$sql = $db->prepare( $sql, self::PIPELINE ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $id ) {
			$sql .= $db->prepare( ' AND i.id = %d', (int) $id );
		}
		return (array) $db->get_results( $sql . ' ORDER BY i.received_at DESC, i.id DESC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Rentec insurance files of tenants, buildings and owners we track now, in the shape of load()'s rows, newest first. */
	private static function load_files( $id = '' ) {
		$list = (array) apply_filters( 'ajcore_insurance_files', array() );
		if ( ! $list ) {
			return array();
		}
		$ix    = self::index();
		$db    = AJCore_Insurance_Store::db();
		$state = array();
		foreach ( (array) $db->get_results( 'SELECT * FROM `' . AJCore_Insurance_Store::t( 'files' ) . '`', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$state[ $r['ref'] ] = $r;
		}
		$out = array();
		foreach ( $list as $f ) {
			$ref = $f['account'] . '-' . $f['file_id'];
			if ( '' !== $id && 'rentec-' . $ref !== $id ) {
				continue;
			}
			$ten = $f['renter_id'] ? ( $ix['renter'][ (string) $f['renter_id'] ] ?? null ) : null;
			$bld = $f['property_id'] ? ( $ix['building'][ (string) $f['property_id'] ] ?? null ) : null;
			$ten = $ten && 'renter:' . $f['account'] . ':' . $f['renter_id'] === (string) $ten['key'] ? $ten : null; // the same number can exist in both Rentec accounts
			$bld = $bld && 0 === strpos( (string) $bld['key'], $f['account'] . ':' ) ? $bld : null;
			$own = $f['owner_id'] ? ( $ix['owner'][ 'owner:' . $f['account'] . ':' . $f['owner_id'] ] ?? null ) : null;
			// A former tenant's, virtual office's or other untracked party's paper is not listed.
			if ( $f['renter_id'] ? ! $ten : ( ! $bld && ! $own ) ) {
				continue;
			}
			$m     = $state[ $ref ] ?? array();
			$out[] = array(
				'id'            => 'rentec-' . $ref,
				'ref'           => $ref,
				'source'        => 'rentec',
				'account'       => (string) $f['account'],
				'file_id'       => (int) $f['file_id'],
				'bytes'         => (int) $f['bytes'],
				'message_id'    => '',
				'subject'       => (string) $f['filename'],
				'sender'        => $f['current'] ? 'Rentec file · marked current insurance' : 'Rentec file',
				'received_at'   => (string) $f['upload_date'],
				'kind'          => '',
				'ref_no'        => '',
				'amount'        => null,
				'due_date'      => '',
				'property_name' => (string) ( $ten['property_label'] ?? ( $bld['label'] ?? '' ) ),
				'tenant'        => (string) ( $ten['name'] ?? ( $own && ! $bld ? $own['name'] : '' ) ),
				'facts'         => wp_json_encode( array(
					'pinned'      => true,
					'renter_id'   => $f['renter_id'] ? (string) $f['renter_id'] : '',
					'property_id' => $f['property_id'] ? (string) $f['property_id'] : '',
				) ),
				'read_at'       => $m['read_at'] ?? null,
				'docs'          => $m['docs'] ?? null,
				'ai'            => $m['ai'] ?? null,
				'error'         => $m['error'] ?? '',
				'note'          => $m['note'] ?? '',
				'done'          => $m['done'] ?? '',
				'done_by'       => $m['done_by'] ?? '',
			);
		}
		usort( $out, static function ( $a, $b ) {
			return strcmp( $b['received_at'], $a['received_at'] );
		} );
		return $out;
	}

	/** Emails and Rentec files together, newest first. */
	private static function all() {
		$rows = array_merge( self::load(), self::load_files() );
		usort( $rows, static function ( $a, $b ) {
			return strcmp( (string) $b['received_at'], (string) $a['received_at'] );
		} );
		return $rows;
	}

	private static function row( $id ) {
		$ok = self::ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$rows = 0 === strpos( (string) $id, 'rentec-' ) ? self::load_files( (string) $id ) : self::load( (int) $id );
		return $rows ? $rows[0] : new WP_Error( 'ajcore_insurance_mail', 'Email or file not found.', array( 'status' => 404 ) );
	}

	/** Insert or update the email's aj_ins_mail row, or the Rentec file's aj_ins_files row. */
	private static function put( $id, array $set ) {
		$db   = AJCore_Insurance_Store::db();
		$file = 0 === strpos( (string) $id, 'rentec-' );
		$t    = AJCore_Insurance_Store::t( $file ? 'files' : 'mail' );
		$key  = $file ? array( 'ref' => substr( (string) $id, 7 ) ) : array( 'item_id' => (int) $id );
		$col  = key( $key );
		$have = $db->get_var( $db->prepare( "SELECT {$col} FROM `{$t}` WHERE {$col} = %s", $key[ $col ] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$ok   = $have ? $db->update( $t, $set, $key ) : $db->insert( $t, array_merge( $key, $set ) );
		return false !== $ok;
	}

	public static function no_key( $no ) {
		// Progressive writes the same number with and without PGR in front.
		return preg_replace( '/^PGR(?=\d)/', '', strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $no ) ) );
	}

	/** Two names share a word ("SINGH, MANSA" / "Mansa Singh LLC"). */
	private static function names_meet( $a, $b ) {
		$words = static function ( $s ) {
			return array_diff( preg_split( '/[^a-z0-9]+/', strtolower( (string) $s ), -1, PREG_SPLIT_NO_EMPTY ), array( 'llc', 'inc', 'and', 'the', 'co', 'corp', 'trust', 'of' ) );
		};
		return (bool) array_filter( array_intersect( $words( $a ), $words( $b ) ), static function ( $w ) {
			return strlen( $w ) > 2;
		} );
	}

	/** Lookup maps: tenants by Rentec renter id and by unit id, buildings by Rentec property id, owners, policies by number. */
	public static function index() {
		if ( null !== self::$index ) {
			return self::$index;
		}
		$p  = AJCore_Insurance_Store::parties();
		$ix = array( 'renter' => array(), 'unit' => array(), 'building' => array(), 'owner' => array(), 'policy' => array(), 'former' => array(), 'place' => array(), 'ours' => AJCore_Insurance_Store::settings()['our_owners'] );
		foreach ( $p['tenants'] as $t ) {
			$ix['renter'][ substr( strrchr( (string) $t['key'], ':' ), 1 ) ] = $t;
			$unit = substr( strrchr( ':' . $t['property_key'], ':' ), 1 );
			if ( '' !== $unit && ! isset( $ix['unit'][ $unit ] ) ) {
				$ix['unit'][ $unit ] = $t;
			}
		}
		foreach ( $p['former'] as $t ) {
			$ix['former'][ substr( strrchr( (string) $t['key'], ':' ), 1 ) ] = $t;
		}
		foreach ( $p['places'] as $b ) {
			$ix['place'][ substr( strrchr( (string) $b['key'], ':' ), 1 ) ] = $b;
		}
		foreach ( $p['properties'] as $b ) {
			foreach ( (array) ( $b['ids'] ?? array() ) as $rid ) {
				$ix['building'][ (string) $rid ] = $b;
			}
		}
		foreach ( $p['owners'] as $o ) {
			$ix['owner'][ (string) $o['key'] ] = $o;
		}
		foreach ( AJCore_Insurance_Store::policies() as $pol ) {
			$k = self::no_key( $pol['policy_no'] );
			if ( '' !== $k && ! isset( $ix['policy'][ $k ] ) ) {
				$ix['policy'][ $k ] = $pol;
			}
		}
		return self::$index = $ix;
	}

	/** Property key of the home a renters policy is for: the one its paper names, else the tenant's (also a former one's). '' = unknown. */
	public static function home_key( $rid, $pid ) {
		$ix    = self::index();
		$place = $ix['place'][ $pid ] ?? null;
		if ( $place && ! $place['multi'] ) {
			return (string) $place['key'];
		}
		return (string) ( ( $ix['renter'][ $rid ] ?? $ix['former'][ $rid ] ?? $ix['unit'][ $pid ] ?? array() )['property_key'] ?? '' );
	}

	/**
	 * Whose policy it was when its term has ended or its tenant moved out. The property is the key: the home the paper
	 * names, under the tenant of then. Never the tenant living there now, unless it is theirs. null = staff decide.
	 */
	private static function tenant_then( array $p, $rid, $pid ) {
		$ix    = self::index();
		$place = $ix['place'][ $pid ] ?? null;
		$who   = $ix['renter'][ $rid ] ?? $ix['former'][ $rid ] ?? null;
		if ( $who ) {
			$last = $ix['place'][ substr( strrchr( ':' . $who['property_key'], ':' ), 1 ) ] ?? null;
			if ( $place && $place['multi'] && ( ! $last || $last['building'] !== $place['building'] ) ) {
				return null; // another building than theirs, and the paper does not say which unit
			}
			$at = $place && ! $place['multi'] ? array( $place['key'], $place['label'] ) : array( $who['property_key'], $who['property_label'] );
			return '' === (string) $at[0] ? null : array( 'grp' => 'renters', 'party_key' => (string) $who['key'], 'party_name' => (string) $who['name'], 'property_key' => (string) $at[0], 'property_label' => (string) $at[1], 'matched' => isset( $ix['renter'][ $rid ] ) ? 'tenant' : 'former' );
		}
		$name = (string) ( $p['named_insured'] ?? '' );
		if ( '' !== $rid || 'renters' !== (string) ( $p['policy_type'] ?? '' ) || ! $place || $place['multi'] || '' === $name ) {
			return null;
		}
		foreach ( AJCore_Insurance_Store::parties()['tenants'] as $t ) {
			if ( (string) $t['property_key'] === (string) $place['key'] && self::names_meet( $name, $t['name'] ) ) {
				return null; // may be the tenant living there now
			}
		}
		return array( 'grp' => 'renters', 'party_key' => '', 'party_name' => $name, 'property_key' => (string) $place['key'], 'property_label' => (string) $place['label'], 'matched' => 'former' ); // not in Rentec (any more): the name on the paper
	}

	// ── proposals ───────────────────────────────────────────────────────────────

	private static function type_of( $text, $category ) {
		$t = strtolower( (string) $text );
		foreach ( array( 'renter' => 'renters', 'homeowner' => 'homeowners', 'condo' => 'condo', 'workers' => 'workers_comp', 'auto' => 'auto', 'commercial' => 'commercial', 'dwelling' => 'landlord' ) as $frag => $type ) {
			if ( false !== strpos( $t, $frag ) ) {
				return $type;
			}
		}
		$cat = array( 'renters' => 'renters', 'landlord' => 'landlord', 'auto' => 'auto', 'workers_comp' => 'workers_comp', 'commercial' => 'commercial' );
		return $cat[ $category ] ?? '';
	}

	/** Policy numbers the rule parser found; a number has a digit (older parses kept the word "POLICY"). */
	private static function rule_nos( array $f ) {
		return array_values( array_filter( array_map( 'strval', (array) ( $f['policy_nos'] ?? array() ) ), static function ( $n ) {
			return 1 === preg_match( '/\d/', $n );
		} ) );
	}

	/** A bill, payment or notice that names a policy without its term: it belongs in the policy's history, it is not a policy paper. */
	private static function bare( array $p ) {
		return '' === (string) ( $p['expiry_date'] ?? '' ) && in_array( (string) ( $p['event'] ?? '' ), array( 'bill', 'payment', 'past_due', 'cancellation', 'reinstatement', 'inspection', 'audit', 'application', 'other' ), true );
	}

	/**
	 * Rentec property id of the address shown on an email. An address remembered by policy number (mail links) is saved
	 * as text only; without this it would show as "?" and could not be filed.
	 */
	private static function place_id( $name ) {
		static $seen = array();
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return '';
		}
		if ( ! isset( $seen[ $name ] ) ) {
			$hit           = (array) apply_filters( 'ajcore_insurance_match', array(), array( 'name' => '', 'address' => $name, 'email' => '' ) );
			$seen[ $name ] = (string) ( $hit['property_id'] ?? '' );
		}
		return $seen[ $name ];
	}

	/**
	 * What all emails and files together say about each policy number: one names the address, another the term. Per
	 * number: carrier, policy_type, named_insured, the newest term, renter_id / property_id (only when no two disagree),
	 * ai (read from a paper or email), mail (the newest email naming it), cancelled (the newest notice about it is a cancellation).
	 */
	public static function known() {
		if ( null !== self::$known ) {
			return self::$known;
		}
		$out  = array();
		$last = array();
		foreach ( self::all() as $item ) { // newest first
			$f    = AJCore_Insurance_Store::unjson( $item['facts'] );
			$kind = ! empty( $f['pinned'] ) && preg_match( '/cancel/i', (string) $item['subject'] ) ? 'cancel_notice' : (string) $item['kind']; // a Rentec file staff named "... Cancelled"
			$at   = (string) $item['received_at'];
			$nos  = self::rule_nos( $f );
			$list = array();
			foreach ( $nos as $no ) {
				$list[] = array( 'policy_no' => $no, 'rule' => true, 'carrier' => (string) ( $f['carrier'] ?? '' ), 'policy_type' => self::type_of( $f['policy_type'] ?? '', (string) ( $f['category'] ?? '' ) ) )
					+ ( 1 === count( $nos ) ? array( 'effective_date' => (string) ( $f['term'][0] ?? '' ), 'expiry_date' => (string) ( $f['term'][1] ?? '' ), 'renter_id' => (string) ( $f['renter_id'] ?? '' ), 'property_id' => (string) ( $f['property_id'] ?? '' ) ) : array() );
			}
			$read = ! empty( $item['read_at'] ) ? AJCore_Insurance_Store::unjson( $item['ai'] ) : array();
			foreach ( $read as $p ) {
				if ( ! empty( $f['pinned'] ) ) {
					$p['renter_id']   = '' !== (string) $f['renter_id'] ? (string) $f['renter_id'] : (string) ( $p['renter_id'] ?? '' );
					$p['property_id'] = '' !== (string) $f['property_id'] ? (string) $f['property_id'] : (string) ( $p['property_id'] ?? '' );
				}
				$list[] = $p;
			}
			foreach ( $list as $p ) {
				$k = self::no_key( $p['policy_no'] ?? '' );
				if ( '' === $k ) {
					continue;
				}
				$w = $out[ $k ] ?? array( 'carrier' => '', 'policy_type' => '', 'named_insured' => '', 'effective_date' => '', 'expiry_date' => '', 'renter_id' => '', 'property_id' => '', 'ai' => false, 'mail' => '', 'cancelled' => false, 'start' => '', 'more' => array(), 'ignored' => false, 'place' => '', 'unsure' => false );
				if ( '' === $w['place'] && array( $k ) === array_values( array_unique( array_map( array( __CLASS__, 'no_key' ), $nos ) ) ) ) { // the email names this policy only
					$w['place'] = (string) $item['property_name'];
				}
				foreach ( array( 'carrier', 'policy_type', 'named_insured' ) as $c ) {
					$w[ $c ] = '' !== $w[ $c ] ? $w[ $c ] : (string) ( $p[ $c ] ?? '' );
				}
				if ( (string) ( $p['expiry_date'] ?? '' ) > $w['expiry_date'] ) {
					$w['expiry_date']    = (string) $p['expiry_date'];
					$w['effective_date'] = (string) ( $p['effective_date'] ?? '' );
				}
				if ( '' === (string) ( $p['expiry_date'] ?? '' ) && '' === $w['start'] ) { // a paper with only the start date
					$w['start'] = (string) ( $p['effective_date'] ?? '' );
				}
				foreach ( self::TERM_FIELDS as $c ) { // newest first, kept per term: last year's premium is not this year's
					if ( ! empty( $p[ $c ] ) ) {
						$w['more'][ (string) ( $p['expiry_date'] ?? '' ) ][ $c ] = $w['more'][ (string) ( $p['expiry_date'] ?? '' ) ][ $c ] ?? $p[ $c ];
					}
				}
				foreach ( array( 'renter_id', 'property_id' ) as $c ) {
					$v = (string) ( $p[ $c ] ?? '' );
					if ( '' !== $v ) {
						$w[ $c ] = '' === $w[ $c ] || $v === $w[ $c ] ? $v : '?'; // two different ones: not certain
					}
				}
				if ( 'ignored' === (string) $item['done'] && ( ! $read || empty( $p['rule'] ) ) ) {
					$w['ignored'] = true; // staff: not ours. Holds for every email about it until that one is reopened
				}
				$bare    = self::bare( $p );
				$w['ai'] = $w['ai'] || ( empty( $p['rule'] ) && ! $bare );
				if ( '' === $w['mail'] && ( ! empty( $p['rule'] ) ? in_array( $kind, self::POLICY_KINDS, true ) : $bare && 'application' !== $p['event'] ) ) {
					$w['mail'] = (string) $item['id'];
				}
				$event = ! empty( $p['event'] ) && 'other' !== $p['event'] ? $p['event'] : ( self::KIND_EVENTS[ $kind ] ?? '' );
				if ( ! isset( $last[ $k ] ) && in_array( $event, array( 'cancellation', 'reinstatement', 'payment', 'renewal' ), true ) ) {
					$last[ $k ]     = $at;
					$w['cancelled'] = 'cancellation' === $event;
				}
				$out[ $k ] = $w;
			}
		}
		foreach ( $out as &$w ) {
			$w['unsure'] = '?' === $w['renter_id'] || '?' === $w['property_id'];
			foreach ( array( 'renter_id', 'property_id' ) as $c ) {
				$w[ $c ] = '?' === $w[ $c ] ? '' : $w[ $c ];
			}
		}
		unset( $w );
		return self::$known = $out;
	}

	/** The two dates can be the start and end of one policy term (a year at most). */
	private static function one_term( $from, $end ) {
		return '' !== $from && '' !== $end && $from < $end && strtotime( $end ) - strtotime( $from ) <= 370 * DAY_IN_SECONDS;
	}

	/** Fills what this email or paper does not say from the others about the same policy number. What it says itself stays.
	 *  $since: the day of a bill or notice. A term that was over by then is not the one it is about. */
	private static function complete( array $p, $since = '' ) {
		$w = self::known()[ self::no_key( $p['policy_no'] ?? '' ) ] ?? null;
		if ( ! $w ) {
			return $p;
		}
		foreach ( array( 'carrier', 'policy_type', 'named_insured' ) as $k ) {
			$p[ $k ] = '' !== (string) ( $p[ $k ] ?? '' ) ? $p[ $k ] : $w[ $k ];
		}
		$from = (string) ( $p['effective_date'] ?? '' );
		if ( '' === (string) ( $p['expiry_date'] ?? '' ) && '' !== $w['expiry_date'] && $w['expiry_date'] >= $since
			&& ( '' === $from || $from === $w['effective_date'] || ( '' === $w['effective_date'] && self::one_term( $from, $w['expiry_date'] ) ) ) ) {
			$p['effective_date']  = '' !== $from ? $from : $w['effective_date'];
			$p['expiry_date']     = $w['expiry_date'];
			$p['no_fixed_expiry'] = false;
		}
		$end = (string) ( $p['expiry_date'] ?? '' );
		if ( '' === (string) ( $p['effective_date'] ?? '' ) && '' !== $end ) {
			$p['effective_date'] = $end === $w['expiry_date'] && '' !== $w['effective_date'] ? $w['effective_date'] : ( self::one_term( $w['start'], $end ) ? $w['start'] : '' );
		}
		$p['effective_date'] = (string) ( $p['effective_date'] ?? '' );
		$same                = '' === $p['effective_date'] || '' === $w['start'] || $p['effective_date'] === $w['start']; // papers without an end date: the same term?
		foreach ( self::TERM_FIELDS as $k ) {
			$p[ $k ] = ! empty( $p[ $k ] ) ? $p[ $k ] : ( ( '' !== $end ? $w['more'][ $end ][ $k ] ?? null : null ) ?? ( $same ? $w['more'][''][ $k ] ?? null : null ) ?? ( $p[ $k ] ?? null ) );
		}
		$p['interested_party'] = ! empty( $p['interested_party'] );
		$p['cancelled'] = $w['cancelled'];
		return $p;
	}

	/**
	 * The AI found no policy in a bill or notice (it is not a policy paper), but the email names one: kept when a paper
	 * about it was read, else on the newest such email only.
	 */
	private static function named_only( array $item, array $f ) {
		$known = self::known();
		return array_values( array_filter( self::from_rules( $item, $f ), static function ( $p ) use ( $known, $item ) {
			$w = $known[ self::no_key( $p['policy_no'] ) ] ?? null;
			return $w && ( $w['ai'] || $w['mail'] === (string) $item['id'] );
		} ) );
	}

	/** What the rule parser alone gives: the policies the email names by number. */
	private static function from_rules( array $item, array $f ) {
		$nos = self::rule_nos( $f );
		if ( ! $nos || ! in_array( (string) $item['kind'], self::POLICY_KINDS, true ) ) {
			return array();
		}
		$term = 1 === count( $nos ) ? (array) ( $f['term'] ?? array() ) : array(); // with several, the term is the first one's
		return array_map( static function ( $no ) use ( $f, $term, $nos ) {
			return array(
				'carrier'        => (string) ( $f['carrier'] ?? '' ),
				'policy_no'      => $no,
				'policy_type'    => self::type_of( $f['policy_type'] ?? '', (string) ( $f['category'] ?? '' ) ),
				'effective_date' => (string) ( $term[0] ?? ( 1 === count( $nos ) ? $f['effective'] ?? '' : '' ) ),
				'expiry_date'    => (string) ( $term[1] ?? '' ),
			);
		}, $nos );
	}

	/**
	 * The policies an email is about. Each: the FIELDS, grp, party_key, party_name, property_key, property_label,
	 * matched (tenant | former | unit | property | company | policy | ''), action (create | update | same), policy_id, changes,
	 * document_id, ready, ended (a new record for a term that is over: filed as history of the property).
	 */
	private static function proposals( array $item ) {
		$ix   = self::index();
		$f    = AJCore_Insurance_Store::unjson( $item['facts'] );
		$read = ! empty( $item['read_at'] );
		$list = $read ? AJCore_Insurance_Store::unjson( $item['ai'] ) : self::from_rules( $item, $f );
		foreach ( $list as $n => $row ) {
			$list[ $n ]['src'] = $read ? $n : -1; // its place in what was read, for edit()
		}
		$said = array_filter( $list, static function ( $p ) { // a line with only a billing account proposes no policy
			return '' !== (string) ( $p['policy_no'] ?? '' ) . (string) ( $p['carrier'] ?? '' );
		} );
		$list = $read && ! $said ? self::named_only( $item, $f ) : array_values( $said );
		if ( $read ) { // a bill or notice can be filed too, with what the others say; the rest are then "On file". An application is no policy yet
			$list = array_values( array_filter( $list, static function ( $p ) use ( $ix ) {
				$k = self::no_key( $p['policy_no'] ?? '' );
				return ! self::bare( $p ) || isset( $ix['policy'][ $k ] ) || ( '' !== $k && 'application' !== $p['event'] );
			} ) );
		}
		if ( '' === (string) $item['done'] ) {
			$list = array_values( array_filter( $list, static function ( $p ) use ( $ix ) {
				$k = self::no_key( $p['policy_no'] ?? '' );
				return isset( $ix['policy'][ $k ] ) || empty( self::known()[ $k ]['ignored'] );
			} ) );
		}
		$one  = 1 === count( $list );
		$out  = array();
		foreach ( $list as $p ) {
			$p    = self::complete( $p, self::bare( $p ) || in_array( (string) $item['kind'], array( 'bill', 'payment', 'past_due' ), true ) ? substr( (string) $item['received_at'], 0, 10 ) : '' );
			$type = (string) ( $p['policy_type'] ?? '' );
			// The rule parser's match is about the whole email: only used when the email holds one policy.
			$rid  = (string) ( $p['renter_id'] ?? '' );
			$pid  = (string) ( $p['property_id'] ?? '' );
			$rid  = '' === $rid && '' === $pid && $one ? (string) ( $f['renter_id'] ?? '' ) : $rid;
			$pid  = '' === $pid && $one ? (string) ( $f['property_id'] ?? '' ) : $pid;
			if ( ! empty( $f['pinned'] ) ) { // a Rentec file: who it is attached to is certain
				$rid = '' !== (string) $f['renter_id'] ? (string) $f['renter_id'] : $rid;
				$pid = '' !== (string) $f['property_id'] ? (string) $f['property_id'] : $pid;
			}
			if ( '' === $rid && '' === $pid ) { // another email or paper about the same policy names the place
				$w   = self::known()[ self::no_key( $p['policy_no'] ?? '' ) ] ?? array();
				$rid = (string) ( $w['renter_id'] ?? '' );
				$pid = (string) ( $w['property_id'] ?? '' );
				if ( '' === $rid && '' === $pid && empty( $w['unsure'] ) ) {
					$pid = self::place_id( $one && '' !== (string) $item['property_name'] ? $item['property_name'] : ( $w['place'] ?? '' ) );
				}
			}
			$home = in_array( $type, array( 'landlord', 'homeowners', 'property' ), true ); // a policy on the building itself
			$comp = in_array( $type, array( 'auto', 'workers_comp', 'umbrella' ), true );
			$ten  = $home ? null : ( $ix['renter'][ $rid ] ?? ( 'renters' === $type ? ( $ix['unit'][ $pid ] ?? null ) : null ) );
			$bld  = $ix['building'][ $pid ] ?? null;
			$r    = array( 'grp' => '', 'party_key' => '', 'party_name' => '', 'property_key' => '', 'property_label' => '', 'matched' => '' );
			if ( $ten ) {
				$r = array( 'grp' => 'renters', 'party_key' => (string) $ten['key'], 'party_name' => (string) $ten['name'], 'property_key' => (string) $ten['property_key'], 'property_label' => (string) $ten['property_label'], 'matched' => isset( $ix['renter'][ $rid ] ) ? 'tenant' : 'unit' ); // unit: only the address fits, the paper may be a former tenant's
			} elseif ( 'renters' === $type ) {
				$r['grp'] = 'renters';
			} elseif ( $bld && ! $comp ) {
				$ok = (string) ( $bld['owner_key'] ?? '' );
				$us = in_array( $ok, $ix['ours'], true );
				$r  = array( 'grp' => $us ? 'ours' : 'owners', 'party_key' => $us ? '' : $ok, 'party_name' => $us ? '' : (string) ( $ix['owner'][ $ok ]['name'] ?? '' ), 'property_key' => (string) $bld['key'], 'property_label' => (string) $bld['label'], 'matched' => 'property' );
			} elseif ( $comp ) {
				$r['grp']     = 'ours';
				$r['matched'] = 'company'; // could also be a tenant's own paper: staff always check these
			}
			$end   = (string) ( $p['expiry_date'] ?? '' );
			$ended = '' !== $end && $end < current_time( 'Y-m-d' );
			$then  = ! $home && ( $ended || ( ! isset( $ix['renter'][ $rid ] ) && isset( $ix['former'][ $rid ] ) ) ) ? self::tenant_then( $p, $rid, $pid ) : null;
			$r     = $then ? $then : $r;
			foreach ( self::FIELDS as $k ) {
				$r[ $k ] = $p[ $k ] ?? ( in_array( $k, array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible' ), true ) ? null : ( 'interested_party' === $k ? false : '' ) );
			}
			$r['no_fixed_expiry'] = ! empty( $p['no_fixed_expiry'] );
			$r['vision_conflict'] = ! empty( $p['vision_conflict'] );
			$r['document_id'] = (int) ( $p['document_id'] ?? 0 );
			$cur              = $r['vision_conflict'] ? null : ( $ix['policy'][ self::no_key( $r['policy_no'] ) ] ?? null );
			$set              = array();
			if ( $cur ) {
				foreach ( array_diff( self::FIELDS, array( 'policy_no', 'interested_party' ) ) as $k ) {
					if ( ( null === $cur[ $k ] || '' === (string) $cur[ $k ] ) && null !== $r[ $k ] && '' !== (string) $r[ $k ] ) {
						$set[ $k ] = $r[ $k ];
					}
				}
				if ( $r['interested_party'] && ! $cur['interested_party'] ) {
					$set['interested_party'] = true;
				}
				if ( '' !== $r['expiry_date'] && $r['expiry_date'] > (string) $cur['expiry_date'] ) { // a renewal: the newer term
					$set['expiry_date'] = $r['expiry_date'];
					if ( '' !== $r['effective_date'] ) {
						$set['effective_date'] = $r['effective_date'];
					}
					foreach ( array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible' ) as $k ) { // the new term's amounts; the old ones stay in the history
						if ( null !== $r[ $k ] ) {
							$set[ $k ] = $r[ $k ];
						}
					}
				} elseif ( '' !== $r['expiry_date'] && $r['expiry_date'] < (string) $cur['expiry_date'] ) { // an older term: says nothing new
					$set = array();
				}
				foreach ( array( 'grp', 'party_key', 'party_name', 'property_key', 'property_label' ) as $k ) { // it stays filed where staff put it
					$r[ $k ] = (string) $cur[ $k ];
				}
				$r['matched'] = 'policy';
			}
			$r['action']    = $cur ? ( $set ? 'update' : 'same' ) : 'create';
			$r['policy_id'] = $cur ? (int) $cur['id'] : 0;
			$r['changes']   = array_keys( $set );
			$r['set']       = $set;
			// A business policy matched only by address is often a vendor's or tenant's certificate, and one
			// in another name than the owner's may be the tenant's: staff check those.
			// Safe to file without opening it: known policy, or a matched tenant / building and a number. Other fields may be
			// missing: without an end date it is filed as "No date" (never counted as insured) and a later paper fills it. A term that is
			// over also needs tenant_then() or the building; a former tenant's running term is for staff.
			$building   = 'property' === $r['matched'] && $home && ( 'ours' === $r['grp'] || self::names_meet( $r['named_insured'], $r['party_name'] ) );
			$sure       = $ended ? $then || $building : ( 'tenant' === $r['matched'] || $building ) && empty( $p['cancelled'] );
			$r['ended'] = 'create' === $r['action'] && $ended;
			$r['ready'] = 'update' === $r['action'] || ( 'create' === $r['action'] && $sure && '' !== $r['policy_no'] );
			if ( $r['vision_conflict'] ) {
				$r['ready'] = false;
			}
			// Not certain, but most of it fits a tenant or building: staff may file it as it is, with the doubt shown.
			$fits = count( array_filter( array(
				'' !== $r['policy_no'],
				'' !== $r['carrier'],
				'' !== $r['policy_type'],
				'' !== $r['effective_date'] || '' !== $end,
				'' !== $r['property_key'],
				self::names_meet( $r['named_insured'], $r['party_name'] ),
			) ) );
			$r['can_file'] = $r['ready'] || ( 'create' === $r['action'] && '' !== $r['grp'] && '' !== $r['party_key'] . $r['property_key'] && $fits >= 4
				&& ( ! $ended || $then || $building ) && ! $r['vision_conflict'] && empty( $p['cancelled'] ) && ( '' !== $r['policy_no'] || $one ) );
			$r['src']         = $read ? (int) ( $p['src'] ?? -1 ) : null; // null: not read yet, so not editable
			$r['cancelled']   = ! empty( $p['cancelled'] );
			$r['cancel_date'] = (string) ( $p['cancel_date'] ?? '' );
			$out[]      = $r;
		}
		return $out;
	}

	/** Worth reading with AI: not read yet, not settled, and not a bill for a policy that is already on file. */
	private static function to_read( array $item, array $props ) {
		if ( ! empty( $item['read_at'] ) || '' !== (string) $item['done'] || in_array( (string) $item['kind'], self::SKIP_KINDS, true ) ) {
			return false;
		}
		return ! ( in_array( (string) $item['kind'], array( 'bill', 'payment', 'past_due', 'cancel_notice', 'reinstatement', 'underwriting' ), true ) && $props && 'same' === $props[0]['action'] );
	}

	/** done | alert | ready | unread | check | expired | on_file | nothing */
	private static function state( array $item, array $props, $to_read ) {
		if ( '' !== (string) $item['done'] ) {
			return 'done';
		}
		if ( in_array( (string) $item['kind'], array( 'cancel_notice', 'past_due' ), true ) && (string) $item['received_at'] >= gmdate( 'Y-m-d', time() - self::ALERT_DAYS * DAY_IN_SECONDS ) ) {
			return 'alert';
		}
		$open = array_filter( $props, static function ( $p ) {
			return 'same' !== $p['action'];
		} );
		foreach ( $open as $p ) {
			if ( $p['ready'] && ! $p['ended'] ) { // an ended term stays under Old term, with its File button
				return 'ready';
			}
		}
		if ( $to_read ) {
			return 'unread';
		}
		if ( ! $open ) {
			return $props ? 'on_file' : 'nothing';
		}
		foreach ( $open as $p ) {
			if ( '' === $p['expiry_date'] || $p['expiry_date'] >= current_time( 'Y-m-d' ) ) {
				return 'check';
			}
		}
		return 'expired';
	}

	/** What the AI read, as saved and without empty fields, for staff to see; null = not read. */
	private static function facts_read( array $item ) {
		if ( empty( $item['read_at'] ) ) {
			return null;
		}
		return array_values( array_filter( array_map( static function ( $p ) {
			return array_filter( array_diff_key( (array) $p, array( 'edited' => 1, 'document_id' => 1, 'renter_id' => 1, 'property_id' => 1 ) ), static function ( $v ) {
				return null !== $v && '' !== $v && false !== $v;
			} );
		}, AJCore_Insurance_Store::unjson( $item['ai'] ) ) ) );
	}

	private static function out( array $item ) {
		$props = self::proposals( $item );
		$f     = AJCore_Insurance_Store::unjson( $item['facts'] );
		$todo  = self::to_read( $item, $props );
		return array(
			'id'            => isset( $item['ref'] ) ? (string) $item['id'] : (int) $item['id'],
			'source'        => (string) ( $item['source'] ?? 'email' ),
			'rentec'        => isset( $item['ref'] ) ? array( 'account' => $item['account'], 'file_id' => $item['file_id'] ) : null,
			'subject'       => (string) $item['subject'],
			'sender'        => (string) $item['sender'],
			'received_at'   => (string) $item['received_at'],
			'kind'          => (string) $item['kind'],
			'category'      => (string) ( $f['category'] ?? '' ),
			'ref_no'        => (string) $item['ref_no'],
			'amount'        => null === $item['amount'] ? null : (float) $item['amount'],
			'due_date'      => (string) $item['due_date'],
			'property_name' => (string) $item['property_name'],
			'tenant'        => (string) $item['tenant'],
			'read_at'       => $item['read_at'],
			'read'          => self::facts_read( $item ),
			'error'         => (string) $item['error'],
			'note'          => (string) $item['note'],
			'to_read'       => $todo,
			'ignored'       => 'ignored' === (string) $item['done'],
			'state'         => self::state( $item, $props, $todo ),
			'documents'     => self::documents( $item ),
			'proposals'     => array_map( static function ( $p ) {
				unset( $p['set'] );
				return $p;
			}, $props ),
		);
	}

	private static $docs = null;

	/** The email's stored files: id, filename, here. Names are loaded once for all emails. */
	private static function documents( array $item ) {
		if ( null === self::$docs ) {
			$db         = AJCore_Insurance_Store::db();
			self::$docs = array();
			foreach ( (array) $db->get_results( 'SELECT id, filename, mime, owner_site, policy_id, text IS NOT NULL AS has_text FROM `' . AJCore_Insurance_Store::t( 'documents' ) . "` WHERE deleted_at IS NULL", ARRAY_A ) as $d ) { // phpcs:ignore WordPress.DB.PreparedSQL
				self::$docs[ (int) $d['id'] ] = array( 'id' => (int) $d['id'], 'filename' => (string) $d['filename'], 'mime' => (string) $d['mime'], 'here' => (string) $d['owner_site'] === AJCore_Insurance_Store::site(), 'policy_id' => (int) $d['policy_id'] );
			}
		}
		$out = array();
		foreach ( AJCore_Insurance_Store::unjson( $item['docs'] ) as $id ) {
			if ( isset( self::$docs[ (int) $id ] ) ) {
				$out[] = self::$docs[ (int) $id ];
			}
		}
		return $out;
	}

	// ── history ─────────────────────────────────────────────────────────────────

	/**
	 * Every email and file that names a policy, newest first, by policy number (no_key). What the AI read wins over the
	 * rule parser. An email with only a billing account number goes to the policies seen with that account.
	 * shared: the email is about several policies and its amount is not split between them.
	 */
	public static function mentions() {
		if ( null !== self::$mentions ) {
			return self::$mentions;
		}
		$out      = array();
		$accounts = array(); // account number => policy keys
		$loose    = array(); // events with an account number only
		foreach ( is_wp_error( self::ready() ) ? array() : self::all() as $item ) {
			$f     = AJCore_Insurance_Store::unjson( $item['facts'] );
			$kind  = (string) $item['kind'];
			$amt   = null === $item['amount'] || '' === $item['amount'] ? null : (float) $item['amount'];
			$nos   = self::rule_nos( $f );
			$paid  = 'payment' === $kind;
			$day   = substr( (string) $item['received_at'], 0, 10 );
			$base  = array(
				'item_id'        => $item['id'],
				'source'         => (string) ( $item['source'] ?? 'email' ),
				'rentec'         => isset( $item['ref'] ) ? array( 'account' => $item['account'], 'file_id' => $item['file_id'] ) : null,
				'subject'        => (string) $item['subject'],
				'sender'         => (string) $item['sender'],
				'received_at'    => (string) $item['received_at'],
				'event'          => self::KIND_EVENTS[ $kind ] ?? 'other',
				'notice_date'    => $day,
				'amount_due'     => $paid ? null : $amt,
				'due_date'       => $paid ? '' : (string) $item['due_date'],
				'amount_paid'    => $paid ? $amt : null,
				'paid_date'      => $paid ? ( '' !== (string) $item['due_date'] ? (string) $item['due_date'] : $day ) : '',
				'receipt_no'     => '',
				'account_no'     => (string) ( $f['account_no'] ?? '' ),
				'cancel_date'    => 'cancel_notice' === $kind ? (string) $item['due_date'] : '',
				'carrier'        => (string) ( $f['carrier'] ?? '' ),
				'policy_no'      => '',
				'effective_date' => '',
				'expiry_date'    => '',
				'premium'        => null,
				'document_id'    => 0,
				'documents'      => self::documents( $item ),
				'shared'         => false,
			);
			$found = array();
			$empty = array();
			foreach ( $nos as $no ) {
				$one = 1 === count( $nos );
				$found[ self::no_key( $no ) ] = array_merge( $base, array( 'policy_no' => $no, 'effective_date' => $one ? (string) ( $f['term'][0] ?? '' ) : '', 'expiry_date' => $one ? (string) ( $f['term'][1] ?? '' ) : '' ) );
			}
			foreach ( ! empty( $item['read_at'] ) ? AJCore_Insurance_Store::unjson( $item['ai'] ) : array() as $p ) {
				$k = self::no_key( $p['policy_no'] ?? '' );
				$e = $found[ $k ] ?? $base;
				foreach ( array( 'policy_no', 'carrier', 'event', 'notice_date', 'amount_due', 'due_date', 'amount_paid', 'paid_date', 'receipt_no', 'account_no', 'cancel_date', 'effective_date', 'expiry_date', 'premium', 'document_id' ) as $c ) {
					if ( isset( $p[ $c ] ) && '' !== (string) $p[ $c ] && ! ( 'event' === $c && 'other' === $p[ $c ] ) ) {
						$e[ $c ] = $p[ $c ];
					}
				}
				if ( null !== $e['amount_paid'] && '' === $e['paid_date'] ) {
					$e['paid_date'] = $e['notice_date'];
				}
				if ( '' === $k ) {
					$empty[] = $e;
				} else {
					$found[ $k ] = $e;
				}
			}
			foreach ( array( 'amount_due', 'amount_paid' ) as $c ) { // the same amount on several policies is one amount for all of them
				$n = array_count_values( array_map( 'strval', array_filter( array_column( $found, $c ) ) ) );
				foreach ( $found as $k => $e ) {
					$found[ $k ]['shared'] = $e['shared'] || ( null !== $e[ $c ] && ( $n[ (string) $e[ $c ] ] ?? 0 ) > 1 );
					$e = $found[ $k ];
				}
			}
			foreach ( $found as $k => $e ) {
				$out[ $k ][] = $e;
				if ( '' !== $e['account_no'] ) {
					$accounts[ $e['account_no'] ][ $k ] = true;
				}
			}
			if ( ! $found ) {
				foreach ( $empty ? $empty : array( $base ) as $e ) {
					if ( '' !== $e['account_no'] ) {
						$loose[] = $e;
					}
				}
			}
		}
		foreach ( $loose as $e ) {
			$keys = array_keys( $accounts[ $e['account_no'] ] ?? array() );
			foreach ( $keys as $k ) {
				$out[ $k ][] = array_merge( $e, array( 'shared' => count( $keys ) > 1 ) );
			}
		}
		foreach ( $out as $k => $list ) {
			usort( $list, static function ( $a, $b ) {
				return strcmp( $b['notice_date'] . $b['received_at'], $a['notice_date'] . $a['received_at'] );
			} );
			$out[ $k ] = $list;
		}
		return self::$mentions = $out;
	}

	// ── calls ───────────────────────────────────────────────────────────────────

	/** Every email with its state and proposals. */
	public static function inbox() {
		$ok = self::ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$rows   = array_map( array( __CLASS__, 'out' ), self::all() );
		$counts = array();
		foreach ( $rows as $r ) {
			$counts[ $r['state'] ] = ( $counts[ $r['state'] ] ?? 0 ) + 1;
		}
		$s = AJCore_Mail_Pipelines::instance()->settings( self::PIPELINE );
		return array(
			'rows'     => $rows,
			'counts'   => (object) $counts,
			'mailbox'  => (string) $s['mailbox'],
			'last_run' => is_array( $s['last_run'] ) ? (string) ( $s['last_run']['at'] ?? '' ) : '',
			'auto'     => array(
				'on'   => ! empty( AJCore_Insurance_Store::settings()['auto_read'] ),
				'last' => self::auto_last(),
			),
		);
	}

	/** The last hourly AI read: at (UTC), read, failed, error; null before the first one. */
	private static function auto_last() {
		$v = get_option( self::AUTO_OPTION, null );
		return is_array( $v ) ? $v : null;
	}

	/** AJOps reports each hourly AI read here, also when there was nothing new. */
	public static function auto_run( array $b ) {
		update_option( self::AUTO_OPTION, array(
			'at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'read'   => max( 0, (int) ( $b['read'] ?? 0 ) ),
			'failed' => max( 0, (int) ( $b['failed'] ?? 0 ) ),
			'error'  => mb_substr( sanitize_text_field( is_scalar( $b['error'] ?? '' ) ? (string) ( $b['error'] ?? '' ) : '' ), 0, 300 ),
		), false );
		return self::auto_last();
	}

	/** Emails with a proposal ready to file or an alert, counted per tenant key / building key, for the boards. */
	public static function waiting() {
		$out = array();
		if ( is_wp_error( self::ready() ) ) {
			return $out;
		}
		foreach ( self::all() as $item ) {
			$props = self::proposals( $item );
			$state = self::state( $item, $props, self::to_read( $item, $props ) );
			if ( ! in_array( $state, array( 'ready', 'check', 'alert' ), true ) ) {
				continue;
			}
			$keys = array();
			foreach ( $props as $p ) {
				if ( 'alert' === $state || 'same' !== $p['action'] ) {
					$keys[ 'renters' === $p['grp'] ? $p['party_key'] : $p['property_key'] ] = true;
				}
			}
			unset( $keys[''] );
			foreach ( array_keys( $keys ) as $k ) {
				$out[ $k ] = ( $out[ $k ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/** Step 1: the email's text, PDFs and photos from Zoho. Files are stored once (same contents = same document). */
	public static function fetch( $id ) {
		$item = self::row( $id );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		if ( isset( $item['ref'] ) ) {
			return self::fetch_file( $item );
		}
		$zoho    = class_exists( 'AJCore_Zoho_Mail' ) ? AJCore_Zoho_Mail::instance() : null;
		$mailbox = (string) AJCore_Mail_Pipelines::instance()->settings( self::PIPELINE )['mailbox'];
		if ( ! $zoho || '' === $mailbox ) {
			return new WP_Error( 'ajcore_insurance_mail', 'Zoho Mail is not connected on this site.', array( 'status' => 409 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$m = $zoho->intake_message( (string) $item['message_id'], $mailbox, true );
		if ( is_wp_error( $m ) ) {
			return new WP_Error( 'ajcore_insurance_mail', $m->get_error_message(), array( 'status' => 424 ) );
		}
		$ids   = array();
		$notes = array();
		if ( '' !== (string) ( $m['attachments_error'] ?? '' ) ) {
			$notes[] = 'Files not listed: ' . $m['attachments_error'];
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$pics = array_filter( (array) ( $m['photos'] ?? array() ), static function ( $a ) {
			return ! (int) $a['size'] || (int) $a['size'] >= self::MIN_PHOTO; // smaller: a logo or icon from a signature
		} );
		$pdfs = array_merge( (array) ( $m['pdfs'] ?? array() ), array_values( $pics ) ); // PDFs first
		if ( count( $pdfs ) > self::MAX_FILES ) {
			$notes[] = 'Only the first ' . self::MAX_FILES . ' of ' . count( $pdfs ) . ' files were read';
		}
		foreach ( array_slice( $pdfs, 0, self::MAX_FILES ) as $a ) {
			if ( (int) $a['size'] > self::MAX_MAIL_FILE ) {
				$notes[] = $a['filename'] . ': too large (' . size_format( (int) $a['size'] ) . ', 25 MB maximum)';
				continue;
			}
			$bytes = $zoho->intake_attachment( (string) $item['message_id'], (string) $a['attachment_id'], $mailbox );
			$mime  = is_wp_error( $bytes ) ? '' : ( 0 === strpos( ltrim( (string) $bytes ), '%PDF' ) ? 'application/pdf' : AJCore_Zoho_Mail::photo_mime( $bytes ) );
			if ( '' === $mime || strlen( $bytes ) > self::MAX_MAIL_FILE ) {
				$notes[] = $a['filename'] . ( (int) $a['size'] ? ' (' . size_format( (int) $a['size'] ) . ')' : '' ) . ': ' . ( is_wp_error( $bytes ) ? $bytes->get_error_message() : ( '' === $mime ? 'not a readable PDF or photo' : 'too large' ) );
				continue;
			}
			if ( 'application/pdf' !== $mime && strlen( $bytes ) < self::MIN_PHOTO ) {
				continue;
			}
			$tmp = wp_tempnam( 'ajins' );
			file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$doc = AJCore_Insurance_Store::add_document(
				array( 'name' => (string) $a['filename'], 'tmp' => $tmp, 'size' => strlen( $bytes ), 'type' => $mime, 'ext' => array( 'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic' )[ $mime ] ),
				array( 'source' => 'email', 'source_ref' => 'mail:' . (int) $id, 'parse_status' => 'inbox', 'created_by' => $mailbox ) // "inbox": not listed under Uploads
			);
			wp_delete_file( $tmp ); // our own temporary copy
			if ( is_wp_error( $doc ) ) {
				$notes[] = $a['filename'] . ': ' . $doc->get_error_message();
			} else {
				$ids[] = (int) $doc;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		self::put( $id, array( 'docs' => wp_json_encode( $ids ), 'note' => mb_substr( implode( ' | ', $notes ), 0, 1000 ) ) );
		return self::fetched( $item, $ids, mb_substr( (string) $m['body_text'], 0, 20000 ), count( $notes ) ) + array( 'why' => mb_substr( implode( ' | ', $notes ), 0, 1000 ) );
	}

	/** Step 1 for a Rentec file: downloaded once, then read from our copy. */
	private static function fetch_file( array $item ) {
		foreach ( self::documents( $item ) as $d ) {
			if ( $d['here'] ) {
				return self::fetched( $item, array( $d['id'] ), '', 0 );
			}
		}
		if ( $item['bytes'] > AJCore_Insurance_Links::MAX_BYTES ) {
			return new WP_Error( 'ajcore_insurance_mail', 'The file is too large (15 MB maximum).', array( 'status' => 400 ) );
		}
		$bytes = apply_filters( 'ajcore_insurance_file_bytes', null, $item['account'], $item['file_id'] );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( 'ajins' );
		file_put_contents( $tmp, (string) $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$type = wp_check_filetype_and_ext( $tmp, sanitize_file_name( $item['subject'] ), AJCore_Insurance_Store::file_types() );
		$doc  = empty( $type['type'] ) || empty( $type['ext'] )
			? new WP_Error( 'ajcore_insurance_mail', 'Rentec did not return a readable PDF or photo.', array( 'status' => 424 ) )
			: AJCore_Insurance_Store::add_document(
				array( 'name' => $item['subject'], 'tmp' => $tmp, 'size' => strlen( (string) $bytes ), 'type' => $type['type'], 'ext' => $type['ext'] ),
				array( 'source' => 'rentec', 'source_ref' => $item['id'], 'parse_status' => 'inbox', 'created_by' => 'Rentec' )
			);
		wp_delete_file( $tmp ); // our own temporary copy
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		self::put( $item['id'], array( 'docs' => wp_json_encode( array( (int) $doc ) ) ) );
		self::$docs = null;
		return self::fetched( $item, array( (int) $doc ), '', 0 );
	}

	/** What AJOps needs to read an item: its text and stored files (with their text when already read once). */
	private static function fetched( array $item, array $ids, $text, $failed ) {
		$files = array();
		foreach ( $ids as $doc_id ) {
			$d       = AJCore_Insurance_Store::document( $doc_id );
			$files[] = array( 'id' => $doc_id, 'filename' => (string) $d['filename'], 'mime' => (string) $d['mime'], 'here' => '' !== AJCore_Insurance_Store::document_path( $d ), 'text' => (string) $d['text'] );
		}
		return array(
			'id'          => $item['id'],
			'source'      => (string) ( $item['source'] ?? 'email' ),
			'subject'     => (string) $item['subject'],
			'sender'      => (string) $item['sender'],
			'received_at' => (string) $item['received_at'],
			'text'        => $text,
			'documents'   => $files,
			'failed'      => $failed,
		);
	}

	private static function date( $v ) {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? (string) $v : '';
	}

	/** Cleans the policies AJOps read and matches each to a Rentec tenant / property (filter ajcore_insurance_match, AJCore-RA). */
	public static function clean( array $list, $sender = '' ) {
		$out = array();
		foreach ( array_slice( $list, 0, 10 ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$r = array();
			foreach ( array( 'carrier' => 128, 'policy_no' => 64, 'named_insured' => 191, 'address' => 255 ) as $k => $max ) {
				$r[ $k ] = mb_substr( sanitize_text_field( is_scalar( $p[ $k ] ?? '' ) ? (string) ( $p[ $k ] ?? '' ) : '' ), 0, $max );
			}
			$r['policy_type']    = isset( AJCore_Insurance_Store::TYPES[ (string) ( $p['policy_type'] ?? '' ) ] ) ? (string) $p['policy_type'] : '';
			$r['effective_date'] = self::date( $p['effective_date'] ?? '' );
			$r['no_fixed_expiry'] = true === ( $p['no_fixed_expiry'] ?? false );
			$r['expiry_date']     = $r['no_fixed_expiry'] ? '' : self::date( $p['expiry_date'] ?? '' );
			$r['vision_conflict'] = true === ( $p['vision_conflict'] ?? false );
			$r['extraction']      = in_array( $p['extraction'] ?? '', array( 'Text/OCR', 'Vision', 'Text/OCR + Vision', 'Text/OCR (vision unavailable)' ), true ) ? $p['extraction'] : '';
			foreach ( array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible' ) as $k ) {
				$r[ $k ] = isset( $p[ $k ] ) && is_numeric( $p[ $k ] ) && $p[ $k ] >= 0 ? round( (float) $p[ $k ], 2 ) : null;
			}
			$r['interested_party'] = true === ( $p['interested_party'] ?? false );
			// This email or paper itself, for the policy's history (self::mentions()).
			$r['event'] = in_array( $p['event'] ?? '', self::EVENTS, true ) ? (string) $p['event'] : '';
			foreach ( array( 'notice_date', 'due_date', 'paid_date', 'cancel_date' ) as $k ) {
				$r[ $k ] = self::date( $p[ $k ] ?? '' );
			}
			foreach ( array( 'amount_due', 'amount_paid' ) as $k ) {
				$r[ $k ] = isset( $p[ $k ] ) && is_numeric( $p[ $k ] ) && $p[ $k ] > 0 ? round( (float) $p[ $k ], 2 ) : null;
			}
			foreach ( array( 'receipt_no', 'account_no' ) as $k ) {
				$r[ $k ] = mb_substr( sanitize_text_field( is_scalar( $p[ $k ] ?? '' ) ? (string) ( $p[ $k ] ?? '' ) : '' ), 0, 64 );
			}
			$r['document_id']      = (int) ( $p['document_id'] ?? 0 );
			if ( '' === $r['policy_no'] && '' === $r['carrier'] && '' === $r['account_no'] ) { // only an account: mentions() finds its policies
				continue;
			}
			$hit              = (array) apply_filters( 'ajcore_insurance_match', array(), array( 'name' => $r['named_insured'], 'address' => $r['address'], 'email' => 'renters' === $r['policy_type'] ? (string) $sender : '' ) );
			$r['renter_id']   = (string) ( $hit['renter_id'] ?? '' );
			$r['property_id'] = (string) ( $hit['property_id'] ?? '' );
			$out[]            = $r;
		}
		return $out;
	}

	/** Fields staff can correct in the Inbox. */
	const EDIT_TEXT   = array( 'carrier', 'policy_no', 'named_insured', 'address', 'receipt_no', 'account_no' );
	const EDIT_DATE   = array( 'effective_date', 'expiry_date', 'notice_date', 'due_date', 'paid_date', 'cancel_date' );
	const EDIT_AMOUNT = array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible', 'amount_due', 'amount_paid' );

	private static function sender_email( array $item ) {
		return preg_match( '/[\w.+-]+@[\w.-]+\.\w+/', (string) $item['sender'], $m ) ? $m[0] : '';
	}

	/**
	 * Staff correct one field of what was read; tenant and property are matched again. body: field, value, index (place in
	 * "read"; -1 = a policy only the email's own text names, then proposal = its place in proposals).
	 */
	public static function edit( $id, array $b ) {
		$item = self::row( $id );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$bad = static function ( $text ) {
			return new WP_Error( 'ajcore_insurance_mail', $text, array( 'status' => 400 ) );
		};
		if ( empty( $item['read_at'] ) ) {
			return $bad( 'Read it with AI first.' );
		}
		$field = (string) ( $b['field'] ?? '' );
		$value = trim( is_scalar( $b['value'] ?? '' ) ? (string) ( $b['value'] ?? '' ) : '' );
		$list  = AJCore_Insurance_Store::unjson( $item['ai'] );
		$i     = (int) ( $b['index'] ?? -1 );
		if ( $i < 0 ) {
			$p = self::proposals( $item )[ (int) ( $b['proposal'] ?? -1 ) ] ?? null;
			if ( ! $p || -1 !== $p['src'] ) {
				return $bad( 'This policy changed. Reload the Inbox.' );
			}
			$i          = count( $list );
			$list[ $i ] = array_intersect_key( $p, array_flip( self::FIELDS ) );
		}
		if ( ! isset( $list[ $i ] ) ) {
			return $bad( 'This policy changed. Reload the Inbox.' );
		}
		if ( in_array( $field, self::EDIT_DATE, true ) ) {
			if ( '' !== $value && '' === self::date( $value ) ) {
				return $bad( 'Not a valid date.' );
			}
		} elseif ( in_array( $field, self::EDIT_AMOUNT, true ) ) {
			$value = str_replace( array( '$', ',', ' ' ), '', $value );
			if ( '' !== $value && ( ! is_numeric( $value ) || $value < 0 ) ) {
				return $bad( 'Not a valid amount.' );
			}
		} elseif ( ! in_array( $field, self::EDIT_TEXT, true ) ) {
			return $bad( 'This field cannot be edited.' );
		}
		$p                     = $list[ $i ];
		$p['edited']           = (array) ( $p['edited'] ?? array() );
		$p['edited'][ $field ] = $value;
		$new                   = self::with_edits( $p, $p['edited'], self::sender_email( $item ) );
		if ( ! $new ) {
			return $bad( 'Keep at least a policy number, company or account number.' );
		}
		$list[ $i ] = $new;
		if ( ! self::put( $id, array( 'ai' => wp_json_encode( $list ) ) ) ) {
			return new WP_Error( 'ajcore_insurance_mail', 'The change could not be saved.', array( 'status' => 500 ) );
		}
		self::$known    = null;
		self::$mentions = null;
		return self::out( self::row( $id ) );
	}

	/** One read policy with staff's corrections (field => value) on top, cleaned and matched. null = nothing left of it. */
	private static function with_edits( array $p, array $edited, $email ) {
		$p = array_merge( $p, $edited );
		if ( ! empty( $edited['expiry_date'] ) ) {
			$p['no_fixed_expiry'] = false;
		}
		if ( array_intersect( array_keys( $edited ), array( 'policy_no', 'effective_date', 'expiry_date' ) ) ) {
			$p['vision_conflict'] = false; // staff decided which reading is right
		}
		$out = self::clean( array( $p ), $email )[0] ?? null;
		return $out ? array_merge( $out, array( 'edited' => $edited ) ) : null;
	}

	/** Read again: staff's corrections stay. Matched by policy number, else when each read found one policy. */
	private static function keep_edits( array $list, array $old, $email ) {
		foreach ( $old as $o ) {
			$edited = (array) ( $o['edited'] ?? array() );
			if ( ! $edited ) {
				continue;
			}
			$at = 1 === count( $old ) && 1 === count( $list ) ? 0 : null;
			foreach ( $list as $n => $p ) {
				if ( '' !== $p['policy_no'] && self::no_key( $p['policy_no'] ) === self::no_key( $o['policy_no'] ?? '' ) ) {
					$at = $n;
					break;
				}
			}
			if ( null === $at ) {
				$list[] = $o;
			} else {
				$list[ $at ] = self::with_edits( $list[ $at ], $edited, $email ) ?? $list[ $at ];
			}
		}
		return $list;
	}

	private static function save_texts( $texts, array $allowed ) {
		$db = AJCore_Insurance_Store::db();
		foreach ( (array) $texts as $doc_id => $text ) {
			if ( in_array( (int) $doc_id, $allowed, true ) && is_string( $text ) && '' !== trim( $text ) ) {
				$db->update( AJCore_Insurance_Store::t( 'documents' ), array( 'text' => mb_substr( wp_check_invalid_utf8( $text, true ), 0, 200000 ) ), array( 'id' => (int) $doc_id ) );
			}
		}
	}

	/** Step 2: what AJOps read. body: policies[], texts { document id: text }, note, or error (the email stays to read). */
	public static function save_read( $id, array $b ) {
		$item = self::row( $id );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$ids = array_map( 'intval', AJCore_Insurance_Store::unjson( $item['docs'] ) );
		self::save_texts( $b['texts'] ?? array(), $ids );
		if ( ! empty( $b['error'] ) ) {
			self::put( $id, array( 'error' => mb_substr( sanitize_text_field( (string) $b['error'] ), 0, 255 ) ) );
			return self::out( self::row( $id ) );
		}
		$email = self::sender_email( $item );
		$list  = self::keep_edits( self::clean( (array) ( $b['policies'] ?? array() ), $email ), AJCore_Insurance_Store::unjson( $item['ai'] ), $email );
		foreach ( $list as &$p ) {
			$p['document_id'] = in_array( $p['document_id'], $ids, true ) ? $p['document_id'] : 0;
		}
		unset( $p );
		$note = trim( sanitize_text_field( is_scalar( $b['note'] ?? '' ) ? (string) ( $b['note'] ?? '' ) : '' ) );
		foreach ( $list as $p ) {
			if ( '' === $p['policy_no'] && '' !== $p['account_no'] && '' === $note && false === strpos( (string) $item['note'], 'billing account' ) ) {
				$note = 'Names only a billing account, no policy number';
			}
		}
		$note = '' === $note ? (string) $item['note'] : mb_substr( implode( ' | ', array_filter( array( (string) $item['note'], $note ) ) ), 0, 1000 );
		if ( ! self::put( $id, array( 'ai' => wp_json_encode( $list ), 'read_at' => AJCore_Insurance_Store::now(), 'error' => '', 'note' => $note ) ) ) {
			return new WP_Error( 'ajcore_insurance_mail', 'What was read could not be saved.', array( 'status' => 500 ) );
		}
		self::$known    = null;
		self::$mentions = null;
		$item = self::row( $id );
		foreach ( self::proposals( $item ) as $p ) { // the policy is already on file: its papers go on it
			if ( 'same' === $p['action'] ) {
				self::file_docs( $item, $p, $p['policy_id'] );
			}
		}
		self::$docs = null;
		return self::out( $item );
	}

	/** The proposal's own file; an email with one policy gives all its files. Files already on a policy stay there. */
	private static function file_docs( array $item, array $p, $policy_id ) {
		$pol = AJCore_Insurance_Store::policy( $policy_id );
		if ( ! $pol ) {
			return;
		}
		$ids = $p['document_id'] ? array( $p['document_id'] ) : ( 1 === count( AJCore_Insurance_Store::unjson( $item['ai'] ) ) ? AJCore_Insurance_Store::unjson( $item['docs'] ) : array() );
		foreach ( $ids as $doc_id ) {
			$d = AJCore_Insurance_Store::document( (int) $doc_id );
			if ( $d && ! (int) $d['policy_id'] ) {
				AJCore_Insurance_API::file_document( (int) $doc_id, $pol );
			}
		}
	}

	private static function file_one( array $item, array $p ) {
		if ( ! empty( $p['vision_conflict'] ) ) {
			return new WP_Error( 'ajcore_insurance_review', 'Review conflicting document values before filing.', array( 'status' => 409 ) );
		}
		if ( 'same' === $p['action'] ) {
			return $p['policy_id'];
		}
		if ( 'update' === $p['action'] ) {
			$in = $p['set'];
		} else {
			if ( '' === $p['grp'] || ( '' === $p['party_key'] && '' === $p['property_key'] && 'company' !== $p['matched'] ) ) {
				return new WP_Error( 'ajcore_insurance_mail', 'No tenant or property matched: open it and choose one.', array( 'status' => 400 ) );
			}
			$in = array_intersect_key( $p, array_flip( array_merge( self::FIELDS, array( 'grp', 'party_key', 'party_name', 'property_key', 'property_label' ) ) ) );
			$in['source'] = (string) ( $item['source'] ?? 'email' );
			$in['notes']  = sprintf( ( isset( $item['ref'] ) ? 'From Rentec file' : 'From email' ) . ' %s "%s".', substr( (string) $item['received_at'], 0, 10 ), $item['subject'] ) . ( '' !== $p['cancel_date'] ? ' Notice: coverage ends ' . $p['cancel_date'] . ' unless paid.' : '' );
		}
		$pol = AJCore_Insurance_Store::save_policy( $in, $p['policy_id'] );
		if ( is_wp_error( $pol ) ) {
			return $pol;
		}
		self::file_docs( $item, $p, (int) $pol['id'] );
		self::$index = null; // the next email or file sees this policy
		self::$docs  = null;
		return (int) $pol['id'];
	}

	/** Files one proposal (index) of one email. */
	public static function file( $id, $index ) {
		$item = self::row( $id );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		$p = self::proposals( $item )[ (int) $index ] ?? null;
		if ( ! $p ) {
			return new WP_Error( 'ajcore_insurance_mail', 'Nothing to file on this email.', array( 'status' => 400 ) );
		}
		$out = self::file_one( $item, $p );
		if ( ! is_wp_error( $out ) && 'create' === $p['action'] && '' === $p['policy_no'] ) {
			return self::done( $id, true ); // without a number it would be proposed, and filed, again
		}
		return is_wp_error( $out ) ? $out : self::out( self::row( $id ) );
	}

	/** Files every ready proposal, oldest email first (a renewal then moves the dates on). Stops after $budget seconds. */
	public static function file_ready( $budget = 20 ) {
		$ok = self::ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$t0  = microtime( true );
		$out = array( 'filed' => 0, 'left' => 0, 'errors' => array() );
		foreach ( array_reverse( self::all() ) as $item ) {
			$props = self::proposals( $item );
			if ( 'ready' !== self::state( $item, $props, false ) ) {
				continue;
			}
			if ( microtime( true ) - $t0 > $budget ) {
				$out['left']++;
				continue;
			}
			foreach ( array_keys( $props ) as $i ) {
				$p = self::proposals( $item )[ $i ]; // again: the one before may have filed the same policy
				if ( ! $p['ready'] ) {
					continue;
				}
				$res = self::file_one( $item, $p );
				if ( is_wp_error( $res ) ) {
					$out['errors'][] = $res->get_error_message();
				} else {
					$out['filed']++;
				}
			}
		}
		$out['errors'] = array_values( array_unique( $out['errors'] ) );
		return $out;
	}

	/** Staff settled the email themselves ($done true), or want it back. $ignore: its policies are not ours. */
	public static function done( $id, $done, $ignore = false ) {
		$item = self::row( $id );
		if ( is_wp_error( $item ) ) {
			return $item;
		}
		self::put( $id, array( 'done' => $ignore ? 'ignored' : ( $done ? 'done' : '' ), 'done_by' => $done ? AJCore_Insurance_Store::user_login() : '' ) );
		self::$known = null;
		return self::out( self::row( $id ) );
	}

	/** An uploaded document read by AJOps: its text and the policy found in it (prefills Create policy). */
	public static function save_document_read( $doc_id, array $b ) {
		$doc = AJCore_Insurance_Store::document( $doc_id );
		if ( ! $doc ) {
			return new WP_Error( 'ajcore_insurance_document', 'Document not found.', array( 'status' => 404 ) );
		}
		self::save_texts( $b['texts'] ?? array(), array( (int) $doc_id ) );
		$p = self::clean( (array) ( $b['policies'] ?? array() ) )[0] ?? array();
		if ( $p ) {
			$ix  = self::index();
			$ten = $ix['renter'][ $p['renter_id'] ] ?? null;
			$bld = $ix['building'][ $p['property_id'] ] ?? null;
			if ( $ten && ! in_array( $p['policy_type'], array( 'landlord', 'homeowners', 'property' ), true ) ) {
				$p += array( 'grp' => 'renters', 'party_key' => (string) $ten['key'], 'party_name' => (string) $ten['name'], 'property_key' => (string) $ten['property_key'], 'property_label' => (string) $ten['property_label'] );
			} elseif ( $bld && 'renters' !== $p['policy_type'] ) {
				$ok = (string) ( $bld['owner_key'] ?? '' );
				$us = in_array( $ok, $ix['ours'], true );
				$p += array( 'grp' => $us ? 'ours' : 'owners', 'party_key' => $us ? '' : $ok, 'party_name' => $us ? '' : (string) ( $ix['owner'][ $ok ]['name'] ?? '' ), 'property_key' => (string) $bld['key'], 'property_label' => (string) $bld['label'] );
			}
		}
		AJCore_Insurance_Store::db()->update( AJCore_Insurance_Store::t( 'documents' ), array( 'parsed' => wp_json_encode( (object) $p ) ), array( 'id' => (int) $doc_id ) );
		return AJCore_Insurance_Store::document_out( AJCore_Insurance_Store::document( $doc_id ) );
	}
}
