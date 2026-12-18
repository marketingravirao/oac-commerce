<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
eval( 'namespace { class WP_Error { public $code; public $status; public function __construct($code, $message, $data = array()) { $this->code = $code; $this->status = $data["status"] ?? 500; } } }' );
define( 'OBJECT', 'OBJECT' );
require __DIR__ . '/../includes/class-checkout.php';

class Rest { public const NS = 'oac-commerce/v1'; }
class Config {
	public const HOST = 'onlineastrologyclasses.com';
	public static $staging = true;
	public static $checkout_url = 'https://app.onlineastrologyclasses.com/preview/test';
	public static function active() { return self::$staging; }
	public static function host() { return self::HOST; }
	public static function origin() { return 'https://' . self::HOST; }
	public static function checkout_url() { return self::$checkout_url; }
	public static function checkout_origin() { return 'https://' . parse_url( self::$checkout_url, PHP_URL_HOST ); }
	public static function ids() { return array( 'location_id' => 'loc', 'store_id' => 'store' ); }
}
class GHL_API {
	public static $state = 'eligible';
	public static $payment_status = 'pending';
	public static $payment_calls = 0;
	public static function eligibility( $email, $keys ) { return array_fill_keys( $keys, self::$state ); }
	public static function checkout_payment_status( $session, $email ) {
		++self::$payment_calls;
		return array( 'status' => self::$payment_status, 'reference' => 'order1234' );
	}
}
class Account {
	public static function customer( $user ) { return 17 === ( $user->ID ?? 0 ); }
}
class Cart {
	public static $clear_calls = 0;
	public static function clear_paid( $cart, $items ) { ++self::$clear_calls; return true; }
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
	private $nonce;
	public function __construct( $method = 'POST', $origin = 'https://app.onlineastrologyclasses.com', $body = array(), $nonce = 'valid_nonce' ) {
		$this->method = $method;
		$this->origin = $origin;
		$this->body = $body;
		$this->nonce = $nonce;
	}
	public function get_method() { return $this->method; }
	public function get_header( $name ) {
		if ( 'origin' === strtolower( $name ) ) return $this->origin;
		return 'x-wp-nonce' === strtolower( $name ) ? $this->nonce : null;
	}
	public function get_json_params() { return $this->body; }
}
function wp_parse_url( $url ) { return parse_url( $url ); }
function home_url( $path = '/' ) { return 'https://onlineastrologyclasses.com' . $path; }
function is_email( $email ) { return is_string( $email ) && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function is_user_logged_in() { return 17 === ( $GLOBALS['user_id'] ?? 0 ); }
function get_current_user_id() { return $GLOBALS['user_id'] ?? 0; }
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'user_email' => 'student@example.org' ); }
function sanitize_email( $email ) { return $email; }
function wp_verify_nonce( $nonce, $action ) { return 'valid_nonce' === $nonce && 'wp_rest' === $action; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['store'][ $key ] = $value; return true; }
function get_transient( $key ) { return $GLOBALS['store'][ $key ] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['store'][ $key ] ); }
function nocache_headers() {}
function current_user_can( $cap ) { return 'manage_options' === $cap && ! empty( $GLOBALS['admin'] ); }
function get_page_by_path( $slug ) { return $GLOBALS['pages'][ $slug ] ?? null; }
function wp_insert_post( $post, $error ) {
	$id = ++$GLOBALS['page_id'];
	$post['ID'] = $id;
	$GLOBALS['pages'][ $post['post_name'] ] = (object) $post;
	return $id;
}
function get_post( $id ) {
	foreach ( $GLOBALS['pages'] as $page ) if ( $id === $page->ID ) return $page;
	return null;
}
function is_wp_error( $value ) { return false; }
function check( $condition, $label ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

$checks = 0;
$user_id = 17;
$admin = true;
$pages = array();
$page_id = 0;
$wpdb = new Database();
$store = $GLOBALS['store'] = array();
$GLOBALS['pages'] = &$pages;
$GLOBALS['page_id'] = &$page_id;
$product = str_repeat( '1', 24 );
$price = str_repeat( '2', 24 );
$cart_id = 'oac_cart_' . str_repeat( 'a', 64 );
Catalogue::$live = array(
	'master' => array( 'product' => $product, 'price' => $price, 'name' => 'Master', 'amount_minor' => 1549900 ),
);
check( ! Checkout::permission( new Request( 'POST', 'https://evil.example' ) ), 'foreign origin denied' );
check( Checkout::permission( new Request( 'OPTIONS' ) ), 'approved origin allowed' );
Checkout::ensure_pages();
check( 2 === count( $pages ) && '[oac_checkout]' === $pages['checkout']->post_content
	&& '[oac_order_confirmation]' === $pages['order-confirmation']->post_content, 'dedicated pages provision on staging' );
Checkout::ensure_pages();
check( 2 === count( $pages ), 'page provisioning is idempotent' );
$pages['checkout']->post_content = 'existing page content';
Checkout::ensure_pages();
check( 'existing page content' === $pages['checkout']->post_content, 'existing page content is never overwritten' );
$staging = Config::$staging;
Config::$staging = false;
$before_pages = count( $pages );
Checkout::ensure_pages();
check( $before_pages === count( $pages ), 'page provisioning is staging-only' );
Config::$staging = $staging;
$issued = Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'mj2@myriadsolutionz.com', 17 );
check( is_array( $issued ) && 0 === strpos( $issued['redirect'], 'https://onlineastrologyclasses.com/checkout/?oac_context=oac_checkout_context_' )
	&& false !== strpos( $issued['redirect'], '#oac_checkout=' ), 'authorized checkout redirect carries a resumable context and single-use token' );
