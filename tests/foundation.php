<?php
// Standalone CLI tests. Namespaced doubles isolate WordPress, credentials and HTTP.
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}
if ( defined( 'ABSPATH' ) || defined( 'OAC_GHL_TOKEN' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );

function verify( $condition, $label ) {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$checks;
}

class Database {
	public $options = 'test_options';
	public $available = true;
	public $releases = 0;
	public function prepare( $sql, $name ) { return $sql; }
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			++$this->releases;
			return 1;
		}
		return (int) $this->available;
	}
}
$wpdb = new Database();
function wp_cache_delete( $key, $group ) {}
function post_type_exists( $type ) { return ! empty( $GLOBALS['course_pages'] ); }
function is_admin() { return true; }
function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['filters'][ $hook ] = $callback; }
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function add_menu_page( ...$args ) { $GLOBALS['menus'][] = $args; }
function add_submenu_page( $parent, $title, $name, $cap, $slug, $callback ) {
	$GLOBALS['submenus'][ $slug ] = $name;
	return 'screen_' . $slug;
}
function add_options_page( $title, $menu, $cap, $slug, $callback ) {
	verify( 'manage_options' === $cap && is_callable( $callback ), 'settings registration' );
}
function current_user_can( $cap ) { return 'manage_options' === $cap && $GLOBALS['admin']; }
function wp_get_environment_type() { return $GLOBALS['environment']; }
function is_ssl() { return $GLOBALS['ssl']; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload ) {
	// Like WordPress: an unchanged value is not written and returns false.
	if ( array_key_exists( $key, $GLOBALS['options'] ) && $GLOBALS['options'][ $key ] === $value ) {
		return false;
	}
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function getenv( $key ) { return 'OAC_GHL_TOKEN' === $key ? $GLOBALS['credential'] : false; }
function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); }
function wp_unslash( $input ) { return $input; }
function wp_die( $message ) { throw new \RuntimeException( 'denied' ); }
function check_admin_referer( $action, $field ) {
	if ( ( $_POST[ $field ] ?? '' ) !== $action ) {
		throw new \RuntimeException( 'nonce' );
	}
}
function wp_nonce_field( $action, $name, $referer ) {}
function submit_button( $text, $type = '' ) {
	echo '<button type="submit">' . esc_html( $text ) . '</button>';
}
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html( $value ) { return esc_attr( $value ); }
function wp_safe_remote_get( $url, $args ) {
	global $requests, $response, $credential;
	++$requests;
	if ( isset( $GLOBALS['catalogue_http'] ) ) {
		return $GLOBALS['catalogue_http']( $url, $args );
	}
	verify( 'https://services.leadconnectorhq.com/locations/Loc123' === $url, 'fixed destination and saved ID' );
	verify( 10 === $args['timeout'] && 0 === $args['redirection'] && true === $args['sslverify'], 'transport options' );
	verify( '2021-07-28' === $args['headers']['Version'] && 'Bearer ' . $credential === $args['headers']['Authorization'], 'location headers' );
	if ( 'throw' === $response ) {
		throw new \RuntimeException( $credential );
	}
	return $response;
}
function is_wp_error( $value ) { return $value instanceof \Exception; }
function wp_remote_retrieve_response_code( $response ) { return $response[0]; }
function wp_remote_retrieve_body( $response ) { return $response[1]; }

function render_page() {
	ob_start();
	try {
		if ( isset( $GLOBALS['catalogue_http'] ) ) {
			Catalogue_Admin::render();
		} else {
			Settings::render();
		}
		return ob_get_contents();
	} catch ( \RuntimeException $error ) {
		return $error->getMessage();
	} finally {
		ob_end_clean();
	}
}

$checks = $requests = 0;
$admin = $ssl = true;
$environment = 'production';
$host = 'onlineastrologyclasses.com';
$options = array( 'home' => 'https://' . $host, 'siteurl' => 'https://' . $host . '/wp' );
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['REQUEST_METHOD'] = 'GET';
$credential = false;
require dirname( __DIR__ ) . '/oac-commerce.php';
verify( is_callable( $filters['show_admin_bar'] ), 'front-end toolbar filter registered' );
Settings::register(); // Exercise the preserved PHP fallback even with a production build.
$html = render_page();
verify( false !== strpos( $html, 'Save identifiers' ) && false !== strpos( $html, 'Test saved location' ), 'both settings actions visible' );
verify( 0 === $requests && ! isset( $options['oac_commerce_ids'] ), 'passive GET' );
verify( 'invalid' === GHL_API::test_location(), 'empty location' );

