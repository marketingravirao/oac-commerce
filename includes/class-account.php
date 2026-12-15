<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Account {
	private const ROLE = 'oac_customer';
	private const SESSION_DAYS = 30;

	public static function register(): void {
		add_role( self::ROLE, 'OAC Customer', array( 'read' => true ) );
		add_filter( 'auth_cookie_expiration', array( self::class, 'cookie_expiration' ), 10, 3 );
		foreach ( array( 'wp_ajax_nopriv_oac_account', 'wp_ajax_oac_account' ) as $hook ) {
			add_action( $hook, array( self::class, 'endpoint' ) );
		}
		add_action( 'wp_logout', array( self::class, 'logout_cleanup' ) );
	}

	public static function cookie_expiration( int $seconds, int $user_id, bool $remember ): int {
		return $remember ? self::SESSION_DAYS * 86400 : $seconds;
	}

	public static function logout_cleanup(): void {
		if ( is_user_logged_in() ) {
			delete_user_meta( get_current_user_id(), 'oac_ghl_contact_id' );
		}
	}

	private static function origin(): bool {
		return Config::staging()
			&& 'https://' . Config::HOST === ( $_SERVER['HTTP_ORIGIN'] ?? '' )
			&& '1' === ( $_SERVER['HTTP_X_OAC_AUTH'] ?? '' );
	}

	private static function nonce(): bool {
		return wp_verify_nonce( $_SERVER['HTTP_X_OAC_AUTH_NONCE'] ?? '', 'oac_account' );
	}

	public static function endpoint(): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store' );
		if ( ! self::origin() ) {
			wp_send_json( array( 'status' => 403, 'error' => 'Authentication unavailable.' ), 403 );
		}
		$input = wp_unslash( $_POST );
		$op = is_string( $input['op'] ?? null ) ? $input['op'] : '';
		if ( 'send' !== $op && 'verify' !== $op && 'logout' !== $op && 'state' !== $op ) {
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

		$email = is_string( $input['email'] ?? null ) ? strtolower( trim( $input['email'] ) ) : '';
		if ( ! is_email( $email ) || strlen( $email ) > 254 ) {
			wp_send_json( array( 'status' => 400, 'error' => 'Enter a valid email address.' ), 400 );
		}
		if ( 'send' === $op ) {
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
		$user = get_user_by( 'email', $email );
		$new_customer = false;
		if ( $user ) {
			$roles = (array) $user->roles;
			if ( array_intersect( $roles, array( 'administrator', 'editor', 'author', 'contributor' ) )
				|| ( $roles && ! in_array( self::ROLE, $roles, true ) && ! in_array( 'subscriber', $roles, true ) ) ) {
				wp_send_json( array( 'status' => 403, 'error' => 'This email cannot be used for customer sign-in.' ), 403 );
			}
			$user_id = (int) $user->ID;
			if ( ! in_array( self::ROLE, (array) $user->roles, true ) ) {
				$user->set_role( self::ROLE );
			}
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

		$resolved = GHL_API::resolve_contact( $email );
		if ( 'ambiguous' === $resolved['status'] ) {
			wp_send_json( array( 'status' => 409, 'error' => 'We could not uniquely confirm this email. Please contact support.' ), 409 );
		}
		if ( 'existing' === $resolved['status'] ) {
			update_user_meta( $user_id, 'oac_ghl_contact_id', $resolved['id'] );
		} else {
			delete_user_meta( $user_id, 'oac_ghl_contact_id' );
		}
		update_user_meta( $user_id, 'oac_welcome_status', $new_customer ? 'new' : 'returning' );
		self::secure_login( $user_id );

		delete_transient( 'oac_account_state_' . $user_id );
		if ( 'existing' === $resolved['status'] ) {
			$states = GHL_API::eligibility( $email, array_keys( Mappings::all() ) );
		} else {
			$states = array_fill_keys( array_keys( Mappings::all() ), 'eligible' );
		}
		$allowed = array();
		foreach ( $states as $key => $state ) {
			if ( in_array( $state, array( 'eligible', 'owned', 'review' ), true ) ) {
				$allowed[ $key ] = $state;
			}
		}
		set_transient( 'oac_account_state_' . $user_id, $allowed, 900 );
		wp_send_json( self::state() );
	}

	private static function secure_login( int $user_id ): void {
		wp_clear_auth_cookie();
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true, is_ssl() );
	}

	public static function state(): array {
		if ( ! is_user_logged_in() ) {
			return array( 'authenticated' => false, 'nonce' => wp_create_nonce( 'oac_account' ) );
		}
		$user = wp_get_current_user();
		$roles = (array) $user->roles;
		if ( array_diff( $roles, array( self::ROLE, 'subscriber' ) ) || ! in_array( self::ROLE, $roles, true ) ) {
			wp_logout();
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

	public static function refresh_course_states( array $keys ): array {
		if ( ! is_user_logged_in() ) {
			return array();
		}
		$user = wp_get_current_user();
		$email = sanitize_email( $user->user_email );
		$contact = get_user_meta( $user->ID, 'oac_ghl_contact_id', true );
		if ( ! is_string( $contact ) || '' === $contact ) {
			return array_fill_keys( $keys, 'eligible' );
		}
		$states = GHL_API::eligibility( $email, $keys );
		set_transient( 'oac_account_state_' . $user->ID,
			array_merge( (array) get_transient( 'oac_account_state_' . $user->ID ), $states ), 900 );
		return $states;
	}
}
