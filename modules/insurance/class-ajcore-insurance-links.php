<?php
/**
 * Insurance upload links: one private, no-login link per tenant or owner, emailed by staff from AJOps.
 *
 *  - The link reads the domain set for the property owner in Settings → Insurance (a tenant: the owner of their unit), else
 *    the default link site, else this site; ?ajins=<token>. Domains are settings, never code. That site relays the request to
 *    the Master through AJCore_Page_Relay, and the Master shows the page and stores the files, so AJOps (which talks to
 *    the Master) can open them. On a site without the shared DB the page is served where it is.
 *  - Staff see and may edit the email before it goes out (same idea as the vendor work-order email). It goes from the
 *    insurance mailbox through the chosen mail profile, so it appears in the Email Log.
 *  - Sending again keeps the same link, so an older email still works. A link stops working link_days after the last send.
 *  - Opening the link never changes anything (mail scanners open links): only submitting the form does.
 *  - Each uploaded file becomes a document waiting for review (Insurance → Uploads in AJOps); staff are emailed.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_Links {

	const PARAM     = 'ajins';
	const MAX_FILES = 4;
	const DAILY_CAP = 20;
	const MAX_BYTES = 15728640; // 15 MB each

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 0 );
		add_filter( 'ajcore_relay_routes', array( __CLASS__, 'relay_route' ) );
	}

	public static function relay_route( $routes ) {
		$routes[ self::PARAM ] = array( 'saved' );
		return $routes;
	}

	private static function t() {
		return AJCore_Insurance_Store::t( 'links' );
	}

	public static function link_for( $party_key ) {
		$db = AJCore_Insurance_Store::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t() . '` WHERE party_key = %s', $party_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function url( $link_or_token, $site = '' ) {
		$token = is_object( $link_or_token ) ? $link_or_token->token : (string) $link_or_token;
		$site  = '' !== $site ? $site : ( is_object( $link_or_token ) && '' !== (string) $link_or_token->site_url ? $link_or_token->site_url : self::site_url( is_object( $link_or_token ) ? (string) $link_or_token->party_key : '' ) );
		return add_query_arg( self::PARAM, $token, trailingslashit( $site ) );
	}

	/** Domain for a party's link: the site set for its owner (a tenant: the owner of their unit), else the default, else this site. */
	private static function site_url( $party_key = '', $fallback = true ) {
		$s     = AJCore_Insurance_Store::settings();
		$party = '' !== (string) $party_key ? AJCore_Insurance_Store::party( (string) $party_key ) : null;
		$owner = $party ? (string) ( $party['owner_key'] ?? ( 'owners' === $party['grp'] ? $party['key'] : '' ) ) : ''; // an owner's own link: its own site
		if ( '' !== $owner && ! empty( $s['link_sites'][ $owner ] ) ) {
			return (string) $s['link_sites'][ $owner ];
		}
		if ( '' !== (string) $s['link_site'] ) {
			return (string) $s['link_site'];
		}
		return $fallback ? home_url( '/' ) : '';
	}

	/** Why a party has no link site yet (none set for its owner and no default), or '' when it has one. Send refuses then. */
	private static function site_missing( array $party ) {
		if ( '' !== self::site_url( (string) $party['key'], false ) ) {
			return '';
		}
		$owner = (string) ( $party['owner_key'] ?? ( 'owners' === $party['grp'] ? $party['key'] : '' ) );
		$name  = '';
		foreach ( AJCore_Insurance_Store::parties()['owners'] as $o ) {
			if ( (string) $o['key'] === $owner ) {
				$name = (string) $o['name'];
			}
		}
		return 'No link site set' . ( '' !== $name ? ' for ' . $name : '' ) . '. Set it in Settings → Insurance (Owners, or Default link site).';
	}

	/** Every link, by party key, for the lists: sent_at, send_count, uploaded_at, upload_count, email. */
	public static function all() {
		$db  = AJCore_Insurance_Store::db();
		$out = array();
		foreach ( (array) $db->get_results( 'SELECT party_key, email, sent_at, sent_by, send_count, uploaded_at, upload_count FROM `' . self::t() . '`', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ $r['party_key'] ] = array(
				'email'        => (string) $r['email'],
				'sent_at'      => $r['sent_at'],
				'sent_by'      => (string) $r['sent_by'],
				'send_count'   => (int) $r['send_count'],
				'uploaded_at'  => $r['uploaded_at'],
				'upload_count' => (int) $r['upload_count'],
			);
		}
		return $out;
	}

	// ── Email ───────────────────────────────────────────────────────────────────

	/** Tokens for a party's email. {link} is replaced with the URL in the text, and becomes a button in the HTML. */
	/** First name, skipping Rentec's placeholders (FNU = first name unknown, LNU, NFN, NMN). */
	private static function first_name( $full ) {
		foreach ( preg_split( '/\s+/', trim( (string) $full ) ) as $w ) {
			if ( '' !== $w && ! in_array( strtolower( trim( $w, '.,' ) ), array( 'fnu', 'lnu', 'nfn', 'nmn', 'unknown' ), true ) ) {
				return trim( $w, ',' );
			}
		}
		return '';
	}

	/** Everyone the email goes to: a tenant brings every tenant at the same property (renters rows are one per property). */
	private static function household( array $party ) {
		$out = array( $party );
		if ( 'renters' === $party['grp'] && '' !== (string) $party['property_key'] ) {
			foreach ( AJCore_Insurance_Store::parties()['tenants'] as $t ) {
				if ( (string) $t['property_key'] === (string) $party['property_key'] && (string) $t['key'] !== (string) $party['key'] ) {
					$out[] = $t;
				}
			}
		}
		return $out;
	}

	private static function tokens( array $party, $url ) {
		$people = self::household( $party );
		$firsts = array_values( array_unique( array_filter( array_map( static function ( $x ) {
			return self::first_name( $x['name'] );
		}, $people ) ) ) );
		$last   = array_pop( $firsts );
		$names  = $firsts ? implode( ', ', $firsts ) . ' and ' . $last : (string) $last;
		return array(
			'{name}'     => '' !== $names ? $names : 'there',
			'{fullname}' => implode( ', ', array_map( static function ( $x ) {
				return (string) $x['name'];
			}, $people ) ),
			'{property}' => '' !== (string) $party['property_label'] ? (string) $party['property_label'] : 'your property',
			'{link}'     => $url,
			'{days}'     => (string) (int) AJCore_Insurance_Store::settings()['link_days'],
		);
	}

	/**
	 * The email as staff will see it in AJOps before sending: to, subject, body (plain text with the link in it), url.
	 *
	 * @return array|WP_Error
	 */
	public static function preview( $party_key ) {
		$party = AJCore_Insurance_Store::party( $party_key );
		if ( ! $party ) {
			return new WP_Error( 'ajcore_insurance_party', 'Tenant or owner not found in the Rentec copy.', array( 'status' => 404 ) );
		}
		$s    = AJCore_Insurance_Store::settings();
		$link = self::link_for( $party_key );
		$url  = self::url( $link ? $link->token : str_repeat( '0', 40 ), self::site_url( $party_key ) ); // the real token is made on the first send
		$tok  = self::tokens( $party, $url );
		$grp  = 'owners' === $party['grp'] ? 'owners' : 'renters';
		return array(
			'party'      => $party,
			'to'         => self::household_emails( $party ),
			'warning'    => self::site_missing( $party ),
			'subject'    => strtr( (string) $s[ 'subject_' . $grp ], $tok ),
			'body'       => strtr( (string) $s[ 'body_' . $grp ], $tok ),
			'url'        => $url,
			'from_email' => (string) $s['from_email'],
			'from_name'  => (string) $s['from_name'],
			'last'       => $link ? array( 'sent_at' => $link->sent_at, 'sent_by' => $link->sent_by, 'send_count' => (int) $link->send_count, 'uploaded_at' => $link->uploaded_at ) : null,
		);
	}

	/** The party's email(s); for a tenant, every tenant at the same property. */
	private static function household_emails( array $party ) {
		$raw = array_map( static function ( $x ) {
			return (string) $x['email'];
		}, self::household( $party ) );
		return array_values( array_unique( array_filter( preg_split( '/[;, ]+/', strtolower( implode( ',', $raw ) ) ), 'is_email' ) ) );
	}

	/**
	 * Sends the link. $to: addresses; $subject / $body as edited by staff. The placeholder URL from the preview is swapped
	 * for the real one, so staff may move it but must keep it.
	 *
	 * @return array|WP_Error The link's state.
	 */
	public static function send( $party_key, array $to, $subject, $body ) {
		$party = AJCore_Insurance_Store::party( $party_key );
		if ( ! $party ) {
			return new WP_Error( 'ajcore_insurance_party', 'Tenant or owner not found in the Rentec copy.', array( 'status' => 404 ) );
		}
		$to = array_values( array_unique( array_filter( array_map( 'sanitize_email', $to ), 'is_email' ) ) );
		if ( ! $to ) {
			return new WP_Error( 'ajcore_insurance_to', 'Enter an email address.', array( 'status' => 400 ) );
		}
		$subject = trim( sanitize_text_field( (string) $subject ) );
		$body    = trim( sanitize_textarea_field( (string) $body ) );
		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'ajcore_insurance_text', 'Subject and message are required.', array( 'status' => 400 ) );
		}
		$missing = self::site_missing( $party );
		if ( '' !== $missing ) {
			return new WP_Error( 'ajcore_insurance_site', $missing, array( 'status' => 400 ) );
		}
		$db   = AJCore_Insurance_Store::db();
		$link = self::link_for( $party_key );
		if ( ! $link ) {
			$db->insert( self::t(), array(
				'token'      => bin2hex( random_bytes( 20 ) ),
				'grp'        => $party['grp'],
				'party_key'  => $party_key,
				'created_at' => AJCore_Insurance_Store::now(),
			) );
			$link = self::link_for( $party_key );
			if ( ! $link ) {
				return new WP_Error( 'ajcore_insurance_link', 'The upload link could not be created.', array( 'status' => 500 ) );
			}
		}
		$site = self::site_url( $party_key ); // the account may have a new domain since the last send: same link, new address
		$url  = self::url( $link->token, $site );
		$body = str_replace( self::url( str_repeat( '0', 40 ), $site ), $url, $body );
		if ( false === strpos( $body, $url ) ) {
			$body .= "\n\n" . $url;
		}
		$prev = array( 'sent_at' => $link->sent_at );
		$now  = AJCore_Insurance_Store::now();
		// Live before the email goes out, so the link works the moment it arrives.
		$db->update( self::t(), array(
			'party_name'     => mb_substr( (string) $party['name'], 0, 191 ),
			'property_key'   => (string) $party['property_key'],
			'property_label' => mb_substr( (string) $party['property_label'], 0, 255 ),
			'email'          => mb_substr( implode( ', ', $to ), 0, 255 ),
			'site_url'       => $site,
			'subject'        => mb_substr( $subject, 0, 255 ),
			'body'           => $body,
			'sent_at'        => $now,
		), array( 'id' => (int) $link->id ) );
		$sent = self::mail( $to, $subject, $body, $url );
		if ( is_wp_error( $sent ) ) {
			$db->update( self::t(), $prev, array( 'id' => (int) $link->id ) );
			return $sent;
		}
		$db->query( $db->prepare( 'UPDATE `' . self::t() . '` SET send_count = send_count + 1, sent_by = %s WHERE id = %d', AJCore_Insurance_Store::user_login(), (int) $link->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		AJCore_Insurance_Store::log( 'link_sent', 0, 0, array( 'party' => $party_key, 'to' => $to ) );
		return self::all()[ $party_key ] ?? array();
	}

	/** Plain text → simple HTML: one block per paragraph, the link line as a button. @return true|WP_Error */
	private static function mail( array $to, $subject, $body, $url ) {
		$s    = AJCore_Insurance_Store::settings();
		$html = '';
		foreach ( preg_split( '/\n\s*\n/', str_replace( "\r\n", "\n", $body ) ) as $para ) {
			$para = trim( $para );
			if ( $para === $url ) {
				$html .= '<div style="margin:4px 0 18px"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#15803d;color:#ffffff;text-decoration:none;font-weight:bold;font-size:16px;padding:12px 24px;border-radius:6px">Upload policy</a></div>';
				continue;
			}
			$html .= '<p style="margin:0 0 14px">' . nl2br( make_clickable( esc_html( $para ) ) ) . '</p>';
		}
		$html    = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
			. '<body style="margin:0;padding:16px;background:#ffffff"><div style="max-width:560px;font:16px/1.5 Arial,Helvetica,sans-serif;color:#1f2937">' . $html . '</div></body></html>';
		$from    = is_email( $s['from_email'] ) ? (string) $s['from_email'] : '';
		$name    = '' !== (string) $s['from_name'] ? (string) $s['from_name'] : get_bloginfo( 'name' );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( $from ) {
			$headers[] = 'Reply-To: ' . $name . ' <' . $from . '>';
		}
		$plain   = static function ( $phpmailer ) use ( $body ) {
			$phpmailer->AltBody = $body;
		};
		$reason  = '';
		$capture = static function ( $error ) use ( &$reason ) {
			$reason = function_exists( 'ajcore_mail_error_detail' ) ? ajcore_mail_error_detail( $error ) : ( is_wp_error( $error ) ? $error->get_error_message() : '' );
		};
		$kit = null;
		if ( class_exists( 'AJForms_Admin' ) ) {
			$admin = AJForms_Admin::$instance ? AJForms_Admin::$instance : new AJForms_Admin();
			$kit   = method_exists( $admin, 'get_email_toolkit' ) ? $admin->get_email_toolkit() : null;
		}
		add_action( 'wp_mail_failed', $capture, 5 );
		add_action( 'phpmailer_init', $plain, 5 );
		$ok = $kit
			? (bool) $kit['send']( $to, $subject, $html, $headers, $from, $name, AJCore_Insurance_Store::mail_profile() )
			: (bool) wp_mail( $to, $subject, $html, array_merge( $headers, $from ? array( 'From: ' . $name . ' <' . $from . '>' ) : array() ) );
		remove_action( 'wp_mail_failed', $capture, 5 );
		remove_action( 'phpmailer_init', $plain, 5 );
		if ( $ok ) {
			return true;
		}
		return new WP_Error( 'ajcore_insurance_mail', 'Not sent from ' . ( $from ? $from : 'the site' ) . '. ' . ( '' !== $reason ? wp_strip_all_tags( $reason ) : 'No reason given.' ), array( 'status' => 424 ) ); // not 5xx: the live proxy replaces those bodies
	}

	private static function notify_staff( $link, array $lines ) {
		$s  = AJCore_Insurance_Store::settings();
		$to = is_email( $s['notify_email'] ) ? $s['notify_email'] : $s['from_email'];
		if ( is_email( $to ) ) {
			wp_mail( $to, 'Insurance uploaded: ' . $link->party_name, $link->party_name . ( '' !== (string) $link->property_label ? ' (' . $link->property_label . ')' : '' ) . "\n\n- " . implode( "\n- ", $lines ) . "\n\nReview it in AJOps under Insurance → Uploads." );
		}
	}

	// ── Public page ─────────────────────────────────────────────────────────────

	private static function is_master() {
		if ( ! function_exists( 'ajcore_is_shared_db_enabled' ) || ! ajcore_is_shared_db_enabled() ) {
			return true; // single site: serve here
		}
		return function_exists( 'ajcore_is_stripe_sync_owner' ) && ajcore_is_stripe_sync_owner();
	}

	public static function maybe_render() {
		// phpcs:disable WordPress.Security.NonceVerification -- no login: the unguessable token is the credential.
		if ( ! isset( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) ) {
			return;
		}
		if ( ! self::is_master() ) {
			return; // AJCore_Page_Relay answers with the Master's page
		}
		self::page_headers();
		$token = sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) );
		$link  = null;
		if ( 40 === strlen( $token ) && AJCore_Insurance_Store::enabled() ) {
			AJCore_Insurance_Store::ensure_schema();
			$db   = AJCore_Insurance_Store::db();
			$link = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t() . '` WHERE token = %s AND sent_at IS NOT NULL', $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$days = (int) AJCore_Insurance_Store::settings()['link_days'];
		if ( ! $link || strtotime( $link->sent_at . ' UTC' ) < time() - $days * DAY_IN_SECONDS ) {
			status_header( 404 );
			self::render_shell( 'Insurance upload', '<div class="card"><h1>This link is no longer active</h1><p>Please reply to the email you received and we will send you a new one.</p></div>' );
			exit;
		}
		$error = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$error = self::handle_post( $link, wp_unslash( $_POST ) );
			if ( '' === $error ) {
				wp_redirect( add_query_arg( 'saved', '1', self::url( $link ) ), 303 ); // phpcs:ignore WordPress.Security.SafeRedirect -- our own link, maybe on the relay site
				exit;
			}
		}
		self::render_page( $link, $error, isset( $_GET['saved'] ) );
		// phpcs:enable
		exit;
	}

	private static function page_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'private insurance link' );
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-AJCore-Page: 1' ); // tells a relaying site this is the real page (AJCore_Page_Relay)
	}

	/** @return string Error message, or '' when saved. */
	private static function handle_post( $link, array $post ) {
		if ( ! $post ) {
			return 'The files are too large to send together. Please send one at a time.'; // PHP drops the whole form past post_max_size
		}
		if ( ! empty( $post['relay_upload_error'] ) && is_string( $post['relay_upload_error'] ) ) {
			return sanitize_file_name( $post['relay_upload_error'] ) . ' did not upload (15 MB maximum). Please choose your files again.';
		}
		$files = self::collect_uploads();
		if ( is_string( $files ) ) {
			return $files;
		}
		if ( ! $files ) {
			return 'Please choose a file to upload.';
		}
		$db    = AJCore_Insurance_Store::db();
		$today = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM `' . AJCore_Insurance_Store::t( 'documents' ) . '` WHERE link_id = %d AND created_at > %s', (int) $link->id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $today + count( $files ) > self::DAILY_CAP ) {
			return 'Too many files today. Please reply to our email instead.';
		}
		$submitted = array_filter( array(
			'carrier'   => mb_substr( sanitize_text_field( (string) ( $post['carrier'] ?? '' ) ), 0, 128 ),
			'policy_no' => mb_substr( sanitize_text_field( (string) ( $post['policy_no'] ?? '' ) ), 0, 64 ),
			'expiry'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $post['expiry'] ?? '' ) ) ? (string) $post['expiry'] : '',
			'note'      => mb_substr( sanitize_textarea_field( (string) ( $post['note'] ?? '' ) ), 0, 1000 ),
		) );
		$saved  = 0;
		$failed = array();
		foreach ( $files as $file ) {
			$id = AJCore_Insurance_Store::add_document( $file, array(
				'grp'            => (string) $link->grp,
				'party_key'      => (string) $link->party_key,
				'party_name'     => (string) $link->party_name,
				'property_key'   => (string) $link->property_key,
				'property_label' => (string) $link->property_label,
				'link_id'        => (int) $link->id,
				'source'         => 'link',
				'source_ref'     => 'link:' . (int) $link->id,
				'submitted'      => $submitted,
				'created_by'     => 'upload link',
			) );
			if ( is_wp_error( $id ) ) {
				$failed[] = $file['name'];
			} else {
				$saved++;
			}
		}
		if ( $saved ) {
			$db->query( $db->prepare( 'UPDATE `' . self::t() . '` SET uploaded_at = %s, upload_count = upload_count + %d WHERE id = %d', AJCore_Insurance_Store::now(), $saved, (int) $link->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$lines = array( $saved . ' file(s) uploaded' );
			foreach ( array( 'carrier' => 'Insurer', 'policy_no' => 'Policy #', 'expiry' => 'Expires', 'note' => 'Note' ) as $k => $label ) {
				if ( ! empty( $submitted[ $k ] ) ) {
					$lines[] = $label . ': ' . $submitted[ $k ];
				}
			}
			self::notify_staff( $link, $lines );
		}
		return $failed ? 'We could not save: ' . implode( ', ', $failed ) . '. Please try again.' : '';
	}

	/** Checks every attached file (type by content, size, count). @return array|string Files, or an error message. */
	private static function collect_uploads() {
		$set = $_FILES['policy'] ?? null; // phpcs:ignore WordPress.Security
		if ( ! is_array( $set ) || ! is_array( $set['name'] ?? null ) ) {
			return array();
		}
		$out = array();
		foreach ( $set['name'] as $i => $name ) {
			$code = (int) ( $set['error'][ $i ] ?? UPLOAD_ERR_NO_FILE );
			if ( UPLOAD_ERR_NO_FILE === $code ) {
				continue;
			}
			$name = sanitize_file_name( wp_unslash( (string) $name ) );
			$tmp  = (string) ( $set['tmp_name'][ $i ] ?? '' );
			$size = (int) ( $set['size'][ $i ] ?? 0 );
			if ( UPLOAD_ERR_INI_SIZE === $code || $size > self::MAX_BYTES ) {
				return $name . ' is too large (15 MB maximum).';
			}
			if ( UPLOAD_ERR_OK !== $code || ! is_uploaded_file( $tmp ) ) {
				return $name . ' did not upload. Please choose your files again.';
			}
			$check = wp_check_filetype_and_ext( $tmp, $name, AJCore_Insurance_Store::file_types() );
			if ( empty( $check['type'] ) || empty( $check['ext'] ) ) {
				return $name . ' is not a PDF or photo.';
			}
			$out[] = array( 'name' => $name, 'tmp' => $tmp, 'size' => $size, 'type' => $check['type'], 'ext' => $check['ext'] );
		}
		if ( count( $out ) > self::MAX_FILES ) {
			return 'Please choose at most ' . self::MAX_FILES . ' files at a time.';
		}
		return $out;
	}

	private static function render_page( $link, $error, $saved ) {
		$owner = 'owners' === $link->grp;
		ob_start();
		?>
		<div class="card">
			<h1><?php echo $owner ? 'Upload your insurance policy' : 'Upload your renters insurance'; ?></h1>
			<p><?php echo esc_html( $link->party_name ); ?><?php echo '' !== (string) $link->property_label ? ' · ' . esc_html( $link->property_label ) : ''; ?></p>
			<?php if ( $saved && '' === $error ) : ?><p class="ok" role="status">Thank you, we got it. We will review it and contact you if anything is missing.</p><?php endif; ?>
			<?php if ( '' !== $error ) : ?><p class="error" role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
			<p class="hint">The declarations page is enough. It shows the insurer, policy number, dates and coverage.</p>
		</div>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::url( $link ) ); ?>" class="card">
			<label>Policy (PDF or clear photo, up to <?php echo (int) self::MAX_FILES; ?> files)
				<input type="file" name="policy[]" multiple required accept="application/pdf,image/*">
			</label>
			<div class="row">
				<label>Insurance company <span>optional</span><input type="text" name="carrier" maxlength="128"></label>
				<label>Policy number <span>optional</span><input type="text" name="policy_no" maxlength="64"></label>
			</div>
			<label>Expiration date <span>optional</span><input type="date" name="expiry"></label>
			<label>Note <span>optional</span><textarea name="note" rows="2" maxlength="1000"></textarea></label>
			<button>Send</button>
		</form>
		<script>
		(function () {
			var form = document.querySelector('form'), button = form.querySelector('button'), sent = false;
			form.addEventListener('submit', function (event) {
				if (sent) { event.preventDefault(); return; }
				sent = true;
				button.textContent = 'Sending…';
			});
			window.addEventListener('pageshow', function () { sent = false; button.textContent = 'Send'; });
		})();
		</script>
		<?php
		self::render_shell( 'Insurance upload', ob_get_clean() );
	}

	private static function render_shell( $title, $html ) {
		?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title ); ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f4f6;color:#1f2937;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
main{max-width:640px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:18px;margin-bottom:16px}
h1{font-size:22px;line-height:1.3;margin:0 0 6px}p{margin:0 0 10px}.hint{font-size:15px;color:#4b5563;margin:0}
.ok{background:#dcfce7;color:#166534;padding:10px 12px;border-radius:8px}.error{background:#fee2e2;color:#991b1b;padding:10px 12px;border-radius:8px}
label{display:block;font-weight:600;font-size:15px;margin-bottom:12px}label span{font-weight:400;color:#6b7280;font-size:13px}
.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}@media(max-width:520px){.row{grid-template-columns:1fr}}
input,textarea{display:block;width:100%;margin-top:4px;padding:10px;font:inherit;font-weight:400;border:1px solid #9ca3af;border-radius:8px;background:#fff}
button{width:100%;min-height:50px;font:inherit;font-weight:600;border:0;border-radius:8px;background:#15803d;color:#fff;cursor:pointer}
</style>
</head>
<body><main><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped above ?></main></body>
</html>
		<?php
	}
}
