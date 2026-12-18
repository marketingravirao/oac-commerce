<?php
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}
require __DIR__ . '/foundation.php';

function set_transient( $key, $data, $ttl ) {
	$GLOBALS['ttl'] = $ttl;
	$GLOBALS['transients'][ $key ] = $data;
	return true;
}
function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function get_post_type( $id ) { return 42 === $id ? 'course' : 'page'; }
function get_post_status( $id ) { return $GLOBALS['post_status']; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }

function post_form( $action, $key = '', $mapping = array() ) {
	$revision = hash( 'sha256', serialize( array( Config::ids(), Mappings::all() ) ) );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array(
		'oac_catalogue' => $action, 'original' => $key, 'mapping' => $mapping,
		'oac_map_nonce_' . $key => 'oac_mapping_' . $revision . '_' . $key,
		'oac_refresh_nonce' => 'oac_refresh_' . $revision,
	);
}

$checks = $requests = 0;
$log_path = tempnam( sys_get_temp_dir(), 'oac' );
verify( false !== $log_path && false !== ini_set( 'error_log', $log_path ), 'isolated PHP error log' );
register_shutdown_function( static function () use ( $log_path ) {
	unlink( $log_path );
} );
ini_set( 'log_errors', '1' );
error_log( 'OAC fixture log check' );
$post_status = 'publish';
$ids = array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => 'lV7Zrt0I7DdKpdWx34R3' );
Config::save( $ids );
$seeds = Mappings::all();
verify( array( 'predictive', 'professional', 'master', 'guru' ) === array_keys( $seeds ), 'four seed rows' );
verify( array(
	'predictive' => 'oac-enrolled-predictive',
	'professional' => 'oac-enrolled-professional',
	'master' => 'oac-enrolled-master-astrologer',
	'guru' => 'oac-enrolled-guru',
) === array_map( array( Mappings::class, 'effective_tag' ), $seeds ), 'stable-key enrolment tags preserve the verified Master override' );
verify( array( 'master' => 'master_of_astrology' ) === array_filter( array_column( $seeds, 'enum', 'key' ) ), 'only confirmed enum' );
$legacy_rows = $seeds;
foreach ( $legacy_rows as &$legacy_row ) {
	unset( $legacy_row['duration'], $legacy_row['tag'] );
}
unset( $legacy_row );
$options[ Mappings::option() ] = $legacy_rows;
$normalized_rows = Mappings::all();
verify( '180' === $normalized_rows['master']['duration'] && '' === $normalized_rows['master']['tag'], 'legacy fields default on read' );
verify( 'oac-enrolled-master' === Mappings::effective_tag( $normalized_rows['master'] ), 'legacy empty tag uses stable-key default without migration' );
verify( $legacy_rows === $options[ Mappings::option() ], 'legacy option remains unchanged' );
unset( $options[ Mappings::option() ] );
$products = $prices = $history = array();
$failure = '';
$catalogue_http = function ( $url, $args ) use ( &$products, &$prices, &$history, &$failure, $ids, $credential ) {
	$parts = parse_url( $url );
	parse_str( $parts['query'], $query );
	$path = $parts['path'];
	$offset = (int) $query['offset'];
	$history[] = array( $path, $offset );
	if ( 'services.leadconnectorhq.com' !== $parts['host'] || 'https' !== $parts['scheme']
		|| 'v3' !== $args['headers']['Version'] || 'Bearer ' . $credential !== $args['headers']['Authorization']
		|| $ids['location_id'] !== $query['locationId'] || '50' !== $query['limit']
		|| false !== strpos( $url, $credential ) || 0 !== $args['redirection'] || ! $args['sslverify'] ) {
		verify( false, 'request contract' );
	}
	if ( '/products/' === $path ) {
		if ( $ids['store_id'] !== $query['storeId'] || 'true' !== $query['includedInStore'] ) {
			verify( false, 'store filters' );
		}
		$field = 'products';
		$items = $products;
	} else {
		if ( ! preg_match( '~^/products/([a-f0-9]{24})/price$~D', $path, $m ) ) {
			verify( false, 'unexpected price route' );
		}
		$field = 'prices';
		$items = $prices[ $m[1] ];
	}
	if ( is_int( $failure ) && 'prices' === $field ) {
		return array( $failure, $credential );
	}
	if ( 'network' === $failure ) {
		return new \Exception( $credential );
	}
	if ( 'malformed' === $failure ) {
		return array( 200, '{' );
	}
	$total = count( $items );
	$list = array_slice( array_values( $items ), $offset, 50 );
	if ( $offset ) {
		if ( 'repeat' === $failure ) {
			$list = array( reset( $items ) );
		} elseif ( 'empty' === $failure ) {
			$list = array();
		} elseif ( 'drift' === $failure ) {
			++$total;
		}
	}
	$body = array( $field => $list, 'total' => 'products' === $field ? array( array( 'total' => $total ) ) : $total );
	if ( 'leak' === $failure ) {
		$body['debug'] = $credential;
	}
	if ( 'no_total' === $failure ) {
		unset( $body['total'] );
	}
	return array( 200, json_encode( $body ) );
};

