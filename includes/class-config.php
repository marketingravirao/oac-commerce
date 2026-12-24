<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Config {
	public const OPTION = 'oac_commerce_ids';
	// WordPress environment types allowed to run commerce.
	private const ENVIRONMENTS = array( 'production', 'staging' );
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
		return self::active() && defined( 'OAC_COMMERCE_WEBHOOK_DIAGNOSTICS' ) && true === OAC_COMMERCE_WEBHOOK_DIAGNOSTICS;
	}

	public static function webhook_receiver_enabled(): bool {
		return self::active() && ( self::webhook_diagnostics() || self::enrolment_processing() );
	}

	public static function enrolment_processing(): bool {
		return self::enrolment_execution_context() && self::enrolment_flags_enabled();
	}

	public static function enrolment_execution_context(): bool {
		if ( 'cli' === PHP_SAPI ) {
			return defined( 'WP_CLI' ) && true === WP_CLI && self::cli_configuration_valid();
		}
		return self::active();
	}

	public static function cli_enrolment_eligible(): bool {
		return self::cli_configuration_valid() && self::enrolment_flags_enabled();
	}

	public static function enrolment_block_reason(): ?string {
		if ( ! self::environment_allowed() ) {
			return 'environment_not_allowed';
		}
		if ( '' === self::host() ) {
			return 'site_url_invalid';
		}
		if ( ! defined( 'OAC_COMMERCE_ENROLMENT_ENABLED' ) || true !== OAC_COMMERCE_ENROLMENT_ENABLED ) {
			return 'enrolment_disabled';
		}
		if ( ! defined( 'OAC_COMMERCE_ENROLMENT_START_AT' ) || ! is_string( OAC_COMMERCE_ENROLMENT_START_AT ) ) {
			return 'start_boundary_missing';
		}
		if ( ! self::valid_processing_start( OAC_COMMERCE_ENROLMENT_START_AT ) ) {
			return 'start_boundary_invalid';
		}
		if ( 'cli' === PHP_SAPI && ( ! defined( 'WP_CLI' ) || true !== WP_CLI ) ) {
			return 'wp_cli_required';
		}
		if ( 'cli' !== PHP_SAPI ) {
			if ( ! is_ssl() ) {
				return 'https_required';
			}
			if ( ! self::request_host_matches() ) {
				return 'site_host_required';
			}
		}
		return null;
	}

	/**
	 * Website enquiries reach HighLevel from a site request, from WP-Cron or from WP-CLI
	 * (server cron), always in an allowed environment on the site's own HTTPS host.
	 */
	public static function enquiry_context(): bool {
		if ( 'cli' === PHP_SAPI ) {
			return defined( 'WP_CLI' ) && true === WP_CLI && self::cli_configuration_valid();
		}
		return self::active() || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() && self::cli_configuration_valid() );
	}

	private static function enrolment_flags_enabled(): bool {
		return defined( 'OAC_COMMERCE_ENROLMENT_ENABLED' ) && true === OAC_COMMERCE_ENROLMENT_ENABLED
			&& defined( 'OAC_COMMERCE_ENROLMENT_START_AT' ) && is_string( OAC_COMMERCE_ENROLMENT_START_AT )
			&& self::valid_processing_start( OAC_COMMERCE_ENROLMENT_START_AT );
	}

	private static function environment_allowed(): bool {
		return in_array( wp_get_environment_type(), self::ENVIRONMENTS, true );
	}

	private static function cli_configuration_valid(): bool {
		return self::environment_allowed() && '' !== self::host();
	}

	/**
	 * The site's own host, read from the WordPress Address and Site Address.
	 * Both must use HTTPS on the same host and the default port. If the optional
	 * OAC_COMMERCE_HOST constant is defined, the host must also equal it.
	 * Returns an empty string when the configuration is not acceptable.
	 */
	public static function host(): string {
		$host = '';
		foreach ( array( 'home', 'siteurl' ) as $key ) {
			$url = wp_parse_url( (string) get_option( $key ) );
			$current = is_array( $url ) ? strtolower( (string) ( $url['host'] ?? '' ) ) : '';
			if ( ! is_array( $url ) || 'https' !== ( $url['scheme'] ?? '' ) || '' === $current
				|| 443 !== ( $url['port'] ?? 443 )
				|| isset( $url['user'] ) || isset( $url['pass'] )
				|| ( '' !== $host && $host !== $current ) ) {
				return '';
			}
			$host = $current;
		}
		if ( defined( 'OAC_COMMERCE_HOST' )
			&& ( ! is_string( OAC_COMMERCE_HOST ) || strtolower( OAC_COMMERCE_HOST ) !== $host ) ) {
			return '';
		}
		return $host;
	}

	public static function origin(): string {
		$host = self::host();
		return '' === $host ? '' : 'https://' . $host;
	}

	private static function request_host_matches(): bool {
		$host = self::host();
		$request = strtolower( $_SERVER['HTTP_HOST'] ?? '' );
		return '' !== $host && in_array( $request, array( $host, $host . ':443' ), true );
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

	/**
	 * Commerce runs only in an allowed WordPress environment, over HTTPS,
	 * when the request host is the site's own configured host.
	 */
	public static function active(): bool {
		return self::environment_allowed() && is_ssl() && self::request_host_matches();
	}

	/** @deprecated Kept for themes that still call it. Use active(). */
	public static function staging(): bool {
		return self::active();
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
		if ( ! current_user_can( 'manage_options' ) || ! self::active() ) {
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
		if ( ! current_user_can( 'manage_options' ) || ! self::active() ) {
			return 'blocked';
		}
		$url = trim( $url );
		if ( ! self::valid_checkout_url( $url ) ) {
			return 'invalid';
		}
		// update_option() returns false for an unchanged value, which is not a failure.
		if ( get_option( self::CHECKOUT_OPTION, '' ) === $url ) {
			return 'saved';
		}
		return update_option( self::CHECKOUT_OPTION, $url, false ) ? 'saved' : 'save_failed';
	}
}
