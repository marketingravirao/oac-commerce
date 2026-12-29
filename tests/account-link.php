<?php
// Accounts follow their HighLevel contact: an email changed in HighLevel moves the website account with it.
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_test' );

class Config {
	public static function ids() { return array( 'location_id' => 'loc123' ); }
	public static function active() { return true; }
	public static function host() { return 'onlineastrologyclasses.com'; }
	public static function origin() { return 'https://onlineastrologyclasses.com'; }
}
// HighLevel: $contacts maps contact id => email. $down makes every call fail.
class GHL_API {
	public static $lead_error = '';
	public static function resolve_contact( $email ) {
		$GLOBALS['lookups'][] = $email;
		if ( ! empty( $GLOBALS['down'] ) ) {
			return array( 'status' => 'ambiguous' );
		}
		$id = array_search( $email, $GLOBALS['contacts'], true );
		return false === $id ? array( 'status' => 'new' ) : array( 'status' => 'existing', 'id' => $id );
	}
	public static function lead_request( string $path, string $method, array $body = array() ) {
		$GLOBALS['reads'][] = $path;
		if ( ! empty( $GLOBALS['down'] ) ) {
			return 'transport';
		}
		$id = rawurldecode( substr( $path, strlen( '/contacts/' ) ) );
		if ( ! isset( $GLOBALS['contacts'][ $id ] ) ) {
			return 'contact_not_found';
		}
		return (object) array( 'contact' => (object) ( array( 'id' => $id, 'locationId' => 'loc123', 'email' => strtoupper( $GLOBALS['contacts'][ $id ] ) ) + ( $GLOBALS['details'][ $id ] ?? array() ) ) );
	}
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
	public $status;
	public function __construct( $data, $status ) { $this->data = $data; $this->status = $status; }
}

// A small WordPress user store: $users[id] = email, $roles[id], $meta[id][key].
function get_user_by( $field, $email ) {
	$id = array_search( strtolower( $email ), $GLOBALS['users'], true );
	return false === $id ? false : get_userdata( $id );
}
function get_userdata( $id ) {
	return isset( $GLOBALS['users'][ $id ] ) ? (object) array( 'ID' => $id, 'user_email' => $GLOBALS['users'][ $id ],
		'first_name' => $GLOBALS['meta'][ $id ]['first_name'] ?? '', 'display_name' => '', 'roles' => array( $GLOBALS['roles'][ $id ] ?? 'oac_customer' ) ) : false;
}
function get_users( $args ) {
	$found = array();
	foreach ( $GLOBALS['users'] as $id => $email ) {
		if ( ( $GLOBALS['meta'][ $id ][ $args['meta_key'] ] ?? null ) === $args['meta_value'] ) {
			$found[] = get_userdata( $id );
		}
	}
	return array_slice( $found, 0, $args['number'] );
}
function wp_update_user( $data ) {
	if ( isset( $data['user_email'] ) ) {
		$GLOBALS['users'][ $data['ID'] ] = $data['user_email'];
		$GLOBALS['notices_suppressed'] = ! empty( $GLOBALS['filters']['send_email_change_email'] );
	}
	if ( isset( $data['first_name'] ) ) {
		$GLOBALS['meta'][ $data['ID'] ]['first_name'] = $data['first_name'];
	}
	return $data['ID'];
}
function wp_insert_user( $data ) {
	$id = max( array_keys( $GLOBALS['users'] ) + array( 100 ) ) + 1;
	$GLOBALS['users'][ $id ] = $data['user_email'];
	return $id;
}
function get_user_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function delete_user_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); }
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
function remove_filter( $hook, $callback ) { unset( $GLOBALS['filters'][ $hook ] ); }
function add_action( $hook, $callback ) { $GLOBALS['actions'][ $hook ] = $callback; }
function remove_action( $hook, $callback ) { unset( $GLOBALS['actions'][ $hook ] ); }
function do_action( ...$args ) {}
function wp_send_json( $data, $status = 200 ) { throw new Result( $data, $status ); }
function nocache_headers() {}
function wp_unslash( $data ) { return $data; }
function wp_verify_nonce( $nonce, $key ) { return 'valid' === $nonce; }
function is_email( $value ) { return (bool) filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function is_user_logged_in() { return ! empty( $GLOBALS['signed'] ); }
function wp_get_current_user() { return get_userdata( $GLOBALS['signed'] ); }
function is_super_admin( $id ) { return false; }
function wp_salt( $scheme ) { return 'salt'; }
function wp_create_nonce( $action ) { return 'nonce'; }
function wp_clear_auth_cookie() {}
function wp_set_current_user( $id ) {}
function wp_set_auth_cookie( $id, $remember, $secure ) { $GLOBALS['signed'] = $id; }
function is_ssl() { return true; }
function wp_logout() { $GLOBALS['signed'] = 0; }
function sanitize_email( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_user( $value ) { return preg_replace( '/[^a-z0-9]/', '', $value ); }
function username_exists( $login ) { return false; }
function wp_generate_password( ...$args ) { return 'secret'; }
function is_wp_error( $result ) { return false; }
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; }
function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); }
function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['scheduled'][ $hook . json_encode( $args ) ] ?? false; }
function wp_schedule_single_event( $time, $hook, $args ) { $GLOBALS['scheduled'][ $hook . json_encode( $args ) ] = $time; }
function wp_clear_scheduled_hook( $hook, $args ) { unset( $GLOBALS['scheduled'][ $hook . json_encode( $args ) ] ); }

