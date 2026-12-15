<?php
namespace OAC\Commerce;
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) || defined( 'OAC_GHL_TOKEN' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'OAC_GHL_TOKEN', 'mock-token-only' );
require __DIR__ . '/../includes/class-enrolment.php';
require __DIR__ . '/../includes/class-ghl-api.php';
require __DIR__ . '/../includes/class-verification.php';

class Database {
	public function prepare( $query, $name ) { return $query; }
	public function get_var( $query ) { return 1; }
	public $options = 'mock';
}
class Config {
	public static function ids() { return array( 'location_id' => 'loc' ); }
	public static function staging() { return true; }
}
class Mappings {
	public static function all() {
		return array(
			'a' => array( 'enabled' => true, 'enum' => 'master_of_astrology', 'lms' => 'A' ),
			'b' => array( 'enabled' => true, 'enum' => 'test_only', 'lms' => 'B' ),
		);
	}
	public static function valid( $row ) { return true; }
}
class Operations {
	public static function revision() { return 'version'; }
}
class Catalogue {
	public static function syncing() { return false; }
}
function wp_salt( $key ) { return 'fixture'; }
function current_user_can( $cap ) { return false; }
function get_transient( $key ) { return $GLOBALS['store'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['store'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['store'][ $key ] ); }
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function wp_mail( $email, $subject, $message ) {
	preg_match( '/\d{6}/', $message, $m );
	$GLOBALS['otp'] = $m[0];
	return true;
}
function is_wp_error( $response ) { return false; }
function wp_remote_retrieve_response_code( $response ) { return $response ? 200 : 503; }
function wp_remote_retrieve_body( $response ) { return json_encode( $response ); }
function wp_safe_remote_get( $url, $args ) {
	global $mode, $calls, $email;
	++$calls;
	$path = parse_url( $url, PHP_URL_PATH );
	parse_str( parse_url( $url, PHP_URL_QUERY ) ?: '', $q );
	if ( 'down' === $mode || 'v3' !== $args['headers']['Version'] ) return false;
	if ( '/contacts/lookup' === $path ) {
		$c = array( 'locationId' => 'loc', 'email' => $email, 'id' => 'contact' );
		return array( 'contacts' => 'new' === $mode ? array() : ( 'two' === $mode ? array( $c, $c ) : array( $c ) ) );
	}
	if ( '/associations/relations/contact' === $path ) {
		$r = array( 'id' => 'relation' . $q['skip'], 'firstRecordId' => 'bad' === $mode ? 'someone' : 'contact', 'secondRecordId' => 'r1', 'associationId' => '6b1d021f3e74c65a9f0c16a8' );
		if ( $q['skip'] && 'conflict' === $mode ) $r['secondRecordId'] = 'r2';
		return array( 'relations' => array( $r ), 'total' => 2 );
	}
	if ( false !== strpos( $path, '/records/' ) ) {
		return array( 'record' => array( 'id' => basename( $path ), 'properties' => array(
			'course_name' => 'master_of_astrology', 'enrolment_status' => 'active',
			'payment_status' => 'unpaid' === $mode ? 'pending' : 'paid',
			'access_expiration_date' => 'missing' === $mode ? null : ( 'expired' === $mode ? '2020-01-01' : '2099-01-01' ),
		) ) );
	}
	if ( false !== strpos( $path, '/courses/' ) ) {
		$list = array();
		if ( isset( $q['cursor'] ) && false !== strpos( $path, '/A/' ) && 'mismatch' !== $mode ) {
			$list[] = array( 'productId' => 'A', 'contactId' => 'contact' );
		}
		return array( 'enrollments' => $list, 'nextCursor' => isset( $q['cursor'] ) ? null : 'next' );
	}
	return false;
}
function check( $condition, $label ) {
	if ( ! $condition ) { fwrite( STDERR, "FAIL $label\n" ); exit( 1 ); }
	++$GLOBALS['checks'];
}
function student( $cart, $op, $code = '' ) {
	return Verification::handle( $cart, array( 'op' => $op, 'email' => $GLOBALS['email'], 'code' => $code ), array( 'a' => 100, 'b' => 200 ), true, time() + 200 );
}
$checks = $calls = 0;
$wpdb = new Database();
$email = 'test@example.invalid';
$mode = 'active';
check( 'sent' === student( 'cart1', 'send' )['message'], 'mail' );
check( false === strpos( serialize( $store ), '"'.$otp.'"' ), 'OTP not stored' );
check( 'wait' === student( 'cart1', 'send' )['message'], 'throttle' );
check( empty( student( 'other', 'verify', $otp )['verified'] ), 'session isolation' );
$saved = $store;
for ( $n = 0; $n < 5; $n++ ) student( 'cart1', 'verify', 'bad' );
check( empty( student( 'cart1', 'verify', $otp )['verified'] ), 'attempt limit' );
$store = $saved;
$store[ 'oac_student_' . hash_hmac( 'sha256', 'cart1', 'fixture' ) ]['until'] = time() - 1;
check( empty( student( 'cart1', 'verify', $otp )['verified'] ) && ! $calls, 'expired and no CRM before verification' );
$store = $saved;
$out = student( 'cart1', 'verify', $otp );
check( array( 'a' => 'owned', 'b' => 'eligible' ) === $out['courses'] && 8 === $calls, 'mixed courses and both pagination methods' );
check( false === strpos( json_encode( $out ), $email ) && false === strpos( json_encode( $out ), 'contact' ), 'private response' );
foreach ( array( 'down', 'two', 'bad', 'conflict', 'missing', 'expired', 'unpaid', 'mismatch' ) as $mode ) {
	check( 'review' === GHL_API::eligibility( $email, array( 'a' ) )['a'], $mode );
}
$mode = 'new';
check( 'reserved' === student( 'cart1', 'reserve' )['message'], 'reserve new student' );
foreach ( array_keys( $store ) as $key ) if ( 0 === strpos( $key, 'oac_limit_' ) ) unset( $store[ $key ] );
student( 'cart2', 'send' );
student( 'cart2', 'verify', $otp );
check( 'busy' === student( 'cart2', 'reserve' )['message'], 'concurrent reservation' );
$changed = Verification::handle( 'cart1', array( 'op' => 'change_email' ), array( 'a' => 100 ), true, time() + 200 );
check( false === ( $changed['pending'] ?? true ) && 'email_changed' === $changed['message'], 'change email invalidates identity' );
$before = $calls;
check( ! empty( student( 'cart1', 'read' )['verified'] ) === false, 'changed email requires re-verification' );
check( $before === $calls, 'change email performs no CRM lookup');
echo "PASS: $checks targeted student checks\n";
