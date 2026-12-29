<?php
// Standalone CLI tests for website enquiries. Doubles replace WordPress and HighLevel.
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
const HOUR_IN_SECONDS = 3600;
$checks = 0;

function verify( $condition, $label ) {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$checks;
}

final class Config {
	public static $location = 'LOC1';
	public static function ids(): array { return array( 'location_id' => self::$location, 'store_id' => '' ); }
}
final class Operations {
	public static function message( string $code ): string { return $code; }
}
// Scripted HighLevel: answers by "METHOD path-without-query" and records every call.
final class GHL_API {
	public static $calls = array();
	public static $answers = array();
	public static $errors = array(); // HighLevel's message per route, for refused requests.
	public static $enquiry_error = '';
	public static function enquiry_request( string $path, string $method, array $body = array() ) {
		$route = $method . ' ' . strtok( $path, '?' );
		self::$calls[] = array( $route, $body );
		$answer = self::$answers[ $route ] ?? 'http_500';
		if ( is_array( $answer ) ) {
			$answer = count( $answer ) > 1 ? array_shift( self::$answers[ $route ] ) : $answer[0];
		}
		self::$enquiry_error = is_string( $answer ) ? ( self::$errors[ $route ] ?? '' ) : '';
		return is_callable( $answer ) ? $answer( $body ) : $answer;
	}
	public static function count( string $route ): int {
		return count( array_filter( self::$calls, static fn( $call ) => $call[0] === $route ) );
	}
}

final class Database {
	public $options = 'test_options';
	public $held = false;
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			return 1;
		}
		return $this->held ? 0 : 1;
	}
}
$wpdb = new Database();
$options = array();
$meta = array();
$events = array();
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function wp_cache_delete( ...$args ) {}
function get_post_type( $id ) { return isset( $GLOBALS['meta'][ $id ] ) ? Enquiries::POST_TYPE : false; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); }
function wp_schedule_single_event( $time, $hook, $args ) { $GLOBALS['events'][] = array( $time, $hook, $args ); }
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['events'] as $event ) {
		if ( $hook === $event[1] && $args === $event[2] ) {
			return $event[0];
		}
	}
	return false;
}
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $value ) ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_email( $value ) { return trim( $value ); }
if ( ! function_exists( 'mb_strlen' ) ) {
	function mb_strlen( $value ) { return preg_match_all( '/./us', $value ); } // WordPress supplies this when mbstring is missing.
}
function is_email( $value ) { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }

$mails = array();
$mail_result = true;
function wp_mail( $to, $subject, $body, $headers ) { $GLOBALS['mails'][] = array( $to, $subject, $body, $headers ); return $GLOBALS['mail_result']; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
$hooks = array();
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function remove_action( $hook ) { unset( $GLOBALS['hooks'][ $hook ] ); }
function admin_url( $path ) { return 'https://example.com/wp-admin/' . $path; }

require dirname( __DIR__ ) . '/includes/class-enquiries.php';

$setup = static function () {
	GHL_API::$calls = array();
	GHL_API::$answers = array(
		'GET /objects/' => (object) array( 'objects' => array( (object) array( 'key' => 'contact', 'id' => 'c' ) ) ),
		'POST /objects/' => (object) array( 'object' => (object) array( 'id' => 'OBJ1', 'key' => Enquiries::OBJECT_KEY ) ),
		'GET /custom-fields/object-key/custom_objects.enquiry' => (object) array( 'fields' => array(), 'folders' => array() ),
		'POST /custom-fields/folder' => (object) array( 'id' => 'FOLDER1' ),
		'POST /custom-fields/' => (object) array( 'field' => (object) array( 'id' => 'F' ) ),
		'GET /associations/' => (object) array( 'associations' => array() ),
		'POST /associations/' => (object) array( 'id' => 'ASSOC1' ),
	);
};

// --- Validation
$valid = array(
	'name' => ' Asha  Rao ', 'email' => 'asha@example.com', 'whatsapp' => '+91 98765 43210', 'country' => 'India',
	'experience' => 'basics', 'goal' => 'professional', 'course' => 'Level 2: Professional Astrologer',
	'question' => "Line one\nLine two", 'consent' => 'on',
);
$data = Enquiries::validate( $valid );
verify( is_array( $data ) && 'Asha Rao' === $data['name'], 'name is cleaned' );
verify( 'I know the basics' === $data['experience'] && 'Professional practice' === $data['goal'], 'choices are stored as labels' );
verify( "Line one\nLine two" === $data['question'], 'question keeps its lines' );
verify( 'Other' === Enquiries::validate( array( 'course' => '' ) + $valid )['course'], 'empty course reads "Other"' );
verify( 'invalid' === Enquiries::validate( array( 'email' => 'not-an-email' ) + $valid ), 'bad email is refused' );
verify( 'invalid' === Enquiries::validate( array( 'name' => '' ) + $valid ), 'empty name is refused' );
verify( 'invalid' === Enquiries::validate( array( 'experience' => 'guru' ) + $valid ), 'unknown experience is refused' );
verify( 'invalid' === Enquiries::validate( array( 'goal' => array( 'x' ) ) + $valid ), 'array goal is refused' );
verify( 'invalid' === Enquiries::validate( array( 'whatsapp' => 'call me' ) + $valid ), 'bad WhatsApp number is refused' );
verify( is_array( Enquiries::validate( array( 'whatsapp' => '' ) + $valid ) ), 'WhatsApp is optional' );
verify( 'invalid' === Enquiries::validate( array( 'name' => str_repeat( 'a', 101 ) ) + $valid ), 'long name is refused' );
verify( '' === $data['topic'], 'forms without a topic store none' );
verify( 'Certificate or diploma' === Enquiries::validate( array( 'topic' => 'certificate' ) + $valid )['topic'], 'topic is stored as its label' );
verify( 'invalid' === Enquiries::validate( array( 'topic' => 'refund' ) + $valid ), 'unknown topic is refused' );
verify( 'invalid' === Enquiries::validate( array( 'topic' => 'course', 'question' => '  ' ) + $valid ), 'with a topic the question is required' );
verify( is_array( Enquiries::validate( array( 'question' => '' ) + $valid ) ), 'without a topic the question is optional' );
verify( '' === $data['form'], 'a form that names none stores none' );
verify( 'Home page' === Enquiries::validate( array( 'oac_form' => 'home' ) + $valid )['form'], 'form is stored as its label' );
verify( 'Contact page' === Enquiries::validate( array( 'oac_form' => 'contact', 'topic' => 'other' ) + $valid )['form'], 'contact form is named' );
verify( 'invalid' === Enquiries::validate( array( 'oac_form' => 'popup' ) + $valid ), 'unknown form is refused' );
verify( 'invalid' === Enquiries::validate( array( 'oac_form' => 'contact', 'question' => '' ) + $valid ), 'the contact form needs a question' );
verify( is_array( Enquiries::validate( array( 'oac_form' => 'course', 'question' => '' ) + $valid ) ), 'the course form does not' );
$no_consent = $valid;
unset( $no_consent['consent'] );
verify( 'consent' === Enquiries::validate( $no_consent ), 'consent is required' );

// --- Setup: created once, then the saved flag stops any further lookups or creation
$setup();
$schema = Enquiries::schema();
verify( is_array( $schema ) && 'OBJ1' === $schema['object_id'] && 'ASSOC1' === $schema['association_id'], 'setup returns the object and association' );
verify( 1 === GHL_API::count( 'POST /objects/' ), 'object created once' );
verify( 1 === GHL_API::count( 'POST /custom-fields/folder' ), 'one field folder created' );
verify( 12 === GHL_API::count( 'POST /custom-fields/' ), 'all twelve fields created' );
$keys = array_map( static fn( $call ) => $call[1]['fieldKey'], array_filter( GHL_API::$calls, static fn( $call ) => 'POST /custom-fields/' === $call[0] ) );
verify( in_array( 'custom_objects.enquiry.question', $keys, true ), 'field keys carry the object key' );
verify( 1 === GHL_API::count( 'POST /associations/' ), 'association created once' );
verify( 'LOC1' === $options['oac_enquiry_schema']['location'], 'flag saved for the location' );

GHL_API::$calls = array();
for ( $i = 0; $i < 3; $i++ ) {
	Enquiries::schema();
}
verify( array() === GHL_API::$calls, 'with the flag saved, setup makes no requests at all' );

// Checking again (admin button) finds everything and creates nothing.
$setup();
GHL_API::$answers['GET /objects/'] = (object) array( 'objects' => array( (object) array( 'key' => Enquiries::OBJECT_KEY, 'id' => 'OBJ1' ) ) );
GHL_API::$answers['GET /custom-fields/object-key/custom_objects.enquiry'] = (object) array(
	'fields' => array_map( static fn( $key ) => (object) array( 'fieldKey' => 'custom_objects.enquiry.' . $key ), array( 'email', 'whatsapp', 'country', 'form', 'topic', 'experience', 'goal', 'course', 'question', 'page', 'submitted_at', 'wp_id' ) ),
	'folders' => array( (object) array( 'id' => 'FOLDER1' ) ),
);
GHL_API::$answers['GET /associations/'] = (object) array( 'associations' => array( (object) array( 'key' => Enquiries::ASSOCIATION_KEY, 'id' => 'ASSOC1' ) ) );
verify( is_array( Enquiries::schema( true ) ), 'check again succeeds' );
verify( 0 === GHL_API::count( 'POST /objects/' ) + GHL_API::count( 'POST /custom-fields/' ) + GHL_API::count( 'POST /custom-fields/folder' ) + GHL_API::count( 'POST /associations/' ), 'check again creates nothing that exists' );

// An object made by hand in HighLevel with the same key is reused; only missing fields are added.
$options = array();
GHL_API::$calls = array();
GHL_API::$answers['GET /custom-fields/object-key/custom_objects.enquiry'] = (object) array(
	'fields' => array( (object) array( 'fieldKey' => 'custom_objects.enquiry.email' ) ),
	'folders' => array( (object) array( 'id' => 'FOLDER9' ) ),
);
verify( is_array( Enquiries::schema() ), 'setup with an existing object' );
verify( 0 === GHL_API::count( 'POST /objects/' ), 'existing object reused' );
verify( 11 === GHL_API::count( 'POST /custom-fields/' ), 'only the eleven missing fields are added' );
verify( 'FOLDER9' === GHL_API::$calls[2][1]['parentId'], 'existing folder reused' );

// A different location sets up again; a failure saves no flag.
$options = array();
$setup();
GHL_API::$answers['POST /associations/'] = 'http_403';
verify( 'http_403' === Enquiries::schema(), 'setup failure is reported' );
verify( ! isset( $options['oac_enquiry_schema'] ), 'no flag saved after a failure' );
$wpdb->held = true;
verify( 'conflict' === Enquiries::schema(), 'a setup already running is not repeated' );
$wpdb->held = false;

// --- Sending
$options = array();
$setup();
$contact_calls = array();
GHL_API::$answers += array();
GHL_API::$answers['GET /contacts/search/duplicate'] = (object) array( 'contact' => null );
GHL_API::$answers['POST /contacts/'] = array( 'http_400', (object) array( 'contact' => (object) array( 'id' => 'CON1' ) ) );
GHL_API::$answers['POST /objects/custom_objects.enquiry/records'] = (object) array( 'record' => (object) array( 'id' => 'REC1' ) );
GHL_API::$answers['POST /associations/relations'] = array( 'transport', (object) array( 'id' => 'REL1' ) );
$meta[7] = array( '_oac_enquiry' => $data + array( 'page' => 'https://example.com/', 'submitted_at' => '2026-12-24T10:00:00+00:00' ), '_oac_ghl_status' => 'pending', '_oac_ghl_attempts' => 0 );

GHL_API::$errors['POST /associations/relations'] = 'Network timeout';
verify( 'transport' === Enquiries::send( 7 ), 'first attempt fails at the link step' );
verify( 'link' === $meta[7]['_oac_ghl_error_step'] && 'Network timeout' === $meta[7]['_oac_ghl_error_detail'], 'the failed step and HighLevel\'s message are saved' );
verify( 'failed' === $meta[7]['_oac_ghl_status'] && 'CON1' === $meta[7]['_oac_ghl_contact'] && 'REC1' === $meta[7]['_oac_ghl_record'], 'finished steps are saved' );
verify( 1 === count( $events ) && 'oac_enquiry_send' === $events[0][1] && $events[0][0] >= time() + 299, 'a retry is scheduled in 5 minutes' );
$creates = array_values( array_filter( GHL_API::$calls, static fn( $call ) => 'POST /contacts/' === $call[0] ) );
verify( 2 === count( $creates ) && '+919876543210' === $creates[0][1]['phone'] && ! isset( $creates[1][1]['phone'] ), 'a refused phone is dropped, email kept' );
verify( array( 'locationId', 'name', 'email' ) === array_keys( $creates[1][1] ), 'new contact holds only name and email (and phone)' );
$record = array_values( array_filter( GHL_API::$calls, static fn( $call ) => 'POST /objects/custom_objects.enquiry/records' === $call[0] ) )[0][1];
verify( 'Asha Rao' === $record['properties']['name'] && 'Professional practice' === $record['properties']['goal'] && '7' === $record['properties']['wp_id'], 'record carries the answers' );
verify( ! isset( $record['properties']['nothing'] ) && 'LOC1' === $record['locationId'], 'record body is scoped to the location' );

GHL_API::$calls = array();
verify( 'sent' === Enquiries::send( 7 ), 'retry completes' );
verify( 0 === GHL_API::count( 'POST /contacts/' ) && 0 === GHL_API::count( 'POST /objects/custom_objects.enquiry/records' ), 'retry does not repeat finished steps' );
$relation = GHL_API::$calls[0][1];
verify( 'ASSOC1' === $relation['associationId'] && 'REC1' === $relation['firstRecordId'] && 'CON1' === $relation['secondRecordId'], 'record is linked to the contact' );
verify( 'sent' === $meta[7]['_oac_ghl_status'] && ! isset( $meta[7]['_oac_ghl_error'] ) && ! isset( $meta[7]['_oac_ghl_error_detail'] ), 'status is sent, error cleared' );
GHL_API::$calls = array();
verify( 'sent' === Enquiries::send( 7 ) && array() === GHL_API::$calls, 'a sent enquiry is never sent twice' );

// An existing contact is used as it is: nothing is written to it.
$meta[8] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'pending', '_oac_ghl_attempts' => 0 );
GHL_API::$calls = array();
GHL_API::$answers['GET /contacts/search/duplicate'] = (object) array( 'contact' => (object) array( 'id' => 'OLD1' ) );
GHL_API::$answers['POST /associations/relations'] = (object) array();
verify( 'sent' === Enquiries::send( 8 ) && 'OLD1' === $meta[8]['_oac_ghl_contact'], 'existing contact reused' );
verify( 0 === GHL_API::count( 'POST /contacts/' ), 'existing contact is not changed' );

