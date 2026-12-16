<?php
/**
 * Registry for companion plugins (e.g. AJCore-RA) that extend AJCore.
 *
 * Deliberately tiny: an extension calls AJCore_Extensions::register() once it has
 * confirmed AJCore is present. AJCore never loads or requires any extension; an
 * empty registry is the normal state. Bump AJCORE_EXTENSION_API only on a breaking
 * change to this class, so extensions can gate on it.
 * API 2: added rest_namespace() / can_manage_ops() / can_manage_site_ops() so an extension
 * can register routes into AJCore's namespace behind AJCore's own auth.
 * API 3: 'ajforms_settings_defaults' and 'ajcore_portal_overview_defaults' filters; AJCore's
 * own defaults are neutral and extensions supply business-specific ones.
 * API 4: 'ajcore_ra_authorization_enabled' filter gates the Registered Agent Authorization
 * email template (Email Templates tab and the ops send/preview routes).
 * API 5: email templates carry no business text of their own — 'ajcore_default_brand',
 * 'ajcore_business_contact', 'ajcore_ra_authorization_default_body_lines' and
 * 'ajcore_ra_authorization_default_address' filters let an extension supply it.
 * API 6: the Registered Agent authorization email is built and sent by AJCore-RA
 * ('ajcore_ra_authorization_build' / '_send' / '_static_parts' filters); AJForms_Admin::
 * get_email_toolkit() exposes the email helpers an extension needs.
 * API 7: 'ajcore_customer_brand' filter lets an extension claim a customer/lead for another
 * brand (name, sender, 'settings_prefix'); AJCore itself has no University Place values.
 * API 8: 'ajcore_brand_setting_prefixes' filter; AJCore carries no university_* defaults or
 * save handling and preserves stored keys with an extension's brand prefix.
 * API 9: 'ajcore_portal_office_address' filter supplies the portal Overview office address card.
 * API 10: rest_toolkit() and can_use_portal() for extension routes; the compliance API is
 * registered by AJCore-RA, not AJCore.
 * API 11: email toolkit grows (brand, copy_raw, send profile) and the
 * 'ajcore_additional_branded_email_templates' / 'ajcore_preserved_setting_prefixes' filters; the
 * annual-report reminder email, daily job and their templates live in AJCore-RA.
 * API 12: 'ajcore_task_templates' filter (Start from template on the Tasks form) and
 * AJForms_Admin::get_task_toolkit() so an extension can create and update customer tasks.
 * API 13: 'ajcore_portal_menu_default_items' and 'ajcore_portal_tab_content' filters let an extension
 * add a client-portal tab (AJCore-RA's Website tab).
 * API 14/15: 'ajcore_admin_portal_tabs' adds a tab to the Client Portal admin tab bar (label, optional url;
 * no url = opens in the page and is drawn on the 'ajcore_admin_portal_tab_render' action).
 * 'ajcore_current_portal_customer_id' filter returns the logged-in portal user's customer id, the same
 * way the portal pages resolve it.
 * API 16: E-Signatures (BreezeDoc) is registered by AJCore-RA, not AJCore (routes /ops/esign/*, /esign/*, Client Portal tab).
 * API 17: Rentec Direct is registered by AJCore-RA (routes /ops/rentec/*, Client Portal tab, settings, connection test); the
 * (The 'ajcore_expense_invoice_options' filter was removed with the expense-invoices feature.)
 * API 18: Mail (physical mail / service-of-process log: /ops/mail*, /portal/mail, Client Portal tab, notification email and its
 * mail_item / mail_item_sop templates) is registered by AJCore-RA, not AJCore.
 * API 19: Pipeline (OAuth mailbox, /ops/gmail-intake*, /gmail-intake/* incl. the OAuth callback, Client Portal tab,
 * settings, the Documents Filed email and its gmail_intake template). Moved to AJCore-RA in API 19, back in AJCore in API 25.
 * API 20: the email toolkit's 'send' accepts an optional $attachments array (file paths), e.g. AJCore-RA's signed-copy emails.
 * API 21: 'ajcore_partner_site_domain' filter (pins a partner's customers to one site; AJCore has no site domain of
 * its own) and 'ajcore_reservation_location' filter (name/address/url shown on the Reservations page and Zoho events).
 * API 22: 'ajcore_portal_file_settings' filter on the merged Files settings (categories, important/extra groups) so an
 * extension can guarantee its own document categories exist (AJCore-RA: Formation Documents).
 * API 23: the expense-invoices feature was retired (never used); invoices will return as a workflow on Requests.
 * API 24: Zoho Mail (OAuth connection, shared inbox, /zoho-mail/*, /ops/inbox, Client Portal tab) moved to AJCore-RA; back in AJCore in API 25.
 * API 25: Zoho Mail and Pipeline are AJCore features again (class-ajcore-zoho-mail.php, class-ajcore-pipeline.php). Pipeline's
 * business rules stay in extensions via 'ajcore_pipeline_pdf_is_document', 'ajcore_pipeline_suggest_filename',
 * 'ajcore_pipeline_classify_text', 'ajcore_pipeline_filename_labels', 'ajcore_pipeline_skip_category',
 * 'ajcore_pipeline_group_labels', 'ajcore_pipeline_default_address'. The 'ajcore_file_library_before_list' action lets an extension add a card above the
 * Files list (AJCore-RA: shared flyers). Pipeline and Zoho Mail share one "Pipeline" Client Portal tab.
 * API 26: Pipeline is a parent tab with sub-pipelines. 'ajcore_pipeline_views' (key => label, badge int|callable, render callable) lets an
 * extension add a sub-pipeline next to AJCore's own "Filings" (AJCore-RA adds "Purchases"). AJCore_Zoho_Mail reads any shared mailbox by
 * address (optional $address argument) and Zoho labels (list_labels, get_messages_by_label); named mailboxes live in the Zoho settings.
 * API 27: 'ajcore_mail_pipelines' (id => label, module, stages) lets an extension add a mailbox sub-pipeline (Zoho shared mailbox, no filters, emails
 * by date with stages and notes; engine in AJCore_Mail_Pipelines). AJCore-RA registers Invoices, Insurance, HOA; AJCore-HOA registers Invoice, Legal, Closing, Insurance.
 * Marketing (API 27): "Marketing" is a label on a pipeline's emails (they stay in their pipeline; filter to the label, preview, delete to the Zoho Trash). AJCore_Marketing
 * keeps the marketing senders whose future mail is labelled automatically: an extension's pipeline calls AJCore_Marketing::is_marketing_sender() when it reads mail.
 * Request workflow statuses (API 24): 'ajcore_service_status_labels', 'ajcore_service_status_pipelines' (product type => ordered status keys) and
 * 'ajcore_service_request_product_type' let an extension add its own statuses and per-product pipelines; AJCore ships only the generic ones.
 * Workflow actions (API 24): 'ajcore_service_request_quick_actions' (actions array, request, product type, current service status) and
 * 'ajcore_service_request_action_map' (action key => service status) let an extension offer its own next-step buttons.
 * API 28: Telephony Management (modules/telephony, /ops/telephony/*). Extensions supply the lease side through
 * 'ajcore_telephony_assignment_scopes' (scopes, customer_id), 'ajcore_telephony_offboarding_candidates' (list, within_days),
 * 'ajcore_telephony_offboarding_guard' (true|WP_Error, case) and 'ajcore_telephony_resource_in_use' (false|reason, resource,
 * assignment, case). AJCore-RA supplies suite leases.
 * Virtual office onboarding (API 28): 'ajcore_vo_onboarding_send' / '_build' (customer id) let AJCore-RA send and preview that email.
 * Mailbox record (API 28): 'ajcore_customer_profile_saved' (customer id, row before the save) and 'ajcore_customer_file_filed' (file id,
 * emails) run after a Mailbox / VO Profile is saved and after a customer file is added or gets its category.
 * Catalog: extensions add their routes to /docs via the 'ajcore_endpoint_catalog' filter.
 *
 * Moving a route out of AJCore: register it in the extension, delete the AJCore
 * registration and catalog entry in the same change. A private AJCore helper the moved
 * callback needs is either moved too (if only that feature uses it) or made public (if
 * core code also uses it); decide per move, don't pre-expose.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'AJCORE_EXTENSION_API' ) ) {
	define( 'AJCORE_EXTENSION_API', 28 );
}

class AJCore_Extensions {

	/** @var array<string,array> */
	private static $extensions = array();

	/**
	 * @param string $slug Unique id, e.g. "ajcore-ra".
	 * @param array  $args name (string), version (string), diagnostics (callable returning label => value array).
	 * @return bool False if the slug is invalid or already registered.
	 */
	public static function register( $slug, array $args = array() ) {
		$slug = sanitize_key( $slug );
		if ( '' === $slug || isset( self::$extensions[ $slug ] ) ) {
			return false;
		}
		self::$extensions[ $slug ] = wp_parse_args(
			$args,
			array(
				'name'        => $slug,
				'version'     => '',
				'diagnostics' => null,
			)
		);
		return true;
	}

	/** @return array<string,array> */
	public static function all() {
		return self::$extensions;
	}

	/** AJCore's REST namespace; extension routes register here so URLs stay unchanged. */
	/**
	 * The standard name for this site's API clients/keys in other services (Zoho API Console, Rentec API Keys, ...): letters and digits only,
	 * AJCore + site + environment. ncllc.ddev.site -> AJCoreNcllcDdev, ncllcagents.com -> AJCoreNcllcagents.
	 */
	public static function site_client_name() {
		$host  = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$parts = array_values( array_filter( explode( '.', $host ) ) );
		$parts = count( $parts ) > 1 ? array_slice( $parts, 0, -1 ) : $parts;
		return 'AJCore' . implode( '', array_map( static function ( $w ) {
			return ucfirst( preg_replace( '/[^a-z0-9]/', '', strtolower( $w ) ) );
		}, $parts ) );
	}

	public static function rest_namespace() {
		return AJCore_REST_API::NAMESPACE;
	}

	/**
	 * permission_callback for extension routes that must match AJCore's ops routes exactly
	 * (same enabled/master-site/login/role checks). AJCore_REST_API has no state, so a
	 * fresh instance is equivalent to the one that registers the core routes.
	 */
	public static function can_manage_ops( $request = null ) {
		return ( new AJCore_REST_API() )->can_manage_ops_api( $request );
	}

	/** permission_callback matching AJCore's client-portal routes (can_use_portal_api). */
	public static function can_use_portal() {
		return ( new AJCore_REST_API() )->can_use_portal_api();
	}

	/** Portal-DB helpers (db handle, table names, current customer) for extension handlers. */
	public static function rest_toolkit() {
		return ( new AJCore_REST_API() )->get_extension_toolkit();
	}

	/** Same as can_manage_ops() but for site-local routes (matches can_manage_site_ops_api). */
	public static function can_manage_site_ops( $request = null ) {
		return ( new AJCore_REST_API() )->can_manage_site_ops_api( $request );
	}

	/**
	 * Customer billing types offered when adding a customer. Filter 'ajcore_customer_billing_types' lets an
	 * extension add more. Each: key => array( 'label', 'local' (true = AJ Core customer only, not created in
	 * Stripe), 'partner' (partner key to assign, optional), 'hint' ).
	 */
	public static function customer_billing_types() {
		$types = array(
			'direct' => array( 'label' => __( 'Stripe', 'ajforms' ), 'local' => false, 'partner' => '', 'hint' => __( 'Billed through Stripe. Created in Stripe and synced here.', 'ajforms' ) ),
			'local'  => array( 'label' => __( 'Local', 'ajforms' ), 'local' => true, 'partner' => '', 'hint' => __( 'Kept in AJ Core only. Not created in Stripe.', 'ajforms' ) ),
		);
		$types = apply_filters( 'ajcore_customer_billing_types', $types );
		return is_array( $types ) && isset( $types['direct'] ) ? $types : array();
	}

	/** Partner / payer accounts (Partners tab, customer Partner field). Off unless an extension turns it on: 'ajcore_partners_enabled'. */
	public static function partners_enabled() {
		return (bool) apply_filters( 'ajcore_partners_enabled', false );
	}

	/**
	 * AJOps menu items this site offers (route keys). AJ Core's own screens are always listed; an extension adds
	 * the ones it provides through 'ajcore_ops_modules' (e.g. AJ Core RA adds compliance, websites, esign, rentec).
	 */
	public static function ops_modules() {
		$core    = array( 'dashboard', 'leads', 'ajphone', 'customers', 'requests', 'payments', 'reservations', 'files', 'live-chat', 'emails', 'settings' );
		$modules = apply_filters( 'ajcore_ops_modules', $core );
		return array_values( array_unique( array_map( 'sanitize_key', is_array( $modules ) ? $modules : $core ) ) );
	}

	/** Pre-selected billing type. Filter 'ajcore_default_customer_billing_type' lets an extension change it. */
	public static function default_customer_billing_type() {
		$types   = self::customer_billing_types();
		$default = sanitize_key( (string) apply_filters( 'ajcore_default_customer_billing_type', 'direct' ) );
		return isset( $types[ $default ] ) ? $default : 'direct';
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 31 );
	}

	public static function add_menu() {
		add_submenu_page( 'ajforms', __( 'Extensions', 'ajcore' ), __( 'Extensions', 'ajcore' ), 'manage_options', 'ajcore-extensions', array( __CLASS__, 'render_page' ) );
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Extensions', 'ajcore' ) . '</h1>';
		echo '<p>' . esc_html( sprintf( 'AJCore %s · Extension API %d', AJCORE_VERSION, AJCORE_EXTENSION_API ) ) . '</p>';
		if ( ! self::$extensions ) {
			echo '<p>' . esc_html__( 'None registered.', 'ajcore' ) . '</p></div>';
			return;
		}
		foreach ( self::$extensions as $slug => $ext ) {
			echo '<h2>' . esc_html( $ext['name'] ) . ' <small>' . esc_html( $ext['version'] ) . '</small></h2>';
			echo '<table class="widefat striped" style="max-width:600px"><tbody>';
			$rows = is_callable( $ext['diagnostics'] ) ? (array) call_user_func( $ext['diagnostics'] ) : array();
			foreach ( $rows as $label => $value ) {
				echo '<tr><th style="width:40%">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}

AJCore_Extensions::init();
