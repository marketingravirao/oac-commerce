<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Student activity: who registered, signed in or out, which details they gave, and what happened in
 * HighLevel. One row per event in {prefix}oac_student_log. Administrators see it on OAC Commerce →
 * Students (src/students.js, through the REST routes below), on each student's profile screen, and
 * as columns in the Users list. Recording never stops a student: a failed write is ignored.
 */
final class Activity {
	public const PAGE = 'oac-students';
	private const TABLE = 'oac_student_log';
	private const SCHEMA = '1';
	private const SCHEMA_OPTION = 'oac_student_log_schema';
	private const STUDENT_LIMIT = 2000;
	private const EXPORT_LIMIT = 5000;
	private const DAYS = 30;

	public const EVENTS = array(
		'registered'       => 'Registered',
		'signed_in'        => 'Signed in',
		'signed_out'       => 'Signed out',
		'not_found'        => 'Sign-in refused: email not found',
		'details_saved'    => 'Details saved',
		'details_from_ghl' => 'Details filled from HighLevel',
		'email_changed'    => 'Email changed',
		'contact_linked'   => 'Linked to HighLevel contact',
		'contact_deleted'  => 'HighLevel contact deleted',
		'ghl_synced'       => 'Sent to HighLevel',
		'ghl_sync_failed'  => 'Sending to HighLevel failed',
	);

