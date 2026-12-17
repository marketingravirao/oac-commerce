<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class GHL_API {
	use Enrolment;
	private const LOCATION_VERSION = '2021-07-28';
	private const PAGE_SIZE = 50;

	public static function configured(): bool {
		$value = defined( 'OAC_GHL_TOKEN' ) ? OAC_GHL_TOKEN : getenv( 'OAC_GHL_TOKEN' );
		return is_string( $value ) && '' !== trim( $value );
	}

	// Prevent reflected API credentials from entering webhook diagnostics.
	public static function contains_token( string $value ): bool {
		$token = defined( 'OAC_GHL_TOKEN' ) ? OAC_GHL_TOKEN : getenv( 'OAC_GHL_TOKEN' );
		return is_string( $token ) && '' !== trim( $token ) && str_contains( $value, trim( $token ) );
	}

	public static function test_location(): string {
		$id = Config::ids()['location_id'];
		$data = self::get( '/locations/' . rawurlencode( $id ), self::LOCATION_VERSION );
		if ( is_string( $data ) ) {
			return $data;
		}
		if ( ! isset( $data->location->id ) || ! is_string( $data->location->id ) || '' === $data->location->id ) {
			return 'malformed';
		}
		return $id === $data->location->id ? 'connected' : 'mismatch';
	}

	// Return a complete ID index or a fixed error code. Never publish a partial page.
	public static function products() {
		return self::pages( 'products' );
	}

	public static function prices( string $product ) {
		if ( ! preg_match( '/^[a-f0-9]{24}$/D', $product ) ) {
			return 'invalid';
		}
		return self::pages( 'prices', $product );
	}

	public static function live_products() {
		return self::pages( 'products', '', true );
	}

	public static function live_prices( string $product ) {
		if ( ! preg_match( '/^[a-f0-9]{24}$/D', $product ) ) {
			return 'invalid';
		}
		return self::pages( 'prices', $product, true );
	}

	private static function pages( string $field, string $product = '', bool $student_read = false ) {
		$ids    = Config::ids();
		$path   = $product ? '/products/' . rawurlencode( $product ) . '/price' : '/products/';
		$params = array( 'locationId' => $ids['location_id'], 'limit' => self::PAGE_SIZE );
		if ( ! $product && $ids['store_id'] ) {
			$params['storeId']         = $ids['store_id'];
			$params['includedInStore'] = 'true';
		}
		$rows = array();
		$total = null;
		do {
			$params['offset'] = count( $rows );
			$page = self::get( $path . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ), 'v3', $student_read );
			if ( is_string( $page ) ) {
				return $page;
			}
			$list = $page->$field ?? null;
			$count = $page->total ?? null;
			if ( 'products' === $field && is_array( $count ) ) {
				if ( count( $count ) > 1 ) {
					return 'pagination';
				}
				$count = $count ? ( $count[0]->total ?? null ) : 0;
			}
			if ( ! is_array( $list ) || count( $list ) > self::PAGE_SIZE || ! is_int( $count ) || $count < 0
				|| ( null !== $total && $total !== $count ) || ( ! $list && $count > 0 ) ) {
				return 'pagination';
			}
			$total = $count;
			foreach ( $list as $item ) {
				$key = $item->_id ?? null;
				if ( ! is_string( $key ) || '' === $key || isset( $rows[ $key ] ) ) {
					return 'pagination';
				}
				$rows[ $key ] = self::project( $item );
			}
		} while ( count( $rows ) < $total );
		return count( $rows ) === $total ? $rows : 'pagination';
	}

	// Do not export unrelated account, provider or user metadata from the client.
	private static function project( object $item ): object {
		$fields = array(
			'_id', 'name', 'locationId', 'productType', 'availableInStore', 'includedInStore',
			'active', 'isActive', 'isAvailable', 'enabled', 'deleted', 'isDeleted', 'archived',
			'isArchived', 'deletedAt', 'archivedAt', 'status', 'trackInventory', 'availableQuantity',
			'allowOutOfStockPurchases', 'type', 'currency', 'amount', 'variantOptionIds',
			'product', 'productId', 'isDigitalProduct', 'description', 'image', 'compareAtPrice',
		);
		return (object) array_intersect_key( (array) $item, array_flip( $fields ) );
	}

	// Only internal callers construct paths. Never forward headers, raw bodies or transport errors.
	private static function get( string $path, string $version, bool $student_read = false ) {
		$store_read = 'v3' === $version && Catalogue::syncing() && 0 === strpos( $path, '/products/' );
		if ( ! Config::staging() || ( ! $student_read && ! $store_read && ! current_user_can( 'manage_options' ) ) ) {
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
				'https://services.leadconnectorhq.com' . $path,
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => self::LOCATION_VERSION === $version ? 262144 : 2097152,
					'headers'             => array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/json',
						'Version'       => $version,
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

		$data = json_decode( wp_remote_retrieve_body( $response ), false, 64, JSON_BIGINT_AS_STRING );
		if ( ! is_object( $data ) || false !== strpos( (string) json_encode( $data, JSON_UNESCAPED_SLASHES ), $token ) ) {
			return 'malformed';
		}
		return $data;
	}
}
