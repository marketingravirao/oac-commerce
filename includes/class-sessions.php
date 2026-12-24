<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Live sessions on Zoom: dated sessions with Dr. Ravi Rao, entered under OAC Commerce → Live Sessions
 * and shown in the calendar on the Our Courses page (theme: template-parts/sections/courses/sessions.php).
 *
 * The Zoom link is never printed into the page. The calendar asks for it with GET sessions/join, which gives
 * it only when the session's "When to show the Zoom link" setting allows it at that moment.
 */
final class Sessions {
	public const POST_TYPE = 'oac_session';
	private const META = '_oac_session';
	private const START = '_oac_session_start';
	private const END = '_oac_session_end';
	/** The link opens this long before the start, for sessions set to "30 minutes before". */
	public const EARLY = 30 * MINUTE_IN_SECONDS;
	private const LIST_LIMIT = 500;

	public const KINDS = array(
		'class'    => 'Live class',
		'qa'       => 'Questions and answers',
		'workshop' => 'Workshop',
		'reading'  => 'Chart reading',
		'intro'    => 'Introductory session',
	);
	public const AUDIENCES = array(
		'everyone' => 'Open to everyone',
		'students' => 'For enrolled students',
	);
	public const LINK_MODES = array(
		'before'  => 'From 30 minutes before the start',
		'always'  => 'As soon as the session is published',
		'private' => 'Never on the website (we send it ourselves)',
	);
	public const STATUSES = array(
		'scheduled' => 'Published',
		'cancelled' => 'Cancelled',
		'draft'     => 'Draft',
	);
	public const LANGUAGES = array( 'English', 'Hindi', 'Gujarati', 'Telugu', 'Sanskrit' );
	public const DURATIONS = array( 30, 45, 60, 75, 90, 120, 150, 180 );

