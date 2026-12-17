<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) exit( 1 );
require __DIR__ . '/sync.php';
require __DIR__ . '/../includes/class-course-pages.php';

function post_type_exists( $type ) { return 'course' === $type; }
function wp_slash( $data ) { return $data; }
function wp_insert_post( $data, $error ) {
	$GLOBALS['created'][] = $data;
	return 43;
}
function get_posts( $query ) {
	if ( isset( $query['meta_query'][1] ) && 'predictive-astrologer' === $query['meta_query'][1]['value'] ) {
		return array( 42 );
	}
	return array();
}
function sanitize_textarea_field( $text ) { return strip_tags( $text ); }
function esc_url_raw( $url, $protocols ) { return $url; }

$admin = true;
$checks = 0;
$rows['predictive']['post'] = '';
$db[ Mappings::option() ] = $rows;
$products[0]['name'] = 'Updated name';
$products[0]['description'] = '<p>Course summary</p>';
$products[0]['image'] = 'https://example.org/cover.jpg';
$prices[ $products[0]['_id'] ]['compareAtPrice'] = 150;
$statuses[43] = 'draft';
$created = array();
$first = Catalogue::read( true );
check( '42' === Mappings::all()['predictive']['post'], 'existing importer post linked' );
check( '43' === Mappings::all()['professional']['post'] && 'draft' === $created[0]['post_status'], 'new product gets draft' );
check( ! isset( $first['courses']['professional'] ), 'draft not available' );
check( 'Updated name' === Catalogue::storefront()['predictive']['name'], 'cart uses GHL name' );
$count = $calls;
$data = Course_Pages::details( 42 );
check( $data['available'] && 'Course summary' === $data['description'] && 15000 === $data['compare_minor'], 'read-only product fields' );
check( $data['image'] === $products[0]['image'] && $count === $calls, 'cached cover' );
$statuses[43] = 'publish';
check( Course_Pages::details( 43 )['available'], 'publishing unlocks an enabled course' );
$products[0]['availableInStore'] = false;
Catalogue::read( true );
check( ! Course_Pages::details( 42 )['available'] && 1 === count( $created ), 'disabled product and no duplicate posts' );
echo "PASS: $checks course page checks\n";
