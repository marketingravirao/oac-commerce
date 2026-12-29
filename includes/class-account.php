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
			$leaving = wp_get_current_user();
			self::record( 'signed_out', (int) $leaving->ID, (string) $leaving->user_email );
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
			self::record( 'details_saved', (int) $user->ID, (string) $user->user_email, array( 'name' => $name, 'changed' => array( 'name' ) ) );
			wp_send_json( array( 'name' => $name ) );
		}
		if ( 'details' === $op ) {
			$user = wp_get_current_user();
			if ( ! is_user_logged_in() || ! self::customer( $user ) ) {
				wp_send_json( array( 'status' => 403, 'error' => 'Sign in with a student account to save your details.' ), 403 );
			}
			$before = Profile::get( (int) $user->ID );
			$saved = Profile::save( (int) $user->ID, $input );
			if ( is_string( $saved ) ) {
				wp_send_json( array( 'status' => 400, 'error' => $saved ), 400 );
			}
			self::record( 'details_saved', (int) $user->ID, (string) $user->user_email, $saved + array(
				'changed' => array_keys( array_diff_assoc( array_map( 'strval', $saved ), array_map( 'strval', $before ) ) ),
			) );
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
				self::record( 'not_found', 0, $email );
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
		$user = get_user_by( 'email', $email );
		if ( $user && self::customer( $user ) ) {
			// The team may have changed this student's email in HighLevel: the account follows it.
			$link = self::follow_contact( $user );
			if ( 'moved' === $link ) {
				$user = false;
			} elseif ( 'blocked' === $link ) {
				wp_send_json( array( 'error' => 'We could not confirm your student record. Please try again later or contact support.' ), 409 );
			}
		}
		$resolved = GHL_API::resolve_contact( $email );
		if ( 'ambiguous' === $resolved['status'] ) {
			wp_send_json( array( 'error' => 'We could not confirm your student record. Please try again later or contact support.' ), 409 );
		}
		if ( ! $user && 'existing' === $resolved['status'] ) {
			// A new email for a contact that already has an account: sign in to that account.
			$user = self::linked_account( $resolved['id'], $email );
		}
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

		$tab = in_array( $input['intent'] ?? '', array( 'signin', 'register' ), true ) ? $input['intent'] : '';
		self::record( $new_customer ? 'registered' : 'signed_in', $user_id, $email, array_filter( array(
			'tab' => array( 'signin' => 'I’m a student', 'register' => 'New student', '' => '' )[ $tab ],
			'highlevel' => $new_customer ? 'existing' === $resolved['status'] : null,
		), static fn( $value ) => null !== $value && '' !== $value ) );
		if ( 'existing' === $resolved['status'] ) {
			if ( $resolved['id'] !== (string) get_user_meta( $user_id, 'oac_ghl_contact_id', true ) ) {
				self::record( 'contact_linked', $user_id, $email, array( 'contact' => $resolved['id'] ) );
			}
			update_user_meta( $user_id, 'oac_ghl_contact_id', $resolved['id'] );
			if ( class_exists( Leads::class ) && ! Profile::complete( $user_id ) ) {
				// A student the team already knows: start from the details HighLevel has.
				$filled = Leads::prefill( $user_id, $resolved['id'] );
				if ( $filled ) {
					self::record( 'details_from_ghl', $user_id, $email, Profile::get( $user_id ) + array( 'filled' => $filled ) );
				}
			}
		} elseif ( 'new' === $resolved['status'] && ! $new_customer && class_exists( Leads::class )
			&& ! Leads::waiting( $user_id ) && Profile::complete( $user_id ) ) {
			// Not in HighLevel any more: add the student back as a contact.
			Leads::queue( $user_id );
		}
		update_user_meta( $user_id, 'oac_welcome_status', $new_customer ? 'new' : 'returning' );
		self::secure_login( $user_id );

		delete_transient( 'oac_account_state_' . $user_id );
		self::course_states( array_keys( Catalogue::storefront() ), true );
		wp_send_json( self::state() );
	}

	/**
	 * This email belongs to a student: HighLevel has a contact with it, or its account is still linked to
	 * a contact that has it, or the account has just registered and is waiting to reach HighLevel.
	 * An account whose contact now has another email moves to that email and this one is not known.
	 * When HighLevel cannot answer, or this address has looked up too many emails, it counts as known:
	 * the normal code limits then apply and nobody is wrongly turned away.
	 */
	private static function known( string $email ): bool {
		$user = get_user_by( 'email', $email );
		if ( $user && ! self::customer( $user ) ) {
			return true; // Staff: refused after the code, as before.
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

		if ( $user ) {
			$link = self::follow_contact( $user );
			if ( in_array( $link, array( 'same', 'unknown' ), true ) ) {
				return true;
			}
			if ( in_array( $link, array( 'moved', 'blocked' ), true ) ) {
				return false;
			}
		}
		$resolved = GHL_API::resolve_contact( $email );
		if ( 'existing' === $resolved['status'] ) {
			if ( $user ) {
				update_user_meta( (int) $user->ID, 'oac_ghl_contact_id', $resolved['id'] );
				self::record( 'contact_linked', (int) $user->ID, $email, array( 'contact' => $resolved['id'] ) );
			}
			return true;
		}
		if ( 'new' !== $resolved['status'] ) {
			return true;
		}
		return $user && class_exists( Leads::class ) && Leads::waiting( (int) $user->ID );
	}

	/**
	 * Compare an account with the HighLevel contact it is linked to.
	 * same: the contact still has this email. unknown: HighLevel did not answer. unlinked: no contact saved.
	 * gone: the contact was deleted (link removed). moved: the contact has a new email, and so has the account now.
	 * blocked: the contact has a new email that another account already uses, or none.
	 */
	private static function follow_contact( $user ): string {
		$user_id = (int) $user->ID;
		$id = (string) get_user_meta( $user_id, 'oac_ghl_contact_id', true );
		if ( '' === $id || ! class_exists( Leads::class ) ) {
			return '' === $id ? 'unlinked' : 'unknown';
		}
		$now = Leads::contact_email( $id );
		if ( null === $now ) {
			return 'unknown';
		}
		if ( strtolower( trim( (string) $user->user_email ) ) === $now ) {
			return 'same';
		}
		$old = strtolower( trim( (string) $user->user_email ) );
		if ( 'gone' === $now ) {
			delete_user_meta( $user_id, 'oac_ghl_contact_id' );
			self::record( 'contact_deleted', $user_id, $old, array( 'contact' => $id ) );
			return 'gone';
		}
		if ( '' === $now || get_user_by( 'email', $now ) || ! self::change_email( $user_id, $now ) ) {
			return 'blocked';
		}
		self::record( 'email_changed', $user_id, $now, array( 'from' => $old, 'to' => $now, 'reason' => 'Changed in HighLevel' ) );
		return 'moved';
	}

	/** The one student account linked to this contact, moved to the contact's (verified) email. */
	private static function linked_account( string $contact_id, string $email ) {
		$users = get_users( array(
			'meta_key'   => 'oac_ghl_contact_id',
			'meta_value' => $contact_id,
			'number'     => 2,
		) );
		if ( 1 !== count( $users ) || ! self::customer( $users[0] ) || ! self::change_email( (int) $users[0]->ID, $email ) ) {
			return false;
		}
		self::record( 'email_changed', (int) $users[0]->ID, $email, array(
			'from' => strtolower( (string) $users[0]->user_email ), 'to' => $email, 'reason' => 'Signed in with the new email from HighLevel',
		) );
		return get_userdata( (int) $users[0]->ID );
	}

	private static function record( string $event, int $user_id, string $email, array $data = array() ): void {
		if ( class_exists( Activity::class ) ) {
			Activity::log( $event, $user_id, $email, $data );
		}
	}

	private static function change_email( int $user_id, string $email ): bool {
		add_filter( 'send_email_change_email', '__return_false' );
		$result = wp_update_user( array( 'ID' => $user_id, 'user_email' => $email ) );
		remove_filter( 'send_email_change_email', '__return_false' );
		delete_transient( 'oac_account_state_' . $user_id );
		return ! is_wp_error( $result );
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