$user_id = 0;
check( 'verify' === Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'student@example.org', 17 ),
	'checkout issue requires the matching authenticated customer' );
$user_id = 17;
check( true === Checkout::status_permission( new Request( 'GET' ) ), 'order status requires valid customer session and REST nonce' );
$user_id = 0;
check( Checkout::status_permission( new Request( 'GET' ) ) instanceof \WP_Error, 'unauthenticated order status is denied' );
$user_id = 17;
check( true === Checkout::resume_permission( new Request( 'POST' ) ), 'checkout resume requires a valid customer session and REST nonce' );
$invalid_nonce = Checkout::resume_permission( new Request( 'POST', Config::checkout_origin(), array(), 'invalid_nonce' ) );
check( $invalid_nonce instanceof \WP_Error && 403 === $invalid_nonce->status, 'invalid checkout resume nonce is denied' );
$user_id = 0;
check( Checkout::resume_permission( new Request( 'POST' ) ) instanceof \WP_Error, 'unauthenticated checkout resume is denied' );
$user_id = 17;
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
$second = Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'student@example.org', 17 );
$second_parts = parse_url( $second['redirect'] );
parse_str( $second_parts['query'] ?? '', $second_query );
$second_context = $second_query['oac_context'] ?? '';
$second_token = substr( $second_parts['fragment'] ?? '', strlen( 'oac_checkout=' ) );
set_transient( $cart_id, array( 'master' => 1549900 ), 3600 );
$resumed = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array( 'context_id' => $second_context ) ) );
check( is_array( $resumed ) && preg_match( '/^[a-f0-9]{64}$/D', $resumed['token'] ?? '' ), 'refresh issues a new opaque token for the authenticated checkout context' );
$resumed_from_latest = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array() ) );
check( is_array( $resumed_from_latest ) && preg_match( '/^[a-f0-9]{64}$/D', $resumed_from_latest['token'] ?? '' ), 'refresh without a context parameter uses the authenticated latest checkout' );
$old_token = Checkout::redeem( new Request( 'POST', Config::checkout_origin(), array( 'token' => $second_token ) ) );
check( $old_token instanceof \WP_Error && 410 === $old_token->status, 'resuming invalidates the previously issued token' );
$superseded_token = Checkout::redeem( new Request( 'POST', Config::checkout_origin(), array( 'token' => $resumed['token'] ) ) );
check( $superseded_token instanceof \WP_Error && 410 === $superseded_token->status, 'repeated refresh invalidates the prior resume token' );
$resumed_checkout = Checkout::redeem( new Request( 'POST', Config::checkout_origin(), array( 'token' => $resumed_from_latest['token'] ) ) );
check( is_array( $resumed_checkout ) && 'cart_details_store' === $resumed_checkout['storage_key']
	&& 1 === count( $resumed_checkout['cart']['products'] ), 'resumed token redeems the original authorized cart' );
$resumed_again = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array( 'context_id' => $second_context ) ) );
check( is_array( $resumed_again ), 'checkout can resume after the first token was redeemed' );
$context_after_resume = get_transient( $second_context );
check( true === $context_after_resume['redeemed'], 'resuming preserves the redeemed payment context' );
GHL_API::$payment_status = 'confirmed';
$confirmed_resume = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array( 'context_id' => $second_context ) ) );
check( $confirmed_resume instanceof \WP_Error && 'oac_checkout_already_confirmed' === $confirmed_resume->code
	&& 409 === $confirmed_resume->status, 'confirmed payment cannot reopen checkout' );