	public static function register(): void {
		add_filter( 'manage_users_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_users_custom_column', array( self::class, 'column' ), 10, 3 );
		add_action( 'show_user_profile', array( self::class, 'profile_section' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile_section' ) );
		add_action( 'admin_init', array( self::class, 'install' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function install(): void {
		if ( self::SCHEMA === get_option( self::SCHEMA_OPTION ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			email varchar(254) NOT NULL DEFAULT '',
			event varchar(32) NOT NULL,
			data longtext NULL,
			ip varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY email (email(64)),
			KEY event_time (event, created_at)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	/** Record one event. $data holds what happened (details given, old and new email, error). */
	public static function log( string $event, int $user_id, string $email, array $data = array() ): void {
		if ( ! isset( self::EVENTS[ $event ] ) ) {
			return;
		}
		try {
			global $wpdb;
			self::install();
			$ip = $_SERVER['REMOTE_ADDR'] ?? '';
			$wpdb->insert( self::table(), array(
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'user_id'    => max( 0, $user_id ),
				'email'      => substr( strtolower( trim( $email ) ), 0, 254 ),
				'event'      => $event,
				'data'       => $data ? wp_json_encode( $data ) : null,
				'ip'         => is_string( $ip ) && filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
			), array( '%s', '%d', '%s', '%s', '%s', '%s' ) );
			if ( in_array( $event, array( 'registered', 'signed_in' ), true ) && $user_id > 0 ) {
				update_user_meta( $user_id, 'oac_last_signin', time() );
			}
		} catch ( \Throwable $error ) {
			// Never let the log stop a sign-in.
		}
	}

	/**
	 * Events, newest first. $filter: user_id, event, search (email), from and to (Y-m-d, site time).
	 */
	public static function rows( array $filter, int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		list( $where, $args ) = self::where( $filter );
		$args[] = $per_page;
		$args[] = max( 0, $page - 1 ) * $per_page;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . " WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $args
		) );
		return is_array( $rows ) ? $rows : array();
	}

	public static function count( array $filter ): int {
		global $wpdb;
		list( $where, $args ) = self::where( $filter );
		$sql = 'SELECT COUNT(*) FROM ' . self::table() . " WHERE $where";
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql );
	}

	private static function where( array $filter ): array {
		global $wpdb;
		$where = array( '1=1' );
		$args = array();
		if ( ! empty( $filter['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$args[] = (int) $filter['user_id'];
		}
		$events = array_values( array_intersect( (array) ( $filter['event'] ?? array() ), array_keys( self::EVENTS ) ) );
		if ( $events ) {
			$where[] = 'event IN (' . implode( ',', array_fill( 0, count( $events ), '%s' ) ) . ')';
			array_push( $args, ...$events );
		}
		if ( ! empty( $filter['search'] ) ) {
			$where[] = 'email LIKE %s';
			$args[] = '%' . $wpdb->esc_like( strtolower( $filter['search'] ) ) . '%';
		}
		foreach ( array( 'from' => '>=', 'to' => '<' ) as $key => $operator ) {
			$day = self::utc_day( (string) ( $filter[ $key ] ?? '' ), 'to' === $key );
			if ( null !== $day ) {
				$where[] = "created_at $operator %s";
				$args[] = $day;
			}
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/** Midnight of a site-time Y-m-d (or of the next day), as a UTC datetime. */
	private static function utc_day( string $day, bool $next ): ?string {
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d$/D', $day ) ) {
			return null;
		}
		try {
			$time = new \DateTimeImmutable( $day . ' 00:00:00', wp_timezone() );
		} catch ( \Throwable $error ) {
			return null;
		}
		if ( $time->format( 'Y-m-d' ) !== $day ) {
			return null;
		}
		return ( $next ? $time->modify( '+1 day' ) : $time )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** The contact's page in HighLevel. */
	public static function contact_url( string $id ): string {
		$location = Config::ids()['location_id'];
		return '' === $location || ! preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $id ) ? ''
			: 'https://app.gohighlevel.com/v2/location/' . rawurlencode( $location ) . '/contacts/detail/' . rawurlencode( $id );
	}

	private static function page_url( int $user_id = 0 ): string {
		return admin_url( 'admin.php?page=' . self::PAGE . ( $user_id ? '&student=' . $user_id : '' ) );
	}

	// Users list and profile screen.

	public static function columns( array $columns ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $columns;
		}
		$columns['oac_ghl_contact'] = 'HighLevel contact';
		$columns['oac_last_signin'] = 'Last sign-in';
		return $columns;
	}

	public static function column( $output, $column, $user_id ) {
		$user_id = (int) $user_id;
		if ( 'oac_ghl_contact' === $column ) {
			$id = (string) get_user_meta( $user_id, 'oac_ghl_contact_id', true );
			if ( '' === $id ) {
				$status = (string) get_user_meta( $user_id, 'oac_ghl_lead_status', true );
				return in_array( $status, array( 'pending', 'failed' ), true )
					? '<span title="Waiting to be sent to HighLevel">' . esc_html( 'failed' === $status ? 'Sending failed' : 'Waiting…' ) . '</span>'
					: '—';
			}
			$url = self::contact_url( $id );
			$code = '<code>' . esc_html( $id ) . '</code>';
			return '' === $url ? $code : '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . $code . '</a>';
		}
		if ( 'oac_last_signin' === $column ) {
			$time = (int) get_user_meta( $user_id, 'oac_last_signin', true );
			$text = $time ? esc_html( wp_date( 'j M Y, g:i a', $time ) ) : '—';
			return $text . '<br><a href="' . esc_url( self::page_url( $user_id ) ) . '">Activity</a>';
		}
		return $output;
	}

	public static function profile_section( $user ): void {
		if ( ! current_user_can( 'manage_options' ) || ! Account::customer( $user ) ) {
			return;
		}
		echo '<h2>Student record</h2><table class="form-table" role="presentation"><tr><th>HighLevel contact</th><td>';
		echo wp_kses_post( self::column( '', 'oac_ghl_contact', (int) $user->ID ) );
		echo '</td></tr><tr><th>Activity</th><td><a class="button" href="' . esc_url( self::page_url( (int) $user->ID ) ) . '">'
			. esc_html( 'Open in OAC Commerce → Students' ) . '</a></td></tr></table>';
	}

	// REST: OAC Commerce → Students.

	public static function routes(): void {
		$routes = array(
			'students'          => array( 'GET', 'overview' ),
			'students/activity' => array( 'GET', 'activity' ),
			'students/sync'     => array( 'POST', 'sync' ),
			'students/activity/delete' => array( 'POST', 'delete' ),
		);
		foreach ( $routes as $path => [ $method, $callback ] ) {
			register_rest_route( Rest::NS, '/' . $path, array(
				'methods'             => $method,
				'permission_callback' => array( Rest::class, 'permission' ),
				'callback'            => array( self::class, 'rest_' . $callback ),
			) );
		}
	}

	/** Summary numbers, the daily series for the last 30 days, every student, and the event names. */
	public static function rest_overview(): array {
		global $wpdb;
		self::install();
		$table = self::table();
		$now = time();
		$week = gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );

		// Events per site-time day, for the chart.
		$offset = (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
		$start = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-' . ( self::DAYS - 1 ) . ' days' );
		$counts = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS day, event, COUNT(*) AS n FROM $table
			WHERE created_at >= %s AND event IN ('registered','signed_in','not_found') GROUP BY day, event",
			$offset, $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' )
		) );
		$series = array();
		for ( $i = 0; $i < self::DAYS; $i++ ) {
			$day = $start->modify( "+$i days" )->format( 'Y-m-d' );
			$series[ $day ] = array( 'day' => $day, 'registered' => 0, 'signed_in' => 0, 'not_found' => 0 );
		}
		foreach ( (array) $counts as $row ) {
			if ( isset( $series[ $row->day ][ $row->event ] ) ) {
				$series[ $row->day ][ $row->event ] = (int) $row->n;
			}
		}
		$recent = $wpdb->get_results( $wpdb->prepare(
			"SELECT event, COUNT(*) AS n, COUNT(DISTINCT user_id) AS people FROM $table WHERE created_at >= %s GROUP BY event", $week
		) );
		$week_counts = array();
		foreach ( (array) $recent as $row ) {
			$week_counts[ $row->event ] = array( (int) $row->n, (int) $row->people );
		}

		// Students.
		$users = get_users( array(
			'role'    => 'oac_customer',
			'number'  => self::STUDENT_LIMIT,
			'orderby' => 'registered',
			'order'   => 'DESC',
		) );
		$signins = array();
		foreach ( (array) $wpdb->get_results( "SELECT user_id, COUNT(*) AS n FROM $table WHERE event IN ('registered','signed_in') AND user_id > 0 GROUP BY user_id" ) as $row ) {
			$signins[ (int) $row->user_id ] = (int) $row->n;
		}
		$students = array();
		foreach ( $users as $user ) {
			$students[] = self::student( $user, $signins[ (int) $user->ID ] ?? 0 );
		}
		$tally = static fn( callable $test ) => count( array_filter( $students, $test ) );
		return array(
			'revision' => Operations::revision(),
			'status'   => Operations::diagnostics( Catalogue::read() ),
			'summary'  => array(
				'students'   => count( $students ),
				'new7'       => $tally( static fn( $s ) => $s['registered'] >= $now - 7 * DAY_IN_SECONDS ),
				'new30'      => $tally( static fn( $s ) => $s['registered'] >= $now - 30 * DAY_IN_SECONDS ),
				'signins7'   => ( $week_counts['signed_in'][0] ?? 0 ) + ( $week_counts['registered'][0] ?? 0 ),
				'active7'    => $tally( static fn( $s ) => $s['lastSignin'] >= $now - 7 * DAY_IN_SECONDS ),
				'refused7'   => $week_counts['not_found'][0] ?? 0,
				'linked'     => $tally( static fn( $s ) => '' !== $s['contact'] ),
				'failed'     => $tally( static fn( $s ) => 'failed' === $s['lead'] ),
				'waiting'    => $tally( static fn( $s ) => 'pending' === $s['lead'] ),
				'incomplete' => $tally( static fn( $s ) => ! $s['complete'] ),
				'marketing'  => $tally( static fn( $s ) => $s['marketing'] ),
			),
			'series'   => array_values( $series ),
			'students' => $students,
			'limited'  => count( $students ) >= self::STUDENT_LIMIT,
			'events'   => self::EVENTS,
			'since'    => self::first_event(),
		);
	}

	private static function student( $user, int $signins ): array {
		$id = (int) $user->ID;
		$profile = Profile::get( $id );
		$contact = (string) get_user_meta( $id, 'oac_ghl_contact_id', true );
		$lead = (string) get_user_meta( $id, 'oac_ghl_lead_status', true );
		return array(
			'id'         => $id,
			'email'      => (string) $user->user_email,
			'name'       => $profile['name'],
			'phone'      => $profile['phone'],
			'country'    => $profile['country'],
			'countryName' => Profile::countries()[ $profile['country'] ] ?? '',
			'region'     => $profile['region'],
			'complete'   => Profile::complete( $id ),
			'terms'      => $profile['terms'],
			'marketing'  => $profile['marketing'],
			'registered' => (int) strtotime( $user->user_registered . ' UTC' ),
			'lastSignin' => (int) get_user_meta( $id, 'oac_last_signin', true ),
			'signins'    => $signins,
			'contact'    => $contact,
			'contactUrl' => '' === $contact ? '' : self::contact_url( $contact ),
			'lead'       => in_array( $lead, array( 'pending', 'failed', 'sent' ), true ) ? $lead : '',
			'leadError'  => 'failed' === $lead ? trim( get_user_meta( $id, 'oac_ghl_lead_error', true ) . ' ' . get_user_meta( $id, 'oac_ghl_lead_error_detail', true ) ) : '',
			'editUrl'    => get_edit_user_link( $id ),
		);
	}

	private static function first_event(): int {
		global $wpdb;
		$first = $wpdb->get_var( 'SELECT MIN(created_at) FROM ' . self::table() );
		return $first ? (int) strtotime( $first . ' UTC' ) : 0;
	}

	/** One page of events. Query: page, perPage (up to 5000, for export), event[], search, student, from, to. */
	public static function rest_activity( $request ) {
		self::install();
		$q = $request->get_query_params();
		$filter = self::filter( $q );
		$per_page = min( self::EXPORT_LIMIT, max( 1, (int) ( $q['perPage'] ?? 25 ) ) );
		$page = max( 1, (int) ( $q['page'] ?? 1 ) );
		$total = self::count( $filter );
		$names = array();
		$rows = array_map( static function ( $row ) use ( &$names ) {
			$user = (int) $row->user_id;
			if ( $user && ! array_key_exists( $user, $names ) ) {
				$data = get_userdata( $user );
				$names[ $user ] = $data ? trim( (string) $data->first_name ) : null;
			}
			$data = null === $row->data ? array() : json_decode( (string) $row->data, true );
			return array(
				'id'    => (int) $row->id,
				'at'    => (int) strtotime( $row->created_at . ' UTC' ),
				'user'  => $user,
				'name'  => $user ? ( $names[ $user ] ?? '' ) : '',
				'gone'  => $user && null === $names[ $user ],
				'email' => (string) $row->email,
				'event' => (string) $row->event,
				'data'  => is_array( $data ) ? $data : array(),
				'ip'    => (string) $row->ip,
			);
		}, self::rows( $filter, $page, $per_page ) );
		return array(
			'rows'  => $rows,
			'total' => $total,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/** The log filter from request values: student, event (list or comma-separated), search, from, to. */
	private static function filter( array $q ): array {
		$text = static fn( $key, $max ) => is_string( $q[ $key ] ?? null ) && strlen( $q[ $key ] ) <= $max ? trim( $q[ $key ] ) : '';
		$events = $q['event'] ?? array();
		$events = is_string( $events ) ? explode( ',', $events ) : ( is_array( $events ) ? $events : array() );
		return array(
			'user_id' => is_numeric( $q['student'] ?? null ) ? absint( $q['student'] ) : 0,
			'event'   => array_values( array_filter( $events, 'is_string' ) ),
			'search'  => sanitize_text_field( $text( 'search', 254 ) ),
			'from'    => $text( 'from', 10 ),
			'to'      => $text( 'to', 10 ),
		);
	}

	/**
	 * Delete log entries for good. Body: ids (up to 500 entry ids), or all: true with filter (the same
	 * fields as the list; an empty filter deletes the whole log). Student accounts are not touched.
	 */
	public static function rest_delete( $request ) {
		global $wpdb;
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		if ( true === ( $body['all'] ?? null ) ) {
			list( $where, $args ) = self::where( self::filter( is_array( $body['filter'] ?? null ) ? $body['filter'] : array() ) );
			$sql = 'DELETE FROM ' . self::table() . " WHERE $where";
			$deleted = $wpdb->query( $args ? $wpdb->prepare( $sql, $args ) : $sql );
		} else {
			$ids = is_array( $body['ids'] ?? null ) ? $body['ids'] : array();
			$ids = array_values( array_unique( array_filter( $ids, static fn( $id ) => is_int( $id ) && $id > 0 ) ) );
			if ( ! $ids || count( $ids ) > 500 ) {
				return new \WP_Error( 'oac_invalid', 'Choose the log entries to delete (up to 500 at a time).', array( 'status' => 400 ) );
			}
			$deleted = $wpdb->query( $wpdb->prepare(
				'DELETE FROM ' . self::table() . ' WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids
			) );
		}
		if ( false === $deleted ) {
			return new \WP_Error( 'oac_write_failed', 'The log entries could not be deleted. Please try again.', array( 'status' => 500 ) );
		}
		return array( 'result' => 'deleted', 'count' => (int) $deleted );
	}

	/** Send one student to HighLevel now. */
	public static function rest_sync( $request ) {
		$body = $request->get_json_params();
		$id = is_array( $body ) ? ( $body['id'] ?? null ) : null;
		$user = is_int( $id ) ? get_userdata( $id ) : false;
		if ( ! $user || ! Account::customer( $user ) ) {
			return new \WP_Error( 'oac_invalid', 'This student no longer exists.', array( 'status' => 404 ) );
		}
		if ( ! Profile::complete( $id ) && '' === Profile::get( $id )['name'] ) {
			return new \WP_Error( 'oac_invalid', 'This student has not given a name yet, so there is nothing to send.', array( 'status' => 400 ) );
		}
		Leads::queue( $id, 0 );
		$result = Leads::send( $id );
		if ( 'sent' === $result ) {
			return array( 'result' => 'sent' );
		}
		$detail = GHL_API::$lead_error;
		return new \WP_Error( 'oac_not_sent', 'Not sent (' . $result . ')' . ( '' === $detail ? '' : ': ' . $detail ) . '. It will be tried again automatically.', array( 'status' => 502 ) );
	}
}
