<?php
/**
 * Plugin Name:       AJ Core
 * Plugin URI:        https://github.com/ssnanda/ajcore
 * Description:       A modular WordPress business toolkit for forms, payments, portals, auth, CRM, and automations.
 * Version: 0.11.134
 * Author:            IT Spector LLC
 * Author URI:        https://itspector.com
 * Update URI:        false
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       ajcore
 * Domain Path:       /languages
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! defined( 'AJCORE_VERSION' ) ) {
	define( 'AJCORE_VERSION', '0.11.134' );
}

if ( ! defined( 'AJCORE_PLUGIN_DIR' ) ) {
	define( 'AJCORE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'AJCORE_PLUGIN_URL' ) ) {
	define( 'AJCORE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

if ( ! defined( 'AJCORE_PLUGIN_BASENAME' ) ) {
	define( 'AJCORE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}

// Registry companion plugins (AJCore-RA, ...) register into; harmless when empty.
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-extensions.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-ops-access.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-addon-updates.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-zoho-mail.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-pipeline.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-pipeline-tab.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-mail-util.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-mail-pipelines.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-cron-monitor.php';
AJCore_Cron_Monitor::init(); // records each WP-Cron run for Settings → Scheduled Jobs
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-leftover-data.php';
AJCore_Leftover_Data::init(); // Settings → System → Leftover Plugin Data
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-marketing.php';
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-page-relay.php';
AJCore_Page_Relay::init();
require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-site-updates.php';
AJCore_Site_Updates::init();
require_once AJCORE_PLUGIN_DIR . 'includes/product-catalog.php';
require_once AJCORE_PLUGIN_DIR . 'includes/product-feeds.php';
require_once AJCORE_PLUGIN_DIR . 'includes/agreement-acceptance.php';

// Reports this install (site, versions) to freeSIEM Core. Must load at the top level
// of this file so its activation hook registers.
require_once AJCORE_PLUGIN_DIR . 'includes/freesiem-dial-home-ajcore.php';
Freesiem_Dial_Home_ajcore::boot( __FILE__ );

if ( ! defined( 'AJCORE_SYNCED_SETTINGS_FILE' ) ) {
	define( 'AJCORE_SYNCED_SETTINGS_FILE', AJCORE_PLUGIN_DIR . 'config/synced-settings.json' );
}

if ( ! defined( 'AJCORE_SYSTEM_FROM_EMAIL' ) ) {
	define( 'AJCORE_SYSTEM_FROM_EMAIL', function_exists( 'get_option' ) ? get_option( 'admin_email' ) : '' );
}

if ( ! defined( 'AJFORMS_VERSION' ) ) {
	define( 'AJFORMS_VERSION', AJCORE_VERSION );
}

if ( ! defined( 'AJFORMS_PLUGIN_DIR' ) ) {
	define( 'AJFORMS_PLUGIN_DIR', AJCORE_PLUGIN_DIR );
}

if ( ! defined( 'AJFORMS_PLUGIN_URL' ) ) {
	define( 'AJFORMS_PLUGIN_URL', AJCORE_PLUGIN_URL );
}

if ( ! defined( 'AJFORMS_PLUGIN_BASENAME' ) ) {
	define( 'AJFORMS_PLUGIN_BASENAME', AJCORE_PLUGIN_BASENAME );
}

if ( ! defined( 'AJFORMS_SYNCED_SETTINGS_FILE' ) ) {
	define( 'AJFORMS_SYNCED_SETTINGS_FILE', AJCORE_SYNCED_SETTINGS_FILE );
}

if ( ! function_exists( 'ajcore_site_domain' ) ) {
	/**
	 * This site's bare domain (no scheme, no www., no port) for building per-site email
	 * addresses. Falls back to "localhost" when nothing resolvable is available.
	 *
	 * @return string e.g. "freesiem.com".
	 */
	function ajcore_site_domain() {
		$host = '';
		if ( function_exists( 'home_url' ) ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		if ( '' === $host && isset( $_SERVER['HTTP_HOST'] ) ) {
			$host = (string) sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
		}

		$host = preg_replace( '/^www\./i', '', strtolower( $host ) );
		// Drop any :port and anything that isn't a plausible hostname character.
		$host = preg_replace( '/[^a-z0-9.\-].*$/', '', (string) $host );

		return '' !== $host ? $host : 'localhost';
	}
}

if ( ! function_exists( 'ajcore_site_mailbox' ) ) {
	/**
	 * A <mailbox>@<this site's domain> address, for per-site plugin mail defaults.
	 * Keeps senders/recipients on the sending site's own domain instead of a shared
	 * hard-coded address, which matters for SPF/DKIM alignment now that this plugin
	 * ships to many sites.
	 *
	 * @param string $mailbox Local part, e.g. "donotreply" or "leads".
	 * @return string e.g. "leads@freesiem.com".
	 */
	function ajcore_site_mailbox( $mailbox ) {
		$mailbox = preg_replace( '/[^a-z0-9._\-]/', '', strtolower( (string) $mailbox ) );
		if ( '' === $mailbox ) {
			$mailbox = 'noreply';
		}

		return $mailbox . '@' . ajcore_site_domain();
	}
}

if ( ! function_exists( 'ajcore_default_system_from_email' ) ) {
	/**
	 * Per-site default "From" address for plugin-sent mail: donotreply@<this site's domain>.
	 *
	 * Used only when no explicit From email has been configured (the "System From Email"
	 * setting, or a form's "Notification From" field).
	 *
	 * @return string e.g. "donotreply@freesiem.com".
	 */
	function ajcore_default_system_from_email() {
		return ajcore_site_mailbox( 'donotreply' );
	}
}

if ( ! function_exists( 'ajcore_default_notification_email' ) ) {
	/**
	 * Per-site default recipient for form notifications: leads@<this site's domain>.
	 *
	 * Seeds the "Default Notification Email" setting and any new form that doesn't
	 * override it. Admins can still point individual forms elsewhere in the builder.
	 *
	 * @return string e.g. "leads@freesiem.com".
	 */
	function ajcore_default_notification_email() {
		return ajcore_site_mailbox( 'leads' );
	}
}

if ( ! function_exists( 'ajcore_generate_service_request_number' ) ) {
	function ajcore_generate_service_request_number( $created_at = null ) {
		$pdb = function_exists( 'ajcore_get_portal_db' ) ? ajcore_get_portal_db() : $GLOBALS['wpdb'];
		$table = $pdb->prefix . 'aj_portal_service_request_number_counters';
		$time = $created_at ? strtotime( (string) $created_at ) : false;
		$month = gmdate( 'Y-m', $time ? $time : time() );
		$pdb->query( $pdb->prepare( "INSERT INTO {$table} (`year_month`, next_seq) VALUES (%s, 1) ON DUPLICATE KEY UPDATE next_seq = LAST_INSERT_ID(next_seq + 1)", $month ) );
		$seq = (int) $pdb->get_var( 'SELECT LAST_INSERT_ID()' );
		return sprintf( '%s-%04d', $month, $seq > 0 ? $seq : 1 );
	}
}