// A deleted object in HighLevel clears the flag, so the next try sets up again.
$meta[9] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'pending', '_oac_ghl_attempts' => 0 );
GHL_API::$answers['POST /objects/custom_objects.enquiry/records'] = 'http_404';
verify( 'http_404' === Enquiries::send( 9 ) && ! isset( $options['oac_enquiry_schema'] ), 'record 404 clears the flag' );

// A link that already exists (an earlier answer was lost) counts as done.
$meta[10] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'failed', '_oac_ghl_attempts' => 1, '_oac_ghl_contact' => 'CON2', '_oac_ghl_record' => 'REC2' );
$setup();
GHL_API::$answers['POST /associations/relations'] = 'http_422';
GHL_API::$errors['POST /associations/relations'] = 'Relation already exists';
verify( 'sent' === Enquiries::send( 10 ) && '1' === $meta[10]['_oac_ghl_linked'], 'an existing link counts as sent' );
GHL_API::$errors['POST /associations/relations'] = 'firstRecordId must be a valid record';
$meta[10] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'failed', '_oac_ghl_attempts' => 1, '_oac_ghl_contact' => 'CON2', '_oac_ghl_record' => 'REC2' );
verify( 'http_422' === Enquiries::send( 10 ) && 'failed' === $meta[10]['_oac_ghl_status'], 'any other 422 is a failure' );

