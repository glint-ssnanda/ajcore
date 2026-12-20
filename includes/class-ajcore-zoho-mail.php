<?php
/**
 * Zoho Mail shared mailbox (OAuth connection, live read-only view) in AJCore.
 *
 * Uses Zoho's Shared Mailbox API, /api/v2/sharedmailbox/{address}/..., which is addressed by the mailbox's email
 * address: no organization id or group id, and no Groups scope. Only the Shared Mailbox Address and a Zoho login that is a
 * member of that mailbox are needed. Message bodies come from the login's own account (the real folderId the shared API
 * reports). Same REST URLs as before (/zoho-mail/oauth/callback, /zoho-mail/test, /zoho-mail/diagnose, /ops/inbox);
 * /ops/inbox "folders" are now the mailbox views (all, unread, unassigned, assigned, archived).
 *
 * Settings: option `ajcore_ra_zoho_mail` (name kept; client secret and tokens encrypted). Scopes changed, so an existing
 * connection must be reconnected once.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Zoho_Mail {

	const OPTION = 'ajcore_ra_zoho_mail';
	const TAB    = 'pipeline'; // AJCore_Pipeline_Tab owns the tab; this class draws its panels

	/** @var self|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function init() {
		self::seed_settings();
		add_action( 'rest_api_init', array( __CLASS__, 'boot_routes' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
		add_action( 'admin_post_ajcore_ra_save_zoho_mail', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_ajcore_ra_zoho_mail_disconnect', array( __CLASS__, 'handle_disconnect' ) );
	}

	public static function boot_routes() {
		self::instance()->register_routes();
	}

	public static function handle_save() {
		self::instance()->save_from_post();
	}

	public static function handle_disconnect() {
		self::instance()->disconnect();
	}

	public static function tab_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'ajforms-client-portal', 'tab' => self::TAB, 'src' => 'zoho' ), $args ), admin_url( 'admin.php' ) );
	}

	// ── settings ────────────────────────────────────────────────────────────────

	private static function defaults() {
		return array(
			'zoho_mail_client_id'        => '',
			'zoho_mail_client_secret'    => '',
			'zoho_mail_account_email'    => '',
			'zoho_mail_mailboxes'        => '',
			'zoho_mail_filter_text'      => (string) apply_filters( 'ajcore_zoho_mail_default_filter', '' ),
			'zoho_mail_filter_subject'   => '',
			'zoho_mail_filter_sender'    => '',
			'zoho_mail_filter_match'     => 'all',
			'zoho_mail_data_center'      => 'com',
			'zoho_mail_access_token'     => '',
			'zoho_mail_refresh_token'    => '',
			'zoho_mail_token_expires_at' => 0,
			'zoho_mail_account_id'       => '',
			'zoho_mail_connected_email'  => '',
			'zoho_mail_connected_at'     => '',
		);
	}

	private static function secret_keys() {
		return array( 'zoho_mail_client_secret', 'zoho_mail_access_token', 'zoho_mail_refresh_token' );
	}

	private static function encrypt( $value ) {
		return function_exists( 'ajcore_encrypt_setting_value' ) ? ajcore_encrypt_setting_value( (string) $value ) : (string) $value;
	}

	private static function decrypt( $value ) {
		return function_exists( 'ajcore_decrypt_setting_value' ) ? (string) ajcore_decrypt_setting_value( (string) $value ) : (string) $value;
	}

	public function get_settings() {
		$opt      = get_option( self::OPTION, array() );
		$opt      = is_array( $opt ) ? $opt : array();
		$settings = array();
		foreach ( self::defaults() as $key => $default ) {
			$value            = isset( $opt[ $key ] ) ? $opt[ $key ] : $default;
			$settings[ $key ] = in_array( $key, self::secret_keys(), true ) ? trim( self::decrypt( (string) $value ) ) : $value;
		}
		return $settings;
	}

	private function store( array $settings ) {
		$opt = array( 'seeded' => 1 );
		foreach ( self::defaults() as $key => $default ) {
			$value       = isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
			$opt[ $key ] = in_array( $key, self::secret_keys(), true ) ? self::encrypt( (string) $value ) : $value;
		}
		update_option( self::OPTION, $opt, false );
	}

	/** One-time copy of AJCore's old zoho_mail_* keys (client id/secret, tokens, mailbox). */
	private static function seed_settings() {
		$opt = get_option( self::OPTION, null );
		if ( is_array( $opt ) && ! empty( $opt['seeded'] ) ) {
			return;
		}
		$found = array();
		if ( function_exists( 'ajforms_get_settings' ) ) {
			$legacy = ajforms_get_settings();
			foreach ( self::defaults() as $key => $default ) {
				if ( isset( $legacy[ $key ] ) && '' !== (string) $legacy[ $key ] && (string) $legacy[ $key ] !== (string) $default ) {
					$found[ $key ] = $legacy[ $key ];
				}
			}
		}
		self::instance()->store( array_merge( self::defaults(), $found ) );
	}

	private function save_from_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ajcore' ) );
		}
		check_admin_referer( 'ajcore_ra_save_zoho_mail' );
		$settings = $this->get_settings();
		// Two forms post here: 'connection' (Pipeline > Connections: Client ID/Secret, data center) and 'mailbox' (Filings: mailbox + filter).
		$section = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : 'all';
		$do_conn = 'mailbox' !== $section;
		$do_box  = 'connection' !== $section;
		if ( $do_conn ) {
			$settings['zoho_mail_client_id'] = isset( $_POST['zoho_mail_client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['zoho_mail_client_id'] ) ) : '';
			$dc                              = isset( $_POST['zoho_mail_data_center'] ) ? sanitize_key( wp_unslash( $_POST['zoho_mail_data_center'] ) ) : 'com';
			$settings['zoho_mail_data_center'] = in_array( $dc, array( 'com', 'eu', 'in', 'com.au', 'jp' ), true ) ? $dc : 'com';
		}
		if ( $do_box ) {
			$settings['zoho_mail_mailboxes']     = isset( $_POST['zoho_mail_mailboxes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['zoho_mail_mailboxes'] ) ) : '';
			$settings['zoho_mail_account_email'] = isset( $_POST['zoho_mail_account_email'] ) ? sanitize_email( wp_unslash( $_POST['zoho_mail_account_email'] ) ) : '';
		}
		if ( $do_box && ! AJCore_Pipeline::instance()->filter_managed( 'zoho' ) ) { // when AJCore-RA defines the filter, the saved fields are left untouched
			$settings['zoho_mail_filter_match'] = ( isset( $_POST['zoho_mail_filter_match'] ) && 'any' === $_POST['zoho_mail_filter_match'] ) ? 'any' : 'all';
			foreach ( array( 'zoho_mail_filter_text', 'zoho_mail_filter_subject', 'zoho_mail_filter_sender' ) as $filter_key ) {
				$settings[ $filter_key ] = isset( $_POST[ $filter_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $filter_key ] ) ) : '';
			}
		}
		$secret = $do_conn && isset( $_POST['zoho_mail_client_secret'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['zoho_mail_client_secret'] ) ) ) : '';
		if ( '' !== $secret ) { // blank keeps the saved secret
			$settings['zoho_mail_client_secret'] = $secret;
		}
		$this->store( $settings );
		if ( $do_box ) {
			AJCore_Pipeline::instance()->purge_pending_for_source( 'zoho' ); // re-read the pending queue under the saved filters on the next pass
		}
		wp_safe_redirect( self::tab_url( array( 'saved' => 1 ) ) );
		exit;
	}

	private function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ajcore' ) );
		}
		check_admin_referer( 'ajcore_zoho_mail_disconnect' );
		$settings = $this->get_settings();
		foreach ( array( 'zoho_mail_access_token', 'zoho_mail_refresh_token', 'zoho_mail_account_id', 'zoho_mail_connected_email', 'zoho_mail_connected_at' ) as $field ) {
			$settings[ $field ] = '';
		}
		$settings['zoho_mail_token_expires_at'] = 0;
		$this->store( $settings );
		wp_safe_redirect( self::tab_url( array( 'zoho-mail-disconnected' => 'true' ) ) );
		exit;
	}

	// ── REST ────────────────────────────────────────────────────────────────────

	public function register_routes() {
		$ns = AJCore_Extensions::rest_namespace();
		// Zoho's redirect back carries none of WordPress's REST auth headers, so WP treats it as logged out;
		// security is the handler's own state-token check (a random value stashed in a transient on Connect).
		register_rest_route( $ns, '/zoho-mail/oauth/callback', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'oauth_callback' ), 'permission_callback' => '__return_true' ) );
		// Called with fetch() from the tab itself (real X-WP-Nonce), so cookie auth works.
		register_rest_route( $ns, '/zoho-mail/test', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'test_connection' ), 'permission_callback' => function () { return current_user_can( 'manage_options' ); } ) );
		register_rest_route( $ns, '/zoho-mail/diagnose', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'diagnose_route' ), 'permission_callback' => function () { return current_user_can( 'manage_options' ); } ) );
		register_rest_route( $ns, '/ops/inbox', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_inbox' ), 'permission_callback' => array( 'AJCore_Extensions', 'can_manage_ops' ) ) );
	}

	public static function catalog( $catalog ) {
		$catalog[] = array( 'surface' => 'OPS', 'method' => 'GET', 'path' => '/ops/inbox', 'auth' => 'Admin', 'purpose' => 'Shared Zoho Mailbox, read live through the Shared Mailbox API (folder_id = view: all|unread|unassigned|assigned|archived; start, limit). Not connected returns empty lists.', 'app' => 'OPS inbox' );
		$catalog[] = array( 'surface' => 'System', 'method' => 'GET', 'path' => '/zoho-mail/oauth/callback', 'auth' => 'State token', 'purpose' => 'Browser redirect target after the Zoho Mail consent screen.', 'app' => 'WP admin' );
		$catalog[] = array( 'surface' => 'System', 'method' => 'GET', 'path' => '/zoho-mail/test', 'auth' => 'Admin', 'purpose' => 'Connection test for the Zoho Mail tab.', 'app' => 'WP admin' );
		$catalog[] = array( 'surface' => 'System', 'method' => 'GET', 'path' => '/zoho-mail/diagnose', 'auth' => 'Admin', 'purpose' => 'Lists the shared mailboxes the connected login can read, with counts.', 'app' => 'WP admin' );
		return $catalog;
	}

	public function get_ops_inbox( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['zoho_mail_refresh_token'] ) ) {
			return rest_ensure_response( array( 'connected' => false, 'folders' => array(), 'messages' => array() ) );
		}
		// "folders" are the shared mailbox's views (all, unread, unassigned, ...): same shape AJOps already reads.
		$views = $this->get_views();
		if ( is_wp_error( $views ) ) {
			return new WP_Error( $views->get_error_code(), $views->get_error_message(), array( 'status' => 502 ) );
		}
		$view     = sanitize_key( (string) $request->get_param( 'folder_id' ) );
		$view     = in_array( $view, array_column( $views, 'folder_id' ), true ) ? $view : 'all';
		$limit    = min( 200, max( 1, absint( $request->get_param( 'limit' ) ?: 50 ) ) );
		$messages = $this->get_recent_messages( $limit, $view, absint( $request->get_param( 'start' ) ) );
		if ( is_wp_error( $messages ) ) {
			return new WP_Error( $messages->get_error_code(), $messages->get_error_message(), array( 'status' => 502 ) );
		}
		return rest_ensure_response( array( 'connected' => true, 'connected_email' => (string) $settings['zoho_mail_connected_email'], 'folders' => $views, 'messages' => $messages ) );
	}

	/** Browser redirect from Zoho after the admin approves (or denies) the consent screen. */
	public function oauth_callback( WP_REST_Request $request ) {
		$error = sanitize_text_field( (string) $request->get_param( 'error' ) );
		if ( '' !== $error ) {
			wp_safe_redirect( self::tab_url( array( 'zoho-mail-error' => $error ) ) );
			exit;
		}
		$state          = sanitize_text_field( (string) $request->get_param( 'state' ) );
		// Several recent codes are kept (a page reload or a second tab makes a new one), each usable once.
		$valid = (array) get_transient( 'ajcore_zoho_mail_oauth_state' );
		$match = false;
		foreach ( $valid as $k => $s ) {
			if ( '' !== $state && is_string( $s ) && hash_equals( $s, $state ) ) {
				$match = true;
				unset( $valid[ $k ] );
				break;
			}
		}
		set_transient( 'ajcore_zoho_mail_oauth_state', array_values( $valid ), 10 * MINUTE_IN_SECONDS );
		if ( ! $match ) {
			wp_safe_redirect( self::tab_url( array( 'zoho-mail-error' => __( 'Could not verify this request (expired link) — click Connect Zoho Mail again.', 'ajcore' ) ) ) );
			exit;
		}
		$code = sanitize_text_field( (string) $request->get_param( 'code' ) );
		if ( '' === $code ) {
			wp_safe_redirect( self::tab_url( array( 'zoho-mail-error' => __( 'Zoho did not return an authorization code.', 'ajcore' ) ) ) );
			exit;
		}
		$result = $this->complete_oauth_connection( $code );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( self::tab_url( array( 'zoho-mail-error' => $result->get_error_message() ) ) );
			exit;
		}
		wp_safe_redirect( self::tab_url( array( 'zoho-mail-connected' => 'true' ) ) );
		exit;
	}

	public function test_connection( WP_REST_Request $request ) {
		// The login is generic (not tied to Filings): with no Filings mailbox saved, prove the login and list the shared mailboxes it can read.
		if ( '' === $this->shared_address() ) {
			$boxes = $this->list_shared_mailboxes();
			if ( is_wp_error( $boxes ) ) {
				return rest_ensure_response( array( 'success' => false, 'message' => $boxes->get_error_message() ) );
			}
			$names = array();
			foreach ( (array) $boxes as $b ) {
				$names[] = is_array( $b ) ? ( isset( $b['address'] ) ? $b['address'] : ( isset( $b['name'] ) ? $b['name'] : '' ) ) : (string) $b;
			}
			return rest_ensure_response( array( 'success' => true, 'folders' => array_values( array_filter( $names ) ), 'recent_messages' => array( __( 'Login works. Set a mailbox on each pipeline (its gear tile).', 'ajcore' ) ) ) );
		}
		$views = $this->get_views();
		if ( is_wp_error( $views ) ) {
			return rest_ensure_response( array( 'success' => false, 'message' => $views->get_error_message() ) );
		}
		$messages = $this->get_recent_messages( 5 );
		if ( is_wp_error( $messages ) ) {
			return rest_ensure_response( array( 'success' => false, 'message' => $messages->get_error_message() ) );
		}
		return rest_ensure_response( array(
			'success'         => true,
			'folders'         => wp_list_pluck( $views, 'name' ),
			'recent_messages' => array_map( function ( $m ) {
				$from = '' !== $m['from_name'] ? $m['from_name'] : $m['from_email'];
				return trim( $m['subject'] . ( '' !== $from ? ' — ' . $from : '' ) );
			}, $messages ),
		) );
	}

	/** Lists the shared mailboxes this Zoho login can read (with counts), so the right address can be copied into settings. */
	public function diagnose_route( WP_REST_Request $request ) {
		$boxes = $this->list_shared_mailboxes();
		if ( is_wp_error( $boxes ) ) {
			return rest_ensure_response( array( 'success' => false, 'message' => $boxes->get_error_message() ) );
		}
		return rest_ensure_response( array( 'success' => true, 'mailboxes' => $boxes ) );
	}

	// ── Zoho OAuth ──────────────────────────────────────────────────────────────

	/** The data-center-specific accounts host Zoho token/authorize endpoints live on. */
	private function accounts_host( $data_center ) {
		$dc = in_array( $data_center, array( 'com', 'eu', 'in', 'com.au', 'jp' ), true ) ? $data_center : 'com';
		return 'accounts.zoho.' . $dc;
	}

	/** The data-center-specific Mail API host (only com/eu/in currently have mail.zoho.{dc}). */
	private function api_host( $data_center ) {
		$dc = in_array( $data_center, array( 'com', 'eu', 'in' ), true ) ? $data_center : 'com';
		return 'mail.zoho.' . $dc;
	}

	/**
	 * Exchanges an authorization code for tokens, then proves the shared mailbox is readable: Zoho's Shared Mailbox API
	 * (/api/v2/sharedmailbox/{address}/...) is addressed by the mailbox's email address, so no organization or group id is
	 * needed. The login's own accountId is kept for fetching message bodies (they live behind the regular folder endpoints).
	 */
	private function complete_oauth_connection( $code ) {
		$settings      = $this->get_settings();
		$client_id     = trim( (string) $settings['zoho_mail_client_id'] );
		$client_secret = trim( (string) $settings['zoho_mail_client_secret'] );
		if ( '' === $client_id || '' === $client_secret ) {
			return new WP_Error( 'zoho_mail_not_configured', __( 'Zoho Mail Client ID/Secret are not saved.', 'ajcore' ) );
		}
		// The login is shared by every pipeline; each pipeline sets its own mailbox. The single Filings mailbox is only proved when this site
		// has Filings and has saved that address (sites without Filings, e.g. HOA sites, connect with just the Client ID / Secret).
		$wanted     = $this->shared_address( $settings );
		$with_probe = '' !== $wanted && class_exists( 'AJCore_Pipeline_Tab' ) && AJCore_Pipeline_Tab::filings_enabled();
		$token_response = wp_remote_post( 'https://' . $this->accounts_host( $settings['zoho_mail_data_center'] ) . '/oauth/v2/token', array(
			'timeout' => 20,
			'body'    => array(
				'grant_type'    => 'authorization_code',
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => rest_url( 'ajcore/v1/zoho-mail/oauth/callback' ),
				'code'          => sanitize_text_field( (string) $code ),
			),
		) );
		if ( is_wp_error( $token_response ) ) {
			return $token_response;
		}
		$token_data = json_decode( wp_remote_retrieve_body( $token_response ), true );
		if ( empty( $token_data['access_token'] ) ) {
			return new WP_Error( 'zoho_mail_token_exchange_failed', ! empty( $token_data['error'] ) ? (string) $token_data['error'] : __( 'Zoho did not return an access token.', 'ajcore' ) );
		}
		$access_token  = sanitize_text_field( (string) $token_data['access_token'] );
		$refresh_token = ! empty( $token_data['refresh_token'] ) ? sanitize_text_field( (string) $token_data['refresh_token'] ) : trim( (string) $settings['zoho_mail_refresh_token'] );
		$expires_in    = ! empty( $token_data['expires_in'] ) ? absint( $token_data['expires_in'] ) : 3600;

		$settings['zoho_mail_access_token']     = $access_token;
		$settings['zoho_mail_refresh_token']    = $refresh_token;
		$settings['zoho_mail_token_expires_at'] = time() + $expires_in;

		// The login's own account (id for message bodies) and the group send-as addresses it can see.
		$accounts = $this->api_request( '/accounts', array(), 'GET', $access_token, $settings );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		$first = isset( $accounts['data']['data'][0] ) && is_array( $accounts['data']['data'][0] ) ? $accounts['data']['data'][0] : array();
		if ( 200 !== $accounts['status'] || empty( $first['accountId'] ) ) {
			return new WP_Error( 'zoho_mail_accounts_failed', sprintf( __( 'Could not read this Zoho login\'s account — GET /api/accounts returned HTTP %1$d: %2$s', 'ajcore' ), $accounts['status'], substr( $accounts['raw'], 0, 600 ) ) );
		}

		$probe = $with_probe ? $this->api_request( '/v2/sharedmailbox/' . $this->path_address( $wanted ) . '/counts', array(), 'GET', $access_token, $settings ) : array( 'status' => 200, 'raw' => '' );
		if ( is_wp_error( $probe ) ) {
			return $probe;
		}
		if ( 200 !== $probe['status'] ) {
			$seen = array();
			foreach ( $this->group_addresses( $first ) as $address => $name ) {
				$seen[] = $address;
			}
			return new WP_Error( 'zoho_mail_shared_mailbox_unreadable', sprintf(
				__( 'This Zoho login cannot read the shared mailbox %1$s (Shared Mailbox API returned HTTP %2$d: %3$s). Shared-mailbox addresses this login has: %4$s. Sign in with a Zoho user that is a member of the shared mailbox, or fix the Shared Mailbox Address.', 'ajcore' ),
				$wanted,
				$probe['status'],
				substr( $probe['raw'], 0, 300 ),
				$seen ? implode( ', ', $seen ) : __( 'none', 'ajcore' )
			) );
		}

		$settings['zoho_mail_account_id']      = sanitize_text_field( (string) $first['accountId'] );
		$own                                   = isset( $first['primaryEmailAddress'] ) ? (string) $first['primaryEmailAddress'] : ( isset( $first['mailId'] ) ? (string) $first['mailId'] : '' );
		$settings['zoho_mail_connected_email'] = '' !== $wanted ? $wanted : strtolower( sanitize_email( $own ) );
		$settings['zoho_mail_connected_at']    = current_time( 'mysql' );
		$this->store( $settings );
		return true;
	}

	/** A usable access token, refreshed through the stored refresh token when expired (or about to be). */
	private function get_valid_access_token() {
		$settings      = $this->get_settings();
		$access_token  = trim( (string) $settings['zoho_mail_access_token'] );
		$refresh_token = trim( (string) $settings['zoho_mail_refresh_token'] );
		$expires_at    = absint( $settings['zoho_mail_token_expires_at'] );
		if ( '' === $refresh_token ) {
			return new WP_Error( 'zoho_mail_not_connected', __( 'Zoho Mail is not connected.', 'ajcore' ) );
		}
		if ( '' !== $access_token && $expires_at > time() + 60 ) {
			return $access_token;
		}
		$client_id     = trim( (string) $settings['zoho_mail_client_id'] );
		$client_secret = trim( (string) $settings['zoho_mail_client_secret'] );
		if ( '' === $client_id || '' === $client_secret ) {
			return new WP_Error( 'zoho_mail_not_configured', __( 'Zoho Mail Client ID/Secret are not saved.', 'ajcore' ) );
		}
		$response = wp_remote_post( 'https://' . $this->accounts_host( $settings['zoho_mail_data_center'] ) . '/oauth/v2/token', array(
			'timeout' => 20,
			'body'    => array( 'grant_type' => 'refresh_token', 'client_id' => $client_id, 'client_secret' => $client_secret, 'refresh_token' => $refresh_token ),
		) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['access_token'] ) ) {
			return new WP_Error( 'zoho_mail_refresh_failed', ! empty( $data['error'] ) ? (string) $data['error'] : __( 'Zoho did not return a refreshed access token.', 'ajcore' ) );
		}
		$settings['zoho_mail_access_token']     = sanitize_text_field( (string) $data['access_token'] );
		$settings['zoho_mail_token_expires_at'] = time() + ( ! empty( $data['expires_in'] ) ? absint( $data['expires_in'] ) : 3600 );
		$this->store( $settings );
		return $settings['zoho_mail_access_token'];
	}

	// ── Shared Mailbox API ──────────────────────────────────────────────────────

	private function shared_address( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : $this->get_settings();
		return strtolower( trim( (string) $settings['zoho_mail_account_email'] ) );
	}

	/** An email address as a URL path segment (Zoho takes the literal "@"). */
	private function path_address( $address ) {
		return str_replace( '%40', '@', rawurlencode( (string) $address ) );
	}

	/**
	 * Authenticated request to Zoho Mail. $token / $settings are passed only while connecting (the token is not stored yet);
	 * otherwise the stored, auto-refreshed token is used. Returns array( status, data (decoded JSON), raw ), or WP_Error on
	 * transport failure. The last response is kept 15 minutes for the debug panel.
	 */
	private function api_request( $path, $query = array(), $method = 'GET', $token = null, $settings = null ) {
		$settings = is_array( $settings ) ? $settings : $this->get_settings();
		if ( null === $token ) {
			$token = $this->get_valid_access_token();
			if ( is_wp_error( $token ) ) {
				return $token;
			}
		}
		$url = 'https://' . $this->api_host( $settings['zoho_mail_data_center'] ) . '/api' . $path;
		if ( ! empty( $query ) ) {
			// add_query_arg() does not encode values: a subject search with "&", "+" or "#" (e.g. "Document & Other
			// Valuable Information") was cut short, the mailbox copy was never found and its attachments came back empty.
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		$response = wp_remote_request( $url, array( 'method' => $method, 'timeout' => false !== strpos( $path, '/attachments/' ) ? 60 : 20, 'headers' => array( 'Authorization' => 'Zoho-oauthtoken ' . $token ) ) );
		// Reads are safe to repeat: a slow or dropped connection to Zoho gets two more tries before it counts as an error.
		for ( $try = 0; 'GET' === $method && is_wp_error( $response ) && $try < 2; $try++ ) {
			sleep( 1 );
			$response = wp_remote_request( $url, array( 'method' => $method, 'timeout' => false !== strpos( $path, '/attachments/' ) ? 60 : 20, 'headers' => array( 'Authorization' => 'Zoho-oauthtoken ' . $token ) ) );
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );
		set_transient( 'ajcore_zoho_mail_api_debug', array( 'url' => $url, 'status' => $status, 'body' => $raw, 'at' => current_time( 'mysql' ) ), 15 * MINUTE_IN_SECONDS );
		return array( 'status' => $status, 'data' => is_array( $data ) ? $data : array(), 'raw' => $raw );
	}

	/** GET against the configured shared mailbox; WP_Error unless HTTP 200. */
	private function shared_get( $path, $query = array(), $address = '' ) {
		$address = '' !== (string) $address ? strtolower( trim( (string) $address ) ) : $this->shared_address();
		if ( '' === $address || empty( $this->get_settings()['zoho_mail_refresh_token'] ) ) {
			return new WP_Error( 'zoho_mail_not_connected', __( 'Zoho Mail is not connected.', 'ajcore' ) );
		}
		$res = $this->api_request( '/v2/sharedmailbox/' . $this->path_address( $address ) . $path, $query );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res['status'] ) {
			return new WP_Error( 'zoho_mail_api_error', sprintf( __( 'Zoho Shared Mailbox API returned HTTP %1$d: %2$s', 'ajcore' ), $res['status'], substr( $res['raw'], 0, 300 ) ) );
		}
		return $res['data'];
	}

	/** The group ("mode":"group") send-as addresses in a /api/accounts entry, address => display name. */
	private function group_addresses( array $account ) {
		$out = array();
		foreach ( (array) ( isset( $account['sendMailDetails'] ) ? $account['sendMailDetails'] : array() ) as $entry ) {
			if ( ! is_array( $entry ) || 'group' !== ( isset( $entry['mode'] ) ? $entry['mode'] : '' ) || empty( $entry['fromAddress'] ) ) {
				continue;
			}
			$address = strtolower( (string) $entry['fromAddress'] );
			if ( ! isset( $out[ $address ] ) ) {
				$out[ $address ] = isset( $entry['displayName'] ) ? (string) $entry['displayName'] : $address;
			}
		}
		return $out;
	}

	/**
	 * Shared mailboxes this login can read. There is no list endpoint: the candidates are the login's group send-as
	 * addresses, each probed with /counts (only HTTP 200 ones are real, readable shared mailboxes). Aliases of one
	 * mailbox share a display name, so only the first address that answers is kept per name.
	 */
	public function list_shared_mailboxes() {
		$accounts = $this->api_request( '/accounts' );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		$first = isset( $accounts['data']['data'][0] ) && is_array( $accounts['data']['data'][0] ) ? $accounts['data']['data'][0] : array();
		if ( 200 !== $accounts['status'] || empty( $first ) ) {
			return new WP_Error( 'zoho_mail_accounts_failed', sprintf( __( 'GET /api/accounts returned HTTP %1$d: %2$s', 'ajcore' ), $accounts['status'], substr( $accounts['raw'], 0, 300 ) ) );
		}
		$by_name = array();
		foreach ( $this->group_addresses( $first ) as $address => $name ) {
			$by_name[ $name ][] = $address;
		}
		$boxes = array();
		foreach ( $by_name as $name => $addresses ) {
			foreach ( $addresses as $address ) {
				$res = $this->api_request( '/v2/sharedmailbox/' . $this->path_address( $address ) . '/counts' );
				if ( is_wp_error( $res ) || 200 !== $res['status'] ) {
					continue;
				}
				$c       = isset( $res['data']['data'] ) && is_array( $res['data']['data'] ) ? $res['data']['data'] : array();
				$boxes[] = array(
					'address'    => $address,
					'name'       => $name,
					'total'      => absint( isset( $c['total'] ) ? $c['total'] : 0 ),
					'unread'     => absint( isset( $c['unread'] ) ? $c['unread'] : 0 ),
					'assigned'   => absint( isset( $c['assigned'] ) ? $c['assigned'] : 0 ),
					'unassigned' => absint( isset( $c['unassigned'] ) ? $c['unassigned'] : 0 ),
				);
				break;
			}
		}
		return $boxes;
	}

	/** The mailbox's views as "folders" (all, unread, unassigned, assigned, archived); unread_count carries the useful number. */
	public function get_views() {
		$data = $this->shared_get( '/counts' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$c = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		$n = static function ( $key ) use ( $c ) {
			return absint( isset( $c[ $key ] ) ? $c[ $key ] : 0 );
		};
		return array(
			array( 'folder_id' => 'all', 'name' => __( 'All', 'ajcore' ), 'unread_count' => 0 ),
			array( 'folder_id' => 'unread', 'name' => __( 'Unread', 'ajcore' ), 'unread_count' => $n( 'unread' ) ),
			array( 'folder_id' => 'unassigned', 'name' => __( 'Unassigned', 'ajcore' ), 'unread_count' => $n( 'unassigned' ) ),
			array( 'folder_id' => 'assigned', 'name' => __( 'Assigned', 'ajcore' ), 'unread_count' => $n( 'assigned' ) ),
			array( 'folder_id' => 'archived', 'name' => __( 'Archived', 'ajcore' ), 'unread_count' => 0 ),
		);
	}

	/** Breadth-first lookup of a key in nested arrays: the shared API's responses nest fields in sub-objects. */
	private static function deep_find( $node, $key ) {
		$queue = array( $node );
		while ( $queue ) {
			$cur = array_shift( $queue );
			if ( ! is_array( $cur ) ) {
				continue;
			}
			if ( array_key_exists( $key, $cur ) && null !== $cur[ $key ] ) {
				return $cur[ $key ];
			}
			foreach ( $cur as $v ) {
				if ( is_array( $v ) ) {
					$queue[] = $v;
				}
			}
		}
		return null;
	}

	private static function deep_string( $node, array $keys ) {
		foreach ( $keys as $key ) {
			$v = self::deep_find( $node, $key );
			if ( is_string( $v ) && '' !== $v ) {
				return html_entity_decode( $v, ENT_QUOTES, 'UTF-8' );
			}
			if ( is_int( $v ) || is_float( $v ) ) {
				return (string) $v;
			}
		}
		return '';
	}

	/** Messages in a view (all, unread, unassigned, assigned, archived, spam, trash), newest first, paged by $start. $address = another shared mailbox (default: the configured one). */
	public function get_recent_messages( $limit = 10, $view = 'all', $start = 0, $address = '' ) {
		$view = in_array( $view, array( 'all', 'unread', 'unassigned', 'assigned', 'archived', 'spam', 'trash' ), true ) ? $view : 'all';
		$data = $this->shared_get( '/messages/' . $view, array( 'start' => absint( $start ), 'limit' => max( 1, absint( $limit ) ) ), $address );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$rows = isset( $data['data']['messages'] ) && is_array( $data['data']['messages'] ) ? $data['data']['messages'] : array();
		return $this->normalize_message_rows( $rows, $view );
	}

	/** Shared Mailbox list rows => the plain message shape used everywhere (message_id, subject, from_*, summary, received_at...). */
	private function normalize_message_rows( array $rows, $folder ) {
		$messages = array();
		foreach ( $rows as $row ) {
			$id = self::deep_string( $row, array( 'messageId' ) );
			if ( '' === $id ) {
				continue;
			}
			$unread     = self::deep_find( $row, 'unread' );
			$messages[] = array(
				'message_id'     => $id,
				'folder_id'      => $folder,
				'subject'        => self::deep_string( $row, array( 'title', 'subject' ) ) ?: __( '(no subject)', 'ajcore' ),
				'from_name'      => self::deep_string( $row, array( 'senderName' ) ),
				'from_email'     => self::deep_string( $row, array( 'fromAddress' ) ),
				'summary'        => self::deep_string( $row, array( 'summary' ) ),
				'received_at'    => $this->timestamp_to_mysql( self::deep_find( $row, 'createdAt' ) ),
				'is_unread'      => true === $unread || 'true' === $unread || 1 === $unread || '1' === $unread,
				'has_attachment' => true === self::deep_find( $row, 'hasAttachments' ) || '1' === (string) self::deep_find( $row, 'hasAttachments' ),
			);
		}
		return $messages;
	}

	/**
	 * Labels (Zoho calls them tags) of a shared mailbox: array of [ id, name ]. The response layout isn't pinned down by the docs, so
	 * both data[] and data.tags[] are accepted.
	 */
	public function list_labels( $address = '', &$raw = null ) {
		$data = $this->shared_get( '/tags', array(), $address );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$raw = $data; // for diagnosing an unexpected response shape
		$rows = isset( $data['data']['tags'] ) && is_array( $data['data']['tags'] ) ? $data['data']['tags'] : ( isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array() );
		$out  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id   = self::deep_string( $row, array( 'labelId', 'tagId', 'id' ) );
			$name = self::deep_string( $row, array( 'labelName', 'tagName', 'name', 'displayName' ) );
			if ( '' !== $id ) {
				$out[] = array( 'id' => $id, 'name' => '' !== $name ? $name : $id );
			}
		}
		return $out;
	}

	/** Messages that carry a label, newest first as returned, paged by $start. Same row shape as get_recent_messages(). */
	public function get_messages_by_label( $tag_id, $address = '', $start = 0, $limit = 50 ) {
		$data = $this->shared_get( '/tags/' . rawurlencode( (string) $tag_id ) . '/messages', array( 'start' => absint( $start ), 'limit' => max( 1, absint( $limit ) ) ), $address );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$rows = isset( $data['data']['messages'] ) && is_array( $data['data']['messages'] ) ? $data['data']['messages'] : ( isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array() );
		return $this->normalize_message_rows( array_values( array_filter( $rows, 'is_array' ) ), 'label:' . $tag_id );
	}

	/** The named shared mailboxes configured in settings (one per line: "address | purpose"), as [ address, purpose ] rows. */
	public function mailboxes() {
		$s   = $this->get_settings();
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $s['zoho_mail_mailboxes'] ) as $line ) {
			$parts   = array_map( 'trim', explode( '|', $line, 2 ) );
			$address = strtolower( sanitize_email( $parts[0] ) );
			if ( '' !== $address ) {
				$out[ $address ] = array( 'address' => $address, 'purpose' => isset( $parts[1] ) ? $parts[1] : '' );
			}
		}
		return array_values( $out );
	}

	/** One message's details from the Shared Mailbox API (a summary plus the real folderId; no body). */
	public function get_message( $message_id, $address = '' ) {
		$data = $this->shared_get( '/messages/' . rawurlencode( (string) $message_id ), array(), $address );
		return is_wp_error( $data ) ? $data : ( isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array() );
	}

	/**
	 * The message body (HTML). The Shared Mailbox API returns only a summary, so the body comes from the login's regular
	 * content endpoint using the real folderId that response reports; the summary is the fallback.
	 */
	public function get_message_body( $message_id, $address = '' ) {
		$details = $this->get_message( $message_id, $address );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		$summary    = self::deep_string( $details, array( 'summary', 'title' ) );
		$folder_id  = self::deep_string( $details, array( 'folderId' ) );
		$account_id = trim( (string) $this->get_settings()['zoho_mail_account_id'] );
		if ( '' !== $folder_id && '' !== $account_id ) {
			$res = $this->api_request( '/accounts/' . rawurlencode( $account_id ) . '/folders/' . rawurlencode( $folder_id ) . '/messages/' . rawurlencode( (string) $message_id ) . '/content' );
			if ( ! is_wp_error( $res ) && 200 === $res['status'] ) {
				$content = self::deep_string( $res['data'], array( 'content' ) );
				if ( '' !== $content ) {
					return $content;
				}
			}
		}
		return '<pre style="white-space:pre-wrap;font-family:inherit">' . esc_html( $summary ) . '</pre>';
	}

	// ── Intake pipeline adapter (same contract as the Gmail source) ─────────────

	public function intake_filter_text() {
		return trim( (string) $this->get_settings()['zoho_mail_filter_text'] );
	}

	/** Lowercase comma-separated terms from a setting. */
	private function terms( $text ) {
		return array_map( 'strtolower', AJCore_Pipeline::split_terms( $text ) );
	}

	/** The filter in use: [ subject, sender, any, match ] (from AJCore-RA when it defines one, else the saved settings). */
	public function intake_filter_terms() {
		$f = AJCore_Pipeline::instance()->effective_filter( 'zoho' );
		return array( 'subject' => $f['subject'], 'sender' => $f['sender'], 'any' => $f['any'], 'match' => $f['match'] );
	}

	/** The filter in use, in words ('' = none, i.e. every message). */
	public function intake_filter_summary() {
		$f     = $this->intake_filter_terms();
		$parts = array();
		if ( $f['subject'] ) {
			$parts[] = sprintf( __( 'subject has any of: %s', 'ajcore' ), implode( ', ', $f['subject'] ) );
		}
		if ( $f['sender'] ) {
			$parts[] = sprintf( __( 'sender has any of: %s', 'ajcore' ), implode( ', ', $f['sender'] ) );
		}
		if ( $f['any'] ) {
			$parts[] = sprintf( __( 'subject, sender or preview has any of: %s', 'ajcore' ), implode( ', ', $f['any'] ) );
		}
		return implode( 'any' === $f['match'] ? ' OR ' : ' AND ', $parts );
	}

	/** Human description of the mailbox filters, for the "Filters & rules" panel. */
	public function intake_filter_description() {
		$summary = $this->intake_filter_summary();
		return '' !== $summary
			? sprintf( __( 'Shared mailbox %1$s: newest messages where %2$s', 'ajcore' ), $this->shared_address(), $summary )
			: sprintf( __( 'Shared mailbox %s: every message', 'ajcore' ), $this->shared_address() );
	}

	/** Whether a listed message passes the filters: each filled field is a hit if any of its terms match; "all" needs every filled field to hit, "any" just one. */
	private function passes_filters( array $row, array $subject_terms, array $sender_terms, array $any_terms, $match = 'all' ) {
		$subject = strtolower( $row['subject'] );
		$sender  = strtolower( $row['from_name'] . ' ' . $row['from_email'] );
		$all     = $subject . ' ' . $sender . ' ' . strtolower( $row['summary'] );
		$hits    = array();
		foreach ( array( array( $subject_terms, $subject ), array( $sender_terms, $sender ), array( $any_terms, $all ) ) as $field ) {
			if ( ! $field[0] ) {
				continue; // blank field: no condition
			}
			$hit = false;
			foreach ( $field[0] as $term ) {
				if ( false !== strpos( $field[1], $term ) ) {
					$hit = true;
					break;
				}
			}
			$hits[] = $hit;
		}
		if ( ! $hits ) {
			return true;
		}
		return 'any' === $match ? in_array( true, $hits, true ) : ! in_array( false, $hits, true );
	}

	/**
	 * Native ids of the newest messages that pass the filter (newest first, at most $max). Scans up to 200 recent
	 * messages in pages of 50 because the Shared Mailbox API has no search; $show_all skips the text filter.
	 * Returns array( 'ids' => string[], 'query' => string, 'estimate' => int ) or WP_Error.
	 */
	public function intake_ids( $max, $show_all = false ) {
		$ft            = $this->intake_filter_terms();
		$subject_terms = $show_all ? array() : array_map( 'strtolower', $ft['subject'] );
		$sender_terms  = $show_all ? array() : array_map( 'strtolower', $ft['sender'] );
		$any_terms     = $show_all ? array() : array_map( 'strtolower', $ft['any'] );
		$max    = max( 1, min( 50, (int) $max ) );
		// The Shared Mailbox API does not return messages in date order, so read up to 200, then sort newest first.
		$hits = array();
		for ( $page = 0; $page < 4; $page++ ) {
			$rows = $this->get_recent_messages( 50, 'all', $page * 50 );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			foreach ( $rows as $row ) {
				$hit = $this->passes_filters( $row, $subject_terms, $sender_terms, $any_terms, $ft['match'] );
				if ( $hit ) {
					$hits[ $row['message_id'] ] = $row['received_at'];
				}
			}
			if ( count( $rows ) < 50 ) {
				break;
			}
		}
		arsort( $hits ); // received_at is "Y-m-d H:i:s", so string order is date order
		$ids = array_slice( array_map( 'strval', array_keys( $hits ) ), 0, $max );
		return array( 'ids' => $ids, 'query' => $this->intake_filter_description(), 'estimate' => count( $ids ) );
	}

	/** Readable text from message HTML. */
	private static function html_to_text( $html ) {
		$text = preg_replace( '/<(script|style|head)[^>]*>.*?<\/\1>/is', ' ', (string) $html );
		$text = preg_replace( '/<br\s*\/?>|<\/p>|<\/div>|<\/tr>|<\/li>|<\/td>|<\/h[1-6]>/i', "\n", (string) $text );
		$text = html_entity_decode( wp_strip_all_tags( (string) $text, false ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[\x{034F}\x{200B}-\x{200F}\x{2060}\x{FEFF}\x{00AD}]/u', '', (string) $text ); // zero-width padding marketing mails use
		$text = preg_replace( "/[ \t\x{00a0}]+/u", ' ', (string) $text );
		return trim( (string) preg_replace( "/\n\s*\n+/", "\n", (string) $text ) );
	}

	/** The text/html part of a raw MIME message, or ''. */
	private static function mime_html( $raw ) {
		foreach ( self::mime_parts( (string) $raw ) as $p ) {
			if ( 'text/html' === $p['type'] ) {
				return $p['body'];
			}
		}
		return '';
	}

	/**
	 * Email HTML made safe to show: scripts, frames, forms, embeds, meta refresh and inline event handlers are removed. Viewers also render it
	 * in a sandboxed iframe with a content-security policy, so this is a second layer, not the only one. Styles and images are kept.
	 */
	public static function clean_email_html( $html ) {
		$html = (string) $html;
		$html = preg_replace( '/<(script|iframe|object|embed|form|applet|base|frame|frameset)\b[^>]*>.*?<\/\1>/is', '', $html );
		$html = preg_replace( '/<(script|iframe|object|embed|form|applet|base|frame|frameset|link|meta)\b[^>]*\/?>/is', '', $html );
		$html = preg_replace( '/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html );
		$html = preg_replace( '/(href|src|action)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1=$2#$2', $html );
		return mb_substr( trim( $html ), 0, 200000 );
	}

	/** Text of a raw MIME message (the /originalmessage response): picks text/plain, else text/html, decoding the transfer encoding and charset. */
	private static function mime_to_text( $raw ) {
		$parts = self::mime_parts( (string) $raw );
		$plain = '';
		$html  = '';
		foreach ( $parts as $p ) {
			if ( 'text/plain' === $p['type'] && '' === $plain ) {
				$plain = $p['body'];
			} elseif ( 'text/html' === $p['type'] && '' === $html ) {
				$html = $p['body'];
			}
		}
		$from_html = '' !== $html ? self::html_to_text( $html ) : '';
		// A plain part that is just a stub ("view this email in a browser") loses to a fuller HTML part.
		return strlen( $from_html ) > strlen( $plain ) * 2 && strlen( $from_html ) > 200 ? $from_html : ( '' !== trim( $plain ) ? trim( $plain ) : $from_html );
	}

	private static function mime_parts( $raw ) {
		$split = preg_split( "/\r?\n\r?\n/", $raw, 2 );
		$head  = isset( $split[0] ) ? $split[0] : '';
		$body  = isset( $split[1] ) ? $split[1] : '';
		$head  = preg_replace( "/\r?\n[ \t]+/", ' ', $head ); // unfold
		$h     = array();
		foreach ( preg_split( "/\r?\n/", $head ) as $line ) {
			if ( false !== strpos( $line, ':' ) ) {
				list( $k, $v ) = explode( ':', $line, 2 );
				$h[ strtolower( trim( $k ) ) ] = trim( $v );
			}
		}
		$ctype = isset( $h['content-type'] ) ? $h['content-type'] : 'text/plain';
		$type  = strtolower( trim( explode( ';', $ctype )[0] ) );
		if ( 0 === strpos( $type, 'multipart/' ) && preg_match( '/boundary="?([^";\s]+)"?/i', $ctype, $m ) ) {
			$out = array();
			foreach ( explode( '--' . $m[1], $body ) as $chunk ) {
				$chunk = ltrim( $chunk, "\r\n" );
				if ( '' === trim( $chunk ) || 0 === strpos( $chunk, '--' ) ) {
					continue;
				}
				$out = array_merge( $out, self::mime_parts( $chunk ) );
			}
			return $out;
		}
		if ( 0 !== strpos( $type, 'text/' ) ) {
			return array();
		}
		$enc = strtolower( isset( $h['content-transfer-encoding'] ) ? $h['content-transfer-encoding'] : '' );
		if ( 'base64' === $enc ) {
			$body = (string) base64_decode( $body ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		} elseif ( 'quoted-printable' === $enc ) {
			$body = quoted_printable_decode( $body );
		}
		if ( preg_match( '/charset="?([\w\-]+)"?/i', $ctype, $cm ) && 'utf-8' !== strtolower( $cm[1] ) && function_exists( 'mb_convert_encoding' ) ) {
			$conv = @mb_convert_encoding( $body, 'UTF-8', $cm[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$body = false !== $conv ? $conv : $body;
		}
		return array( array( 'type' => $type, 'body' => $body ) );
	}

	/** Moves a shared-mailbox message to that mailbox's Zoho Trash (recoverable there). Returns true or WP_Error. */
	public function trash_message( $message_id, $address = '' ) {
		$addr = '' !== (string) $address ? strtolower( trim( (string) $address ) ) : $this->shared_address();
		$res  = $this->api_request( '/v2/sharedmailbox/' . $this->path_address( $addr ) . '/messages/' . rawurlencode( (string) $message_id ) . '/trash', array(), 'PUT' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res['status'] ) {
			return new WP_Error( 'zoho_trash_failed', sprintf( 'Zoho trash returned HTTP %d: %s', $res['status'], substr( preg_replace( '/\s+/', ' ', (string) $res['raw'] ), 0, 120 ) ) );
		}
		return true;
	}

	/**
	 * Where the full copy of a shared-mailbox message lives. The Shared Mailbox API returns no folder id, body or attachments, but
	 * group mail is also delivered into each member's own mailbox, so the copy is found there by subject and time (same approach as
	 * the Toolbox app) and read through the regular account endpoints. Returns [ account, folder, id ] or null ($debug says why).
	 */
	private function locate_message( $message_id, array $details, &$debug, $insurance = false ) {
		$acct   = trim( (string) $this->get_settings()['zoho_mail_account_id'] );
		$folder = self::deep_string( $details, array( 'folderId' ) );
		if ( '' !== $folder && '' !== $acct ) {
			return array( 'account' => $acct, 'folder' => $folder, 'id' => (string) $message_id );
		}
		$ckey  = 'ajcore_zm_loc2_' . md5( (string) $message_id );
		$cache = get_transient( $ckey );
		if ( is_array( $cache ) && ! empty( $cache['folder'] ) ) {
			return $cache;
		}
		if ( '' === $acct ) {
			$debug[] = 'no Zoho account id (use Test Connection once)';
			return null;
		}
		$when_ts = strtotime( $this->timestamp_to_mysql( self::deep_find( $details, 'createdAt' ) ) . ' UTC' );
		// The copy has the original's sender. Without this check a staff reply ("Re: <same subject>", in Sent) to an
		// earlier notice with the same subject was taken for the message, so its attachments came back empty.
		$from        = self::email_only( self::deep_string( $details, array( 'fromAddress' ) ) );
		$same_sender = static function ( array $r ) use ( $from ) {
			$got = self::email_only( isset( $r['fromAddress'] ) ? (string) $r['fromAddress'] : '' );
			return '' === $from || '' === $got || $from === $got;
		};
		// Quickest and most exact: a long number in the preview (an order or invoice number) finds the copy directly.
		if ( preg_match( '/\b\d{8,}\b/', self::deep_string( $details, array( 'summary' ) ), $nm ) ) {
			$nres = $this->api_request( '/accounts/' . rawurlencode( $acct ) . '/messages/search', array( 'searchKey' => 'entire:' . $nm[0], 'limit' => 50, 'includeto' => 'true' ) );
			if ( ! is_wp_error( $nres ) && 200 === $nres['status'] && isset( $nres['data']['data'] ) && is_array( $nres['data']['data'] ) ) {
				$nbest = null;
				$ngap  = null;
				foreach ( $nres['data']['data'] as $r ) {
					if ( ! is_array( $r ) || empty( $r['messageId'] ) || empty( $r['folderId'] ) || ! $same_sender( $r ) ) {
						continue;
					}
					$ms = isset( $r['receivedTime'] ) ? (float) $r['receivedTime'] : 0;
					$d  = ( $when_ts && $ms ) ? abs( ( $ms > 1e11 ? $ms / 1000 : $ms ) - $when_ts ) : PHP_INT_MAX;
					if ( null === $ngap || $d < $ngap ) {
						$ngap  = $d;
						$nbest = $r;
					}
				}
				if ( $nbest && $ngap <= 6 * HOUR_IN_SECONDS ) {
					$loc = array( 'account' => $acct, 'folder' => (string) $nbest['folderId'], 'id' => (string) $nbest['messageId'] );
					set_transient( $ckey, $loc, 30 * DAY_IN_SECONDS );
					return $loc;
				}
			}
		}
		$subject = self::deep_string( $details, array( 'title', 'subject' ) );
		if ( '' === $subject ) {
			$debug[] = 'the message has no subject to look it up by';
			return null;
		}
		$bare  = trim( (string) preg_replace( '/^(?:\s*(?:re|fwd?)\s*:\s*)+/i', '', $subject ) );
		// Symbol-only tokens ("&", "-", "|") are not searchable words and only make the search fail.
		$words = array_slice( array_values( array_filter( array_map( static function ( $w ) {
			return str_replace( '"', '', $w );
		}, preg_split( '/\s+/', $bare ) ), static function ( $w ) {
			return (bool) preg_match( '/[\p{L}\p{N}]/u', $w );
		} ) ), 0, 8 );
		if ( ! $words ) {
			$debug[] = 'empty subject after cleanup';
			return null;
		}
		$to_key = static function ( array $ws ) {
			return implode( '::', array_map( static function ( $w ) {
				return 'subject:' . $w;
			}, $ws ) );
		};
		$keys = array( $to_key( $words ) );
		// Zoho's search matches nothing when a term carries punctuation ("Congratulations!"), so a search that finds no
		// mail at all is retried once with letters/digits-only words.
		$plain = array_slice( array_values( array_filter( preg_split( '/[^\p{L}\p{N}]+/u', $bare ), static function ( $w ) {
			return strlen( $w ) > 1;
		} ) ), 0, 8 );
		if ( $plain && $to_key( $plain ) !== $keys[0] ) {
			$keys[] = $to_key( $plain );
		}
		// A broad subject search can return many unrelated results. Only accept a
		// sender-search hit with the exact subject, address and a close timestamp.
		$sender_key = $insurance && is_email( $from ) ? 'from:' . $from : '';
		if ( '' !== $sender_key ) {
			$keys[] = $sender_key;
		}
		$want = strtolower( trim( html_entity_decode( $bare, ENT_QUOTES, 'UTF-8' ) ) );
		$when = strtotime( $this->timestamp_to_mysql( self::deep_find( $details, 'createdAt' ) ) . ' UTC' );
		$best = null;
		$gap  = null;
		$seen = 0;
		$same = 0;
		foreach ( $keys as $key ) {
			if ( $best && $gap <= 6 * HOUR_IN_SECONDS ) {
				break;
			}
			if ( $seen > 0 && $key !== $sender_key ) {
				continue;
			}
		// Many mails share one subject (every Lowe's receipt), so page through the results (200 each, up to 1000) until a copy at the right time turns up.
		for ( $start = 0; $start < 1000; $start += 200 ) {
			$res = $this->api_request( '/accounts/' . rawurlencode( $acct ) . '/messages/search', array( 'searchKey' => $key, 'limit' => 200, 'start' => $start, 'includeto' => 'true' ) );
			if ( is_wp_error( $res ) ) {
				$debug[] = 'search in your own mailbox: ' . $res->get_error_message();
				return null;
			}
			if ( 200 !== $res['status'] ) {
				$debug[] = 'search in your own mailbox: HTTP ' . $res['status'] . ' ' . substr( preg_replace( '/\s+/', ' ', (string) $res['raw'] ), 0, 100 );
				return null;
			}
			$rows  = isset( $res['data']['data'] ) && is_array( $res['data']['data'] ) ? $res['data']['data'] : array();
			$seen += count( $rows );
			foreach ( $rows as $r ) {
				if ( ! is_array( $r ) || empty( $r['messageId'] ) || empty( $r['folderId'] ) ) {
					continue;
				}
				$sub = strtolower( trim( (string) preg_replace( '/^(?:\s*(?:re|fwd?)\s*:\s*)+/i', '', html_entity_decode( isset( $r['subject'] ) ? (string) $r['subject'] : '', ENT_QUOTES, 'UTF-8' ) ) ) );
				if ( '' === $sub || ( $sub !== $want && false === strpos( $sub, $want ) && false === strpos( $want, $sub ) ) ) {
					continue;
				}
				if ( ! $same_sender( $r ) ) {
					continue;
				}
				$same++;
				$ms = isset( $r['receivedTime'] ) ? (float) $r['receivedTime'] : 0;
				$d  = ( $when && $ms ) ? abs( ( $ms > 1e11 ? $ms / 1000 : $ms ) - $when ) : PHP_INT_MAX;
				if ( $insurance && ( $sub !== $want || '' === $from || $from !== self::email_only( $r['fromAddress'] ?? '' ) || $d > 2 * HOUR_IN_SECONDS ) ) {
					continue;
				}
				if ( null === $gap || $d < $gap ) {
					$gap  = $d;
					$best = $r;
				}
			}
			if ( null !== $gap && $gap <= 2 * HOUR_IN_SECONDS ) {
				break; // close enough: stop paging
			}
			if ( count( $rows ) < 200 ) {
				break;
			}
		}
		}
		if ( ! $best ) {
			$debug[] = 'your own mailbox search returned ' . $seen . ' message(s), none with this subject and sender (is this login a member of the mailbox so mail is also delivered to it?) [searched: ' . implode( ' ; then ', $keys ) . ']';
			return null;
		}
		if ( $gap > 6 * HOUR_IN_SECONDS ) {
			$debug[] = 'looked through ' . $seen . ' search results (' . $same . ' with this subject and sender): the closest is ' . ( PHP_INT_MAX === $gap ? 'undated' : (int) ( $gap / 3600 ) . ' h away' ) . ', so this message was probably not delivered to your own mailbox';
			return null;
		}
		$loc = array( 'account' => $acct, 'folder' => (string) $best['folderId'], 'id' => (string) $best['messageId'] );
		set_transient( $ckey, $loc, 30 * DAY_IN_SECONDS );
		return $loc;
	}

	/** The bare lowercase address in "Name <a@b.c>", "&lt;a@b.c&gt;" or "a@b.c"; '' when there is none. */
	private static function email_only( $value ) {
		return preg_match( '/[^\s<>"\',;]+@[^\s<>"\',;]+/', html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ), $m ) ? strtolower( $m[0] ) : '';
	}

	/** All non-empty string values of a response by path, for finding (and explaining) which field holds the body. */
	private static function string_leaves( $node, $prefix = '', array &$out = array() ) {
		if ( is_array( $node ) ) {
			foreach ( $node as $k => $v ) {
				self::string_leaves( $v, '' === $prefix ? (string) $k : $prefix . '.' . $k, $out );
			}
		} elseif ( is_string( $node ) && '' !== $node ) {
			$out[ $prefix ] = $node;
		}
		return $out;
	}

	/**
	 * Ask the Shared Mailbox API itself for the body fields (its documented `fields` option lists content and htmlSummary). Returns
	 * array( text, html ) when a field holds more than the short preview, else null; $notes gets what came back.
	 */
	private function shared_body_fields( $message_id, array $details, $address, &$notes ) {
		$summary = self::deep_string( $details, array( 'summary' ) );
		// Zoho's V2 "Get a message" now returns the shared message itself; older responses only carry the body when
		// `fields` asks for it. Try the plain call first, then the explicit field list.
		$queries = array(
			array( 'includeAttachments' => 'true' ),
			array( 'fields' => 'content,htmlSummary,summary,title,folderDetails,groupId,mailSpaceId', 'includeAttachments' => 'true' ),
		);
		foreach ( $queries as $query ) {
			$data = $this->shared_get( '/messages/' . rawurlencode( (string) $message_id ), $query, $address );
			if ( is_wp_error( $data ) ) {
				$notes[] = 'shared body fields: ' . $data->get_error_message();
				continue;
			}
			$raw = self::body_from_detail( $data, $summary );
			if ( '' !== $raw ) {
				$is_html = false !== stripos( $raw, '<' );
				return array( $is_html ? self::html_to_text( $raw ) : $raw, $is_html ? self::clean_email_html( $raw ) : '' );
			}
			$lens = array_map( 'strlen', self::string_leaves( isset( $data['data'] ) ? $data['data'] : $data ) );
			arsort( $lens );
			$notes[] = 'shared body fields returned: ' . implode( ', ', array_slice( array_map( static function ( $k, $v ) {
				return $k . '=' . $v;
			}, array_keys( $lens ), $lens ), 0, 8 ) );
		}
		return null;
	}

	/** Visible-text length of an HTML or text value, without a trailing "…". */
	private static function plain_len( $s ) {
		return strlen( preg_replace( '/(\.\.\.|…)$/u', '', trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $s ) ) ) ) );
	}

	/**
	 * The body in a shared "Get a message" reply ('' when there is none). Real body fields (htmlContent, content, body,
	 * messageBody) count even when short, since short mail fits in its summary; the htmlSummary/summary previews only count
	 * when clearly longer than the list summary. Else the longest substantial HTML value anywhere in the reply.
	 */
	private static function body_from_detail( array $data, $summary ) {
		$content = isset( $data['data']['message']['content'] ) ? $data['data']['message']['content'] : ( isset( $data['data']['content'] ) ? $data['data']['content'] : null );
		$floor   = self::plain_len( $summary ) + 20;
		$preview = array();
		if ( is_array( $content ) ) {
			$full = array();
			foreach ( array( 'htmlContent', 'content', 'body', 'messageBody' ) as $k ) {
				if ( isset( $content[ $k ] ) && is_string( $content[ $k ] ) && '' !== trim( $content[ $k ] ) ) {
					$full[] = $content[ $k ];
				}
			}
			foreach ( array( 'htmlSummary', 'summary' ) as $k ) {
				if ( isset( $content[ $k ] ) && is_string( $content[ $k ] ) ) {
					$preview[] = html_entity_decode( $content[ $k ], ENT_QUOTES, 'UTF-8' );
				}
			}
			foreach ( $full as $v ) {
				if ( false !== stripos( $v, '<' ) ) {
					return $v;
				}
			}
			foreach ( $full as $v ) {
				if ( self::plain_len( $v ) > $floor ) {
					return $v;
				}
			}
			foreach ( $preview as $v ) {
				if ( self::plain_len( $v ) > $floor ) {
					return $v;
				}
			}
		}
		$best = '';
		$min  = max( 20, (int) floor( self::plain_len( $summary ) * 0.7 ) );
		foreach ( self::string_leaves( isset( $data['data'] ) ? $data['data'] : $data ) as $v ) {
			$v = html_entity_decode( $v, ENT_QUOTES, 'UTF-8' );
			if ( false === stripos( $v, '<' ) || strlen( $v ) <= 120 || self::plain_len( $v ) < $min ) {
				continue;
			}
			if ( in_array( $v, $preview, true ) && self::plain_len( $v ) <= $floor ) {
				continue;
			}
			if ( strlen( $v ) > strlen( $best ) ) {
				$best = $v;
			}
		}
		return $best;
	}

	/** The full message text: first from the shared API's own body fields, else from the copy in the login's own mailbox (content, then raw message). $debug collects why it failed. */
	private function full_body_text( $message_id, array $details, $address, &$debug, &$html_out = '' ) {
		$debug    = array();
		$html_out = '';
		$got      = $this->shared_body_fields( $message_id, $details, $address, $debug );
		if ( $got ) {
			$debug    = array();
			$html_out = $got[1];
			return $got[0];
		}
		$loc = $this->locate_message( $message_id, $details, $debug );
		if ( ! $loc ) {
			return '';
		}
		$b      = '/accounts/' . rawurlencode( $loc['account'] ) . '/folders/' . rawurlencode( $loc['folder'] ) . '/messages/' . rawurlencode( $loc['id'] );
		$routes = array( 'content' => array( $b . '/content', 'html' ), 'original' => array( $b . '/originalmessage', 'mime' ) );
		foreach ( $routes as $label => $route ) {
			$res = $this->api_request( $route[0] );
			if ( is_wp_error( $res ) ) {
				$debug[] = $label . ': ' . $res->get_error_message();
				continue;
			}
			if ( 200 !== $res['status'] ) {
				$debug[] = $label . ': HTTP ' . $res['status'] . ' ' . substr( preg_replace( '/\s+/', ' ', (string) $res['raw'] ), 0, 100 );
				continue;
			}
			$content = self::deep_string( $res['data'], array( 'content' ) );
			$text    = '' === $content ? '' : ( 'mime' === $route[1] ? self::mime_to_text( $content ) : self::html_to_text( $content ) );
			if ( strlen( $text ) < 40 ) {
				$debug[] = $label . ': HTTP 200 but no usable text';
				continue;
			}
			$html     = 'mime' === $route[1] ? self::mime_html( $content ) : $content;
			$html_out = ( false !== stripos( $html, '<' ) ) ? self::clean_email_html( $html ) : '';
			$debug    = array();
			return $text;
		}
		return '';
	}

	/**
	 * One message in the pipeline's normalized shape: subject, sender, date, snippet, plain-text body and its PDF
	 * attachments (filename, attachment_id, size); photos: the same for JPG, PNG, WebP and HEIC, inline images included only for insurance. Body and attachments live behind the login's own account endpoints,
	 * using the real folderId the Shared Mailbox API reports.
	 */
	public function intake_message( $message_id, $address = '', $insurance = false ) {
		$details = $this->get_message( $message_id, $address );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		$folder_id  = self::deep_string( $details, array( 'folderId' ) );
		$account_id = trim( (string) $this->get_settings()['zoho_mail_account_id'] );
		$created    = self::deep_find( $details, 'createdAt' );
		$date_ts    = strtotime( $this->timestamp_to_mysql( $created ) . ' UTC' );
		$from_name  = self::deep_string( $details, array( 'senderName' ) );
		$from_email = self::deep_string( $details, array( 'fromAddress' ) );
		$body_text  = self::deep_string( $details, array( 'summary' ) );
		$pdfs       = array();

		$body_debug = array(); // how the full body was (or was not) obtained, so a preview-only result can be explained
		$body_html  = '';
		$full       = $this->full_body_text( (string) $message_id, $details, $address, $body_debug, $body_html );
		if ( '' !== $full ) {
			$body_text = $full;
		} elseif ( ! preg_match( '/(\.\.\.|…)\s*$/u', trim( $body_text ) ) ) {
			$body_debug = array(); // the summary is not cut off, so it is the whole message
		}
		// PDFs come from the Shared Mailbox API, which lists this exact message; their "s:" ids tell intake_attachment() to
		// download from the shared mailbox. The own-mailbox copy is a lookup by subject, sender and time, so it is only the
		// fallback. An empty list with no error is final unless Zoho flags the message as having attachments.
		$att_debug = array(); // why the attachment list could not be read; empty when it was
		$photos    = array();
		$shared    = $this->shared_pdf_attachments( (string) $message_id, $address, $photos, $insurance );
		$has_flag  = self::deep_find( $details, 'hasAttachments' );
		if ( is_wp_error( $shared ) ) {
			$att_debug[] = 'shared mailbox attachment list: ' . $shared->get_error_message();
		} else {
			$pdfs = $shared;
		}
		$photos_shared = (bool) $photos; // already listed there: not listed twice
		if ( is_wp_error( $shared ) || ( ! $pdfs && ! $photos && in_array( $has_flag, array( true, 1, '1', 'true' ), true ) ) ) {
			$loc = $this->locate_message( (string) $message_id, $details, $att_debug, $insurance );
			if ( ! $loc ) {
				$att_debug[] = 'message copy not found in your own mailbox';
			} else {
				$base = '/accounts/' . rawurlencode( $loc['account'] ) . '/folders/' . rawurlencode( $loc['folder'] ) . '/messages/' . rawurlencode( $loc['id'] );
				$info = $this->api_request( $base . '/attachmentinfo' );
				if ( is_wp_error( $info ) ) {
					$att_debug[] = 'attachment list: ' . $info->get_error_message();
				} elseif ( 200 !== $info['status'] ) {
					$att_debug[] = 'attachment list: HTTP ' . $info['status'] . ' ' . substr( preg_replace( '/\s+/', ' ', (string) $info['raw'] ), 0, 100 );
				} else {
					foreach ( (array) ( isset( $info['data']['data']['attachments'] ) ? $info['data']['data']['attachments'] : array() ) as $a ) {
						$name = isset( $a['attachmentName'] ) ? (string) $a['attachmentName'] : '';
						if ( '' === $name || empty( $a['attachmentId'] ) ) {
							continue;
						}
						$one = array( 'filename' => $name, 'attachment_id' => (string) $a['attachmentId'], 'size' => isset( $a['attachmentSize'] ) ? (int) $a['attachmentSize'] : 0 );
						if ( 0 === strcasecmp( substr( $name, -4 ), '.pdf' ) ) {
							$pdfs[] = $one;
						} elseif ( ! $photos_shared && ( $insurance || ( empty( $a['isInline'] ) && empty( $a['isAttachmentInline'] ) ) ) && self::is_photo_name( $name ) ) {
							$photos[] = $one;
						}
					}
					$att_debug = array();
				}
			}
		}
		return array(
			'subject'   => self::deep_string( $details, array( 'title', 'subject' ) ),
			'sender'    => '' !== $from_name && '' !== $from_email ? $from_name . ' <' . $from_email . '>' : ( '' !== $from_email ? $from_email : $from_name ),
			'date_ts'   => $date_ts ? $date_ts : null,
			'date_str'  => $date_ts ? gmdate( 'D, d M Y H:i:s', $date_ts ) . ' +0000' : '',
			'snippet'   => $body_text !== '' ? mb_substr( preg_replace( '/\s+/', ' ', $body_text ), 0, 200 ) : '',
			'body_text' => $body_text,
			'body_debug' => implode( ' | ', $body_debug ),
			'body_html'  => $body_html,
			'pdfs'      => $pdfs,
			'photos'    => $photos,
			'attachments_error' => implode( ' | ', $att_debug ),
		);
	}

	private static function is_photo_name( $name ) {
		return (bool) preg_match( '/\.(jpe?g|png|webp|heic|heif)$/i', (string) $name );
	}

	/** Type of a photo by its first bytes (JPEG, PNG, WebP, HEIC), '' for anything else. */
	public static function photo_mime( $bytes ) {
		$b = substr( (string) $bytes, 0, 12 );
		if ( 0 === strpos( $b, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}
		if ( 0 === strpos( $b, "\x89PNG\r\n\x1A\n" ) ) {
			return 'image/png';
		}
		if ( 'RIFF' === substr( $b, 0, 4 ) && 'WEBP' === substr( $b, 8, 4 ) ) {
			return 'image/webp';
		}
		return 'ftyp' === substr( $b, 4, 4 ) && in_array( substr( $b, 8, 4 ), array( 'heic', 'heix', 'hevc', 'mif1', 'msf1' ), true ) ? 'image/heic' : '';
	}

	/** A downloaded attachment is a real PDF or photo, not an error reply. */
	private static function is_file_bytes( $bytes ) {
		return 0 === strpos( ltrim( substr( (string) $bytes, 0, 1024 ) ), '%PDF' ) || '' !== self::photo_mime( $bytes );
	}

	/**
	 * A message's PDF attachments from the Shared Mailbox API, with "s:"-prefixed ids. First the dedicated V2 list
	 * (GET /v2/sharedmailbox/{addr}/messages/{id}/attachments; https://www.zoho.com/mail/help/api/v2/list-attachments-of-a-message.html),
	 * then "Get a Message" with includeAttachments=true. Inline images are skipped. When Zoho names PDFs but gives no id
	 * to download them, the error names the files, so the pipeline still shows what is attached. $photos gets the photos.
	 */
	private function shared_pdf_attachments( $message_id, $address = '', &$photos = array(), $insurance = false ) {
		$names  = array();
		$errors = array();
		foreach ( array( array( '/messages/' . rawurlencode( $message_id ) . '/attachments', array() ), array( '/messages/' . rawurlencode( $message_id ), array( 'includeAttachments' => 'true' ) ) ) as $call ) {
			$data = $this->shared_get( $call[0], $call[1], $address );
			if ( is_wp_error( $data ) ) {
				$errors[] = $data->get_error_message();
				continue;
			}
			$out  = array();
			$pics = array();
			foreach ( self::attachment_items( isset( $data['data'] ) ? $data['data'] : $data, 0, $insurance ) as $a ) {
				if ( $insurance && ! self::is_photo_name( $a['name'] ) && preg_match( '~^(?:image/)?(jpe?g|png|webp|heic|heif)$~i', $a['type'], $format ) ) {
					$a['name'] .= '.' . strtolower( $format[1] );
				}
				$is_pdf = 0 === strcasecmp( substr( $a['name'], -4 ), '.pdf' ) || false !== stripos( $a['type'], 'pdf' );
				if ( ! $is_pdf ) {
					if ( $insurance && $a['size'] > 0 && $a['size'] < AJCore_Insurance_Mail::MIN_PHOTO ) {
						continue; // A small signature image must not suppress the mailbox fallback.
					}
					if ( '' !== $a['id'] && self::is_photo_name( $a['name'] ) ) {
						$pics[] = array( 'filename' => $a['name'], 'attachment_id' => 's:' . $a['id'], 'size' => $a['size'] );
					}
					continue;
				}
				if ( '' === $a['id'] ) {
					$names[ $a['name'] ] = true;
					continue;
				}
				$out[] = array(
					'filename'      => 0 === strcasecmp( substr( $a['name'], -4 ), '.pdf' ) ? $a['name'] : $a['name'] . '.pdf',
					'attachment_id' => 's:' . $a['id'],
					'size'          => $a['size'],
				);
			}
			$photos = $photos ? $photos : $pics;
			if ( $out ) {
				return $out;
			}
		}
		if ( $names ) {
			return new WP_Error( 'zoho_mail_attachment_no_id', sprintf( __( 'Zoho lists %s but gives no id to download it.', 'ajcore' ), implode( ', ', array_keys( $names ) ) ) );
		}
		return $errors && count( $errors ) > 1 ? new WP_Error( 'zoho_mail_api_error', implode( ' | ', $errors ) ) : array();
	}

	/** Attachment-like items anywhere in a Zoho reply: id ('' when none), name, size, type; insurance also checks inline proof. */
	private static function attachment_items( $node, $depth = 0, $insurance = false ) {
		$out = array();
		if ( ! is_array( $node ) || $depth > 8 ) {
			return $out;
		}
		foreach ( $node as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$name = '';
			foreach ( array( 'attachmentName', 'attachmentFileName', 'fileName' ) as $k ) {
				if ( ! empty( $it[ $k ] ) && is_string( $it[ $k ] ) ) {
					$name = $it[ $k ];
					break;
				}
			}
			if ( $insurance && '' === $name && ! empty( $it['attachmentId'] ) ) {
				$name = 'attachment';
			}
			if ( '' === $name ) {
				$out = array_merge( $out, self::attachment_items( $it, $depth + 1, $insurance ) );
				continue;
			}
			if ( ! $insurance && ! empty( $it['isAttachmentInline'] ) ) {
				continue;
			}
			$id = '';
			foreach ( array( 'attachmentId', 'attachId', 'fileId', 'storeName', 'id' ) as $k ) {
				if ( isset( $it[ $k ] ) && '' !== (string) $it[ $k ] && ! is_array( $it[ $k ] ) ) {
					$id = (string) $it[ $k ];
					break;
				}
			}
			$type = '';
			$type_keys = $insurance ? array( 'attachmentFormat', 'contentType', 'mimeType', 'attachmentType', 'attachmentFileType' ) : array( 'contentType', 'attachmentType', 'attachmentFileType', 'attachmentFormat', 'mimeType' );
			foreach ( $type_keys as $k ) {
				if ( ! empty( $it[ $k ] ) && is_string( $it[ $k ] ) ) {
					$type = $it[ $k ];
					break;
				}
			}
			$size  = isset( $it['attachmentSize'] ) ? $it['attachmentSize'] : ( isset( $it['fileSize'] ) ? $it['fileSize'] : ( isset( $it['size'] ) ? $it['size'] : 0 ) );
			$out[] = array( 'id' => $id, 'name' => $name, 'size' => (int) $size, 'type' => $type );
		}
		return $out;
	}

	/** Raw bytes of one attachment (Zoho returns the file itself, not JSON), or WP_Error. */
	public function intake_attachment( $message_id, $attachment_id, $address = '' ) {
		if ( 0 === strpos( (string) $attachment_id, 's:' ) ) {
			return $this->shared_attachment_bytes( (string) $message_id, substr( (string) $attachment_id, 2 ), $address );
		}
		$details    = $this->get_message( $message_id, $address );
		if ( is_wp_error( $details ) ) {
			return $details;
		}
		$loc = $this->locate_message( (string) $message_id, $details, $unused_debug );
		if ( ! $loc ) {
			return new WP_Error( 'zoho_mail_no_folder', __( 'Could not find this message\'s copy in your own mailbox (Zoho gives no folder for shared-mailbox messages).', 'ajcore' ) );
		}
		$res = $this->api_request( '/accounts/' . rawurlencode( $loc['account'] ) . '/folders/' . rawurlencode( $loc['folder'] ) . '/messages/' . rawurlencode( $loc['id'] ) . '/attachments/' . rawurlencode( (string) $attachment_id ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== $res['status'] || '' === $res['raw'] ) {
			return new WP_Error( 'zoho_mail_attachment_failed', sprintf( __( 'Zoho attachment download returned HTTP %d.', 'ajcore' ), $res['status'] ) );
		}
		return $res['raw'];
	}

	/**
	 * Bytes of an attachment listed by the Shared Mailbox API. First Zoho's V2 shared download (documented since 2026-12;
	 * in 2026-11 it answered 404 URL_RULE_NOT_CONFIGURED). Fallback, the older documented download the regular GET /accounts/{accountId}/folders/{folderId}/messages/{id}/attachments/{aid}
	 * (https://www.zoho.com/mail/help/api/get-attachment-content.html). "Get a Message" on the shared mailbox reports the
	 * message's folderId plus groupId / mailSpaceId, so that route is tried with each candidate account id (shared
	 * mailbox ids first, then the login's own). Read-only GETs; the first that returns a real PDF or photo is
	 * remembered and tried first next time. Every failure is reported, so a dead end names what Zoho answered.
	 */
	private function shared_attachment_bytes( $message_id, $attachment_id, $address = '' ) {
		$address = '' !== (string) $address ? strtolower( trim( (string) $address ) ) : $this->shared_address();
		if ( '' === $address ) {
			return new WP_Error( 'zoho_mail_not_connected', __( 'Zoho Mail is not connected.', 'ajcore' ) );
		}
		// Documented V2 shared download (https://www.zoho.com/mail/help/api/v2/download-message-attachment.html): the
		// file comes back Base64 in JSON; some data centers answer with the raw bytes.
		$v2 = $this->api_request( '/v2/sharedmailbox/' . $this->path_address( $address ) . '/messages/' . rawurlencode( $message_id ) . '/attachments/' . rawurlencode( $attachment_id ) );
		$v2_note = '';
		if ( is_wp_error( $v2 ) ) {
			$v2_note = 'v2 download: ' . $v2->get_error_message();
		} elseif ( 200 === $v2['status'] && self::is_file_bytes( $v2['raw'] ) ) {
			return $v2['raw'];
		} elseif ( 200 === $v2['status'] ) {
			$best = '';
			foreach ( self::string_leaves( $v2['data'] ) as $leaf ) {
				$leaf = preg_replace( '/\s+/', '', preg_replace( '/^data:[^,]+,/', '', $leaf ) );
				if ( strlen( $leaf ) > strlen( $best ) && 0 === strlen( $leaf ) % 4 && strlen( $leaf ) - strspn( $leaf, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/' ) === strlen( $leaf ) - strlen( rtrim( $leaf, '=' ) ) ) {
					$best = $leaf;
				}
			}
			$bytes = '' === $best ? false : base64_decode( $best, true );
			if ( is_string( $bytes ) && self::is_file_bytes( $bytes ) ) {
				return $bytes;
			}
			$v2_note = 'v2 download: HTTP 200 without the file';
		} else {
			$v2_note = 'v2 download: HTTP ' . $v2['status'] . ' ' . substr( preg_replace( '/\s+/', ' ', (string) $v2['raw'] ), 0, 90 );
		}
		// Older route: the regular account download, tried with each account id the message reports.
		$data = $this->shared_get( '/messages/' . rawurlencode( $message_id ), array( 'fields' => 'content,htmlSummary,summary,title,folderDetails,groupId,mailSpaceId', 'includeAttachments' => 'true' ), $address );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data   = isset( $data['data'] ) ? $data['data'] : $data;
		$folder = self::deep_string( $data, array( 'folderId' ) ); // documented, but not always returned
		$ids    = self::id_leaves( $data ); // every "...Id" field Zoho did return, for the error message
		$candidates = array(); // label => account id
		foreach ( array( 'groupId', 'zgid', 'mailSpaceId' ) as $key ) {
			$id = self::deep_string( $data, array( $key ) );
			if ( '' !== $id && ! in_array( $id, $candidates, true ) ) {
				$candidates[ $key ] = $id;
			}
		}
		$own = trim( (string) $this->get_settings()['zoho_mail_account_id'] );
		if ( '' !== $own && ! in_array( $own, $candidates, true ) ) {
			$candidates['own account'] = $own;
		}
		$known = get_option( 'ajcore_zoho_shared_attachment_route', '' );
		if ( isset( $candidates[ $known ] ) ) {
			$candidates = array( $known => $candidates[ $known ] ) + $candidates;
		}
		$tried = '' === $v2_note ? array() : array( $v2_note );
		foreach ( $candidates as $label => $account ) {
			$use_folder = $folder;
			if ( '' === $use_folder ) {
				// No folderId on the message: use that account's Inbox (GET /accounts/{id}/folders, documented).
				$use_folder = $this->inbox_folder_id( $account );
				if ( '' === $use_folder ) {
					$tried[] = $label . ' ' . $account . ': no Inbox folder found';
					continue;
				}
			}
			$res = $this->api_request( '/accounts/' . rawurlencode( $account ) . '/folders/' . rawurlencode( $use_folder ) . '/messages/' . rawurlencode( $message_id ) . '/attachments/' . rawurlencode( $attachment_id ) );
			if ( is_wp_error( $res ) ) {
				$tried[] = $label . ': ' . $res->get_error_message();
				continue;
			}
			// A JSON reply (error envelope) is never the file; a real file is known by its first bytes.
			if ( 200 === $res['status'] && self::is_file_bytes( $res['raw'] ) ) {
				if ( $known !== $label ) {
					update_option( 'ajcore_zoho_shared_attachment_route', $label, false );
				}
				return $res['raw'];
			}
			$tried[] = $label . ' ' . $account . ': HTTP ' . $res['status'] . ' ' . substr( preg_replace( '/\s+/', ' ', (string) $res['raw'] ), 0, 90 );
		}
		return new WP_Error( 'zoho_mail_shared_attachment_failed', sprintf( __( 'Zoho shared-mailbox attachment download failed — %1$s [ids in message details: %2$s]', 'ajcore' ), $tried ? implode( ' | ', $tried ) : __( 'no account id to try', 'ajcore' ), $ids ? implode( ', ', $ids ) : __( 'none', 'ajcore' ) ) );
	}

	/** Inbox folderId of a Zoho account id ('' if the account can't be read), cached a day. */
	private function inbox_folder_id( $account ) {
		$ckey = 'ajcore_zm_inbox_' . md5( (string) $account );
		$hit  = get_transient( $ckey );
		if ( is_string( $hit ) && '' !== $hit ) {
			return $hit;
		}
		$res = $this->api_request( '/accounts/' . rawurlencode( (string) $account ) . '/folders' );
		if ( is_wp_error( $res ) || 200 !== $res['status'] ) {
			return '';
		}
		foreach ( (array) ( isset( $res['data']['data'] ) ? $res['data']['data'] : array() ) as $f ) {
			$type = strtolower( (string) ( isset( $f['folderType'] ) ? $f['folderType'] : '' ) );
			$name = strtolower( (string) ( isset( $f['folderName'] ) ? $f['folderName'] : '' ) );
			if ( ! empty( $f['folderId'] ) && ( 'inbox' === $type || 'inbox' === $name ) ) {
				set_transient( $ckey, (string) $f['folderId'], DAY_IN_SECONDS );
				return (string) $f['folderId'];
			}
		}
		return '';
	}

	/** "path=value" for every scalar field whose key ends in "Id"/"id" (diagnostics only; capped). */
	private static function id_leaves( $node, $path = '', &$out = array() ) {
		foreach ( is_array( $node ) ? $node : array() as $k => $v ) {
			$p = '' === $path ? (string) $k : $path . '.' . $k;
			if ( is_array( $v ) ) {
				self::id_leaves( $v, $p, $out );
			} elseif ( is_scalar( $v ) && '' !== (string) $v && preg_match( '/id$/i', (string) $k ) && count( $out ) < 15 ) {
				$out[] = $p . '=' . $v;
			}
		}
		return $out;
	}

	/** Zoho Mail timestamps: milliseconds since epoch (number or numeric string) or an ISO 8601 string. */
	private function timestamp_to_mysql( $value ) {
		if ( is_string( $value ) && ! is_numeric( $value ) ) {
			$t = strtotime( $value );
			return $t ? gmdate( 'Y-m-d H:i:s', $t ) : '';
		}
		$n = (float) $value;
		if ( $n <= 0 ) {
			return '';
		}
		return gmdate( 'Y-m-d H:i:s', (int) ( $n > 1e11 ? round( $n / 1000 ) : $n ) );
	}

	// ── Admin tab ───────────────────────────────────────────────────────────────

	public function is_connected() {
		$settings = $this->get_settings();
		return ! empty( $settings['zoho_mail_refresh_token'] );
	}

	public function render_notices() {
		if ( isset( $_GET['zoho-mail-connected'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Zoho Mail connected.', 'ajcore' ) . '</p></div>';
		} elseif ( isset( $_GET['zoho-mail-disconnected'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Zoho Mail disconnected.', 'ajcore' ) . '</p></div>';
		} elseif ( isset( $_GET['zoho-mail-error'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['zoho-mail-error'] ) ) ) . '</p></div>';
		} elseif ( isset( $_GET['saved'] ) && 'zoho' === ( isset( $_GET['src'] ) ? sanitize_key( wp_unslash( $_GET['src'] ) ) : '' ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'ajcore' ) . '</p></div>';
		}
	}

	/** The live shared inbox. */
	public function render_inbox_panel() {
		$settings = $this->get_settings();
		$this->render_inbox( $settings, $this->is_connected() );
	}

	/** Connection settings (the Pipeline tab keeps them collapsed behind the Zoho gear). */
	/** The Zoho API Console for the saved data center. */
	public function console_url( $data_center = '' ) {
		$dc = '' !== (string) $data_center ? (string) $data_center : (string) $this->get_settings()['zoho_mail_data_center'];
		return 'https://api-console.zoho.' . ( in_array( $dc, array( 'com', 'eu', 'in', 'com.au', 'jp' ), true ) ? $dc : 'com' ) . '/';
	}

	public function render_connection_panel( $section = 'all' ) {
		$show_conn    = 'mailbox' !== $section;
		$show_box     = 'connection' !== $section;
		$settings     = $this->get_settings();
		$is_connected = ! empty( $settings['zoho_mail_refresh_token'] );
		$can_connect  = ! empty( $settings['zoho_mail_client_id'] ) && ! empty( $settings['zoho_mail_client_secret'] );
		$redirect_uri = rest_url( 'ajcore/v1/zoho-mail/oauth/callback' );

		// A random token in a transient (not a user-tied nonce) survives Zoho's redirect back, which carries no WP auth.
		// One code per page load, and only the panel that shows the Connect button makes it (a second panel used to overwrite it).
		static $state = '';
		if ( $show_conn && '' === $state ) {
			$state = wp_generate_password( 32, false );
			$valid = array_filter( (array) get_transient( 'ajcore_zoho_mail_oauth_state' ), 'is_string' );
			$valid[] = $state;
			set_transient( 'ajcore_zoho_mail_oauth_state', array_slice( array_values( $valid ), -5 ), 10 * MINUTE_IN_SECONDS );
		}
		$authorize_url = add_query_arg( array(
			// accounts: find the login's own account; messages.ALL: the Shared Mailbox API; folders: message bodies.
			'scope'         => 'ZohoMail.accounts.READ,ZohoMail.messages.ALL,ZohoMail.folders.READ',
			'client_id'     => (string) $settings['zoho_mail_client_id'],
			'response_type' => 'code',
			'access_type'   => 'offline',
			'redirect_uri'  => $redirect_uri,
			'prompt'        => 'consent',
			'state'         => $state,
		), 'https://' . $this->accounts_host( $settings['zoho_mail_data_center'] ) . '/oauth/v2/auth' );
		$disconnect_url = wp_nonce_url( admin_url( 'admin-post.php?action=ajcore_ra_zoho_mail_disconnect' ), 'ajcore_zoho_mail_disconnect' );
		?>
		<div class="ajmr-conn">
			<?php if ( $show_conn ) : ?>
			<?php
			$console = $this->console_url( $settings['zoho_mail_data_center'] );
			$home    = untrailingslashit( home_url( '/' ) );
			$client_name = AJCore_Extensions::site_client_name(); // letters and digits only (Zoho allows no spaces or hyphens), e.g. AJCoreNcllcDdev
			$rows    = array(
				array( __( 'Client Name', 'ajcore' ), $client_name ), // letters and digits only; one per site, e.g. AJCoreNcllcDdev
				array( __( 'Homepage URL', 'ajcore' ), $home ),
				array( __( 'Authorized Redirect URI', 'ajcore' ), $redirect_uri ),
			);
			?>
			<div id="ajmr-zoho-help" class="ajmr-guide" hidden>
				<ol>
					<li><?php esc_html_e( 'Open the Zoho API Console (not the Mail Admin Console) and sign in as a Zoho user who is a member of the shared mailboxes.', 'ajcore' ); ?> <a class="button" href="<?php echo esc_url( $console ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open API Console', 'ajcore' ); ?> &#8599;</a></li>
					<li><?php esc_html_e( 'Click Add Client and choose Server-based Applications.', 'ajcore' ); ?></li>
					<li><?php esc_html_e( 'Enter these values (use the copy buttons):', 'ajcore' ); ?>
						<table class="ajmr-guide-vals">
							<?php foreach ( $rows as $r ) : ?>
								<tr><th><?php echo esc_html( $r[0] ); ?></th><td><code><?php echo esc_html( $r[1] ); ?></code></td><td><button type="button" class="button button-small ajmr-copy" data-copy="<?php echo esc_attr( $r[1] ); ?>"><?php esc_html_e( 'Copy', 'ajcore' ); ?></button></td></tr>
							<?php endforeach; ?>
						</table>
					</li>
					<li><?php esc_html_e( 'Click Create. Copy the Client ID and Client Secret from the Client Secret tab into the fields below, set the Data center to match your Zoho domain, and Save.', 'ajcore' ); ?></li>
					<li><?php esc_html_e( 'Click Connect Zoho Mail and sign in as that same user. Access requested: accounts (read), messages, folders (read). No Organization ID is needed.', 'ajcore' ); ?></li>
					<li><?php esc_html_e( 'Each pipeline then gets its own shared mailbox address on its own screen (the gear tile). The login here is shared by all of them.', 'ajcore' ); ?></li>
				</ol>
				<script>
				( function () {
					document.querySelectorAll( '.ajmr-copy' ).forEach( function ( b ) {
						b.addEventListener( 'click', function () {
							var v = b.getAttribute( 'data-copy' ), done = function () { var o = b.textContent; b.textContent = 'Copied'; setTimeout( function () { b.textContent = o; }, 1200 ); };
							if ( navigator.clipboard ) { navigator.clipboard.writeText( v ).then( done ); } else { var a = document.createElement( 'textarea' ); a.value = v; document.body.appendChild( a ); a.select(); document.execCommand( 'copy' ); a.remove(); done(); }
						} );
					} );
				} )();
				</script>
			</div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:720px">
				<input type="hidden" name="action" value="ajcore_ra_save_zoho_mail">
				<input type="hidden" name="section" value="<?php echo esc_attr( $section ); ?>">
				<?php wp_nonce_field( 'ajcore_ra_save_zoho_mail' ); ?>
				<table class="form-table" role="presentation">
					<?php if ( $show_conn ) : ?>
					<tr><th><label for="zoho_mail_client_id"><?php esc_html_e( 'Client ID', 'ajcore' ); ?></label></th><td><input type="text" class="regular-text" name="zoho_mail_client_id" id="zoho_mail_client_id" value="<?php echo esc_attr( $settings['zoho_mail_client_id'] ); ?>" autocomplete="off"></td></tr>
					<tr><th><label for="zoho_mail_client_secret"><?php esc_html_e( 'Client Secret', 'ajcore' ); ?></label></th><td><input type="text" class="regular-text" name="zoho_mail_client_secret" id="zoho_mail_client_secret" value="" placeholder="<?php echo ! empty( $settings['zoho_mail_client_secret'] ) ? esc_attr__( '•••••••• (saved — leave blank to keep)', 'ajcore' ) : ''; ?>" autocomplete="off"></td></tr>
					<?php endif; ?>
					<?php if ( $show_box ) : ?>
					<tr><th><label for="zoho_mail_account_email"><?php esc_html_e( 'Shared Mailbox Address', 'ajcore' ); ?></label></th><td><input type="email" class="regular-text" name="zoho_mail_account_email" id="zoho_mail_account_email" value="<?php echo esc_attr( $settings['zoho_mail_account_email'] ); ?>"></td></tr>
					<tr><th><label for="zoho_mail_mailboxes"><?php esc_html_e( 'Other shared mailboxes', 'ajcore' ); ?></label></th><td><textarea name="zoho_mail_mailboxes" id="zoho_mail_mailboxes" rows="3" class="large-text" placeholder="shop@example.com | purchases"><?php echo esc_textarea( $settings['zoho_mail_mailboxes'] ); ?></textarea><p class="description"><?php esc_html_e( 'One per line: address | what it is for. Sub-pipelines (e.g. Purchases) read these with the same Zoho login. "Find shared mailboxes" below lists what this login can read.', 'ajcore' ); ?></p></td></tr>
					<?php $filter_managed = AJCore_Pipeline::instance()->filter_managed( 'zoho' ); $filter_ro = $filter_managed ? ' readonly' : ''; ?>
					<?php if ( $filter_managed ) : ?>
						<tr><th><?php esc_html_e( 'Filter', 'ajcore' ); ?></th><td><strong><?php esc_html_e( 'Set by AJCore-RA', 'ajcore' ); ?></strong>: <code><?php echo esc_html( '' !== $this->intake_filter_summary() ? $this->intake_filter_summary() : __( 'every message', 'ajcore' ) ); ?></code><p class="description"><?php esc_html_e( 'The fields below are not in use while it is set.', 'ajcore' ); ?></p></td></tr>
					<?php endif; ?>
					<tr><th><label for="zoho_mail_filter_subject"><?php esc_html_e( 'Subject contains', 'ajcore' ); ?></label></th><td><input type="text" class="regular-text" name="zoho_mail_filter_subject" id="zoho_mail_filter_subject"<?php echo $filter_ro; ?> value="<?php echo esc_attr( $settings['zoho_mail_filter_subject'] ); ?>" placeholder="<?php echo esc_attr__( 'Secretary of State, Filing', 'ajcore' ); ?>"><p class="description"><?php esc_html_e( 'Comma-separated; any one matches.', 'ajcore' ); ?></p></td></tr>
					<tr><th><label for="zoho_mail_filter_sender"><?php esc_html_e( 'Sender contains', 'ajcore' ); ?></label></th><td><input type="text" class="regular-text" name="zoho_mail_filter_sender" id="zoho_mail_filter_sender"<?php echo $filter_ro; ?> value="<?php echo esc_attr( $settings['zoho_mail_filter_sender'] ); ?>" placeholder="<?php echo esc_attr__( 'sosnc.gov', 'ajcore' ); ?>"><p class="description"><?php esc_html_e( 'Name or address, comma-separated; any one matches.', 'ajcore' ); ?></p></td></tr>
					<tr><th><label for="zoho_mail_filter_text"><?php esc_html_e( 'Anywhere', 'ajcore' ); ?></label></th><td><input type="text" class="regular-text" name="zoho_mail_filter_text" id="zoho_mail_filter_text"<?php echo $filter_ro; ?> value="<?php echo esc_attr( $settings['zoho_mail_filter_text'] ); ?>"><p class="description"><?php esc_html_e( 'Optional: matches the subject, sender or preview. All filters blank = every message.', 'ajcore' ); ?></p></td></tr>
					<tr><th><label for="zoho_mail_filter_match"><?php esc_html_e( 'Match', 'ajcore' ); ?></label></th><td><select name="zoho_mail_filter_match" id="zoho_mail_filter_match"<?php echo $filter_managed ? ' disabled' : ''; ?>><option value="all" <?php selected( 'any' === $settings['zoho_mail_filter_match'] ? 'any' : 'all', 'all' ); ?>><?php esc_html_e( 'All filled fields (narrow)', 'ajcore' ); ?></option><option value="any" <?php selected( $settings['zoho_mail_filter_match'], 'any' ); ?>><?php esc_html_e( 'Any filled field (broad)', 'ajcore' ); ?></option></select></td></tr>
					<?php endif; ?>
					<?php if ( $show_conn ) : ?>
					<tr><th><label for="zoho_mail_data_center"><?php esc_html_e( 'Data center', 'ajcore' ); ?></label></th><td><select name="zoho_mail_data_center" id="zoho_mail_data_center"><?php foreach ( array( 'com' => 'zoho.com (US)', 'eu' => 'zoho.eu', 'in' => 'zoho.in', 'com.au' => 'zoho.com.au', 'jp' => 'zoho.jp' ) as $dc_key => $dc_label ) : ?><option value="<?php echo esc_attr( $dc_key ); ?>" <?php selected( $settings['zoho_mail_data_center'], $dc_key ); ?>><?php echo esc_html( $dc_label ); ?></option><?php endforeach; ?></select></td></tr>
					<?php endif; ?>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'ajcore' ); ?></button></p>
			</form>
			<?php if ( $show_conn ) : ?>
			<p>
				<?php if ( $can_connect ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $authorize_url ); ?>"><?php echo esc_html( $is_connected ? __( 'Reconnect Zoho Mail', 'ajcore' ) : __( 'Connect Zoho Mail', 'ajcore' ) ); ?></a>
				<?php else : ?>
					<button type="button" class="button" disabled><?php esc_html_e( 'Connect Zoho Mail', 'ajcore' ); ?></button> <span class="description"><?php esc_html_e( 'Save a Client ID and Client Secret first.', 'ajcore' ); ?></span>
				<?php endif; ?>
				<?php if ( $is_connected ) : ?>
					<button type="button" class="button" id="ajra-zm-test"><?php esc_html_e( 'Test Connection', 'ajcore' ); ?></button>
					<a class="button" href="<?php echo esc_url( $disconnect_url ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Disconnect Zoho Mail?', 'ajcore' ) ); ?>');"><?php esc_html_e( 'Disconnect', 'ajcore' ); ?></a>
				<?php endif; ?>
			</p>
			<div id="ajra-zm-result" style="display:none;margin:10px 0;padding:10px 14px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px"></div>
			<?php if ( $is_connected ) : ?>
				<h4 style="margin-bottom:4px"><?php esc_html_e( 'Shared mailboxes this login can read', 'ajcore' ); ?></h4>
				<p><button type="button" class="button" id="ajra-zm-diag"><?php esc_html_e( 'Find shared mailboxes', 'ajcore' ); ?></button></p>
				<div id="ajra-zm-diag-result" style="display:none;margin:10px 0;padding:10px 14px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px"></div>
			<?php endif; ?>
			<?php endif; // $show_conn ?>
			<?php
			foreach ( array( 'ajcore_zoho_mail_api_debug' => __( 'Last raw Zoho Mail API response', 'ajcore' ) ) as $debug_key => $debug_label ) {
				$debug = get_transient( $debug_key );
				if ( empty( $debug ) || ! is_array( $debug ) ) {
					continue;
				}
				$decoded = json_decode( $debug['body'], true );
				$pretty  = null !== $decoded ? wp_json_encode( $decoded, JSON_PRETTY_PRINT ) : $debug['body'];
				echo '<details style="margin-top:10px"><summary>' . esc_html( $debug_label ) . ' — ' . esc_html( $debug['url'] ) . ' — HTTP ' . esc_html( $debug['status'] ) . ' — ' . esc_html( $debug['at'] ) . '</summary><pre style="max-height:320px;overflow:auto;background:#1d2327;color:#f0f0f1;padding:12px;font-size:12px;white-space:pre-wrap">' . esc_html( $pretty ) . '</pre></details>';
			}
			?>
		</div>
		<script>
		(function () {
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
			var testUrl = <?php echo wp_json_encode( rest_url( 'ajcore/v1/zoho-mail/test' ) ); ?>;
			var diagUrl = <?php echo wp_json_encode( rest_url( 'ajcore/v1/zoho-mail/diagnose' ) ); ?>;
			function esc(s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; }
			function call(url, btn, box, render) {
				btn.disabled = true; box.style.display = 'none';
				fetch(url, { headers: { 'X-WP-Nonce': nonce }, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (d) { box.innerHTML = render(d || {}); box.style.display = 'block'; })
					.catch(function () { box.innerHTML = 'Request to the site failed.'; box.style.display = 'block'; })
					.then(function () { btn.disabled = false; });
			}
			var t = document.getElementById('ajra-zm-test');
			if (t) { t.addEventListener('click', function () {
				call(testUrl, t, document.getElementById('ajra-zm-result'), function (d) {
					if (!d.success) { return '<strong style="color:#b32d2e">Test failed</strong><br>' + esc(d.message || 'Unknown error.'); }
					return '<strong style="color:#007017">Connection works</strong><br>Folders: ' + esc((d.folders || []).join(', ')) + '<br>Recent: ' + ((d.recent_messages || []).length ? '<ul>' + d.recent_messages.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>' : 'none');
				});
			}); }
			var g = document.getElementById('ajra-zm-diag');
			if (g) { g.addEventListener('click', function () {
				call(diagUrl, g, document.getElementById('ajra-zm-diag-result'), function (d) {
					if (!d.success) { return '<strong style="color:#b32d2e">Lookup failed</strong><br>' + esc(d.message || 'Unknown error.'); }
					if (!(d.mailboxes || []).length) { return '<strong style="color:#b32d2e">None found</strong> — this login is not a member of any shared mailbox it can read.'; }
					return '<ul>' + d.mailboxes.map(function (m) { return '<li><strong>' + esc(m.address) + '</strong> (' + esc(m.name) + ') — ' + esc(m.total) + ' messages, ' + esc(m.unread) + ' unread</li>'; }).join('') + '</ul>Copy the address you want into Shared Mailbox Address.';
				});
			}); }
		})();
		</script>
		<?php
	}

	private function render_inbox( array $settings, $is_connected ) {
		echo '<div class="ajmr-card">';
		if ( ! $is_connected ) {
			echo '<p>' . esc_html__( 'Zoho is not connected. Open its button above to connect.', 'ajcore' ) . '</p></div>';
			return;
		}
		$views = $this->get_views();
		if ( is_wp_error( $views ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $views->get_error_message() ) . '</p></div></div>';
			return;
		}
		$view  = isset( $_GET['zoho_view'] ) ? sanitize_key( wp_unslash( $_GET['zoho_view'] ) ) : 'all';
		$view  = in_array( $view, array_column( $views, 'folder_id' ), true ) ? $view : 'all';
		$limit = 50;
		$start = isset( $_GET['zoho_start'] ) ? absint( $_GET['zoho_start'] ) : 0;
		$messages = $this->get_recent_messages( $limit, $view, $start );
		if ( is_wp_error( $messages ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $messages->get_error_message() ) . '</p></div></div>';
			return;
		}
		$mailbox = $settings['zoho_mail_connected_email'] ? $settings['zoho_mail_connected_email'] : $settings['zoho_mail_account_email'];
		echo '<p class="ajmr-meta">' . esc_html( sprintf( __( '%s · read-only: reply, assign and archive in Zoho Mail', 'ajcore' ), $mailbox ) ) . '</p>';
		$page_url = static function ( $args ) {
			return add_query_arg( array_merge( array( 'page' => 'ajforms-client-portal', 'tab' => self::TAB, 'src' => 'zoho' ), $args ), admin_url( 'admin.php' ) );
		};
		?>
		<div class="ajmr-pills">
			<?php foreach ( $views as $v ) : ?>
				<a class="<?php echo $view === $v['folder_id'] ? 'is-on' : ''; ?>" href="<?php echo esc_url( $page_url( array( 'zoho_view' => $v['folder_id'] ) ) ); ?>"><?php echo esc_html( $v['name'] ); ?><?php echo $v['unread_count'] > 0 ? '<b>' . (int) $v['unread_count'] . '</b>' : ''; ?></a>
			<?php endforeach; ?>
		</div>
		<table class="widefat striped">
			<thead><tr><th style="width:170px"><?php esc_html_e( 'Date', 'ajcore' ); ?></th><th style="width:220px"><?php esc_html_e( 'From', 'ajcore' ); ?></th><th><?php esc_html_e( 'Subject', 'ajcore' ); ?></th></tr></thead>
			<tbody>
			<?php if ( empty( $messages ) ) : ?>
				<tr><td colspan="3"><?php esc_html_e( 'No messages in this view.', 'ajcore' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $messages as $message ) : ?>
					<tr style="<?php echo $message['is_unread'] ? 'font-weight:700;' : ''; ?>">
						<td><?php echo esc_html( $message['received_at'] ? get_date_from_gmt( $message['received_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '—' ); ?></td>
						<td><?php echo esc_html( $message['from_name'] ? $message['from_name'] : $message['from_email'] ); ?></td>
						<td><?php echo esc_html( $message['subject'] ); ?><?php echo $message['has_attachment'] ? ' <span title="' . esc_attr__( 'Has attachment', 'ajcore' ) . '">📎</span>' : ''; ?><?php if ( '' !== $message['summary'] ) : ?><div style="color:#646970;font-weight:400"><?php echo esc_html( wp_trim_words( $message['summary'], 24 ) ); ?></div><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<p>
			<?php if ( $start > 0 ) : ?><a class="button" href="<?php echo esc_url( $page_url( array( 'zoho_view' => $view, 'zoho_start' => max( 0, $start - $limit ) ) ) ); ?>">&larr; <?php esc_html_e( 'Newer', 'ajcore' ); ?></a><?php endif; ?>
			<?php if ( count( $messages ) >= $limit ) : ?><a class="button" href="<?php echo esc_url( $page_url( array( 'zoho_view' => $view, 'zoho_start' => $start + $limit ) ) ); ?>"><?php esc_html_e( 'Older', 'ajcore' ); ?> &rarr;</a><?php endif; ?>
		</p>
		</div>
		<?php
	}
}
