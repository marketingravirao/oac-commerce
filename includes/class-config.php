<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Config {
	public const HOST = 'staging.onlineastrologyclasses.com';
	public const OPTION = 'oac_commerce_ids';
	private const EMPTY_IDS = array(
		'location_id' => '',
		'store_id'    => '',
	);
	private const CHECKOUT_OPTION = 'oac_commerce_checkout_url';
	private const CHECKOUT_HOSTS = array(
		'app.onlineastrologyclasses.com',
		'store.onlineastrologyclasses.com',
	);

	public static function webhook_diagnostics(): bool {
		return self::staging() && defined( 'OAC_COMMERCE_WEBHOOK_DIAGNOSTICS' ) && true === OAC_COMMERCE_WEBHOOK_DIAGNOSTICS;
	}

	public static function webhook_receiver_enabled(): bool {
		return self::staging() && ( self::webhook_diagnostics() || self::enrolment_processing() );
	}

	public static function enrolment_processing(): bool {
		return self::staging()
			&& defined( 'OAC_COMMERCE_ENROLMENT_ENABLED' ) && true === OAC_COMMERCE_ENROLMENT_ENABLED
			&& defined( 'OAC_COMMERCE_TEST_ENROLMENT_ENABLED' ) && true === OAC_COMMERCE_TEST_ENROLMENT_ENABLED
			&& defined( 'OAC_COMMERCE_ENROLMENT_START_AT' ) && is_string( OAC_COMMERCE_ENROLMENT_START_AT )
			&& self::valid_processing_start( OAC_COMMERCE_ENROLMENT_START_AT );
	}

	private static function valid_processing_start( string $value ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value, $parts )
			|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return false;
		}
		try {
			new \DateTimeImmutable( $value );
			return true;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	public static function webhook_configured(): bool {
		return defined( 'OAC_COMMERCE_WEBHOOK_SECRET' ) && is_string( OAC_COMMERCE_WEBHOOK_SECRET )
			&& 1 === preg_match( '/^[!-~]{1,512}$/D', OAC_COMMERCE_WEBHOOK_SECRET )
			&& ! GHL_API::contains_token( OAC_COMMERCE_WEBHOOK_SECRET );
	}

	public static function webhook_matches( $header ): bool {
		return self::webhook_configured() && is_string( $header ) && hash_equals( OAC_COMMERCE_WEBHOOK_SECRET, $header );
	}

	public static function checkout_origin(): string {
		$url = self::checkout_url();
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		return 'https://' . strtolower( $parts['host'] );
	}

	private static function valid_checkout_url( string $url ): bool {
		if ( '' === $url ) {
			return true;
		}
		if ( strlen( $url ) > 500 ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return 'https' === ( $parts['scheme'] ?? '' )
			&& in_array( strtolower( $parts['host'] ?? '' ), self::CHECKOUT_HOSTS, true )
			&& 443 === ( $parts['port'] ?? 443 )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& '' !== ( $parts['path'] ?? '' )
			&& ! isset( $parts['fragment'] );
	}

	public static function staging(): bool {
		if ( 'staging' !== wp_get_environment_type() || ! is_ssl() ) {
			return false;
		}

		$host = strtolower( $_SERVER['HTTP_HOST'] ?? '' );
		if ( ! in_array( $host, array( self::HOST, self::HOST . ':443' ), true ) ) {
			return false;
		}

		foreach ( array( 'home', 'siteurl' ) as $key ) {
			$url = wp_parse_url( (string) get_option( $key ) );
			if ( 'https' !== ( $url['scheme'] ?? '' )
				|| self::HOST !== strtolower( $url['host'] ?? '' )
				|| 443 !== ( $url['port'] ?? 443 )
				|| isset( $url['user'] ) || isset( $url['pass'] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function valid( array $ids ): bool {
		foreach ( self::EMPTY_IDS as $key => $unused ) {
			if ( ! isset( $ids[ $key ] ) || ! is_string( $ids[ $key ] ) ) {
				return false;
			}
			if ( 'store_id' === $key && '' === $ids[ $key ] ) {
				continue;
			}
			if ( ! preg_match( '/\A[A-Za-z0-9]{1,64}\z/', $ids[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	public static function ids(): array {
		$ids = get_option( self::OPTION, array() );
		return is_array( $ids ) && self::valid( $ids )
			? array_replace( self::EMPTY_IDS, array_intersect_key( $ids, self::EMPTY_IDS ) )
			: self::EMPTY_IDS;
	}

	public static function save( array $input ): string {
		if ( ! current_user_can( 'manage_options' ) || ! self::staging() ) {
			return 'blocked';
		}
		$ids = array_intersect_key( $input, self::EMPTY_IDS );
		if ( ! self::valid( $ids ) ) {
			return 'invalid';
		}
		if ( self::ids() === $ids ) {
			return 'saved';
		}
		if ( update_option( self::OPTION, $ids, false ) ) {
			return 'saved';
		}
		return 'save_failed';
	}

	public static function checkout_url(): string {
		$url = get_option( self::CHECKOUT_OPTION, '' );
		if ( ! is_string( $url ) ) {
			return '';
		}
		if ( ! self::valid_checkout_url( $url ) ) {
			return '';
		}
		return $url;
	}

	public static function save_checkout_url( string $url ): string {
		if ( ! current_user_can( 'manage_options' ) || ! self::staging() ) {
			return 'blocked';
		}
		$url = trim( $url );
		if ( ! self::valid_checkout_url( $url ) ) {
			return 'invalid';
		}
		return update_option( self::CHECKOUT_OPTION, $url, false ) ? 'saved' : 'save_failed';
	}
}
