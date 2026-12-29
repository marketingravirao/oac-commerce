<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Students who register or save their details become HighLevel contacts (leads), in the background.
 *
 * A new contact gets name, email, mobile, country, state, the source and the tags. An existing contact
 * keeps everything the team has entered: only empty fields are filled, and the tags are added.
 */
final class Leads {
	public const TAG_REGISTERED = 'website-registered';
	public const TAG_OPT_IN = 'marketing-opt-in';
	public const SOURCE = 'Website registration';

	private const SEND_HOOK = 'oac_commerce_lead_send';
	private const SWEEP_HOOK = 'oac_commerce_lead_sweep';
	private const STATUS = 'oac_ghl_lead_status';
	private const ATTEMPTS = 'oac_ghl_lead_attempts';
	private const ERROR = 'oac_ghl_lead_error';
	private const ERROR_DETAIL = 'oac_ghl_lead_error_detail';
	private const TRIED_AT = 'oac_ghl_lead_tried_at';
	private const MAX_DELAY = 6 * 3600;
	private const RETRY_ACTION = 'oac_commerce_lead_retry';

	public static function register(): void {
		add_action( 'oac_commerce_profile_saved', array( self::class, 'queue' ) );
		add_action( self::SEND_HOOK, array( self::class, 'send' ) );
		add_action( self::SWEEP_HOOK, array( self::class, 'sweep' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::RETRY_ACTION, array( self::class, 'retry' ) );
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}
	}

	/** Mark the student's contact as waiting and send it in $delay seconds. */
	public static function queue( $user_id, int $delay = 0 ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		if ( 0 === $delay ) {
			// New details: send now, not after an earlier failure's back-off.
			wp_clear_scheduled_hook( self::SEND_HOOK, array( $user_id ) );
			update_user_meta( $user_id, self::STATUS, 'pending' );
			update_user_meta( $user_id, self::ATTEMPTS, 0 );
		}
		if ( ! wp_next_scheduled( self::SEND_HOOK, array( $user_id ) ) ) {
			wp_schedule_single_event( time() + $delay, self::SEND_HOOK, array( $user_id ) );
		}
		if ( 0 === $delay && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** The student is waiting to become a HighLevel contact (just registered, or the last try failed). */
	public static function waiting( int $user_id ): bool {
		return in_array( get_user_meta( $user_id, self::STATUS, true ), array( 'pending', 'failed' ), true );
	}

	/**
	 * The email a HighLevel contact has now: lower case, '' when it has none, 'gone' when the
	 * contact was deleted, null when HighLevel cannot answer.
	 */
	public static function contact_email( string $id ): ?string {
		$contact = self::contact( $id );
		if ( ! is_object( $contact ) ) {
			return $contact;
		}
		$email = is_string( $contact->email ?? null ) ? strtolower( trim( $contact->email ) ) : '';
		return '' === $email || is_email( $email ) ? $email : null;
	}

	/** Copy the contact's name, phone, country and state into a student's empty details. */
	public static function prefill( int $user_id, string $id ): array {
		$contact = self::contact( $id );
		return is_object( $contact ) ? Profile::prefill( $user_id, $contact ) : array();
	}

	/** A HighLevel contact by id, 'gone' when deleted, null when HighLevel cannot answer. */
	private static function contact( string $id ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $id ) ) {
			return 'gone';
		}
		$found = GHL_API::lead_request( '/contacts/' . rawurlencode( $id ), 'GET' );
		if ( in_array( $found, array( 'contact_not_found', 'http_404' ), true ) ) {
			return 'gone';
		}
		$contact = is_object( $found ) && isset( $found->contact ) && is_object( $found->contact ) ? $found->contact : null;
		$location = Config::ids()['location_id'];
		if ( ! $contact || self::id( $contact ) !== $id || ( isset( $contact->locationId ) && $location !== $contact->locationId ) ) {
			return null;
		}
		return $contact;
	}