	public static function register(): void {
		register_post_type( self::POST_TYPE, array(
			'labels'       => array( 'name' => 'Live sessions', 'singular_name' => 'Live session' ),
			'public'       => false,
			'show_ui'      => false, // Edited on the OAC Commerce → Live Sessions page.
			'show_in_rest' => false,
			'rewrite'      => false,
			'query_var'    => false,
		) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	// ---------------------------------------------------------------- Checking what the admin entered

	/** Clean and check a session from the admin form. Returns the clean session, or field => message. */
	public static function clean( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$text = static function ( $key, $max ) use ( $input ) {
			$value = $input[ $key ] ?? '';
			if ( ! is_string( $value ) ) {
				return '';
			}
			$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
			$value = preg_replace( '/[^\P{C}\n]/u', '', $value ) ?? '';
			$value = trim( preg_replace( "/\n{3,}/", "\n\n", $value ) ?? '' );
			return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
		};
		$length = static function ( $value ) {
			return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
		};
		$out = array(
			'title'       => preg_replace( '/\s+/', ' ', $text( 'title', 200 ) ),
			'kind'        => $text( 'kind', 20 ),
			'audience'    => $text( 'audience', 20 ),
			'course'      => is_int( $input['course'] ?? null ) ? $input['course'] : ( ctype_digit( (string) ( $input['course'] ?? '' ) ) ? (int) $input['course'] : 0 ),
			'language'    => $text( 'language', 20 ),
			'host'        => preg_replace( '/\s+/', ' ', $text( 'host', 120 ) ),
			'description' => $text( 'description', 2000 ),
			'date'        => $text( 'date', 10 ),
			'time'        => $text( 'time', 5 ),
			'timezone'    => $text( 'timezone', 64 ),
			'duration'    => is_numeric( $input['duration'] ?? null ) ? (int) $input['duration'] : 0,
			'zoom_url'    => $text( 'zoom_url', 600 ),
			'meeting_id'  => preg_replace( '/\s+/', ' ', $text( 'meeting_id', 40 ) ),
			'passcode'    => $text( 'passcode', 40 ),
			'link_mode'   => $text( 'link_mode', 20 ),
			'status'      => $text( 'status', 20 ),
		);
		$errors = array();
		if ( $length( $out['title'] ) < 3 || $length( $out['title'] ) > 120 ) {
			$errors['title'] = 'Enter a title of 3 to 120 characters.';
		}
		foreach ( array( 'kind' => self::KINDS, 'audience' => self::AUDIENCES, 'link_mode' => self::LINK_MODES, 'status' => self::STATUSES ) as $key => $choices ) {
			if ( ! isset( $choices[ $out[ $key ] ] ) ) {
				$errors[ $key ] = 'Choose one of the options.';
			}
		}
		if ( ! in_array( $out['language'], self::LANGUAGES, true ) ) {
			$errors['language'] = 'Choose one of the languages.';
		}
		if ( '' === $out['host'] ) {
			$out['host'] = 'Dr. Ravi Rao';
		}
		if ( $length( $out['host'] ) > 80 ) {
			$errors['host'] = 'Keep the name under 80 characters.';
		}
		if ( $length( $out['description'] ) > 1500 ) {
			$errors['description'] = 'Keep the description under 1,500 characters.';
		}
		if ( $out['course'] < 0 || ( $out['course'] && ! isset( self::courses()[ $out['course'] ] ) ) ) {
			$errors['course'] = 'Choose a course from the list, or "All levels".';
		}
		$date = \DateTime::createFromFormat( '!Y-m-d', $out['date'] );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $out['date'] ) {
			$errors['date'] = 'Choose a date.';
		}
		if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/D', $out['time'] ) ) {
			$errors['time'] = 'Enter the start time, for example 19:00.';
		}
		if ( ! in_array( $out['timezone'], timezone_identifiers_list(), true ) ) {
			$errors['timezone'] = 'Choose a time zone.';
		}
		if ( $out['duration'] < 15 || $out['duration'] > 480 ) {
			$errors['duration'] = 'Enter a length between 15 minutes and 8 hours.';
		}
		$needs_link = 'private' !== $out['link_mode'] && 'scheduled' === $out['status'];
		if ( '' !== $out['zoom_url'] || $needs_link ) {
			if ( '' === $out['zoom_url'] ) {
				$errors['zoom_url'] = 'Paste the Zoom link, or choose "Never on the website" under "When to show the Zoom link".';
			} elseif ( ! self::zoom_url( $out['zoom_url'] ) ) {
				$errors['zoom_url'] = 'Paste the full Zoom invitation link. It starts with https:// and is on zoom.us or zoom.com.';
			}
		}
		if ( '' !== $out['meeting_id'] && ! preg_match( '/^\d[\d ]{7,15}\d$/D', $out['meeting_id'] ) ) {
			$errors['meeting_id'] = 'Use the 9 to 11 digit meeting ID, spaces allowed.';
		}
		if ( $errors ) {
			return array( 'errors' => $errors );
		}
		$times = self::times( $out );
		if ( ! $times ) {
			return array( 'errors' => array( 'time' => 'This time does not exist on that date in the chosen time zone.' ) );
		}
		return array( 'session' => $out, 'start' => $times[0], 'end' => $times[1] );
	}