// The activity log writes through $wpdb; the table already exists.
class Wpdb {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public function insert( $table, $row ) { $GLOBALS['logged'][] = array( $row['event'], $row['user_id'], $row['email'], json_decode( (string) $row['data'], true ) ); return 1; }
}
$wpdb = new Wpdb();
function get_option( $key ) { return 'oac_student_log_schema' === $key ? '1' : false; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function events(): array { return array_column( $GLOBALS['logged'], 0 ); }
require __DIR__ . '/../includes/class-profile.php';
require __DIR__ . '/../includes/class-activity.php';
require __DIR__ . '/../includes/class-leads.php';
require __DIR__ . '/../includes/class-account.php';

$checks = 0;
function check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}
function reset_world( array $users, array $contacts, array $meta = array() ): void {
	$GLOBALS['users'] = $users;
	$GLOBALS['contacts'] = $contacts;
	$GLOBALS['meta'] = $meta;
	$GLOBALS['roles'] = array();
	$GLOBALS['codes'] = array();
	$GLOBALS['lookups'] = array();
	$GLOBALS['reads'] = array();
	$GLOBALS['transients'] = array();
	$GLOBALS['scheduled'] = array();
	$GLOBALS['signed'] = 0;
	$GLOBALS['down'] = false;
	$GLOBALS['details'] = array();
	$GLOBALS['logged'] = array();
}
function signin( string $email ): ?string {
	$_POST = array( 'op' => 'send', 'email' => $email, 'intent' => 'signin' );
	try { Account::endpoint(); } catch ( Result $e ) { return $e->data['message'] ?? null; }
	return null;
}
function register( string $email ): ?string {
	$_POST = array( 'op' => 'send', 'email' => $email, 'intent' => 'register' );
	try { Account::endpoint(); } catch ( Result $e ) { return $e->data['message'] ?? null; }
	return null;
}
function verify( string $email ): Result {
	$GLOBALS['signed'] = 0;
	$_POST = array( 'op' => 'verify', 'email' => $email, 'code' => '123456', 'intent' => $GLOBALS['intent'] ?? 'signin' );
	try { Account::endpoint(); } catch ( Result $e ) { return $e; }
	throw new \RuntimeException( 'no response' );
}

$_SERVER = array(
	'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://onlineastrologyclasses.com', 'HTTP_X_OAC_AUTH' => '1',
	'HTTP_X_OAC_AUTH_NONCE' => 'valid', 'REMOTE_ADDR' => '203.0.113.9',
);
$linked = array( 7 => array( 'oac_ghl_contact_id' => 'contact-ravi' ) );

// 1. Nothing changed: the linked contact still has this email.
reset_world( array( 7 => 'student@oac.test' ), array( 'contact-ravi' => 'student@oac.test' ), $linked );
check( 'sent' === signin( 'student@oac.test' ) && array( 'student@oac.test' ) === $codes, 'linked account, same email: code sent' );
check( array() === $lookups && array( '/contacts/contact-ravi' ) === $reads, 'checked by contact id, no email search' );