// HighLevel keeps the association contact-first: "Invalid record id" swaps the sides once, and the
// order that worked is saved, so the next enquiry links at the first try.
$meta[11] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'failed', '_oac_ghl_attempts' => 1, '_oac_ghl_contact' => 'CON3', '_oac_ghl_record' => 'REC3' );
GHL_API::$calls = array();
GHL_API::$answers['POST /associations/relations'] = array( 'http_422', (object) array( 'id' => 'REL3' ) );
GHL_API::$errors['POST /associations/relations'] = "Invalid record id : 'REC3' for association : enquiry_contact";
verify( 'sent' === Enquiries::send( 11 ), 'swapped sides link the record' );
$links = array_values( array_filter( GHL_API::$calls, static fn( $call ) => 'POST /associations/relations' === $call[0] ) );
verify( 2 === count( $links ) && 'REC3' === $links[0][1]['firstRecordId'] && 'CON3' === $links[1][1]['firstRecordId'] && 'REC3' === $links[1][1]['secondRecordId'], 'second try puts the contact first' );
verify( true === $options['oac_enquiry_schema']['contact_first'], 'the working order is saved with the setup' );
$meta[12] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'failed', '_oac_ghl_attempts' => 1, '_oac_ghl_contact' => 'CON4', '_oac_ghl_record' => 'REC4' );
GHL_API::$calls = array();
GHL_API::$answers['POST /associations/relations'] = (object) array( 'id' => 'REL4' );
verify( 'sent' === Enquiries::send( 12 ) && 1 === count( GHL_API::$calls ) && 'CON4' === GHL_API::$calls[0][1]['firstRecordId'], 'later enquiries use the saved order at once' );
$meta[13] = array( '_oac_enquiry' => $data, '_oac_ghl_status' => 'failed', '_oac_ghl_attempts' => 1, '_oac_ghl_contact' => 'CON5', '_oac_ghl_record' => 'REC5' );
GHL_API::$answers['POST /associations/relations'] = 'http_422';
verify( 'http_422' === Enquiries::send( 13 ) && false !== strpos( $meta[13]['_oac_ghl_error_detail'], 'Invalid record id' ), 'both orders refused: the failure and its reason are kept' );

