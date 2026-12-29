<?php
// Render the theme's real course card and login dialog with local catalogue fixtures.
namespace {
	if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) exit( 1 );
	ob_start();
	require __DIR__ . '/course-pages.php';
	ob_end_clean();
	function add_action( ...$args ) {}
	function add_filter( ...$args ) {}
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
	function esc_attr( $s ) { return esc_html( $s ); }
	function esc_url( $s ) { return esc_html( $s ); }
	function __( $s ) { return $s; }
	function esc_html__( $s ) { return esc_html( $s ); }
	function esc_html_e( $s ) { echo esc_html( $s ); }
	function esc_attr_e( $s ) { echo esc_attr( $s ); }
	function get_field( $name, $id ) { return 'course_lesson_count' === $name ? '7 lessons' : ''; }
	function get_theme_file_path( $path ) { return $GLOBALS['theme'] . ltrim( $path, '/' ); }
	function sanitize_key( $key ) { return $key; }
	function get_posts( $args ) { return array_map( static fn( $id ) => (object) array( 'ID' => $id ), array( 42, 43, 44, 45 ) ); }
	function get_post_meta( $id, $key, $single ) { return array( 42 => 'master-of-astrology', 43 => 'predictive-astrologer', 44 => 'professional-astrologer', 45 => 'guru-of-astrology' )[ $id ] ?? ''; }
	function get_header() {}
	function get_footer() {}
	function get_template_part() {}
	function get_the_title( $id ) { return oac_course_data( $id )['name']; }
	function get_permalink( $id ) { return '/courses/test/'; }
	function get_post_type_archive_link( $type ) { return '/our-courses/'; }
	function wp_trim_words( $s, $length ) { return $s; }
	function home_url( $path ) { return $path; }
	function add_query_arg( $arg, $id, $url ) { return $url . '?' . $arg . '=' . $id; }
	$theme = dirname( __DIR__, 2 ) . '/oac-theme/';
	require $theme . 'inc/setup.php';
	require $theme . 'inc/courses.php';
	// The Our Courses page (archive-course.php) also uses the Complete Path helpers.
	defined( 'OBJECT' ) || define( 'OBJECT', 'OBJECT' );
	function get_page_by_path( $slug ) {
		$id = array_search( $slug, array( 42 => 'master-of-astrology', 43 => 'predictive-astrologer', 44 => 'professional-astrologer', 45 => 'guru-of-astrology' ), true );
		return $id ? (object) array( 'ID' => $id ) : null;
	}
	function get_theme_file_uri( $path ) { return '/theme' . $path; }
	function_exists( 'get_option' ) || eval( 'function get_option( $key, $default = false ) { return $default; }' );
	function_exists( 'get_post_type' ) || eval( 'function get_post_type( $id ) { return "course"; }' );
	function_exists( 'get_post_status' ) || eval( 'function get_post_status( $id ) { return "publish"; }' );
	function_exists( 'absint' ) || eval( 'function absint( $v ) { return abs( (int) $v ); }' );
	function_exists( 'get_post_field' ) || eval( 'function get_post_field( $field, $id ) { return ""; }' );
	require $theme . 'inc/complete-path.php';
	// Student details fields (sign-in details step and profile page).
	function get_privacy_policy_url() { return '/privacy-policy/'; }
	function get_pages( $args ) { return array(); }
	function selected( $a, $b ) { if ( (string) $a === (string) $b ) echo ' selected'; }
	function checked( $value ) { if ( $value ) echo ' checked'; }
	function get_current_user_id() { return is_user_logged_in() ? 17 : 0; }
	$products[0]['availableInStore'] = true;
	$products[0]['name'] = 'Master of Astrology';
	$amount = 15499;
	\OAC\Commerce\Catalogue::read( true );
	foreach ( array( 'owned' => 'Continue Learning', 'review' => 'Enrollment under review', 'eligible' => 'oac_post=42' ) as $state => $label ) {
		$temp['oac_account_state_17'] = array( 'predictive' => $state );
		\OAC\Commerce\check( str_contains( oac_course_action( 42 ), $label ), $state );
	}
	if ( isset( $argv[1] ) ) {
		function get_query_var( $key, $default ) { return $GLOBALS['argv'][1]; }
		function nocache_headers() {}
		function is_user_logged_in() { return 'member' === ( $GLOBALS['argv'][2] ?? '' ) || ! in_array( $GLOBALS['argv'][1], array( 'login', 'register', 'cart' ), true ); }
		function wp_get_current_user() { return (object) array( 'ID' => 17, 'roles' => array( 'oac_customer' ), 'first_name' => 'Ananya', 'user_email' => 'student@example.test' ); }
		function do_shortcode( $code ) { return '<section class="oac-cart" data-url="/ajax"></section>'; }
		$temp['oac_account_state_17'] = array( 'predictive' => 'owned', 'professional' => 'eligible' );
		require $theme . 'templates/template-account.php';
		return;
	}
	$guest = true;
	eval( 'function is_user_logged_in() { return false; }' );
	oac_account_auth_markup();
	require $theme . 'archive-course.php';
}