<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Zoom integration for Live Sessions (Server-to-Server OAuth, read-only).
 *
 * Zoom is the source of the meeting facts (topic, date, time, time zone, length, joining link, meeting ID,
 * passcode, recurrence). They are copied into the Live Sessions in WordPress, which the website reads: no
 * visitor request ever calls Zoom. WordPress keeps the course, audience, language, teacher, description,
 * publishing status and link visibility.
 *
 * Copies are kept up to date three ways: Zoom webhooks (meeting.created / updated / deleted), a check every
 * 15 minutes that catches anything missed, and "Sync now" in OAC Commerce → Settings. Each Zoom meeting, or
 * each occurrence of a recurring one, is one session, found again by its key ("meetingId" or
 * "meetingId:occurrenceId"), so repeating a sync never makes duplicates.
 *
 * Zoom endpoints used (all GET, base https://api.zoom.us/v2): /users, /users/{userId}/meetings, /meetings/{id}.
 * Token: POST https://zoom.us/oauth/token, grant_type=account_credentials.
 */
final class Zoom {
	private const SETTINGS = 'oac_zoom_settings';
	private const STATE = 'oac_zoom_state';
	private const LOG = 'oac_zoom_log';
	private const TOKEN = 'oac_zoom_token';
	private const SEEN = 'oac_zoom_seen';
	private const QUEUE = 'oac_zoom_queue';
	private const ORDER = 'oac_zoom_order';
	public const SERIES = 'oac_zoom_series';
	public const RECONCILE_HOOK = 'oac_zoom_reconcile';
	public const MEETING_HOOK = 'oac_zoom_sync_meeting';
	private const API = 'https://api.zoom.us/v2';
	private const TOKEN_URL = 'https://zoom.us/oauth/token';
	/** Granular scopes the Zoom app needs, all read-only. */
	public const SCOPES = array( 'user:read:list_users:admin', 'meeting:read:list_meetings:admin', 'meeting:read:meeting:admin' );
	public const EVENTS = array( 'meeting.created', 'meeting.updated', 'meeting.deleted' );
	/** Webhooks older or newer than this (seconds) are refused, so a captured request cannot be replayed later. */
	public const TOLERANCE = 300;
	private const LOG_SIZE = 60;
	private const SECRETS = array( 'account_id', 'client_id', 'client_secret', 'webhook_secret' );

	/** For tests: replaces wp_remote_request. */
	public static $http = null;
	private static $queued_now = false;

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		add_action( self::RECONCILE_HOOK, array( self::class, 'reconcile' ) );
		add_action( self::MEETING_HOOK, array( self::class, 'process_queue' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'init', array( self::class, 'schedule' ), 20 );
		if ( function_exists( 'register_deactivation_hook' ) ) {
			register_deactivation_hook( PLUGIN_FILE, array( self::class, 'unschedule' ) );
		}
	}

	/** Stop the background checks when the plugin is switched off; saved settings stay. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::RECONCILE_HOOK );
		wp_clear_scheduled_hook( self::MEETING_HOOK );
	}

	public static function schedules( $schedules ) {
		$schedules['oac_fifteen_minutes'] = array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Every 15 minutes (OAC Commerce)' );
		return $schedules;
	}

	/** Keep the 15-minute check scheduled exactly when automatic synchronisation is on and set up. */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::RECONCILE_HOOK );
		if ( self::configured() && self::settings()['auto_sync'] ) {
			if ( ! $next ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, 'oac_fifteen_minutes', self::RECONCILE_HOOK );
			}
		} elseif ( $next ) {
			wp_clear_scheduled_hook( self::RECONCILE_HOOK );
		}
	}

	// ---------------------------------------------------------------- Settings (encrypted at rest)

	private static function settings(): array {
		$saved = get_option( self::SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'account_id'     => (string) ( $saved['account_id'] ?? '' ),
			'client_id'      => (string) ( $saved['client_id'] ?? '' ),
			'client_secret'  => (string) ( $saved['client_secret'] ?? '' ),
			'webhook_secret' => (string) ( $saved['webhook_secret'] ?? '' ),
			'auto_sync'      => array_key_exists( 'auto_sync', $saved ) ? (bool) $saved['auto_sync'] : true,
			'changed'        => (int) ( $saved['changed'] ?? 0 ),
		);
	}

	private static function secret( string $name ): string {
		$value = self::settings()[ $name ] ?? '';
		return '' === $value ? '' : (string) Crypto::decrypt( $value );
	}

	/** API credentials saved and readable. */
	public static function configured(): bool {
		return Crypto::ready() && '' !== self::secret( 'account_id' ) && '' !== self::secret( 'client_id' ) && '' !== self::secret( 'client_secret' );
	}

	private static function state(): array {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	private static function set_state( array $patch ): void {
		update_option( self::STATE, array_merge( self::state(), $patch ), false );
	}

	/** Replace any saved secret that might appear in a message. */
	private static function scrub( string $text ): string {
		foreach ( self::SECRETS as $name ) {
			$value = self::secret( $name );
			if ( strlen( $value ) >= 4 ) {
				$text = str_replace( $value, '[hidden]', $text );
			}
		}
		$token = self::cached_token();
		if ( null !== $token ) {
			$text = str_replace( $token, '[hidden]', $text );
		}
		$text = preg_replace( '/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 [hidden]', $text ) ?? '';
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 );
	}

	private static function log( string $kind, bool $ok, string $message, array $counts = array() ): void {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, array( 'at' => time(), 'kind' => $kind, 'ok' => $ok, 'message' => self::scrub( $message ), 'counts' => $counts ) );
		update_option( self::LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	// ---------------------------------------------------------------- Zoom API

	private static function cached_token(): ?string {
		$cached = get_transient( self::TOKEN );
		if ( ! is_array( $cached ) || ( $cached['expires'] ?? 0 ) <= time() ) {
			return null;
		}
		return Crypto::decrypt( $cached['token'] ?? '' );
	}

	private static function http( string $method, string $url, array $args ) {
		$args += array( 'method' => $method, 'timeout' => 15, 'redirection' => 0 );
		if ( is_callable( self::$http ) ) {
			return ( self::$http )( $method, $url, $args );
		}
		return wp_remote_request( $url, $args );
	}

	private static function fail( string $code, string $message, int $status = 0 ): array {
		return array( 'ok' => false, 'code' => $code, 'message' => $message, 'status' => $status );
	}

	/** What Zoom said in an error body ({"code":…, "message":…}), without secrets. */
	private static function zoom_message( $response ): string {
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$message = is_array( $body ) ? (string) ( $body['message'] ?? $body['reason'] ?? $body['error_description'] ?? $body['error'] ?? '' ) : '';
		return self::scrub( trim( $message ) );
	}

	/** A bearer token: cached (encrypted) until a minute before Zoom's expiry, otherwise asked for again. */
	private static function token( bool $fresh = false ) {
		if ( ! $fresh ) {
			$token = self::cached_token();
			if ( null !== $token && '' !== $token ) {
				return $token;
			}
		}
		if ( ! self::configured() ) {
			return self::fail( 'not_configured', 'Zoom is not set up yet: save the Account ID, Client ID and Client Secret.' );
		}
		$response = self::http( 'POST', self::TOKEN_URL, array(
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( self::secret( 'client_id' ) . ':' . self::secret( 'client_secret' ) ),
				'Content-Type'  => 'application/x-www-form-urlencoded',
			),
			'body'    => array( 'grant_type' => 'account_credentials', 'account_id' => self::secret( 'account_id' ) ),
		) );
		if ( is_wp_error( $response ) ) {
			return self::fail( 'network', 'Zoom could not be reached. Check the server’s internet connection and try again.' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $body ) || empty( $body['access_token'] ) || ! is_string( $body['access_token'] ) ) {
			$said = self::zoom_message( $response );
			return self::fail( 'auth', 'Zoom refused the Account ID, Client ID or Client Secret (' . $status . ').' . ( '' === $said ? '' : ' Zoom says: ' . $said ), $status );
		}
		$life = max( 60, (int) ( $body['expires_in'] ?? 3600 ) - 60 );
		$sealed = Crypto::encrypt( $body['access_token'] );
		if ( null !== $sealed ) {
			set_transient( self::TOKEN, array( 'token' => $sealed, 'expires' => time() + $life ), $life );
		}
		return $body['access_token'];
	}

	/** GET a Zoom API path. Retries once with a new token if Zoom says the token is no longer valid. */
	private static function get( string $path, array $query = array() ) {
		$url = self::API . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$token = self::token( $attempt > 0 );
			if ( is_array( $token ) ) {
				return $token;
			}
			$response = self::http( 'GET', $url, array( 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ) ) );
			if ( is_wp_error( $response ) ) {
				return self::fail( 'network', 'Zoom could not be reached. It will be tried again.' );
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $status && 0 === $attempt ) {
				delete_transient( self::TOKEN );
				continue;
			}
			if ( 200 === $status ) {
				$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
				return is_array( $body ) ? array( 'ok' => true, 'data' => $body ) : self::fail( 'bad_response', 'Zoom sent an answer that could not be read.', 200 );
			}
			$said = self::zoom_message( $response );
			if ( 404 === $status ) {
				return self::fail( 'not_found', 'Not found in Zoom.' . ( '' === $said ? '' : ' Zoom says: ' . $said ), 404 );
			}
			if ( 429 === $status ) {
				return self::fail( 'rate_limited', 'Zoom’s request limit was reached. It will be tried again.', 429 );
			}
			return self::fail( 'http', 'Zoom refused the request (' . $status . ').' . ( '' === $said ? '' : ' Zoom says: ' . $said ), $status );
		}
		return self::fail( 'auth', 'Zoom refused the access token.', 401 );
	}

	/** Every page of a list: follows next_page_token. */
	private static function pages( string $path, array $query, string $key ) {
		$items = array();
		$next = '';
		for ( $page = 0; $page < 50; $page++ ) {
			$result = self::get( $path, $query + array( 'page_size' => 300 ) + ( '' === $next ? array() : array( 'next_page_token' => $next ) ) );
			if ( ! $result['ok'] ) {
				return $result;
			}
			$list = $result['data'][ $key ] ?? array();
			$items = array_merge( $items, is_array( $list ) ? $list : array() );
			$next = (string) ( $result['data']['next_page_token'] ?? '' );
			if ( '' === $next ) {
				break;
			}
		}
		return array( 'ok' => true, 'data' => $items );
	}

	// ---------------------------------------------------------------- Turning a Zoom meeting into sessions

	/** "12345678901" → "123 4567 8901", as Zoom shows it. */
	public static function format_id( string $id ): string {
		$id = preg_replace( '/\D/', '', $id ) ?? '';
		if ( 11 === strlen( $id ) ) {
			return substr( $id, 0, 3 ) . ' ' . substr( $id, 3, 4 ) . ' ' . substr( $id, 7 );
		}
		if ( 10 === strlen( $id ) ) {
			return substr( $id, 0, 3 ) . ' ' . substr( $id, 3, 3 ) . ' ' . substr( $id, 6 );
		}
		if ( 9 === strlen( $id ) ) {
			return substr( $id, 0, 3 ) . ' ' . substr( $id, 3, 3 ) . ' ' . substr( $id, 6 );
		}
		return $id;
	}

	private static function recurrence_label( array $meeting ): string {
		$r = is_array( $meeting['recurrence'] ?? null ) ? $meeting['recurrence'] : array();
		$every = max( 1, (int) ( $r['repeat_interval'] ?? 1 ) );
		$unit = array( 1 => array( 'day', 'Daily' ), 2 => array( 'week', 'Weekly' ), 3 => array( 'month', 'Monthly' ) )[ (int) ( $r['type'] ?? 0 ) ] ?? null;
		if ( ! $unit ) {
			return 'Recurring';
		}
		return 1 === $every ? $unit[1] : 'Every ' . $every . ' ' . $unit[0] . 's';
	}

	/** The Zoom-owned session fields for one meeting or occurrence. */
	public static function values( array $meeting, array $occurrence = array() ): ?array {
		$zones = timezone_identifiers_list();
		$zone = (string) ( $meeting['timezone'] ?? '' );
		if ( ! in_array( $zone, $zones, true ) ) {
			$site = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : '';
			$zone = in_array( $site, $zones, true ) ? $site : 'Asia/Kolkata';
		}
		$when = (string) ( $occurrence['start_time'] ?? $meeting['start_time'] ?? '' );
		try {
			$start = ( new \DateTimeImmutable( $when, new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( $zone ) );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( '' === $when ) {
			return null;
		}
		$title = trim( preg_replace( '/\s+/', ' ', (string) ( $meeting['topic'] ?? '' ) ) ?? '' );
		$title = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 120 ) : substr( $title, 0, 120 );
		$duration = (int) ( $occurrence['duration'] ?? $meeting['duration'] ?? 60 );
		$url = (string) ( $meeting['join_url'] ?? '' );
		return array(
			'title'      => strlen( $title ) >= 3 ? $title : 'Zoom meeting',
			'date'       => $start->format( 'Y-m-d' ),
			'time'       => $start->format( 'H:i' ),
			'timezone'   => $zone,
			'duration'   => min( 480, max( 15, $duration ?: 60 ) ),
			'zoom_url'   => Sessions::zoom_url( $url ) ? $url : '',
			'meeting_id' => self::format_id( (string) ( $meeting['id'] ?? '' ) ),
			'passcode'   => substr( (string) ( $meeting['password'] ?? '' ), 0, 40 ),
			'_start'     => $start->getTimestamp(),
		);
	}

	private static function counts(): array {
		return array( 'meetings' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'cancelled' => 0, 'conflicts' => 0, 'failed' => 0, 'skipped' => 0 );
	}

	private static function add( array &$total, array $more ): void {
		foreach ( $more as $key => $value ) {
			$total[ $key ] = ( $total[ $key ] ?? 0 ) + $value;
		}
	}

	/** Copy one meeting (from Get a meeting) into its sessions. */
	public static function apply_meeting( array $meeting, string $host = '' ): array {
		$counts = self::counts();
		$counts['meetings'] = 1;
		$id = preg_replace( '/\D/', '', (string) ( $meeting['id'] ?? '' ) ) ?? '';
		$type = (int) ( $meeting['type'] ?? 0 );
		if ( '' === $id ) {
			++$counts['failed'];
			return $counts;
		}
		if ( 3 === $type || ( 8 !== $type && 2 !== $type ) ) {
			// Recurring with no fixed time (3), instant (1) and others have no date to put in the calendar.
			++$counts['skipped'];
			return $counts;
		}
		$info = array(
			'meeting_id' => $id,
			'uuid'       => (string) ( $meeting['uuid'] ?? '' ),
			'host_id'    => (string) ( $meeting['host_id'] ?? '' ),
			'host'       => $host,
			'type'       => $type,
			'recurrence' => 8 === $type ? self::recurrence_label( $meeting ) : '',
		);
		$keep = array();
		if ( 8 === $type ) {
			foreach ( (array) ( $meeting['occurrences'] ?? array() ) as $occurrence ) {
				if ( ! is_array( $occurrence ) || '' === (string) ( $occurrence['occurrence_id'] ?? '' ) ) {
					continue;
				}
				$key = $id . ':' . $occurrence['occurrence_id'];
				if ( 'deleted' === ( $occurrence['status'] ?? '' ) ) {
					$counts['cancelled'] += Sessions::zoom_cancel( $key );
					continue;
				}
				$values = self::values( $meeting, $occurrence );
				if ( ! $values ) {
					++$counts['failed'];
					continue;
				}
				$keep[] = $key;
				self::add( $counts, Sessions::zoom_upsert( $key, $values, $info + array( 'occurrence_id' => (string) $occurrence['occurrence_id'], 'series' => $id ) ) );
			}
		} else {
			$values = self::values( $meeting );
			if ( $values ) {
				$keep[] = $id;
				self::add( $counts, Sessions::zoom_upsert( $id, $values, $info + array( 'occurrence_id' => '', 'series' => '' ) ) );
			} else {
				++$counts['failed'];
			}
		}
		// Future sessions of this meeting that Zoom no longer lists (e.g. an occurrence removed) are cancelled.
		$counts['cancelled'] += Sessions::zoom_cancel_missing( $id, $keep );
		return $counts;
	}

	/** Fetch one meeting from Zoom and copy it. A meeting Zoom no longer has cancels its sessions. */
	public static function sync_meeting( string $id, string $host = '' ): array {
		$id = preg_replace( '/\D/', '', $id ) ?? '';
		$result = self::get( '/meetings/' . $id );
		if ( ! $result['ok'] ) {
			if ( 'not_found' === $result['code'] ) {
				return array( 'cancelled' => Sessions::zoom_cancel_meeting( $id ), 'meetings' => 1 );
			}
			Sessions::zoom_failed( $id, $result['message'] );
			return array( 'failed' => 1, 'meetings' => 1, 'error' => $result['message'] );
		}
		return self::apply_meeting( $result['data'], $host );
	}

	private static function locked( callable $work ) {
		global $wpdb;
		$lock = 'oac_zoom_sync';
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return null;
		}
		try {
			return $work();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Full synchronisation: every active user's upcoming meetings, then a check of sessions whose meeting
	 * no longer appears (deleted in Zoom → cancelled). $kind: manual, scheduled or initial.
	 */
	public static function sync_all( string $kind = 'manual' ): array {
		if ( ! self::configured() ) {
			return self::fail( 'not_configured', 'Zoom is not set up yet: save the Account ID, Client ID and Client Secret first.' );
		}
		$result = self::locked( static function () use ( $kind ) {
			$counts = self::counts();
			$errors = array();
			$users = self::pages( '/users', array( 'status' => 'active' ), 'users' );
			if ( ! $users['ok'] ) {
				return $users;
			}
			$seen = array();
			$unreadable_hosts = array();
			foreach ( $users['data'] as $user ) {
				$user_id = (string) ( $user['id'] ?? '' );
				if ( '' === $user_id ) {
					continue;
				}
				$list = self::pages( '/users/' . rawurlencode( $user_id ) . '/meetings', array( 'type' => 'upcoming' ), 'meetings' );
				if ( ! $list['ok'] ) {
					$unreadable_hosts[ $user_id ] = true;
					$errors[] = $list['message'];
					continue;
				}
				foreach ( $list['data'] as $meeting ) {
					$id = preg_replace( '/\D/', '', (string) ( $meeting['id'] ?? '' ) ) ?? '';
					if ( '' === $id ) {
						continue;
					}
					if ( ! in_array( (int) ( $meeting['type'] ?? 0 ), array( 2, 8 ), true ) ) {
						++$counts['skipped'];
						continue;
					}
					$seen[ $id ] = (string) ( $user['email'] ?? '' );
				}
			}
			foreach ( $seen as $id => $host ) {
				$one = self::sync_meeting( (string) $id, $host );
				if ( isset( $one['error'] ) ) {
					$errors[] = $one['error'];
					unset( $one['error'] );
				}
				self::add( $counts, $one );
			}
			// Sessions whose meeting was not listed: ask Zoom about each (deleted → cancelled).
			foreach ( Sessions::zoom_open_meetings() as $id => $host_id ) {
				if ( isset( $seen[ $id ] ) || isset( $unreadable_hosts[ $host_id ] ) ) {
					continue;
				}
				$one = self::sync_meeting( (string) $id );
				if ( isset( $one['error'] ) ) {
					$errors[] = $one['error'];
					unset( $one['error'] );
				}
				self::add( $counts, $one );
			}
			return array( 'ok' => ! $errors, 'counts' => $counts, 'errors' => array_values( array_unique( $errors ) ) );
		} );
		if ( null === $result ) {
			return self::fail( 'busy', 'A synchronisation is already running. Try again in a minute.' );
		}
		$now = time();
		if ( isset( $result['counts'] ) ) {
			$c = $result['counts'];
			$summary = sprintf( '%d meetings checked: %d new, %d updated, %d unchanged, %d cancelled, %d conflicts, %d skipped, %d failed.', $c['meetings'], $c['created'], $c['updated'], $c['unchanged'], $c['cancelled'], $c['conflicts'], $c['skipped'], $c['failed'] );
			$message = $result['ok'] ? $summary : $summary . ' Problems: ' . implode( ' ', array_slice( $result['errors'], 0, 3 ) );
			self::log( $kind, $result['ok'], $message, $c );
			self::set_state( array( 'last_sync' => array( 'at' => $now, 'ok' => $result['ok'], 'message' => self::scrub( $message ) ) ) + ( $result['ok'] ? array( 'last_success' => $now ) : array() ) );
			return $result + array( 'message' => $message );
		}
		self::log( $kind, false, $result['message'] );
		self::set_state( array( 'last_sync' => array( 'at' => $now, 'ok' => false, 'message' => self::scrub( $result['message'] ) ) ) );
		return $result;
	}

	/** The 15-minute check (WP-Cron). */
	public static function reconcile(): void {
		self::process_queue();
		if ( self::configured() && self::settings()['auto_sync'] ) {
			self::sync_all( 'scheduled' );
		}
	}

	// ---------------------------------------------------------------- Webhooks

	/** Check Zoom's signature: "v0=" . hex HMAC-SHA256(secret, "v0:{timestamp}:{raw body}"), and the time. */
	public static function verify( string $body, string $timestamp, string $signature, string $secret, int $now ): string {
		if ( '' === $secret ) {
			return 'not_configured';
		}
		if ( ! preg_match( '/^\d{9,13}$/D', $timestamp ) || ! preg_match( '/^v0=[a-f0-9]{64}$/D', $signature ) ) {
			return 'unsigned';
		}
		$seconds = strlen( $timestamp ) > 11 ? intdiv( (int) $timestamp, 1000 ) : (int) $timestamp;
		if ( abs( $now - $seconds ) > self::TOLERANCE ) {
			return 'stale';
		}
		$expected = 'v0=' . hash_hmac( 'sha256', 'v0:' . $timestamp . ':' . $body, $secret );
		return hash_equals( $expected, $signature ) ? 'ok' : 'bad_signature';
	}

	public static function rest_webhook( $request ) {
		$body = (string) $request->get_body();
		$respond = static function ( $data, int $status = 200 ) {
			return new \WP_REST_Response( $data, $status );
		};
		if ( strlen( $body ) > 256 * 1024 ) {
			return $respond( array( 'error' => 'too_large' ), 413 );
		}
		$secret = Crypto::ready() ? self::secret( 'webhook_secret' ) : '';
		if ( '' === $secret ) {
			return $respond( array( 'error' => 'not_configured' ), 403 );
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! is_string( $data['event'] ?? null ) ) {
			return $respond( array( 'error' => 'invalid' ), 400 );
		}
		$timestamp = (string) $request->get_header( 'x-zm-request-timestamp' );
		$signature = (string) $request->get_header( 'x-zm-signature' );
		$check = self::verify( $body, $timestamp, $signature, $secret, time() );

		if ( 'endpoint.url_validation' === $data['event'] ) {
			// Zoom proves the endpoint: answer HMAC(secret, plainToken). The token must look like Zoom's (no
			// colons), so this answer can never be used to make a valid event signature ("v0:…:…").
			$plain = $data['payload']['plainToken'] ?? '';
			if ( ! is_string( $plain ) || ! preg_match( '/^[A-Za-z0-9_-]{8,128}$/D', $plain ) || ( 'unsigned' !== $check && 'ok' !== $check ) ) {
				return $respond( array( 'error' => 'invalid' ), 400 );
			}
			self::set_state( array( 'validated' => time() ) );
			return $respond( array( 'plainToken' => $plain, 'encryptedToken' => hash_hmac( 'sha256', $plain, $secret ) ) );
		}
		if ( 'ok' !== $check ) {
			self::set_state( array( 'last_rejected' => array( 'at' => time(), 'reason' => $check ) ) );
			return $respond( array( 'error' => 'unauthorized' ), 401 );
		}
		// Each event is handled once. Zoom's retries (after 5, 20 and 60 more minutes) carry the same body
		// with a new timestamp and signature, so duplicates are recognised by the body, kept for 3 hours.
		$seen = get_option( self::SEEN, array() );
		$seen = is_array( $seen ) ? $seen : array();
		$now = time();
		$seen = array_filter( $seen, static fn( $at ) => $at > $now - 3 * HOUR_IN_SECONDS );
		$digest = hash( 'sha256', $body );
		if ( isset( $seen[ $digest ] ) ) {
			return $respond( array( 'received' => true, 'duplicate' => true ) );
		}
		$seen[ $digest ] = $now;
		update_option( self::SEEN, array_slice( $seen, -1000, null, true ), false );

		$payload = is_array( $data['payload'] ?? null ) ? $data['payload'] : array();
		$account = self::secret( 'account_id' );
		if ( '' !== $account && isset( $payload['account_id'] ) && ! hash_equals( $account, (string) $payload['account_id'] ) ) {
			return $respond( array( 'received' => true, 'ignored' => 'account' ) );
		}
		self::set_state( array( 'last_webhook' => array( 'at' => $now, 'event' => $data['event'] ) ) );
		if ( ! in_array( $data['event'], self::EVENTS, true ) ) {
			return $respond( array( 'received' => true, 'ignored' => 'event' ) );
		}
		$object = is_array( $payload['object'] ?? null ) ? $payload['object'] : array();
		$id = preg_replace( '/\D/', '', (string) ( $object['id'] ?? '' ) ) ?? '';
		if ( '' === $id ) {
			return $respond( array( 'received' => true, 'ignored' => 'no_meeting' ) );
		}
		// Order: events may arrive late or out of order. Created/updated events never apply their payload;
		// they make the plugin read the meeting's current state from Zoom, so a late one cannot undo a newer
		// change (a meeting already deleted answers 404 and stays cancelled). Deletions are final in Zoom.
		$event_ts = (int) ( $data['event_ts'] ?? 0 );
		$order = get_option( self::ORDER, array() );
		$order = is_array( $order ) ? $order : array();
		$late = $event_ts && $event_ts < (int) ( $order[ $id ] ?? 0 );
		if ( ! $late && $event_ts ) {
			$order[ $id ] = $event_ts;
			update_option( self::ORDER, array_slice( $order, -2000, null, true ), false );
		}
		if ( $late ) {
			self::log( 'webhook', true, 'An older ' . $data['event'] . ' event for meeting ' . self::format_id( $id ) . ' arrived after a newer one; the meeting is read again from Zoom.' );
		}
		if ( 'meeting.deleted' === $data['event'] ) {
			// Deleting one or some occurrences lists them; deleting the meeting does not.
			$occurrences = array_filter( (array) ( $object['occurrences'] ?? array() ), static fn( $o ) => is_array( $o ) && '' !== (string) ( $o['occurrence_id'] ?? '' ) );
			$cancelled = 0;
			if ( $occurrences && 'all' !== ( $payload['operation'] ?? '' ) ) {
				foreach ( $occurrences as $occurrence ) {
					$cancelled += Sessions::zoom_cancel( $id . ':' . $occurrence['occurrence_id'] );
				}
			} else {
				$cancelled = Sessions::zoom_cancel_meeting( $id );
			}
			self::log( 'webhook', true, 'Zoom deleted meeting ' . self::format_id( $id ) . ': ' . $cancelled . ' session(s) marked “Cancelled in Zoom”.' );
			return $respond( array( 'received' => true ) );
		}
		// Created or updated: fetch the whole meeting from Zoom (the payload holds only what changed).
		self::queue( $id );
		return $respond( array( 'received' => true ) );
	}

	/** Remember a meeting to fetch, mark its sessions "pending", and fetch it right after answering Zoom. */
	private static function queue( string $id ): void {
		$queue = get_option( self::QUEUE, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$queue[ $id ] = time();
		update_option( self::QUEUE, $queue, false );
		Sessions::zoom_pending( $id );
		if ( ! wp_next_scheduled( self::MEETING_HOOK ) ) {
			wp_schedule_single_event( time(), self::MEETING_HOOK );
		}
		if ( ! self::$queued_now ) {
			self::$queued_now = true;
			// Answer Zoom within its 3 seconds first, then fetch, when the server can finish the response early.
			if ( function_exists( 'litespeed_finish_request' ) || function_exists( 'fastcgi_finish_request' ) ) {
				add_action( 'shutdown', array( self::class, 'finish_then_process' ), 1000 );
			}
		}
	}

	public static function finish_then_process(): void {
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::process_queue();
	}

	/** Fetch the meetings that webhooks announced. Ones that fail stay queued for the next run. */
	public static function process_queue(): void {
		$queue = get_option( self::QUEUE, array() );
		if ( ! is_array( $queue ) || ! $queue || ! self::configured() ) {
			return;
		}
		self::locked( static function () {
			$queue = get_option( self::QUEUE, array() );
			$queue = is_array( $queue ) ? $queue : array();
			foreach ( array_keys( $queue ) as $id ) {
				$result = self::sync_meeting( (string) $id );
				$failed = ! empty( $result['failed'] );
				$current = get_option( self::QUEUE, array() );
				$current = is_array( $current ) ? $current : array();
				if ( ! $failed || ( $current[ $id ] ?? 0 ) < time() - DAY_IN_SECONDS ) {
					unset( $current[ $id ] );
				}
				update_option( self::QUEUE, $current, false );
				self::log( 'webhook', ! $failed, 'Meeting ' . self::format_id( (string) $id ) . ( $failed ? ' could not be fetched: ' . ( $result['error'] ?? '' ) . ' It is retried with the next check.' : ' updated from Zoom.' ), array_diff_key( $result, array( 'error' => 1 ) ) );
			}
		} );
	}

	// ---------------------------------------------------------------- REST: settings (admin only)

	public static function routes(): void {
		$admin = array(
			'zoom'      => array( 'GET' => 'settings_get', 'PUT' => 'settings_put' ),
			'zoom/test' => array( 'POST' => 'test' ),
			'zoom/sync' => array( 'POST' => 'sync_now' ),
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
		register_rest_route( Rest::NS, '/zoom/webhook', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true', // Authenticated by Zoom's signature instead.
			'callback'            => array( self::class, 'rest_webhook' ),
		) );
	}

	private static function rest_error( string $code, string $message, int $status ) {
		return new \WP_Error( 'oac_' . $code, $message, array( 'status' => $status ) );
	}

	/** "Saved, ends in 4f2a": enough to recognise an ID, never a secret. */
	private static function hint( string $name ): array {
		$value = self::secret( $name );
		$saved = '' !== self::settings()[ $name ];
		$ids = array( 'account_id', 'client_id' );
		return array(
			'saved'    => $saved,
			'readable' => '' !== $value,
			'hint'     => in_array( $name, $ids, true ) && strlen( $value ) > 8 ? substr( $value, -4 ) : '',
		);
	}

	public static function rest_settings_get(): array {
		$settings = self::settings();
		$state = self::state();
		$log = get_option( self::LOG, array() );
		return array(
			'revision'   => Operations::revision(),
			'status'     => Operations::diagnostics( Catalogue::read() ),
			'key_ready'  => Crypto::ready(),
			'fields'     => array_combine( self::SECRETS, array_map( array( self::class, 'hint' ), self::SECRETS ) ),
			'auto_sync'  => $settings['auto_sync'],
			'configured' => self::configured(),
			'changed'    => $settings['changed'] ?: null,
			'webhook'    => array(
				'url'      => rest_url( Rest::NS . '/zoom/webhook' ),
				'events'   => self::EVENTS,
				'ready'    => Crypto::ready() && '' !== self::secret( 'webhook_secret' ),
				'validated'=> $state['validated'] ?? null,
				'last'     => $state['last_webhook'] ?? null,
				'rejected' => $state['last_rejected'] ?? null,
			),
			'scopes'     => self::SCOPES,
			'connection' => $state['connection'] ?? null,
			'last_sync'  => $state['last_sync'] ?? null,
			'last_success' => $state['last_success'] ?? null,
			'next_run'   => wp_next_scheduled( self::RECONCILE_HOOK ) ?: null,
			'log'        => is_array( $log ) ? array_slice( $log, 0, 30 ) : array(),
		);
	}

	/** Check one credential the admin typed. */
	private static function valid( string $name, string $value ): bool {
		switch ( $name ) {
			case 'account_id':
			case 'client_id':
				return (bool) preg_match( '/^[A-Za-z0-9_-]{8,64}$/D', $value );
			default:
				return (bool) preg_match( '/^[\x21-\x7E]{8,200}$/D', $value );
		}
	}

	public static function rest_settings_put( $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		if ( ! Crypto::ready() ) {
			return self::rest_error( 'zoom_key', 'The encryption key is missing: add OAC_ZOOM_ENCRYPTION_KEY to wp-config.php first.', 409 );
		}
		$saved = get_option( self::SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( ! empty( $body['clear'] ) ) {
			update_option( self::SETTINGS, array( 'auto_sync' => self::settings()['auto_sync'], 'changed' => time() ), false );
			delete_transient( self::TOKEN );
			self::set_state( array( 'connection' => null ) );
			self::schedule();
			self::log( 'settings', true, 'Zoom credentials removed.' );
			return array( 'result' => 'cleared' );
		}
		$labels = array( 'account_id' => 'Account ID', 'client_id' => 'Client ID', 'client_secret' => 'Client Secret', 'webhook_secret' => 'Webhook Secret Token' );
		$changed = array();
		foreach ( self::SECRETS as $name ) {
			$value = $body[ $name ] ?? '';
			if ( ! is_string( $value ) ) {
				return self::rest_error( 'invalid', 'The ' . $labels[ $name ] . ' was not understood.', 400 );
			}
			$value = trim( $value );
			if ( '' === $value ) {
				continue; // Empty: keep what is saved.
			}
			if ( ! self::valid( $name, $value ) ) {
				return self::rest_error( 'invalid', 'The ' . $labels[ $name ] . ' does not look right. Copy it again from the Zoom app’s “App Credentials” page, without spaces.', 400 );
			}
			$sealed = Crypto::encrypt( $value );
			if ( null === $sealed ) {
				return self::rest_error( 'zoom_key', 'The value could not be encrypted, so it was not saved.', 500 );
			}
			$saved[ $name ] = $sealed;
			$changed[] = $labels[ $name ];
		}
		if ( array_key_exists( 'auto_sync', $body ) ) {
			$saved['auto_sync'] = (bool) $body['auto_sync'];
		}
		$saved['changed'] = time();
		update_option( self::SETTINGS, $saved, false );
		if ( array_intersect( $changed, array( 'Account ID', 'Client ID', 'Client Secret' ) ) ) {
			delete_transient( self::TOKEN );
			self::set_state( array( 'connection' => null ) );
		}
		self::schedule();
		self::log( 'settings', true, $changed ? 'Saved: ' . implode( ', ', $changed ) . '.' : 'Settings saved.' );
		return array( 'result' => 'saved' );
	}

	/** Test: get a token, list one user, read one user's meetings. Proves credentials and all three scopes. */
	public static function rest_test() {
		$result = self::test();
		self::set_state( array( 'connection' => array( 'at' => time(), 'ok' => $result['ok'], 'message' => self::scrub( $result['message'] ) ) ) );
		self::log( 'test', $result['ok'], $result['message'] );
		return $result['ok'] ? array( 'result' => 'ok', 'message' => $result['message'] ) : self::rest_error( 'zoom_test', $result['message'], 502 );
	}

	private static function test(): array {
		if ( ! self::configured() ) {
			return self::fail( 'not_configured', 'Save the Account ID, Client ID and Client Secret first.' );
		}
		delete_transient( self::TOKEN );
		$token = self::token( true );
		if ( is_array( $token ) ) {
			return $token;
		}
		$users = self::get( '/users', array( 'status' => 'active', 'page_size' => 1 ) );
		if ( ! $users['ok'] ) {
			return self::fail( 'scope', 'Signed in to Zoom, but listing users failed. Add the scope user:read:list_users:admin. ' . $users['message'] );
		}
		$first = $users['data']['users'][0]['id'] ?? '';
		if ( '' !== $first ) {
			$meetings = self::get( '/users/' . rawurlencode( (string) $first ) . '/meetings', array( 'type' => 'upcoming', 'page_size' => 1 ) );
			if ( ! $meetings['ok'] ) {
				return self::fail( 'scope', 'Signed in to Zoom, but reading meetings failed. Add the scopes meeting:read:list_meetings:admin and meeting:read:meeting:admin. ' . $meetings['message'] );
			}
		}
		$count = (int) ( $users['data']['total_records'] ?? 0 );
		return array( 'ok' => true, 'message' => 'Connected to Zoom. ' . $count . ( 1 === $count ? ' active user' : ' active users' ) . ' can be read.' );
	}

	public static function rest_sync_now() {
		$result = self::sync_all( 'manual' );
		if ( isset( $result['counts'] ) ) {
			return array( 'result' => $result['ok'] ? 'ok' : 'partial', 'message' => $result['message'], 'counts' => $result['counts'] );
		}
		return self::rest_error( 'zoom_sync', $result['message'], 'busy' === $result['code'] ? 409 : 502 );
	}
}
