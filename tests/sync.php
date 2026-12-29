<?php
namespace OAC\Commerce;
const VERSION = 'test';
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) exit( 1 );
define( 'ABSPATH', __DIR__ );
define( 'OAC_GHL_TOKEN', 'mock-only' );
foreach ( array( 'config', 'enrolment', 'ghl-api', 'catalogue', 'operations', 'mappings', 'cart', 'verification', 'profile', 'account' ) as $file ) {
	require __DIR__ . '/../includes/class-' . $file . '.php';
}
function check( $pass, $label ) {
	if ( ! $pass ) { fwrite( STDERR, 'FAIL '.$label."\n" ); exit( 1 ); }
	++$GLOBALS['checks'];
}
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function is_ssl() { return true; }
function is_admin() { return false; }
function wp_get_environment_type() { return 'production'; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_doing_cron() { return $GLOBALS['cron']; }
function current_user_can( $cap ) { return $GLOBALS['admin']; }
function wp_cache_delete( ...$args ) {}
function get_option( $k, $default = false ) { return $GLOBALS['db'][ $k ] ?? $default; }
function update_option( $k, $v, $autoload ) {
	if ( $GLOBALS['write_error'] && $k === Catalogue::option() ) return false;
	$GLOBALS['db'][ $k ] = $v;
	$GLOBALS['autoload'][ $k ] = $autoload;
	return true;
}
function get_transient( $k ) { return $GLOBALS['temp'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl ) { $GLOBALS['temp'][ $k ] = $v; return true; }
function is_user_logged_in() { return empty( $GLOBALS['guest'] ) && get_current_user_id() > 0; }
function is_super_admin( $id ) { return false; }
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'roles' => array( 'oac_customer' ), 'user_email' => 'test@example.org' ); }
function get_user_meta( $id, $key, $single ) { return ''; }
function get_userdata( $id ) { return (object) array( 'ID' => $id, 'first_name' => '' ); }
function sanitize_email( $email ) { return $email; }
function get_current_user_id() { return 17; }
function wp_salt( $x ) { return 'mock'; }
function setcookie( $key, $value, $args ) { $_COOKIE[ $key ] = $value; return true; }
function get_post_type( $post ) { return 'course'; }
function get_post_status( $post ) { return $GLOBALS['statuses'][ $post ] ?? 'publish'; }
function is_wp_error( $r ) { return false; }
function wp_remote_retrieve_response_code( $r ) { return $r ? 200 : 503; }
function wp_remote_retrieve_body( $r ) { return json_encode( $r ); }
function wp_safe_remote_get( $url, $args ) {
	global $amount, $calls, $failure, $products, $prices;
	++$calls;
	$path = parse_url( $url, PHP_URL_PATH );
	if ( '/contacts/lookup' === $path ) return array( 'contacts' => array() );
	if ( '/products/' === $path ) return array( 'products' => $products, 'total' => 2 );
	$pid = explode( '/', $path )[2];
	if ( $failure && $pid === $products[1]['_id'] ) return false;
	$price = $prices[ $pid ];
	$price['amount'] = $amount;
	return array( 'prices' => array( $price ), 'total' => 1 );
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function wp_next_scheduled( $key ) { return $GLOBALS['scheduled'] ?? false; }
function wp_schedule_event( $when, $period, $key ) { $GLOBALS['scheduled'] = $period; ++$GLOBALS['events']; }
function wp_clear_scheduled_hook( $key ) { unset( $GLOBALS['scheduled'] ); }
const PLUGIN_FILE = __FILE__;
$wpdb = new class {
	public $options = 'mock';
	public function prepare( $s, $k ) { return $s; }
	public function get_var( $s ) { return 1; }
};
$_SERVER = array( 'HTTP_HOST' => 'onlineastrologyclasses.com', 'HTTP_ORIGIN' => 'https://'.'onlineastrologyclasses.com', 'HTTP_X_OAC_CART' => '1', 'REQUEST_METHOD' => 'POST' );
$db = array( 'home' => $_SERVER['HTTP_ORIGIN'], 'siteurl' => $_SERVER['HTTP_ORIGIN'],
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => 'Store' ) );
$checks = $calls = $events = 0;
$amount = 100;
$admin = $cron = $failure = $write_error = false;
$rows = array_slice( Mappings::all(), 0, 2, true );
foreach ( $rows as $key => $row ) {
	$rows[ $key ]['enabled'] = true;
	$rows[ $key ]['enum'] = $key;
	$products[] = array( '_id' => $row['product'], 'name' => $key, 'productType' => 'DIGITAL', 'locationId' => Config::ids()['location_id'], 'availableInStore' => true );
	$prices[ $row['product'] ] = array( '_id' => $row['price'], 'name' => $key, 'type' => 'one_time', 'currency' => 'INR' );
}
$rows['predictive']['post'] = '42';
$db[ Mappings::option() ] = $rows;
Catalogue::register();
Catalogue::register();
check( 1 === $events && 'daily' === $scheduled, 'schedule once' );
check( ! Catalogue::storefront() && ! $calls, 'no guest cold fetch' );
$admin = true;
$start = Catalogue::read( true );
$opt = Catalogue::option();
check( 2 === count( $start['courses'] ) && false === $autoload[ $opt ], 'manual snapshot' );
$admin = false;
$db[ $opt ]['time'] -= 172800;
$old = $db[ $opt ];
$count = $calls;
check( 'INR 100.00 + 18% GST for students based in India' === Catalogue::course_price( '', 42 ) && $count === $calls, 'local course price and conditional GST after two days' );
$read = array( 'op' => 'read' );
$temp['oac_account_state_17'] = array( 'predictive' => 'eligible' );
$empty = Cart::handle( $read );
$_SERVER['HTTP_X_OAC_CSRF'] = $empty['csrf'];
$cart = Cart::handle( array( 'op' => 'add', 'key' => 'predictive', 'revision' => $empty['revision'] ) );
check( 10000 === $cart['total_minor'] && $count === $calls && 0 === $cart['remaining'], 'local cart' );
$db[ Mappings::option() ]['professional']['enabled'] = false;
check( 1 === count( Catalogue::storefront() ) && $old === $db[ $opt ], 'disable independently' );
$db[ Mappings::option() ]['professional']['enabled'] = true;
$db[ Mappings::option() ]['professional']['price'] = str_repeat( 'b', 24 );
check( 1 === count( Catalogue::storefront() ), 'no old quote for remapped price' );
$db[ Mappings::option() ] = $rows;
$cron = $failure = true;
$amount = 123.45;
Catalogue::daily();
check( $db[ $opt ] === $old && 'Failed' === Operations::diagnostics( $start )['syncStatus'], 'second price request failed' );
$failure = false;
$amount = 'broken';
Catalogue::daily();
check( $old === $db[ $opt ], 'invalid amount' );
$amount = 123.45;
$write_error = true;
Catalogue::daily();
check( $old === $db[ $opt ], 'database failure' );
$write_error = false;
Catalogue::daily();
$cron = false;
$count = $calls;
$changed = Cart::handle( $read );
check( $changed['changed'] && 12345 === $changed['total_minor'] && 10000 === $changed['items']['predictive'], 'price recovery requires confirmation' );
$accept = array( 'op' => 'accept', 'revision' => $cart['revision'] );
check( 409 === Cart::handle( $accept )['status'], 'reject stale confirmation' );
$accept['revision'] = $changed['revision'];
check( ! Cart::handle( $accept )['changed'] && $calls === $count, 'accept new amount locally' );
Catalogue::unschedule();
check( ! isset( $scheduled ), 'deactivation' );
echo "PASS: $checks sync checks\n";
