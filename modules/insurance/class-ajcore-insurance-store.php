<?php
/**
 * Insurance: storage, settings and shared helpers.
 *
 * Three groups of policies: ours (our own properties and companies), renters (tenants) and owners (owners of the
 * properties we manage). Tenants, owners and properties are not stored here: AJCore-RA supplies them from its local Rentec
 * copy through the `ajcore_insurance_parties` filter, and policies refer to them by key:
 *   party:    "renter:<account>:<renter_id>", "owner:<account>:<owner_id>"
 *   property: "<account>:<property_id>"
 *
 * Tables live in the shared portal DB (ajcore_get_portal_db(); local $wpdb when sharing is off), as Finance does.
 * Document files are stored on the site that received them (owner_site), in a private uploads folder that the web server
 * refuses to serve; staff read them only through the REST API. Upload links are handled by the Master (see
 * AJCore_Insurance_Links), so in practice every file is on the Master, which is also the site AJOps talks to.
 *
 * Plan: docs/architecture/insurance.md.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_Store {

	const OPTION        = 'ajcore_insurance';
	const SCHEMA_OPTION = 'ajcore_insurance_schema';
	const SCHEMA        = 3; // 2: aj_ins_mail, 3: aj_ins_files
	const GROUPS        = array( 'ours', 'renters', 'owners' );
	const FOLDER        = 'ajcore-insurance';

	/** Policy types staff can pick (value => label). Free text is not offered, so lists stay filterable. */
	const TYPES = array(
		'renters'      => 'Renters (HO4)',
		'homeowners'   => 'Homeowners (HO3)',
		'landlord'     => 'Landlord / dwelling fire',
		'condo'        => 'Condo (HO6)',
		'commercial'   => 'Commercial liability',
		'property'     => 'Commercial property',
		'workers_comp' => 'Workers comp',
		'auto'         => 'Auto',
		'umbrella'     => 'Umbrella',
		'other'        => 'Other',
	);

	public static function db() {
		if ( function_exists( 'ajcore_get_portal_db' ) ) {
			return ajcore_get_portal_db();
		}
		global $wpdb;
		return $wpdb;
	}

	public static function t( $name ) {
		return self::db()->prefix . 'aj_ins_' . $name;
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function site() {
		return untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) );
	}

	public static function user_login() {
		$u = wp_get_current_user();
		return $u && $u->exists() ? (string) $u->user_login : 'system';
	}

	public static function unjson( $v ) {
		$d = json_decode( (string) $v, true );
		return is_array( $d ) ? $d : array();
	}

	// ── settings (site-local option) ─────────────────────────────────────────────

	public static function defaults() {
		return array(
			'enabled'          => false,
			'expiring_days'    => 30,
			'min_liability'    => 0,     // renters: flag a policy below this liability limit; 0 = not checked
			'require_interest' => false, // renters: flag a policy that does not list us as interested party
			'link_site'        => '',      // default domain of upload links (it relays to the Master); '' = this site
			'link_sites'       => array(), // owner key => domain: tenants of that owner's properties, and the owner, get links on it
			'link_days'        => 60,    // a link works this long after the last email
			'from_email'       => 'insurance@intlord.com',
			'from_name'        => 'Insurance',
			'mail_profile'     => '',    // '' = the site's default (AJCore-RA supplies the Rentec vendor profile)
			'notify_email'     => '',    // '' = from_email
			'auto_read'        => false, // AJOps reads new insurance@ emails and their files with AI every hour; staff still file them
			'our_owners'       => array(), // owner party keys that are us: their properties are listed under Ours, not Owners
			'subject_renters'  => 'Renters insurance for {property}',
			'body_renters'     => "Hi {name},\n\nYour lease requires renters insurance. Please upload your current policy (the declarations page is enough) with the button below. No login is needed.\n\n{link}\n\nIf you do not have a policy yet, any insurer will do. Please list us as an interested party so we hear if it lapses.\n\nThank you.",
			'subject_owners'   => 'Insurance policy for {property}',
			'body_owners'      => "Hi {name},\n\nPlease upload the current insurance policy for {property} (the declarations page is enough) with the button below. No login is needed.\n\n{link}\n\nThank you.",
		);
	}

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
		$s['our_owners'] = array_values( array_filter( array_map( 'strval', (array) $s['our_owners'] ) ) );
		$s['link_sites'] = is_array( $s['link_sites'] ) ? $s['link_sites'] : array();
		return $s;
	}

	public static function save_settings( array $in ) {
		$cur = self::settings();
		foreach ( array( 'enabled', 'require_interest', 'auto_read' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = ! empty( $in[ $k ] ) && 'false' !== $in[ $k ];
			}
		}
		if ( array_key_exists( 'expiring_days', $in ) ) {
			$cur['expiring_days'] = max( 1, min( 180, (int) $in['expiring_days'] ) );
		}
		if ( array_key_exists( 'link_days', $in ) ) {
			$cur['link_days'] = max( 1, min( 365, (int) $in['link_days'] ) );
		}
		if ( array_key_exists( 'min_liability', $in ) ) {
			$cur['min_liability'] = max( 0, (int) $in['min_liability'] );
		}
		if ( array_key_exists( 'link_site', $in ) ) {
			$url              = esc_url_raw( trim( (string) $in['link_site'] ) );
			$cur['link_site'] = '' !== $url ? trailingslashit( $url ) : '';
		}
		foreach ( array( 'from_email', 'notify_email' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = sanitize_email( (string) $in[ $k ] );
			}
		}
		foreach ( array( 'from_name', 'mail_profile', 'subject_renters', 'subject_owners' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = sanitize_text_field( (string) $in[ $k ] );
			}
		}
		foreach ( array( 'body_renters', 'body_owners' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = sanitize_textarea_field( (string) $in[ $k ] );
			}
		}
		if ( isset( $in['link_sites'] ) && is_array( $in['link_sites'] ) ) {
			$sites = array();
			foreach ( $in['link_sites'] as $owner => $url ) {
				$url = esc_url_raw( trim( (string) $url ) );
				if ( preg_match( '/^owner:[\w-]+:\d+$/', (string) $owner ) && '' !== $url ) {
					$sites[ (string) $owner ] = trailingslashit( $url );
				}
			}
			$cur['link_sites'] = $sites;
		}
		if ( isset( $in['our_owners'] ) && is_array( $in['our_owners'] ) ) {
			$cur['our_owners'] = array_values( array_unique( array_filter( array_map( static function ( $k ) {
				return preg_match( '/^owner:[\w-]+:\d+$/', (string) $k ) ? (string) $k : '';
			}, $in['our_owners'] ) ) ) );
		}
		update_option( self::OPTION, $cur, false );
		return self::settings();
	}

	public static function enabled() {
		return ! empty( self::settings()['enabled'] );
	}

	/** Mail profile emails go through: the saved one, else the extension's choice, else the site default. */
	public static function mail_profile() {
		$p = (string) self::settings()['mail_profile'];
		if ( '' === $p ) {
			$p = (string) apply_filters( 'ajcore_insurance_mail_profile', '' );
		}
		if ( '' === $p && function_exists( 'ajcore_default_mail_profile' ) ) {
			$p = (string) ajcore_default_mail_profile( get_option( 'ajforms_settings', array() ) );
		}
		return $p;
	}

	/** Mail profile choices for Settings: key => label. */
	public static function mail_profiles() {
		$out = array( '' => 'Default' );
		if ( function_exists( 'ajcore_mail_profile_keys' ) && function_exists( 'ajcore_mail_profile_label' ) ) {
			$mail = get_option( 'ajforms_settings', array() );
			foreach ( ajcore_mail_profile_keys() as $key ) {
				$out[ $key ] = ajcore_mail_profile_label( $key, is_array( $mail ) ? $mail : array() );
			}
		}
		return $out;
	}

	// ── schema ───────────────────────────────────────────────────────────────────

	public static function ensure_schema() {
		static $done = false;
		if ( $done ) {
			return true;
		}
		$db = self::db();
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) >= self::SCHEMA && $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', self::t( 'files' ) ) ) ) {
			return $done = true;
		}
		$c   = $db->get_charset_collate();
		$sql = array(
			// One policy. party_key / property_key point at Rentec rows supplied by the extension (see the file header).
			'policies'  => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				grp VARCHAR(16) NOT NULL,
				party_key VARCHAR(64) NOT NULL DEFAULT '',
				party_name VARCHAR(191) NOT NULL DEFAULT '',
				property_key VARCHAR(64) NOT NULL DEFAULT '',
				property_label VARCHAR(255) NOT NULL DEFAULT '',
				carrier VARCHAR(128) NOT NULL DEFAULT '',
				policy_no VARCHAR(64) NOT NULL DEFAULT '',
				policy_type VARCHAR(32) NOT NULL DEFAULT '',
				named_insured VARCHAR(191) NOT NULL DEFAULT '',
				effective_date DATE NULL,
				expiry_date DATE NULL,
				premium DECIMAL(12,2) NULL,
				liability_limit DECIMAL(14,2) NULL,
				dwelling_limit DECIMAL(14,2) NULL,
				deductible DECIMAL(12,2) NULL,
				interested_party TINYINT(1) NOT NULL DEFAULT 0,
				cancelled_at DATE NULL,
				notes TEXT NULL,
				source VARCHAR(16) NOT NULL DEFAULT 'manual',
				external_id VARCHAR(128) NOT NULL DEFAULT '',
				data LONGTEXT NULL,
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				deleted_at DATETIME NULL,
				PRIMARY KEY (id),
				KEY grp (grp),
				KEY party (party_key),
				KEY property (property_key),
				KEY policy_no (policy_no),
				KEY expiry (expiry_date)",
			// One file: a policy PDF or photo. parse_status: pending (waiting in Uploads), inbox (came with an email, waits in Inbox), done (filed on a policy), not_policy.
			'documents' => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				policy_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				grp VARCHAR(16) NOT NULL DEFAULT '',
				party_key VARCHAR(64) NOT NULL DEFAULT '',
				party_name VARCHAR(191) NOT NULL DEFAULT '',
				property_key VARCHAR(64) NOT NULL DEFAULT '',
				property_label VARCHAR(255) NOT NULL DEFAULT '',
				link_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				source VARCHAR(16) NOT NULL DEFAULT 'staff',
				source_ref VARCHAR(191) NOT NULL DEFAULT '',
				filename VARCHAR(255) NOT NULL DEFAULT '',
				mime VARCHAR(64) NOT NULL DEFAULT '',
				bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
				sha256 CHAR(64) NOT NULL DEFAULT '',
				path VARCHAR(255) NOT NULL DEFAULT '',
				owner_site VARCHAR(191) NOT NULL DEFAULT '',
				submitted LONGTEXT NULL,
				text LONGTEXT NULL,
				parse_status VARCHAR(16) NOT NULL DEFAULT 'pending',
				parsed LONGTEXT NULL,
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				reviewed_at DATETIME NULL,
				reviewed_by VARCHAR(191) NOT NULL DEFAULT '',
				deleted_at DATETIME NULL,
				PRIMARY KEY (id),
				KEY policy (policy_id),
				KEY party (party_key),
				KEY status (parse_status),
				KEY sha (sha256)",
			// One private upload link per tenant or owner (sending again keeps the same link, so an older email still works).
			'links'     => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				token CHAR(40) NOT NULL,
				grp VARCHAR(16) NOT NULL,
				party_key VARCHAR(64) NOT NULL,
				party_name VARCHAR(191) NOT NULL DEFAULT '',
				property_key VARCHAR(64) NOT NULL DEFAULT '',
				property_label VARCHAR(255) NOT NULL DEFAULT '',
				email VARCHAR(255) NOT NULL DEFAULT '',
				site_url VARCHAR(255) NOT NULL DEFAULT '',
				subject VARCHAR(255) NOT NULL DEFAULT '',
				body TEXT NULL,
				sent_at DATETIME NULL,
				sent_by VARCHAR(191) NOT NULL DEFAULT '',
				send_count INT NOT NULL DEFAULT 0,
				uploaded_at DATETIME NULL,
				upload_count INT NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY token (token),
				UNIQUE KEY party (party_key)",
			// One insurance@ email (aj_mail_items row of the Mail Pipeline) and what was read from it and its files (AJCore_Insurance_Mail).
			'mail'      => "item_id BIGINT UNSIGNED NOT NULL,
				read_at DATETIME NULL,
				docs TEXT NULL,
				ai LONGTEXT NULL,
				error VARCHAR(255) NOT NULL DEFAULT '',
				note TEXT NULL,
				done VARCHAR(16) NOT NULL DEFAULT '',
				done_by VARCHAR(191) NOT NULL DEFAULT '',
				PRIMARY KEY (item_id)",
			// One insurance file stored in Rentec (ref "<account>-<file id>") and what was read from it. Same columns as "mail".
			'files'     => "ref VARCHAR(96) NOT NULL,
				read_at DATETIME NULL,
				docs TEXT NULL,
				ai LONGTEXT NULL,
				error VARCHAR(255) NOT NULL DEFAULT '',
				note TEXT NULL,
				done VARCHAR(16) NOT NULL DEFAULT '',
				done_by VARCHAR(191) NOT NULL DEFAULT '',
				PRIMARY KEY (ref)",
			'changes'   => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				policy_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				document_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				action VARCHAR(64) NOT NULL,
				detail LONGTEXT NULL,
				user_login VARCHAR(191) NOT NULL DEFAULT '',
				site VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY policy (policy_id)",
		);
		foreach ( $sql as $name => $cols ) {
			$db->query( 'CREATE TABLE IF NOT EXISTS `' . self::t( $name ) . "` ( {$cols} ) {$c}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		return $done = true;
	}

	public static function log( $action, $policy_id = 0, $document_id = 0, $detail = null ) {
		self::db()->insert( self::t( 'changes' ), array(
			'policy_id'   => (int) $policy_id,
			'document_id' => (int) $document_id,
			'action'      => substr( (string) $action, 0, 64 ),
			'detail'      => null === $detail ? null : wp_json_encode( $detail ),
			'user_login'  => self::user_login(),
			'site'        => self::site(),
			'created_at'  => self::now(),
		) );
	}

	// ── parties (from the extension) ─────────────────────────────────────────────

	/**
	 * Tenants, owners and properties, from AJCore-RA's local Rentec copy (never a live Rentec call):
	 *   tenants:    [ key, name, email, property_key, property_label, kind (residential|commercial), owner_key ]
	 *   owners:     [ key, name, email, properties: [ [ key, label ] ] ]
	 *   properties: [ key, label, owner_key ]
	 *   former:     [ key, name, property_key, property_label ]: tenants who moved out, with their last home
	 *   places:     [ key, label, building, multi ]: every home, building and unit; multi = a building with units
	 *   note:       why the lists are empty ('' when loaded)
	 */
	public static function parties() {
		static $p = null;
		if ( null === $p ) {
			$p = apply_filters( 'ajcore_insurance_parties', array( 'tenants' => array(), 'owners' => array(), 'properties' => array(), 'note' => 'No property system is connected (AJCore-RA with Rentec supplies tenants and owners).' ) );
			$p = is_array( $p ) ? $p : array();
			foreach ( array( 'tenants', 'owners', 'properties', 'former', 'places' ) as $k ) {
				$p[ $k ] = isset( $p[ $k ] ) && is_array( $p[ $k ] ) ? array_values( $p[ $k ] ) : array();
			}
			$p['note'] = isset( $p['note'] ) ? (string) $p['note'] : '';
		}
		return $p;
	}

	/** One tenant or owner by key: [ grp, key, name, email, property_key, property_label ] or null. */
	public static function party( $key ) {
		$p = self::parties();
		foreach ( $p['tenants'] as $t ) {
			if ( (string) $t['key'] === $key ) {
				return array( 'grp' => 'renters', 'key' => $key, 'name' => (string) $t['name'], 'email' => (string) $t['email'], 'property_key' => (string) $t['property_key'], 'property_label' => (string) $t['property_label'], 'owner_key' => (string) ( $t['owner_key'] ?? '' ) );
			}
		}
		foreach ( $p['owners'] as $o ) {
			if ( (string) $o['key'] === $key ) {
				$props = (array) ( $o['properties'] ?? array() );
				return array(
					'grp'            => 'owners',
					'key'            => $key,
					'owner_key'      => $key,
					'name'           => (string) $o['name'],
					'email'          => (string) $o['email'],
					'property_key'   => 1 === count( $props ) ? (string) $props[0]['key'] : '',
					'property_label' => implode( '; ', array_map( static function ( $x ) {
						return (string) $x['label'];
					}, $props ) ),
				);
			}
		}
		return null;
	}

	// ── policies ─────────────────────────────────────────────────────────────────

	/** active | expiring | expired | cancelled | no_date */
	public static function status( array $p ) {
		if ( ! empty( $p['cancelled_at'] ) ) {
			return 'cancelled';
		}
		if ( empty( $p['expiry_date'] ) ) {
			return 'no_date';
		}
		$today = current_time( 'Y-m-d' );
		if ( $p['expiry_date'] < $today ) {
			return 'expired';
		}
		$soon = gmdate( 'Y-m-d', strtotime( $today . ' +' . (int) self::settings()['expiring_days'] . ' days' ) );
		return $p['expiry_date'] <= $soon ? 'expiring' : 'active';
	}

	/** What is wrong with a renters policy against the settings (below minimum liability, not interested party). */
	public static function flags( array $p ) {
		$s   = self::settings();
		$out = array();
		if ( 'renters' === $p['grp'] ) {
			if ( (int) $s['min_liability'] > 0 && null !== $p['liability_limit'] && (float) $p['liability_limit'] < (int) $s['min_liability'] ) {
				$out[] = 'Liability below $' . number_format( (int) $s['min_liability'] );
			}
			if ( ! empty( $s['require_interest'] ) && empty( $p['interested_party'] ) ) {
				$out[] = 'Not listed as interested party';
			}
		}
		return $out;
	}

	public static function policy_out( array $p ) {
		foreach ( array( 'id' ) as $k ) {
			$p[ $k ] = (int) $p[ $k ];
		}
		foreach ( array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible' ) as $k ) {
			$p[ $k ] = null === $p[ $k ] ? null : (float) $p[ $k ];
		}
		$p['interested_party'] = ! empty( $p['interested_party'] );
		$p['status']           = self::status( $p );
		$p['flags']            = self::flags( $p );
		unset( $p['data'] );
		return $p;
	}

	public static function policy( $id ) {
		$db  = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'policies' ) . '` WHERE id = %d AND deleted_at IS NULL', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? $row : null;
	}

	/** Every live policy of a group (all groups when ''). */
	public static function policies( $grp = '' ) {
		$db  = self::db();
		$sql = 'SELECT * FROM `' . self::t( 'policies' ) . '` WHERE deleted_at IS NULL';
		if ( '' !== $grp ) {
			$sql .= $db->prepare( ' AND grp = %s', $grp );
		}
		return array_map( array( __CLASS__, 'policy_out' ), (array) $db->get_results( $sql . ' ORDER BY expiry_date DESC, id DESC', ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Creates or updates a policy from staff input. Only the fields present change.
	 *
	 * @return array|WP_Error The policy as policy_out().
	 */
	public static function save_policy( array $in, $id = 0 ) {
		$cur = $id ? self::policy( $id ) : null;
		if ( $id && ! $cur ) {
			return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
		}
		$row  = array();
		$text = array( 'party_name' => 191, 'property_label' => 255, 'carrier' => 128, 'policy_no' => 64, 'named_insured' => 191 );
		foreach ( $text as $k => $max ) {
			if ( array_key_exists( $k, $in ) ) {
				$row[ $k ] = mb_substr( sanitize_text_field( (string) $in[ $k ] ), 0, $max );
			}
		}
		if ( array_key_exists( 'grp', $in ) ) {
			if ( ! in_array( $in['grp'], self::GROUPS, true ) ) {
				return new WP_Error( 'ajcore_insurance_group', 'Group must be ours, renters or owners.', array( 'status' => 400 ) );
			}
			$row['grp'] = (string) $in['grp'];
		}
		foreach ( array( 'party_key', 'property_key' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$row[ $k ] = preg_match( '/^[\w:-]{0,64}$/', (string) $in[ $k ] ) ? (string) $in[ $k ] : '';
			}
		}
		if ( array_key_exists( 'policy_type', $in ) ) {
			$row['policy_type'] = isset( self::TYPES[ $in['policy_type'] ] ) ? (string) $in['policy_type'] : '';
		}
		foreach ( array( 'effective_date', 'expiry_date', 'cancelled_at' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$row[ $k ] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in[ $k ] ) ? (string) $in[ $k ] : null;
			}
		}
		foreach ( array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$v         = preg_replace( '/[^0-9.]/', '', (string) $in[ $k ] );
				$row[ $k ] = '' === $v ? null : round( (float) $v, 2 );
			}
		}
		if ( array_key_exists( 'interested_party', $in ) ) {
			$row['interested_party'] = ! empty( $in['interested_party'] ) && 'false' !== $in['interested_party'] ? 1 : 0;
		}
		if ( array_key_exists( 'notes', $in ) ) {
			$row['notes'] = sanitize_textarea_field( (string) $in['notes'] );
		}
		// A tenant or owner picked by key: fill the name and property from the party list when not given.
		if ( ! empty( $row['party_key'] ) && ( $party = self::party( $row['party_key'] ) ) ) {
			$row['party_name'] = $row['party_name'] ?? $party['name'];
			if ( ! array_key_exists( 'property_key', $row ) || '' === $row['property_key'] ) {
				$row['property_key']   = $party['property_key'];
				$row['property_label'] = $row['property_label'] ?? $party['property_label'];
			}
		}
		$db = self::db();
		if ( $cur ) {
			$row['updated_at'] = self::now();
			$db->update( self::t( 'policies' ), $row, array( 'id' => (int) $id ) );
			self::log( 'policy_update', $id, 0, array_keys( $row ) );
		} else {
			if ( empty( $row['grp'] ) ) {
				return new WP_Error( 'ajcore_insurance_group', 'Group must be ours, renters or owners.', array( 'status' => 400 ) );
			}
			$row['source']     = isset( $in['source'] ) ? substr( sanitize_key( (string) $in['source'] ), 0, 16 ) : 'manual';
			$row['created_by'] = self::user_login();
			$row['created_at'] = self::now();
			$row['updated_at'] = $row['created_at'];
			$db->insert( self::t( 'policies' ), $row );
			$id = (int) $db->insert_id;
			if ( ! $id ) {
				return new WP_Error( 'ajcore_insurance_policy', 'The policy could not be saved.', array( 'status' => 500 ) );
			}
			self::log( 'policy_create', $id );
		}
		return self::policy_out( self::policy( $id ) );
	}

	// ── documents (files) ────────────────────────────────────────────────────────

	/** Private folder for document files, created with "deny all" rules on first use. */
	public static function dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . self::FOLDER;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	/** Allowed file types: extension pattern => mime. */
	public static function file_types() {
		return array( 'pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic' );
	}

	/**
	 * Saves one uploaded file as a document. $file: name, tmp (an uploaded file, or any readable path when $moved_ok),
	 * type, ext, size. $meta: grp, party_key, party_name, property_key, property_label, policy_id, link_id, source,
	 * source_ref, submitted (array).
	 *
	 * @return int|WP_Error Document ID. A file already stored (same SHA-256, not deleted) returns the existing ID.
	 */
	public static function add_document( array $file, array $meta ) {
		$sha = hash_file( 'sha256', $file['tmp'] );
		if ( ! $sha ) {
			return new WP_Error( 'ajcore_insurance_file', 'The file could not be read.', array( 'status' => 400 ) );
		}
		$db   = self::db();
		$have = (int) $db->get_var( $db->prepare( 'SELECT id FROM `' . self::t( 'documents' ) . '` WHERE sha256 = %s AND deleted_at IS NULL LIMIT 1', $sha ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $have ) {
			return $have;
		}
		$sub  = gmdate( 'Y/m' );
		$dir  = self::dir() . '/' . $sub;
		wp_mkdir_p( $dir );
		$name = bin2hex( random_bytes( 16 ) ) . '.' . strtolower( (string) $file['ext'] ); // unguessable: these are private papers
		$dest = $dir . '/' . $name;
		$ok   = is_uploaded_file( $file['tmp'] ) ? move_uploaded_file( $file['tmp'], $dest ) : copy( $file['tmp'], $dest );
		if ( ! $ok ) {
			return new WP_Error( 'ajcore_insurance_file', 'The file could not be stored.', array( 'status' => 500 ) );
		}
		$db->insert( self::t( 'documents' ), array(
			'policy_id'      => (int) ( $meta['policy_id'] ?? 0 ),
			'grp'            => (string) ( $meta['grp'] ?? '' ),
			'party_key'      => (string) ( $meta['party_key'] ?? '' ),
			'party_name'     => mb_substr( (string) ( $meta['party_name'] ?? '' ), 0, 191 ),
			'property_key'   => (string) ( $meta['property_key'] ?? '' ),
			'property_label' => mb_substr( (string) ( $meta['property_label'] ?? '' ), 0, 255 ),
			'link_id'        => (int) ( $meta['link_id'] ?? 0 ),
			'source'         => (string) ( $meta['source'] ?? 'staff' ),
			'source_ref'     => mb_substr( (string) ( $meta['source_ref'] ?? '' ), 0, 191 ),
			'filename'       => mb_substr( sanitize_file_name( (string) $file['name'] ), 0, 255 ),
			'mime'           => (string) $file['type'],
			'bytes'          => (int) $file['size'],
			'sha256'         => $sha,
			'path'           => $sub . '/' . $name,
			'owner_site'     => self::site(),
			'submitted'      => empty( $meta['submitted'] ) ? null : wp_json_encode( $meta['submitted'] ),
			'parse_status'   => ! empty( $meta['policy_id'] ) ? 'done' : (string) ( $meta['parse_status'] ?? 'pending' ),
			'created_by'     => (string) ( $meta['created_by'] ?? self::user_login() ),
			'created_at'     => self::now(),
		) );
		$id = (int) $db->insert_id;
		if ( ! $id ) {
			@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			return new WP_Error( 'ajcore_insurance_file', 'The document could not be saved.', array( 'status' => 500 ) );
		}
		self::log( 'document_add', (int) ( $meta['policy_id'] ?? 0 ), $id, array( 'source' => $meta['source'] ?? 'staff' ) );
		return $id;
	}

	public static function document( $id ) {
		$db  = self::db();
		$row = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'documents' ) . '` WHERE id = %d AND deleted_at IS NULL', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? $row : null;
	}

	public static function document_out( array $d ) {
		return array(
			'id'             => (int) $d['id'],
			'policy_id'      => (int) $d['policy_id'],
			'grp'            => (string) $d['grp'],
			'party_key'      => (string) $d['party_key'],
			'party_name'     => (string) $d['party_name'],
			'property_key'   => (string) $d['property_key'],
			'property_label' => (string) $d['property_label'],
			'source'         => (string) $d['source'],
			'filename'       => (string) $d['filename'],
			'mime'           => (string) $d['mime'],
			'bytes'          => (int) $d['bytes'],
			'owner_site'     => (string) $d['owner_site'],
			'here'           => (string) $d['owner_site'] === self::site(),
			'submitted'      => self::unjson( $d['submitted'] ),
			'parsed'         => (object) self::unjson( $d['parsed'] ),
			'parse_status'   => (string) $d['parse_status'],
			'created_by'     => (string) $d['created_by'],
			'created_at'     => (string) $d['created_at'],
			'reviewed_at'    => $d['reviewed_at'],
		);
	}

	/** Absolute path of a document's file on this site, or '' when it is stored elsewhere or missing. */
	public static function document_path( array $d ) {
		if ( (string) $d['owner_site'] !== self::site() || '' === (string) $d['path'] || false !== strpos( (string) $d['path'], '..' ) ) {
			return '';
		}
		$path = self::dir() . '/' . $d['path'];
		return is_file( $path ) ? $path : '';
	}
}