// Every failure is tried again, configuration problems included, and the retries never stop.
$events = array();
Config::$location = '';
verify( 'invalid' === Enquiries::send( 9 ) && 1 === count( $events ), 'retry scheduled even without a location' );
verify( 'setup' === $meta[9]['_oac_ghl_error_step'], 'setup failures name the setup step' );
Config::$location = 'LOC1';
$events = array();
$meta[9]['_oac_ghl_attempts'] = 30;
$options = array(); // Fail at setup this time.
$setup();
GHL_API::$answers['POST /associations/'] = 'transport';
$r = Enquiries::send( 9 );
verify( 'transport' === $r && 'failed' === $meta[9]['_oac_ghl_status'] && 1 === count( $events ), 'still retried after many attempts' );
verify( $events[0][0] <= time() + 6 * 3600 && $events[0][0] >= time() + 6 * 3600 - 5, 'the delay stops growing at 6 hours' );
verify( 'transport' === Enquiries::send( 9 ) && 1 === count( $events ), 'a waiting retry is not scheduled twice' );

// --- Email
verify( array( 'support@onlineastrologyclasses.com' ) === Enquiries::recipients(), 'support@ until addresses are saved' );
verify( array( 'a@example.com', 'b@example.com' ) === Enquiries::parse_recipients( ' a@example.com, b@example.com;a@example.com ' ), 'addresses are split, trimmed and deduplicated' );
verify( null === Enquiries::parse_recipients( 'a@example.com, nope' ), 'an invalid address refuses the list' );
verify( null === Enquiries::parse_recipients( ' , ' ), 'an empty list is refused' );
verify( null === Enquiries::parse_recipients( 'a@x.com,b@x.com,c@x.com,d@x.com,e@x.com,f@x.com' ), 'at most five addresses' );
verify( ! Enquiries::save_recipients( 'nope' ) && array( 'support@onlineastrologyclasses.com' ) === Enquiries::recipients(), 'a refused list changes nothing' );
verify( Enquiries::save_recipients( 'team@example.com' ) && array( 'team@example.com' ) === Enquiries::recipients(), 'saved addresses are used' );

