<?php
/**
 * Insurance module (I001 foundation, I002 upload links): our own, renters' and owners' policies. Engine only; the UI is AJOps.
 * Tenants, owners and properties come from AJCore-RA (filter ajcore_insurance_parties). Plan: docs/architecture/insurance.md.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-ajcore-insurance-store.php';
require_once __DIR__ . '/class-ajcore-insurance-links.php';
require_once __DIR__ . '/class-ajcore-insurance-mail.php';
require_once __DIR__ . '/class-ajcore-insurance-history.php';
require_once __DIR__ . '/class-ajcore-insurance-api.php';

add_action(
	'plugins_loaded',
	static function () {
		AJCore_Insurance_API::init();
		AJCore_Insurance_Links::init();
	},
	20
);
