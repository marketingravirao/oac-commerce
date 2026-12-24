<?php
// Standalone CLI tests for the Zoom integration of Live Sessions. Doubles replace WordPress and Zoom.
// Needs OpenSSL: php -d extension=openssl tests/zoom.php
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
if ( ! extension_loaded( 'openssl' ) ) {
	fwrite( STDERR, "SKIP: tests/zoom.php needs the OpenSSL extension (php -d extension=openssl)\n" );
	exit( 0 );
}
define( 'ABSPATH', __DIR__ . '/' );
const MINUTE_IN_SECONDS = 60;
const HOUR_IN_SECONDS = 3600;
const DAY_IN_SECONDS = 86400;
define( 'OAC_ZOOM_ENCRYPTION_KEY', 'test-key-0123456789-abcdefghijklmnopqrstuvwxyz' );
$checks = 0;
function verify( $condition, $label ) {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$checks;
}

// ---------------------------------------------------------------- WordPress doubles
final class Rest {
	public const NS = 'oac-commerce/v1';
	public static function permission() { return true; }
}
final class Operations {
	public static function revision() { return 'rev'; }
	public static function diagnostics( $x ) { return array( 'environment' => 'test', 'version' => 'x' ); }
}
final class Catalogue {
	public static function read() { return array(); }
}
class WP_Error_Double {
	public $code; public $message; public $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
}
class_alias( WP_Error_Double::class, 'WP_Error' );
class WP_REST_Response_Double {
	public $data; public $status;
	public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; }
}
class_alias( WP_REST_Response_Double::class, 'WP_REST_Response' );
final class Request implements \ArrayAccess {
	private $body; private $headers; private $params;
	public function __construct( $params = array(), $body = '', $headers = array() ) { $this->params = $params; $this->body = $body; $this->headers = array_change_key_case( $headers ); }
	public function get_json_params() { return is_array( $this->params ) ? $this->params : null; }
	public function get_body() { return $this->body; }
	public function get_header( $name ) { return $this->headers[ strtolower( $name ) ] ?? null; }
	public function get_param( $k ) { return $this->params[ $k ] ?? null; }
	public function offsetExists( $k ): bool { return isset( $this->params[ $k ] ); }
	public function offsetGet( $k ): mixed { return $this->params[ $k ] ?? null; }
	public function offsetSet( $k, $v ): void { $this->params[ $k ] = $v; }
	public function offsetUnset( $k ): void { unset( $this->params[ $k ] ); }
}
final class Database {
	public $locked = false;
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_var( $q ) { return false !== strpos( $q, 'GET_LOCK' ) && $this->locked ? '0' : '1'; }
}
$wpdb = new Database();
$options = $transients = $posts = $cron = array();
$next_id = 100;
function is_wp_error( $x ) { return $x instanceof \WP_Error; }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); }
function wp_slash( $v ) { return $v; }
function add_filter( ...$a ) {}
function add_action( ...$a ) {}
function register_post_type( ...$a ) {}
function register_rest_route( ...$a ) {}
function rest_url( $p ) { return 'https://example.test/wp-json/' . $p; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function nocache_headers() {}
function wp_timezone_string() { return 'Asia/Kolkata'; }
function wp_next_scheduled( $hook ) { return $GLOBALS['cron'][ $hook ] ?? false; }
function wp_schedule_event( $t, $r, $hook ) { $GLOBALS['cron'][ $hook ] = $t; }
function wp_schedule_single_event( $t, $hook ) { $GLOBALS['cron'][ $hook ] = $t; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['cron'][ $hook ] ); }
function get_post_type( $id ) { return $GLOBALS['posts'][ $id ]['type'] ?? false; }
function get_post_status( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? 'publish' : false; }
function get_the_title( $p ) { $id = is_object( $p ) ? $p->ID : $p; return $GLOBALS['posts'][ $id ]['title'] ?? ( is_object( $p ) ? ( $p->post_title ?? '' ) : '' ); }
function get_post_meta( $id, $k, $s = true ) { return $GLOBALS['posts'][ $id ]['meta'][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['posts'][ $id ]['meta'][ $k ] = $v; }
function wp_insert_post( $p, $e = false ) { $id = ++$GLOBALS['next_id']; $GLOBALS['posts'][ $id ] = array( 'type' => $p['post_type'], 'title' => $p['post_title'], 'meta' => array() ); return $id; }
function wp_update_post( $p, $e = false ) { $GLOBALS['posts'][ $p['ID'] ]['title'] = $p['post_title']; return $p['ID']; }
function wp_delete_post( $id, $f ) { unset( $GLOBALS['posts'][ $id ] ); return true; }
function meta_match( $meta, $q ) {
	$have = $meta[ $q['key'] ] ?? null;
	$cmp = $q['compare'] ?? '=';
	if ( 'EXISTS' === $cmp ) { return null !== $have; }
	if ( null === $have ) { return false; }
	switch ( $cmp ) {
		case '=': return (string) $have === (string) $q['value'];
		case '<': return $have < $q['value'];
		case '>': return $have > $q['value'];
		case '>=': return $have >= $q['value'];
		case 'BETWEEN': return $have >= $q['value'][0] && $have <= $q['value'][1];
	}
	return false;
}
function get_posts( $q ) {
	if ( 'course' === $q['post_type'] ) {
		return array( (object) array( 'ID' => 11, 'post_title' => 'Predictive Astrologer' ) );
	}
	$out = array();
	foreach ( $GLOBALS['posts'] as $id => $p ) {
		if ( $p['type'] !== $q['post_type'] ) { continue; }
		$ok = true;
		foreach ( $q['meta_query'] ?? array() as $k => $clause ) {
			if ( 'relation' === $k ) { continue; }
			$ok = $ok && meta_match( $p['meta'], $clause );
		}
		if ( $ok ) { $out[] = $id; }
	}
	usort( $out, static fn( $a, $b ) => ( $GLOBALS['posts'][ $a ]['meta']['_oac_session_start'] ?? 0 ) <=> ( $GLOBALS['posts'][ $b ]['meta']['_oac_session_start'] ?? 0 ) );
	return 'ids' === ( $q['fields'] ?? '' ) ? $out : array_map( static fn( $id ) => (object) array( 'ID' => $id ), $out );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

// ---------------------------------------------------------------- Scripted Zoom
$zoom_users = array( array( 'id' => 'U1', 'email' => 'host@example.test' ) );
$zoom_lists = array(); // user id => meetings listed
$zoom_meetings = array(); // id => full meeting
$zoom_calls = array();
$zoom_fail = array(); // url substring => [code, body]
$token_count = 0;
$token_valid = 'tok-1';
function zoom_http( $method, $url, $args ) {
	global $zoom_calls, $zoom_users, $zoom_lists, $zoom_meetings, $zoom_fail, $token_count, $token_valid;
	$zoom_calls[] = array( $method, $url, $args );
	foreach ( $zoom_fail as $part => $answer ) {
		if ( false !== strpos( $url, $part ) ) {
			return array( 'code' => $answer[0], 'body' => $answer[1] );
		}
	}
	if ( 'POST' === $method ) {
		$auth = $args['headers']['Authorization'];
		if ( 'Basic ' . base64_encode( 'client-id-123:client-secret-abcdef123456' ) !== $auth || 'account_credentials' !== $args['body']['grant_type'] || 'ACCOUNT_id_42' !== $args['body']['account_id'] ) {
			return array( 'code' => 400, 'body' => '{"reason":"Invalid client_id or client_secret","error":"invalid_client"}' );
		}
		++$token_count;
		$token_valid = 'tok-' . $token_count;
		return array( 'code' => 200, 'body' => json_encode( array( 'access_token' => $token_valid, 'token_type' => 'bearer', 'expires_in' => 3599 ) ) );
	}
	if ( 'Bearer ' . $token_valid !== $args['headers']['Authorization'] ) {
		return array( 'code' => 401, 'body' => '{"code":124,"message":"Invalid access token."}' );
	}
	$path = parse_url( $url, PHP_URL_PATH );
	if ( '/v2/users' === $path ) {
		return array( 'code' => 200, 'body' => json_encode( array( 'users' => $zoom_users, 'total_records' => count( $zoom_users ), 'next_page_token' => '' ) ) );
	}
	if ( preg_match( '~^/v2/users/([^/]+)/meetings$~', $path, $m ) ) {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$all = array_values( $zoom_lists[ urldecode( $m[1] ) ] ?? array() );
		// Two pages, to prove next_page_token is followed.
		$page = isset( $query['next_page_token'] ) ? 1 : 0;
		$items = array_slice( $all, $page, 1 + ( $page ? 999 : 0 ) );
		if ( 0 === $page ) {
			$items = array_slice( $all, 0, 1 );
		} else {
			$items = array_slice( $all, 1 );
		}
		return array( 'code' => 200, 'body' => json_encode( array( 'meetings' => $items, 'next_page_token' => 0 === $page && count( $all ) > 1 ? 'NEXT' : '' ) ) );
	}
	if ( preg_match( '~^/v2/meetings/(\d+)$~', $path, $m ) ) {
		if ( ! isset( $zoom_meetings[ $m[1] ] ) ) {
			return array( 'code' => 404, 'body' => '{"code":3001,"message":"Meeting does not exist: ' . $m[1] . '."}' );
		}
		return array( 'code' => 200, 'body' => json_encode( $zoom_meetings[ $m[1] ] ) );
	}
	return array( 'code' => 404, 'body' => '{}' );
}
function api_calls( $part ) {
	return count( array_filter( $GLOBALS['zoom_calls'], static fn( $c ) => false !== strpos( $c[1], $part ) ) );
}

require dirname( __DIR__ ) . '/includes/class-crypto.php';
require dirname( __DIR__ ) . '/includes/class-sessions.php';
require dirname( __DIR__ ) . '/includes/class-zoom.php';
Zoom::$http = 'OAC\Commerce\zoom_http';

// ---------------------------------------------------------------- Encryption
verify( Crypto::ready(), 'key ready' );
$sealed = Crypto::encrypt( 'secret value' );
verify( Crypto::is_encrypted( $sealed ) && false === strpos( $sealed, 'secret' ), 'encrypted text hides the value' );
verify( 'secret value' === Crypto::decrypt( $sealed ), 'decrypts' );
verify( Crypto::encrypt( 'x' ) !== Crypto::encrypt( 'x' ), 'random IV each time' );
$raw = base64_decode( substr( $sealed, 10 ) );
$raw[30] = chr( ord( $raw[30] ) ^ 1 );
verify( null === Crypto::decrypt( 'oacenc:v1:' . base64_encode( $raw ) ), 'tampered value refused' );
verify( null === Crypto::decrypt( 'plain' ), 'plain value is not decrypted' );

// ---------------------------------------------------------------- Settings: validation, encryption, masking
verify( ! Zoom::configured(), 'not configured at first' );
$r = Zoom::rest_settings_put( new Request( array( 'account_id' => 'has spaces in it' ) ) );
verify( $r instanceof \WP_Error && 400 === $r->data['status'], 'bad account ID refused' );
$creds = array( 'account_id' => ' ACCOUNT_id_42 ', 'client_id' => 'client-id-123', 'client_secret' => 'client-secret-abcdef123456', 'webhook_secret' => 'whsec_ABCDEFGHijklmnop', 'auto_sync' => true );
verify( array( 'result' => 'saved' ) === Zoom::rest_settings_put( new Request( $creds ) ), 'credentials saved' );
$stored = json_encode( $options['oac_zoom_settings'] );
foreach ( array( 'ACCOUNT_id_42', 'client-id-123', 'client-secret-abcdef123456', 'whsec_ABCDEFGHijklmnop' ) as $plain ) {
	verify( false === strpos( $stored, $plain ), 'stored encrypted: ' . $plain );
}
verify( Zoom::configured(), 'configured after saving' );
verify( isset( $cron[ Zoom::RECONCILE_HOOK ] ), '15-minute check scheduled' );
$view = json_encode( Zoom::rest_settings_get() );
foreach ( array( 'ACCOUNT_id_42', 'client-id-123', 'client-secret-abcdef123456', 'whsec_ABCDEFGHijklmnop' ) as $plain ) {
	verify( false === strpos( $view, $plain ), 'settings response never shows ' . $plain );
}
$got = Zoom::rest_settings_get();
verify( $got['fields']['client_secret']['saved'] && '' === $got['fields']['client_secret']['hint'] && 'd_42' === $got['fields']['account_id']['hint'], 'masked hints only for IDs' );
verify( array( 'result' => 'saved' ) === Zoom::rest_settings_put( new Request( array( 'client_secret' => '', 'auto_sync' => true ) ) ), 'empty secret keeps the saved one' );
verify( Zoom::configured(), 'still configured' );

// ---------------------------------------------------------------- Authentication / test connection
$zoom_fail = array( 'oauth/token' => array( 400, '{"reason":"Invalid client_id or client_secret","error":"invalid_client"}' ) );
$t = Zoom::rest_test();
verify( $t instanceof \WP_Error && false !== strpos( $t->message, 'refused' ) && false !== strpos( $t->message, 'Invalid client_id' ), 'bad credentials reported with Zoom’s reason' );
verify( false === strpos( json_encode( $t ), 'client-secret' ), 'error has no secret' );
$zoom_fail = array();
$t = Zoom::rest_test();
verify( is_array( $t ) && 'ok' === $t['result'], 'test connection works: ' . json_encode( $t ) );
$last = $zoom_calls[ count( $zoom_calls ) - 1 ];
verify( false !== strpos( $last[1], '/users/U1/meetings' ), 'test reads meetings (proves meeting scope)' );
verify( isset( $transients['oac_zoom_token'] ) && false === strpos( json_encode( $transients ), 'tok-' ), 'token cached encrypted' );
$before = $token_count;
Zoom::rest_test();
verify( $token_count === $before + 1, 'test always gets a fresh token' );
// Expired/revoked token: one retry with a new token.
$token_valid = 'rotated';
$zoom_meetings['11111111111'] = array( 'id' => 11111111111, 'type' => 2, 'topic' => 'Probe', 'start_time' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ), 'duration' => 60, 'timezone' => 'Asia/Kolkata', 'join_url' => 'https://us02web.zoom.us/j/11111111111?pwd=p', 'password' => 'p' );
$probe = Zoom::sync_meeting( '11111111111' );
verify( 1 === ( $probe['created'] ?? 0 ), 'a 401 gets a new token and the request is repeated' );
unset( $zoom_meetings['11111111111'] );
foreach ( array_keys( $posts ) as $id ) { unset( $posts[ $id ] ); }

// ---------------------------------------------------------------- Initial import
$day = static fn( $d, $h = 13, $m = 30 ) => gmdate( 'Y-m-d\TH:i:s\Z', gmmktime( $h, $m, 0, (int) gmdate( 'n' ), (int) gmdate( 'j' ) + $d, (int) gmdate( 'Y' ) ) );
$zoom_meetings = array(
	'12345678901' => array( 'id' => 12345678901, 'uuid' => 'u1', 'host_id' => 'U1', 'type' => 2, 'topic' => 'Monthly questions and answers', 'start_time' => $day( 10 ), 'duration' => 90, 'timezone' => 'Asia/Kolkata', 'join_url' => 'https://us02web.zoom.us/j/12345678901?pwd=abc', 'password' => 'jyotish' ),
	'98765432100' => array( 'id' => 98765432100, 'uuid' => 'u2', 'host_id' => 'U1', 'type' => 8, 'topic' => 'Weekly class', 'timezone' => 'Europe/London', 'duration' => 60, 'join_url' => 'https://us02web.zoom.us/j/98765432100', 'password' => '',
		'recurrence' => array( 'type' => 2, 'repeat_interval' => 1 ),
		'occurrences' => array(
			array( 'occurrence_id' => '1001', 'start_time' => $day( 3, 18, 0 ), 'duration' => 60, 'status' => 'available' ),
			array( 'occurrence_id' => '1002', 'start_time' => $day( 10, 18, 0 ), 'duration' => 60, 'status' => 'available' ),
			array( 'occurrence_id' => '1003', 'start_time' => $day( 17, 18, 0 ), 'duration' => 60, 'status' => 'available' ),
		) ),
	'55555555555' => array( 'id' => 55555555555, 'host_id' => 'U1', 'type' => 3, 'topic' => 'No fixed time', 'join_url' => 'https://zoom.us/j/55555555555' ),
);
$zoom_lists = array( 'U1' => array(
	array( 'id' => 12345678901, 'type' => 2 ),
	array( 'id' => 98765432100, 'type' => 8 ),
	array( 'id' => 55555555555, 'type' => 3 ),
) );
$s = Zoom::sync_all( 'initial' );
verify( $s['ok'] && 4 === $s['counts']['created'] && 1 === $s['counts']['skipped'], 'initial import: 1 meeting + 3 occurrences, 1 skipped: ' . json_encode( $s['counts'] ) );
verify( 1 === api_calls( 'next_page_token=NEXT' ), 'second page of meetings fetched' );
verify( 4 === count( $posts ), 'four sessions' );
$by_key = static function ( $key ) {
	foreach ( $GLOBALS['posts'] as $id => $p ) {
		if ( ( $p['meta']['_oac_zoom_key'] ?? '' ) === $key ) { return $id; }
	}
	return 0;
};
$single = $by_key( '12345678901' );
$one = Sessions::read( $single );
verify( 'scheduled' === $one['status'], 'imported as published' );
verify( 'Monthly questions and answers' === $one['title'] && '19:00' === $one['time'] && 'Asia/Kolkata' === $one['timezone'] && 90 === $one['duration'], 'Zoom values mapped (13:30Z = 19:00 IST)' );
verify( '123 4567 8901' === $one['meeting_id'] && 'jyotish' === $one['passcode'], 'meeting ID formatted, passcode kept' );
verify( false === strpos( json_encode( $posts[ $single ]['meta'] ), 'jyotish' ) && false === strpos( json_encode( $posts[ $single ]['meta'] ), 'pwd=abc' ), 'joining details encrypted in the database' );
$occ = $by_key( '98765432100:1002' );
verify( $occ && '18:00' === Sessions::read( $occ )['time'] && 'Europe/London' === Sessions::read( $occ )['timezone'], 'occurrence in the meeting’s time zone' );
$z = Sessions::zoom( $occ );
verify( 'Weekly' === $z['recurrence'] && '98765432100' === $z['series'] && '1002' === $z['occurrence_id'], 'series facts kept' );
$cal = Sessions::calendar();
verify( 4 === count( $cal ) && ! str_contains( json_encode( $cal ), 'zoom.us' ) && ! str_contains( json_encode( $cal ), 'jyotish' ), 'imported sessions on the website, joining details still hidden' );

// ---------------------------------------------------------------- Idempotency
$before = json_encode( $posts );
$s = Zoom::sync_all( 'manual' );
verify( 0 === $s['counts']['created'] && 4 === $s['counts']['unchanged'] && 4 === count( $posts ), 'repeat sync: no duplicates, nothing changed' );
$strip = static fn( $j ) => preg_replace( '/"synced_at":\d+|oacenc:v1:[A-Za-z0-9+\\\\\/=]+/', '', $j );
verify( $strip( $before ) === $strip( json_encode( $posts ) ), 'repeat sync writes nothing new' );
// A duplicate row (e.g. two webhooks at once) is cleaned up.
$posts[999] = $posts[ $single ];
Zoom::sync_meeting( '12345678901' );
verify( 1 === count( array_filter( $posts, static fn( $p ) => ( $p['meta']['_oac_zoom_key'] ?? '' ) === '12345678901' ) ), 'second copy for one meeting removed' );

// ---------------------------------------------------------------- Publishing a series (WordPress details once per series)
$edit = Sessions::read( $occ );
$edit['description'] = 'Weekly class on the nakshatras.';
$edit['status'] = 'scheduled';
$edit['course'] = 11;
$r = Sessions::rest_update( new Request( array( 'id' => $occ, 'session' => $edit, 'overrides' => array(), 'scope' => 'series' ) ) );
verify( is_array( $r ) && 2 === $r['series'], 'series details copied to the 2 other occurrences: ' . json_encode( $r ) );
foreach ( array( '1001', '1003' ) as $o ) {
	$other = Sessions::read( $by_key( '98765432100:' . $o ) );
	verify( 'scheduled' === $other['status'] && 'Weekly class on the nakshatras.' === $other['description'] && 11 === $other['course'], 'occurrence ' . $o . ' published with the series' );
}
// Admin input for Zoom fields is ignored unless overridden.
$edit = Sessions::read( $single );
$edit['title'] = 'Typed by admin';
$edit['status'] = 'scheduled';
Sessions::rest_update( new Request( array( 'id' => $single, 'session' => $edit, 'overrides' => array() ) ) );
verify( 'Monthly questions and answers' === Sessions::read( $single )['title'], 'Zoom field not overridden keeps Zoom value' );
verify( 4 === count( Sessions::calendar() ), 'published sessions now on the website' );

// ---------------------------------------------------------------- Overrides and conflicts
$edit = Sessions::read( $single );
$edit['title'] = 'Questions and answers with Dr. Ravi Rao';
Sessions::rest_update( new Request( array( 'id' => $single, 'session' => $edit, 'overrides' => array( 'title' ) ) ) );
verify( 'Questions and answers with Dr. Ravi Rao' === Sessions::read( $single )['title'] && array( 'title' ) === Sessions::zoom( $single )['overrides'], 'override saved' );
// Zoom changes the overridden title and the (not overridden) duration.
$zoom_meetings['12345678901']['topic'] = 'Monthly Q&A (new name)';
$zoom_meetings['12345678901']['duration'] = 120;
$r = Zoom::sync_meeting( '12345678901' );
$s1 = Sessions::read( $single );
$z1 = Sessions::zoom( $single );
verify( 1 === $r['conflicts'] && 'Questions and answers with Dr. Ravi Rao' === $s1['title'] && 120 === $s1['duration'], 'override kept, other field updated, conflict found' );
verify( 'Monthly Q&A (new name)' === $z1['conflicts']['title']['zoom'] && 'Questions and answers with Dr. Ravi Rao' === $z1['conflicts']['title']['wp'], 'conflict holds both values' );
$again = Zoom::sync_meeting( '12345678901' );
verify( 0 === $again['conflicts'] && isset( Sessions::zoom( $single )['conflicts']['title'] ), 'same conflict not counted twice, still open' );
// Keep WordPress value.
verify( array( 'result' => 'kept' ) === Sessions::rest_resolve( new Request( array( 'id' => $single, 'field' => 'title', 'choice' => 'keep' ) ) ), 'keep' );
verify( ! isset( Sessions::zoom( $single )['conflicts']['title'] ) && 'Questions and answers with Dr. Ravi Rao' === Sessions::read( $single )['title'], 'conflict closed, WordPress value stays' );
Zoom::sync_meeting( '12345678901' );
verify( ! isset( Sessions::zoom( $single )['conflicts']['title'] ), 'no new conflict while Zoom stays the same' );
// Zoom changes again → new conflict → accept Zoom.
$zoom_meetings['12345678901']['topic'] = 'Monthly Q&A, January';
Zoom::sync_meeting( '12345678901' );
verify( 'Monthly Q&A, January' === Sessions::zoom( $single )['conflicts']['title']['zoom'], 'new Zoom change → new conflict' );
Sessions::rest_resolve( new Request( array( 'id' => $single, 'field' => 'title', 'choice' => 'zoom' ) ) );
verify( 'Monthly Q&A, January' === Sessions::read( $single )['title'] && array() === Sessions::zoom( $single )['overrides'] && 'Monthly Q&A, January' === $posts[ $single ]['title'], 'accept Zoom: value taken, override removed' );
// Override on the time, then remove the override (restore automatic sync).
$edit = Sessions::read( $single );
$edit['time'] = '20:00';
Sessions::rest_update( new Request( array( 'id' => $single, 'session' => $edit, 'overrides' => array( 'time' ), 'confirm' => true ) ) );
$start20 = (int) $posts[ $single ]['meta']['_oac_session_start'];
verify( '20:00' === Sessions::read( $single )['time'], 'time overridden' );
Sessions::rest_resolve( new Request( array( 'id' => $single, 'field' => 'time', 'choice' => 'restore' ) ) );
verify( '19:00' === Sessions::read( $single )['time'] && $start20 - 3600 === (int) $posts[ $single ]['meta']['_oac_session_start'], 'override removed: Zoom time and start time restored' );
$bad = Sessions::rest_resolve( new Request( array( 'id' => $single, 'field' => 'status', 'choice' => 'zoom' ) ) );
verify( $bad instanceof \WP_Error, 'WordPress-only fields cannot be resolved from Zoom' );
// Zoom comes to agree with the override → conflict disappears by itself.
$edit = Sessions::read( $single );
$edit['title'] = 'Agreed title';
Sessions::rest_update( new Request( array( 'id' => $single, 'session' => $edit, 'overrides' => array( 'title' ) ) ) );
$zoom_meetings['12345678901']['topic'] = 'Something else';
Zoom::sync_meeting( '12345678901' );
$zoom_meetings['12345678901']['topic'] = 'Agreed title';
Zoom::sync_meeting( '12345678901' );
verify( ! isset( Sessions::zoom( $single )['conflicts']['title'] ), 'conflict closes when Zoom matches the WordPress value' );

// ---------------------------------------------------------------- Overlap / duplicate warnings
$manual = array( 'title' => 'Hand-made clash', 'kind' => 'qa', 'audience' => 'everyone', 'course' => 0, 'language' => 'English', 'host' => '', 'description' => '',
	'date' => Sessions::read( $single )['date'], 'time' => '19:30', 'timezone' => 'Asia/Kolkata', 'duration' => 60, 'zoom_url' => '', 'meeting_id' => '', 'passcode' => '', 'link_mode' => 'private', 'status' => 'scheduled' );
$r = Sessions::rest_create( new Request( array( 'session' => $manual ) ) );
verify( $r instanceof \WP_Error && 409 === $r->data['status'] && 'Agreed title' === $r->data['overlaps'][0]['title'], 'overlap needs confirmation' );
$r = Sessions::rest_create( new Request( array( 'session' => $manual, 'confirm' => true ) ) );
verify( is_array( $r ) && $r['id'], 'saved after confirming' );
$manual_id = $r['id'];
$manual['status'] = 'draft';
verify( is_array( Sessions::rest_update( new Request( array( 'id' => $manual_id, 'session' => $manual ) ) ) ), 'drafts never blocked' );
// A hand-entered session for a meeting that later arrives from Zoom is flagged.
$hand = array( 'title' => 'Typed in by hand', 'date' => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ), 'time' => '10:00', 'meeting_id' => '444 4444 4444', 'zoom_url' => 'https://zoom.us/j/44444444444', 'status' => 'draft', 'link_mode' => 'before' ) + $manual;
$hand_id = Sessions::rest_create( new Request( array( 'session' => $hand ) ) )['id'];
$zoom_meetings['44444444444'] = array( 'id' => 44444444444, 'host_id' => 'U1', 'type' => 2, 'topic' => 'Also this one', 'start_time' => gmdate( 'Y-m-d\T04:30:00\Z', time() + 30 * DAY_IN_SECONDS ), 'duration' => 60, 'timezone' => 'Asia/Kolkata', 'join_url' => 'https://zoom.us/j/44444444444', 'password' => '' );
Zoom::sync_meeting( '44444444444' );
verify( $hand_id === ( Sessions::zoom( $by_key( '44444444444' ) )['duplicate']['id'] ?? 0 ), 'possible duplicate flagged' );

