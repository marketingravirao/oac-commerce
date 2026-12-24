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

	/** Joining details are encrypted at rest when the encryption key is set (older plain values still read). */
	private const SEALED = array( 'zoom_url', 'passcode' );

	private static function seal( array $values ): array {
		foreach ( self::SEALED as $key ) {
			if ( isset( $values[ $key ] ) && is_string( $values[ $key ] ) && '' !== $values[ $key ] && ! Crypto::is_encrypted( $values[ $key ] ) ) {
				$sealed = Crypto::encrypt( $values[ $key ] );
				if ( null !== $sealed ) {
					$values[ $key ] = $sealed;
				}
			}
		}
		return $values;
	}

	private static function unseal( array $values ): array {
		foreach ( self::SEALED as $key ) {
			if ( isset( $values[ $key ] ) && Crypto::is_encrypted( $values[ $key ] ) ) {
				$values[ $key ] = (string) Crypto::decrypt( $values[ $key ] );
			}
		}
		return $values;
	}

	public static function read( int $id ): ?array {
		if ( self::POST_TYPE !== get_post_type( $id ) ) {
			return null;
		}
		$session = get_post_meta( $id, self::META, true );
		return is_array( $session ) ? self::unseal( $session ) : null;
	}

	private static function write( int $id, array $session, int $start, int $end ): void {
		update_post_meta( $id, self::META, wp_slash( self::seal( $session ) ) );
		update_post_meta( $id, self::START, $start );
		update_post_meta( $id, self::END, $end );
	}

	/** Encrypt the joining details of sessions saved before the key existed (runs once, in the admin). */
	public static function upgrade(): void {
		if ( 2 <= (int) get_option( 'oac_sessions_schema', 1 ) || ! Crypto::ready() ) {
			return;
		}
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true ) ) as $id ) {
			$session = self::read( (int) $id );
			if ( $session ) {
				update_post_meta( (int) $id, self::META, wp_slash( self::seal( $session ) ) );
			}
			$zoom = self::zoom( (int) $id );
			if ( $zoom ) {
				self::set_zoom( (int) $id, $zoom );
			}
		}
		update_option( 'oac_sessions_schema', 2, false );
	}

	// ---------------------------------------------------------------- Zoom-synchronised sessions

	/** Fields that come from Zoom (and may be overridden here); the rest belong to WordPress. */
	public const ZOOM_FIELDS = array( 'title', 'date', 'time', 'timezone', 'duration', 'zoom_url', 'meeting_id', 'passcode' );
	public const WP_FIELDS = array( 'kind', 'audience', 'course', 'language', 'host', 'description', 'link_mode', 'status' );
	private const ZOOM = '_oac_zoom';
	private const ZOOM_KEY = '_oac_zoom_key';
	private const ZOOM_MEETING = '_oac_zoom_meeting';

	/** A session's Zoom record, or null for a session entered by hand. */
	public static function zoom( int $id ): ?array {
		$zoom = get_post_meta( $id, self::ZOOM, true );
		if ( ! is_array( $zoom ) ) {
			return null;
		}
		$zoom['zoom'] = self::unseal( is_array( $zoom['zoom'] ?? null ) ? $zoom['zoom'] : array() );
		foreach ( (array) ( $zoom['conflicts'] ?? array() ) as $field => $conflict ) {
			if ( in_array( $field, self::SEALED, true ) ) {
				$zoom['conflicts'][ $field ] = array( 'wp' => self::unseal( array( $field => $conflict['wp'] ?? '' ) )[ $field ], 'zoom' => self::unseal( array( $field => $conflict['zoom'] ?? '' ) )[ $field ] ) + $conflict;
			}
		}
		return $zoom + array( 'overrides' => array(), 'conflicts' => array(), 'state' => 'synced', 'error' => '' );
	}

	private static function set_zoom( int $id, array $zoom ): void {
		$zoom['zoom'] = self::seal( $zoom['zoom'] ?? array() );
		foreach ( (array) ( $zoom['conflicts'] ?? array() ) as $field => $conflict ) {
			if ( in_array( $field, self::SEALED, true ) ) {
				$zoom['conflicts'][ $field ]['wp'] = self::seal( array( $field => (string) $conflict['wp'] ) )[ $field ];
				$zoom['conflicts'][ $field ]['zoom'] = self::seal( array( $field => (string) $conflict['zoom'] ) )[ $field ];
			}
		}
		update_post_meta( $id, self::ZOOM, wp_slash( $zoom ) );
	}

	private static function by_meta( string $key, string $value ): array {
		return array_map( 'intval', get_posts( array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( array( 'key' => $key, 'value' => $value ) ),
		) ) );
	}

	/** Defaults for a new session imported from Zoom: a draft, or the series' settings. */
	private static function imported_defaults( string $series ): array {
		$template = array();
		if ( '' !== $series ) {
			$all = get_option( Zoom::SERIES, array() );
			$template = is_array( $all[ $series ] ?? null ) ? $all[ $series ] : array();
		}
		$template = array_intersect_key( $template, array_flip( self::WP_FIELDS ) );
		return $template + array(
			'kind' => 'class', 'audience' => 'everyone', 'course' => 0, 'language' => 'English', 'host' => 'Dr. Ravi Rao',
			'description' => '', 'link_mode' => 'before', 'status' => 'scheduled',
		);
	}

	/** Digits of a meeting number, from a meeting ID or a Zoom link (/j/123…). */
	private static function meeting_number( array $session ): string {
		$digits = preg_replace( '/\D/', '', (string) ( $session['meeting_id'] ?? '' ) ) ?? '';
		if ( '' === $digits && preg_match( '~/(?:j|w|s)/(\d{9,12})~', (string) ( $session['zoom_url'] ?? '' ), $m ) ) {
			$digits = $m[1];
		}
		return $digits;
	}

	/**
	 * Create or update the session for one Zoom meeting or occurrence ($key). Overridden fields keep the
	 * WordPress value; when Zoom changes one of them, the difference is kept as a conflict to resolve.
	 * Returns counts: created / updated / unchanged / conflicts.
	 */
	public static function zoom_upsert( string $key, array $values, array $info ): array {
		$start_utc = (int) ( $values['_start'] ?? 0 );
		unset( $values['_start'] );
		$now = time();
		$ids = self::by_meta( self::ZOOM_KEY, $key );
		$id = $ids ? min( $ids ) : 0;
		foreach ( array_slice( $ids, 1 ) as $extra ) {
			wp_delete_post( $extra, true ); // Never keep two sessions for one Zoom meeting.
		}
		if ( ! $id ) {
			$session = $values + self::imported_defaults( (string) ( $info['series'] ?? '' ) );
			$times = self::times( $session ) ?? array( $start_utc, $start_utc + $session['duration'] * MINUTE_IN_SECONDS );
			$id = wp_insert_post( wp_slash( array( 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_title' => $session['title'] ) ), true );
			if ( is_wp_error( $id ) || ! $id ) {
				return array( 'failed' => 1 );
			}
			$id = (int) $id;
			update_post_meta( $id, self::ZOOM_KEY, $key );
			update_post_meta( $id, self::ZOOM_MEETING, (string) $info['meeting_id'] );
			self::write( $id, $session, $times[0], $times[1] );
			$zoom = $info + array( 'key' => $key, 'zoom' => $values, 'overrides' => array(), 'conflicts' => array(), 'state' => 'synced', 'error' => '', 'synced_at' => $now, 'imported_at' => $now );
			$duplicate = self::duplicate_of( $id, $session, $times[0] );
			if ( $duplicate ) {
				$zoom['duplicate'] = $duplicate;
			}
			self::set_zoom( $id, $zoom );
			return array( 'created' => 1 );
		}
		$session = self::read( $id ) ?? ( $values + self::imported_defaults( '' ) );
		$zoom = self::zoom( $id ) ?? array( 'overrides' => array(), 'conflicts' => array(), 'zoom' => array() );
		$before = array( $session, array_diff_key( $zoom, array( 'synced_at' => 1 ) ) );
		$conflicts = 0;
		foreach ( self::ZOOM_FIELDS as $field ) {
			$new = $values[ $field ];
			$last = $zoom['zoom'][ $field ] ?? null;
			if ( in_array( $field, $zoom['overrides'], true ) ) {
				if ( $new === ( $session[ $field ] ?? null ) ) {
					unset( $zoom['conflicts'][ $field ] ); // Zoom now agrees with the WordPress value.
				} elseif ( $new !== $last || isset( $zoom['conflicts'][ $field ] ) ) {
					$zoom['conflicts'][ $field ] = array( 'wp' => $session[ $field ] ?? '', 'zoom' => $new, 'at' => $zoom['conflicts'][ $field ]['at'] ?? $now );
					$conflicts += $new !== $last ? 1 : 0;
				}
			} else {
				$session[ $field ] = $new;
			}
		}
		if ( 'deleted' === ( $zoom['state'] ?? '' ) ) {
			$session['status'] = $zoom['prior_status'] ?? 'scheduled'; // Back in Zoom: back as it was.
			unset( $zoom['prior_status'], $zoom['deleted_at'] );
		}
		$zoom = array_merge( $zoom, $info, array( 'key' => $key, 'zoom' => $values, 'state' => 'synced', 'error' => '' ) );
		$changed = $before !== array( $session, array_diff_key( $zoom, array( 'synced_at' => 1 ) ) );
		$zoom['synced_at'] = $now;
		if ( $changed ) {
			$times = self::times( $session ) ?? array( $start_utc, $start_utc + (int) $session['duration'] * MINUTE_IN_SECONDS );
			self::write( $id, $session, $times[0], $times[1] );
			if ( $session['title'] !== get_the_title( $id ) ) {
				wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => $session['title'] ) ) );
			}
		}
		self::set_zoom( $id, $zoom );
		return array( $changed ? 'updated' : 'unchanged' => 1, 'conflicts' => $conflicts );
	}

	/** Another session that is probably the same meeting: same meeting number, or same title and start. */
	private static function duplicate_of( int $id, array $session, int $start ): ?array {
		$number = self::meeting_number( $session );
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => 200, 'fields' => 'ids', 'no_found_rows' => true,
			'meta_query' => array( array( 'key' => self::START, 'value' => array( $start - DAY_IN_SECONDS, $start + DAY_IN_SECONDS ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ) ) ) ) as $other ) {
			$other = (int) $other;
			if ( $other === $id ) {
				continue;
			}
			$them = self::read( $other );
			if ( ! $them ) {
				continue;
			}
			$same_number = '' !== $number && $number === self::meeting_number( $them ) && ! self::zoom( $other );
			$same_slot = (int) get_post_meta( $other, self::START, true ) === $start && 0 === strcasecmp( trim( $them['title'] ), trim( $session['title'] ) );
			if ( $same_number || $same_slot ) {
				return array( 'id' => $other, 'title' => $them['title'] );
			}
		}
		return null;
	}

	/** Mark one session "Cancelled in Zoom" (never deleted, so its record stays). Returns 1 if changed. */
	public static function zoom_cancel( string $key ): int {
		$changed = 0;
		foreach ( self::by_meta( self::ZOOM_KEY, $key ) as $id ) {
			$changed += self::cancel_one( $id );
		}
		return $changed;
	}

	private static function cancel_one( int $id ): int {
		$zoom = self::zoom( $id );
		$session = self::read( $id );
		if ( ! $zoom || ! $session || 'deleted' === $zoom['state'] ) {
			return 0;
		}
		$zoom['prior_status'] = $session['status'];
		$zoom['state'] = 'deleted';
		$zoom['deleted_at'] = time();
		$zoom['error'] = '';
		if ( 'draft' !== $session['status'] ) {
			$session['status'] = 'cancelled';
		}
		self::write( $id, $session, (int) get_post_meta( $id, self::START, true ), (int) get_post_meta( $id, self::END, true ) );
		self::set_zoom( $id, $zoom );
		return 1;
	}

	/** The whole meeting was deleted in Zoom. */
	public static function zoom_cancel_meeting( string $meeting ): int {
		$changed = 0;
		foreach ( self::by_meta( self::ZOOM_MEETING, $meeting ) as $id ) {
			$changed += self::cancel_one( $id );
		}
		return $changed;
	}

	/** Future sessions of a meeting whose key Zoom no longer lists. Past ones are left alone. */
	public static function zoom_cancel_missing( string $meeting, array $keep ): int {
		$changed = 0;
		foreach ( self::by_meta( self::ZOOM_MEETING, $meeting ) as $id ) {
			if ( ! in_array( (string) get_post_meta( $id, self::ZOOM_KEY, true ), $keep, true ) && (int) get_post_meta( $id, self::END, true ) >= time() ) {
				$changed += self::cancel_one( $id );
			}
		}
		return $changed;
	}

	private static function zoom_state( string $meeting, string $state, string $error ): void {
		foreach ( self::by_meta( self::ZOOM_MEETING, $meeting ) as $id ) {
			$zoom = self::zoom( $id );
			if ( $zoom && 'deleted' !== $zoom['state'] ) {
				$zoom['state'] = $state;
				$zoom['error'] = $error;
				self::set_zoom( $id, $zoom );
			}
		}
	}

	public static function zoom_failed( string $meeting, string $error ): void {
		self::zoom_state( $meeting, 'failed', $error );
	}

	public static function zoom_pending( string $meeting ): void {
		self::zoom_state( $meeting, 'pending', '' );
	}

	/** Meetings with sessions still to come and not cancelled in Zoom: meeting id => Zoom host id. */
	public static function zoom_open_meetings(): array {
		$out = array();
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true,
			'meta_query' => array( 'relation' => 'AND', array( 'key' => self::ZOOM_MEETING, 'compare' => 'EXISTS' ), array( 'key' => self::END, 'value' => time(), 'compare' => '>=', 'type' => 'NUMERIC' ) ) ) ) as $id ) {
			$zoom = self::zoom( (int) $id );
			if ( $zoom && 'deleted' !== $zoom['state'] ) {
				$out[ (string) $zoom['meeting_id'] ] = (string) ( $zoom['host_id'] ?? '' );
			}
		}
		return $out;
	}

	/** Other published sessions at the same time as [start, end). */
	private static function overlaps( int $id, int $start, int $end ): array {
		$out = array();
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 50, 'fields' => 'ids', 'no_found_rows' => true,
			'meta_query' => array( 'relation' => 'AND',
				array( 'key' => self::START, 'value' => $end, 'compare' => '<', 'type' => 'NUMERIC' ),
				array( 'key' => self::END, 'value' => $start, 'compare' => '>', 'type' => 'NUMERIC' ) ) ) ) as $other ) {
			$other = (int) $other;
			$session = $other === $id ? null : self::read( $other );
			if ( $session && 'scheduled' === $session['status'] ) {
				$out[] = array( 'id' => $other, 'title' => $session['title'], 'start' => (int) get_post_meta( $other, self::START, true ) );
			}
		}
		return $out;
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
			'sessions/(?P<id>\d{1,10})/resolve' => array( 'POST' => 'resolve' ),
			'sessions/(?P<id>\d{1,10})/sync' => array( 'POST' => 'resync' ),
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

	/** What the admin page needs about a session's Zoom link (null for sessions entered by hand). */
	private static function zoom_row( int $id ): ?array {
		$zoom = self::zoom( $id );
		if ( ! $zoom ) {
			return null;
		}
		return array(
			'key'          => (string) ( $zoom['key'] ?? '' ),
			'meetingId'    => (string) ( $zoom['meeting_id'] ?? '' ),
			'occurrenceId' => (string) ( $zoom['occurrence_id'] ?? '' ),
			'series'       => (string) ( $zoom['series'] ?? '' ),
			'recurrence'   => (string) ( $zoom['recurrence'] ?? '' ),
			'host'         => (string) ( $zoom['host'] ?? '' ),
			'state'        => (string) $zoom['state'],
			'error'        => (string) $zoom['error'],
			'syncedAt'     => (int) ( $zoom['synced_at'] ?? 0 ) ?: null,
			'importedAt'   => (int) ( $zoom['imported_at'] ?? 0 ) ?: null,
			'deletedAt'    => (int) ( $zoom['deleted_at'] ?? 0 ) ?: null,
			'overrides'    => array_values( (array) $zoom['overrides'] ),
			'conflicts'    => (object) $zoom['conflicts'],
			'zoom'         => (object) $zoom['zoom'],
			'detached'     => ! empty( $zoom['detached'] ),
			'duplicate'    => $zoom['duplicate'] ?? null,
		);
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
					'zoom'    => self::zoom_row( $id ),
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
			'zoom'     => array( 'configured' => Zoom::configured(), 'zoomFields' => self::ZOOM_FIELDS ),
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

	/**
	 * Save a session from the admin form. For a Zoom session:
	 *   overrides: the Zoom fields the admin chose to set here; every other Zoom field takes Zoom's value.
	 *   scope: "series" applies the WordPress details to every occurrence of a recurring meeting.
	 * confirm: true saves even when it overlaps another published session.
	 */
	private static function save( int $id, $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$input = is_array( $body['session'] ?? null ) ? $body['session'] : null;
		$zoom = $id ? self::zoom( $id ) : null;
		if ( $zoom && is_array( $input ) ) {
			$overrides = array_values( array_intersect( self::ZOOM_FIELDS, array_filter( (array) ( $body['overrides'] ?? array() ), 'is_string' ) ) );
			foreach ( self::ZOOM_FIELDS as $field ) {
				if ( ! in_array( $field, $overrides, true ) && array_key_exists( $field, $zoom['zoom'] ) ) {
					$input[ $field ] = $zoom['zoom'][ $field ];
				}
			}
		}
		$result = self::clean( $input );
		if ( isset( $result['errors'] ) ) {
			return self::rest_error( 'invalid_session', 'Please check: ' . implode( ' ', $result['errors'] ), 400, array( 'fields' => $result['errors'] ) );
		}
		$session = $result['session'];
		if ( 'scheduled' === $session['status'] && empty( $body['confirm'] ) ) {
			$clash = self::overlaps( $id, $result['start'], $result['end'] );
			if ( $clash ) {
				return self::rest_error( 'session_overlap', 'This session overlaps “' . $clash[0]['title'] . '”. Confirm to save it anyway.', 409, array( 'overlaps' => $clash ) );
			}
		}
		$post = array( 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_title' => $session['title'] );
		if ( $id ) {
			$post['ID'] = $id;
			$saved = wp_update_post( wp_slash( $post ), true );
		} else {
			$saved = wp_insert_post( wp_slash( $post ), true );
		}
		if ( is_wp_error( $saved ) || ! $saved ) {
			return self::rest_error( 'save_failed', 'The session could not be saved. Please try again.', 500 );
		}
		$saved = (int) $saved;
		self::write( $saved, $session, $result['start'], $result['end'] );
		$also = 0;
		if ( $zoom ) {
			$zoom['overrides'] = $overrides;
			foreach ( array_keys( $zoom['conflicts'] ) as $field ) {
				// A conflict ends when the field follows Zoom again, or when the admin changed the value.
				if ( ! in_array( $field, $overrides, true ) || $session[ $field ] !== $zoom['conflicts'][ $field ]['wp'] ) {
					unset( $zoom['conflicts'][ $field ] );
				}
			}
			$series = (string) ( $zoom['series'] ?? '' );
			if ( '' !== $series ) {
				if ( 'single' === ( $body['scope'] ?? 'series' ) ) {
					$zoom['detached'] = true;
				} else {
					$zoom['detached'] = false;
					$also = self::apply_series( $series, $saved, array_intersect_key( $session, array_flip( self::WP_FIELDS ) ) );
				}
			}
			self::set_zoom( $saved, $zoom );
		}
		return array( 'id' => $saved, 'series' => $also );
	}

	/** Copy the WordPress details to every occurrence of a series (except ones changed on their own). */
	private static function apply_series( string $series, int $except, array $details ): int {
		$all = get_option( Zoom::SERIES, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $series ] = $details;
		update_option( Zoom::SERIES, $all, false );
		$count = 0;
		foreach ( self::by_meta( self::ZOOM_MEETING, $series ) as $id ) {
			$zoom = self::zoom( $id );
			$session = self::read( $id );
			if ( $id === $except || ! $zoom || ! $session || ! empty( $zoom['detached'] ) || 'deleted' === $zoom['state'] ) {
				continue;
			}
			$next = array_merge( $session, $details );
			if ( $next !== $session ) {
				self::write( $id, $next, (int) get_post_meta( $id, self::START, true ), (int) get_post_meta( $id, self::END, true ) );
				++$count;
			}
		}
		return $count;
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

	/**
	 * Settle overridden fields: body { field, choice: keep | zoom | restore }.
	 *   keep    – keep the WordPress value (the override stays; the conflict is closed).
	 *   zoom    – take Zoom's value now and follow Zoom again for this field.
	 *   restore – same as zoom, for a field without a conflict ("remove override").
	 */
	public static function rest_resolve( $request ) {
		$id = (int) $request['id'];
		$body = $request->get_json_params();
		$field = is_array( $body ) ? ( $body['field'] ?? '' ) : '';
		$choice = is_array( $body ) ? ( $body['choice'] ?? '' ) : '';
		$zoom = self::zoom( $id );
		$session = self::read( $id );
		if ( ! $zoom || ! $session ) {
			return self::rest_error( 'session_missing', 'This session is not linked to Zoom any more. Reload the page.', 404 );
		}
		if ( ! in_array( $field, self::ZOOM_FIELDS, true ) || ! in_array( $choice, array( 'keep', 'zoom', 'restore' ), true ) ) {
			return self::rest_error( 'invalid', 'That choice was not understood.', 400 );
		}
		if ( 'keep' === $choice ) {
			unset( $zoom['conflicts'][ $field ] );
			if ( ! in_array( $field, $zoom['overrides'], true ) ) {
				$zoom['overrides'][] = $field;
			}
			self::set_zoom( $id, $zoom );
			return array( 'result' => 'kept' );
		}
		if ( ! array_key_exists( $field, $zoom['zoom'] ) ) {
			return self::rest_error( 'invalid', 'There is no Zoom value for this field yet. Sync the meeting first.', 409 );
		}
		$session[ $field ] = $zoom['zoom'][ $field ];
		$times = self::times( $session );
		if ( ! $times ) {
			return self::rest_error( 'invalid_session', 'Zoom’s time does not exist on that date in the time zone; keep the WordPress value or change it.', 409 );
		}
		$zoom['overrides'] = array_values( array_diff( $zoom['overrides'], array( $field ) ) );
		unset( $zoom['conflicts'][ $field ] );
		self::write( $id, $session, $times[0], $times[1] );
		if ( 'title' === $field ) {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => $session['title'] ) ) );
		}
		self::set_zoom( $id, $zoom );
		return array( 'result' => 'zoom' );
	}

	/** Fetch this session's meeting from Zoom now. */
	public static function rest_resync( $request ) {
		$zoom = self::zoom( (int) $request['id'] );
		if ( ! $zoom ) {
			return self::rest_error( 'session_missing', 'This session is not linked to Zoom.', 404 );
		}
		if ( ! Zoom::configured() ) {
			return self::rest_error( 'zoom_test', 'Zoom is not set up: see OAC Commerce → Settings.', 409 );
		}
		$result = Zoom::sync_meeting( (string) $zoom['meeting_id'], (string) ( $zoom['host'] ?? '' ) );
		if ( ! empty( $result['failed'] ) ) {
			return self::rest_error( 'zoom_sync', 'Zoom could not be read: ' . ( $result['error'] ?? 'unknown error' ) . ' It will be tried again automatically.', 502 );
		}
		return array( 'result' => 'ok', 'counts' => $result );
	}
}
