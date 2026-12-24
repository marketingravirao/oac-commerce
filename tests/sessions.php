<?php
// Standalone CLI tests for live sessions. Doubles replace WordPress.
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
const MINUTE_IN_SECONDS = 60;
const DAY_IN_SECONDS = 86400;
$checks = 0;
function verify( $condition, $label ) {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$checks;
}
if ( ! function_exists( 'OAC\Commerce\mb_strlen' ) && ! function_exists( 'mb_strlen' ) ) {
	function mb_strlen( $s ) { return strlen( utf8_decode( $s ) ); }
}
final class Rest {
	public const NS = 'oac-commerce/v1';
	public static function permission() { return true; }
}
class WP_Error_Double {
	public $code; public $message; public $data;
	public function __construct( $code, $message, $data ) { $this->code = $code; $this->message = $message; $this->data = $data; }
}
class_alias( WP_Error_Double::class, 'WP_Error' );
$posts = array(); // id => [type, status, meta]
function get_posts( $q ) {
	if ( 'course' === $q['post_type'] ) {
		return array( (object) array( 'ID' => 11, 'post_title' => 'Predictive Astrologer' ), (object) array( 'ID' => 12, 'post_title' => 'Guru of Astrology' ) );
	}
	$out = array();
	foreach ( $GLOBALS['posts'] as $id => $p ) {
		if ( $p['type'] === $q['post_type'] ) {
			$out[] = (object) array( 'ID' => $id );
		}
	}
	return $out;
}
function get_the_title( $post ) { return $post->post_title; }
function get_post_type( $id ) { return $GLOBALS['posts'][ $id ]['type'] ?? false; }
function get_post_status( $id ) { return $GLOBALS['posts'][ $id ]['status'] ?? false; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['posts'][ $id ]['meta'][ $key ] ?? ''; }
function nocache_headers() {}
final class Request {
	private $p; public function __construct( $p ) { $this->p = $p; }
	public function get_param( $k ) { return $this->p[ $k ] ?? null; }
}
require dirname( __DIR__ ) . '/includes/class-crypto.php';
require dirname( __DIR__ ) . '/includes/class-sessions.php';

$good = array(
	'title' => '  Monthly   questions and answers ', 'kind' => 'qa', 'audience' => 'everyone', 'course' => '0',
	'language' => 'English', 'host' => '', 'description' => "Bring your chart.\r\n\r\n\r\n\r\nAll welcome.",
	'date' => '2027-01-15', 'time' => '19:00', 'timezone' => 'Asia/Kolkata', 'duration' => 90,
	'zoom_url' => 'https://us02web.zoom.us/j/12345678901?pwd=abc', 'meeting_id' => '123 4567 8901', 'passcode' => 'jyotish',
	'link_mode' => 'before', 'status' => 'scheduled',
);
$r = Sessions::clean( $good );
verify( isset( $r['session'] ), 'valid session accepted' );
verify( 'Monthly questions and answers' === $r['session']['title'], 'title spaces tidied' );
verify( 'Dr. Ravi Rao' === $r['session']['host'], 'empty teacher becomes Dr. Ravi Rao' );
verify( "Bring your chart.\n\nAll welcome." === $r['session']['description'], 'description line breaks tidied' );
verify( 0 === $r['session']['course'], 'course 0 = all levels' );
// 19:00 IST = 13:30 UTC.
verify( gmmktime( 13, 30, 0, 1, 15, 2027 ) === $r['start'], 'start converted from Asia/Kolkata' );
verify( $r['start'] + 5400 === $r['end'], 'end = start + 90 minutes' );