// 2. The team changed the email in HighLevel. The old email gets "not found", the account moves.
reset_world( array( 7 => 'student@oac.test' ), array( 'contact-ravi' => 'academic@oac.test' ), $linked );
check( 'not_found' === signin( 'student@oac.test' ) && ! $codes, 'old email after change: not found, no code' );
check( 'academic@oac.test' === $users[7] && ! empty( $notices_suppressed ), 'account moved to the new email, no change notice mailed' );
check( 'sent' === signin( 'academic@oac.test' ), 'new email: code sent' );
$done = verify( 'academic@oac.test' );
check( 7 === $signed && $done->data['authenticated'] && 1 === count( $users ), 'new email signs in to the same account' );
check( array( 'email_changed', 'not_found', 'signed_in' ) === events(), 'log: email change, refused old email, sign-in' );
check( array( 'from' => 'student@oac.test', 'to' => 'academic@oac.test', 'reason' => 'Changed in HighLevel' ) === $logged[0][3] && 7 === $logged[0][1], 'log: old and new email recorded' );
check( array( 'tab' => 'I’m a student' ) === $logged[2][3] && 'academic@oac.test' === $logged[2][2], 'log: which tab signed in' );

// 3. The new email signs in before anyone tries the old one.
reset_world( array( 7 => 'student@oac.test' ), array( 'contact-ravi' => 'academic@oac.test' ), $linked );
check( 'sent' === signin( 'academic@oac.test' ), 'new email known from HighLevel' );
$done = verify( 'academic@oac.test' );
check( 7 === $signed && 'academic@oac.test' === $users[7] && 1 === count( $users ), 'found by contact id: same account, email updated, no duplicate' );
check( array( 'email_changed', 'signed_in' ) === events() && 'Signed in with the new email from HighLevel' === $logged[0][3]['reason'], 'log: account moved by the new email' );

// 4. The old mailbox uses the Register tab: the old account still moves to the contact; the old email starts fresh.
reset_world( array( 7 => 'student@oac.test' ), array( 'contact-ravi' => 'academic@oac.test' ), $linked );
check( 'sent' === register( 'student@oac.test' ), 'register tab sends without the check' );
$done = verify( 'student@oac.test' );
check( 7 !== $signed && 'academic@oac.test' === $users[7] && 'student@oac.test' === $users[ $signed ], 'old email gets a new, empty account; the student keeps theirs' );
check( '' === get_user_meta( $signed, 'oac_ghl_contact_id', true ), 'new account is not linked to the contact' );

// 5. The new email is taken by another account: neither is touched.
reset_world( array( 7 => 'student@oac.test', 8 => 'academic@oac.test' ), array( 'contact-ravi' => 'academic@oac.test' ), $linked );
check( 'not_found' === signin( 'student@oac.test' ) && 'student@oac.test' === $users[7], 'new email already used: old email not found, nothing moved' );
check( 409 === verify( 'student@oac.test' )->status && ! $signed, 'and the old email cannot sign in' );

// 6. Contact deleted in HighLevel.
reset_world( array( 7 => 'student@oac.test' ), array(), $linked );
check( 'not_found' === signin( 'student@oac.test' ) && ! isset( $meta[7]['oac_ghl_contact_id'] ), 'deleted contact: not found, link removed' );
check( array( 'contact_deleted', 'not_found' ) === events(), 'log: contact deleted' );
$complete = array( 'first_name' => 'Ravi', 'oac_phone' => '+919876543210', 'oac_country' => 'GB', 'oac_terms_version' => Profile::TERMS_VERSION );
reset_world( array( 7 => 'student@oac.test' ), array(), array( 7 => $linked[7] + $complete ) );
check( 7 === (int) verify( 'student@oac.test' )->data['authenticated'] * $signed && 'pending' === $meta[7]['oac_ghl_lead_status'], 'deleted contact signing in by Register: added back to HighLevel' );

// 7. Accounts with no saved contact id.
reset_world( array( 7 => 'student@oac.test' ), array( 'contact-ravi' => 'student@oac.test' ) );
check( 'sent' === signin( 'student@oac.test' ) && 'contact-ravi' === $meta[7]['oac_ghl_contact_id'], 'older account found by email: linked for next time' );
check( array( 'contact_linked' ) === events(), 'log: contact linked' );
reset_world( array( 7 => 'student@oac.test' ), array(), array( 7 => array( 'oac_ghl_lead_status' => 'pending' ) ) );
check( 'sent' === signin( 'student@oac.test' ), 'just registered, not yet in HighLevel: code sent' );
reset_world( array( 7 => 'student@oac.test' ), array() );
check( 'not_found' === signin( 'student@oac.test' ), 'account never in HighLevel: not found' );