// ---------------------------------------------------------------- Webhooks
$secret = 'whsec_ABCDEFGHijklmnop';
$hook = static function ( array $event, $secret_used = null, $ts = null, $sig = null ) use ( $secret ) {
	$body = json_encode( $event );
	$ts = $ts ?? (string) time();
	$sig = $sig ?? 'v0=' . hash_hmac( 'sha256', 'v0:' . $ts . ':' . $body, $secret_used ?? $secret );
	return Zoom::rest_webhook( new Request( array(), $body, array( 'x-zm-request-timestamp' => $ts, 'x-zm-signature' => $sig ) ) );
};
// URL validation
$v = $hook( array( 'event' => 'endpoint.url_validation', 'payload' => array( 'plainToken' => 'qgg8vlvZRS6UYooatFL8Aw' ), 'event_ts' => 1 ) );
verify( 200 === $v->status && hash_hmac( 'sha256', 'qgg8vlvZRS6UYooatFL8Aw', $secret ) === $v->data['encryptedToken'], 'URL validation answered' );
$v = Zoom::rest_webhook( new Request( array(), json_encode( array( 'event' => 'endpoint.url_validation', 'payload' => array( 'plainToken' => 'v0:1700000000:{"event":"meeting.deleted"}' ) ) ), array() ) );
verify( 400 === $v->status, 'validation cannot be used to sign arbitrary text' );
// Signature checks
$ev = static fn( $event, $object, $extra = array() ) => array( 'event' => $event, 'event_ts' => time() * 1000, 'payload' => $extra + array( 'account_id' => 'ACCOUNT_id_42', 'object' => $object ) );
verify( 401 === $hook( $ev( 'meeting.updated', array( 'id' => 12345678901 ) ), 'wrong-secret' )->status, 'wrong signature refused' );
verify( 401 === $hook( $ev( 'meeting.updated', array( 'id' => 12345678901 ) ), null, (string) ( time() - 600 ) )->status, 'old timestamp refused (replay window)' );
verify( 401 === Zoom::rest_webhook( new Request( array(), json_encode( $ev( 'meeting.updated', array( 'id' => 1 ) ) ), array() ) )->status, 'unsigned refused' );
// Update arrives → queued, pending, then fetched.
$zoom_meetings['12345678901']['start_time'] = $day( 11 );
$ts = (string) time();
$body = json_encode( $ev( 'meeting.updated', array( 'id' => 12345678901 ) ) );
$sig = 'v0=' . hash_hmac( 'sha256', 'v0:' . $ts . ':' . $body, $secret );
$first = Zoom::rest_webhook( new Request( array(), $body, array( 'x-zm-request-timestamp' => $ts, 'x-zm-signature' => $sig ) ) );
verify( 200 === $first->status && 'pending' === Sessions::zoom( $single )['state'], 'update accepted, session pending' );
$replay = Zoom::rest_webhook( new Request( array(), $body, array( 'x-zm-request-timestamp' => $ts, 'x-zm-signature' => $sig ) ) );
verify( 200 === $replay->status && ! empty( $replay->data['duplicate'] ), 'exact replay ignored' );
// Zoom's retry: same body, new timestamp and signature.
$ts2 = (string) ( time() + 5 );
$retry = Zoom::rest_webhook( new Request( array(), $body, array( 'x-zm-request-timestamp' => $ts2, 'x-zm-signature' => 'v0=' . hash_hmac( 'sha256', 'v0:' . $ts2 . ':' . $body, $secret ) ) ) );
verify( 200 === $retry->status && ! empty( $retry->data['duplicate'] ), 'Zoom retry of the same event ignored' );
verify( isset( $options['oac_zoom_queue']['12345678901'] ) && isset( $cron[ Zoom::MEETING_HOOK ] ), 'queued for fetching' );
Zoom::process_queue();
verify( 'synced' === Sessions::zoom( $single )['state'] && empty( $options['oac_zoom_queue'] ), 'queue processed, synced' );
verify( gmdate( 'Y-m-d', time() + 11 * DAY_IN_SECONDS ) === Sessions::read( $single )['date'], 'new date from Zoom' );
// A late, older event: logged, and the meeting is simply read again (current state wins).
$older = $ev( 'meeting.updated', array( 'id' => 12345678901 ) );
$older['event_ts'] = ( time() - 3600 ) * 1000;
$late = $hook( $older );
Zoom::process_queue();
verify( 200 === $late->status && gmdate( 'Y-m-d', time() + 11 * DAY_IN_SECONDS ) === Sessions::read( $single )['date'], 'late event cannot bring back old data' );
verify( false !== strpos( $options['oac_zoom_log'][1]['message'] . $options['oac_zoom_log'][0]['message'], 'arrived after a newer one' ), 'late event logged' );
// Other accounts' events are ignored.
$foreign = $hook( $ev( 'meeting.deleted', array( 'id' => 12345678901 ), array( 'account_id' => 'OTHER' ) ) );
verify( 'account' === ( $foreign->data['ignored'] ?? '' ) && 'scheduled' === Sessions::read( $single )['status'], 'other account ignored' );
// Deleting one occurrence
$hook( $ev( 'meeting.deleted', array( 'id' => 98765432100, 'occurrences' => array( array( 'occurrence_id' => '1003', 'start_time' => $day( 17 ) ) ) ), array( 'operation' => 'single' ) ) );
$o3 = $by_key( '98765432100:1003' );
verify( 'cancelled' === Sessions::read( $o3 )['status'] && 'deleted' === Sessions::zoom( $o3 )['state'] && isset( $posts[ $o3 ] ), 'deleted occurrence cancelled, record kept' );
verify( 'scheduled' === Sessions::read( $by_key( '98765432100:1002' ) )['status'], 'other occurrences untouched' );
// The 15-minute check agrees (occurrence now absent from Zoom's list).
$zoom_meetings['98765432100']['occurrences'] = array_slice( $zoom_meetings['98765432100']['occurrences'], 0, 2 );
Zoom::sync_meeting( '98765432100' );
verify( 'cancelled' === Sessions::read( $o3 )['status'], 'still cancelled after a sync' );
// A new occurrence takes the series details.
$zoom_meetings['98765432100']['occurrences'][] = array( 'occurrence_id' => '1004', 'start_time' => $day( 24, 18, 0 ), 'duration' => 60, 'status' => 'available' );
Zoom::sync_meeting( '98765432100' );
$o4 = Sessions::read( $by_key( '98765432100:1004' ) );
verify( 'scheduled' === $o4['status'] && 'Weekly class on the nakshatras.' === $o4['description'], 'new occurrence uses the series details' );
// One occurrence changed on its own is not overwritten by later series edits.
$o2 = $by_key( '98765432100:1002' );
$e = Sessions::read( $o2 );
$e['description'] = 'Special guest this week.';
Sessions::rest_update( new Request( array( 'id' => $o2, 'session' => $e, 'scope' => 'single', 'confirm' => true ) ) );
$e = Sessions::read( $by_key( '98765432100:1001' ) );
$e['language'] = 'Hindi';
Sessions::rest_update( new Request( array( 'id' => $by_key( '98765432100:1001' ), 'session' => $e, 'scope' => 'series', 'confirm' => true ) ) );
verify( 'English' === Sessions::read( $o2 )['language'] && 'Special guest this week.' === Sessions::read( $o2 )['description'] && 'Hindi' === $o4 = Sessions::read( $by_key( '98765432100:1004' ) )['language'], 'single-occurrence changes survive series edits' );
// Whole meeting deleted
$hook( $ev( 'meeting.deleted', array( 'id' => 12345678901 ) ) );
verify( 'cancelled' === Sessions::read( $single )['status'] && 'deleted' === Sessions::zoom( $single )['state'] && isset( $posts[ $single ] ), 'meeting deleted in Zoom → cancelled, kept' );
$cal = array_column( Sessions::calendar(), 'cancelled', 'id' );
verify( true === $cal[ $single ], 'shown as cancelled on the website' );

