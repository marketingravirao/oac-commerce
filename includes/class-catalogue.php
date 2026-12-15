<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Catalogue {
	private const CACHE = 'oac_catalogue_v2';
	public const TTL = 300;

	public static function clear(): void {
		delete_transient( self::CACHE );
	}

	// INR values in GHL are major units. Reject fractions of a paise and overflow.
	public static function minor( $amount ): ?int {
		if ( is_float( $amount ) ) {
			$amount = json_encode( $amount );
		}
		if ( ( ! is_int( $amount ) && ! is_string( $amount ) )
			|| ! preg_match( '/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/D', (string) $amount, $parts ) ) {
			return null;
		}
		$digits = ltrim( $parts[1] . str_pad( $parts[2] ?? '', 2, '0' ), '0' );
		return '' !== $digits && (string) (int) $digits === $digits ? (int) $digits : null;
	}

	private static function available( $item, string $location ): bool {
		if ( ! is_object( $item ) || ! is_string( $item->name ?? null ) || '' === trim( $item->name )
			|| ( property_exists( $item, 'locationId' ) && $location !== $item->locationId ) ) {
			return false;
		}
		foreach ( array( 'active', 'isActive', 'availableInStore', 'isAvailable', 'enabled', 'includedInStore', 'isDigitalProduct' ) as $flag ) {
			if ( property_exists( $item, $flag ) && true !== $item->$flag ) {
				return false;
			}
		}
		foreach ( array( 'deleted', 'isDeleted', 'archived', 'isArchived' ) as $flag ) {
			if ( property_exists( $item, $flag ) && false !== $item->$flag ) {
				return false;
			}
		}
		if ( isset( $item->deletedAt ) || isset( $item->archivedAt )
			|| ( property_exists( $item, 'status' ) && ! in_array( $item->status, array( 'active', 'ACTIVE' ), true ) ) ) {
			return false;
		}
		if ( ! property_exists( $item, 'trackInventory' ) || false === $item->trackInventory ) {
			return true;
		}
		return true === $item->trackInventory && ( true === ( $item->allowOutOfStockPurchases ?? false )
			|| ( is_int( $item->availableQuantity ?? null ) && $item->availableQuantity > 0 ) );
	}

	private static function quote( $price, string $product, string $location ): ?array {
		if ( ! self::available( $price, $location ) || 'one_time' !== ( $price->type ?? null )
			|| 'INR' !== ( $price->currency ?? null )
			|| ( property_exists( $price, 'variantOptionIds' ) && array() !== $price->variantOptionIds )
			|| ( property_exists( $price, 'product' ) && $price->product !== $product )
			|| ( property_exists( $price, 'productId' ) && $price->productId !== $product ) ) {
			return null;
		}
		$minor = self::minor( $price->amount ?? null );
		return null === $minor ? null : array( 'currency' => $price->currency, 'amount_minor' => $minor );
	}

	// Disabled rows can be inspected in admin diagnostics but never enter courses.
	public static function read( bool $refresh = false ): array {
		if ( ! current_user_can( 'manage_options' ) || ! Config::staging() ) {
			return array( 'error' => 'blocked' );
		}
		return self::snapshot( $refresh );
	}

	private static $refilling = false;

	public static function refilling(): bool {
		return self::$refilling;
	}

	// Only enabled public fields leave this method. Visitors cannot force a refresh.
	public static function storefront( &$remaining ): array {
		$remaining = 0;
		if ( ! Config::staging() ) {
			return array();
		}
		$data = self::snapshot( false );
		if ( 'refresh' === ( $data['error'] ?? null ) && array_filter( array_column( Mappings::all(), 'enabled' ) ) ) {
			$data = Operations::locked( Operations::revision(), static function () {
				if ( get_transient( 'oac_refill_wait' ) ) {
					return array();
				}
				set_transient( 'oac_refill_wait', 1, 60 );
				self::$refilling = true;
				try {
					$fresh = self::snapshot( true );
					Operations::record( 'refresh', $fresh['error'] ?? 'refreshed' );
					return $fresh;
				} finally {
					self::$refilling = false;
				}
			} );
		}
		$remaining = max( 0, ( $data['time'] ?? 0 ) + self::TTL - time() );
		$public = array();
		foreach ( $data['courses'] ?? array() as $key => $course ) {
			$public[ $key ] = array_intersect_key( $course, array_flip( array( 'key', 'name', 'amount_minor', 'currency' ) ) );
		}
		return $public;
	}

	private static function snapshot( bool $refresh ): array {
		$ids = Config::ids();
		$rows = Mappings::all();
		$hash = hash( 'sha256', serialize( array( $ids, $rows ) ) );
		if ( ! $ids['location_id'] || ! $ids['store_id'] ) {
			return array( 'error' => 'configuration' );
		}
		if ( $refresh ) {
			self::clear();
			$products = GHL_API::products();
			if ( is_string( $products ) ) {
				return array( 'error' => $products );
			}
			$cache = array( 'hash' => $hash, 'time' => time(), 'quotes' => array() );
			foreach ( $rows as $key => $row ) {
				if ( ! self::valid_row( $row, $key ) ) {
					continue;
				}
				$product = $products[ $row['product'] ] ?? null;
				if ( ! self::available( $product, $ids['location_id'] )
					|| ( $product->locationId ?? null ) !== $ids['location_id']
					|| true !== ( $product->availableInStore ?? null )
					|| ! in_array( $product->productType ?? null, array( 'DIGITAL', 'digital' ), true ) ) {
					continue;
				}
				// The dedicated endpoint can return prices even when hasPrices is false.
				$prices = GHL_API::prices( $row['product'] );
				if ( is_string( $prices ) ) {
					return array( 'error' => $prices );
				}
				$quote = self::quote( $prices[ $row['price'] ] ?? null, $row['product'], $ids['location_id'] );
				if ( $quote ) {
					$cache['quotes'][ $key ] = $quote;
				}
			}
			set_transient( self::CACHE, $cache, self::TTL );
		} else {
			$cache = get_transient( self::CACHE );
		}
		if ( ! is_array( $cache ) || ! is_int( $cache['time'] ?? null ) || $cache['time'] > time() || ( $cache['hash'] ?? '' ) !== $hash
			|| ( $cache['time'] ?? 0 ) <= time() - self::TTL || ! is_array( $cache['quotes'] ?? null ) ) {
			return array( 'error' => 'refresh' );
		}
		$result = array( 'time' => $cache['time'], 'courses' => array(), 'preview' => array() );
		foreach ( $rows as $key => $row ) {
			$quote = $cache['quotes'][ $key ] ?? null;
			if ( ! self::valid_row( $row, $key ) || ! is_int( $quote['amount_minor'] ?? null )
				|| $quote['amount_minor'] <= 0 || 'INR' !== ( $quote['currency'] ?? null ) ) {
				continue;
			}
			$result['preview'][ $key ] = $quote;
			if ( $row['enabled'] ) {
				$result['courses'][ $key ] = array_merge( $row, $quote );
			}
		}
		return $result;
	}

	private static function valid_row( $row, $key ): bool {
		return is_array( $row ) && ( $row['key'] ?? null ) === $key && Mappings::valid( $row );
	}
}