// 8. HighLevel down, staff, nobody.
reset_world( array( 7 => 'student@oac.test' ), array( 'contact-ravi' => 'academic@oac.test' ), $linked );
$down = true;
check( 'sent' === signin( 'student@oac.test' ) && 'student@oac.test' === $users[7], 'HighLevel down: code sent, nothing moved' );
reset_world( array( 3 => 'staff@oac.test' ), array() );
$roles[3] = 'administrator';
check( 'sent' === signin( 'staff@oac.test' ) && array() === $reads && 403 === verify( 'staff@oac.test' )->status, 'staff: no HighLevel check, refused after the code' );
reset_world( array( 7 => 'student@oac.test' ), array() );
check( 'not_found' === signin( 'nobody@oac.test' ) && ! $codes, 'unknown email: not found' );
check( 'gone' === Leads::contact_email( '../x' ) && array() === $reads, 'contact ids validated before any request' );

// 9. An existing HighLevel student signs in for the first time: details start from HighLevel.
reset_world( array(), array( 'contact-ravi' => 'academic@oac.test' ) );
$details = array( 'contact-ravi' => array( 'firstName' => 'Ravi', 'lastName' => 'Rao', 'phone' => '+91 98765 43210', 'country' => 'IN', 'state' => 'karnataka' ) );
$done = verify( 'academic@oac.test' );
$id = $signed;
check( 'Ravi Rao' === $meta[ $id ]['first_name'] && '+919876543210' === $meta[ $id ]['oac_phone'] && 'IN' === $meta[ $id ]['oac_country'] && 'Karnataka' === $meta[ $id ]['oac_region'], 'name, phone, country and state copied from HighLevel' );
check( ! isset( $meta[ $id ]['oac_terms_version'], $meta[ $id ]['oac_marketing_consent'] ) && false === $done->data['profile_complete'], 'terms and marketing are never accepted for the student' );
check( array( 'registered', 'contact_linked', 'details_from_ghl' ) === events() && true === $logged[0][3]['highlevel'], 'log: registration of a known HighLevel student' );
check( array( 'name', 'country', 'phone', 'region' ) === $logged[2][3]['filled'] && 'Ravi Rao' === $logged[2][3]['name'], 'log: which details came from HighLevel' );
reset_world( array( 7 => 'academic@oac.test' ), array( 'contact-ravi' => 'academic@oac.test' ), array( 7 => array( 'first_name' => 'R. Rao', 'oac_country' => 'GB' ) ) );
$details = array( 'contact-ravi' => array( 'firstName' => 'Ravi', 'phone' => '98765 43210', 'country' => 'IN', 'state' => 'Atlantis' ) );
verify( 'academic@oac.test' );
check( 'R. Rao' === $meta[7]['first_name'] && 'GB' === $meta[7]['oac_country'] && ! isset( $meta[7]['oac_phone'], $meta[7]['oac_region'] ), 'saved details kept; invalid HighLevel values ignored' );
reset_world( array(), array( 'contact-ravi' => 'academic@oac.test' ) );
$details = array( 'contact-ravi' => array( 'firstName' => '<b>Ravi</b>', 'country' => 'XX', 'phone' => '12' ) );
verify( 'academic@oac.test' );
check( 'Ravi' === $meta[ $signed ]['first_name'] && ! isset( $meta[ $signed ]['oac_country'], $meta[ $signed ]['oac_phone'] ), 'HighLevel text cleaned, unknown country skipped' );

// Register tab, then sign out.
reset_world( array(), array() );
$intent = 'register';
verify( 'new@oac.test' );
$intent = 'signin';
check( array( 'registered' ) === events() && array( 'tab' => 'New student', 'highlevel' => false ) === $logged[0][3], 'log: new student registered by the Register tab' );
$_POST = array( 'op' => 'logout' );
try { Account::endpoint(); } catch ( Result $e ) {}
check( 'signed_out' === end( $logged )[0], 'log: signed out' );

echo "PASS: $checks account-link checks.\n";