// ---------------------------------------------------------------- Missed webhook: the check finds deletions
unset( $zoom_meetings['44444444444'] );
$z44 = $by_key( '44444444444' );
$e = Sessions::read( $z44 );
$e['status'] = 'scheduled';
Sessions::rest_update( new Request( array( 'id' => $z44, 'session' => $e, 'confirm' => true ) ) );
$zoom_lists['U1'] = array( array( 'id' => 98765432100, 'type' => 8 ) );
unset( $zoom_meetings['12345678901'] );
$s = Zoom::sync_all( 'scheduled' );
verify( 'cancelled' === Sessions::read( $z44 )['status'], 'meeting gone from Zoom found by the check → cancelled' );

// ---------------------------------------------------------------- Failed synchronisation and recovery
$zoom_fail = array( '/meetings/98765432100' => array( 500, '{"code":500,"message":"Temporary problem"}' ) );
$s = Zoom::sync_all( 'scheduled' );
verify( ! $s['ok'] && 1 === $s['counts']['failed'] && 'failed' === Sessions::zoom( $o2 )['state'], 'failure recorded on the sessions' );
verify( false !== strpos( Sessions::zoom( $o2 )['error'], 'Temporary problem' ), 'Zoom’s reason kept' );
verify( 'scheduled' === Sessions::read( $o2 )['status'], 'failure never cancels a session' );
$zoom_fail = array( '/users/U1/meetings' => array( 500, '{}' ) );
$s = Zoom::sync_all( 'scheduled' );
verify( 'scheduled' === Sessions::read( $o2 )['status'], 'host list unreadable → nothing cancelled' );
$zoom_fail = array();
$s = Zoom::sync_all( 'scheduled' );
verify( $s['ok'] && 'synced' === Sessions::zoom( $o2 )['state'], 'next run recovers' );
$zoom_fail = array( '/meetings/98765432100' => array( 429, '{"code":429,"message":"Too many"}' ) );
$ts = (string) time();
$body = json_encode( $ev( 'meeting.updated', array( 'id' => 98765432100 ) ) + array( 'n' => 2 ) );
Zoom::rest_webhook( new Request( array(), $body, array( 'x-zm-request-timestamp' => $ts, 'x-zm-signature' => 'v0=' . hash_hmac( 'sha256', 'v0:' . $ts . ':' . $body, $secret ) ) ) );
Zoom::process_queue();
verify( isset( $options['oac_zoom_queue']['98765432100'] ), 'rate-limited webhook fetch stays queued' );
$zoom_fail = array();
Zoom::process_queue();
verify( empty( $options['oac_zoom_queue'] ), 'retried and cleared' );
$wpdb->locked = true;
$busy = Zoom::sync_all( 'manual' );
verify( ! $busy['ok'] && 'busy' === $busy['code'], 'only one synchronisation at a time' );
$wpdb->locked = false;

