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
		$parts = wp_parse_url( $url );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 'app.onlineastrologyclasses.com' !== strtolower( $parts['host'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || '' === ( $parts['path'] ?? '' ) ) {
			return '';
		}
		return $url;
	}

	public static function save_checkout_url( string $url ): string {
		if ( ! current_user_can( 'manage_options' ) || ! self::staging() ) {
			return 'blocked';
		}
		$url = trim( $url );
		$parts = $url ? wp_parse_url( $url ) : array();
		if ( '' !== $url && ( 'https' !== ( $parts['scheme'] ?? '' )
			|| 'app.onlineastrologyclasses.com' !== strtolower( $parts['host'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || '' === ( $parts['path'] ?? '' ) ) ) {
			return 'invalid';
		}
		return update_option( self::CHECKOUT_OPTION, $url, false ) ? 'saved' : 'save_failed';
	}
}
