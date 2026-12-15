<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class GHL_API {
	private const LOCATION_VERSION = '2021-07-28';

	// Only return fixed result codes. Never forward headers, bodies or transport errors.
	public static function test_location(): string {
		if ( ! current_user_can( 'manage_options' ) || ! Config::staging() ) {
			return 'blocked';
		}
		$id = Config::ids()['location_id'];
		if ( '' === $id ) {
			return 'invalid';
		}

		$token = defined( 'OAC_GHL_TOKEN' ) ? OAC_GHL_TOKEN : getenv( 'OAC_GHL_TOKEN' );
		if ( ! is_string( $token ) || ! preg_match( '/\A[A-Za-z0-9._~+\/-]+=*\z/', $token ) ) {
			return 'credential';
		}

		try {
			$response = wp_safe_remote_get(
				'https://services.leadconnectorhq.com/locations/' . rawurlencode( $id ),
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => 262144,
					'headers'             => array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/json',
						'Version'       => self::LOCATION_VERSION,
					),
				)
			);
		} catch ( \Throwable $error ) {
			return 'transport';
		}
		if ( is_wp_error( $response ) ) {
			return 'transport';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		switch ( $status ) {
			case 401:
				return 'unauthorized';
			case 403:
				return 'forbidden';
			case 404:
				return 'missing';
			case 408:
			case 504:
				return 'transport';
			case 429:
				return 'limited';
			case 200:
				break;
			default:
				return $status >= 500 ? 'unavailable' : 'unexpected';
		}

		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! isset( $data->location->id ) || ! is_string( $data->location->id ) || '' === $data->location->id ) {
			return 'malformed';
		}
		return $id === $data->location->id ? 'connected' : 'mismatch';
	}
}
