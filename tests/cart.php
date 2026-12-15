<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}
require __DIR__ . '/catalogue.php';
function get_current_user_id() { return $GLOBALS['cart_user']; }
function wp_salt( $key ) { return 'local-secret'; }
function setcookie( $key, $value, $args ) {
	verify( '__Host-oac_cart' === $key && $args['secure'] && $args['httponly'] && 'Lax' === $args['samesite'] && '/' === $args['path'], 'secure cookie' );
	$_COOKIE[ $key ] = $value;
	return true;
}
function cart_call( $state, $op, $key = '' ) {
	$_SERVER['HTTP_X_OAC_CSRF'] = $state['csrf'];
	return Cart::handle( array( 'op' => $op, 'key' => $key, 'revision' => $state['revision'] ) );
}
$checks = 0;
Config::save( $ids );
$failure = '';
Catalogue::read( true );
$stored = &$options[ Catalogue::option() ]['quotes'][ $master ][ $seeds['master']['price'] ];
$admin = false;
$cart_user = 0;
$read = array( 'op' => 'read' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_OAC_CART'] = '1';
$_SERVER['HTTP_ORIGIN'] = 'https://example.org';
verify( 403 === Cart::handle( $read )['status'], 'foreign origin' );
$_SERVER['HTTP_ORIGIN'] = 'https://' . Config::HOST;
$environment = 'production';
verify( 403 === Cart::handle( $read )['status'], 'production' );
$environment = 'staging';
$empty = Cart::handle( $read );
verify( 0 === $empty['total_minor'] && 4 === count( $empty['courses'] ), 'empty guest and refill' );
verify( ! isset( $empty['courses']['master']['product'] ) && 'blocked' === GHL_API::products(), 'public projection and private client' );
verify( 403 === Cart::handle( array( 'op' => 'add', 'key' => 'master' ) )['status'], 'missing csrf' );
verify( 400 === Cart::handle( $read + array( 'price' => 1 ) )['status'], 'reject injected price' );
verify( 400 === cart_call( $empty, 'add', 'unknown' )['status'], 'unknown key' );
$one = cart_call( $empty, 'add', 'master' );
verify( 1500001 === $one['total_minor'], 'integer price' );
verify( 409 === cart_call( $empty, 'add', 'guru' )['status'], 'stale tab' );
verify( $one['items'] === cart_call( $one, 'add', 'master' )['items'], 'quantity one' );
$two = cart_call( $one, 'add', 'predictive' );
verify( 2499901 === $two['total_minor'] && $two['items'] === Cart::handle( $read )['items'], 'multi and persistent' );
$cookie = $_COOKIE;
$_COOKIE = array();
verify( ! Cart::handle( $read )['items'] && 403 === cart_call( $two, 'remove', 'master' )['status'], 'session isolation' );
$_COOKIE = $cookie;
$cart_user = 42;
verify( ! Cart::handle( $read )['items'], 'login boundary' );
$cart_user = 0;
$stored['amount_minor'] = 1549900;
$changed = Cart::handle( $read );
verify( $changed['changed'] && 2549800 === $changed['total_minor'], 'price changed' );
verify( 409 === cart_call( $two, 'accept' )['status'], 'old price confirmation' );
$accepted = cart_call( $changed, 'accept' );
verify( ! $accepted['changed'], 'accept fresh price' );
$stored = null;
$missing = Cart::handle( $read );
verify( null === $missing['total_minor'] && 2 === count( $missing['items'] ), 'unavailable retained' );
verify( 999900 === cart_call( $missing, 'remove', 'master' )['total_minor'], 'remove unavailable' );
unset( $options[ Catalogue::option() ] );
$failure = 'network';
verify( null === Cart::handle( $read )['total_minor'], 'no stale total on failure' );
$count = $requests;
Cart::handle( $read );
verify( $count === $requests, 'no frontend sync' );
$_COOKIE['__Host-oac_cart'] .= 'x';
verify( 403 === cart_call( $accepted, 'remove', 'predictive' )['status'], 'forged cookie' );
echo "PASS: $checks cart checks.\n";
