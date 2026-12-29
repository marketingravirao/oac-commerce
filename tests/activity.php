<?php
// Student activity log: what is recorded, and what administrators see.
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );

class Config {
	public static function ids() { return array( 'location_id' => 'loc123' ); }
}
class Account {
	public static function customer( $user ) { return true; }
}
class Wpdb {
	public $prefix = 'wp_';
	public $rows = array();
	public $queries = array();
	public function insert( $table, $row, $formats ) { $this->rows[] = $row + array( 'table' => $table ); return 1; }
	public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
	public function prepare( $sql, $args ) { $this->queries[] = array( $sql, $args ); return $sql; }
	public function get_var( $sql ) { return '3'; }
	public $deleted = array();
	public function query( $sql ) { $this->deleted[] = array( $sql, end( $this->queries )[1] ?? null ); return 4; }
	public function get_results( $sql ) {
		return array( (object) array( 'id' => 31, 'created_at' => '2026-12-29 10:23:50', 'user_id' => 6096, 'email' => 'academic@oac.test', 'event' => 'details_saved',
			'data' => json_encode( array( 'name' => '<script>x</script>', 'terms' => true, 'changed' => array( 'name', 'phone' ) ) ), 'ip' => '203.0.113.9' ) );
	}
}
$wpdb = new Wpdb();
$meta = array();
$options = array( 'oac_student_log_schema' => '1' );
$can = true;
function get_option( $key ) { return $GLOBALS['options'][ $key ] ?? false; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function get_user_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function current_user_can( $cap ) { return $GLOBALS['can']; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
function wp_date( $format, $time ) { return gmdate( $format, $time ); }
function add_query_arg( $args, $url ) { return $url . '&' . http_build_query( $args ); }
function admin_url( $path ) { return 'https://oac.test/wp-admin/' . $path; }
function wp_timezone() { return new \DateTimeZone( 'Asia/Kolkata' ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( $v ) ); }
function get_userdata( $id ) { return 6096 === $id ? (object) array( 'first_name' => 'Ananya' ) : false; }
function get_edit_user_link( $id ) { return admin_url( 'user-edit.php?user_id=' . $id ); }

require __DIR__ . '/../includes/class-activity.php';

$checks = 0;
function check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

// Recording.
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
Activity::log( 'signed_in', 42, ' Ravi@Example.TEST ', array( 'tab' => 'I’m a student' ) );
$row = $wpdb->rows[0];
check( 'wp_oac_student_log' === $row['table'] && 'signed_in' === $row['event'] && 42 === $row['user_id'], 'event stored in the student log table' );
check( 'ravi@example.test' === $row['email'] && '203.0.113.9' === $row['ip'] && '{"tab":"I\u2019m a student"}' === $row['data'], 'email lower-cased, IP and data kept' );
check( (int) $meta[42]['oac_last_signin'] > 0, 'last sign-in time kept on the account for the Users list' );
Activity::log( 'made_up', 42, 'x@example.test' );
check( 1 === count( $wpdb->rows ), 'unknown events ignored' );
$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
Activity::log( 'not_found', 0, 'nobody@example.test' );
check( '' === end( $wpdb->rows )['ip'] && null === end( $wpdb->rows )['data'] && ! isset( $meta[0] ), 'bad IP dropped; refused sign-in has no account' );

// Users list columns.
check( array( 'oac_ghl_contact', 'oac_last_signin' ) === array_slice( array_keys( Activity::columns( array( 'email' => 'Email' ) ) ), 1 ), 'two columns added' );
$can = false;
check( array( 'email' => 'Email' ) === Activity::columns( array( 'email' => 'Email' ) ), 'columns only for administrators' );
$can = true;
$meta[7]['oac_ghl_contact_id'] = 'Wyx9aofe4L9xguilgG8s';
$cell = Activity::column( '', 'oac_ghl_contact', '7' );
check( str_contains( $cell, 'https://app.gohighlevel.com/v2/location/loc123/contacts/detail/Wyx9aofe4L9xguilgG8s' ) && str_contains( $cell, '<code>Wyx9aofe4L9xguilgG8s</code>' ), 'contact id links to HighLevel' );
$meta[8]['oac_ghl_lead_status'] = 'pending';
check( str_contains( Activity::column( '', 'oac_ghl_contact', 8 ), 'Waiting' ) && '—' === Activity::column( '', 'oac_ghl_contact', 9 ), 'waiting and missing contacts shown' );
$meta[7]['oac_ghl_contact_id'] = '"><script>';
check( '<code>&quot;&gt;&lt;script&gt;</code>' === Activity::column( '', 'oac_ghl_contact', 7 ), 'odd contact id escaped, not linked' );
$cell = Activity::column( '', 'oac_last_signin', 42 );
check( str_contains( $cell, 'admin.php?page=oac-students&amp;student=42' ), 'last sign-in links to the student on OAC Commerce → Students' );
check( 'other' === Activity::column( 'other', 'role', 42 ), 'other columns untouched' );

// Listing and filters.
check( 3 === Activity::count( array() ) && array() === $wpdb->queries, 'count without filters' );
Activity::rows( array( 'user_id' => '6096', 'event' => array( 'signed_in', 'registered' ), 'search' => 'ravi_%' ), 2 );
list( $sql, $args ) = end( $wpdb->queries );
check( str_contains( $sql, 'user_id = %d AND event IN (%s,%s) AND email LIKE %s' ) && array( 6096, 'signed_in', 'registered', '%ravi\_\%%', 50, 50 ) === $args, 'filters are prepared, LIKE escaped, page 2' );
Activity::rows( array( 'event' => array( "x' OR 1=1" ) ) );
check( 2 === count( end( $wpdb->queries )[1] ), 'unknown event filter ignored' );
// Dates are site days (Asia/Kolkata): 1 Dec 00:00 IST is 30 Nov 18:30 UTC; "to" includes the whole day.
Activity::rows( array( 'from' => '2026-12-01', 'to' => '2026-12-01' ) );
list( $sql, $args ) = end( $wpdb->queries );
check( str_contains( $sql, 'created_at >= %s AND created_at < %s' ) && array( '2026-11-30 18:30:00', '2026-12-01 18:30:00', 50, 0 ) === $args, 'date range in site time' );
Activity::rows( array( 'from' => '2026-02-31', 'to' => "2026-01-01' --" ) );
check( 2 === count( end( $wpdb->queries )[1] ), 'invalid dates ignored' );

// REST: one page of the log.
class Request {
	public $q;
	public function __construct( $q ) { $this->q = $q; }
	public function get_query_params() { return $this->q; }
}
$out = Activity::rest_activity( new Request( array( 'perPage' => '999999', 'page' => '-3', 'event' => 'details_saved,bogus', 'search' => array( 'x' ) ) ) );
list( $sql, $args ) = end( $wpdb->queries );
check( array( 'details_saved', 5000, 0 ) === $args, 'export capped at 5000 rows; bad page, event and search ignored' );
$row = $out['rows'][0];
check( 3 === $out['total'] && 1 === $out['pages'] && 'Ananya' === $row['name'] && ! $row['gone'], 'rows carry the student name' );
check( array( 'name' => '<script>x</script>', 'terms' => true, 'changed' => array( 'name', 'phone' ) ) === $row['data'] && 1798539830 === $row['at'], 'data decoded for the page (React escapes it); time as UTC timestamp' );
// REST: bulk delete.
class Body {
	public $b;
	public function __construct( $b ) { $this->b = $b; }
	public function get_json_params() { return $this->b; }
}
eval( 'class WP_Error { public $code; public function __construct( $code ) { $this->code = $code; } }' );
$out = Activity::rest_delete( new Body( array( 'ids' => array( 5, 5, 9, '7', -1, 2.5 ) ) ) );
list( $sql, $args ) = end( $wpdb->deleted );
check( str_contains( $sql, 'WHERE id IN (%d,%d)' ) && array( 5, 9 ) === $args && 4 === $out['count'], 'ticked entries removed by id only' );
check( Activity::rest_delete( new Body( array( 'ids' => array() ) ) ) instanceof \WP_Error
	&& Activity::rest_delete( new Body( array( 'ids' => range( 1, 501 ) ) ) ) instanceof \WP_Error
	&& Activity::rest_delete( new Body( array( 'all' => 'yes' ) ) ) instanceof \WP_Error, 'nothing chosen, too many, or "all" not exactly true: refused' );
$count = count( $wpdb->deleted );
Activity::rest_delete( new Body( array( 'all' => true, 'filter' => array( 'event' => array( 'not_found' ), 'from' => '2026-12-01', 'search' => 'x' ) ) ) );
list( $sql, $args ) = end( $wpdb->deleted );
check( $count + 1 === count( $wpdb->deleted ) && str_contains( $sql, 'WHERE 1=1 AND event IN (%s) AND email LIKE %s AND created_at >= %s' )
	&& array( 'not_found', '%x%', '2026-11-30 18:30:00' ) === $args, 'all matching: same filter as the list, prepared' );
Activity::rest_delete( new Body( array( 'all' => true ) ) );
check( str_ends_with( end( $wpdb->deleted )[0], 'wp_oac_student_log WHERE 1=1' ), 'all with no filter clears the log' );

echo "PASS: $checks student activity checks.\n";
