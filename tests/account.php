<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );

class Config {
	public static function active() { return true; }
	public static function host() { return self::HOST; }
	public static function origin() { return 'https://' . self::HOST; }
	public const HOST = 'onlineastrologyclasses.com';
}
class GHL_API {
	public static function resolve_contact( $email ) { $GLOBALS['lookups'] = ( $GLOBALS['lookups'] ?? 0 ) + 1; return array( 'status' => $GLOBALS['resolution'] ); }
	public static function eligibility( $email, $keys ) { return array_fill_keys( $keys, 'eligible' ); }
}
class Verification {
	public static function verify_challenge( $email, $code ) { return '123456' === $code; }
	public static function send_challenge( $email ) { $GLOBALS['codes'][] = $email; return 'sent'; }
}
class Catalogue {
	public static function storefront() { return array( 'demo' => array() ); }
}
class Result extends \Exception {
	public $data;
	public function __construct( $data ) { $this->data = $data; }
}
function wp_send_json( $data, $status = 200 ) { throw new Result( $data ); }
function nocache_headers() {}
function wp_unslash( $data ) { return $data; }
function wp_verify_nonce( $nonce, $key ) { return 'valid' === $nonce; }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function is_user_logged_in() { return ! empty( $GLOBALS['signed'] ); }
function get_user_by( $field, $email ) { return in_array( $email, $GLOBALS['strangers'] ?? array(), true ) ? false : wp_get_current_user(); }
function wp_salt( $scheme ) { return 'salt'; }
function do_action( $hook, ...$args ) { $GLOBALS['fired'][] = array( $hook, $args ); }
function wp_get_current_user() { return get_userdata( $GLOBALS['uid'] ); }
function get_user_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function add_action( $hook, $callback ) { $GLOBALS['actions'][ $hook ] = $callback; }
function remove_action( $hook, $callback ) { unset( $GLOBALS['actions'][ $hook ] ); }
function wp_create_nonce( $action ) { return 'nonce-' . ( $GLOBALS['signed'] ?? 0 ) . '-' . ( $_COOKIE[ LOGGED_IN_COOKIE ] ?? '' ); }
define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_test' );
function delete_user_meta( ...$args ) {}
function wp_clear_auth_cookie() {}
function wp_set_current_user( $id ) {}
function is_ssl() { return true; }
function wp_set_auth_cookie( $id, $remember, $secure ) {
	$GLOBALS['signed'] = $id;
	if ( isset( $GLOBALS['actions']['set_logged_in_cookie'] ) ) ( $GLOBALS['actions']['set_logged_in_cookie'] )( 'session-' . $id );
}
function wp_logout() { $GLOBALS['signed'] = 0; }
function sanitize_email( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function set_transient( $key, $value, $ttl ) { $GLOBALS['states'] = $value; }
function delete_transient( $key ) { unset( $GLOBALS['states'] ); }
function get_transient( $key ) { return $GLOBALS['states'] ?? false; }
function wp_update_user( $data ) { $GLOBALS['profile'] = $data; $GLOBALS['names'][ $data['ID'] ] = $data['first_name']; return $data['ID']; }
function is_wp_error( $result ) { return false; }
function submit( $op, $fields = array() ) {
	$_POST = $fields + array( 'op' => $op, 'email' => 'student@example.test' );
	try { Account::endpoint(); } catch ( Result $e ) { return $e->data; }
}

require __DIR__ . '/../includes/class-profile.php';
require __DIR__ . '/../includes/class-account.php';

function check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

function get_userdata( $id ) { return (object) array( 'ID' => $id, 'user_email' => 'student@example.test', 'first_name' => $GLOBALS['names'][ $id ] ?? '', 'display_name' => '', 'roles' => array( 42 === $id ? 'oac_customer' : ( 43 === $id ? 'subscriber' : 'administrator' ) ) ); }
function is_super_admin( $id ) { return false; }
$checks = 0;
$uid = 42;
check( ! Account::toolbar_visible( true ), 'customer toolbar hidden' );
$uid = 43;
check( ! Account::toolbar_visible( true ), 'subscriber toolbar hidden' );
$uid = 11;
check( Account::toolbar_visible( true ) && ! Account::toolbar_visible( false ), 'staff toolbar preference preserved' );
check( 100 === Account::cookie_expiration( 100, 11, true ), 'staff cookie unchanged' );
check( 2592000 === Account::cookie_expiration( 172800, 42, true ), 'remembered session lasts 30 days' );
check( 172800 === Account::cookie_expiration( 172800, 42, false ), 'nonremembered session unchanged' );

$method = new \ReflectionMethod( Account::class, 'origin' );
$method->setAccessible( true );
$GLOBALS['_SERVER'] = array();
$origin = &$GLOBALS['_SERVER'];
$_SERVER = $origin;
check( false === $method->invoke( null ), 'missing auth origin denied' );
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
$_SERVER['HTTP_X_OAC_AUTH'] = '1';
check( false === $method->invoke( null ), 'foreign auth origin denied' );
$_SERVER['HTTP_ORIGIN'] = 'https://onlineastrologyclasses.com';
check( true === $method->invoke( null ), 'approved staging origin allowed' );

$logout = new \ReflectionMethod( Account::class, 'secure_login' );
check( $logout->getNumberOfRequiredParameters() === 1, 'secure login requires a user identity' );

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_OAC_AUTH_NONCE'] = 'valid';
$uid = 42;
$resolution = 'ambiguous';
$valid = array( 'code' => '123456' );
check( isset( submit( 'verify', array( 'code' => '111111' ) )['error'] ) && ! is_user_logged_in(), 'bad code' );
check( isset( submit( 'verify', $valid )['error'] ) && ! is_user_logged_in(), 'ambiguous identity' );
$resolution = 'new';
$uid = 11;
check( isset( submit( 'verify', $valid )['error'] ) && ! is_user_logged_in(), 'staff excluded' );
$uid = 42;
check( submit( 'verify', $valid )['authenticated'] && is_user_logged_in(), 'student login' );
check( 'eligible' === submit( 'state' )['courses']['demo'], 'student state' );
// Sign-in tab: an email we have never seen gets no code.
$signed_before = $GLOBALS['signed'];
$GLOBALS['signed'] = 0;
$strangers = array( 'new@example.test' );
$resolution = 'new';
$codes = array();
$stranger = array( 'email' => 'new@example.test', 'intent' => 'signin' );
check( 'not_found' === submit( 'send', $stranger )['message'] && ! $codes, 'unknown email: no code, not_found' );
check( 'sent' === submit( 'send', array( 'intent' => 'register' ) + $stranger )['message'] && array( 'new@example.test' ) === $codes, 'register tab sends a code to a new email' );
check( 'sent' === submit( 'send', array( 'email' => 'new@example.test' ) )['message'], 'older pages without intent keep working' );
$resolution = 'existing';
check( 'sent' === submit( 'send', $stranger )['message'], 'HighLevel contact without an account can sign in' );
$resolution = 'ambiguous';
check( 'sent' === submit( 'send', $stranger )['message'], 'HighLevel unavailable: not turned away' );
$resolution = 'new';
$lookups = 0;
check( 'not_found' === submit( 'send', array( 'intent' => 'signin' ) )['message'] && 1 === $lookups, 'WordPress account never in HighLevel: not found (tests/account-link.php covers linked accounts)' );
$states = array();
$lookups = 0;
for ( $i = 0; $i < 35; $i++ ) { submit( 'send', $stranger ); }
check( 30 === $lookups && 'sent' === submit( 'send', $stranger )['message'], 'lookups limited per address; after that the code limits apply' );
$states = array();
$GLOBALS['signed'] = $signed_before;
$resolution = 'new';
$signed_in = submit( 'state' );
check( false === $signed_in['profile_complete'], 'new student must add details' );
check( 'nonce-42-session-42' === $signed_in['nonce'], 'details nonce belongs to the new session' );
$details = array( 'name' => 'Ananya Rao', 'country' => 'IN', 'region' => 'Karnataka', 'phone' => '98765 43210', 'terms' => '1' );
check( 400 === submit( 'details', array( 'terms' => '' ) + $details )['status'], 'terms required the first time' );
check( 400 === submit( 'details', array( 'region' => 'Atlantis' ) + $details )['status'], 'Indian state validated' );
check( 400 === submit( 'details', array( 'phone' => '12345' ) + $details )['status'], 'phone validated' );
check( 400 === submit( 'details', array( 'country' => 'XX' ) + $details )['status'], 'country validated' );
check( 400 === submit( 'details', array( 'name' => ' ' ) + $details )['status'], 'name required' );
check( false === submit( 'state' )['profile_complete'], 'rejected details not saved' );
$saved = submit( 'details', $details + array( 'role' => 'administrator', 'ID' => 11 ) );
check( $saved['profile_complete'] && 'Ananya Rao' === $saved['name'] && 42 === $profile['ID'] && ! isset( $profile['role'] ), 'details saved to own account only' );
check( '+919876543210' === $meta[42]['oac_phone'] && 'Karnataka' === $meta[42]['oac_region'], 'phone normalised, state stored' );
check( Profile::TERMS_VERSION === $meta[42]['oac_terms_version'] && '' !== $meta[42]['oac_terms_accepted_at'], 'terms acceptance recorded' );
check( '0' === $meta[42]['oac_marketing_consent'], 'marketing consent never assumed' );
check( array( 'oac_commerce_profile_saved', array( 42 ) ) === end( $fired ), 'saved details queue the HighLevel lead' );
$moved = submit( 'details', array( 'country' => 'GB', 'phone' => '+44 7700 900123', 'marketing' => '1', 'terms' => '' ) + $details );
check( $moved['profile_complete'] && '' === $meta[42]['oac_region'] && '1' === $meta[42]['oac_marketing_consent'], 'terms not asked again; state cleared outside India' );
check( 400 === submit( 'details', array( 'country' => 'GB', 'phone' => '07700 900123' ) + $details )['status'], 'international number needs country code' );
check( '+919876543210' === Profile::phone( '+91 98765-43210', 'US' ) && null === Profile::phone( '+91 12345 67890', 'IN' )
	&& '+919876543210' === Profile::phone( '098765 43210', 'IN' ) && '+447700900123' === Profile::phone( '0044 7700 900123', 'GB' ), 'phone formats' );
$uid = 11;
check( 403 === submit( 'details', $details )['status'], 'staff cannot use student details' );
$uid = 42;
$GLOBALS['signed'] = 0;
check( 403 === submit( 'details', $details )['status'], 'guest cannot save details' );
$GLOBALS['signed'] = 42;
submit( 'profile', array( 'name' => 'Student', 'role' => 'administrator', 'ID' => 11 ) );
check( 42 === $profile['ID'] && ! isset( $profile['role'], $profile['user_email'] ), 'profile restricted to own name' );
$_SERVER['HTTP_X_OAC_AUTH_NONCE'] = '';
check( isset( submit( 'logout' )['error'] ) && is_user_logged_in(), 'logout requires nonce' );
$_SERVER['HTTP_X_OAC_AUTH_NONCE'] = 'valid';
check( ! submit( 'logout' )['authenticated'] && ! is_user_logged_in(), 'student signed out' );
echo "PASS: $checks focused account security checks.\n";