if ( ! function_exists( 'ajcore_backfill_service_request_numbers' ) ) {
	function ajcore_backfill_service_request_numbers() {
		$pdb = function_exists( 'ajcore_get_portal_db' ) ? ajcore_get_portal_db() : $GLOBALS['wpdb'];
		$table = $pdb->prefix . 'aj_portal_service_requests';
		if ( ! $pdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'service_request_number'" ) ) return;
		$lock_name = 'ajcore_service_request_number_backfill';
		$got_lock = (bool) $pdb->get_var( $pdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( ! $got_lock ) return;
		try {
			// Re-read after acquiring the lock in case another request completed the work while this one waited.
			$rows = $pdb->get_results( "SELECT id, created_at FROM {$table} WHERE service_request_number = '' OR service_request_number IS NULL ORDER BY created_at ASC, id ASC" );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$pdb->update( $table, array( 'service_request_number' => ajcore_generate_service_request_number( $row->created_at ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
			}
		} finally {
			$pdb->query( $pdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}
}

if ( ! function_exists( 'ajcore_resequence_service_request_numbers' ) ) {
	/** Compact legacy monthly numbering after the original unlocked backfill created gaps. */
	function ajcore_resequence_service_request_numbers() {
		$pdb = function_exists( 'ajcore_get_portal_db' ) ? ajcore_get_portal_db() : $GLOBALS['wpdb'];
		$table = $pdb->prefix . 'aj_portal_service_requests';
		$counter = $pdb->prefix . 'aj_portal_service_request_number_counters';
		if ( ! $pdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'service_request_number'" ) ) return false;
		$lock_name = 'ajcore_service_request_number_backfill';
		$got_lock = (bool) $pdb->get_var( $pdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( ! $got_lock ) return false;
		try {
			$rows = $pdb->get_results( "SELECT id, created_at FROM {$table} ORDER BY created_at ASC, id ASC" );
			$counts = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$timestamp = $row->created_at ? strtotime( (string) $row->created_at ) : false;
				$month = gmdate( 'Y-m', $timestamp ? $timestamp : time() );
				$counts[ $month ] = isset( $counts[ $month ] ) ? $counts[ $month ] + 1 : 1;
				$pdb->update( $table, array( 'service_request_number' => sprintf( '%s-%04d', $month, $counts[ $month ] ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
			}
			$pdb->query( "DELETE FROM {$counter}" );
			foreach ( $counts as $month => $count ) {
				$pdb->insert( $counter, array( 'year_month' => $month, 'next_seq' => $count ), array( '%s', '%d' ) );
			}
			return true;
		} finally {
			$pdb->query( $pdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}
}

/** Permanently suppress Hostinger AI's API-token sales notice on AJ Core sites. */
if ( ! function_exists( 'ajcore_suppress_hostinger_ai_token_notice' ) ) {
	function ajcore_suppress_hostinger_ai_token_notice() {
		global $wp_filter;

		if ( empty( $wp_filter['admin_notices'] ) || empty( $wp_filter['admin_notices']->callbacks ) ) {
			return;
		}

		foreach ( $wp_filter['admin_notices']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$handler = isset( $callback['function'] ) ? $callback['function'] : null;
				if ( is_array( $handler ) && is_object( $handler[0] ) && $handler[0] instanceof Hostinger_Ai_Assistant_Notices && 'api_token_plugin_notice' === $handler[1] ) {
					remove_action( 'admin_notices', $handler, $priority );
				}
			}
		}
	}
	add_action( 'admin_init', 'ajcore_suppress_hostinger_ai_token_notice', PHP_INT_MAX );
}

if ( ! function_exists( 'ajforms_get_settings_defaults' ) ) {
	function ajforms_get_settings_defaults() {
		$defaults = array(
			'default_notification_email'    => ajcore_default_notification_email(),
			'default_notification_subject'  => 'New submission for {form_title}',
			'default_notifications_enabled' => '1',
			'default_from_name'             => get_bloginfo( 'name' ),
			'default_reply_to_mode'         => 'submitter',
			'wp_email_templates_enabled'    => '1',
			'wp_email_from_email'           => ajcore_default_system_from_email(),
			'wp_email_from_name'            => get_bloginfo( 'name' ),
			// Outgoing transport. 'smtp' = the settings below, applied in ajcore_configure_smtp_mailer();
			// 'php' = whatever mail() does on this host. SMTP is the default because shared hosts
			// routinely break mail() (see that function's comment) — authenticated submission is the
			// reliable path. Harmless before it's configured: with no smtp_host set, that function
			// bows out and WordPress falls back to mail() exactly as before. See Settings → Email.
			'mail_mode'                     => 'smtp',
			'smtp_host'                     => '',
			'smtp_port'                     => '587',
			'smtp_encryption'               => 'tls',
			'smtp_auth'                     => '1',
			'smtp_username'                 => '',
			'smtp_password'                 => '',
			// On by default: see the envelope-sender block in ajcore_configure_smtp_mailer().
			'smtp_envelope_from_username'   => '1',
			'smtp_label'                    => 'Non-metered',
			// Sender identity for mail sent on this profile. Blank falls back to System From.
			'smtp_from_email'               => '',
			'smtp_from_name'                => '',
			// Profile 2: a metered/transactional provider (ZeptoMail, Postmark, SES…). Unset until a
			// host is entered, in which case everything routed here falls back to profile 1.
			'smtp2_label'                   => 'Metered',
			'smtp2_host'                    => '',
			'smtp2_port'                    => '587',
			'smtp2_encryption'              => 'tls',
			'smtp2_auth'                    => '1',
			'smtp2_username'                => '',
			'smtp2_password'                => '',
			'smtp2_envelope_from_username'  => '1',
			'smtp2_from_email'              => '',
			'smtp2_from_name'               => '',
			// Profile 3: SendFox's transactional API (no SMTP server). Unset until a key is entered.
			'sendfox_api_key'               => '',
			'sendfox_from_email'            => '',
			'sendfox_from_name'             => '',
			// The profile used by anything that doesn't name one: WordPress system mail, and any form
			// or template saved before profiles existed. Set on the AJ Core Mail screen.
			'mail_default_profile'          => 'smtp',
			'wp_password_reset_subject'     => 'Password reset for your Portal Login for ' . get_bloginfo( 'name' ),
			'wp_welcome_email_subject'      => 'Welcome : Your portal access is enabled to ' . get_bloginfo( 'name' ),
			'wp_service_status_subject'     => 'Update on {service_name}: {status_label}',
			'lead_followup_email_subject'   => 'Following up from ' . get_bloginfo( 'name' ),
			// Registered Agent authorization notice: text is supplied by AJCore-RA (blank here) — see the ncllc_only flag
			// on this type in display_email_templates_settings_section(); there is deliberately no
			// university_* variant because University Place Office Suites has no registered-agent
			// address of its own to authorize).
			'ra_authorization_subject'      => '',
			'wp_password_reset_heading'     => 'Set your client portal password',
			'wp_password_reset_body'        => "Hi {name},\nUse the secure button below to create a new password for your client portal account. This link is private and should only be used by you.",
			'wp_welcome_heading'            => 'Welcome to your client portal',
			'wp_welcome_body'               => "Hi {name},\nYour client portal access has been enabled. Use the button below to set your password and sign in securely.",
			'wp_service_status_heading'     => 'Your service request was updated',
			'wp_service_status_body'        => "Hi {name},\nThe status of \"{service_name}\" has changed.",
			'lead_followup_heading'         => "We'd love to hear from you",
			'ra_authorization_heading'      => '',
			// Lines starting with "- " render as the checklist under the address box; every other
			// line is an intro paragraph above it (see split_email_copy_bullets()).
			'ra_authorization_body'         => '',
			'ra_authorization_address'      => '',
			'lead_followup_body'            => "Hi {name},\nWe wanted to follow up on your recent inquiry with " . get_bloginfo( 'name' ) . ". If you have any questions or would like to talk through your options, give us a call — we are happy to help.\nReady to get started? You can review our services and pricing anytime on our website.",
			'wp_password_reset_from_email'  => '',
			'wp_password_reset_from_name'   => '',
			'wp_welcome_from_email'         => '',
			'wp_welcome_from_name'          => '',
			'wp_service_status_from_email'  => '',
			'wp_service_status_from_name'   => '',
			'lead_followup_from_email'      => '',
			'lead_followup_from_name'       => '',
			'ra_authorization_from_email'   => '',
			'ra_authorization_from_name'    => '',
			// Sender identity footer on every branded email (see get_branded_email_footer_parts()).
			// A real postal address is a standard legitimate-sender signal; its absence is one of
			// the few content-level things that measurably hurts transactional deliverability.
			'email_footer_address'          => '',
			// Zoho Mail shared-inbox OAuth app (Inbox settings). client_id/secret/account_email/
			// data_center are admin-entered; the rest are written only by the OAuth callback itself.
			'zoho_mail_client_id'           => '',
			'zoho_mail_client_secret'       => '',
			'zoho_mail_account_email'       => '',
			// The Zoho Organization ID (zoid) — there's no reliable non-partner API to discover
			// this for a regular admin, so it's entered manually. Visible in the Zoho Mail Admin
			// Console under Organization -> Profile.
			'zoho_mail_org_id'              => '',
			// Optional manual override: the Zoho Group ID (zgid) of the Shared Mailbox group,
			// copied from the Admin Console. Skips the org-wide groups list (which has been
			// observed returning an empty list for a Shared Mailbox that demonstrably exists)
			// and fetches that one group directly instead.
			'zoho_mail_group_id'            => '',
			'zoho_mail_data_center'         => 'com',
			'zoho_mail_access_token'        => '',
			'zoho_mail_refresh_token'       => '',
			'zoho_mail_token_expires_at'    => 0,
			'zoho_mail_account_id'          => '',
			'zoho_mail_connected_email'     => '',
			'zoho_mail_connected_at'        => '',
			// Self-hosted Live Chat. Most chat_* / visitor_* keys below are shared across all
			// connected sites and master-controlled (see ajcore_get_chat_setting_keys() — that list
			// rides the 'ajcore_chat_settings' shared row) — the master's Live Chat settings page is
			// the one place they're editable, secondary sites overlay them read-only in
			// ajforms_get_settings(). The one exception is chat_widget_enabled: it is deliberately a
			// LOCAL per-site option (never in ajcore_get_chat_setting_keys(), never overlaid), so each
			// site decides for itself whether the visitor widget shows — even a secondary site on the
			// shared network can switch its own widget off without affecting the others.
			'chat_server_url'               => '',
			// Optional override of chat_server_url for AJCore's own outbound /chat/notify call
			// only (never sent to the browser). In production these are identical and this stays
			// blank — it exists because in local ddev, PHP (inside the ddev container) and the
			// browser resolve "the AJOps server" differently (e.g. http://host.docker.internal:3000
			// vs http://localhost:3000), and no single URL is reachable from both.
			'chat_notify_url'                => '',
			'chat_notify_secret'            => '',
			'chat_ws_token_secret'          => '',
			'chat_internal_secret'          => '',
			// LOCAL per-site — see the note above the Live Chat block. Not shared, not overlaid.
			'chat_widget_enabled'           => '0',
			// LOCAL per-site: what phones get (text = SMS button only, chat = the chat widget, both),
			// and this site's SMS number ('' = the widget's built-in default).
			'chat_phone_mode'               => 'text',
			'chat_text_number'              => '',
			// Passive "want to text us?" nudge — on by default (matches the widget's original
			// always-on behavior, before this toggle existed) so existing sites see no change.
			'chat_engage_popup_enabled'     => '1',
			'chat_engage_popup_delay_seconds' => '25',
			// "Live Visitors" self-identify prompt — a light, dismissible ask (name/email/phone, all
			// optional) shown from the chat widget's presence connection, independent of whether the
			// visitor ever opens the chat panel. Shared/master-controlled, and only has any effect
			// where the (local) chat_widget_enabled switch is also on for that site — the prompt
			// rides the widget's existing presence WebSocket (see ajcore-chat-widget.js).
			'visitor_identify_enabled'      => '0',
			// No fixed-collision floor needed against the engage popup's delay/auto-dismiss window —
			// the widget retries until the engage popup (if any) is off-screen rather than a one-shot
			// check, so any combination of the two delays below is safe.
			'visitor_identify_delay_seconds' => '55',
			// Visitor-facing "visit timer" — a tiny, unlabeled, barely-there number (cumulative
			// seconds on site across every visit, not just this one) shown in a page corner. Shared/
			// master-controlled like the settings above; also only has any effect where the (local)
			// chat_widget_enabled switch is on for that site (the presence connection carries it down).
			'visitor_timer_enabled'         => '0',
			// Business hours gate for the widget's offline banner — a simple "Mon-Fri 09:00-17:00"
			// style string parsed client-side (widget evaluates it against the visitor's local
			// clock), not a full per-day schedule builder.
			'chat_business_hours_enabled'   => '0',
			'chat_business_hours'           => 'Mon-Fri 09:00-17:00',
			// 0 = disabled. Hours of no activity before an open session auto-closes.
			'chat_auto_close_hours'         => '24',
			'chat_transcript_email_subject' => 'Your chat transcript from {site_name}',
			'chat_transcript_email_heading' => 'Here\'s a copy of your chat',
			'chat_transcript_email_body'    => "Hi {name},\nThanks for chatting with us. Here's a copy of your conversation for your records.",
			'default_success_message'       => 'Form submitted successfully.',
			'validation_mode'               => 'native',
			'require_unique_form_names'     => '1',
			'honeypot_enabled'              => '1',
			// Content Filtering (Spam Protection) — checked server-side at submission time,
			// applies automatically to every form's free-text fields (and the blocked-domains
			// list to every Email field), same "no per-form setup needed" reasoning as honeypot.
			'content_filter_block_non_latin'        => '0',
			'content_filter_block_links'            => '0',
			'content_filter_blocked_email_domains'  => '',
			'spam_challenge_provider'       => 'turnstile',
			'recaptcha_site_key'            => '',
			'recaptcha_secret_key'          => '',
			'hcaptcha_site_key'             => '',
			'hcaptcha_secret_key'           => '',
			'turnstile_site_key'            => '',
			'turnstile_secret_key'          => '',
			// Cloudflare IP blocking (Spam Protection -> "Mark Spam" in AJOps). One account-level
			// List ("ajcore_spam_list") plus one zone-level WAF Custom Rule blocking it — see
			// ajcore_cloudflare_block_ip() — so blocking any number of spam IPs over time never
			// creates more than one rule. Needs a token with Account > Account Filter Lists: Edit
			// and Zone > WAF: Edit. account_id/zone_id aren't secrets (both visible in the
			// Cloudflare dashboard) but travel with the token since none of the three works alone.
			'cloudflare_api_token'          => '',
			'cloudflare_account_id'         => '',
			'cloudflare_zone_id'            => '',
			'webhook_url'                     => '',
		'portal_support_phone'            => '',
		'portal_support_email'            => '',
		'ajcore_ops_url'                  => '',
			'asana_enabled'                 => '0',
			'asana_personal_access_token'   => '',
			'asana_workspace_gid'           => '',
			'asana_project_gid'             => '',
			'stripe_mode'                   => 'test',
			'stripe_sandbox_publishable_key' => '',
			'stripe_sandbox_secret_key'      => '',
			'stripe_live_publishable_key'    => '',
			'stripe_live_secret_key'         => '',
			'stripe_publishable_key'        => '',
			'stripe_secret_key'             => '',
			'stripe_products_mode'          => 'all',
			'stripe_selected_prices'        => array(),
			'stripe_late_fees_enabled'       => '0',
			'stripe_late_fee_type'           => 'fixed',
			'stripe_late_fee_amount'         => '25.00',
			'stripe_late_fee_grace_days'     => 5,
			'stripe_late_fee_due_days'       => 7,
			'portal_event_log_retention_days'   => 180,
			'portal_event_log_max_rows'         => 50000,
			'zoho_reservations_enabled'         => '0',
			'zoho_default_timezone'             => 'America/New_York',
			'zoho_calendar_uid'                 => '',
			'zoho_calendar_id'                  => '',
			'zoho_calendar_embed_url'           => '',
			'zoho_resource_uid'                 => '',
			'zoho_schedule_appointment_url'     => '',
			'zoho_resource_freebusy_url'        => 'https://calendar.zoho.com/api/v1/resources/{resourceuid}/freebusy',
			'zoho_api_auth_mode'                => '',
			// Canonical Zoho OAuth setting names.
			'zoho_client_id'                    => '',
			'zoho_client_secret'                => '',
			'zoho_access_token'                 => '',
			'zoho_refresh_token'                => '',
			'zoho_token_expires_at'             => '',
			'zoho_api_domain'                   => '',
			// Legacy aliases kept for backward compatibility (populated from canonical on save).
			'zoho_oauth_client_id'              => '',
			'zoho_oauth_client_secret'          => '',
			'zoho_oauth_api_domain'             => '',
			'zoho_api_token'                    => '',
			'zoho_api_token_expires_at'         => '',
			// One-time code: never stored after successful exchange.
			'zoho_oauth_authorization_code'     => '',
			// Availability failure behavior: 'strict' blocks booking if Zoho check fails;
			// 'lenient' allows it and logs a warning. Portal API defaults lenient.
			'zoho_availability_failure_mode'    => 'lenient',
			'reservation_resource_name'         => 'Conference Room',
			'reservation_resource_key'          => 'conference_room',
			'reservation_menu_label'            => 'Conference Room',
			'reservation_business_hours_label'  => 'Business Hours (Mon–Fri 9am–5pm)',
			'reservation_after_hours_label'     => 'After-Hours / Weekend',
		);

		// Extensions (AJCore-RA) layer their business-specific defaults here; saved settings still win.
		return apply_filters( 'ajforms_settings_defaults', $defaults );
	}
}


if ( ! function_exists( 'ajcore_normalize_stripe_settings' ) ) {
	function ajcore_normalize_stripe_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$mode     = ! empty( $settings['stripe_mode'] ) && 'live' === sanitize_key( (string) $settings['stripe_mode'] ) ? 'live' : 'test';
		$settings['stripe_mode'] = $mode;

		foreach ( array( 'stripe_sandbox_publishable_key', 'stripe_sandbox_secret_key', 'stripe_live_publishable_key', 'stripe_live_secret_key', 'stripe_publishable_key', 'stripe_secret_key' ) as $key ) {
			if ( ! isset( $settings[ $key ] ) ) {
				$settings[ $key ] = '';
			}
		}

		/* Backward compatibility: if an older single-key setting exists, place it into the matching environment bucket in memory. */
		$legacy_publishable = trim( (string) $settings['stripe_publishable_key'] );
		if ( '' !== $legacy_publishable && function_exists( 'ajcore_get_stripe_key_environment' ) ) {
			$environment = ajcore_get_stripe_key_environment( $legacy_publishable );
			if ( 'test' === $environment && '' === trim( (string) $settings['stripe_sandbox_publishable_key'] ) ) {
				$settings['stripe_sandbox_publishable_key'] = $legacy_publishable;
			} elseif ( 'live' === $environment && '' === trim( (string) $settings['stripe_live_publishable_key'] ) ) {
				$settings['stripe_live_publishable_key'] = $legacy_publishable;
			}
		}

		$legacy_secret = trim( (string) $settings['stripe_secret_key'] );
		if ( '' !== $legacy_secret && function_exists( 'ajcore_get_stripe_key_environment' ) ) {
			$environment = ajcore_get_stripe_key_environment( $legacy_secret );
			if ( 'test' === $environment && '' === trim( (string) $settings['stripe_sandbox_secret_key'] ) ) {
				$settings['stripe_sandbox_secret_key'] = $legacy_secret;
			} elseif ( 'live' === $environment && '' === trim( (string) $settings['stripe_live_secret_key'] ) ) {
				$settings['stripe_live_secret_key'] = $legacy_secret;
			}
		}

		$active_prefix = 'live' === $mode ? 'stripe_live' : 'stripe_sandbox';
		$settings['stripe_publishable_key'] = trim( (string) $settings[ $active_prefix . '_publishable_key' ] );
		$settings['stripe_secret_key']      = trim( (string) $settings[ $active_prefix . '_secret_key' ] );

		return $settings;
	}
}

if ( ! function_exists( 'ajforms_get_settings' ) ) {
	function ajforms_get_settings() {
		$raw_saved_settings = get_option( 'ajforms_settings', false );
		$saved_settings     = is_array( $raw_saved_settings ) ? $raw_saved_settings : array();
		$has_saved_settings = false !== $raw_saved_settings && ! empty( $saved_settings );
		if ( ! is_array( $saved_settings ) ) {
			$saved_settings = array();
		}

		$file_settings = ajforms_read_synced_settings_file();
		if ( ! is_array( $file_settings ) ) {
			$file_settings = array();
		}

		if ( ! $has_saved_settings ) {
			$legacy_stripe_settings = ajforms_read_legacy_synced_stripe_settings_file();
			if ( ! empty( $legacy_stripe_settings ) ) {
				$file_settings = array_merge( $file_settings, $legacy_stripe_settings );
			}
		}

		$settings = wp_parse_args(
			array_merge( $file_settings, $saved_settings ),
			ajforms_get_settings_defaults()
		);

		$settings = function_exists( 'ajcore_normalize_stripe_settings' ) ? ajcore_normalize_stripe_settings( $settings ) : $settings;

		if ( ! $has_saved_settings && ! empty( $file_settings ) ) {
			update_option( 'ajforms_settings', $settings );
		}

		// Calendar/reservation settings are shared across sites. The master's local
		// option is the source of truth (it pushes to the shared DB on every save);
		// secondary sites overlay the shared values so they never rely on their own
		// stale local copies.
		if ( function_exists( 'ajcore_is_shared_db_enabled' ) && ajcore_is_shared_db_enabled()
			&& function_exists( 'ajcore_read_shared_calendar_settings' ) ) {
			$is_master = ! function_exists( 'ajcore_is_stripe_sync_owner' ) || ajcore_is_stripe_sync_owner();
			if ( ! $is_master ) {
				$shared_calendar = ajcore_read_shared_calendar_settings();
				if ( ! empty( $shared_calendar ) ) {
					$settings = array_merge( $settings, $shared_calendar );
				}
				if ( function_exists( 'ajcore_read_shared_chat_settings' ) ) {
					$shared_chat = ajcore_read_shared_chat_settings();
					// chat_widget_enabled is a local per-site switch. Older builds (0.7.285–0.7.289)
					// published it into the shared row; drop it here so a stale value there can never
					// override this site's own local choice.
					unset( $shared_chat['chat_widget_enabled'], $shared_chat['chat_phone_mode'], $shared_chat['chat_text_number'] );
					if ( ! empty( $shared_chat ) ) {
						$settings = array_merge( $settings, $shared_chat );
					}
				}
			}
		}

		return $settings;
	}
}

if ( ! function_exists( 'ajcore_get_ops_url' ) ) {
	function ajcore_get_ops_url() {
		$settings = function_exists( 'ajforms_get_settings' ) ? ajforms_get_settings() : array();
		$ops_url = isset( $settings['ajcore_ops_url'] ) ? trim( (string) $settings['ajcore_ops_url'] ) : '';
		if ( '' === $ops_url ) {
			// Legacy standalone option, honored until the settings field is set.
			$ops_url = trim( (string) get_option( 'ajcore_ops_url', '' ) );
		}
		// No built-in fallback: empty means AJOps buttons/links stay hidden.
		$ops_url = trim( (string) apply_filters( 'ajcore_ops_url', $ops_url ) );
		return '' === $ops_url ? '' : untrailingslashit( $ops_url );
	}
}

if ( ! function_exists( 'ajforms_get_synced_setting_keys' ) ) {
	function ajforms_get_synced_setting_keys() {
		return array(
			'honeypot_enabled',
			'spam_challenge_provider',
			'recaptcha_site_key',
			'hcaptcha_site_key',
			'turnstile_site_key',
			'asana_enabled',
			'asana_workspace_gid',
			'asana_project_gid',
			'portal_event_log_retention_days',
			'portal_event_log_max_rows',
		);
	}
}

if ( ! function_exists( 'ajforms_get_stripe_setting_keys' ) ) {
	function ajforms_get_stripe_setting_keys() {
		return array(
			'stripe_mode',
			'stripe_sandbox_publishable_key',
			'stripe_sandbox_secret_key',
			'stripe_live_publishable_key',
			'stripe_live_secret_key',
			'stripe_publishable_key',
			'stripe_secret_key',
		);
	}
}

if ( ! function_exists( 'ajcore_get_secret_setting_keys' ) ) {
	/**
	 * Settings fields that hold credentials and are encrypted at rest in wp_options.
	 */
	function ajcore_get_secret_setting_keys() {
		return array(
			'stripe_sandbox_secret_key',
			'stripe_live_secret_key',
			'stripe_secret_key',
			'recaptcha_secret_key',
			'hcaptcha_secret_key',
			'turnstile_secret_key',
			'asana_personal_access_token',
			'cloudflare_api_token',
			'sendfox_api_key',
		);
	}
}

require_once AJCORE_PLUGIN_DIR . 'includes/settings-encryption.php';

if ( ! function_exists( 'ajcore_encrypt_settings_secrets' ) ) {
	/**
	 * pre_update_option_ajforms_settings filter: every save path stores secrets encrypted.
	 */
	function ajcore_encrypt_settings_secrets( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		foreach ( ajcore_get_secret_setting_keys() as $key ) {
			if ( ! empty( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$settings[ $key ] = ajcore_encrypt_setting_value( $settings[ $key ] );
			}
		}
		return $settings;
	}
}

if ( ! function_exists( 'ajcore_decrypt_settings_secrets' ) ) {
	/**
	 * option_ajforms_settings filter: every read path sees decrypted secrets.
	 */
	function ajcore_decrypt_settings_secrets( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		foreach ( ajcore_get_secret_setting_keys() as $key ) {
			if ( ! empty( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$settings[ $key ] = ajcore_decrypt_setting_value( $settings[ $key ] );
			}
		}
		return $settings;
	}
}

add_filter( 'pre_update_option_ajforms_settings', 'ajcore_encrypt_settings_secrets' );
add_filter( 'option_ajforms_settings', 'ajcore_decrypt_settings_secrets' );

if ( ! function_exists( 'ajcore_maybe_encrypt_saved_settings_secrets' ) ) {
	/**
	 * One-time migration: re-save the settings option so existing plaintext secrets
	 * pass through the encryption filter and land encrypted in the database.
	 */
	function ajcore_maybe_encrypt_saved_settings_secrets() {
		if ( '1' === get_option( 'ajcore_settings_secrets_encrypted' ) ) {
			return;
		}
		$settings = get_option( 'ajforms_settings', false );
		if ( is_array( $settings ) && ! empty( $settings ) ) {
			update_option( 'ajforms_settings', $settings );
		}
		update_option( 'ajcore_settings_secrets_encrypted', '1', false );
	}
}
add_action( 'admin_init', 'ajcore_maybe_encrypt_saved_settings_secrets' );

if ( ! function_exists( 'ajcore_mask_secret_for_display' ) ) {
	/**
	 * "sk_live_…82Uq" style hint for settings screens — never the full key.
	 */
	function ajcore_mask_secret_for_display( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		if ( strlen( $value ) <= 12 ) {
			return '••••';
		}
		return substr( $value, 0, 8 ) . '••••' . substr( $value, -4 );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_api_request' ) ) {
	/**
	 * Thin wrapper around wp_remote_request for Cloudflare's v4 API — every ajcore_cloudflare_*
	 * helper below goes through this so auth headers/timeout/JSON-decoding stay in one place.
	 *
	 * @return array{success:bool,body:array,status:int}|WP_Error
	 */
	function ajcore_cloudflare_api_request( $method, $url, $api_token, $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $api_token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		return array(
			'success' => is_array( $decoded ) && ! empty( $decoded['success'] ),
			'body'    => is_array( $decoded ) ? $decoded : array(),
			'status'  => $status,
		);
	}
}

if ( ! function_exists( 'ajcore_cloudflare_api_error_message' ) ) {
	function ajcore_cloudflare_api_error_message( $body, $status ) {
		$errors = ( is_array( $body ) && ! empty( $body['errors'] ) && is_array( $body['errors'] ) ) ? $body['errors'] : array();
		if ( ! empty( $errors[0]['message'] ) ) {
			return (string) $errors[0]['message'];
		}
		return sprintf( /* translators: %d: HTTP status code */ __( 'Cloudflare request failed with HTTP status %d.', 'ajforms' ), $status );
	}
}

if ( ! function_exists( 'AJCORE_CLOUDFLARE_LIST_NAME' ) ) {
	// Cloudflare list names: lowercase letters/digits/underscores only, no hyphens or spaces.
	define( 'AJCORE_CLOUDFLARE_LIST_NAME', 'ajcore_spam_list' );
	define( 'AJCORE_CLOUDFLARE_RULE_DESCRIPTION', 'AJCore-Spam-List' );
}

if ( ! function_exists( 'ajcore_cloudflare_get_settings' ) ) {
	/**
	 * Pulls + validates the three Cloudflare fields every helper below needs. Centralized so the
	 * "not configured yet" error message is worded identically everywhere it can surface.
	 *
	 * @return array{api_token:string,account_id:string,zone_id:string}|WP_Error
	 */
	function ajcore_cloudflare_get_settings() {
		$settings   = function_exists( 'ajforms_get_settings' ) ? ajforms_get_settings() : array();
		$api_token  = ! empty( $settings['cloudflare_api_token'] ) ? trim( (string) $settings['cloudflare_api_token'] ) : '';
		$account_id = ! empty( $settings['cloudflare_account_id'] ) ? trim( (string) $settings['cloudflare_account_id'] ) : '';
		$zone_id    = ! empty( $settings['cloudflare_zone_id'] ) ? trim( (string) $settings['cloudflare_zone_id'] ) : '';

		if ( '' === $api_token || '' === $account_id || '' === $zone_id ) {
			return new WP_Error( 'ajcore_cloudflare_not_configured', __( 'Cloudflare API Token, Account ID, and Zone ID must all be set on the Spam Protection screen first.', 'ajforms' ) );
		}

		return array( 'api_token' => $api_token, 'account_id' => $account_id, 'zone_id' => $zone_id );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_get_or_create_list' ) ) {
	/**
	 * Finds the account's "ajcore_spam_list" IP list, creating it if this is the first time
	 * anything has been blocked. Not cached across requests — this only runs when a lead is
	 * actually marked spam (a human-triggered, infrequent action) or Test Connection is clicked,
	 * so one fresh lookup per request is cheap and immune to the list having been renamed/deleted
	 * by hand on Cloudflare's side since the last call. Callers doing multiple operations in one
	 * request (Test Connection's block-then-unblock round trip) should call this ONCE and reuse
	 * the id — see the $list_id override on ajcore_cloudflare_block_ip()/unblock_ip() — rather than
	 * let each operation re-resolve it, which is what previously made Test Connection slow enough
	 * to occasionally 502 at the origin (each redundant resolution is its own Cloudflare API call).
	 *
	 * @return array{id:string,created:bool}|WP_Error
	 */
	function ajcore_cloudflare_get_or_create_list( $account_id, $api_token ) {
		$list = ajcore_cloudflare_api_request(
			'GET',
			'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account_id ) . '/rules/lists',
			$api_token
		);
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( $list['success'] ) {
			foreach ( (array) ( $list['body']['result'] ?? array() ) as $existing ) {
				if ( isset( $existing['name'] ) && AJCORE_CLOUDFLARE_LIST_NAME === $existing['name'] ) {
					return array( 'id' => (string) $existing['id'], 'created' => false );
				}
			}
		}

		$created = ajcore_cloudflare_api_request(
			'POST',
			'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account_id ) . '/rules/lists',
			$api_token,
			array(
				'name'        => AJCORE_CLOUDFLARE_LIST_NAME,
				'description' => 'AJCore spam IP blocklist — auto-managed by "Mark Spam" in AJOps, do not edit the name.',
				'kind'        => 'ip',
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( ! $created['success'] || empty( $created['body']['result']['id'] ) ) {
			return new WP_Error( 'ajcore_cloudflare_list_create_failed', ajcore_cloudflare_api_error_message( $created['body'], $created['status'] ) );
		}
		return array( 'id' => (string) $created['body']['result']['id'], 'created' => true );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_find_custom_ruleset' ) ) {
	/**
	 * Finds the zone's http_request_firewall_custom-phase ruleset (the one behind Security rules
	 * -> Custom rules in the dashboard), full rules array included. Deliberately goes through
	 * GET /zones/{id}/rulesets (list) + GET /zones/{id}/rulesets/{ruleset_id} (by ID) rather than
	 * the seemingly-equivalent GET /zones/{id}/rulesets/phases/{phase}/entrypoint shortcut — that
	 * shortcut 403s ("Authentication error") under a token scoped with Zone > WAF: Edit even
	 * though the by-ID/list endpoints it's supposedly a convenience wrapper for work fine with the
	 * exact same token, confirmed by hand against a real zone. Cloudflare-side inconsistency, not
	 * a documented permission difference — this works around it rather than depending on it.
	 *
	 * @return array|null|WP_Error The ruleset (with "id" and "rules"), or null if this zone has
	 *                              no custom ruleset yet.
	 */
	function ajcore_cloudflare_find_custom_ruleset( $zone_id, $api_token ) {
		$list = ajcore_cloudflare_api_request(
			'GET',
			'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $zone_id ) . '/rulesets',
			$api_token
		);
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( ! $list['success'] ) {
			return new WP_Error( 'ajcore_cloudflare_ruleset_list_failed', ajcore_cloudflare_api_error_message( $list['body'], $list['status'] ) );
		}

		$ruleset_id = '';
		foreach ( (array) ( $list['body']['result'] ?? array() ) as $ruleset ) {
			if ( isset( $ruleset['phase'] ) && 'http_request_firewall_custom' === $ruleset['phase'] ) {
				$ruleset_id = (string) $ruleset['id'];
				break;
			}
		}
		if ( '' === $ruleset_id ) {
			return null;
		}

		$detail = ajcore_cloudflare_api_request(
			'GET',
			'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $zone_id ) . '/rulesets/' . rawurlencode( $ruleset_id ),
			$api_token
		);
		if ( is_wp_error( $detail ) ) {
			return $detail;
		}
		if ( ! $detail['success'] || empty( $detail['body']['result']['id'] ) ) {
			return new WP_Error( 'ajcore_cloudflare_ruleset_get_failed', ajcore_cloudflare_api_error_message( $detail['body'], $detail['status'] ) );
		}
		return $detail['body']['result'];
	}
}

if ( ! function_exists( 'ajcore_cloudflare_ensure_custom_rule' ) ) {
	/**
	 * Makes sure exactly one WAF Custom Rule exists on the zone blocking traffic from the list —
	 * "ip.src in $ajcore_spam_list" — creating the zone's custom-rules entrypoint ruleset first if
	 * this zone has never had one. One rule total regardless of how many IPs the list holds later.
	 * Callers doing multiple operations in one request should call this ONCE and skip re-checking
	 * — see the $skip_rule_check param on ajcore_cloudflare_block_ip().
	 *
	 * @return array{created:bool}|WP_Error
	 */
	function ajcore_cloudflare_ensure_custom_rule( $zone_id, $api_token ) {
		$expression = 'ip.src in $' . AJCORE_CLOUDFLARE_LIST_NAME;

		$entrypoint = ajcore_cloudflare_find_custom_ruleset( $zone_id, $api_token );
		if ( is_wp_error( $entrypoint ) ) {
			return $entrypoint;
		}

		if ( null !== $entrypoint ) {
			foreach ( (array) ( $entrypoint['rules'] ?? array() ) as $rule ) {
				if ( isset( $rule['expression'] ) && $expression === $rule['expression'] ) {
					return array( 'created' => false ); // Already there.
				}
			}
			// Ruleset exists, our rule doesn't yet — add it without touching any existing rules.
			$added = ajcore_cloudflare_api_request(
				'POST',
				'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $zone_id ) . '/rulesets/' . rawurlencode( (string) $entrypoint['id'] ) . '/rules',
				$api_token,
				array(
					'action'      => 'block',
					'expression'  => $expression,
					'description' => AJCORE_CLOUDFLARE_RULE_DESCRIPTION,
					'enabled'     => true,
				)
			);
			if ( is_wp_error( $added ) ) {
				return $added;
			}
			if ( ! $added['success'] ) {
				return new WP_Error( 'ajcore_cloudflare_rule_add_failed', ajcore_cloudflare_api_error_message( $added['body'], $added['status'] ) );
			}
			return array( 'created' => true );
		}

		// 404 (or any non-success) on the entrypoint GET means this zone has no custom ruleset at
		// all yet — create it with our rule as its first entry.
		$created = ajcore_cloudflare_api_request(
			'POST',
			'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $zone_id ) . '/rulesets',
			$api_token,
			array(
				'name'  => 'default',
				'kind'  => 'zone',
				'phase' => 'http_request_firewall_custom',
				'rules' => array(
					array(
						'action'      => 'block',
						'expression'  => $expression,
						'description' => AJCORE_CLOUDFLARE_RULE_DESCRIPTION,
						'enabled'     => true,
					),
				),
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( ! $created['success'] ) {
			return new WP_Error( 'ajcore_cloudflare_ruleset_create_failed', ajcore_cloudflare_api_error_message( $created['body'], $created['status'] ) );
		}
		return array( 'created' => true );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_find_list_item' ) ) {
	/**
	 * @return array|null|WP_Error The matching item (with its own "id", distinct from the IP
	 *                             string, needed to delete it later), null if not present.
	 */
	function ajcore_cloudflare_find_list_item( $account_id, $list_id, $api_token, $ip ) {
		$search = ajcore_cloudflare_api_request(
			'GET',
			'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account_id ) . '/rules/lists/' . rawurlencode( $list_id ) . '/items?search=' . rawurlencode( $ip ),
			$api_token
		);
		if ( is_wp_error( $search ) ) {
			return $search;
		}
		if ( ! $search['success'] ) {
			return new WP_Error( 'ajcore_cloudflare_list_search_failed', ajcore_cloudflare_api_error_message( $search['body'], $search['status'] ) );
		}
		foreach ( (array) ( $search['body']['result'] ?? array() ) as $item ) {
			if ( isset( $item['ip'] ) && $ip === $item['ip'] ) {
				return $item;
			}
		}
		return null;
	}
}

if ( ! function_exists( 'ajcore_cloudflare_poll_bulk_operation' ) ) {
	/**
	 * List item add/remove calls are async on Cloudflare's side — they return an operation_id
	 * immediately rather than confirming completion. Polls briefly (these normally finish in well
	 * under a second for a single item); if it hasn't confirmed by the last attempt, treats it as
	 * "submitted" rather than failing the whole action over a slow poll.
	 */
	function ajcore_cloudflare_poll_bulk_operation( $account_id, $operation_id, $api_token, $attempts = 3 ) {
		for ( $i = 0; $i < $attempts; $i++ ) {
			$check = ajcore_cloudflare_api_request(
				'GET',
				'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $account_id ) . '/rules/lists/bulk_operations/' . rawurlencode( $operation_id ),
				$api_token
			);
			if ( ! is_wp_error( $check ) && $check['success'] && isset( $check['body']['result']['status'] ) ) {
				$op_status = (string) $check['body']['result']['status'];
				if ( 'completed' === $op_status ) {
					return true;
				}
				if ( 'failed' === $op_status ) {
					return new WP_Error( 'ajcore_cloudflare_bulk_op_failed', ! empty( $check['body']['result']['error'] ) ? (string) $check['body']['result']['error'] : __( 'Cloudflare list update failed.', 'ajforms' ) );
				}
			}
			if ( $i < $attempts - 1 ) {
				usleep( 250000 ); // 0.25s between polls.
			}
		}
		return true; // Submitted but not confirmed within the poll window — not treated as failure.
	}
}

if ( ! function_exists( 'ajcore_cloudflare_block_ip' ) ) {
	/**
	 * Adds one IP address to the account's shared "ajcore_spam_list" — a single Cloudflare List
	 * that one WAF Custom Rule (AJCore-Spam-List) blocks in its entirety, so blocking any number of
	 * spam IPs over time never creates more than one rule and never touches the zone's limited
	 * Custom Rules quota. First call ever (or the first after either has been deleted by hand)
	 * transparently creates the list and the rule; every call after that just appends to the list.
	 * Requires cloudflare_api_token, cloudflare_account_id, and cloudflare_zone_id in settings.
	 *
	 * @param string      $ip               IPv4 or IPv6 address to block.
	 * @param string      $note             Freeform comment stored on the list item (shows in
	 *                                      Cloudflare's dashboard).
	 * @param string|null $list_id          Skip re-resolving the list when the caller already has
	 *                                      it (e.g. Test Connection doing block-then-unblock in one
	 *                                      request) — saves a Cloudflare round trip per call.
	 * @param bool        $skip_rule_check  Skip re-verifying the WAF rule exists, for the same
	 *                                      reason — only safe when the caller already confirmed it
	 *                                      in this same request.
	 * @return array{blocked:bool,already_existed:bool}|WP_Error
	 */
	function ajcore_cloudflare_block_ip( $ip, $note = '', $list_id = null, $skip_rule_check = false ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return new WP_Error( 'ajcore_invalid_ip', __( 'Not a valid IP address.', 'ajforms' ) );
		}

		$config = ajcore_cloudflare_get_settings();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		if ( null === $list_id ) {
			$list = ajcore_cloudflare_get_or_create_list( $config['account_id'], $config['api_token'] );
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			$list_id = $list['id'];
		}

		if ( ! $skip_rule_check ) {
			$rule_ready = ajcore_cloudflare_ensure_custom_rule( $config['zone_id'], $config['api_token'] );
			if ( is_wp_error( $rule_ready ) ) {
				return $rule_ready;
			}
		}

		$existing = ajcore_cloudflare_find_list_item( $config['account_id'], $list_id, $config['api_token'], $ip );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( null !== $existing ) {
			return array( 'blocked' => true, 'already_existed' => true );
		}

		$added = ajcore_cloudflare_api_request(
			'POST',
			'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $config['account_id'] ) . '/rules/lists/' . rawurlencode( $list_id ) . '/items',
			$config['api_token'],
			array( array( 'ip' => $ip, 'comment' => '' !== $note ? substr( $note, 0, 500 ) : sprintf( 'AJCore: blocked %s', $ip ) ) )
		);
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		if ( ! $added['success'] || empty( $added['body']['result']['operation_id'] ) ) {
			return new WP_Error( 'ajcore_cloudflare_block_failed', ajcore_cloudflare_api_error_message( $added['body'], $added['status'] ) );
		}

		$polled = ajcore_cloudflare_poll_bulk_operation( $config['account_id'], $added['body']['result']['operation_id'], $config['api_token'] );
		if ( is_wp_error( $polled ) ) {
			return $polled;
		}

		return array( 'blocked' => true, 'already_existed' => false );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_unblock_ip' ) ) {
	/**
	 * Removes one IP from the shared list — used by the Test Connection flow to clean up its own
	 * dummy test IP, and available generally as the inverse of ajcore_cloudflare_block_ip().
	 *
	 * @param string|null $list_id Skip re-resolving the list when the caller already has it.
	 * @return array{removed:bool}|WP_Error
	 */
	function ajcore_cloudflare_unblock_ip( $ip, $list_id = null ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return new WP_Error( 'ajcore_invalid_ip', __( 'Not a valid IP address.', 'ajforms' ) );
		}

		$config = ajcore_cloudflare_get_settings();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		if ( null === $list_id ) {
			$list = ajcore_cloudflare_get_or_create_list( $config['account_id'], $config['api_token'] );
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			$list_id = $list['id'];
		}

		$existing = ajcore_cloudflare_find_list_item( $config['account_id'], $list_id, $config['api_token'], $ip );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( null === $existing ) {
			return array( 'removed' => true ); // Nothing to do.
		}

		$removed = ajcore_cloudflare_api_request(
			'DELETE',
			'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode( $config['account_id'] ) . '/rules/lists/' . rawurlencode( $list_id ) . '/items',
			$config['api_token'],
			array( 'items' => array( array( 'id' => $existing['id'] ) ) )
		);
		if ( is_wp_error( $removed ) ) {
			return $removed;
		}
		if ( ! $removed['success'] || empty( $removed['body']['result']['operation_id'] ) ) {
			return new WP_Error( 'ajcore_cloudflare_unblock_failed', ajcore_cloudflare_api_error_message( $removed['body'], $removed['status'] ) );
		}

		$polled = ajcore_cloudflare_poll_bulk_operation( $config['account_id'], $removed['body']['result']['operation_id'], $config['api_token'] );
		if ( is_wp_error( $polled ) ) {
			return $polled;
		}

		return array( 'removed' => true );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_list_account_zones' ) ) {
	/**
	 * Lists every zone (domain) under the Cloudflare account — used to fan the AJCore-Spam-List
	 * WAF rule out to all of them. True account-level Custom Rules (one rule Cloudflare applies to
	 * every zone automatically) require an Enterprise plan; this account is Free/Pro/Business, so
	 * "block everywhere" instead means creating the same zone-level rule on each zone individually.
	 * They all reference the same account-wide list, so the end result is the same: block an IP
	 * once, and it's blocked on every zone that has this rule.
	 *
	 * @return array<int,array{id:string,name:string}>|WP_Error
	 */
	function ajcore_cloudflare_list_account_zones( $account_id, $api_token ) {
		$zones = array();
		$page  = 1;
		do {
			$list = ajcore_cloudflare_api_request(
				'GET',
				'https://api.cloudflare.com/client/v4/zones?account.id=' . rawurlencode( $account_id ) . '&per_page=50&page=' . $page,
				$api_token
			);
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			if ( ! $list['success'] ) {
				return new WP_Error( 'ajcore_cloudflare_zones_list_failed', ajcore_cloudflare_api_error_message( $list['body'], $list['status'] ) );
			}
			foreach ( (array) ( $list['body']['result'] ?? array() ) as $zone ) {
				if ( ! empty( $zone['id'] ) && ! empty( $zone['name'] ) ) {
					$zones[] = array( 'id' => (string) $zone['id'], 'name' => (string) $zone['name'] );
				}
			}
			$total_pages = isset( $list['body']['result_info']['total_pages'] ) ? (int) $list['body']['result_info']['total_pages'] : 1;
			$page++;
		} while ( $page <= $total_pages );

		return $zones;
	}
}

if ( ! function_exists( 'ajcore_cloudflare_deploy_rule_to_all_zones' ) ) {
	/**
	 * The "block everywhere" fan-out: ensures the AJCore-Spam-List list exists once, then creates
	 * the "ip.src in $ajcore_spam_list" WAF rule on EVERY zone in the account (skipping zones that
	 * already have it). After this runs once, blocking an IP from any single site's Mark Spam
	 * action — or a future account-wide feature — is enforced on every domain, without each site
	 * needing its own Test Connection click first. Requires the API token to have WAF: Edit on
	 * every zone in the account (a token scoped to just one zone will show per-domain errors below
	 * for the zones it can't reach — that's a token-scope problem, not a bug in this function).
	 *
	 * @return array{results:array<int,array{zone:string,status:string,error?:string}>}|WP_Error
	 */
	function ajcore_cloudflare_deploy_rule_to_all_zones() {
		$config = ajcore_cloudflare_get_settings();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$list = ajcore_cloudflare_get_or_create_list( $config['account_id'], $config['api_token'] );
		if ( is_wp_error( $list ) ) {
			return $list;
		}

		$zones = ajcore_cloudflare_list_account_zones( $config['account_id'], $config['api_token'] );
		if ( is_wp_error( $zones ) ) {
			return $zones;
		}
		if ( empty( $zones ) ) {
			return new WP_Error( 'ajcore_cloudflare_no_zones', __( 'No zones found on this Cloudflare account.', 'ajforms' ) );
		}

		$results = array();
		foreach ( $zones as $zone ) {
			$rule = ajcore_cloudflare_ensure_custom_rule( $zone['id'], $config['api_token'] );
			if ( is_wp_error( $rule ) ) {
				$results[] = array( 'zone' => $zone['name'], 'status' => 'error', 'error' => $rule->get_error_message() );
			} else {
				$results[] = array( 'zone' => $zone['name'], 'status' => $rule['created'] ? 'created' : 'already_existed' );
			}
		}

		return array( 'results' => $results );
	}
}

if ( ! function_exists( 'ajcore_cloudflare_run_full_test' ) ) {
	/**
	 * The Spam Protection screen's single "Test Connection" button: proves the token can read,
	 * ensures the list + rule exist (creating them on first run), and blocks a real spam IP
	 * (91.84.124.42 — lead #81, ncllcagents.com "Guide Me" form, marked spam but never confirmed
	 * blocked) to prove write access. Deliberately does NOT unblock it afterward — this is a
	 * one-off manual re-block for that specific IP, not a disposable round-trip test like the old
	 * 192.0.2.1 (RFC 5737 TEST-NET-1) version was. Reports exactly what was newly created vs.
	 * already existed so re-running this after the first time reads as "already set up", not
	 * "created again".
	 *
	 * @return array{list_created:bool,rule_created:bool,note:string,list_id:string,account_id:string}|WP_Error
	 */
	function ajcore_cloudflare_run_full_test() {
		$config = ajcore_cloudflare_get_settings();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		// Resolve the list and the rule exactly ONCE each and reuse them below — letting each of
		// those re-resolve independently (the original version of this function) turned one click
		// into ~20 sequential Cloudflare API calls, slow enough to occasionally 502 at the origin
		// on a real host even though it was fine on fast ddev.
		$list = ajcore_cloudflare_get_or_create_list( $config['account_id'], $config['api_token'] );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$list_id               = $list['id'];
		$list_existed_already  = ! $list['created'];

		$rule = ajcore_cloudflare_ensure_custom_rule( $config['zone_id'], $config['api_token'] );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$rule_existed_already = ! $rule['created'];

		$test_ip = '91.84.124.42';
		$blocked = ajcore_cloudflare_block_ip( $test_ip, 'AJCore Test Connection — manually re-blocked (lead #81, ncllcagents.com)', $list_id, true );
		if ( is_wp_error( $blocked ) ) {
			return $blocked;
		}

		if ( $list_existed_already && $rule_existed_already ) {
			$note = sprintf(
				/* translators: %s: IP address */
				__( 'Success — already set up. List and rule both exist, and %s is now blocked (write access confirmed).', 'ajforms' ),
				$test_ip
			);
		} else {
			$note = sprintf(
				/* translators: 1: setup description, 2: IP address */
				__( 'Success — %1$s %2$s is now blocked (write access confirmed).', 'ajforms' ),
				( ! $list_existed_already && ! $rule_existed_already )
					? __( 'created the AJCore-Spam-List list and rule for the first time.', 'ajforms' )
					: ( ! $list_existed_already ? __( 'created the missing list (rule already existed).', 'ajforms' ) : __( 'created the missing rule (list already existed).', 'ajforms' ) ),
				$test_ip
			);
		}

		return array(
			'list_created' => ! $list_existed_already,
			'rule_created' => ! $rule_existed_already,
			'note'         => $note,
			// So the caller can link straight to "Manage Account -> Configurations -> Lists ->
			// ajcore_spam_list" in the Cloudflare dashboard (dash.cloudflare.com/{account_id}/
			// configurations/lists/{list_id}) instead of making staff hunt for it by hand — that
			// path was confirmed against a real account, not guessed, but Cloudflare has reorganized
			// this UI before, so treat it as best-effort rather than permanent.
			'list_id'      => $list_id,
			'account_id'   => $config['account_id'],
		);
	}
}

if ( ! function_exists( 'ajforms_read_synced_settings_file' ) ) {
	function ajforms_read_synced_settings_file() {
		if ( ! file_exists( AJFORMS_SYNCED_SETTINGS_FILE ) || ! is_readable( AJFORMS_SYNCED_SETTINGS_FILE ) ) {
			return array();
		}

		$raw_settings = file_get_contents( AJFORMS_SYNCED_SETTINGS_FILE );
		if ( false === $raw_settings || '' === trim( $raw_settings ) ) {
			return array();
		}

		$decoded = json_decode( $raw_settings, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return array();
		}

		$synced = array();
		foreach ( ajforms_get_synced_setting_keys() as $key ) {
			if ( array_key_exists( $key, $decoded ) ) {
				$synced[ $key ] = $decoded[ $key ];
			}
		}

		return $synced;
	}
}

if ( ! function_exists( 'ajforms_read_legacy_synced_stripe_settings_file' ) ) {
	function ajforms_read_legacy_synced_stripe_settings_file() {
		if ( ! file_exists( AJFORMS_SYNCED_SETTINGS_FILE ) || ! is_readable( AJFORMS_SYNCED_SETTINGS_FILE ) ) {
			return array();
		}

		$raw_settings = file_get_contents( AJFORMS_SYNCED_SETTINGS_FILE );
		if ( false === $raw_settings || '' === trim( $raw_settings ) ) {
			return array();
		}

		$decoded = json_decode( $raw_settings, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return array();
		}

		$synced = array();
		foreach ( ajforms_get_stripe_setting_keys() as $key ) {
			if ( array_key_exists( $key, $decoded ) ) {
				$synced[ $key ] = $decoded[ $key ];
			}
		}

		return $synced;
	}
}

if ( ! function_exists( 'ajforms_write_synced_settings_file' ) ) {
	function ajforms_write_synced_settings_file( $settings ) {
		if ( ! is_array( $settings ) ) {
			return false;
		}

		$directory = dirname( AJFORMS_SYNCED_SETTINGS_FILE );
		if ( ! file_exists( $directory ) ) {
			wp_mkdir_p( $directory );
		}

		$synced_settings = array();
		foreach ( ajforms_get_synced_setting_keys() as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$synced_settings[ $key ] = $settings[ $key ];
			}
		}

		$encoded = wp_json_encode( $synced_settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		return false !== file_put_contents( AJFORMS_SYNCED_SETTINGS_FILE, $encoded . PHP_EOL, LOCK_EX );
	}
}


if ( ! function_exists( 'ajcore_get_stripe_mode_label' ) ) {
	function ajcore_get_stripe_mode_label( $mode ) {
		$mode = sanitize_key( (string) $mode );

		return 'live' === $mode ? __( 'Live', 'ajforms' ) : __( 'Sandbox', 'ajforms' );
	}
}

if ( ! function_exists( 'ajcore_get_stripe_key_environment' ) ) {
	function ajcore_get_stripe_key_environment( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			return '';
		}

		if ( preg_match( '/^(pk|sk|rk)_test_/', $key ) ) {
			return 'test';
		}

		if ( preg_match( '/^(pk|sk|rk)_live_/', $key ) ) {
			return 'live';
		}

		return 'unknown';
	}
}

if ( ! function_exists( 'ajcore_get_stripe_mode_issues' ) ) {
	function ajcore_get_stripe_mode_issues( $settings, $include_secret = true ) {
		$settings = is_array( $settings ) ? $settings : array();
		$mode     = ! empty( $settings['stripe_mode'] ) && 'live' === sanitize_key( (string) $settings['stripe_mode'] ) ? 'live' : 'test';
		$expected = $mode;
		$issues   = array();
		$keys     = array(
			'publishable' => isset( $settings['stripe_publishable_key'] ) ? (string) $settings['stripe_publishable_key'] : '',
		);

		if ( $include_secret ) {
			$keys['secret'] = isset( $settings['stripe_secret_key'] ) ? (string) $settings['stripe_secret_key'] : '';
		}

		foreach ( $keys as $label => $key ) {
			$environment = ajcore_get_stripe_key_environment( $key );
			if ( '' === $environment || 'unknown' === $environment ) {
				continue;
			}

			if ( $environment !== $expected ) {
				$issues[] = sprintf(
					/* translators: 1: Stripe mode, 2: key label, 3: key environment */
					__( 'Stripe Mode is set to %1$s, but the %2$s key is a %3$s key.', 'ajforms' ),
					ajcore_get_stripe_mode_label( $mode ),
					$label,
					ajcore_get_stripe_mode_label( $environment )
				);
			}
		}

		return $issues;
	}
}

if ( ! function_exists( 'ajcore_get_stripe_mode_badge_data' ) ) {
	function ajcore_get_stripe_mode_badge_data( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$mode     = ! empty( $settings['stripe_mode'] ) && 'live' === sanitize_key( (string) $settings['stripe_mode'] ) ? 'live' : 'test';
		$issues   = ajcore_get_stripe_mode_issues( $settings, true );

		return array(
			'mode'        => $mode,
			'label'       => ajcore_get_stripe_mode_label( $mode ),
			'is_live'     => 'live' === $mode,
			'has_issues'  => ! empty( $issues ),
			'issues'      => $issues,
		);
	}
}

if ( ! function_exists( 'ajcore_get_shared_db_settings' ) ) {
	/**
	 * Returns effective shared-DB settings, with wp-config.php constants taking priority over saved options.
	 *
	 * Supported constants (all optional):
	 *   AJCORE_SHARED_DB_ENABLED        (bool)
	 *   AJCORE_SHARED_DB_HOST           (string)
	 *   AJCORE_SHARED_DB_NAME           (string)
	 *   AJCORE_SHARED_DB_USER           (string)
	 *   AJCORE_SHARED_DB_PASSWORD       (string)
	 *   AJCORE_SHARED_DB_PREFIX         (string)
	 *   AJCORE_MULTISITE_PORTAL_ENABLED (bool)
	 */
	function ajcore_get_shared_db_settings() {
		$saved = get_option( 'ajcore_shared_db_settings', array() );
		$saved = is_array( $saved ) ? $saved : array();

		$s = wp_parse_args(
			$saved,
			array(
				'enabled'    => false,
				'host'       => '',
				'name'       => '',
				'user'       => '',
				'password'   => '',
				'prefix'     => 'wp_',
				'ms_enabled' => false,
				'site_client_portal_enabled' => true,
				'site_forms_enabled'         => true,
				'site_live_chat_enabled'     => true,
			)
		);

		if ( defined( 'AJCORE_SHARED_DB_ENABLED' ) ) {
			$s['enabled'] = (bool) AJCORE_SHARED_DB_ENABLED;
		}
		if ( defined( 'AJCORE_SHARED_DB_HOST' ) ) {
			$s['host'] = (string) AJCORE_SHARED_DB_HOST;
		}
		if ( defined( 'AJCORE_SHARED_DB_NAME' ) ) {
			$s['name'] = (string) AJCORE_SHARED_DB_NAME;
		}
		if ( defined( 'AJCORE_SHARED_DB_USER' ) ) {
			$s['user'] = (string) AJCORE_SHARED_DB_USER;
		}
		if ( defined( 'AJCORE_SHARED_DB_PASSWORD' ) ) {
			$s['password'] = (string) AJCORE_SHARED_DB_PASSWORD;
		}
		if ( defined( 'AJCORE_SHARED_DB_PREFIX' ) ) {
			$s['prefix'] = (string) AJCORE_SHARED_DB_PREFIX;
		}
		if ( defined( 'AJCORE_MULTISITE_PORTAL_ENABLED' ) ) {
			$s['ms_enabled'] = (bool) AJCORE_MULTISITE_PORTAL_ENABLED;
		}

		return $s;
	}
}

if ( ! function_exists( 'ajcore_get_site_features' ) ) {
	/**
	 * Returns the capabilities enabled for this AJCore installation.
	 *
	 * These switches are deliberately local even when the database is shared. Existing
	 * installations default to the full AJCore feature set until an administrator opts out.
	 */
	function ajcore_get_site_features() {
		$settings = ajcore_get_shared_db_settings();

		return array(
			'client_portal' => ! array_key_exists( 'site_client_portal_enabled', $settings ) || ! empty( $settings['site_client_portal_enabled'] ),
			'forms'         => ! array_key_exists( 'site_forms_enabled', $settings ) || ! empty( $settings['site_forms_enabled'] ),
			'live_chat'     => ! array_key_exists( 'site_live_chat_enabled', $settings ) || ! empty( $settings['site_live_chat_enabled'] ),
		);
	}
}

if ( ! function_exists( 'ajcore_is_site_feature_enabled' ) ) {
	function ajcore_is_site_feature_enabled( $feature ) {
		$features = ajcore_get_site_features();
		return isset( $features[ $feature ] ) && $features[ $feature ];
	}
}

if ( ! function_exists( 'ajcore_is_shared_db_enabled' ) ) {
	function ajcore_is_shared_db_enabled() {
		$s = ajcore_get_shared_db_settings();
		return ! empty( $s['enabled'] );
	}
}

if ( ! function_exists( 'ajcore_is_multisite_portal_enabled' ) ) {
	function ajcore_is_multisite_portal_enabled() {
		$s = ajcore_get_shared_db_settings();
		return ! empty( $s['ms_enabled'] ) && ajcore_is_shared_db_enabled();
	}
}

if ( ! function_exists( 'ajcore_get_portal_db' ) ) {
	/**
	 * Returns the wpdb instance for portal (shared) tables.
	 * In multi-site mode with a live shared DB connection: returns the shared DB.
	 * Otherwise: returns the global $wpdb (local database).
	 */
	function ajcore_get_portal_db() {
		if ( ajcore_is_multisite_portal_enabled() ) {
			$shared = ajcore_get_shared_db();
			if ( $shared ) {
				return $shared;
			}
		}
		global $wpdb;
		return $wpdb;
	}
}

if ( ! function_exists( 'ajcore_get_leads_db' ) ) {
	/**
	 * Forms and leads can participate in the shared AJCore network independently
	 * of the Client Portal. Fall back to the local database if the shared
	 * connection is disabled or unavailable.
	 */
	function ajcore_get_leads_db() {
		if ( ajcore_is_shared_db_enabled() && ajcore_is_site_feature_enabled( 'forms' ) ) {
			$shared = ajcore_get_shared_db();
			if ( $shared ) {
				return $shared;
			}
		}
		global $wpdb;
		return $wpdb;
	}
}

if ( ! function_exists( 'ajcore_is_stripe_sync_owner' ) ) {
	/**
	 * Returns true when this site may run Stripe sync/cron/webhook.
	 * Always true for local-only installs (shared DB disabled).
	 * When shared DB is enabled, reads is_master from the aj_shared_sites control table.
	 */
	function ajcore_is_stripe_sync_owner() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		if ( ! ajcore_is_shared_db_enabled() ) {
			return $cached = true;
		}

		$shared_db = ajcore_get_shared_db();
		if ( ! $shared_db ) {
			// A configured shared site must never gain master authority merely because its
			// connection is temporarily unavailable. Fail closed so Stripe jobs and
			// master-owned settings cannot silently run from a secondary installation.
			return $cached = false;
		}

		$uuid = (string) get_option( 'ajcore_site_uuid', '' );
		if ( '' === $uuid ) {
			return $cached = false;
		}

		$table = $shared_db->prefix . 'aj_shared_sites';
		if ( $shared_db->get_var( $shared_db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return $cached = true; // Control table not yet created — schema not initialized yet.
		}

		$is_master = $shared_db->get_var(
			$shared_db->prepare( "SELECT is_master FROM `{$table}` WHERE site_uuid = %s LIMIT 1", $uuid )
		);

		return $cached = ( '1' === (string) $is_master );
	}
}

if ( ! function_exists( 'ajcore_get_addon_versions' ) ) {
	/**
	 * Versions of the AJCore add-on plugins active on this site, keyed by slug. Reported in
	 * the aj_shared_sites control row and /status so the Master's Connected Sites list can
	 * show them beside the AJCore version.
	 *
	 * @return array<string,string>
	 */
	function ajcore_get_addon_versions() {
		return AJCore_Addon_Updates::installed_versions();
	}
}

if ( ! function_exists( 'ajcore_register_site_in_shared_db' ) ) {
	/**
	 * Upserts this site's record in the shared aj_shared_sites control table.
	 * Silently returns if the shared DB is not connected or the table doesn't exist yet.
	 */
	function ajcore_register_site_in_shared_db() {
		$shared_db = ajcore_get_shared_db();
		if ( ! $shared_db ) {
			return;
		}

		$uuid = (string) get_option( 'ajcore_site_uuid', '' );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			update_option( 'ajcore_site_uuid', $uuid, false );
		}

		$table = $shared_db->prefix . 'aj_shared_sites';
		if ( $shared_db->get_var( $shared_db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		if ( ! $shared_db->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'participation'" ) ) {
			$shared_db->query( "ALTER TABLE `{$table}` ADD COLUMN participation longtext NULL AFTER is_master" );
		}
		if ( ! $shared_db->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'ajcore_version'" ) ) {
			$shared_db->query( "ALTER TABLE `{$table}` ADD COLUMN ajcore_version varchar(20) NULL AFTER participation" );
		}
		if ( ! $shared_db->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'update_secret'" ) ) {
			$shared_db->query( "ALTER TABLE `{$table}` ADD COLUMN update_secret varchar(64) NULL AFTER ajcore_version" );
		}
		if ( ! $shared_db->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'addon_versions'" ) ) {
			$shared_db->query( "ALTER TABLE `{$table}` ADD COLUMN addon_versions varchar(255) NULL AFTER ajcore_version" );
		}
		$addon_versions = wp_json_encode( ajcore_get_addon_versions() );

		$features      = function_exists( 'ajcore_get_site_features' ) ? ajcore_get_site_features() : array();
		$participation = wp_json_encode(
			array(
				'client_portal' => ! empty( $features['client_portal'] ),
				'forms_leads'   => ! empty( $features['forms'] ),
				'live_chat'     => ! empty( $features['live_chat'] ),
			)
		);
		$domain   = (string) home_url( '/' );
		$existing = $shared_db->get_row(
			$shared_db->prepare( "SELECT id, update_secret FROM `{$table}` WHERE site_uuid = %s LIMIT 1", $uuid )
		);

		// Each site generates and stores its OWN secret the first time it registers — the Master
		// reads it straight out of this same shared-DB row (it already has direct DB access, no HTTP
		// round trip needed) to authenticate the remote-update request it sends this site later. No
		// new cross-site auth flow: it's the same "coordinate via the shared table" pattern already
		// used for participation/last_seen.
		$update_secret = $existing && ! empty( $existing->update_secret ) ? $existing->update_secret : wp_generate_password( 40, false );

		if ( $existing ) {
			$shared_db->update(
				$table,
				array(
					'domain'         => $domain,
					'participation'  => $participation,
					'ajcore_version' => AJCORE_VERSION,
					'addon_versions' => $addon_versions,
					'update_secret'  => $update_secret,
					'last_seen'      => current_time( 'mysql' ),
				),
				array( 'site_uuid' => $uuid ),
				array( '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%s' )
			);
		} else {
			$shared_db->insert(
				$table,
				array(
					'site_uuid'      => $uuid,
					'domain'         => $domain,
					'is_master'      => 0,
					'participation'  => $participation,
					'ajcore_version' => AJCORE_VERSION,
					'addon_versions' => $addon_versions,
					'update_secret'  => $update_secret,
					'last_seen'      => current_time( 'mysql' ),
					'registered_at'  => current_time( 'mysql' ),
				),
				array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
		}
	}
}

if ( ! function_exists( 'ajcore_get_shared_db' ) ) {
	/**
	 * Returns a wpdb instance connected to the shared DB, or null if not enabled/configured.
	 * The returned connection uses the configured table prefix.
	 */
	function ajcore_get_shared_db() {
		static $shared_db_cache = null;
		static $shared_db_tried = false;

		if ( $shared_db_tried ) {
			return $shared_db_cache;
		}
		$shared_db_tried = true;

		$s = ajcore_get_shared_db_settings();
		if ( empty( $s['enabled'] ) || '' === $s['host'] || '' === $s['name'] || '' === $s['user'] || '' === $s['password'] ) {
			$GLOBALS['ajcore_shared_db_connection_error'] = __( 'Shared DB is enabled, but one or more connection fields are missing.', 'ajforms' );
			return null;
		}

		$db = new wpdb( $s['user'], $s['password'], $s['name'], $s['host'] );
		$db->suppress_errors( true );
		$db->show_errors = false;
		if ( ! empty( $s['prefix'] ) ) {
			$db->prefix       = $s['prefix'];
			$db->base_prefix  = $s['prefix'];
		}

		$result = $db->get_var( 'SELECT 1' );
		if ( '1' !== (string) $result && 'localhost' === strtolower( trim( (string) $s['host'] ) ) ) {
			// Match the Settings > Test Connection behavior. Some hosting PHP pools
			// cannot resolve the localhost Unix socket even though TCP MySQL works.
			$db = new wpdb( $s['user'], $s['password'], $s['name'], '127.0.0.1' );
			$db->suppress_errors( true );
			$db->show_errors = false;
			if ( ! empty( $s['prefix'] ) ) {
				$db->prefix      = $s['prefix'];
				$db->base_prefix = $s['prefix'];
			}
			$result = $db->get_var( 'SELECT 1' );
		}
		if ( '1' !== (string) $result ) {
			$GLOBALS['ajcore_shared_db_connection_error'] = ! empty( $db->last_error )
				? sanitize_text_field( (string) $db->last_error )
				: __( 'The configured Shared DB did not accept the connection.', 'ajforms' );
			return null;
		}

		$GLOBALS['ajcore_shared_db_connection_error'] = '';
		$shared_db_cache = $db;
		return $shared_db_cache;
	}
}

if ( ! function_exists( 'ajcore_get_shared_db_connection_error' ) ) {
	/**
	 * Returns the most recent shared connection failure without exposing credentials.
	 */
	function ajcore_get_shared_db_connection_error() {
		return sanitize_text_field( (string) ( $GLOBALS['ajcore_shared_db_connection_error'] ?? '' ) );
	}
}

if ( ! function_exists( 'ajcore_get_calendar_setting_keys' ) ) {
	function ajcore_get_calendar_setting_keys() {
		return array(
			'zoho_reservations_enabled',
			'zoho_default_timezone',
			'zoho_calendar_uid',
			'zoho_calendar_id',
			'zoho_calendar_embed_url',
			'zoho_resource_uid',
			'zoho_schedule_appointment_url',
			'zoho_resource_freebusy_url',
			'zoho_api_auth_mode',
			'zoho_client_id',
			'zoho_client_secret',
			'zoho_access_token',
			'zoho_refresh_token',
			'zoho_token_expires_at',
			'zoho_api_domain',
			'zoho_oauth_client_id',
			'zoho_oauth_client_secret',
			'zoho_oauth_api_domain',
			'zoho_api_token',
			'zoho_api_token_expires_at',
			'zoho_availability_failure_mode',
			'zoho_availability_source',
			'reservation_resource_name',
			'reservation_resource_key',
			'reservation_menu_label',
			'reservation_business_hours_label',
			'reservation_after_hours_label',
			'reservation_business_hours_rate',
			'reservation_after_hours_rate',
			'reservation_business_hours_price_id',
			'reservation_after_hours_price_id',
		);
	}
}

if ( ! function_exists( 'ajcore_read_shared_calendar_settings' ) ) {
	function ajcore_read_shared_calendar_settings() {
		static $cache     = null;
		static $cache_set = false;

		if ( $cache_set ) {
			return is_array( $cache ) ? $cache : array();
		}
		$cache_set = true;

		$shared_db = ajcore_get_shared_db();
		if ( ! $shared_db ) {
			return array();
		}
		$table = $shared_db->prefix . 'aj_shared_settings';
		if ( $shared_db->get_var( $shared_db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array();
		}
		$value = $shared_db->get_var(
			$shared_db->prepare( "SELECT setting_value FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_calendar_settings' )
		);
		if ( null === $value || '' === (string) $value ) {
			return array();
		}
		$decoded = json_decode( (string) $value, true );
		$cache   = is_array( $decoded ) ? $decoded : array();
		return $cache;
	}
}

if ( ! function_exists( 'ajcore_write_shared_calendar_settings' ) ) {
	function ajcore_write_shared_calendar_settings( $settings ) {
		if ( ! ajcore_is_shared_db_enabled() ) {
			return false;
		}
		$shared_db = ajcore_get_shared_db();
		if ( ! $shared_db ) {
			return false;
		}
		$table = $shared_db->prefix . 'aj_shared_settings';
		if ( $shared_db->get_var( $shared_db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return false;
		}
		$data = array();
		foreach ( ajcore_get_calendar_setting_keys() as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$data[ $key ] = $settings[ $key ];
			}
		}
		$encoded = wp_json_encode( $data );
		if ( false === $encoded ) {
			return false;
		}
		$existing = $shared_db->get_var(
			$shared_db->prepare( "SELECT setting_name FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_calendar_settings' )
		);
		if ( $existing ) {
			return false !== $shared_db->update(
				$table,
				array( 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) ),
				array( 'setting_name'  => 'ajcore_calendar_settings' ),
				array( '%s', '%s' ),
				array( '%s' )
			);
		}
		return false !== $shared_db->insert(
			$table,
			array( 'setting_name' => 'ajcore_calendar_settings', 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) ),
			array( '%s', '%s', '%s' )
		);
	}
}


if ( ! function_exists( 'ajcore_get_chat_setting_keys' ) ) {
	function ajcore_get_chat_setting_keys() {
		return array(
			'chat_server_url',
			'chat_notify_url',
			'chat_notify_secret',
			'chat_ws_token_secret',
			'chat_internal_secret',
			'chat_business_hours_enabled',
			'chat_business_hours',
			'chat_auto_close_hours',
			'chat_transcript_email_subject',
			'chat_transcript_email_heading',
			'chat_transcript_email_body',
			// The passive-engagement toggles below are shared/master-controlled network-wide, so a
			// secondary site can't drift its popup / identify / timer behaviour out of sync.
			//
			// chat_widget_enabled is deliberately NOT in this list: the visitor widget on/off switch
			// is a local per-site option (stored only in each site's own 'ajforms_settings', never
			// written to or read back from the shared 'ajcore_chat_settings' row), so every site —
			// master or secondary — decides for itself whether the widget shows.
			'chat_engage_popup_enabled',
			'chat_engage_popup_delay_seconds',
			'visitor_identify_enabled',
			'visitor_identify_delay_seconds',
			'visitor_timer_enabled',
		);
	}
}

if ( ! function_exists( 'ajcore_read_shared_chat_settings' ) ) {
	function ajcore_read_shared_chat_settings() {
		static $cache     = null;
		static $cache_set = false;

		if ( $cache_set ) {
			return is_array( $cache ) ? $cache : array();
		}
		$cache_set = true;

		$shared_db = ajcore_get_shared_db();
		if ( ! $shared_db ) {
			return array();
		}
		$table = $shared_db->prefix . 'aj_shared_settings';
		if ( $shared_db->get_var( $shared_db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array();
		}
		$value = $shared_db->get_var(
			$shared_db->prepare( "SELECT setting_value FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_chat_settings' )
		);
		if ( null === $value || '' === (string) $value ) {
			return array();
		}
		$decoded = json_decode( (string) $value, true );
		$cache   = is_array( $decoded ) ? $decoded : array();
		return $cache;
	}
}

/**
 * Every Live Chat setting (server URL, secrets, business hours, transcript copy, AND the widget
 * enable/engagement toggles — see ajcore_get_chat_setting_keys()) is shared across every connected
 * site: the master's local option is the source of truth, pushed here on every save, and secondary
 * sites overlay it in ajforms_get_settings(). Enabling the widget on the master enables it
 * network-wide.
 */
if ( ! function_exists( 'ajcore_write_shared_chat_settings' ) ) {
	function ajcore_write_shared_chat_settings( $settings ) {
		if ( ! ajcore_is_shared_db_enabled() ) {
			return false;
		}
		$shared_db = ajcore_get_shared_db();
		if ( ! $shared_db ) {
			return false;
		}
		$table = $shared_db->prefix . 'aj_shared_settings';
		if ( $shared_db->get_var( $shared_db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return false;
		}
		$data = array();
		foreach ( ajcore_get_chat_setting_keys() as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$data[ $key ] = $settings[ $key ];
			}
		}
		$encoded = wp_json_encode( $data );
		if ( false === $encoded ) {
			return false;
		}
		$existing = $shared_db->get_var(
			$shared_db->prepare( "SELECT setting_name FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_chat_settings' )
		);
		if ( $existing ) {
			return false !== $shared_db->update(
				$table,
				array( 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) ),
				array( 'setting_name'  => 'ajcore_chat_settings' ),
				array( '%s', '%s' ),
				array( '%s' )
			);
		}
		return false !== $shared_db->insert(
			$table,
			array( 'setting_name' => 'ajcore_chat_settings', 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) ),
			array( '%s', '%s', '%s' )
		);
	}
}

/**
 * Master → shared DB sync: whenever the master site's settings option changes
 * (admin save, token refresh, migrations), push the calendar/reservation subset
 * to the shared DB so secondary sites always overlay current values.
 */
add_action(
	'update_option_ajforms_settings',
	function ( $old_value, $value ) {
		if ( ! is_array( $value ) || ! function_exists( 'ajcore_write_shared_calendar_settings' ) || ! ajcore_is_shared_db_enabled() ) {
			return;
		}
		if ( function_exists( 'ajcore_is_stripe_sync_owner' ) && ! ajcore_is_stripe_sync_owner() ) {
			return;
		}
		ajcore_write_shared_calendar_settings( $value );
		if ( function_exists( 'ajcore_write_shared_chat_settings' ) ) {
			ajcore_write_shared_chat_settings( $value );
		}
	},
	10,
	2
);

// The passive-engagement toggles (chat_engage_popup_enabled, visitor_identify_enabled,
// visitor_timer_enabled, and their delays) used to be local per-site; they are now
// master-controlled network-wide. The shared 'ajcore_chat_settings' row already exists (server
// URL/secrets have always been shared), so the "is it
// published yet" check is whether that row has picked up the newly-shared keys. Publish the
// master's current values once so existing secondary sites stop relying on their own local copies
// without the admin re-saving the Live Chat settings page. (chat_widget_enabled is NOT part of
// this — it stayed a local per-site option; see ajcore_get_chat_setting_keys().)
add_action(
	'admin_init',
	function () {
		if ( ! ajcore_is_shared_db_enabled()
			|| ( function_exists( 'ajcore_is_stripe_sync_owner' ) && ! ajcore_is_stripe_sync_owner() )
			|| ! function_exists( 'ajcore_read_shared_chat_settings' )
			|| ! function_exists( 'ajcore_write_shared_chat_settings' ) ) {
			return;
		}
		$shared_chat = ajcore_read_shared_chat_settings();
		if ( is_array( $shared_chat ) && array_key_exists( 'chat_engage_popup_enabled', $shared_chat ) ) {
			return;
		}
		ajcore_write_shared_chat_settings( ajforms_get_settings() );
	},
	20
);

if ( ! function_exists( 'ajcore_get_portal_file_settings' ) ) {
	function ajcore_get_portal_file_settings() {
		$defaults = array(
			'categories'     => array( 'Contracts', 'Invoices', 'Receipts', 'Tax Documents', 'Others' ),
			'tags'           => array(),
			'migration_tags' => array(),
			// Customer-facing grouping (File Library + file emails). Unlisted categories fall under "Other".
			'important_categories' => array(),
			'extra_categories'     => array(),
		);
		$saved = array();
		if ( ajcore_is_shared_db_enabled() ) {
			$db = ajcore_get_shared_db();
			if ( $db ) {
				$table = $db->prefix . 'aj_shared_settings';
				$value = $db->get_var( $db->prepare( "SELECT setting_value FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_portal_file_settings' ) );
				$decoded = json_decode( (string) $value, true );
				$saved = is_array( $decoded ) ? $decoded : array();
			}
		} else {
			$saved = get_option( 'ajcore_portal_file_settings', array() );
		}
		$saved = is_array( $saved ) ? $saved : array();
		$settings = wp_parse_args( $saved, $defaults );
		$settings['categories'] = array_values( array_filter( array_map( 'sanitize_text_field', (array) $settings['categories'] ) ) );
		$settings['tags'] = is_array( $settings['tags'] ) ? $settings['tags'] : $defaults['tags'];
		foreach ( array( 'important_categories', 'extra_categories' ) as $group_key ) {
			$settings[ $group_key ] = array_values( array_filter( array_map( 'sanitize_text_field', (array) $settings[ $group_key ] ) ) );
		}
		$settings['migration_tags'] = array_values( array_intersect( (array) $settings['migration_tags'], array_keys( $settings['tags'] ) ) );
		// Categories that older AJCore versions seeded for Registered Agent work belong to AJCore-RA; hide any saved copies on sites without it.
		if ( ! has_filter( 'ajcore_portal_file_settings', 'ajcore_ra_portal_file_settings' ) ) {
			$ra_only = array( 'articles of organization', 'irs ein letters', 'sosnc flyers', 'change of ra', 'formation documents', 'id proof', 'address proof', 'usps form 1583' );
			foreach ( array( 'categories', 'important_categories', 'extra_categories' ) as $list_key ) {
				$settings[ $list_key ] = array_values( array_filter( (array) $settings[ $list_key ], function ( $name ) use ( $ra_only ) {
					return ! in_array( strtolower( $name ), $ra_only, true );
				} ) );
			}
			// Nothing generic left (only the catch-all): show the generic defaults.
			if ( ! array_diff( $settings['categories'], array( 'Others' ) ) ) {
				$settings['categories'] = $defaults['categories'];
			} elseif ( ! in_array( 'Others', $settings['categories'], true ) ) {
				$settings['categories'][] = 'Others';
			}
			foreach ( array( 'registered-agent', 'virtual-office' ) as $ra_tag ) {
				unset( $settings['tags'][ $ra_tag ] );
			}
			$settings['migration_tags'] = array_values( array_diff( (array) $settings['migration_tags'], array( 'registered-agent', 'virtual-office' ) ) );
		}
		// An extension can guarantee its own categories exist ('ajcore_portal_file_settings'; AJCore-RA adds its filing categories).
		$filtered = apply_filters( 'ajcore_portal_file_settings', $settings );
		return is_array( $filtered ) ? $filtered : $settings;
	}
}

if ( ! function_exists( 'ajcore_portal_file_category_group' ) ) {
	/** Returns 'important', 'extra', 'receipts' or 'other' for a file category (case-insensitive). */
	function ajcore_portal_file_category_group( $category, $settings = null ) {
		$settings = is_array( $settings ) ? $settings : ajcore_get_portal_file_settings();
		$category = strtolower( trim( (string) $category ) );
		foreach ( array( 'important' => 'important_categories', 'extra' => 'extra_categories' ) as $group => $key ) {
			foreach ( (array) ( $settings[ $key ] ?? array() ) as $name ) {
				if ( strtolower( $name ) === $category ) {
					return $group;
				}
			}
		}
		if ( 'receipts' === $category ) {
			return 'receipts';
		}
		return 'other';
	}
}

if ( ! function_exists( 'ajcore_update_portal_file_settings' ) ) {
	function ajcore_update_portal_file_settings( $settings ) {
		if ( ajcore_is_shared_db_enabled() ) {
			$db = ajcore_get_shared_db();
			if ( ! $db ) {
				return false;
			}
			$table = $db->prefix . 'aj_shared_settings';
			$encoded = wp_json_encode( $settings );
			$exists = $db->get_var( $db->prepare( "SELECT setting_name FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_portal_file_settings' ) );
			$data = array( 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) );
			if ( $exists ) {
				return false !== $db->update( $table, $data, array( 'setting_name' => 'ajcore_portal_file_settings' ), array( '%s', '%s' ), array( '%s' ) );
			}
			$data['setting_name'] = 'ajcore_portal_file_settings';
			return false !== $db->insert( $table, $data, array( '%s', '%s', '%s' ) );
		}
		return update_option( 'ajcore_portal_file_settings', $settings, false );
	}
}

// Staff-authored "predefined banners" (Live Monitor's Visitor History question 3) — pushed live to
// a specific visitor's page over their presence WebSocket. Same aj_shared_settings storage pattern
// as ajcore_get/update_portal_file_settings() above: one JSON blob under its own setting_name.
if ( ! function_exists( 'ajcore_get_visitor_banner_templates' ) ) {
	function ajcore_get_visitor_banner_templates() {
		$saved = array();
		if ( ajcore_is_shared_db_enabled() ) {
			$db = ajcore_get_shared_db();
			if ( $db ) {
				$table = $db->prefix . 'aj_shared_settings';
				$value = $db->get_var( $db->prepare( "SELECT setting_value FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_visitor_banner_templates' ) );
				$decoded = json_decode( (string) $value, true );
				$saved = is_array( $decoded ) ? $decoded : array();
			}
		} else {
			$saved = get_option( 'ajcore_visitor_banner_templates', array() );
		}
		return is_array( $saved ) ? array_values( $saved ) : array();
	}
}

if ( ! function_exists( 'ajcore_update_visitor_banner_templates' ) ) {
	function ajcore_update_visitor_banner_templates( $templates ) {
		$templates = is_array( $templates ) ? array_values( $templates ) : array();
		if ( ajcore_is_shared_db_enabled() ) {
			$db = ajcore_get_shared_db();
			if ( ! $db ) {
				return false;
			}
			$table   = $db->prefix . 'aj_shared_settings';
			$encoded = wp_json_encode( $templates );
			$exists  = $db->get_var( $db->prepare( "SELECT setting_name FROM `{$table}` WHERE setting_name = %s LIMIT 1", 'ajcore_visitor_banner_templates' ) );
			$data    = array( 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) );
			if ( $exists ) {
				return false !== $db->update( $table, $data, array( 'setting_name' => 'ajcore_visitor_banner_templates' ), array( '%s', '%s' ), array( '%s' ) );
			}
			$data['setting_name'] = 'ajcore_visitor_banner_templates';
			return false !== $db->insert( $table, $data, array( '%s', '%s', '%s' ) );
		}
		return update_option( 'ajcore_visitor_banner_templates', $templates, false );
	}
}

/**
 * The code that runs during plugin activation.
 */
function activate_ajforms() {
	require_once AJFORMS_PLUGIN_DIR . 'includes/class-ajforms-activator.php';
	AJForms_Activator::activate();
}
register_activation_hook( __FILE__, 'activate_ajforms' );

/**
 * Ensure custom tables exist after regular plugin updates.
 *
 * WordPress does not run activation hooks when a plugin is updated from a zip
 * or GitHub release, so table creation must also be checked at runtime.
 */
function ajforms_maybe_upgrade() {
	$installed_version = get_option( 'ajforms_version', '' );
	$portal_schema_version = get_option( 'ajforms_portal_schema_version', '' );

	// Both guards must be bumped together whenever a schema-affecting change is made (new
	// column/table in class-ajforms-activator.php) — if AJCORE_VERSION isn't bumped too, a
	// re-deploy that keeps the same plugin version number will match this check and skip the
	// migration entirely, silently leaving the new column/table missing on already-migrated
	// installs (schema drift that showed up in production as leads queries erroring out).
	if ( AJFORMS_VERSION === $installed_version && '45' === $portal_schema_version ) {
		return;
	}

	require_once AJFORMS_PLUGIN_DIR . 'includes/class-ajforms-activator.php';
	AJForms_Activator::activate();
	update_option( 'ajforms_version', AJFORMS_VERSION, false );
}
add_action( 'plugins_loaded', 'ajforms_maybe_upgrade', 5 );

/**
 * Force IPv4 for Stripe API calls. On hosts with broken IPv6 routing, cURL tries IPv6 first and
 * stalls for several seconds before falling back — multiplied across the sequential Stripe calls
 * an invoice or subscription creation makes, that turns a ~2s operation into ~30s.
 */
add_action(
	'http_api_curl',
	function ( $handle, $parsed_args = array(), $url = '' ) {
		if ( is_string( $url ) && false !== strpos( $url, 'api.stripe.com' ) && defined( 'CURL_IPRESOLVE_V4' ) ) {
			curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		}
	},
	10,
	3
);

/**
 * Login tracking: stores the user's last login time in user meta and records
 * every login (WP form + AJ Ops API) in the portal event log.
 */
if ( ! function_exists( 'ajcore_record_user_login' ) ) {
	function ajcore_record_user_login( $user, $source = 'wp_login' ) {
		if ( ! ( $user instanceof WP_User ) ) {
			return;
		}
		update_user_meta( $user->ID, 'ajcore_last_login', current_time( 'mysql' ) );

		$pdb   = function_exists( 'ajcore_get_portal_db' ) ? ajcore_get_portal_db() : $GLOBALS['wpdb'];
		$table = $pdb->prefix . 'aj_portal_event_log';
		if ( $pdb->get_var( $pdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			$pdb->insert(
				$table,
				array(
					'event_type'    => 'user_login',
					'severity'      => 'info',
					'source'        => sanitize_key( (string) $source ),
					'site_uuid'     => (string) get_option( 'ajcore_site_uuid', '' ),
					'actor_user_id' => (int) $user->ID,
					'actor_email'   => (string) $user->user_email,
					'created_at'    => current_time( 'mysql' ),
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
		}
	}
	add_action(
		'wp_login',
		function ( $user_login, $user ) {
			ajcore_record_user_login( $user, 'wp_login' );
		},
		10,
		2
	);
}

/**
 * Outgoing email log: every wp_mail() call is recorded in aj_portal_email_log
 * (local table) so staff can audit what was sent from both AJ Core and WordPress.
 */
if ( ! function_exists( 'ajcore_email_log_table_exists' ) ) {
	function ajcore_email_log_table_exists() {
		static $exists = null;
		if ( null === $exists ) {
			global $wpdb;
			$table  = $wpdb->prefix . 'aj_portal_email_log';
			$exists = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
			// Open-tracking columns, added after this table already existed on most installs —
			// checked/added here (not just via the admin-side ensure_portal_schema() migration
			// path) because wp_mail() can fire from a plain front-end request (password resets,
			// etc.) before any wp-admin page has ever loaded post-update to trigger that path.
			if ( $exists ) {
				$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( is_array( $columns ) && ! in_array( 'tracking_token', $columns, true ) ) {
					$wpdb->query( "ALTER TABLE {$table} ADD COLUMN tracking_token VARCHAR(64) NOT NULL DEFAULT '' AFTER error_message, ADD COLUMN open_count INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER tracking_token, ADD COLUMN opened_at DATETIME NULL AFTER open_count, ADD COLUMN last_opened_at DATETIME NULL AFTER opened_at, ADD KEY tracking_token (tracking_token)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
				// Sender column, added later still — same reasoning as the open-tracking columns above.
				if ( is_array( $columns ) && ! in_array( 'from_email', $columns, true ) ) {
					$wpdb->query( "ALTER TABLE {$table} ADD COLUMN from_email VARCHAR(255) NOT NULL DEFAULT '' AFTER error_message" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
		}
		return $exists;
	}
}

if ( ! function_exists( 'ajcore_log_outgoing_mail' ) ) {
	function ajcore_log_outgoing_mail( $atts ) {
		if ( is_array( $atts ) && ajcore_email_log_table_exists() ) {
			global $wpdb;
			$to      = isset( $atts['to'] ) ? $atts['to'] : '';
			$to      = is_array( $to ) ? implode( ', ', array_map( 'sanitize_text_field', $to ) ) : sanitize_text_field( (string) $to );
			$headers = isset( $atts['headers'] ) ? $atts['headers'] : '';
			$headers = is_array( $headers ) ? implode( "\n", array_map( 'sanitize_text_field', $headers ) ) : sanitize_text_field( (string) $headers );
			$message = (string) ( isset( $atts['message'] ) ? $atts['message'] : '' );

			// Open tracking only makes sense for HTML mail — a pixel <img> tag dropped into a
			// plain-text email would show up as literal, broken-looking markup in the body instead
			// of silently loading, so this only fires when the headers actually declare HTML.
			$token = '';
			if ( false !== stripos( $headers, 'text/html' ) && '' !== $message && function_exists( 'random_bytes' ) ) {
				$token = bin2hex( random_bytes( 16 ) );
				$pixel_url = rest_url( 'ajcore/v1/email-log/track/' . $token );
				$pixel_tag = '<img src="' . esc_url( $pixel_url ) . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px;" />';
				// Inside </body> if there is one (keeps it out of any content after the closing tag,
				// e.g. a trailing comment some mail clients append), otherwise just tack it on the end.
				$message = ( false !== stripos( $message, '</body>' ) )
					? preg_replace( '/<\/body>/i', $pixel_tag . '</body>', $message, 1 )
					: $message . $pixel_tag;
				$atts['message'] = $message;
			}

			$wpdb->insert(
				$wpdb->prefix . 'aj_portal_email_log',
				array(
					'to_email'       => substr( $to, 0, 190 ),
					'subject'        => substr( sanitize_text_field( (string) ( isset( $atts['subject'] ) ? $atts['subject'] : '' ) ), 0, 255 ),
					'headers'        => $headers,
					'message'        => $message,
					'status'         => 'sent',
					'tracking_token' => $token,
					'created_at'     => current_time( 'mysql' ),
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			// Remembered so a wp_mail_failed for this same send updates THIS row to 'failed' instead
			// of inserting a second one — the row is written here, before PHPMailer actually tries,
			// so without this every failed email showed up twice (a false "sent" + a "failed").
			$GLOBALS['ajcore_email_log_pending_id'] = (int) $wpdb->insert_id;

			// Record the sender. The From isn't known yet at this point — wp_mail() resolves it
			// later (headers, then wp_mail_from/_name, then e.g. send_branded_wp_mail()'s own
			// phpmailer_init setFrom()), so read it off PHPMailer right before sending. Added here,
			// during this wp_mail() call, so it runs after any PHP_INT_MAX phpmailer_init hook the
			// caller registered beforehand; removes itself so it only ever sees this one message.
			// Drop a capture left over from a send that failed before phpmailer_init ever fired
			// (e.g. an invalid address) — otherwise it would stamp its row with THIS message's sender.
			if ( ! empty( $GLOBALS['ajcore_email_log_from_capture'] ) ) {
				remove_action( 'phpmailer_init', $GLOBALS['ajcore_email_log_from_capture'], PHP_INT_MAX );
			}
			$log_id  = (int) $wpdb->insert_id;
			$capture = static function ( $phpmailer ) use ( $log_id, &$capture ) {
				remove_action( 'phpmailer_init', $capture, PHP_INT_MAX );
				if ( $log_id <= 0 || empty( $phpmailer->From ) ) {
					return;
				}
				global $wpdb;
				$from = '' !== (string) $phpmailer->FromName
					? sprintf( '%s <%s>', sanitize_text_field( $phpmailer->FromName ), sanitize_email( $phpmailer->From ) )
					: sanitize_email( $phpmailer->From );
				$wpdb->update( $wpdb->prefix . 'aj_portal_email_log', array( 'from_email' => substr( $from, 0, 255 ) ), array( 'id' => $log_id ), array( '%s' ), array( '%d' ) );
			};
			add_action( 'phpmailer_init', $capture, PHP_INT_MAX );
			$GLOBALS['ajcore_email_log_from_capture'] = $capture;
		}
		return $atts;
	}
	add_filter( 'wp_mail', 'ajcore_log_outgoing_mail', 999 );
	// Send completed normally: the row already says 'sent', just forget it.
	add_action(
		'wp_mail_succeeded',
		static function () {
			$GLOBALS['ajcore_email_log_pending_id'] = 0;
			ajcore_set_mail_profile( '' );
		}
	);
}

if ( ! function_exists( 'ajcore_mail_error_detail' ) ) {
	/**
	 * A failed send's reason with the profile it used and the server's own reply. wp_mail_failed only carries PHPMailer's
	 * generic text ("SMTP Error: Data not accepted."); the reply ("553 Sender is not allowed…") is in ErrorInfo.
	 * Call it from a wp_mail_failed handler that runs before priority 10, where the profile mark is cleared.
	 */
	function ajcore_mail_error_detail( $error ) {
		global $phpmailer;
		$message = is_wp_error( $error ) ? (string) $error->get_error_message() : '';
		$info    = is_object( $phpmailer ) && isset( $phpmailer->ErrorInfo ) ? trim( (string) $phpmailer->ErrorInfo ) : '';
		if ( '' !== $message && 0 === strpos( $info, $message ) && strlen( $info ) > strlen( $message ) ) {
			$message .= ' ' . trim( substr( $info, strlen( $message ) ) );
		}
		$settings = get_option( 'ajforms_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$profile  = ajcore_current_mail_profile_key( $settings );
		$profile  = ajcore_mail_profile_is_set( $settings, $profile ) ? $profile : 'smtp';
		return sanitize_text_field( ajcore_mail_profile_label( $profile, $settings ) . ': ' . $message );
	}
}

if ( ! function_exists( 'ajcore_log_outgoing_mail_failed' ) ) {
	function ajcore_log_outgoing_mail_failed( $error ) {
		if ( ! is_wp_error( $error ) || ! ajcore_email_log_table_exists() ) {
			return;
		}
		global $wpdb;
		$data = $error->get_error_data( 'wp_mail_failed' );
		$data = is_array( $data ) ? $data : array();
		$to   = isset( $data['to'] ) ? $data['to'] : '';
		$to   = is_array( $to ) ? implode( ', ', array_map( 'sanitize_text_field', $to ) ) : sanitize_text_field( (string) $to );

		$reason = ajcore_mail_error_detail( $error ); // before the profile mark is cleared below

		// One row per message: flip the row ajcore_log_outgoing_mail() just wrote for this send.
		$pending_id = isset( $GLOBALS['ajcore_email_log_pending_id'] ) ? (int) $GLOBALS['ajcore_email_log_pending_id'] : 0;
		$GLOBALS['ajcore_email_log_pending_id'] = 0;
		if ( function_exists( 'ajcore_set_mail_profile' ) ) {
			ajcore_set_mail_profile( '' );
		}
		if ( $pending_id > 0 ) {
			$updated = $wpdb->update(
				$wpdb->prefix . 'aj_portal_email_log',
				array(
					'status'        => 'failed',
					'error_message' => $reason,
				),
				array( 'id' => $pending_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			if ( $updated ) {
				return;
			}
		}

		// No matching row (logged before this fix, or the insert above failed) — record it on its own.
		$wpdb->insert(
			$wpdb->prefix . 'aj_portal_email_log',
			array(
				'to_email'      => substr( $to, 0, 190 ),
				'subject'       => substr( sanitize_text_field( (string) ( isset( $data['subject'] ) ? $data['subject'] : '' ) ), 0, 255 ),
				'headers'       => '',
				'message'       => '',
				'status'        => 'failed',
				'error_message' => $reason,
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}
	add_action( 'wp_mail_failed', 'ajcore_log_outgoing_mail_failed' );
}

/**
 * Sends mail over SMTP instead of PHP's mail() when Settings → Email is set to SMTP.
 *
 * Hosts that disable mail() (or ship it without a working sendmail_path) make PHPMailer throw
 * "Could not instantiate mail function", which fails EVERY outgoing email — form notifications,
 * password resets, portal mail. SMTP sidesteps the local binary entirely.
 *
 * Priority 5, so anything hooking later (including a dedicated SMTP plugin, if one is ever added
 * to a site) still wins, and so the sender-capture in ajcore_log_outgoing_mail() still sees the
 * final From. The password can be defined as AJCORE_SMTP_PASSWORD in wp-config.php to keep it out
 * of the database entirely; that constant takes precedence over the stored value.
 */
if ( ! function_exists( 'ajcore_configure_smtp_mailer' ) ) {
	/** Every mail profile: 'smtp' (non-metered), 'smtp2' (metered), 'sendfox' (SendFox API). */
	function ajcore_mail_profile_keys() {
		return array( 'smtp', 'smtp2', 'sendfox' );
	}

	/** Settings prefix of a profile ('smtp2' => 'smtp2_'); anything unknown reads profile 1. */
	function ajcore_mail_profile_prefix( $profile_key ) {
		return ( in_array( $profile_key, ajcore_mail_profile_keys(), true ) ? $profile_key : 'smtp' ) . '_';
	}

	/** AJCORE_SENDFOX_API_KEY in wp-config.php wins over the saved (encrypted) key. */
	function ajcore_get_sendfox_api_key( $settings = null ) {
		if ( defined( 'AJCORE_SENDFOX_API_KEY' ) && '' !== (string) AJCORE_SENDFOX_API_KEY ) {
			return trim( (string) AJCORE_SENDFOX_API_KEY );
		}
		$settings = is_array( $settings ) ? $settings : get_option( 'ajforms_settings', array() );
		return is_array( $settings ) && ! empty( $settings['sendfox_api_key'] ) ? trim( (string) $settings['sendfox_api_key'] ) : '';
	}

	/** False = nothing entered yet, so mail routed to this profile falls back to profile 1. */
	function ajcore_mail_profile_is_set( $settings, $profile_key ) {
		if ( 'sendfox' === $profile_key ) {
			return '' !== ajcore_get_sendfox_api_key( $settings );
		}
		$host = ajcore_mail_profile_prefix( $profile_key ) . 'host';
		return '' !== trim( (string) ( isset( $settings[ $host ] ) ? $settings[ $host ] : '' ) );
	}

	function ajcore_get_smtp_password( $profile_key = 'smtp' ) {
		$constant = 'smtp2' === $profile_key ? 'AJCORE_SMTP2_PASSWORD' : 'AJCORE_SMTP_PASSWORD';
		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return (string) constant( $constant );
		}
		$key      = 'smtp2' === $profile_key ? 'smtp2_password' : 'smtp_password';
		$settings = get_option( 'ajforms_settings', array() );
		return is_array( $settings ) && ! empty( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
	}

	/**
	 * Marks the profile the NEXT wp_mail() should use, for code that knows what it's sending.
	 * Cleared once that send finishes (see the wp_mail_succeeded/failed handlers), so an unmarked
	 * send always falls back to the category default rather than inheriting the last one's profile.
	 *
	 * @param string $profile One of ajcore_mail_profile_keys(), or '' to clear.
	 */
	function ajcore_set_mail_profile( $profile ) {
		$GLOBALS['ajcore_mail_profile'] = in_array( $profile, ajcore_mail_profile_keys(), true ) ? $profile : '';
	}

	/** Profile for the send in flight: an explicit mark, else the default profile. */
	function ajcore_current_mail_profile_key( $settings ) {
		$marked = isset( $GLOBALS['ajcore_mail_profile'] ) ? (string) $GLOBALS['ajcore_mail_profile'] : '';
		if ( in_array( $marked, ajcore_mail_profile_keys(), true ) ) {
			return $marked;
		}
		return ajcore_default_mail_profile( $settings );
	}

	/**
	 * Fixed, self-describing names — what every screen calls the two profiles — with the provider
	 * appended once a host is configured ("Metered SMTP ZeptoMail"). The provider is the host's
	 * own domain label, so it names whatever you actually point it at.
	 */
	function ajcore_mail_profile_label( $profile_key, $settings = null ) {
		if ( 'sendfox' === $profile_key ) {
			return __( 'SendFox', 'ajforms' );
		}
		$base = 'smtp2' === $profile_key ? __( 'Metered SMTP', 'ajforms' ) : __( 'Non-metered SMTP', 'ajforms' );
		if ( ! is_array( $settings ) ) {
			return $base;
		}
		$host = 'smtp2' === $profile_key
			? trim( (string) ( isset( $settings['smtp2_host'] ) ? $settings['smtp2_host'] : '' ) )
			: trim( (string) ( isset( $settings['smtp_host'] ) ? $settings['smtp_host'] : '' ) );
		if ( '' === $host ) {
			return $base;
		}
		$parts    = array_values( array_filter( explode( '.', strtolower( $host ) ) ) );
		$provider = count( $parts ) >= 2 ? $parts[ count( $parts ) - 2 ] : $parts[0];
		return $base . ' ' . ucfirst( $provider );
	}

	/**
	 * What's missing before this profile can send, as a list of short phrases (empty = ready).
	 * Shared by every screen that names a profile so the warnings can't disagree with each other.
	 */
	function ajcore_mail_profile_issues( $settings, $profile_key ) {
		if ( 'sendfox' === $profile_key ) {
			return ajcore_mail_profile_is_set( $settings, 'sendfox' ) ? array() : array( __( 'no API key', 'ajforms' ) );
		}
		$p        = 'smtp2' === $profile_key ? 'smtp2_' : 'smtp_';
		$issues   = array();
		$host     = trim( (string) ( isset( $settings[ $p . 'host' ] ) ? $settings[ $p . 'host' ] : '' ) );
		$auth     = ! empty( $settings[ $p . 'auth' ] );
		$username = trim( (string) ( isset( $settings[ $p . 'username' ] ) ? $settings[ $p . 'username' ] : '' ) );
		$constant = 'smtp2' === $profile_key ? 'AJCORE_SMTP2_PASSWORD' : 'AJCORE_SMTP_PASSWORD';
		$password = ( defined( $constant ) && '' !== (string) constant( $constant ) ) || ! empty( $settings[ $p . 'password' ] );

		if ( '' === $host ) {
			$issues[] = __( 'no host', 'ajforms' );
			return $issues; // Nothing else matters until there's a server to talk to.
		}
		if ( absint( isset( $settings[ $p . 'port' ] ) ? $settings[ $p . 'port' ] : 0 ) < 1 ) {
			$issues[] = __( 'no port', 'ajforms' );
		}
		if ( $auth && '' === $username ) {
			$issues[] = __( 'no username', 'ajforms' );
		}
		if ( $auth && ! $password ) {
			$issues[] = __( 'no password', 'ajforms' );
		}
		return $issues;
	}

	/**
	 * Customer-facing mail (portal templates, welcome, password resets to customers) defaults to the
	 * metered profile — that's what a transactional provider is for. Forms and admin notifications
	 * default to the non-metered one, and anything that names neither uses the Default radio on the
	 * AJ Core Mail screen. A per-template or per-form choice overrides this.
	 */
	function ajcore_customer_mail_profile() {
		return 'smtp2';
	}

	function ajcore_forms_mail_profile() {
		return 'smtp';
	}

	/** The profile marked Default on the AJ Core Mail screen. */
	function ajcore_default_mail_profile( $settings ) {
		$default = isset( $settings['mail_default_profile'] ) ? (string) $settings['mail_default_profile'] : 'smtp';
		return in_array( $default, ajcore_mail_profile_keys(), true ) ? $default : 'smtp';
	}

	/**
	 * The From this profile declares, if any. Each provider only relays certain addresses, so the
	 * sender identity belongs to the profile rather than to the site: switching profiles switches
	 * the From with it. Blank means "use System From".
	 *
	 * Precedence, highest first: per-email-type override → profile From → System From → site default.
	 */
	function ajcore_get_mail_profile_from( $settings, $profile_key ) {
		$p     = ajcore_mail_profile_prefix( $profile_key );
		// Blank means "whatever this profile can actually send as": the mailbox it authenticates as
		// when that's an address (Zoho and most mailbox providers only relay their own mailbox), and
		// this site's donotreply@ when the login is a token rather than an address (ZeptoMail's
		// emailapikey, Postmark's server token). An address typed here overrides both.
		$email = isset( $settings[ $p . 'from_email' ] ) ? trim( (string) $settings[ $p . 'from_email' ] ) : '';
		if ( '' === $email ) {
			$username = isset( $settings[ $p . 'username' ] ) ? trim( (string) $settings[ $p . 'username' ] ) : '';
			$email    = is_email( $username ) ? $username : ajcore_default_system_from_email();
		}
		// A profile routed to but not configured falls back to profile 1 at send time, so its
		// sender identity has to fall back in step or the From would name the wrong provider.
		if ( 'smtp' !== $profile_key && in_array( $profile_key, ajcore_mail_profile_keys(), true ) && ! ajcore_mail_profile_is_set( $settings, $profile_key ) ) {
			return ajcore_get_mail_profile_from( $settings, 'smtp' );
		}
		return array(
			'from_email' => is_email( $email ) ? $email : '',
			'from_name'  => isset( $settings[ $p . 'from_name' ] ) ? trim( (string) $settings[ $p . 'from_name' ] ) : '',
		);
	}

	/** One profile's settings, flattened to plain keys. '' prefix = profile 1, '2' = profile 2. */
	function ajcore_get_mail_profile( $settings, $key ) {
		$p = 'smtp2' === $key ? 'smtp2_' : 'smtp_';
		return array(
			'key'           => 'smtp2' === $key ? 'smtp2' : 'smtp',
			'label'         => isset( $settings[ $p . 'label' ] ) ? (string) $settings[ $p . 'label' ] : '',
			'host'          => isset( $settings[ $p . 'host' ] ) ? trim( (string) $settings[ $p . 'host' ] ) : '',
			'port'          => isset( $settings[ $p . 'port' ] ) ? absint( $settings[ $p . 'port' ] ) : 0,
			'encryption'    => isset( $settings[ $p . 'encryption' ] ) ? (string) $settings[ $p . 'encryption' ] : 'tls',
			'auth'          => ! empty( $settings[ $p . 'auth' ] ),
			'username'      => isset( $settings[ $p . 'username' ] ) ? (string) $settings[ $p . 'username' ] : '',
			'envelope_from' => ! empty( $settings[ $p . 'envelope_from_username' ] ),
		);
	}

	/**
	 * Before a SendFox send, swaps WordPress's PHPMailer for AJCore_SendFox_Mailer (wp_mail() reuses the global object, so
	 * this has to happen before it looks). It behaves like the stock one for every other profile.
	 */
	function ajcore_prepare_sendfox_mailer( $atts ) {
		$settings = get_option( 'ajforms_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( 'sendfox' === ajcore_current_mail_profile_key( $settings ) && ajcore_mail_profile_is_set( $settings, 'sendfox' ) ) {
			require_once AJCORE_PLUGIN_DIR . 'includes/class-ajcore-sendfox-mailer.php';
			global $phpmailer;
			if ( ! $phpmailer instanceof AJCore_SendFox_Mailer ) {
				$phpmailer = new AJCore_SendFox_Mailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				$phpmailer::$validator = static function ( $email ) {
					return (bool) is_email( $email );
				};
			}
		}
		return $atts;
	}
	add_filter( 'wp_mail', 'ajcore_prepare_sendfox_mailer', 1000 );

	function ajcore_configure_smtp_mailer( $phpmailer ) {
		$settings = get_option( 'ajforms_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		if ( 'sendfox' === ajcore_current_mail_profile_key( $settings ) && ajcore_mail_profile_is_set( $settings, 'sendfox' ) && class_exists( 'AJCore_SendFox_Mailer', false ) && $phpmailer instanceof AJCore_SendFox_Mailer ) {
			$phpmailer->Mailer          = 'sendfox'; // PHPMailer then calls sendfoxSend()
			$phpmailer->sendfox_api_key = ajcore_get_sendfox_api_key( $settings );
			return;
		}

		// No mode switch any more: a profile with a host sends over SMTP, a profile without one
		// leaves WordPress on mail(). See AJ Core Mail, which is SMTP settings only.
		$profile = ajcore_get_mail_profile( $settings, ajcore_current_mail_profile_key( $settings ) );
		if ( '' === $profile['host'] && 'smtp' !== $profile['key'] ) {
			// Routed to a profile that isn't set up yet — fall back to profile 1 rather than
			// dropping to mail(), which on most hosts means the message doesn't go at all.
			$profile = ajcore_get_mail_profile( $settings, 'smtp' );
		}
		$host = $profile['host'];
		if ( '' === $host ) {
			// Mode says SMTP but nothing's configured — leave mail() in place rather than handing
			// PHPMailer a half-built SMTP config that would fail in a more confusing way.
			return;
		}

		$encryption = $profile['encryption'];
		$port       = $profile['port'];

		$phpmailer->isSMTP();
		// Fail fast on a wrong host or a blocked port: PHPMailer's default is 300s, which looks like
		// a hung admin screen rather than a misconfiguration. 15s is well beyond a healthy handshake.
		$phpmailer->Timeout    = 15;
		$phpmailer->SMTPKeepAlive = false;
		$phpmailer->Host       = $host;
		$phpmailer->Port       = $port > 0 ? $port : ( 'ssl' === $encryption ? 465 : 587 );
		$phpmailer->SMTPSecure = in_array( $encryption, array( 'ssl', 'tls' ), true ) ? $encryption : '';
		$phpmailer->SMTPAutoTLS = 'none' !== $encryption;

		$username = $profile['username'];
		$password = ajcore_get_smtp_password( $profile['key'] );
		if ( $profile['auth'] && '' !== $username ) {
			$phpmailer->SMTPAuth = true;
			$phpmailer->Username = $username;
			$phpmailer->Password = $password;
		} else {
			$phpmailer->SMTPAuth = false;
		}

		// Envelope sender = the authenticated mailbox, while the header From stays whatever AJCore
		// set (the per-brand donotreply@ address). Two reasons:
		//
		// 1. Most providers only relay mail whose ENVELOPE sender is the mailbox you logged in as,
		//    and reject or rewrite anything else. PHPMailer uses Sender for the envelope (MAIL FROM)
		//    when it's set, and falls back to From otherwise — so without this, one shared login
		//    forces every site's visible From down to that one address.
		// 2. It's the standard way to say "sent on behalf of": clients render the From/Sender split
		//    as "donotreply@ncllcagents.com via itspector.com" (Gmail) or "… on behalf of …"
		//    (Outlook), and bounces route back to the mailbox that can actually receive them.
		//
		// Note this is the envelope only — nothing here touches From, Reply-To, or the brand name.
		if ( $profile['envelope_from'] && is_email( $username ) ) {
			$phpmailer->Sender = $username;
		}
	}
	add_action( 'phpmailer_init', 'ajcore_configure_smtp_mailer', 5 );
}

/**
 * Adds a plain-text alternative to every HTML email AJCore sends.
 *
 * An HTML-only message (no text/plain part) is one of the oldest and most reliable spam
 * heuristics there is — legitimate mailers send multipart/alternative, bulk senders and phishing
 * kits usually don't. WordPress's wp_mail() sets ContentType to text/html and leaves AltBody
 * empty, so every branded AJCore email was going out single-part until now.
 *
 * Runs at phpmailer_init so it sees the FINAL body (after ajcore_log_outgoing_mail() has injected
 * the open-tracking pixel), and never overwrites an AltBody a caller set deliberately.
 */
if ( ! function_exists( 'ajcore_html_email_to_plain_text' ) ) {
	function ajcore_html_email_to_plain_text( $html ) {
		$text = (string) $html;
		// Drop anything that has no text meaning before tags are stripped.
		$text = preg_replace( '#<(style|script|head|title)\b[^>]*>.*?</\1>#is', '', $text );
		// Keep link targets — a text part whose links vanished reads as broken.
		$text = preg_replace_callback(
			'#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is',
			function ( $m ) {
				$label = trim( html_entity_decode( wp_strip_all_tags( $m[2] ), ENT_QUOTES, 'UTF-8' ) );
				$href  = trim( $m[1] );
				if ( '' === $label || $label === $href ) {
					return $href;
				}
				return $label . ' ( ' . $href . ' )';
			},
			$text
		);
		// Block-level boundaries become line breaks so the text part keeps the layout's structure.
		// <br> swallows the whitespace after it: nl2br() emits "<br />\n", which would otherwise
		// double every line of a multi-line block like the registered-agent address.
		$text = preg_replace( '#<br\s*/?>\s*#i', "\n", $text );
		$text = preg_replace( '#</(p|div|tr|h1|h2|h3|h4|li|table)>#i', "\n\n", $text );
		// Cells sit side by side on one visual line (checklist tick + its text), so they need a
		// separating space, not a line break, once the tags are gone.
		$text = preg_replace( '#</t[dh]>#i', ' ', $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = str_replace( "\xc2\xa0", ' ', $text );
		// Collapse runs of spaces/blank lines left behind by the table-based HTML layout.
		$text = preg_replace( '#[ \t]+#', ' ', $text );
		$text = preg_replace( '#\n[ \t]+#', "\n", $text );
		$text = preg_replace( '#\n{3,}#', "\n\n", $text );

		return trim( $text );
	}
}

if ( ! function_exists( 'ajcore_add_plain_text_email_alternative' ) ) {
	function ajcore_add_plain_text_email_alternative( $phpmailer ) {
		if ( ! is_object( $phpmailer ) || 'text/html' !== strtolower( (string) $phpmailer->ContentType ) ) {
			return;
		}
		if ( '' !== trim( (string) $phpmailer->AltBody ) ) {
			return;
		}
		$text = ajcore_html_email_to_plain_text( $phpmailer->Body );
		if ( '' !== $text ) {
			$phpmailer->AltBody = $text;
		}
	}
	add_action( 'phpmailer_init', 'ajcore_add_plain_text_email_alternative', 1000 );
}

/**
 * Purchase attribution: one row per Stripe Checkout Session started from an AJCore buy button,
 * cart, or portal "add service" button, holding the same visitor/system context AJCore forms
 * already record for a lead (see AJForms::get_submission_meta()) plus where the visitor came
 * from — referrer, landing page, UTM/click IDs — and the chat widget's ajcore_visitor_uuid when
 * one is present, which is what ties a purchase back to that visitor's browsing history in
 * aj_portal_visitor_log.
 *
 * Created lazily here rather than only in the activator because the write happens on a plain
 * front-end admin-ajax request: a site may never have loaded wp-admin since updating, so the
 * admin-side ensure_portal_schema() migration path cannot be relied on. Same reasoning as the
 * open-tracking columns in ajcore_email_log_table_exists() above.
 */
if ( ! function_exists( 'ajcore_checkout_attribution_db' ) ) {
	function ajcore_checkout_attribution_db() {
		return function_exists( 'ajcore_get_portal_db' ) ? ajcore_get_portal_db() : $GLOBALS['wpdb'];
	}
}

if ( ! function_exists( 'ajcore_checkout_attribution_table' ) ) {
	function ajcore_checkout_attribution_table() {
		return ajcore_checkout_attribution_db()->prefix . 'aj_portal_checkout_attribution';
	}
}

if ( ! function_exists( 'ajcore_checkout_attribution_table_exists' ) ) {
	function ajcore_checkout_attribution_table_exists() {
		static $exists = null;
		if ( null !== $exists ) {
			return $exists;
		}

		$pdb   = ajcore_checkout_attribution_db();
		$table = ajcore_checkout_attribution_table();

		if ( $pdb->get_var( $pdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			$charset_collate = $pdb->get_charset_collate();
			$pdb->query(
				"CREATE TABLE IF NOT EXISTS {$table} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					site_uuid varchar(100) DEFAULT '' NOT NULL,
					checkout_session_id varchar(191) NOT NULL,
					stripe_customer_id varchar(191) DEFAULT '' NOT NULL,
					visitor_uuid varchar(64) DEFAULT '' NOT NULL,
					surface varchar(100) DEFAULT '' NOT NULL,
					price_ids text NULL,
					ip_address varchar(100) DEFAULT '' NOT NULL,
					device_type varchar(30) DEFAULT '' NOT NULL,
					browser varchar(100) DEFAULT '' NOT NULL,
					os varchar(100) DEFAULT '' NOT NULL,
					user_agent text NULL,
					landing_page text NULL,
					referrer text NULL,
					utm_source varchar(191) DEFAULT '' NOT NULL,
					utm_medium varchar(191) DEFAULT '' NOT NULL,
					utm_campaign varchar(191) DEFAULT '' NOT NULL,
					utm_term varchar(191) DEFAULT '' NOT NULL,
					utm_content varchar(191) DEFAULT '' NOT NULL,
					click_id varchar(191) DEFAULT '' NOT NULL,
					screen_size varchar(50) DEFAULT '' NOT NULL,
					timezone varchar(100) DEFAULT '' NOT NULL,
					language varchar(50) DEFAULT '' NOT NULL,
					status varchar(20) DEFAULT 'started' NOT NULL,
					completed_at datetime NULL,
					created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY checkout_session_id (checkout_session_id),
					KEY stripe_customer_id (stripe_customer_id),
					KEY visitor_uuid (visitor_uuid),
					KEY status (status),
					KEY created_at (created_at)
				) {$charset_collate}"
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$exists = ( $pdb->get_var( $pdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		return $exists;
	}
}

/**
 * Prints the one shared helper every AJCore checkout button uses to attach where-they-came-from
 * context to its admin-ajax request. Mirrors AJForms::render_tracking_inputs() field-for-field so
 * a purchase and a form lead carry the same shape of data, and adds the click IDs ad platforms
 * append (gclid/fbclid/msclkid) plus the chat widget's visitor id.
 *
 * Referrer and UTMs are read from a first-touch record in sessionStorage, not just the current
 * URL: by the time someone clicks Buy they have usually navigated away from the ad-tagged landing
 * page, so reading window.location alone would attribute almost every purchase to the site itself.
 */
if ( ! function_exists( 'ajcore_print_checkout_attribution_script' ) ) {
	function ajcore_print_checkout_attribution_script() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		?>
		<script>
		(function () {
			var FIRST_TOUCH_KEY = 'ajcore_first_touch';
			var PARAM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
			var CLICK_KEYS = ['gclid', 'fbclid', 'msclkid'];

			function readFirstTouch() {
				try { return JSON.parse(window.sessionStorage.getItem(FIRST_TOUCH_KEY) || '{}') || {}; }
				catch (e) { return {}; }
			}

			function recordFirstTouch() {
				var params = new URLSearchParams(window.location.search || '');
				var stored = readFirstTouch();
				// Only the FIRST tagged page view of a session wins — a later untagged page must not
				// overwrite the ad/campaign that actually brought the visitor here.
				if (stored.landing_page) {
					return stored;
				}
				var touch = {
					landing_page: window.location.href || '',
					referrer: document.referrer || '',
					click_id: ''
				};
				PARAM_KEYS.forEach(function (key) { touch[key] = params.get(key) || ''; });
				CLICK_KEYS.forEach(function (key) {
					if (!touch.click_id && params.get(key)) { touch.click_id = key + ':' + params.get(key); }
				});
				try { window.sessionStorage.setItem(FIRST_TOUCH_KEY, JSON.stringify(touch)); } catch (e) { /* private mode */ }
				return touch;
			}

			function visitorUuid() {
				try { return window.localStorage.getItem('ajcore_visitor_uuid') || ''; } catch (e) { return ''; }
			}

			var touch = recordFirstTouch();

			window.ajcoreAppendAttribution = function (formData) {
				if (!formData || typeof formData.append !== 'function') { return formData; }
				formData.append('ajf_landing_page', touch.landing_page || window.location.href || '');
				formData.append('ajf_referrer', touch.referrer || document.referrer || '');
				PARAM_KEYS.forEach(function (key) { formData.append('ajf_' + key, touch[key] || ''); });
				formData.append('ajf_click_id', touch.click_id || '');
				formData.append('ajf_visitor_uuid', visitorUuid());
				formData.append('ajf_screen_size', window.screen ? window.screen.width + 'x' + window.screen.height : '');
				try { formData.append('ajf_timezone', Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) { formData.append('ajf_timezone', ''); }
				formData.append('ajf_language', navigator.language || '');
				return formData;
			};
		})();
		</script>
		<?php
	}
	add_action( 'wp_footer', 'ajcore_print_checkout_attribution_script', 1 );
}

/**
 * Renders the self-hosted Live Chat widget on the front end of this site, when chat_widget_enabled
 * is on. That toggle is a LOCAL per-site option (unlike the other chat_* settings — server URL,
 * secrets, engagement toggles — which are master-controlled and shared across the connected-site
 * network via ajforms_get_settings()), so each site turns its own visitor widget on or off. The
 * shared config still has to be in place (chat_server_url, site UUID) for the widget to connect.
 * Vanilla JS, no framework, to keep the visitor-facing payload tiny; connects directly to the
 * AJOps chat server's WebSocket endpoint configured in chat_server_url.
 */
function ajcore_render_chat_widget() {
	if ( is_admin() ) {
		return;
	}
	$settings = function_exists( 'ajforms_get_settings' ) ? ajforms_get_settings() : array();
	if ( '1' !== (string) ( $settings['chat_widget_enabled'] ?? '' ) ) {
		return;
	}
	$server_url = untrailingslashit( trim( (string) ( $settings['chat_server_url'] ?? '' ) ) );
	$site_uuid  = (string) get_option( 'ajcore_site_uuid', '' );
	if ( '' === $server_url || '' === $site_uuid ) {
		return;
	}

	// Logged-in Client Portal customers already told us who they are — prefilling their name/
	// email/phone into the chat widget's pre-chat form means they don't have to type it again just
	// to say hello. Gated behind is_user_logged_in() (cheap, WP core already resolved this on every
	// request) so anonymous visitors — the overwhelming majority of front-end pageviews — never pay
	// for the extra DB lookups below; this only runs for actual logged-in users.
	$known_name  = '';
	$known_email = '';
	$known_phone = '';
	if ( is_user_logged_in() ) {
		$user = wp_get_current_user();
		if ( $user && $user->ID ) {
			$known_name  = $user->display_name;
			$known_email = $user->user_email;
			global $wpdb;
			// aj_auth_user_mappings is always local, never in the shared DB — same reasoning as
			// get_current_user_portal_access_context()'s identical comment on the class-based copy
			// of this same two-step lookup.
			$mapping_table = $wpdb->prefix . 'aj_auth_user_mappings';
			$stripe_customer_id = $wpdb->get_var( $wpdb->prepare( "SELECT stripe_customer_id FROM {$mapping_table} WHERE user_id = %d ORDER BY updated_at DESC, id DESC LIMIT 1", $user->ID ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $stripe_customer_id && function_exists( 'ajcore_get_portal_db' ) ) {
				$pdb = ajcore_get_portal_db();
				$customers_table = $pdb->prefix . 'aj_portal_stripe_customers';
				$cust = $pdb->get_row( $pdb->prepare( "SELECT name, email, phone FROM {$customers_table} WHERE stripe_customer_id = %s LIMIT 1", $stripe_customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $cust ) {
					$known_name  = $cust->name ? $cust->name : $known_name;
					$known_email = $cust->email ? $cust->email : $known_email;
					$known_phone = (string) $cust->phone;
				}
			}
		}
	}
	?>
	<script>
		window.AJCoreChatConfig = {
			serverUrl: <?php echo wp_json_encode( $server_url ); ?>,
			siteUuid: <?php echo wp_json_encode( $site_uuid ); ?>,
			visitorRestUrl: <?php echo wp_json_encode( rest_url( 'ajcore/v1/visitor/' ) ); ?>,
			businessHoursEnabled: <?php echo wp_json_encode( '1' === (string) ( $settings['chat_business_hours_enabled'] ?? '' ) ); ?>,
			businessHours: <?php echo wp_json_encode( (string) ( $settings['chat_business_hours'] ?? '' ) ); ?>,
			engagePopupEnabled: <?php echo wp_json_encode( '1' === (string) ( $settings['chat_engage_popup_enabled'] ?? '1' ) ); ?>,
			engagePopupDelayMs: <?php echo wp_json_encode( max( 0, absint( $settings['chat_engage_popup_delay_seconds'] ?? 25 ) ) * 1000 ); ?>,
			identifyEnabled: <?php echo wp_json_encode( '1' === (string) ( $settings['visitor_identify_enabled'] ?? '' ) ); ?>,
			identifyDelayMs: <?php echo wp_json_encode( max( 0, absint( $settings['visitor_identify_delay_seconds'] ?? 55 ) ) * 1000 ); ?>,
			timerEnabled: <?php echo wp_json_encode( '1' === (string) ( $settings['visitor_timer_enabled'] ?? '' ) ); ?>,
			knownName: <?php echo wp_json_encode( $known_name ); ?>,
			knownEmail: <?php echo wp_json_encode( $known_email ); ?>,
			knownPhone: <?php echo wp_json_encode( $known_phone ); ?>,
			phoneMode: <?php echo wp_json_encode( in_array( (string) ( $settings['chat_phone_mode'] ?? 'text' ), array( 'text', 'chat', 'both' ), true ) ? (string) $settings['chat_phone_mode'] : 'text' ); ?>,
			textNumber: <?php echo wp_json_encode( (string) ( $settings['chat_text_number'] ?? '' ) ); ?>
		};
	</script>
	<script src="<?php echo esc_url( AJFORMS_PLUGIN_URL . 'assets/js/ajcore-chat-widget.js' ); ?>?v=<?php echo esc_attr( AJFORMS_VERSION ); ?>" defer></script>
	<?php
}
add_action( 'wp_footer', 'ajcore_render_chat_widget' );

/**
 * Ambient "new chat" notification (chime + floating bubble) for staff anywhere in WP-admin, not
 * just while the Live Chat tab is open — WP-admin has no persistent connection like AJOps' single
 * WebSocket, so this polls GET /ops/chat/sessions on an interval instead and compares the newest
 * last_message_at it's seen (persisted in localStorage, so it survives page navigations) against
 * what comes back each time.
 */
function ajcore_render_chat_admin_notifications() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$live_chat_url = add_query_arg( array( 'page' => 'ajforms-client-portal', 'tab' => 'chat' ), admin_url( 'admin.php' ) );
	?>
	<script>
		window.AJCoreChatAdminNotifyConfig = {
			restUrl: <?php echo wp_json_encode( rest_url( 'ajcore/v1/ops/chat/sessions' ) ); ?>,
			nonce: <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>,
			liveChatUrl: <?php echo wp_json_encode( $live_chat_url ); ?>
		};
	</script>
	<script src="<?php echo esc_url( AJFORMS_PLUGIN_URL . 'assets/js/ajcore-chat-admin-notify.js' ); ?>?v=<?php echo esc_attr( AJFORMS_VERSION ); ?>" defer></script>
	<?php
}
add_action( 'admin_footer', 'ajcore_render_chat_admin_notifications' );

/**
 * Begins execution of the plugin.
 */
function run_ajforms() {
	require_once AJFORMS_PLUGIN_DIR . 'includes/class-ajforms.php';
	require_once AJCORE_PLUGIN_DIR . 'modules/storage/class-ajcore-customer-files.php';
	require_once AJCORE_PLUGIN_DIR . 'modules/storage/class-ajcore-storage-service.php';

	$plugin = new AJForms();
	$plugin->run();

	AJCore_Storage_Service::instance();

	require_once AJCORE_PLUGIN_DIR . 'modules/storage/class-ajcore-media-dashboard.php';
	AJCore_Media_Dashboard::init();
}

run_ajforms();

/**
 * One-time cleanup of the four sample tasks older AJCore versions added to every site (BOI Report,
 * Annual Report and two tax-return tasks). They are gone from AJCore, but updating from an older
 * version runs that older code once more, which adds them back; this removes them on the next
 * request. It only removes rows that are still untouched: global, never edited (created_by 0),
 * exact original title, and no customer status or comment on them. Runs once after each AJCore
 * update (not once ever): the older version's update step can add the tasks again after an earlier
 * run, so each new version gets its own pass.
 */
function ajcore_remove_seeded_default_tasks() {
	if ( AJCORE_VERSION === (string) get_option( 'ajcore_seeded_tasks_removed', '' ) ) {
		return;
	}
	$pdb = function_exists( 'ajcore_get_portal_db' ) ? ajcore_get_portal_db() : $GLOBALS['wpdb'];
	if ( ! $pdb ) {
		return;
	}
	$tasks = $pdb->prefix . 'aj_portal_tasks';
	if ( $pdb->get_var( $pdb->prepare( 'SHOW TABLES LIKE %s', $tasks ) ) !== $tasks ) {
		return; // portal tables not set up here yet: try again next time
	}
	$statuses = $pdb->prefix . 'aj_portal_task_statuses';
	$comments = $pdb->prefix . 'aj_portal_task_comments';
	$titles   = array( 'BOI Report', 'Annual Report', 'Tax Return for Multi-Member LLCs / K-1s', 'Tax Return for Pass-Through LLCs' );
	$in       = implode( ',', array_fill( 0, count( $titles ), '%s' ) );
	$ids      = (array) $pdb->get_col(
		$pdb->prepare( "SELECT id FROM `{$tasks}` WHERE task_scope = 'global' AND created_by = 0 AND title IN ({$in})", $titles )
	);
	foreach ( $ids as $id ) {
		$id   = (int) $id;
		$used = (int) $pdb->get_var( "SELECT COUNT(*) FROM `{$statuses}` WHERE task_id = {$id}" ) + (int) $pdb->get_var( "SELECT COUNT(*) FROM `{$comments}` WHERE task_id = {$id}" );
		if ( 0 === $used ) {
			$pdb->delete( $tasks, array( 'id' => $id ), array( '%d' ) );
		}
	}
	update_option( 'ajcore_seeded_tasks_removed', AJCORE_VERSION, false );
}
add_action( 'plugins_loaded', 'ajcore_remove_seeded_default_tasks', 30 );

/**
 * Zoho Mail and Pipeline live in AJCore. The guards skip them while an older AJCore-RA still ships its own copy
 * (it defines these classes when its files load, before this runs), so a half-deployed pair never doubles up.
 */
function ajcore_boot_mail_features() {
	if ( ! class_exists( 'AJCore_RA_Zoho_Mail' ) ) {
		AJCore_Zoho_Mail::init();
	}
	if ( ! class_exists( 'AJCore_RA_Gmail_Intake' ) ) {
		AJCore_Pipeline::init();
	}
	if ( ! class_exists( 'AJCore_RA_Zoho_Mail' ) && ! class_exists( 'AJCore_RA_Gmail_Intake' ) ) {
		AJCore_Pipeline_Tab::init(); // one "Pipeline" tab replaces the Pipeline and Zoho Mail tabs
		AJCore_Mail_Pipelines::init(); // mailbox sub-pipelines that extensions register (invoices, insurance, ...)
	}
}
add_action( 'plugins_loaded', 'ajcore_boot_mail_features', 20 );

require_once AJCORE_PLUGIN_DIR . 'modules/reviews/bootstrap.php';
require_once AJCORE_PLUGIN_DIR . 'modules/telephony/bootstrap.php';
require_once AJCORE_PLUGIN_DIR . 'modules/finance/bootstrap.php';
require_once AJCORE_PLUGIN_DIR . 'modules/insurance/bootstrap.php';
