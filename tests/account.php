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
	public static function resolve_contact( $email ) { return array( 'status' => $GLOBALS['resolution'] ); }
	public static function eligibility( $email, $keys ) { return array_fill_keys( $keys, 'eligible' ); }
}
class Verification {
	public static function verify_challenge( $email, $code ) { return '123456' === $code; }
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
function get_user_by( $field, $email ) { return wp_get_current_user(); }
function wp_get_current_user() { return get_userdata( $GLOBALS['uid'] ); }
function get_user_meta( ...$args ) { return 'Student'; }
function update_user_meta( ...$args ) {}
function delete_user_meta( ...$args ) {}
function wp_clear_auth_cookie() {}
function wp_set_current_user( $id ) {}
function is_ssl() { return true; }
function wp_set_auth_cookie( $id, $remember, $secure ) { $GLOBALS['signed'] = $id; }
function wp_logout() { $GLOBALS['signed'] = 0; }
function sanitize_email( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function set_transient( $key, $value, $ttl ) { $GLOBALS['states'] = $value; }
function delete_transient( $key ) { unset( $GLOBALS['states'] ); }
function get_transient( $key ) { return $GLOBALS['states'] ?? false; }
function wp_update_user( $data ) { $GLOBALS['profile'] = $data; return $data['ID']; }
function is_wp_error( $result ) { return false; }
function submit( $op, $fields = array() ) {
	$_POST = array( 'op' => $op, 'email' => 'student@example.test' ) + $fields;
	try { Account::endpoint(); } catch ( Result $e ) { return $e->data; }
}

require __DIR__ . '/../includes/class-account.php';

function check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

function get_userdata( $id ) { return (object) array( 'ID' => $id, 'user_email' => 'student@example.test', 'roles' => array( 42 === $id ? 'oac_customer' : ( 43 === $id ? 'subscriber' : 'administrator' ) ) ); }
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
submit( 'profile', array( 'name' => 'Student', 'role' => 'administrator', 'ID' => 11 ) );
check( 42 === $profile['ID'] && ! isset( $profile['role'], $profile['user_email'] ), 'profile restricted to own name' );
$_SERVER['HTTP_X_OAC_AUTH_NONCE'] = '';
check( isset( submit( 'logout' )['error'] ) && is_user_logged_in(), 'logout requires nonce' );
$_SERVER['HTTP_X_OAC_AUTH_NONCE'] = 'valid';
check( ! submit( 'logout' )['authenticated'] && ! is_user_logged_in(), 'student signed out' );
echo "PASS: $checks focused account security checks.\n";