$meta[20] = array( '_oac_enquiry' => array(
	'name' => 'Asha Rao', 'email' => 'asha@example.com', 'whatsapp' => '', 'country' => 'India', 'form' => 'Contact page',
	'topic' => 'Choosing a course', 'experience' => 'None yet', 'goal' => 'Not sure yet', 'course' => 'Other',
	'question' => "Where do I start?\nThanks", 'page' => 'https://example.com/contact-us/', 'submitted_at' => '2026-12-29T06:00:00+00:00',
) );
[ $subject, $html, $headers, $text ] = Enquiries::message( 20 );
verify( 'Website enquiry (Contact page): Asha Rao' === $subject, 'subject names the form and the sender' );
verify( array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: asha@example.com' ) === $headers, 'HTML email; replies go to the sender' );
verify( false !== strpos( $text, "Question is about: Choosing a course\n" ) && false !== strpos( $text, "Question:\nWhere do I start?\nThanks" ), 'text version has the answers and the question' );
verify( false !== strpos( $html, '>Choosing a course</td>' ) && false !== strpos( $html, "Where do I start?<br />\nThanks" ), 'HTML table has the answers and the question' );
verify( false !== strpos( $text, 'Received: 29 December 2026, 11:30 AM IST' ), 'time is shown in India time' );
verify( false === strpos( $text, 'WhatsApp:' ) && false === strpos( $html, 'wa.me' ) && false === strpos( $text, 'wp_id' ), 'empty and internal fields are left out' );
$meta[23] = array( '_oac_enquiry' => array( 'name' => '<b>Eve</b>', 'email' => 'eve@example.com', 'whatsapp' => '+91 98765 43210', 'question' => '<script>x</script>' ) );
[ , $html ] = Enquiries::message( 23 );
verify( false === strpos( $html, '<b>Eve' ) && false === strpos( $html, '<script>' ), 'answers are escaped in the HTML' );
verify( false !== strpos( $html, 'https://wa.me/919876543210' ), 'a WhatsApp number links to WhatsApp' );

$mails = array();
$mail_result = true;
verify( Enquiries::notify( 20 ) && 1 === count( $mails ) && array( 'team@example.com' ) === $mails[0][0], 'notify emails the recipients' );
verify( '1' === $meta[20]['_oac_email_sent'] && Enquiries::notify( 20 ) && 1 === count( $mails ), 'an enquiry is emailed once' );
$meta[21] = array( '_oac_enquiry' => $meta[20]['_oac_enquiry'] );
$mail_result = false;
verify( ! Enquiries::notify( 21 ) && '0' === $meta[21]['_oac_email_sent'] && 1 === $meta[21]['_oac_email_tries'], 'a failed email is marked for the sweep' );
$mail_result = true;
verify( Enquiries::notify( 21 ) && '1' === $meta[21]['_oac_email_sent'] && 2 === $meta[21]['_oac_email_tries'], 'the retry sends it' );
$meta[22] = array( '_oac_enquiry' => array( 'email' => 'not-an-email' ) );
verify( ! Enquiries::notify( 22 ) && 3 === count( $mails ), 'nothing is sent without a valid sender' );

// --- Delete
final class Request {
	public $body;
	public function __construct( $body ) { $this->body = $body; }
	public function get_json_params() { return $this->body; }
}
final class WP_Error_Double {
	public $code;
	public function __construct( $code ) { $this->code = $code; }
}
class_alias( WP_Error_Double::class, 'WP_Error' );
$cleared = array();
function wp_clear_scheduled_hook( $hook, $args ) { $GLOBALS['cleared'][] = $args; }
function wp_delete_post( $id, $force ) { unset( $GLOBALS['meta'][ $id ] ); return $force ? (object) array( 'ID' => $id ) : false; }
$result = Enquiries::rest_delete( new Request( array( 'ids' => array( 20, 21, 21, 999, '22', -1 ), 'revision' => 'r' ) ) );
verify( array( 'result' => 'deleted', 'count' => 2 ) === $result, 'only existing enquiries are deleted, each once' );
verify( ! isset( $meta[20] ) && ! isset( $meta[21] ) && isset( $meta[22] ), 'a string ID is ignored' );
verify( array( array( 20 ), array( 21 ) ) === $cleared, 'a waiting send is cancelled' );
verify( Enquiries::rest_delete( new Request( array( 'ids' => array() ) ) ) instanceof \WP_Error, 'an empty list is refused' );
verify( Enquiries::rest_delete( new Request( array( 'ids' => range( 1, 501 ) ) ) ) instanceof \WP_Error, 'at most 500 at a time' );

echo "PASS: $checks enquiry checks.\n";
