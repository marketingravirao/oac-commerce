<?php
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}
require __DIR__ . '/catalogue.php';

class Mock_Error {
	public $code, $message, $data;
	public function __construct( $code, $message, $data ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}
}
class_alias( Mock_Error::class, 'WP_Error' );
class Request {
	public $body = array();
	public $key = '';
	public $nonce = 'valid';
	public $query = array();
	public function get_header( $name ) { return 'X-WP-Nonce' === $name ? $this->nonce : ''; }
	public function get_query_params() { return $this->query; }
	public function get_url_params() { return array( 'key' => $this->key ); }
	public function get_json_params() { return $this->body; }
}

function get_current_user_id() { return $GLOBALS['user']; }
function wp_validate_auth_cookie( $cookie, $scheme ) { return 'logged_in' === $scheme ? $GLOBALS['cookie'] : 0; }
function wp_verify_nonce( $nonce, $name ) { return 'wp_rest' === $name && 'valid' === $nonce; }
function wp_create_nonce( $name ) { return 'mock'; }
function register_rest_route( $ns, $path, $args ) {
	$route = preg_replace( '~\(\?P<key>[^)]+\)~', '', $path );
	$route = preg_replace( '~\(\?P<id>[^)]+\)~', '{id}', $route );
	$route = rtrim( $route, '/' );
	$GLOBALS['routes'][ $args['methods'] . ' ' . $route ] = $args;
}
function get_posts( $args ) {
	$GLOBALS['search_args'] = $args;
	return array( (object) array( 'ID' => 42, 'post_title' => 'Course <b>A</b>' ) );
}
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function get_the_title( $id ) { return 'Course A'; }
function wp_enqueue_style( ...$args ) { $GLOBALS['styles'][] = $args; }
function wp_enqueue_script( ...$args ) { $GLOBALS['scripts'][] = $args; }
function wp_set_script_translations( ...$args ) {}
function wp_add_inline_script( $name, $inline ) { $GLOBALS['inline'] = $inline; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_next_scheduled( $hook, $args = array() ) { return false; }
function rest_url( $path ) { return Config::origin() . '/wp-json/' . $path; }
function admin_url( $path ) { return '/wp-admin/' . $path; }
function plugin_dir_url( $file ) { return '/plugin/'; }
function send_request( $route, $body = array(), $key = '' ) {
	global $request, $routes;
	$request->body = $body;
	$request->key = $key;
	$args = $routes[ $route ];
	$permission = call_user_func( $args['permission_callback'], $request );
	return true === $permission ? call_user_func( $args['callback'], $request ) : $permission;
}
function status_is( $response, $status ) {
	return $response instanceof Mock_Error && $status === $response->data['status'];
}
function revision_body() { return array( 'revision' => Operations::revision() ); }

$checks = 0;
$wpdb = new Database();
$wp_version = '6.3';
$user = $cookie = 7;
$request = new Request();
Config::save( $ids );
$previous = $options;
call_user_func( $hooks['admin_menu'] );
Rest::register();
verify( $previous === $options && 4 === count( Mappings::all() ), 'upgrade preserves existing options' );
verify( array( 'Overview', 'Courses', 'Settings', 'Students', 'Enquiries', 'Live Sessions', 'Diagnostics' ) === array_values( $submenus ), 'real pages only' );
Admin::enqueue( 'dashboard' );
verify( empty( $scripts ) && empty( $styles ), 'no other screens' );
Admin::enqueue( 'screen_oac-dashboard' );
verify( 1 === count( $scripts ) && 1 === count( $styles ) && false === strpos( $inline, $credential ), 'scoped assets' );
verify( isset( $routes['POST /webhooks/payment'] ), 'server webhook registered' );
unset( $routes['POST /webhooks/payment'] );
verify( 18 === count( $routes ), 'admin routes include safe enrolment retry, reprocess, single and bulk delete and tag-repair endpoints' );
foreach ( $routes as $route => $definition ) {
	$user = 0;
	verify( status_is( send_request( $route ), 401 ), 'guest ' . $route );
	$user = 7;
	$cookie = 8;
	verify( status_is( send_request( $route ), 401 ), 'cookie ' . $route );
	$cookie = 7;
	$admin = false;
	verify( status_is( send_request( $route ), 403 ), 'role ' . $route );
	$admin = true;
	$request->nonce = '';
	verify( status_is( send_request( $route ), 403 ), 'nonce ' . $route );
	$request->nonce = 'valid';
	$environment = 'development';
	verify( status_is( send_request( $route ), 403 ), 'allowed environment only ' . $route );
	$environment = 'production';
}
verify( status_is( send_request( 'POST /diagnostics/enrolments/{id}/reprocess', revision_body() ), 400 ), 'quarantined reprocess requires explicit confirmation' );
verify( status_is( send_request( 'POST /diagnostics/enrolments/{id}/repair-tags', revision_body() ), 400 ), 'tag repair requires explicit confirmation' );
verify( status_is( send_request( 'POST /diagnostics/enrolments/{id}/delete', revision_body() ), 400 ), 'deleting an order requires explicit confirmation' );
verify( status_is( send_request( 'POST /diagnostics/enrolments/delete', revision_body() ), 400 ), 'bulk deleting orders requires explicit confirmation and IDs' );
$before = $requests;
$overview = send_request( 'GET /overview' );
verify( null === $overview['status']['connection'] && 4 === $overview['total'] && $before === $requests, 'untested, passive dashboard' );
verify( $ids === send_request( 'GET /settings' )['ids'], 'identifiers preserved' );
verify( status_is( send_request( 'PUT /settings', revision_body() + array( 'ids' => $ids + array( 'token' => 'x' ) ) ), 400 ), 'no arbitrary settings' );
verify( status_is( send_request( 'POST /connection', revision_body() + array( 'url' => 'other' ) ), 400 ), 'no URL override' );
verify( status_is( send_request( 'POST /mappings', array() ), 400 ), 'revision required' );
$request->query = array( 'search' => '<b>Course</b>' );
verify( 'Course A (#42)' === send_request( 'GET /posts' )[0]['label'] && in_array( 'draft', $search_args['post_status'], true ) && in_array( 'publish', $search_args['post_status'], true )
	&& 'course' === $search_args['post_type'] && 'Course' === $search_args['s'], 'course selector includes drafts' );
$request->query = array( 'search' => array() );
verify( status_is( send_request( 'GET /posts' ), 400 ), 'bad search' );
$request->query = array();
$fifth['enabled'] = true;
$create = revision_body() + array( 'mapping' => $fifth );
verify( status_is( send_request( 'POST /mappings', $create ), 400 ), 'enabling requires confirmation' );
verify( status_is( send_request( 'POST /mappings', $create + array( 'confirmed' => 'true' ) ), 400 ), 'strict confirmation type' );
$create['confirmed'] = true;
$wpdb->available = false;
verify( status_is( send_request( 'POST /mappings', $create ), 409 ), 'competing writer' );
$wpdb->available = true;
verify( 'saved' === send_request( 'POST /mappings', $create )['result'], 'add course' );
verify( status_is( send_request( 'POST /mappings', $create ), 409 ), 'stale revision' );
$create['revision'] = Operations::revision();
verify( status_is( send_request( 'POST /mappings', $create ), 409 ), 'duplicate' );
verify( status_is( send_request( 'PUT /mappings', $create, 'master' ), 400 ), 'immutable key' );
$post_status = 'draft';
verify( 'saved' === send_request( 'PUT /mappings', $create, 'example5' )['result'] && ! isset( Catalogue::storefront()['example5'] ), 'draft mapping cannot be sold' );
$post_status = 'publish';
verify( 'refreshed' === send_request( 'POST /catalogue/refresh', revision_body() )['result'], 'explicit refresh' );
$listing = send_request( 'GET /catalogue' );
verify( 'Current' === $listing['status']['cache'] && 5 === count( $listing['rows'] ) && 'Course A (#42) · publish' === $listing['rows'][4]['postTitle'], 'cached listing' );
$create['mapping']['enabled'] = false;
verify( 'saved' === send_request( 'PUT /mappings', $create, 'example5' )['result'] && ! isset( Catalogue::read()['courses']['example5'] ), 'update applies locally' );
verify( status_is( send_request( 'DELETE /mappings', revision_body(), 'example5' ), 400 ), 'confirm delete' );
verify( 'saved' === send_request( 'DELETE /mappings', revision_body() + array( 'confirmed' => true ), 'example5' )['result'], 'delete' );
$failure = 429;
verify( status_is( send_request( 'POST /catalogue/refresh', revision_body() ), 429 ), 'rate limit' );
$catalogue_http = static function () use ( $ids ) { return array( 200, json_encode( array( 'location' => array( 'id' => $ids['location_id'] ) ) ) ); };
verify( 'connected' === send_request( 'POST /connection', revision_body() )['result'], 'connection' );
$catalogue_http = static function () use ( $credential ) { return array( 401, $credential ); };
verify( status_is( send_request( 'POST /connection', revision_body() ), 502 ), 'upstream auth failure' );
$diag = send_request( 'GET /diagnostics' );
verify( $diag['status']['connection']['lastSuccess'] && ! $diag['status']['connection']['success'], 'retain verification time on failure' );
verify( false === $diag['paymentWebhook']['processing_health']['cli_execution_eligible']
	&& 'enrolment_disabled' === $diag['paymentWebhook']['processing_health']['blocked_reason'],
	'diagnostics explain disabled enrolment processing without secrets' );
verify( false === strpos( serialize( array( $diag, $listing, $options, $inline ) ), $credential ), 'no token in responses, settings or inline script' );
$checkout = 'https://store.onlineastrologyclasses.com/checkout';
foreach ( array( 'first', 'unchanged' ) as $label ) {
	verify( 'saved' === send_request( 'PUT /settings', revision_body() + array( 'ids' => $ids, 'checkout_url' => $checkout ) )['result'], $label . ' checkout URL save' );
	verify( $checkout === send_request( 'GET /settings' )['checkout_url'], 'settings returns the saved checkout URL' );
}
verify( 'saved' === send_request( 'PUT /settings', revision_body() + array( 'ids' => array( 'location_id' => 'Next', 'store_id' => 'Store' ) ) )['result']
	&& null === send_request( 'GET /overview' )['status']['connection'], 'new location untested' );
define( 'OAC_COMMERCE_LEGACY_ADMIN', true );
$submenus = array();
Admin::register();
verify( empty( $submenus ), 'legacy override disables top-level menu' );
echo "PASS: $checks mock REST and administration checks.\n";
