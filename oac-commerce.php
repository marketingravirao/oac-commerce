<?php
/**
 * Plugin Name: OAC Commerce
 * Description: Staging-only HighLevel connection and course catalogue for Online Astrology Classes.
 * Version: 0.2.0
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Text Domain: oac-commerce
 */

namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-config.php';
	require_once __DIR__ . '/includes/class-ghl-api.php';
	require_once __DIR__ . '/includes/class-settings.php';

	require_once __DIR__ . '/includes/class-mappings.php';
	require_once __DIR__ . '/includes/class-catalogue.php';
	require_once __DIR__ . '/includes/class-catalogue-admin.php';

	add_action( 'admin_menu', array( Settings::class, 'register' ) );
}