	/** A Zoom meeting or webinar link: https on zoom.us or zoom.com (or one of their subdomains). */
	public static function zoom_url( string $url ): bool {
		if ( strlen( $url ) > 600 || preg_match( '/\s/', $url ) ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] ?? '' );
		return (bool) preg_match( '/^([a-z0-9-]+\.)*zoom\.(us|com)$/D', $host ) && '' !== trim( $parts['path'] ?? '', '/' );
	}

	/** Start and end as Unix times, from the date and time in the session's own time zone. */
	public static function times( array $session ): ?array {
		try {
			$zone = new \DateTimeZone( $session['timezone'] );
			$start = new \DateTimeImmutable( $session['date'] . ' ' . $session['time'], $zone );
		} catch ( \Exception $e ) {
			return null;
		}
		// A time skipped by a clock change (e.g. 02:30 on the spring change) moves; refuse it.
		if ( $start->format( 'Y-m-d H:i' ) !== $session['date'] . ' ' . $session['time'] ) {
			return null;
		}
		$at = $start->getTimestamp();
		return array( $at, $at + (int) $session['duration'] * MINUTE_IN_SECONDS );
	}

	/** Published course pages, for "Which course is it about?": id => title. */
	public static function courses(): array {
		static $courses = null;
		if ( null === $courses ) {
			$courses = array();
			foreach ( get_posts( array( 'post_type' => 'course', 'post_status' => 'publish', 'posts_per_page' => 50, 'orderby' => 'menu_order title', 'order' => 'ASC', 'no_found_rows' => true ) ) as $post ) {
				$courses[ (int) $post->ID ] = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
			}
		}
		return $courses;
	}

	// ---------------------------------------------------------------- Reading

	private static function read( int $id ): ?array {
		if ( self::POST_TYPE !== get_post_type( $id ) ) {
			return null;
		}
		$session = get_post_meta( $id, self::META, true );
		return is_array( $session ) ? $session : null;
	}

	private static function posts( array $query = array() ): array {
		return get_posts( $query + array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => self::LIST_LIMIT,
			'meta_key'       => self::START,
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		) );
	}

	/** Whether the Zoom link may be given out now. */
	public static function link_open( array $session, int $start, int $end, int $now ): bool {
		if ( 'scheduled' !== ( $session['status'] ?? '' ) || '' === ( $session['zoom_url'] ?? '' ) || $now > $end ) {
			return false;
		}
		$mode = $session['link_mode'] ?? '';
		return 'always' === $mode || ( 'before' === $mode && $now >= $start - self::EARLY );
	}

	/**
	 * Sessions for the calendar on the website: published and cancelled ones, from 92 days ago on.
	 * No Zoom link, meeting ID or passcode: the calendar asks for those with sessions/join.
	 */
	public static function calendar(): array {
		$now = time();
		$courses = self::courses();
		$out = array();
		foreach ( self::posts( array( 'meta_query' => array( array( 'key' => self::END, 'value' => $now - 92 * DAY_IN_SECONDS, 'compare' => '>=', 'type' => 'NUMERIC' ) ) ) ) as $post ) {
			$id = (int) $post->ID;
			$session = self::read( $id );
			if ( ! $session || 'draft' === $session['status'] ) {
				continue;
			}
			$start = (int) get_post_meta( $id, self::START, true );
			$end = (int) get_post_meta( $id, self::END, true );
			$out[] = array(
				'id'          => $id,
				'title'       => $session['title'],
				'kind'        => self::KINDS[ $session['kind'] ] ?? '',
				'audience'    => $session['audience'],
				'course'      => $courses[ $session['course'] ] ?? '',
				'language'    => $session['language'],
				'host'        => $session['host'],
				'description' => $session['description'],
				'start'       => $start,
				'end'         => $end,
				'duration'    => (int) $session['duration'],
				'timezone'    => $session['timezone'],
				'link'        => 'scheduled' === $session['status'] ? $session['link_mode'] : 'none',
				'cancelled'   => 'cancelled' === $session['status'],
			);
		}
		return $out;
	}

	// ---------------------------------------------------------------- REST

	public static function routes(): void {
		$admin = array(
			'sessions'                   => array( 'GET' => 'list', 'POST' => 'create' ),
			'sessions/(?P<id>\d{1,10})' => array( 'PUT' => 'update', 'DELETE' => 'delete' ),
		);
		foreach ( $admin as $path => $methods ) {
			foreach ( $methods as $method => $callback ) {
				register_rest_route( Rest::NS, '/' . $path, array(
					'methods'             => $method,
					'permission_callback' => array( Rest::class, 'permission' ),
					'callback'            => array( self::class, 'rest_' . $callback ),
				) );
			}
		}
		// Public: the calendar, so that a cached page still shows the latest sessions.
		register_rest_route( Rest::NS, '/sessions/calendar', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function () {
				if ( function_exists( 'nocache_headers' ) ) {
					nocache_headers();
				}
				return array( 'sessions' => self::calendar(), 'now' => time() );
			},
		) );
		// Public: the website's calendar asks for a session's Zoom details when it may show them.
		register_rest_route( Rest::NS, '/sessions/join', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( self::class, 'rest_join' ),
			'args'                => array( 'id' => array( 'required' => true, 'validate_callback' => static fn( $v ) => is_string( $v ) && ctype_digit( $v ) && strlen( $v ) <= 10 ) ),
		) );
	}

	private static function rest_error( string $code, string $message, int $status, array $extra = array() ) {
		return new \WP_Error( 'oac_' . $code, $message, array( 'status' => $status ) + $extra );
	}

	public static function rest_join( $request ) {
		$id = (int) $request->get_param( 'id' );
		$session = self::read( $id );
		$nocache = static function ( $response ) {
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}
			return $response;
		};
		if ( ! $session || 'draft' === $session['status'] || 'publish' !== get_post_status( $id ) ) {
			return $nocache( self::rest_error( 'session_missing', 'This session is no longer on the calendar.', 404 ) );
		}
		$start = (int) get_post_meta( $id, self::START, true );
		$end = (int) get_post_meta( $id, self::END, true );
		if ( ! self::link_open( $session, $start, $end, time() ) ) {
			return $nocache( self::rest_error( 'session_closed', 'The Zoom link is not available now.', 403, array( 'opens' => 'before' === $session['link_mode'] && time() < $start ? $start - self::EARLY : null ) ) );
		}
		return $nocache( array(
			'url'        => $session['zoom_url'],
			'meeting_id' => $session['meeting_id'],
			'passcode'   => $session['passcode'],
		) );
	}

	public static function rest_list(): array {
		$rows = array();
		foreach ( self::posts() as $post ) {
			$id = (int) $post->ID;
			$session = self::read( $id );
			if ( $session ) {
				$rows[] = array(
					'id'      => $id,
					'start'   => (int) get_post_meta( $id, self::START, true ),
					'end'     => (int) get_post_meta( $id, self::END, true ),
					'session' => $session,
				);
			}
		}
		$zone = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		return array(
			'revision' => Operations::revision(),
			'status'   => Operations::diagnostics( Catalogue::read() ),
			'rows'     => $rows,
			'limited'  => count( $rows ) >= self::LIST_LIMIT,
			'now'      => time(),
			'page'     => function_exists( 'get_post_type_archive_link' ) ? ( get_post_type_archive_link( 'course' ) ?: home_url( '/our-courses/' ) ) . '#live-sessions' : '',
			'options'  => array(
				'kinds'     => self::KINDS,
				'audiences' => self::AUDIENCES,
				'linkModes' => self::LINK_MODES,
				'statuses'  => self::STATUSES,
				'languages' => self::LANGUAGES,
				'durations' => self::DURATIONS,
				'courses'   => array_map( static fn( $id, $title ) => array( 'id' => $id, 'title' => $title ), array_keys( self::courses() ), self::courses() ),
				'timezones' => timezone_identifiers_list(),
				'timezone'  => in_array( $zone, timezone_identifiers_list(), true ) ? $zone : 'Asia/Kolkata',
			),
		);
	}

	private static function save( int $id, $request ) {
		$body = $request->get_json_params();
		$result = self::clean( is_array( $body ) ? ( $body['session'] ?? null ) : null );
		if ( isset( $result['errors'] ) ) {
			return self::rest_error( 'invalid_session', 'Please check: ' . implode( ' ', $result['errors'] ), 400, array( 'fields' => $result['errors'] ) );
		}
		$post = array(
			'post_type'   => self::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $result['session']['title'],
		);
		if ( $id ) {
			$post['ID'] = $id;
			$saved = wp_update_post( wp_slash( $post ), true );
		} else {
			$saved = wp_insert_post( wp_slash( $post ), true );
		}
		if ( is_wp_error( $saved ) || ! $saved ) {
			return self::rest_error( 'save_failed', 'The session could not be saved. Please try again.', 500 );
		}
		update_post_meta( (int) $saved, self::META, wp_slash( $result['session'] ) );
		update_post_meta( (int) $saved, self::START, $result['start'] );
		update_post_meta( (int) $saved, self::END, $result['end'] );
		return array( 'id' => (int) $saved );
	}

	public static function rest_create( $request ) {
		return self::save( 0, $request );
	}

	public static function rest_update( $request ) {
		$id = (int) $request['id'];
		if ( ! self::read( $id ) ) {
			return self::rest_error( 'session_missing', 'This session no longer exists. Reload the page.', 404 );
		}
		return self::save( $id, $request );
	}

	public static function rest_delete( $request ) {
		$id = (int) $request['id'];
		if ( ! self::read( $id ) ) {
			return self::rest_error( 'session_missing', 'This session no longer exists. Reload the page.', 404 );
		}
		return wp_delete_post( $id, true ) ? array( 'deleted' => $id ) : self::rest_error( 'save_failed', 'The session could not be deleted. Please try again.', 500 );
	}
}
