<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Catalogue {
	private const EVENT = 'oac_daily_catalogue_sync';
	// Display policy only. GHL owns billing location and final payment charges.
	private const INDIA_GST_PERCENT = 18;

	public static function india_estimate( int $amount ): array {
		$tax = intdiv( $amount, 100 ) * self::INDIA_GST_PERCENT
			+ intdiv( ( $amount % 100 ) * self::INDIA_GST_PERCENT + 50, 100 );
		return array( 'subtotal_minor' => $amount, 'tax_minor' => $tax,
			'total_minor' => $amount <= PHP_INT_MAX - $tax ? $amount + $tax : null );
	}

	/**
	 * Whether a charged order amount fits the course base prices. GHL owns the
	 * billing-location tax decision, so the charge may be the base subtotal
	 * (no tax) or the subtotal plus GST of at most the India rate, with one
	 * paisa of rounding allowance per course. Anything else needs review.
	 */
	public static function charge_matches( array $amounts, int $charged ): bool {
		$subtotal = 0;
		$max_tax = 0;
		foreach ( $amounts as $amount ) {
			if ( ! is_int( $amount ) || $amount < 1 || $amount > PHP_INT_MAX / 4 ) {
				return false;
			}
			$subtotal += $amount;
			$max_tax += self::india_estimate( $amount )['tax_minor'] + 1;
			if ( $subtotal > PHP_INT_MAX / 4 ) {
				return false;
			}
		}
		return $amounts && $charged >= $subtotal && $charged <= $subtotal + $max_tax;
	}

	public static function tax_label( array $course = array() ): string {
		return '+ ' . self::INDIA_GST_PERCENT . '% GST for students based in India';
	}

	public static function totals( array $keys, array $courses ): array {
		$out = array( 'subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0 );
		foreach ( $keys as $key ) {
			$amount = $courses[ $key ]['amount_minor'] ?? null;
			$estimate = is_int( $amount ) && $amount >= 0 ? self::india_estimate( $amount ) : array();
			foreach ( $out as $field => $value ) {
				$part = $estimate[ $field ] ?? null;
				$out[ $field ] = null === $value || null === $part || $value > PHP_INT_MAX - $part ? null : $value + $part;
			}
		}
		return $out;
	}

	public static function option(): string {
		return 'oac_snapshot_' . hash( 'sha256', serialize( Config::ids() ) );
	}

	public static function register(): void {
		add_action( self::EVENT, array( self::class, 'daily' ) );
		add_filter( 'acf/format_value/name=course_price', array( self::class, 'course_price' ), 20, 2 );
		register_deactivation_hook( PLUGIN_FILE, array( self::class, 'unschedule' ) );
		if ( Config::active() && ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_event( time() + 60, 'daily', self::EVENT );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}

	public static function daily(): void {
		if ( ! wp_doing_cron() || ! Config::active() ) {
			return;
		}
		Operations::locked( Operations::revision(), static function () {
			self::$syncing = true;
			try {
				$result = self::snapshot( true );
				Operations::record( 'refresh', $result['error'] ?? 'refreshed' );
			} finally {
				self::$syncing = false;
			}
		} );
	}

	public static function course_price( $value, $post ) {
		if ( ! Config::active() || ! is_numeric( $post ) ) {
			return $value;
		}
		foreach ( Mappings::all() as $key => $row ) {
			if ( '' !== $row['post'] && (string) $post === $row['post'] ) {
				$amount = self::storefront()[ $key ]['amount_minor'] ?? null;
				return null === $amount ? '' : sprintf( 'INR %d.%02d', intdiv( $amount, 100 ), $amount % 100 ) . ' ' . self::tax_label();
			}
		}
		return $value;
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
		if ( ! current_user_can( 'manage_options' ) || ! Config::active() ) {
			return array( 'error' => 'blocked' );
		}
		return self::snapshot( $refresh );
	}

	private static $syncing = false;

	public static function syncing(): bool {
		return self::$syncing;
	}

	public static function storefront( ?string $only = null ): array {
		if ( ! Config::active() ) {
			return array();
		}
		$data = self::snapshot( false, $only );
		$public = array();
		foreach ( $data['courses'] ?? array() as $key => $course ) {
			$public[ $key ] = array_intersect_key( $course, array_flip( array( 'key', 'name', 'amount_minor', 'currency' ) ) );
			$public[ $key ]['tax_label'] = self::tax_label();
			$public[ $key ]['post'] = (int) ( $course['post'] ?? 0 );
		}
		return $public;
	}

	public static function authoritative( array $keys ): array|string {
		$ids = Config::ids();
		if ( '' === $ids['location_id'] || '' === $ids['store_id'] ) {
			return 'configuration';
		}
		$products = GHL_API::live_products();
		if ( is_string( $products ) ) {
			return $products;
		}
		$out = array();
		foreach ( $keys as $key ) {
			$row = Mappings::all()[ $key ] ?? null;
			if ( ! is_array( $row ) || empty( $row['enabled'] ) || ! self::valid_row( $row, $key ) ) {
				return 'invalid';
			}
			$product = $products[ $row['product'] ] ?? null;
			if ( ! self::available( $product, $ids['location_id'] )
				|| true !== ( $product->availableInStore ?? null )
				|| ! in_array( $product->productType ?? null, array( 'DIGITAL', 'digital' ), true )
				|| $ids['location_id'] !== ( $product->locationId ?? null ) ) {
				return 'stale';
			}
			$prices = GHL_API::live_prices( $row['product'] );
			if ( is_string( $prices ) ) {
				return $prices;
			}
			$price = $prices[ $row['price'] ] ?? null;
			$quote = self::quote( $price, $row['product'], $ids['location_id'] );
			if ( null === $quote ) {
				return 'stale';
			}
			$out[ $key ] = array(
				'product' => $row['product'], 'price' => $row['price'],
				'name' => sanitize_text_field( $product->name ), 'amount_minor' => $quote['amount_minor'],
			);
		}
		return $out;
	}

	private static function snapshot( bool $refresh, ?string $only = null ): array {
		$ids = Config::ids();
		$rows = Mappings::all();
		if ( ! $refresh && null !== $only ) {
			$rows = array_intersect_key( $rows, array( $only => true ) );
		}
		$option = self::option();
		if ( ! $ids['location_id'] || ! $ids['store_id'] ) {
			return array( 'error' => 'configuration' );
		}
		$cache = get_option( $option, null );
		if ( $refresh ) {
			$products = GHL_API::products();
			if ( is_string( $products ) ) {
				return array( 'error' => $products );
			}
			$next = array( 'quotes' => array(), 'products' => array() );
			foreach ( $rows as $key => $row ) {
				// Snapshot payment identities independently of current display and eligibility rules.
				if ( ! preg_match( '/^[0-9a-f]{24}$/D', $row['product'] ?? '' )
					|| ! preg_match( '/^[0-9a-f]{24}$/D', $row['price'] ?? '' ) ) {
					return array( 'error' => 'invalid' );
				}
				$product = $products[ $row['product'] ] ?? null;
				if ( $product && ( ! isset( $product->name, $product->productType, $product->locationId )
					|| ! is_bool( $product->availableInStore ?? null ) ) ) {
					return array( 'error' => 'malformed' );
				}
				if ( ! self::available( $product, $ids['location_id'] )
					|| ( $product->locationId ?? null ) !== $ids['location_id']
					|| true !== ( $product->availableInStore ?? null )
					|| ! in_array( $product->productType ?? null, array( 'DIGITAL', 'digital' ), true ) ) {
					continue;
				}
				$next['products'][ $row['product'] ] = array(
					'name' => sanitize_text_field( $product->name ),
					'description' => is_string( $product->description ?? null ) ? sanitize_textarea_field( $product->description ) : '',
					'image' => is_string( $product->image ?? null ) && 0 === strpos( $product->image, 'https://' ) ? esc_url_raw( $product->image, array( 'https' ) ) : '',
				);
				// The dedicated endpoint can return prices even when hasPrices is false.
				$prices = GHL_API::prices( $row['product'] );
				if ( is_string( $prices ) ) {
					return array( 'error' => $prices );
				}
				$price = $prices[ $row['price'] ] ?? null;
				if ( $price && ( ! isset( $price->name, $price->type, $price->currency, $price->amount )
					|| ( 'INR' === $price->currency && 'one_time' === $price->type && null === self::minor( $price->amount ) ) ) ) {
					return array( 'error' => 'malformed' );
				}
				$quote = self::quote( $price, $row['product'], $ids['location_id'] );
				if ( $quote ) {
					$compare = self::minor( $price->compareAtPrice ?? null );
					if ( $compare > $quote['amount_minor'] ) {
						$quote['compare_minor'] = $compare;
					}
					$next['quotes'][ $row['product'] ][ $row['price'] ] = $quote;
				}
			}
			$next['time'] = time();
			// Publish one complete option only after every required page succeeded.
			if ( $cache !== $next && ! update_option( $option, $next, false ) ) {
				return array( 'error' => 'write_failed' );
			}
			$cache = $next;
			if ( class_exists( Course_Pages::class ) && post_type_exists( 'course' ) ) {
				$rows = Course_Pages::sync( $rows, $next['products'] );
				if ( null === $rows ) {
					return array( 'error' => 'write_failed' );
				}
			}
		} elseif ( null === $cache ) {
			// A still-live v2 transient may bridge the first scheduled synchronization.
			$old = get_transient( 'oac_catalogue_v2' );
			if ( ( $old['hash'] ?? '' ) === Operations::revision() && ( $old['time'] ?? 0 ) > time() - 300 ) {
				$cache = array( 'time' => $old['time'], 'quotes' => array() );
				foreach ( $rows as $key => $row ) {
					$cache['quotes'][ $row['product'] ][ $row['price'] ] = $old['quotes'][ $key ] ?? null;
				}
			}
		}
		if ( ! is_array( $cache ) || ! is_int( $cache['time'] ?? null ) || $cache['time'] > time() || ! is_array( $cache['quotes'] ?? null ) ) {
			return array( 'error' => 'refresh' );
		}
		$result = array( 'time' => $cache['time'], 'courses' => array(), 'preview' => array() );
		foreach ( $rows as $key => $row ) {
			$quote = $cache['quotes'][ $row['product'] ][ $row['price'] ] ?? null;
			if ( ! is_array( $row ) || ! Mappings::valid( $row, true ) || ! is_int( $quote['amount_minor'] ?? null )
				|| $quote['amount_minor'] <= 0 || 'INR' !== ( $quote['currency'] ?? null ) ) {
				continue;
			}
			$result['preview'][ $key ] = $quote;
			$name = $cache['products'][ $row['product'] ]['name'] ?? '';
			if ( '' !== $name ) {
				$row['name'] = $name;
			}
			if ( $row['enabled'] && self::valid_row( $row, $key ) ) {
				$result['courses'][ $key ] = array_merge( $row, $quote );
			}
		}
		return $result;
	}

	private static function valid_row( $row, $key ): bool {
		if ( class_exists( Course_Pages::class ) && post_type_exists( 'course' ) && empty( $row['post'] ) ) {
			return false;
		}
		return is_array( $row ) && ( $row['key'] ?? null ) === $key && Mappings::valid( $row );
	}
}
