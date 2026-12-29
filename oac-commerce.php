<?php
/**
 * Plugin Name: OAC Commerce
 * Description: HighLevel course catalogue, cart, checkout and enrolment for Online Astrology Classes.
 * Version: 1.0.29
 * Requires at least: 6.3
 * Requires PHP: 8.0
 * Text Domain: oac-commerce
 */

namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.29';
const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/course-type.php';
foreach ( array( 'course-pages', 'config', 'enrolment', 'verification', 'ghl-api', 'mappings', 'catalogue', 'operations', 'enrolment-processor', 'payment-webhook', 'rest', 'checkout', 'profile', 'activity', 'leads', 'account', 'cart', 'enquiries', 'crypto', 'sessions', 'zoom' ) as $module ) {
	require_once __DIR__ . '/includes/class-' . $module . '.php';
}
unset( $module );
Course_Pages::register();
add_action( 'rest_api_init', array( Rest::class, 'register' ) );
add_action( 'init', array( Enrolment_Processor::class, 'register' ) );

add_action( 'plugins_loaded', array( Catalogue::class, 'register' ) );
add_action( 'init', array( Cart::class, 'register' ) );
add_action( 'init', array( Checkout::class, 'register' ) );
if ( function_exists( 'register_activation_hook' ) ) {
	register_activation_hook( PLUGIN_FILE, array( Checkout::class, 'ensure_pages' ) );
}
add_filter( 'show_admin_bar', array( Account::class, 'toolbar_visible' ), 100 );
add_action( 'init', array( Account::class, 'register' ) );
add_action( 'init', array( Leads::class, 'register' ) );
add_action( 'init', array( Activity::class, 'register' ) );
add_action( 'init', array( Enquiries::class, 'register' ) );
add_action( 'init', array( Sessions::class, 'register' ) );
Zoom::register();
add_action( 'admin_init', array( Sessions::class, 'upgrade' ) );

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-settings.php';
	require_once __DIR__ . '/includes/class-catalogue-admin.php';
	require_once __DIR__ . '/includes/class-admin.php';
	add_action( 'admin_menu', array( Admin::class, 'register' ) );
	add_action( 'admin_enqueue_scripts', array( Admin::class, 'enqueue' ) );
}
