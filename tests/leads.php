<?php
// Registrations become HighLevel contacts: new contact, existing contact, consent changes, retries.
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );

class Config {
	public static function ids() { return array( 'location_id' => 'loc123' ); }
}
class Account {
	public static function customer( $user ) { return 'oac_customer' === ( $user->roles[0] ?? '' ); }
}
class GHL_API {
	public static $lead_error = '';
	public static $calls = array();
	public static $replies = array();
	public static function lead_request( string $path, string $method, array $body = array() ) {
		self::$calls[] = array( $method, $path, $body );
		foreach ( self::$replies as $match => $reply ) {
			if ( str_starts_with( $method . ' ' . $path, $match ) ) {
				if ( is_array( $reply ) && array_is_list( $reply ) ) {
					$reply = array_shift( self::$replies[ $match ] );
				}
				self::$lead_error = is_string( $reply ) ? 'Refused by HighLevel' : '';
				return is_string( $reply ) ? $reply : json_decode( json_encode( $reply ) );
			}
		}
		return 'unexpected';
	}
}
class Wpdb {
	public $options = 'wp_options';
	public function prepare( $query, ...$args ) { return $query; }
	public function get_var( $query ) { return '1'; }
}
$wpdb = new Wpdb();
$meta = array();
$scheduled = array();
function get_user_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function delete_user_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); }
function get_userdata( $id ) {
	return 42 === $id || 11 === $id ? (object) array( 'ID' => $id, 'user_email' => 'Ravi@Example.test', 'first_name' => $GLOBALS['name'],
		'roles' => array( 42 === $id ? 'oac_customer' : 'administrator' ) ) : false;
}
function wp_cache_delete( ...$args ) {}
function is_email( $value ) { return (bool) filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['scheduled'][ $hook . json_encode( $args ) ] ?? false; }
function wp_schedule_single_event( $time, $hook, $args ) { $GLOBALS['scheduled'][ $hook . json_encode( $args ) ] = $time; }
function wp_clear_scheduled_hook( $hook, $args ) { unset( $GLOBALS['scheduled'][ $hook . json_encode( $args ) ] ); }
function spawn_cron() {}
require __DIR__ . '/../includes/class-profile.php';
require __DIR__ . '/../includes/class-leads.php';

$checks = 0;
function check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" . json_encode( GHL_API::$calls, JSON_PRETTY_PRINT ) . "\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}
function student( array $details ): void {
	$GLOBALS['meta'][42] = $details + array(
		'oac_phone' => '+919876543210', 'oac_country' => 'IN', 'oac_region' => 'Delhi',
		'oac_terms_version' => Profile::TERMS_VERSION, 'oac_marketing_consent' => '0',
	);
	GHL_API::$calls = array();
}
$name = 'Ravi Kumar Sharma';

// New contact: everything, source and tags, created in one request.
student( array( 'oac_marketing_consent' => '1' ) );
GHL_API::$replies = array( 'GET /contacts/search/duplicate' => array( 'contact' => null ), 'POST /contacts/' => array( 'contact' => array( 'id' => 'contact_001' ) ) );
Leads::queue( 42 );
check( 'pending' === $meta[42]['oac_ghl_lead_status'] && isset( $scheduled[ 'oac_commerce_lead_send[42]' ] ), 'saved details wait for the background send' );
check( 'sent' === Leads::send( 42 ), 'new contact sent' );
[ $method, $path ] = GHL_API::$calls[0];
check( 'GET' === $method && '/contacts/search/duplicate?locationId=loc123&email=ravi%40example.test' === $path, 'looks up the lower-case email first' );
check( array( 'POST', '/contacts/', array(
	'locationId' => 'loc123', 'email' => 'ravi@example.test', 'source' => Leads::SOURCE, 'tags' => array( 'website-registered', 'marketing-opt-in' ),
	'firstName' => 'Ravi', 'lastName' => 'Kumar Sharma', 'phone' => '+919876543210', 'country' => 'IN', 'state' => 'Delhi',
) ) === GHL_API::$calls[1] && 2 === count( GHL_API::$calls ), 'new contact: name split, mobile, country, state, source, both tags' );
check( 'contact_001' === $meta[42]['oac_ghl_contact_id'] && 'sent' === $meta[42]['oac_ghl_lead_status'], 'contact ID kept, status sent' );
check( 'sent' === Leads::send( 42 ) && 2 === count( GHL_API::$calls ), 'already sent: nothing more' );

