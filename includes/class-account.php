<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Account {
	private const ROLE = 'oac_customer';
	private const SESSION_DAYS = 30;
	private const LOOKUPS_PER_HOUR = 30;

	public static function register(): void {
		add_role( self::ROLE, 'OAC Customer', array( 'read' => true ) );
		add_filter( 'auth_cookie_expiration', array( self::class, 'cookie_expiration' ), 10, 3 );
		foreach ( array( 'wp_ajax_nopriv_oac_account', 'wp_ajax_oac_account' ) as $hook ) {
			add_action( $hook, array( self::class, 'endpoint' ) );
		}
		add_action( 'wp_logout', array( self::class, 'logout_cleanup' ) );
	}

	public static function toolbar_visible( bool $visible ): bool {
		return $visible && ! self::customer( wp_get_current_user() );
	}

	public static function cookie_expiration( int $seconds, int $user_id, bool $remember ): int {
		return $remember && self::customer( get_userdata( $user_id ) ) ? self::SESSION_DAYS * 86400 : $seconds;
	}

	public static function customer( $user ): bool {
		$roles = (array) ( $user->roles ?? array() );
		return ! empty( $user->ID ) && $roles && ! array_diff( $roles, array( self::ROLE, 'subscriber' ) ) && ! is_super_admin( $user->ID );
	}

	public static function logout_cleanup( $user_id ): void {
		delete_transient( 'oac_account_state_' . (int) $user_id );
	}

	private static function origin(): bool {
		return Config::active()
			&& Config::origin() === ( $_SERVER['HTTP_ORIGIN'] ?? '' )
			&& '1' === ( $_SERVER['HTTP_X_OAC_AUTH'] ?? '' );
	}

	private static function nonce(): bool {
		return wp_verify_nonce( $_SERVER['HTTP_X_OAC_AUTH_NONCE'] ?? '', 'oac_account' );
	}

	public static function endpoint(): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store' );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! self::origin() ) {
			wp_send_json( array( 'status' => 403, 'error' => 'Authentication unavailable.' ), 403 );
		}
		$input = wp_unslash( $_POST );
		$op = is_string( $input['op'] ?? null ) ? $input['op'] : '';
		if ( ! in_array( $op, array( 'send', 'verify', 'logout', 'state', 'profile', 'details' ), true ) ) {
			wp_send_json( array( 'status' => 400, 'error' => 'Invalid authentication request.' ), 400 );
		}
		if ( 'logout' === $op ) {
			if ( ! is_user_logged_in() || ! self::nonce() ) {
				wp_send_json( array( 'status' => 403, 'error' => 'Authentication expired.' ), 403 );
			}
			wp_logout();
			wp_send_json( array( 'authenticated' => false ) );
		}
		if ( 'state' === $op ) {
			wp_send_json( self::state() );
		}
		if ( ! self::nonce() ) {
			wp_send_json( array( 'status' => 403, 'error' => 'Authentication request expired.' ), 403 );
		}

		if ( 'profile' === $op ) {
			$user = wp_get_current_user();
			$name = is_string( $input['name'] ?? null ) ? trim( sanitize_text_field( $input['name'] ) ) : '';
			if ( ! self::customer( $user ) || '' === $name || strlen( $name ) > 120 ) {
				wp_send_json( array( 'error' => 'Enter a shorter name using a student account.' ), 400 );
			}
			$result = wp_update_user( array( 'ID' => $user->ID, 'first_name' => $name, 'display_name' => $name ) );
			if ( is_wp_error( $result ) ) {
				wp_send_json( array( 'error' => 'Your name could not be saved.' ), 503 );
			}
			wp_send_json( array( 'name' => $name ) );
		}
		if ( 'details' === $op ) {
			$user = wp_get_current_user();
			if ( ! is_user_logged_in() || ! self::customer( $user ) ) {
				wp_send_json( array( 'status' => 403, 'error' => 'Sign in with a student account to save your details.' ), 403 );
			}
			$saved = Profile::save( (int) $user->ID, $input );
			if ( is_string( $saved ) ) {
				wp_send_json( array( 'status' => 400, 'error' => $saved ), 400 );
			}
			wp_send_json( array( 'name' => $saved['name'], 'profile_complete' => Profile::complete( (int) $user->ID ) ) );
		}
		if ( is_user_logged_in() ) {
			wp_send_json( array( 'error' => 'You are already signed in. Reload this page.' ), 409 );
		}
		$email = is_string( $input['email'] ?? null ) ? strtolower( trim( $input['email'] ) ) : '';
		if ( ! is_email( $email ) || strlen( $email ) > 254 ) {
			wp_send_json( array( 'status' => 400, 'error' => 'Enter a valid email address.' ), 400 );
		}
		if ( 'send' === $op ) {
			// The "I'm a student" tab: no code for an email we have never seen. The Register tab skips this.
			if ( 'signin' === ( $input['intent'] ?? '' ) && ! self::known( $email ) ) {
				wp_send_json( array( 'status' => 200, 'message' => 'not_found' ) );
			}
			$message = Verification::send_challenge( $email );
			wp_send_json( array(
				'status' => in_array( $message, array( 'sent', 'wait', 'invalid', 'retry' ), true ) ? 200 : 400,
				'message' => $message,
			), in_array( $message, array( 'sent', 'wait', 'invalid', 'retry' ), true ) ? 200 : 400 );
		}

		$code = is_string( $input['code'] ?? null ) ? $input['code'] : '';
		if ( ! Verification::verify_challenge( $email, $code ) ) {
			wp_send_json( array( 'status' => 401, 'error' => 'Invalid or expired verification code.' ), 401 );
		}
		$resolved = GHL_API::resolve_contact( $email );
		if ( 'ambiguous' === $resolved['status'] ) {
			wp_send_json( array( 'error' => 'We could not confirm your student record. Please try again later or contact support.' ), 409 );
		}
		$user = get_user_by( 'email', $email );
		$new_customer = false;
		if ( $user ) {
			if ( ! self::customer( $user ) ) {
				wp_send_json( array( 'status' => 403, 'error' => 'This email cannot be used for customer sign-in.' ), 403 );
			}
			$user_id = (int) $user->ID;
		} else {
			$new_customer = true;
			$base = sanitize_user( strstr( $email, '@', true ), true );
			$login = '' !== $base ? $base : 'oac-' . wp_generate_password( 8, false, false );
			if ( username_exists( $login ) ) {
				$login .= '-' . substr( hash( 'sha256', $email ), 0, 8 );
			}
			$user_id = wp_insert_user( array(
				'user_login' => $login,
				'user_pass' => wp_generate_password( 32, true, true ),
				'user_email' => $email,
				'display_name' => $base,
				'role' => self::ROLE,
			) );
			if ( is_wp_error( $user_id ) ) {
				wp_send_json( array( 'status' => 503, 'error' => 'Could not create your account. Please retry.' ), 503 );
			}
		}

		if ( 'existing' === $resolved['status'] ) {
			update_user_meta( $user_id, 'oac_ghl_contact_id', $resolved['id'] );
		} else {
			delete_user_meta( $user_id, 'oac_ghl_contact_id' );
		}
		update_user_meta( $user_id, 'oac_welcome_status', $new_customer ? 'new' : 'returning' );
		self::secure_login( $user_id );

		delete_transient( 'oac_account_state_' . $user_id );
		self::course_states( array_keys( Catalogue::storefront() ), true );
		wp_send_json( self::state() );
	}

	/**
	 * A WordPress account or a HighLevel contact exists for this email.
	 * When HighLevel cannot answer, or this address has looked up too many emails, it counts as known:
	 * the normal code limits then apply and nobody is wrongly turned away.
	 */
	private static function known( string $email ): bool {
		if ( get_user_by( 'email', $email ) ) {
			return true;
		}
		$key = 'oac_lookup_' . hash( 'sha256', wp_salt( 'auth' ) . '|' . ( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
		$times = array_filter( (array) get_transient( $key ), static function ( $t ) {
			return is_int( $t ) && $t > time() - 3600;
		} );
		if ( count( $times ) >= self::LOOKUPS_PER_HOUR ) {
			return true;
		}
		$times[] = time();
		set_transient( $key, array_values( $times ), 3600 );
		return 'new' !== ( GHL_API::resolve_contact( $email )['status'] ?? '' );
	}

	private static function secure_login( int $user_id ): void {
		wp_clear_auth_cookie();
		wp_set_current_user( $user_id );
		// Nonces made later in this request (the details step) must belong to the new session.
		$session = static function ( $cookie ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		};
		add_action( 'set_logged_in_cookie', $session );
		wp_set_auth_cookie( $user_id, true, is_ssl() );
		remove_action( 'set_logged_in_cookie', $session );
	}

	public static function state(): array {
		if ( ! is_user_logged_in() ) {
			return array( 'authenticated' => false, 'nonce' => wp_create_nonce( 'oac_account' ) );
		}
		$user = wp_get_current_user();
		if ( ! self::customer( $user ) ) {
			return array( 'authenticated' => false, 'nonce' => wp_create_nonce( 'oac_account' ) );
		}
		$first = trim( (string) get_user_meta( $user->ID, 'first_name', true ) );
		if ( '' === $first ) {
			$first = trim( (string) $user->display_name );
		}
		if ( '' === $first ) {
			$first = strstr( $user->user_email, '@', true );
		}
		$states = get_transient( 'oac_account_state_' . $user->ID );
		return array(
			'authenticated' => true,
			'first_name' => sanitize_text_field( $first ),
			'email' => sanitize_email( $user->user_email ),
			'courses' => is_array( $states ) ? $states : array(),
			'profile_complete' => Profile::complete( (int) $user->ID ),
			'nonce' => wp_create_nonce( 'oac_account' ),
		);
	}

	public static function course_status( int $post_id ): string {
		if ( ! is_user_logged_in() ) {
			return 'guest';
		}
		foreach ( Mappings::all() as $key => $row ) {
			if ( (int) ( $row['post'] ?? 0 ) === $post_id ) {
				$states = get_transient( 'oac_account_state_' . get_current_user_id() );
				return is_array( $states ) ? ( $states[ $key ] ?? 'eligible' ) : 'eligible';
			}
		}
		return 'eligible';
	}

	public static function course_states( array $keys, bool $refresh = false ): array {
		if ( ! $keys || ! is_user_logged_in() || ! Config::active() ) {
			return array();
		}
		$user = wp_get_current_user();
		$cache = 'oac_account_state_' . $user->ID;
		$stored = get_transient( $cache );
		$stored = is_array( $stored ) ? $stored : array();
		$needed = $refresh ? $keys : array_diff( $keys, array_keys( $stored ) );
		if ( $needed ) {
			$email = strtolower( sanitize_email( $user->user_email ) );
			$states = GHL_API::eligibility( $email, array_values( $needed ) );
			$stored = array_replace( $stored, array_fill_keys( $needed, 'review' ), $states );
			set_transient( $cache, $stored, 900 );
		}
		return array_intersect_key( $stored, array_flip( $keys ) );
	}
}
