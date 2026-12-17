<?php
namespace OAC\Commerce;
defined( 'ABSPATH' ) || exit;

final class Verification {
	private static function hash( string $value ): string {
		return hash_hmac( 'sha256', $value, wp_salt( 'auth' ) );
	}

	public static function send_challenge( string $email ): string {
		return self::send( 'oac_account_' . self::hash( strtolower( trim( $email ) ) ), $email );
	}

	public static function verify_challenge( string $email, string $code ): bool {
		$session = 'oac_account_' . self::hash( strtolower( trim( $email ) ) );
		global $wpdb;
		$lock = hash( 'sha256', $session );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return false;
		}
		try {
			return self::consume_code( $session, $email, $code );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function consume_code( string $session, string $email, string $code ): bool {
		$state = get_transient( $session );
		if ( ! is_array( $state ) || ( $state['until'] ?? 0 ) <= time()
			|| ! isset( $state['digest'] ) || ( $state['attempts'] ?? 0 ) >= 5
			|| strtolower( trim( $state['email'] ?? '' ) ) !== strtolower( trim( $email ) ) ) {
			return false;
		}
		$state['attempts'] = (int) $state['attempts'] + 1;
		if ( ! set_transient( $session, $state, max( 1, $state['until'] - time() ) ) ) {
			return false;
		}
		if ( ! preg_match( '/^\d{6}$/D', $code )
			|| ! hash_equals( $state['digest'], self::hash( $session . $state['email'] . $code ) ) ) {
			return false;
		}
		return (bool) delete_transient( $session );
	}

	private static function send( string $session, $input ): string {
		$email = is_string( $input ) ? strtolower( trim( $input ) ) : '';
		if ( ! is_email( $email ) || strlen( $email ) > 254 ) {
			return 'invalid';
		}
		global $wpdb;
		$lock = 'oac_otp_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return 'wait';
		}
		try {
			$limits = array(
				'session:' . $session => 5,
				'email:' . $email => 5,
				'ip:' . ( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) => 25,
			);
			$updates = array();
			foreach ( $limits as $subject => $limit ) {
				$key = 'oac_limit_' . self::hash( $subject );
				$times = array_filter( (array) get_transient( $key ), static function ( $t ) {
					return $t > time() - 3600;
				} );
				if ( count( $times ) >= $limit || ( 5 === $limit && $times && max( $times ) > time() - 60 ) ) {
					return 'wait';
				}
				$times[] = time();
				$updates[ $key ] = $times;
			}
			foreach ( $updates as $key => $times ) {
				if ( ! set_transient( $key, $times, 3600 ) ) {
					return 'wait';
				}
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		$code = sprintf( '%06d', random_int( 0, 999999 ) );
		$challenge = array(
			'email' => $email, 'digest' => self::hash( $session . $email . $code ),
			'until' => time() + 600, 'attempts' => 0,
		);
		if ( ! set_transient( $session, $challenge, 600 ) ) {
			return 'retry';
		}
		if ( ! wp_mail( $email, 'Your OAC verification code', "Your verification code is $code. It expires in 10 minutes. Do not share it." ) ) {
			delete_transient( $session );
			return 'retry';
		}
		return 'sent';
	}

	// The caller holds the cart lock. The student lock also covers competing browser sessions.
	private static function reserve( string $email, string $session, array $keys ): bool {
		global $wpdb;
		$identity = self::hash( Config::ids()['location_id'] . '|' . $email );
		$key = 'oac_holds_' . $identity;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $identity ) ) ) {
			return false;
		}
		try {
			$holds = get_transient( $key ) ?: array();
			foreach ( $holds as $course => $hold ) {
				if ( $hold['until'] <= time() ) {
					unset( $holds[ $course ] );
				}
			}
			$before = $holds;
			foreach ( $keys as $course ) {
				if ( isset( $holds[ $course ] ) && $holds[ $course ]['session'] !== $session ) {
					return false;
				}
				$holds[ $course ] = array( 'session' => $session, 'until' => time() + 300 );
			}
			return $holds === $before || set_transient( $key, $holds, 300 );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $identity ) );
		}
	}

	public static function reserve_courses( string $email, array $keys, string $cart ): bool {
		$session = 'oac_customer_' . self::hash( $cart );
		return self::reserve( $email, $session, $keys );
	}

	public static function handle( string $cart, array $input, array $items, bool $ready, int $deadline ): array {
		$session = 'oac_student_' . self::hash( $cart );
		$op = $input['op'];
		$message = '';
		$state = get_transient( $session );
		if ( ! $state || $state['until'] <= time() ) {
			$state = array();
		}
		if ( 'change_email' === $op ) {
			delete_transient( $session );
			return array( 'pending' => false, 'message' => 'email_changed' );
		}
		if ( 'send' === $op && $ready ) {
			$message = self::send( $session, $input['email'] ?? null );
			$state = get_transient( $session ) ?: array();
		}
		if ( 'verify' === $op && $ready ) {
			$code = $input['code'] ?? '';
			$message = 'invalid_code';
			if ( isset( $state['digest'] ) && $state['attempts'] < 5 ) {
				++$state['attempts'];
				// Persist the attempt before evaluating the guess.
				if ( ! set_transient( $session, $state, max( 1, $state['until'] - time() ) ) ) {
					return array( 'message' => 'retry' );
				}
				if ( is_string( $code ) && preg_match( '/^\d{6}$/D', $code )
					&& hash_equals( $state['digest'], self::hash( $session . $state['email'] . $code ) ) ) {
					$state = array( 'email' => $state['email'], 'verified' => true, 'until' => time() + 900 );
					if ( ! set_transient( $session, $state, 900 ) ) {
						return array( 'message' => 'retry' );
					}
					$message = 'verified';
				}
			}
		}
		if ( ! $state || $state['until'] <= time() || empty( $state['verified'] ) ) {
			return array( 'pending' => isset( $state['digest'] ) && $state['attempts'] < 5, 'message' => $message );
		}
		$out = array(
			'verified' => true,
			'email' => strtolower( trim( $state['email'] ) ),
			'message' => $message,
		);
		if ( $ready && in_array( $op, array( 'verify', 'verified', 'read', 'add', 'remove', 'accept', 'check', 'reserve', 'checkout' ), true ) ) {
			$keys = array_keys( $items );
			$revision = Operations::revision();
			$eligibility_revision = hash( 'sha256', serialize( array( $keys, $revision ) ) );
			$cached = $state['eligibility'] ?? null;
			$result = null;
			if ( 'checkout' !== $op && is_array( $cached )
				&& ( $cached['revision'] ?? '' ) === $eligibility_revision
				&& ( $cached['until'] ?? 0 ) > time()
				&& is_array( $cached['courses'] ?? null ) ) {
				$result = $cached['courses'];
			} else {
				$result = GHL_API::eligibility( $state['email'], $keys );
				$state['eligibility'] = array(
					'revision' => $eligibility_revision,
					'until' => time() + 300,
					'courses' => $result,
				);
				set_transient( $session, $state, max( 1, $state['until'] - time() ) );
			}
			if ( $deadline <= time() || $state['until'] <= time() || $revision !== Operations::revision() ) {
				return array( 'message' => 'retry' );
			}
			$out['courses'] = $result;
			if ( in_array( $op, array( 'reserve', 'checkout' ), true ) ) {
				$payable = array();
				$blocked = false;
				foreach ( $keys as $key ) {
					if ( 'eligible' === ( $result[ $key ] ?? null ) ) {
						$payable[] = $key;
					} elseif ( 'owned' !== ( $result[ $key ] ?? null ) ) {
						$blocked = true;
					}
				}
				if ( $blocked ) {
					$out['message'] = 'review';
				} elseif ( ! $payable ) {
					$out['message'] = 'nothing_payable';
				} else {
					$out['message'] = self::reserve( $state['email'], $session, $payable ) ? 'reserved' : 'busy';
				}
			}
		}
		return $out;
	}

	public static function identity_hash( string $cart ): string {
		$session = 'oac_student_' . self::hash( $cart );
		$state = get_transient( $session );
		if ( ! is_array( $state ) || ( $state['until'] ?? 0 ) <= time() || empty( $state['verified'] )
			|| ! is_string( $state['email'] ?? null ) ) {
			return '';
		}
		return self::hash( Config::ids()['location_id'] . '|' . strtolower( trim( $state['email'] ) ) );
	}

	public static function hash_identity( string $location, string $email ): string {
		$email = strtolower( trim( $email ) );
		return '' !== $email && is_email( $email )
			? self::hash( $location . '|' . $email )
			: '';
	}

	public static function verified_email( string $cart ): string {
		$session = 'oac_student_' . self::hash( $cart );
		$state = get_transient( $session );
		if ( ! is_array( $state ) || ( $state['until'] ?? 0 ) <= time() || empty( $state['verified'] )
			|| ! is_string( $state['email'] ?? null ) ) {
			return '';
		}
		return strtolower( trim( $state['email'] ) );
	}
}
