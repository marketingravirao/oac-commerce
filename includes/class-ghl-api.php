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
	public static function processing_get( string $path, string $version ) {
		if ( ! Config::enrolment_processing() || 0 !== strpos( $path, '/' ) || false !== strpos( $path, '..' ) ) {
			return 'blocked';
		}
		return self::get( $path, $version, false, false, true );
	}

	public static function processing_write( string $path, string $version, string $method, array $body ) {
		if ( ! Config::enrolment_processing() || ! in_array( $method, array( 'POST', 'PUT' ), true )
			|| 0 !== strpos( $path, '/' ) || false !== strpos( $path, '..' ) ) {
			return 'blocked';
		}
		return self::request( $path, $version, $method, $body, true );
	}

	// HighLevel's own message for the last refused enquiry request, for WP Admin. Never holds the token.
	public static $enquiry_error = '';

	// Website enquiries (class-enquiries.php). Only that class constructs paths.
	public static function enquiry_request( string $path, string $method, array $body = array() ) {
		self::$enquiry_error = '';
		if ( ! Config::enquiry_context() || ! in_array( $method, array( 'GET', 'POST' ), true )
			|| 0 !== strpos( $path, '/' ) || false !== strpos( $path, '..' ) ) {
			return 'blocked';
		}
		return self::request( $path, self::LOCATION_VERSION, $method, $body, true, true );
	}

	// HighLevel's own message for the last refused lead request, for WP Admin. Never holds the token.
	public static $lead_error = '';

	// Website registrations as HighLevel contacts (class-leads.php). Contacts only; only that class constructs paths.
	public static function lead_request( string $path, string $method, array $body = array() ) {
		self::$enquiry_error = '';
		self::$lead_error = '';
		if ( ! Config::enquiry_context() || ! in_array( $method, array( 'GET', 'POST', 'PUT', 'DELETE' ), true )
			|| 0 !== strpos( $path, '/contacts/' ) || false !== strpos( $path, '..' ) ) {
			return 'blocked';
		}
		$result = self::request( $path, self::LOCATION_VERSION, $method, $body, true, true );
		self::$lead_error = self::$enquiry_error;
		return $result;
	}

	public static function checkout_payment_status( array $session, string $email ): array {
		if ( ! Config::active() || ! is_email( $email ) || ! self::valid_checkout_session_items( $session ) ) {
			return array( 'status' => 'review' );
		}
		$location = Config::ids()['location_id'];
		$contact = self::resolve_contact( strtolower( trim( $email ) ) );
		if ( 'new' === ( $contact['status'] ?? '' ) ) {
			return array( 'status' => 'pending' );
		}
		if ( 'existing' !== ( $contact['status'] ?? '' )
			|| ( isset( $session['contact_id'] ) && $session['contact_id'] !== $contact['id'] ) ) {
			return array( 'status' => 'review' );
		}

		try {
			$candidates = array();
			$seen_order_ids = array();
			$total = null;
			$orders_complete = false;
			for ( $offset = 0; $offset < 1000; $offset += 10 ) {
				$page = self::checkout_read( '/payments/orders', array(
					'altId' => $location, 'altType' => 'location', 'paymentMode' => 'live', 'contactId' => $contact['id'],
					'limit' => 10, 'offset' => $offset,
				), 'v3' );
				$list = $page->data ?? null;
				$count = $page->totalCount ?? null;
				if ( ! is_array( $list ) || count( $list ) > 10 || ! is_int( $count ) || $count < 0
					|| ( null !== $total && $total !== $count ) || ( ! $list && $offset < $count ) ) {
					return array( 'status' => 'review' );
				}
				$total = $count;
				foreach ( $list as $row ) {
					if ( ! is_object( $row ) || ( $row->contactId ?? null ) !== $contact['id']
						|| ( $row->altId ?? null ) !== $location || 'location' !== ( $row->altType ?? null )
						|| ( property_exists( $row, 'locationId' ) && $row->locationId !== $location )
						|| ! preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $row->_id ?? '' )
						|| isset( $seen_order_ids[ $row->_id ] )
						|| ! is_string( $row->createdAt ?? null )
						|| ! preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $row->createdAt )
						|| false === ( $created = strtotime( $row->createdAt ) ) ) {
						return array( 'status' => 'review' );
					}
					$seen_order_ids[ $row->_id ] = true;
					if ( $created >= $session['issued_at'] && $created <= $session['until'] ) {
						$candidates[ $row->_id ] = true;
					}
				}
				if ( count( $candidates ) > 1 ) {
					return array( 'status' => 'review' );
				}
				if ( $offset + count( $list ) >= $count ) {
					$orders_complete = true;
					break;
				}
			}
			if ( ! $orders_complete || null === $total ) {
				return array( 'status' => 'review' );
			}
			if ( ! $candidates ) {
				return array( 'status' => 'pending' );
			}
			if ( 1 !== count( $candidates ) ) {
				return array( 'status' => 'review' );
			}
			$order_id = (string) array_key_first( $candidates );
			$contact_response = self::checkout_read( '/contacts/' . rawurlencode( $contact['id'] ), array(), self::LOCATION_VERSION );
			$verified_contact = $contact_response->contact ?? $contact_response;
			if ( ! is_object( $verified_contact ) || $contact['id'] !== ( $verified_contact->id ?? null )
				|| $location !== ( $verified_contact->locationId ?? null )
				|| strtolower( trim( $email ) ) !== strtolower( trim( (string) ( $verified_contact->email ?? '' ) ) ) ) {
				return array( 'status' => 'review' );
			}
			$order = self::checkout_read( '/payments/orders/' . rawurlencode( $order_id ), array(
				'altId' => $location, 'altType' => 'location',
			), self::LOCATION_VERSION );
			$order = $order->order ?? $order;
			if ( ! is_object( $order ) || $order_id !== ( $order->_id ?? null )
				|| $contact['id'] !== ( $order->contactId ?? null )
				|| ( property_exists( $order, 'locationId' ) && $order->locationId !== $location )
				|| $location !== ( $order->altId ?? null ) || 'location' !== ( $order->altType ?? null ) ) {
				return array( 'status' => 'review' );
			}
			$line_total = self::checkout_order_items_match( $order, $session['items'] );
			$order_total = Catalogue::minor( $order->amount ?? null );
			if ( null === $line_total || null === $order_total || $line_total !== $session['total_minor']
				|| ! Catalogue::charge_matches( array_column( $session['items'], 'amount_minor' ), $order_total ) || 'INR' !== strtoupper( (string) ( $order->currency ?? '' ) ) ) {
				return array( 'status' => 'review' );
			}
			$order_status = strtolower( (string) ( $order->status ?? '' ) );
			$payment_status = strtolower( (string) ( $order->paymentStatus ?? '' ) );
			$cancelled = in_array( $order_status, array( 'cancelled', 'canceled' ), true )
				|| in_array( $payment_status, array( 'cancelled', 'canceled' ), true );
			$failed = in_array( $order_status, array( 'failed', 'payment_failed' ), true )
				|| in_array( $payment_status, array( 'failed', 'payment_failed' ), true );
			if ( $cancelled && $failed ) {
				return array( 'status' => 'review', 'reference' => substr( $order_id, -8 ) );
			}
			$retry = self::cancelled_unpaid( $order );
			if ( $cancelled && ! $retry ) {
				if ( 'completed' === $order_status || 'paid' === $payment_status ) {
					return array( 'status' => 'review', 'reference' => substr( $order_id, -8 ) );
				}
				return array( 'status' => 'cancelled', 'reference' => substr( $order_id, -8 ) );
			}
			if ( $failed ) {
				if ( 'completed' === $order_status || 'paid' === $payment_status ) {
					return array( 'status' => 'review', 'reference' => substr( $order_id, -8 ) );
				}
				return array( 'status' => 'failed', 'reference' => substr( $order_id, -8 ) );
			}
			if ( in_array( $payment_status, array( 'refunded', 'partially_refunded', 'partially-refunded' ), true ) ) {
				return array( 'status' => 'review', 'reference' => substr( $order_id, -8 ) );
			}
			if ( ! $retry && ( 'completed' !== $order_status || 'paid' !== $payment_status ) ) {
				return array( 'status' => 'pending', 'reference' => substr( $order_id, -8 ) );
			}

			$transactions = array();
			$total = null;
			$transactions_complete = false;
			for ( $offset = 0; $offset < 1000; $offset += 10 ) {
				$query = http_build_query( array(
					'altId' => $location, 'altType' => 'location', 'paymentMode' => 'live', 'entityId' => $order_id,
					'limit' => 10, 'offset' => $offset,
				), '', '&', PHP_QUERY_RFC3986 );
				$page = self::checkout_read( '/payments/transactions?' . $query, array(), 'v3' );
				$list = $page->data ?? $page->transactions ?? null;
				$count = $page->totalCount ?? $page->total ?? null;
				if ( ! is_array( $list ) || count( $list ) > 10 || ! is_int( $count ) || $count < 0
					|| ( null !== $total && $total !== $count ) || ( ! $list && $offset < $count ) ) {
					return array( 'status' => 'review' );
				}
				$total = $count;
				foreach ( $list as $transaction ) {
					if ( ! is_object( $transaction ) || ! preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $transaction->_id ?? '' )
						|| isset( $transactions[ $transaction->_id ] ) || $order_id !== ( $transaction->entityId ?? null )
						|| 'order' !== strtolower( (string) ( $transaction->entityType ?? '' ) )
						|| ( property_exists( $transaction, 'altId' ) && $transaction->altId !== $location )
						|| ( property_exists( $transaction, 'altType' ) && 'location' !== $transaction->altType )
						|| ( property_exists( $transaction, 'locationId' ) && $transaction->locationId !== $location ) ) {
						return array( 'status' => 'review' );
					}
					$transactions[ $transaction->_id ] = $transaction;
				}
				if ( count( $transactions ) >= $total ) {
					$transactions_complete = true;
					break;
				}
			}
			if ( ! $transactions_complete || null === $total || count( $transactions ) !== $total ) {
				return array( 'status' => 'review' );
			}
			$succeeded = array_filter( $transactions, static function ( $transaction ) {
				return 'succeeded' === strtolower( (string) ( $transaction->status ?? '' ) );
			} );
			if ( ! $succeeded ) {
				$failed_transactions = array_filter( $transactions, static function ( $transaction ) {
					return in_array( strtolower( (string) ( $transaction->status ?? '' ) ), array( 'failed', 'cancelled', 'canceled' ), true );
				} );
				if ( $retry ) {
					// A retry may still be in progress. Only report cancelled once every attempt has ended.
					return array( 'status' => count( $failed_transactions ) === count( $transactions ) ? 'cancelled' : 'pending',
						'reference' => substr( $order_id, -8 ) );
				}
				return array( 'status' => $failed_transactions ? 'review' : 'pending', 'reference' => substr( $order_id, -8 ) );
			}
			if ( 1 !== count( $succeeded ) ) {
				return array( 'status' => 'review' );
			}
			$transaction = reset( $succeeded );
			if ( $retry && ! self::paid_by_retry( $order, $transaction, $transactions ) ) {
				return array( 'status' => 'review', 'reference' => substr( $order_id, -8 ) );
			}
			$transaction_amount = Catalogue::minor( $transaction->amount ?? null );
			$refunded = self::checkout_minor( $transaction->amountRefunded ?? null, true );
			if ( 'INR' !== strtoupper( (string) ( $transaction->currency ?? '' ) )
				|| null === $transaction_amount || $transaction_amount !== $order_total
				|| null === $refunded || 0 !== $refunded ) {
				return array( 'status' => 'review' );
			}
			$mode = self::checkout_live_mode( $order, $transaction );
			if ( ! $mode ) {
				return array( 'status' => 'review' );
			}
			return array( 'status' => 'confirmed', 'reference' => substr( $order_id, -8 ) );
		} catch ( \Throwable $error ) {
			return array( 'status' => 'unavailable' );
		}
	}

	/** GHL leaves an order like this when one attempt failed, even if a later attempt was paid. */
	public static function cancelled_unpaid( object $order ): bool {
		return in_array( strtolower( (string) ( $order->status ?? '' ) ), array( 'cancelled', 'canceled' ), true )
			&& 'unpaid' === strtolower( (string) ( $order->paymentStatus ?? '' ) );
	}

	/**
	 * Whether a cancelled, unpaid order was really paid by a retry. Needs a captured,
	 * unrefunded Razorpay charge, and every other attempt must be earlier and failed.
	 * Callers still check the amount, currency, live mode and provider.
	 */
	public static function paid_by_retry( object $order, object $paid, array $transactions ): bool {
		$charge = $paid->chargeSnapshot ?? null;
		$charge_id = $paid->chargeId ?? null;
		$paid_at = is_string( $paid->createdAt ?? null ) ? strtotime( $paid->createdAt ) : false;
		if ( ! self::cancelled_unpaid( $order ) || 'succeeded' !== strtolower( (string) ( $paid->status ?? '' ) )
			|| false === $paid_at || ! is_string( $charge_id ) || ! preg_match( '/^pay_[A-Za-z0-9]{6,40}$/D', $charge_id )
			|| ! is_object( $charge ) || $charge_id !== ( $charge->id ?? null ) || true !== ( $charge->captured ?? null )
			|| 0 !== ( $charge->amount_refunded ?? null ) || ! empty( $charge->refund_status ) ) {
			return false;
		}
		$failed = 0;
		foreach ( $transactions as $other ) {
			if ( ( $other->_id ?? null ) === ( $paid->_id ?? null ) ) {
				continue;
			}
			$at = is_string( $other->createdAt ?? null ) ? strtotime( $other->createdAt ) : false;
			if ( ! in_array( strtolower( (string) ( $other->status ?? '' ) ), array( 'failed', 'cancelled', 'canceled' ), true )
				|| false === $at || $at > $paid_at ) {
				return false;
			}
			++$failed;
		}
		return $failed > 0;
	}

	private static function checkout_read( string $path, array $params = array(), string $version = 'v3' ) {
		if ( $params ) {
			$path .= ( false === strpos( $path, '?' ) ? '?' : '&' )
				. http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		}
		$result = self::get( $path, $version, true );
		if ( ! is_object( $result ) || isset( $result->error ) || false === ( $result->success ?? true ) ) {
			throw new \RuntimeException();
		}
		return $result;
	}

	private static function checkout_minor( $amount, bool $allow_zero = false ): ?int {
		if ( $allow_zero && ( 0 === $amount || 0.0 === $amount || '0' === $amount || '0.0' === $amount || '0.00' === $amount ) ) {
			return 0;
		}
		return Catalogue::minor( $amount );
	}

	private static function valid_checkout_session_items( array $session ): bool {
		if ( ! is_int( $session['issued_at'] ?? null ) || ! is_int( $session['until'] ?? null )
			|| $session['until'] <= $session['issued_at'] || ! is_array( $session['items'] ?? null )
			|| ! $session['items'] || count( $session['items'] ) > 100
			|| ! is_int( $session['total_minor'] ?? null ) || $session['total_minor'] < 1 ) {
			return false;
		}
		$keys = array();
		foreach ( $session['items'] as $item ) {
			if ( ! is_array( $item ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $item['key'] ?? '' )
				|| isset( $keys[ $item['key'] ] ) || ! is_string( $item['name'] ?? null )
				|| ! preg_match( '/^[a-f0-9]{24}$/D', $item['product'] ?? '' )
				|| ! preg_match( '/^[a-f0-9]{24}$/D', $item['price'] ?? '' )
				|| ! is_int( $item['amount_minor'] ?? null ) || $item['amount_minor'] < 1 ) {
				return false;
			}
			$keys[ $item['key'] ] = true;
		}
		return array_sum( array_column( $session['items'], 'amount_minor' ) ) === $session['total_minor'];
	}

	private static function checkout_order_items_match( object $order, array $expected ): ?int {
		$items = $order->items ?? null;
		if ( ! is_array( $items ) || count( $items ) !== count( $expected ) ) {
			return null;
		}
		$expected_by_pair = array();
		foreach ( $expected as $item ) {
			$expected_by_pair[ $item['product'] . '|' . $item['price'] ] = $item['amount_minor'];
		}
		$seen = array();
		$line_ids = array();
		$total = 0;
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				return null;
			}
			$product = $item->product->_id ?? null;
			$price = $item->price->_id ?? null;
			$line_id = $item->lineItemId ?? null;
			$qty = $item->qty ?? null;
			$amount = Catalogue::minor( $item->price->amount ?? null );
			$pair = is_string( $product ) && is_string( $price ) ? $product . '|' . $price : '';
			if ( '' === $pair || ! isset( $expected_by_pair[ $pair ] ) || isset( $seen[ $pair ] )
				|| ! is_string( $line_id ) || ! preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $line_id )
				|| isset( $line_ids[ $line_id ] ) || ( ! is_int( $qty ) && ! is_float( $qty )
					&& ! ( is_string( $qty ) && preg_match( '/^(?:1|1\.0+)$/D', $qty ) ) )
				|| 1.0 !== (float) $qty || null === $amount || $amount !== $expected_by_pair[ $pair ] ) {
				return null;
			}
			$seen[ $pair ] = true;
			$line_ids[ $line_id ] = true;
			$total += $amount;
			if ( $total > PHP_INT_MAX ) {
				return null;
			}
		}
		return count( $seen ) === count( $expected_by_pair ) ? $total : null;
	}

	private static function checkout_live_mode( object $order, object $transaction ): bool {
		return property_exists( $order, 'liveMode' ) && is_bool( $order->liveMode )
			&& property_exists( $transaction, 'liveMode' ) && is_bool( $transaction->liveMode )
			&& true === $order->liveMode && true === $transaction->liveMode
			&& ( ! property_exists( $order, 'markAsTest' ) || false === $order->markAsTest )
			&& ( ! property_exists( $transaction, 'markAsTest' ) || false === $transaction->markAsTest )
			&& is_string( $transaction->paymentProviderType ?? null )
			&& 'custom-provider' === $transaction->paymentProviderType
			&& is_object( $transaction->customProvider ?? null )
			&& is_string( $transaction->customProvider->name ?? null )
			&& 'razorpay' === strtolower( $transaction->customProvider->name )
			&& is_string( $transaction->paymentProviderConnectedAccount ?? null )
			&& '' !== $transaction->paymentProviderConnectedAccount
			&& 0 !== stripos( $transaction->paymentProviderConnectedAccount, 'rzp_test_' );
	}

	// A short, plain reason from an error body: its message (text or list), else the start of the body.
	private static function error_detail( string $body, string $token ): string {
		$data = json_decode( $body );
		$message = is_object( $data ) ? ( $data->message ?? $data->error ?? '' ) : $body;
		if ( is_array( $message ) ) {
			$message = implode( '; ', array_filter( $message, 'is_string' ) );
		}
		$message = is_string( $message ) ? trim( wp_strip_all_tags( $message ) ) : '';
		$message = '' === $token ? $message : str_replace( $token, '[token]', $message );
		return substr( $message, 0, 300 );
	}

	private static function is_contact_not_found_response( string $path, int $status, $body ): bool {
		if ( ! preg_match( '~^/contacts/[^/]+$~D', $path ) || ! in_array( $status, array( 400, 404 ), true )
			|| ! is_string( $body ) ) {
			return false;
		}
		if ( 0 === strcasecmp( trim( $body ), 'Contact not found' ) ) {
			return true;
		}
		$data = json_decode( $body );
		return is_object( $data ) && is_string( $data->message ?? null )
			&& 0 === strcasecmp( trim( $data->message ), 'Contact not found' );
	}

	private static function get( string $path, string $version, bool $student_read = false, bool $store_read = false, bool $processing_read = false ) {
		$store_read = $store_read || ( 'v3' === $version && Catalogue::syncing() && 0 === strpos( $path, '/products/' ) );
		$environment_allowed = $processing_read ? Config::enrolment_processing() : Config::active();
		if ( ! $environment_allowed || ( ! $student_read && ! $store_read && ! $processing_read && ! current_user_can( 'manage_options' ) ) ) {
			return 'blocked';
		}
		return self::request( $path, $version, 'GET', array(), $processing_read );
	}

	private static function request( string $path, string $version, string $method, array $body = array(), bool $processing = false, bool $enquiry = false ) {
		$environment_allowed = $enquiry ? Config::enquiry_context() : ( $processing ? Config::enrolment_processing() : Config::active() );
		if ( ! $environment_allowed ) {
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
			$args = array(
					'timeout'             => 10,
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => self::LOCATION_VERSION === $version && ! $enquiry ? 262144 : 2097152,
					'headers'             => array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/json',
						'Version'       => $version,
					),
				);
			if ( 'GET' !== $method ) {
				$args['method'] = $method;
				$args['headers']['Content-Type'] = 'application/json';
				if ( $body ) {
					$args['body'] = wp_json_encode( $body );
				}
			}
			$url = 'https://services.leadconnectorhq.com' . $path;
			$response = 'GET' === $method ? wp_safe_remote_get( $url, $args ) : wp_safe_remote_request( $url, $args );
		} catch ( \Throwable $error ) {
			return 'transport';
		}
		if ( is_wp_error( $response ) ) {
			return 'transport';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $processing && ! in_array( $status, array( 200, 201, 204 ), true ) ) {
			if ( $enquiry ) {
				self::$enquiry_error = self::error_detail( (string) wp_remote_retrieve_body( $response ), $token );
			}
			if ( self::is_contact_not_found_response( $path, $status, wp_remote_retrieve_body( $response ) ) ) {
				return 'contact_not_found';
			}
			return 'http_' . $status;
		}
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
			case 409:
				return 'conflict';
			case 200:
			case 201:
			case 204:
				break;
			default:
				return $status >= 500 ? 'unavailable' : 'unexpected';
		}

		$response_body = wp_remote_retrieve_body( $response );
		if ( '' === $response_body && ( 204 === $status || 'GET' !== $method ) ) {
			return (object) array();
		}
		$data = json_decode( $response_body, false, 64, JSON_BIGINT_AS_STRING );
		if ( ! is_object( $data ) || false !== strpos( (string) json_encode( $data, JSON_UNESCAPED_SLASHES ), $token ) ) {
			return 'malformed';
		}
		return $data;
	}
}