// No consent: only the registration tag.
student( array() );
$meta[42]['oac_ghl_lead_status'] = 'pending';
Leads::send( 42 );
check( array( 'website-registered' ) === GHL_API::$calls[1][2]['tags'], 'no consent, no opt-in tag' );

// HighLevel refuses the number: the contact is still created, without it.
student( array() );
$meta[42]['oac_ghl_lead_status'] = 'pending';
GHL_API::$replies = array( 'GET /contacts/search/duplicate' => array( 'contact' => null ), 'POST /contacts/' => array( 'http_400', array( 'contact' => array( 'id' => 'contact_002' ) ) ) );
check( 'sent' === Leads::send( 42 ) && ! isset( GHL_API::$calls[2][2]['phone'] ) && isset( GHL_API::$calls[1][2]['phone'] ), 'refused phone dropped, contact created' );

// Existing contact: the team's values stay; only empty fields are filled; tags added.
student( array( 'oac_marketing_consent' => '1' ) );
$meta[42]['oac_ghl_lead_status'] = 'pending';
GHL_API::$replies = array(
	'GET /contacts/search/duplicate' => array( 'contact' => array( 'id' => 'contact_team', 'firstName' => 'Ravi', 'lastName' => '', 'phone' => '+911111111111', 'country' => '', 'tags' => array( 'vip' ) ) ),
	'PUT /contacts/contact_team' => array( 'contact' => array( 'id' => 'contact_team' ) ),
	'POST /contacts/contact_team/tags' => array( 'tags' => array() ),
);
check( 'sent' === Leads::send( 42 ), 'existing contact sent' );
check( array( 'PUT', '/contacts/contact_team', array( 'country' => 'IN', 'state' => 'Delhi' ) ) === GHL_API::$calls[1], 'only empty fields filled; phone and a partly entered name kept' );
check( array( 'POST', '/contacts/contact_team/tags', array( 'tags' => array( 'website-registered', 'marketing-opt-in' ) ) ) === GHL_API::$calls[2] && 3 === count( GHL_API::$calls ), 'tags added, nothing removed' );

// Complete contact: no update request at all.
student( array() );
$meta[42]['oac_ghl_lead_status'] = 'pending';
GHL_API::$replies['GET /contacts/search/duplicate'] = array( 'contact' => array( 'id' => 'contact_team', 'firstName' => 'R', 'lastName' => 'K', 'phone' => '+91', 'country' => 'IN', 'state' => 'Goa', 'tags' => array( 'Marketing-Opt-In' ) ) );
GHL_API::$replies['DELETE /contacts/contact_team/tags'] = array( 'tags' => array() );
check( 'sent' === Leads::send( 42 ), 'complete contact sent' );
check( 'POST' === GHL_API::$calls[1][0] && array( 'DELETE', '/contacts/contact_team/tags', array( 'tags' => array( 'marketing-opt-in' ) ) ) === GHL_API::$calls[2], 'no update; consent withdrawn removes the opt-in tag' );

// Failures are kept and retried with back-off; new details send at once.
student( array() );
$meta[42]['oac_ghl_lead_status'] = 'pending';
$scheduled = array();
GHL_API::$replies = array( 'GET /contacts/search/duplicate' => 'unavailable' );
check( 'unavailable' === Leads::send( 42 ) && 'failed' === $meta[42]['oac_ghl_lead_status'] && 'unavailable' === $meta[42]['oac_ghl_lead_error'], 'failure recorded' );
check( ( $scheduled['oac_commerce_lead_send[42]'] ?? 0 ) >= time() + 290, 'retried later' );
$scheduled = array(); // WP-Cron removes an event when it runs it.
Leads::send( 42 );
check( ( $scheduled['oac_commerce_lead_send[42]'] ?? 0 ) >= time() + 590 && 2 === $meta[42]['oac_ghl_lead_attempts'], 'back-off grows' );
Leads::queue( 42 );
check( $scheduled['oac_commerce_lead_send[42]'] <= time() + 1 && 0 === $meta[42]['oac_ghl_lead_attempts'] && 'pending' === $meta[42]['oac_ghl_lead_status'], 'new details replace the back-off' );

// Staff accounts never become leads.
GHL_API::$calls = array();
check( 'skipped' === Leads::send( 11 ) && ! GHL_API::$calls, 'staff skipped' );
// Without a name there is nothing to send yet.
$name = '';
student( array() );
$meta[42]['oac_ghl_lead_status'] = 'pending';
check( 'incomplete' === Leads::send( 42 ) && ! GHL_API::$calls, 'no name, no request' );

echo "PASS: $checks HighLevel lead checks.\n";
