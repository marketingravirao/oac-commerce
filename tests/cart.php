<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}
require __DIR__ . '/catalogue.php';
function get_current_user_id() { return $GLOBALS['cart_user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function is_super_admin( $id ) { return false; }
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'roles' => array( 'oac_customer' ), 'user_email' => 'test@example.org' ); }
function get_user_meta( $id, $key, $single ) { return $GLOBALS['user_meta'][ $id ][ $key ] ?? ''; }
function get_userdata( $id ) { return (object) array( 'ID' => $id, 'first_name' => 'Ananya' ); }
function sanitize_email( $email ) { return $email; }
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
$catalogue_http = static function ( $url, $args ) {
	verify( '/contacts/lookup' === parse_url( $url, PHP_URL_PATH ), 'verified mailbox lookup' );
	return array( 200, '{"contacts":[]}' );
};
$stored = &$options[ Catalogue::option() ]['quotes'][ $master ][ $seeds['master']['price'] ];
$admin = false;
$cart_user = 0;
$read = array( 'op' => 'read' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_OAC_CART'] = '1';
$_SERVER['HTTP_ORIGIN'] = 'https://example.org';
verify( 403 === Cart::handle( $read )['status'], 'foreign origin' );
$_SERVER['HTTP_ORIGIN'] = 'https://' . 'onlineastrologyclasses.com';
$environment = 'development';
verify( 403 === Cart::handle( $read )['status'], 'disallowed environment' );
$environment = 'production';
$empty = Cart::handle( $read );
verify( 0 === $empty['total_minor'] && 4 === count( $empty['courses'] ), 'empty guest and refill' );
verify( ! isset( $empty['courses']['master']['product'] ) && 'blocked' === GHL_API::products(), 'public projection and private client' );
$guest_cart = cart_call( $empty, 'add', 'master' );
verify( 1500001 === $guest_cart['total_minor'], 'guest selection and total' );
verify( array( 'subtotal_minor' => 1500001, 'tax_minor' => 270000, 'total_minor' => 1770001 ) === $guest_cart['summary'], 'guest GST estimate is separate from base checkout amount' );
verify( 401 === cart_call( $guest_cart, 'checkout' )['status'], 'guest checkout requires verification' );
$cart_user = 17;
$claimed = Cart::handle( $read );
verify( $guest_cart['items'] === $claimed['items'], 'transfer on login' );
$blocked = cart_call( $claimed, 'checkout' );
verify( 409 === $blocked['status'] && 'profile' === $blocked['student']['message'] && false === $blocked['student']['profile']
	&& empty( $blocked['student']['checkout'] ), 'checkout blocked until student details are complete' );
$user_meta[17] = array( 'oac_phone' => '+919876543210', 'oac_country' => 'IN', 'oac_region' => 'Goa', 'oac_terms_version' => Profile::TERMS_VERSION );
$allowed = Cart::handle( $read );
verify( true === $allowed['student']['profile'], 'complete details reported to the cart' );
$user_meta[17]['oac_terms_version'] = '2000-01-01';
verify( false === Cart::handle( $read )['student']['profile'] && 'profile' === cart_call( $claimed, 'checkout' )['student']['message'], 'changed Terms must be accepted again' );
unset( $user_meta[17] );
$cart_user = 0;
verify( ! Cart::handle( $read )['items'], 'claimed cart private after logout' );
$cart_user = 17;
$empty = cart_call( $claimed, 'remove', 'master' );
unset( $_SERVER['HTTP_X_OAC_CSRF'] );
verify( 403 === Cart::handle( array( 'op' => 'add', 'key' => 'master' ) )['status'], 'missing csrf' );
verify( 400 === Cart::handle( $read + array( 'price' => 1 ) )['status'], 'reject injected price' );
verify( 400 === cart_call( $empty, 'add', 'unknown' )['status'], 'unknown key' );
$one = cart_call( $empty, 'add', 'master' );
verify( 1500001 === $one['total_minor'], 'integer price' );
verify( 409 === cart_call( $empty, 'add', 'guru' )['status'], 'stale tab' );
verify( $one['items'] === cart_call( $one, 'add', 'master' )['items'], 'quantity one' );
$two = cart_call( $one, 'add', 'predictive' );
verify( 2499901 === $two['total_minor'] && $two['items'] === Cart::handle( $read )['items'], 'multi and persistent' );
// Complete Path: several courses in one add.
foreach ( array( 'guru,unknown', 'guru,', ',guru', 'guru,,master', 'Guru', 'guru master', str_repeat( 'guru,', 20 ) . 'guru' ) as $bad ) {
	verify( 400 === cart_call( $two, 'add', $bad )['status'], 'batch add rejects ' . $bad );
}
verify( $two['items'] === Cart::handle( $read )['items'], 'rejected batch adds nothing' );
verify( 400 === cart_call( $two, 'remove', 'master,predictive' )['status'], 'remove takes one key' );
$batch = cart_call( $two, 'add', 'guru,master,professional,guru' );
verify( array( 'master', 'predictive', 'guru', 'professional' ) === array_keys( $batch['items'] )
	&& $two['items']['master'] === $batch['items']['master'] && $batch['items'] === Cart::handle( $read )['items'], 'batch add: all courses, once, existing prices kept' );
$two = cart_call( cart_call( $batch, 'remove', 'guru' ), 'remove', 'professional' );
verify( array( 'master', 'predictive' ) === array_keys( $two['items'] ), 'batch removed again' );
$cookie = $_COOKIE;
$_COOKIE = array();
verify( ! Cart::handle( $read )['items'] && 403 === cart_call( $two, 'remove', 'master' )['status'], 'session isolation' );
$_COOKIE = $cookie;
$cart_user = 42;
verify( ! Cart::handle( $read )['items'], 'login boundary' );
$cart_user = 17;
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
$clear_cookie = $_COOKIE['__Host-oac_cart'];
$clear_browser = $clear_cookie . '|' . serialize( Config::ids() ) . '|';
$clear_id = 'oac_cart_' . hash( 'sha256', $clear_browser . get_current_user_id() );
set_transient( $clear_id, array( 'master' => 1549900, 'predictive' => 999900 ), 3600 );
verify( Cart::clear_paid( $clear_id, array( array( 'key' => 'master', 'amount_minor' => 1549900 ) ) )
	&& array( 'predictive' => 999900 ) === get_transient( $clear_id ), 'verified checkout clearing removes only unchanged purchased courses' );
set_transient( $clear_id, array( 'master' => 1500001, 'predictive' => 999900 ), 3600 );
verify( Cart::clear_paid( $clear_id, array( array( 'key' => 'master', 'amount_minor' => 1549900 ) ) )
	&& array( 'master' => 1500001, 'predictive' => 999900 ) === get_transient( $clear_id ), 'cart changes after checkout are preserved' );
$_COOKIE['__Host-oac_cart'] .= 'x';
verify( 403 === cart_call( $accepted, 'remove', 'predictive' )['status'], 'forged cookie' );
echo "PASS: $checks cart checks.\n";
