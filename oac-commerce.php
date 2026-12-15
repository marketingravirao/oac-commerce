<?php
/**
 * Plugin Name: OAC Commerce
 * Description: Staging-only HighLevel location connection for Online Astrology Classes.
 * Version: 0.1.0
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

	add_action( 'admin_menu', array( Settings::class, 'register' ) );
}