	/** Send one student. Anything short of success is tried again later. */
	public static function send( $user_id ): string {
		$user_id = (int) $user_id;
		$user = get_userdata( $user_id );
		if ( ! $user || ! Account::customer( $user ) ) {
			delete_user_meta( $user_id, self::STATUS );
			return 'skipped';
		}
		global $wpdb;
		$lock = 'oac_lead_' . $user_id . '_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return 'conflict';
		}
		try {
			wp_cache_delete( $user_id, 'user_meta' );
			if ( 'sent' === get_user_meta( $user_id, self::STATUS, true ) ) {
				return 'sent';
			}
			$attempts = (int) get_user_meta( $user_id, self::ATTEMPTS, true ) + 1;
			update_user_meta( $user_id, self::ATTEMPTS, $attempts );
			update_user_meta( $user_id, self::TRIED_AT, time() );
			$result = self::deliver( $user );
			if ( 'sent' === $result ) {
				update_user_meta( $user_id, self::STATUS, 'sent' );
				update_user_meta( $user_id, self::ATTEMPTS, 0 );
				delete_user_meta( $user_id, self::ERROR );
				delete_user_meta( $user_id, self::ERROR_DETAIL );
				self::record( 'ghl_synced', $user, array( 'contact' => (string) get_user_meta( $user_id, 'oac_ghl_contact_id', true ) ) );
				return 'sent';
			}
			update_user_meta( $user_id, self::STATUS, 'failed' );
			update_user_meta( $user_id, self::ERROR, $result );
			update_user_meta( $user_id, self::ERROR_DETAIL, GHL_API::$lead_error );
			self::record( 'ghl_sync_failed', $user, array_filter( array( 'error' => $result, 'detail' => GHL_API::$lead_error, 'attempt' => $attempts ) ) );
			// 5, 10, 20, 40 minutes … then every 6 hours, until it is in HighLevel.
			self::queue( $user_id, (int) min( self::MAX_DELAY, 300 * 2 ** min( 10, $attempts - 1 ) ) );
			return $result;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function record( string $event, $user, array $data ): void {
		if ( class_exists( Activity::class ) ) {
			Activity::log( $event, (int) $user->ID, (string) $user->user_email, $data );
		}
	}

	/** Create or update the contact. Returns 'sent' or the failing request's error code. */
	private static function deliver( $user ): string {
		$location = Config::ids()['location_id'];
		$profile = Profile::get( (int) $user->ID );
		$email = strtolower( trim( (string) $user->user_email ) );
		if ( '' === $location || ! is_email( $email ) || '' === $profile['name'] ) {
			return 'incomplete';
		}
		$parts = preg_split( '/\s+/', $profile['name'], 2 );
		$fields = array_filter( array(
			'firstName' => $parts[0],
			'lastName'  => $parts[1] ?? '',
			'phone'     => $profile['phone'],
			'country'   => $profile['country'],
			'state'     => $profile['region'],
		), static fn( $value ) => '' !== $value );
		$tags = $profile['marketing'] ? array( self::TAG_REGISTERED, self::TAG_OPT_IN ) : array( self::TAG_REGISTERED );

		$found = GHL_API::lead_request( '/contacts/search/duplicate?locationId=' . rawurlencode( $location ) . '&email=' . rawurlencode( $email ), 'GET' );
		if ( is_string( $found ) ) {
			return $found;
		}
		$contact = isset( $found->contact ) && is_object( $found->contact ) ? $found->contact : null;

		if ( ! $contact ) {
			$body = array( 'locationId' => $location, 'email' => $email, 'source' => self::SOURCE, 'tags' => $tags ) + $fields;
			$made = self::write( '/contacts/', 'POST', $body );
			if ( is_string( $made ) ) {
				return $made;
			}
			$id = self::id( $made->contact ?? $made );
			if ( null === $id ) {
				return 'malformed';
			}
			update_user_meta( (int) $user->ID, 'oac_ghl_contact_id', $id );
			return 'sent';
		}

		$id = self::id( $contact );
		if ( null === $id ) {
			return 'malformed';
		}
		// Never overwrite what the team has entered: fill empty fields only.
		$empty = array();
		foreach ( $fields as $key => $value ) {
			$current = $contact->{$key} ?? '';
			if ( ! is_string( $current ) || '' === trim( $current ) ) {
				$empty[ $key ] = $value;
			}
		}
		if ( isset( $empty['firstName'] ) xor isset( $empty['lastName'] ) ) {
			// Keep a name the team entered whole, even when only one part of it is set.
			unset( $empty['firstName'], $empty['lastName'] );
		}
		if ( $empty ) {
			$updated = self::write( '/contacts/' . rawurlencode( $id ), 'PUT', $empty );
			if ( is_string( $updated ) ) {
				return $updated;
			}
		}
		$tagged = GHL_API::lead_request( '/contacts/' . rawurlencode( $id ) . '/tags', 'POST', array( 'tags' => $tags ) );
		if ( is_string( $tagged ) ) {
			return $tagged;
		}
		$current = array_map( 'strtolower', array_filter( (array) ( $contact->tags ?? array() ), 'is_string' ) );
		if ( ! $profile['marketing'] && in_array( self::TAG_OPT_IN, $current, true ) ) {
			// Consent withdrawn on the website.
			$removed = GHL_API::lead_request( '/contacts/' . rawurlencode( $id ) . '/tags', 'DELETE', array( 'tags' => array( self::TAG_OPT_IN ) ) );
			if ( is_string( $removed ) ) {
				return $removed;
			}
		}
		update_user_meta( (int) $user->ID, 'oac_ghl_contact_id', $id );
		return 'sent';
	}

	/** A write that HighLevel refuses because of the phone number is tried again without it. */
	private static function write( string $path, string $method, array $body ) {
		$result = GHL_API::lead_request( $path, $method, $body );
		if ( 'http_400' === $result && isset( $body['phone'] ) ) {
			unset( $body['phone'] );
			$result = GHL_API::lead_request( $path, $method, $body );
		}
		return $result;
	}

	private static function id( $item ): ?string {
		$id = is_object( $item ) ? ( $item->id ?? $item->_id ?? null ) : null;
		return is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $id ) ? $id : null;
	}