$ids = array( 'location_id' => 'Loc123', 'store_id' => 'Store456' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array( 'oac_action' => 'save', 'oac_ids' => $ids + array( 'token' => 'discard' ) );
verify( 'nonce' === render_page() && empty( Config::ids()['location_id'] ), 'missing save nonce' );
$_POST['oac_nonce'] = 'oac_commerce_save';
$admin = false;
verify( 'denied' === render_page() && 'blocked' === GHL_API::test_location(), 'capability' );
$admin = true;
foreach ( array( 'local', 'development' ) as $blocked_environment ) {
	$environment = $blocked_environment;
	verify( false === strpos( render_page(), '<form' ) && 'blocked' === GHL_API::test_location(), $blocked_environment . ' environment blocked' );
}
$environment = 'staging';
$staging_host = 'staging.onlineastrologyclasses.com';
$options['home'] = 'https://' . $staging_host;
$options['siteurl'] = 'https://' . $staging_host . '/wp';
$_SERVER['HTTP_HOST'] = $staging_host;
verify( Config::active() && 'https://' . $staging_host === Config::origin(), 'staging site with its own host allowed' );
$_SERVER['HTTP_HOST'] = $host;
verify( ! Config::active(), 'request host must match the configured site' );
$options['home'] = 'https://' . $host;
$options['siteurl'] = 'https://' . $host . '/wp';
$environment = 'production';
verify( Config::active() && 'https://' . $host === Config::origin() && $host === Config::host(), 'live production site allowed' );
$ssl = false;
verify( ! Config::active() && ! Config::enrolment_execution_context(), 'HTTP without SSL is blocked' );
$ssl = true;
$_SERVER['HTTP_HOST'] = $host . '.example.org';
verify( ! Config::active() && ! Config::enrolment_execution_context(), 'host suffix blocked' );
$_SERVER['HTTP_HOST'] = $host;
$options['home'] = 'https://example.org';
verify( ! Config::active() && '' === Config::origin(), 'home and site address on different hosts blocked' );
$options['home'] = 'https://' . $host;
verify( ! Config::enrolment_processing() && 'enrolment_disabled' === Config::enrolment_block_reason(),
	'missing enrolment flags keep processing disabled with an explicit reason' );
foreach ( array( 'http://' . $host, 'https://' . $host . ':8443', 'https://example.org', 'https://user@' . $host ) as $url ) {
	$options['siteurl'] = $url;
	verify( 'blocked' === Config::save( $ids ) && 'blocked' === GHL_API::test_location(), 'unsafe site URL rejected' );
}
$options['siteurl'] = 'https://' . $host . '/wp';
verify( false !== strpos( render_page(), 'Identifiers saved' ) && $ids === $options['oac_commerce_ids'], 'allowlisted save' );
foreach ( array(
	'https://app.onlineastrologyclasses.com/preview/checkout',
	'https://store.onlineastrologyclasses.com/',
) as $checkout_url ) {
	verify( 'saved' === Config::save_checkout_url( $checkout_url ), 'allowlisted checkout URL' );
	verify( 'saved' === Config::save_checkout_url( $checkout_url ), 'unchanged checkout URL saves' );
	verify( $checkout_url === Config::checkout_url(), 'validated checkout URL retained' );
	verify( 'https://' . parse_url( $checkout_url, PHP_URL_HOST ) === Config::checkout_origin(), 'exact checkout origin derived' );
}
foreach ( array(
	'http://store.onlineastrologyclasses.com/',
	'https://evil.onlineastrologyclasses.com/',
	'https://store.onlineastrologyclasses.com.evil.example/',
	'https://store.onlineastrologyclasses.com:8443/',
	'https://user@store.onlineastrologyclasses.com/',
	'https://store.onlineastrologyclasses.com/#fragment',
	'javascript://store.onlineastrologyclasses.com/',
) as $checkout_url ) {
	verify( 'invalid' === Config::save_checkout_url( $checkout_url ), 'reject invalid checkout URL' );
}
foreach ( array( '../elsewhere', array(), '', "Loc\n" ) as $invalid ) {
	verify( 'invalid' === Config::save( array( 'location_id' => $invalid, 'store_id' => '' ) ) && Config::ids() === $ids, 'reject invalid ID' );
}
$_POST['oac_action'] = 'test';
verify( 'nonce' === render_page(), 'separate test nonce' );
verify( 'credential' === GHL_API::test_location(), 'missing credential' );
$credential = "fake\r\nx: bad";
verify( 'credential' === GHL_API::test_location() && 0 === $requests, 'invalid credential, no network attempts' );
$credential = 'fake-' . bin2hex( random_bytes( 12 ) );
$_POST['oac_nonce'] = 'oac_commerce_test';
$_POST['oac_ids']['location_id'] = 'Ignored';
$response = array( 200, '{"location":{"id":"Loc123"}}' );
verify( false !== strpos( render_page(), 'Connection verified' ) && 1 === $requests, 'matching location' );
foreach ( array( 301 => 'unexpected', 400 => 'unexpected', 401 => 'unauthorized', 403 => 'forbidden',
	404 => 'missing', 408 => 'transport', 429 => 'limited', 500 => 'unavailable', 504 => 'transport' ) as $code => $expected ) {
	$response = array( $code, $credential );
	verify( $expected === GHL_API::test_location(), "HTTP $code" );
}
foreach ( array( '{', '{}', '{"location":{"id":42}}' ) as $body ) {
	$response = array( 200, $body );
	verify( 'malformed' === GHL_API::test_location(), 'invalid response' );
}
$response = array( 200, '{"location":{"id":"Other"}}' );
verify( 'mismatch' === GHL_API::test_location(), 'wrong location' );
foreach ( array( new \Exception( $credential ), 'throw', array( 403, $credential ) ) as $response ) {
	$html = render_page();
	verify( false !== strpos( $html, 'notice-error' ) && false === strpos( $html, $credential ), 'redacted failure' );
}
echo "PASS: $checks checks using WordPress doubles only.\n";
