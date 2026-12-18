<?php
// Standalone Phase 6.1 fixtures. No WordPress bootstrap, network or real credentials.
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) || defined( 'OAC_COMMERCE_WEBHOOK_SECRET' ) || defined( 'OAC_GHL_TOKEN' ) ) exit( 1 );
define( 'ABSPATH', __DIR__ );
const VERSION = 'fixture';
foreach ( array( 'config', 'enrolment', 'ghl-api', 'mappings', 'catalogue', 'operations', 'enrolment-processor', 'payment-webhook', 'rest' ) as $module ) {
	require __DIR__ . '/../includes/class-' . $module . '.php';
}
class Failure {
	public function __construct( public $code, public $message, public $data ) {}
	public function get_error_code() { return $this->code; }
}
class Response {
	public function __construct( public $data, public $status, public $headers ) {}
}
class_alias( Failure::class, 'WP_Error' );
class_alias( Response::class, 'WP_REST_Response' );
class Request {
	public $headers = array();
	public $body = '{}';
	public $path = '/webhooks/payment';
	public $method = 'POST';
	public $json = true;
	public function get_route() { return '/' . Rest::NS . $this->path; }
	public function get_header( $name ) { return $this->headers[ $name ] ?? null; }
	public function get_method() { return $this->method; }
	public function get_body() { return $this->body; }
	public function is_json_content_type() { return $this->json; }
	public function get_json_params() { return json_decode( $this->body, true ); }
	public function get_url_params() { return array(); }
}
function get_option( $key, $default = false ) { return $GLOBALS['opts'][ $key ] ?? $default; }
function time() { return $GLOBALS['clock']; }
function get_transient( $key ) {
	$row = $GLOBALS['cache'][ $key ] ?? null;
	return $row && $row[1] > time() ? $row[0] : false;
}
function set_transient( $key, $value, $ttl ) {
	if ( ! str_starts_with( $key, 'oac_payment_' ) || 86400 !== $ttl ) throw new \RuntimeException( 'Unexpected storage' );
	$GLOBALS['cache'][ $key ] = array( $value, time() + $ttl );
	return true;
}
function delete_transient( $key ) { unset( $GLOBALS['cache'][ $key ] ); return true; }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function wp_get_environment_type() { return $GLOBALS['env']; }
function is_ssl() { return true; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function getenv( $name ) { return $GLOBALS['api']; }
function current_user_can( $cap ) { return 'manage_options' === $cap && $GLOBALS['admin']; }
function get_current_user_id() { return $GLOBALS['user']; }
function wp_validate_auth_cookie( $value, $scheme ) { return $GLOBALS['cookie']; }
function wp_verify_nonce( $nonce, $action ) { return 'wp_rest' === $action && 'valid' === $nonce; }
function rest_url( $path ) { return 'https://onlineastrologyclasses.com/wp-json/' . $path; }
function wp_next_scheduled( $hook, $args = array() ) { return false; }
function register_rest_route( $namespace, $path, $args ) { $GLOBALS['routes'][ $args['methods'] . $path ] = $args; }
function add_filter( $name, $callback, ...$args ) { $GLOBALS['filters'][ $name ] = $callback; }
function dispatch( $r ) {
	$early = $GLOBALS['filters']['rest_pre_dispatch']( null, null, $r );
	if ( null !== $early ) return $early;
	$route = $GLOBALS['routes'][ $r->method . $r->path ];
	$permission = $route['permission_callback']( $r );
	return true === $permission ? $route['callback']( $r ) : $permission;
}
function check( $ok, $label ) {
	if ( ! $ok ) throw new \RuntimeException( $label );
	++$GLOBALS['checks'];
}
function rejected( $r, $status ) {
	$res = dispatch( $r );
	check( $res instanceof Failure && $res->data['status'] === $status, "Expected HTTP $status" );
}
$wpdb = new class {
	public $options = 'mock_options';
	public function prepare( $sql, $key ) { return $sql; }
	public function get_var( $sql ) {
		if ( ! preg_match( '/^SELECT (GET|RELEASE)_LOCK/', $sql ) ) throw new \RuntimeException( 'Unexpected SQL' );
		return 1;
	}
};
$checks = $user = $cookie = 0;
$admin = false;
$cache = array();
$clock = 1700000000;
$env = 'production';
$api = 'fixture_api_only';
$secret = 'fixture_unique_webhook_key_123456789';
$_SERVER = array( 'HTTP_HOST' => 'onlineastrologyclasses.com', 'REQUEST_METHOD' => 'POST' );
$opts = array( 'home' => 'https://' . 'onlineastrologyclasses.com', 'siteurl' => 'https://' . 'onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'loc123', 'store_id' => 'store' ) );
Rest::register();
$r = new Request();
$r->body = '{"transaction_id":"tr_123"}';
rejected( $r, 403 );
define( 'OAC_COMMERCE_WEBHOOK_DIAGNOSTICS', true );
rejected( $r, 503 );
define( 'OAC_COMMERCE_WEBHOOK_SECRET', $secret );
rejected( $r, 401 );
$r->headers['X-OAC-Webhook-Secret'] = 'incorrect';
rejected( $r, 401 );
$r->headers['X-OAC-Webhook-Secret'] = $secret;
$api = $secret;
rejected( $r, 503 );
$api = 'fixture_api_only';
$env = 'development';
rejected( $r, 403 );
$env = 'production';
$_SERVER['REQUEST_METHOD'] = 'GET';
rejected( $r, 405 );
$_SERVER['REQUEST_METHOD'] = 'POST';
$r->json = false;
rejected( $r, 415 );
$r->json = true;
foreach ( array( '{bad', '[]', '{}', 'null', '"text"' ) as $body ) {
	$r->body = $body;
	rejected( $r, 400 );
}
$r->body = json_encode( array( 'data' => str_repeat( 'x', 65536 ) ) );
rejected( $r, 413 );
foreach ( array( '{"locationId":"other"}', '{"location":{"id":"other"}}', '{"location_id":"loc123","data":{"locationId":"other"}}',
	json_encode( array( 'data' => array_fill( 0, 220, 0 ), 'location_id' => 'other' ) ) ) as $body ) {
	$r->body = $body;
	rejected( $r, 422 );
}
$admin = true;
check( ! Payment_Webhook::diagnostics()['events'] && 'Location mismatch' === Payment_Webhook::diagnostics()['last']['validation'], 'rejections have no payload' );
$admin = false;
$r->body = json_encode( array(
	'location' => array( 'id' => 'loc123' ), 'contact' => array( 'id' => 'ct_42', 'email' => 'person@example.test',
		'customFields' => array( 'customer_id' => 'private_custom' ), 'customData' => array( 'payment_source' => 'private_nested' ) ),
	'custom_fields' => array( array( 'name' => 'payment_gateway', 'value' => 'Razorpay' ) ),
	'customData' => array( 'event_type' => 'payment_received', 'transaction_id' => 'tx-abc:123', 'customer_id' => 'cust_88',
		'payment_status' => 'Success', 'payment_amount' => '1099.00', 'currency' => 'INR', 'payment_source' => 'store',
		'payment_gateway' => 'Razorpay', 'payment_date' => '2026-12-17', 'notes' => 'private_notes' ),
	'phone' => '5551234567', 'authorization' => 'private_credential', 'payment_id' => $secret, 'order_id' => $api,
	'private_field_label' => 'private_value', 'card' => array( 'cvv' => 'private_code' ), 'transaction_id' => '4111111111111111',
) );
$one = dispatch( $r );
$two = dispatch( $r );
check( $one instanceof Response && 200 === $one->status && array( 'diagnostic_event_id' ) === array_keys( $one->data ), 'minimal authenticated response' );
check( $one->data !== $two->data && 3 === count( $cache ), 'duplicate has only independent diagnostics' );
$read = new Request();
$read->path = '/diagnostics';
$read->method = 'GET';
$clear = new Request();
$clear->path = '/diagnostics/payment/clear';
$clear->body = json_encode( array( 'revision' => Operations::revision() ) );
foreach ( array( $read, $clear ) as $action ) {
	$user = $cookie = 0;
	rejected( $action, 401 );
	$user = $cookie = 7;
	$admin = false;
	rejected( $action, 403 );
	$admin = true;
	rejected( $action, 403 );
	$action->headers['X-WP-Nonce'] = 'valid';
	$env = 'development';
	rejected( $action, 403 );
	$env = 'production';
}
$diag = dispatch( $read )['paymentWebhook'];
$event = $diag['events'][0];
check( $diag['configured'] && $diag['enabled'] && $diag['endpoint'] === rest_url( Rest::NS . '/webhooks/payment' ), 'admin endpoint status' );
check( 'Matched' === $event['location'] && 'tx-abc:123' === $event['identifiers']['$.customData.transaction_id'], 'wire identifier and location' );
check( 'ct_42' === $event['identifiers']['$.contact.id'] && 'cust_88' === $event['identifiers']['$.customData.customer_id'], 'independent IDs' );
check( 'string' === $event['structure']['$.customData.payment_amount'] && '1099.00' === $event['metadata']['$.customData.payment_amount'], 'preserve amount type and value' );
check( 'payment_received' === $event['metadata']['$.customData.event_type'], 'capture configured event type' );
check( 'Razorpay' === $event['metadata']['$.custom_fields[0].value(payment_gateway)'], 'capture named custom field safely' );
check( false === $diag['enrolment_writes_enabled'] && false !== strpos( $diag['enrolment_gate'], 'Disabled' ), 'enrolment remains gated' );
$serialized = serialize( array( $cache, $one, $two, $diag ) );
foreach ( array( $api, $secret, 'person@example.test', '5551234567', 'private_', '4111111111111111' ) as $sensitive ) {
	check( ! str_contains( $serialized, $sensitive ), 'redaction failure' );
}
for ( $i = 0; $i < 12; ++$i ) {
	$clock += 100;
	$r->body = json_encode( array( 'custom_data' => array( array( 'key' => 'transaction_id', 'value' => 'tx_' . $i ) ) ) );
	dispatch( $r );
}
$events = dispatch( $read )['paymentWebhook']['events'];
check( 10 === count( $events ) && 11 === count( $cache ), 'ten retained events and index' );
check( 'tx_11' === $events[0]['identifiers']['$.custom_data[0].value(transaction_id)'] && 'Absent' === $events[0]['location'], 'newest first, no assumed location' );
$clock += 86400 - 900;
check( 9 === count( dispatch( $read )['paymentWebhook']['events'] ), 'oldest expires independently' );
$clock += 900;
check( array() === dispatch( $read )['paymentWebhook']['events'], 'automatic 24h expiration' );
dispatch( $r );
check( 'cleared' === dispatch( $clear )['result'] && ! dispatch( $read )['paymentWebhook']['events'], 'administrator clear' );
echo "PASS: $checks Phase 6.1 checks using isolated fixtures.\n";