$_SERVER['REQUEST_METHOD'] = 'GET';
verify( false !== strpos( render_page(), 'Refresh catalogue' ) && 0 === $requests, 'passive admin GET' );
post_form( 'refresh' );
$admin = false;
verify( 'denied' === render_page() && 'blocked' === Catalogue::read( true )['error'], 'unauthorized refresh' );
verify( 'blocked' === Mappings::change( 'master', $seeds['master'] ), 'unauthorized write' );
$admin = true;
$environment = 'development';
verify( false === strpos( render_page(), '<form' ) && 'blocked' === GHL_API::products(), 'environment gate' );
$environment = 'production';
unset( $_POST['oac_refresh_nonce'] );
verify( 'nonce' === render_page() && 0 === $requests, 'refresh nonce' );
post_form( 'save', 'master', $seeds['master'] );
$_POST['oac_map_nonce_master'] = 'wrong';
verify( 'nonce' === render_page() && $seeds === Mappings::all(), 'mapping nonce' );

$fifth = array(
	'key' => 'example5', 'name' => 'Test course', 'post' => '42',
	'product' => str_repeat( 'a', 24 ), 'price' => str_repeat( 'b', 24 ),
	'lms' => '11111111-2222-4333-8444-555555555555', 'offer' => '11111111-2222-4333-8444-666666666666',
	'duration' => '180', 'tag' => 'oac-example5', 'enum' => 'fixture_only', 'enabled' => '1',
);
verify( '180' === $seeds['master']['duration'] && 'oac-enrolled-master-astrologer' === $seeds['master']['tag'], 'verified Master enrolment defaults' );
verify( '180' === $seeds['predictive']['duration'] && '' === $seeds['predictive']['tag'], 'unverified legacy tag left blank' );
foreach ( array( 'post' => '3', 'key' => 'bad key', 'product' => '../', 'price' => array(), 'lms' => '', 'offer' => 'xyz', 'enum' => '', 'name' => '' ) as $field => $value ) {
	verify( 'invalid' === Mappings::change( '', array_replace( $fifth, array( $field => $value ) ) ), 'invalid ' . $field );
}
foreach ( array( 'duration' => '0', 'duration_too_long' => '3651', 'tag' => 'unsafe tag' ) as $field => $value ) {
	$field = 'duration_too_long' === $field ? 'duration' : $field;
	verify( 'invalid' === Mappings::change( '', array_replace( $fifth, array( $field => $value ) ) ), 'invalid ' . $field );
}
verify( 'duplicate' === Mappings::change( '', array_replace( $fifth, array( 'price' => $seeds['master']['price'] ) ) ), 'duplicate price' );
verify( 'invalid' === Mappings::change( 'master', $fifth ), 'stable key' );
post_form( 'save', '', $fifth );
verify( false !== strpos( render_page(), 'Mappings saved' ) && 5 === count( Mappings::all() ), 'fifth course via form' );
verify( 'nonce' === render_page(), 'stale form blocked' );
$amounts = array( 9999, 12999, 15499, 20999, 123.45 );
$master = $seeds['master']['product'];
for ( $i = 0; $i < 100; ++$i ) {
	$products[] = array( '_id' => 'unmapped' . $i );
	$prices[ $master ][] = array( '_id' => 'unmapped' . $i );
}
foreach ( Mappings::all() as $key => $row ) {
	$id = $row['product'];
	$products[ $id ] = array(
		'_id' => $id, 'name' => $key, 'locationId' => $ids['location_id'], 'hasPrices' => false,
		'productType' => 'DIGITAL', 'availableInStore' => true, 'userId' => 'private',
	);
	$prices[ $id ]['mapped'] = array(
		'_id' => $row['price'], 'name' => $key, 'product' => $id, 'type' => 'one_time',
		'currency' => 'INR', 'amount' => array_shift( $amounts ),
	);
}
post_form( 'refresh' );
$html = render_page();
$data = Catalogue::read();
verify( false !== strpos( $html, 'INR 123.45' ) && isset( $options[ Catalogue::option() ] ), 'manual sync persisted' );
verify( array( 999900, 1299900, 1549900, 2099900, 12345 ) === array_column( $data['preview'], 'amount_minor' ), 'five quotes, hasPrices ignored' );
verify( array( 'example5' ) === array_keys( $data['courses'] ) && 'INR' === $data['courses']['example5']['currency'], 'only enabled mapped courses' );
verify( in_array( array( '/products/', 100 ), $history, true ) && in_array( array( '/products/' . $master . '/price', 100 ), $history, true ), 'three pages of each type' );
verify( 10 === $requests, 'no calls for unmapped products or cached reads' );
verify( ! isset( GHL_API::products()[ $master ]->userId ), 'exclude unrelated API fields' );
$post_status = 'draft';
verify( empty( Catalogue::read()['courses'] ), 'revalidate WP course on cache hit' );
$post_status = 'publish';
$options[ Catalogue::option() ]['time'] -= 86400;
verify( isset( Catalogue::read()['time'] ), 'persistent snapshot' );
foreach ( $seeds as $key => $row ) {
	$row['enabled'] = '1';
	if ( ! $row['enum'] ) {
		verify( 'invalid' === Mappings::change( $key, $row ), 'unknown enum cannot enable' );
		$row['enum'] = 'mock_' . $key;
	}
	verify( 'saved' === Mappings::change( $key, $row ), 'enable fixture' );
}
verify( 5 === count( Catalogue::read( true )['courses'] ), 'five enabled fixture mappings' );
post_form( 'save', 'example5', array_replace( $fifth, array( 'enabled' => '0' ) ) );
render_page();
verify( isset( Catalogue::read()['time'] ) && ! isset( Catalogue::read()['courses']['example5'] ), 'mapping applied locally' );
post_form( 'save', 'example5', $fifth );
render_page();
verify( 5 === count( Catalogue::read( true )['courses'] ), 're-enable course through form' );
$prices[ $master ]['mapped']['amount'] = 15000.01;
verify( 1549900 === Catalogue::read()['courses']['master']['amount_minor'], 'bounded cache hit' );
verify( 1500001 === Catalogue::read( true )['courses']['master']['amount_minor'], 'changed amount on refresh' );
function verify_master_excluded( $label ) {
	$result = Catalogue::read( true );
	verify( ! isset( $result['error'] ) && ! isset( $result['preview']['master'] )
		&& ! isset( $result['courses']['master'] ) && 4 === count( $result['courses'] )
		&& 12345 === $result['courses']['example5']['amount_minor'], $label );
}