// ---------------------------------------------------------------- Link visibility unchanged
$pub = $by_key( '98765432100:1004' );
$j = Sessions::rest_join( new Request( array( 'id' => (string) $pub ) ) );
verify( $j instanceof \WP_Error && 403 === $j->data['status'], 'Zoom link hidden days before' );
$posts[ $pub ]['meta']['_oac_session_start'] = time() + 600;
$posts[ $pub ]['meta']['_oac_session_end'] = time() + 4200;
$j = Sessions::rest_join( new Request( array( 'id' => (string) $pub ) ) );
verify( is_array( $j ) && 'https://us02web.zoom.us/j/98765432100' === $j['url'], 'shown 10 minutes before, decrypted' );
verify( false === strpos( json_encode( Sessions::calendar() ), 'zoom.us' ), 'calendar never carries the link' );

// ---------------------------------------------------------------- Secrets never leak
$everything = json_encode( array( $options, Zoom::rest_settings_get(), Sessions::calendar() ) );
foreach ( array( 'client-secret-abcdef123456', 'whsec_ABCDEFGHijklmnop', 'ACCOUNT_id_42', 'client-id-123' ) as $plain ) {
	verify( false === strpos( $everything, $plain ), 'no plain secret in options, logs or responses: ' . $plain );
}
foreach ( $options['oac_zoom_log'] as $entry ) {
	verify( false === strpos( $entry['message'], 'tok-' ), 'no token in log' );
}
// Admin list rows show sync facts.
$list = Sessions::rest_list();
$row = current( array_filter( $list['rows'], static fn( $r ) => $r['id'] === $o3 ) );
verify( 'deleted' === $row['zoom']['state'] && 'Weekly' === $row['zoom']['recurrence'], 'admin rows carry sync state' );
// Removing credentials stops the schedule.
Zoom::rest_settings_put( new Request( array( 'clear' => true ) ) );
verify( ! Zoom::configured() && ! isset( $cron[ Zoom::RECONCILE_HOOK ] ), 'clearing credentials stops the check' );

echo "zoom: $checks checks passed\n";