$bad = static fn( $patch ) => Sessions::clean( $patch + $good )['errors'] ?? array();
verify( isset( $bad( array( 'title' => 'ab' ) )['title'] ), 'short title refused' );
verify( isset( $bad( array( 'kind' => 'party' ) )['kind'] ), 'unknown type refused' );
verify( isset( $bad( array( 'audience' => 'vip' ) )['audience'] ), 'unknown audience refused' );
verify( isset( $bad( array( 'language' => 'Klingon' ) )['language'] ), 'unknown language refused' );
verify( isset( $bad( array( 'course' => 99 ) )['course'] ), 'unknown course refused' );
verify( array() === $bad( array( 'course' => 12 ) ), 'real course accepted' );
verify( isset( $bad( array( 'date' => '2027-02-30' ) )['date'] ), 'impossible date refused' );
verify( isset( $bad( array( 'time' => '7pm' ) )['time'] ), 'bad time refused' );
verify( isset( $bad( array( 'time' => '24:00' ) )['time'] ), '24:00 refused' );
verify( isset( $bad( array( 'timezone' => 'Mars/Base' ) )['timezone'] ), 'unknown time zone refused' );
verify( isset( $bad( array( 'duration' => 10 ) )['duration'] ), 'too short refused' );
verify( isset( $bad( array( 'duration' => 600 ) )['duration'] ), 'too long refused' );
verify( isset( $bad( array( 'description' => str_repeat( 'a', 1501 ) ) )['description'] ), 'long description refused' );
verify( isset( $bad( array( 'zoom_url' => '' ) )['zoom_url'] ), 'published session needs a link' );
verify( array() === $bad( array( 'zoom_url' => '', 'link_mode' => 'private' ) ), 'private link may be empty' );
verify( array() === $bad( array( 'zoom_url' => '', 'status' => 'draft' ) ), 'draft may have no link' );
verify( array() === $bad( array( 'zoom_url' => '', 'status' => 'cancelled' ) ), 'cancelled may have no link' );
verify( isset( $bad( array( 'zoom_url' => 'http://zoom.us/j/1' ) )['zoom_url'] ), 'http link refused' );
verify( isset( $bad( array( 'zoom_url' => 'https://zoom.us.evil.com/j/1' ) )['zoom_url'] ), 'look-alike host refused' );
verify( isset( $bad( array( 'zoom_url' => 'https://evilzoom.us/j/1' ) )['zoom_url'] ), 'evilzoom.us refused' );
verify( isset( $bad( array( 'zoom_url' => 'https://user:pw@zoom.us/j/1' ) )['zoom_url'] ), 'credentials in link refused' );
verify( isset( $bad( array( 'zoom_url' => 'https://zoom.us/' ) )['zoom_url'] ), 'link without meeting refused' );
verify( isset( $bad( array( 'zoom_url' => 'javascript:alert(1)' ) )['zoom_url'] ), 'script link refused' );
verify( array() === $bad( array( 'zoom_url' => 'https://zoom.com/j/12345678901' ) ), 'zoom.com accepted' );
verify( array() === $bad( array( 'zoom_url' => 'https://acme.zoom.us/w/123?tk=x' ) ), 'company subdomain accepted' );
verify( isset( $bad( array( 'meeting_id' => 'abc' ) )['meeting_id'] ), 'bad meeting ID refused' );
verify( array() === $bad( array( 'meeting_id' => '' ) ), 'meeting ID optional' );
verify( isset( Sessions::clean( 'junk' )['errors'] ), 'non-array refused' );
verify( isset( $bad( array( 'title' => array( 'x' ) ) )['title'] ), 'array title refused' );
// A time skipped by the clock change: 02:30 on 28 March 2027 in London does not exist.
verify( isset( $bad( array( 'timezone' => 'Europe/London', 'date' => '2027-03-28', 'time' => '01:30' ) )['time'] ), 'skipped time refused' );
verify( array() === $bad( array( 'timezone' => 'Europe/London', 'date' => '2027-03-28', 'time' => '03:00' ) ), 'time after change accepted' );
$london = Sessions::clean( array( 'timezone' => 'Europe/London', 'date' => '2027-07-01', 'time' => '18:00' ) + $good );
verify( gmmktime( 17, 0, 0, 7, 1, 2027 ) === $london['start'], 'summer time in London' );

// When the Zoom link may be given out.
$s = $r['session'];
$start = 1000000; $end = $start + 3600;
verify( ! Sessions::link_open( $s, $start, $end, $start - 31 * 60 ), 'before: closed 31 min before' );
verify( Sessions::link_open( $s, $start, $end, $start - 30 * 60 ), 'before: open 30 min before' );
verify( Sessions::link_open( $s, $start, $end, $end ), 'open until the end' );
verify( ! Sessions::link_open( $s, $start, $end, $end + 1 ), 'closed after the end' );
verify( Sessions::link_open( array( 'link_mode' => 'always' ) + $s, $start, $end, 0 ), 'always: open any time before' );
verify( ! Sessions::link_open( array( 'link_mode' => 'private' ) + $s, $start, $end, $start ), 'private: never' );
verify( ! Sessions::link_open( array( 'status' => 'cancelled' ) + $s, $start, $end, $start ), 'cancelled: never' );
verify( ! Sessions::link_open( array( 'status' => 'draft' ) + $s, $start, $end, $start ), 'draft: never' );
verify( ! Sessions::link_open( array( 'zoom_url' => '' ) + $s, $start, $end, $start ), 'no link: never' );

// The public join route.
$now = time();
$posts[5] = array( 'type' => Sessions::POST_TYPE, 'status' => 'publish', 'meta' => array( '_oac_session' => $s, '_oac_session_start' => $now + 600, '_oac_session_end' => $now + 4200 ) );
$posts[6] = array( 'type' => Sessions::POST_TYPE, 'status' => 'publish', 'meta' => array( '_oac_session' => $s, '_oac_session_start' => $now + 7200, '_oac_session_end' => $now + 10800 ) );
$posts[7] = array( 'type' => Sessions::POST_TYPE, 'status' => 'publish', 'meta' => array( '_oac_session' => array( 'status' => 'draft' ) + $s, '_oac_session_start' => $now, '_oac_session_end' => $now + 60 ) );
$posts[8] = array( 'type' => 'post', 'status' => 'publish', 'meta' => array() );
$join = Sessions::rest_join( new Request( array( 'id' => '5' ) ) );
verify( is_array( $join ) && $s['zoom_url'] === $join['url'] && 'jyotish' === $join['passcode'], 'join gives the link 10 min before' );
$join = Sessions::rest_join( new Request( array( 'id' => '6' ) ) );
verify( $join instanceof \WP_Error && 403 === $join->data['status'] && $now + 7200 - 1800 === $join->data['opens'], 'join refused 2 h before, says when it opens' );
verify( 404 === Sessions::rest_join( new Request( array( 'id' => '7' ) ) )->data['status'], 'draft not found' );
verify( 404 === Sessions::rest_join( new Request( array( 'id' => '8' ) ) )->data['status'], 'other post types not found' );
verify( 404 === Sessions::rest_join( new Request( array( 'id' => '99' ) ) )->data['status'], 'missing not found' );

// The website calendar never carries Zoom details, and leaves drafts out.
$cal = Sessions::calendar();
verify( array( 5, 6 ) === array_column( $cal, 'id' ), 'calendar lists published sessions only' );
$flat = json_encode( $cal );
verify( false === strpos( $flat, 'zoom.us' ) && false === strpos( $flat, 'jyotish' ) && false === strpos( $flat, '4567' ), 'calendar has no link, passcode or meeting ID' );
verify( 'Questions and answers' === $cal[0]['kind'] && 'before' === $cal[0]['link'], 'calendar labels' );

echo "sessions: $checks checks passed\n";