	/** Students still waiting or failed, oldest attempt first. */
	public static function unsent( int $limit ): array {
		return array_map( 'intval', get_users( array(
			'fields'     => 'ID',
			'number'     => $limit,
			'meta_query' => array( array( 'key' => self::STATUS, 'value' => array( 'pending', 'failed' ), 'compare' => 'IN' ) ),
			'orderby'    => 'ID',
		) ) );
	}

	/** Hourly: anything not sent and not already scheduled is sent now. */
	public static function sweep(): void {
		foreach ( self::unsent( 20 ) as $id ) {
			if ( ! wp_next_scheduled( self::SEND_HOOK, array( $id ) ) ) {
				self::send( $id );
			}
		}
	}

	/** On OAC Commerce screens: registrations HighLevel has not accepted yet. */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) || 0 !== strpos( (string) ( $_GET['page'] ?? '' ), 'oac-' ) ) {
			return;
		}
		$failed = array_filter( self::unsent( 50 ), static fn( $id ) => 'failed' === get_user_meta( $id, self::STATUS, true ) );
		if ( ! $failed ) {
			return;
		}
		$first = (int) reset( $failed );
		$error = (string) get_user_meta( $first, self::ERROR, true );
		$detail = (string) get_user_meta( $first, self::ERROR_DETAIL, true );
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::RETRY_ACTION ), self::RETRY_ACTION );
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s %s <a class="button" href="%s">%s</a></p></div>',
			esc_html( sprintf( _n( '%d student registration is not in HighLevel yet.', '%d student registrations are not in HighLevel yet.', count( $failed ), 'oac-commerce' ), count( $failed ) ) ),
			esc_html__( 'They are retried automatically.', 'oac-commerce' ),
			esc_html( sprintf( __( 'Last error: %s', 'oac-commerce' ), trim( $error . ( '' !== $detail ? ' — ' . $detail : '' ) ) ) ),
			esc_url( $url ),
			esc_html__( 'Retry now', 'oac-commerce' )
		);
	}

	public static function retry(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( self::RETRY_ACTION ) ) {
			wp_die( esc_html__( 'Not allowed.', 'oac-commerce' ), 403 );
		}
		foreach ( self::unsent( 20 ) as $id ) {
			self::send( $id );
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=oac-dashboard' ) );
		exit;
	}
}
