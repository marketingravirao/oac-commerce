<?php
// Print the real checkout or confirmation shortcode inside the theme's page.php structure.
namespace {
	if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) exit( 1 );
	ob_start();
	require __DIR__ . '/checkout.php';
	ob_end_clean();
	foreach ( array( 'esc_html', 'esc_attr', 'esc_url' ) as $name ) {
		if ( ! function_exists( $name ) ) eval( "function $name( \$s ) { return htmlspecialchars( (string) \$s, ENT_QUOTES ); }" );
	}
	function rest_url( $path ) { return 'https://onlineastrologyclasses.com/wp-json/' . $path; }
	function wp_create_nonce( $action ) { return 'fixture'; }
	function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
	function get_permalink() { return '/checkout/'; }
	function plugin_dir_path( $file ) { return dirname( __DIR__ ) . '/'; }
	function plugin_dir_url( $file ) { return '/'; }
	function wp_enqueue_style( ...$args ) {}
	function wp_enqueue_script( ...$args ) {}
	define( 'OAC\Commerce\PLUGIN_FILE', dirname( __DIR__ ) . '/oac-commerce.php' );
	$view = $argv[1] ?? 'checkout';
	$GLOBALS['user_id'] = 'guest' === $view ? 0 : 17;
	\OAC\Commerce\Config::$staging = true;
	\OAC\Commerce\Config::$checkout_url = 'https://store.onlineastrologyclasses.com/checkout';
	$order = 'confirmation' === $view;
	echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/theme.css"><link rel="stylesheet" href="/checkout.css">'
		. '<main class="site-width content-page"><article class="page"><h1>' . ( $order ? 'Order Confirmation' : 'Checkout' ) . '</h1>'
		. ( $order ? \OAC\Commerce\Checkout::render_confirmation() : \OAC\Commerce\Checkout::render_checkout() )
		. '</article></main><script src="/checkout.js"></script>';
}
