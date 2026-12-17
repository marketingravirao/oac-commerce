<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
eval( 'namespace { class WP_Error { public $code; public $status; public function __construct($code, $message, $data = array()) { $this->code = $code; $this->status = $data["status"] ?? 500; } } }' );
require __DIR__ . '/../includes/class-checkout.php';

class Rest { public const NS = 'oac-commerce/v1'; }
class Config {
	public static $checkout_url = 'https://app.onlineastrologyclasses.com/preview/test';
	public static function staging() { return true; }
	public static function checkout_url() { return self::$checkout_url; }
	public static function checkout_origin() { return 'https://' . parse_url( self::$checkout_url, PHP_URL_HOST ); }
	public static function ids() { return array( 'location_id' => 'loc', 'store_id' => 'store' ); }
}
class GHL_API {
	public static $state = 'eligible';
	public static function eligibility( $email, $keys ) { return array_fill_keys( $keys, self::$state ); }
}
class Verification {
	public static function identity_hash( $cart ) { return str_repeat('a', 64); }
	public static function hash_identity( $location, $email ) { return str_repeat('a', 64); }
	public static function verified_email( $cart ) { return ''; }
}
class Catalogue {
	public static $live = array();
	public static function authoritative( $keys ) { return self::$live; }
}
class Database {
	public function prepare( $query, $value ) { return $query; }
	public function get_var( $query ) { return 1; }
}
class Request {
	private $method;
	private $origin;
	private $body;
	public function __construct( $method = 'POST', $origin = 'https://app.onlineastrologyclasses.com', $body = array() ) {
		$this->method = $method;
		$this->origin = $origin;
		$this->body = $body;
	}
	public function get_method() { return $this->method; }
	public function get_header( $name ) { return 'origin' === strtolower( $name ) ? $this->origin : null; }
	public function get_json_params() { return $this->body; }
}
function wp_parse_url( $url ) { return parse_url( $url ); }
function set_transient( $key, $value, $ttl ) { $GLOBALS['store'][ $key ] = $value; return true; }
function get_transient( $key ) { return $GLOBALS['store'][ $key ] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['store'][ $key ] ); }
function nocache_headers() {}
function check( $condition, $label ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

$checks = 0;
$wpdb = new Database();
$store = $GLOBALS['store'] = array();
$product = str_repeat( '1', 24 );
$price = str_repeat( '2', 24 );
Catalogue::$live = array(
	'master' => array( 'product' => $product, 'price' => $price, 'name' => 'Master', 'amount_minor' => 1549900 ),
);
check( ! Checkout::permission( new Request( 'POST', 'https://evil.example' ) ), 'foreign origin denied' );
check( Checkout::permission( new Request( 'OPTIONS' ) ), 'approved origin allowed' );
$issued = Checkout::issue( 'cart-id', array( 'master' => 1549900 ), 1549900, 'mj2@myriadsolutionz.com' );
check( is_array( $issued ) && false !== strpos( $issued['redirect'], '#oac_checkout=' ), 'opaque fragment redirect issued' );
$parts = parse_url( $issued['redirect'] );
$token = substr( $parts['fragment'] ?? '', strlen( 'oac_checkout=' ) );
check( preg_match( '/^[a-f0-9]{64}$/D', $token ), 'opaque 256-bit token format' );
$redeemed = Checkout::redeem( new Request( 'POST', 'https://app.onlineastrologyclasses.com', array( 'token' => $token ) ) );
check( is_array( $redeemed ) && 'cart_details_store' === $redeemed['storage_key'], 'valid single redemption');
$replay = Checkout::redeem( new Request( 'POST', 'https://app.onlineastrologyclasses.com', array( 'token' => $token ) ) );
check( $replay instanceof \WP_Error && 410 === $replay->status, 'replay denied' );
Config::$checkout_url = 'https://store.onlineastrologyclasses.com/checkout';
check( Checkout::permission( new Request( 'POST', 'https://store.onlineastrologyclasses.com' ) ), 'published store origin allowed' );
check( ! Checkout::permission( new Request( 'POST', 'https://app.onlineastrologyclasses.com' ) ), 'preview origin denied when store URL active' );
check( ! Checkout::permission( new Request( 'POST', '' ) ), 'missing origin denied' );
$second = Checkout::issue( 'cart-id', array( 'master' => 1549900 ), 1549900, 'student@example.org' );
GHL_API::$state = 'owned';
$second_token = explode( '#oac_checkout=', $second['redirect'] )[1];
$changed = Checkout::redeem( new Request( 'POST', Config::checkout_origin(), array( 'token' => $second_token ) ) );
check( $changed instanceof \WP_Error && 409 === $changed->status, 'access change blocks redemption' );
Catalogue::$live = array();
check( 'stale' === Checkout::issue( 'cart-id', array( 'master' => 1549900 ), 1549900 ), 'stale live catalogue rejected' );
echo "PASS: $checks checkout bridge security checks.\n";