foreach ( array( 'products', 'prices' ) as $kind ) {
	$base = 'products' === $kind ? $products[ $master ] : $prices[ $master ]['mapped'];
	$cases = array( 'isActive' => false, 'deleted' => true, 'isDeleted' => true, 'status' => 'inactive', 'locationId' => 'wrong', 'name' => '' );
	$cases += 'products' === $kind ? array( 'availableInStore' => false, 'productType' => 'PHYSICAL' )
		: array( 'type' => 'recurring', 'currency' => 'USD', 'product' => 'wrong', 'trackInventory' => true );
	foreach ( $cases as $field => $value ) {
		$bad = array_replace( $base, array( $field => $value ) );
		if ( 'products' === $kind ) {
			$products[ $master ] = $bad;
		} else {
			$prices[ $master ]['mapped'] = $bad;
		}
		verify_master_excluded( "$kind reject $field" );
	}
	if ( 'products' === $kind ) {
		unset( $products[ $master ] );
	} else {
		unset( $prices[ $master ]['mapped'] );
	}
	verify_master_excluded( "missing $kind" );
	if ( 'products' === $kind ) {
		$products[ $master ] = $base;
	} else {
		$prices[ $master ]['mapped'] = $base;
	}
}
verify( 1 === Catalogue::minor( 0.01 ) && 1005 === Catalogue::minor( '10.05' ) && 2900 === Catalogue::minor( 29 ), 'paise precision' );
foreach ( array( 0, -1, 0.001, '1e2', '12.999', null, true, PHP_INT_MAX ) as $bad ) {
	verify( null === Catalogue::minor( $bad ), 'invalid amount' );
}
foreach ( array( 401, 403, 404, 429, 500, 'network', 'malformed', 'repeat', 'empty', 'drift', 'no_total', 'leak' ) as $failure ) {
	$scenario = $failure;
	$failure = '';
	$warm = Catalogue::read( true );
	verify( 5 === count( $warm['courses'] ) && 5 === count( Catalogue::read()['courses'] ), "warm snapshot before $scenario" );
	$failure = $scenario;
	post_form( 'refresh' );
	$html = render_page();
	verify( false === strpos( $html, $credential ) && false === strpos( $html, 'INR ' ) && false !== strpos( $html, 'role="alert"' ), "safe error $failure" );
	verify( $warm === Catalogue::read() && false === strpos( serialize( $options ), $credential ), "preserved snapshot $failure" );
}
verify( 'malformed' === GHL_API::products(), 'reflected credential rejected by client' );
$log = file_get_contents( $log_path );
verify( false !== strpos( $log, 'OAC fixture log check' ) && false === strpos( $log, $credential ), 'credential excluded from PHP error log' );
$failure = '';
post_form( 'remove', 'example5', $fifth );
$_POST['confirm_remove'] = '1';
$_POST['oac_map_nonce_example5'] = $_POST['oac_refresh_nonce'];
$before = $requests;
verify( 'nonce' === render_page() && isset( Mappings::all()['example5'] ) && $before === $requests, 'refresh nonce cannot remove a course' );
post_form( 'remove', 'example5', $fifth );
render_page();
verify( isset( Mappings::all()['example5'] ), 'removal requires confirmation' );
$_POST['confirm_remove'] = '1';
render_page();
verify( 4 === count( Mappings::all() ) && isset( Catalogue::read()['time'] ), 'remove retains snapshot' );
Config::save( array( 'location_id' => 'Other', 'store_id' => 'Other' ) );
verify( array() === Mappings::all(), 'isolate location and store' );
echo "PASS: $checks catalogue checks using fixtures only.\n";