GHL_API::$payment_status = 'pending';
$stale_context = Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'student@example.org', 17 );
$stale_parts = parse_url( $stale_context['redirect'] );
parse_str( $stale_parts['query'] ?? '', $stale_query );
set_transient( $cart_id, array( 'master' => 999 ), 3600 );
$stale_resume = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array( 'context_id' => $stale_query['oac_context'] ?? '' ) ) );
check( $stale_resume instanceof \WP_Error && 409 === $stale_resume->status, 'changed cart cannot be resumed' );
set_transient( $cart_id, array( 'master' => 1549900 ), 3600 );
$stale_price_checkout = Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'student@example.org', 17 );
$stale_price_parts = parse_url( $stale_price_checkout['redirect'] );
parse_str( $stale_price_parts['query'] ?? '', $stale_price_query );
Catalogue::$live['master']['amount_minor'] = 1540000;
$stale_price_resume = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array( 'context_id' => $stale_price_query['oac_context'] ?? '' ) ) );
check( $stale_price_resume instanceof \WP_Error && 409 === $stale_price_resume->status, 'changed authoritative price cannot be resumed' );
Catalogue::$live['master']['amount_minor'] = 1549900;
$changed_checkout = Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'student@example.org', 17 );
$changed_parts = parse_url( $changed_checkout['redirect'] );
parse_str( $changed_parts['query'] ?? '', $changed_query );
GHL_API::$state = 'owned';
$changed_resume = Checkout::resume( new Request( 'POST', Config::checkout_origin(), array( 'context_id' => $changed_query['oac_context'] ?? '' ) ) );
check( $changed_resume instanceof \WP_Error && 409 === $changed_resume->status, 'changed access eligibility cannot be resumed' );
$changed_token = substr( $changed_parts['fragment'] ?? '', strlen( 'oac_checkout=' ) );
$changed = Checkout::redeem( new Request( 'POST', Config::checkout_origin(), array( 'token' => $changed_token ) ) );
check( $changed instanceof \WP_Error && 409 === $changed->status, 'access change blocks redemption' );
Catalogue::$live = array();
check( 'stale' === Checkout::issue( $cart_id, array( 'master' => 1549900 ), 1549900, 'student@example.org', 17 ), 'stale live catalogue rejected' );
$context_id = 'oac_checkout_context_' . str_repeat( 'c', 32 );
$context = array(
	'id' => $context_id, 'user_id' => 17, 'email' => 'student@example.org', 'email_hash' => hash( 'sha256', 'student@example.org' ),
	'issued_at' => time() - 10, 'until' => time() + 3600, 'cart_id' => 'oac_cart_' . str_repeat( 'a', 64 ),
	'items' => array( array(
		'key' => 'master', 'name' => 'Master', 'product' => $product, 'price' => $price, 'amount_minor' => 1549900,
	) ),
	'total_minor' => 1549900, 'redeemed' => false,
);
set_transient( 'oac_checkout_latest_17', $context_id, 3600 );
set_transient( $context_id, $context, 3600 );
GHL_API::$payment_calls = 0;
Cart::$clear_calls = 0;
check( 'pending' === Checkout::confirmation_status( new Request( 'GET' ) )['status'] && 0 === GHL_API::$payment_calls
	&& 0 === Cart::$clear_calls, 'unredeemed checkout is pending without payment reads or cart changes' );
$context['redeemed'] = true;
set_transient( $context_id, $context, 3600 );
GHL_API::$payment_status = 'pending';
check( 'pending' === Checkout::confirmation_status( new Request( 'GET' ) )['status'] && 0 === Cart::$clear_calls,
	'unverified payment does not clear the cart' );
GHL_API::$payment_status = 'confirmed';
GHL_API::$state = 'owned';
$confirmed = Checkout::confirmation_status( new Request( 'GET' ) );
check( 'confirmed' === $confirmed['status'] && 'completed' === $confirmed['enrolment']
	&& 'Master' === $confirmed['courses'][0]['name'] && true === $confirmed['cart_cleared']
	&& 1 === Cart::$clear_calls, 'verified payment clears purchased items and reports authoritative enrolment' );
$payment_calls = GHL_API::$payment_calls;
Checkout::confirmation_status( new Request( 'GET' ) );
check( $payment_calls === GHL_API::$payment_calls, 'recent verified payment status is reused during progress polling' );
echo "PASS: $checks checkout bridge security checks.\n";
