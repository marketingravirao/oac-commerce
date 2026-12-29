<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Enrolment_Processor {
	private const JOB_PREFIX = 'oac_enrolment_job_';
	private const INDEX = 'oac_enrolment_job_index';
	private const WORKER = 'oac_process_payment_order';
	private const RECONCILE = 'oac_reconcile_payment_orders';
	private const RECOVER = 'oac_recover_enrolment_queue';
	private const HEALTH = 'oac_enrolment_processing_health';
	private const WORKER_HEALTH = 'oac_enrolment_worker_health';
	private const ASSOCIATION = '6b1d021f3e74c65a9f0c16a8';
	private const OBJECT = 'custom_objects.course_enrolments';
	private const MAX_ATTEMPTS = 5;
	private const RECOVERY_SCAN_LIMIT = 100;
	private const RECOVERY_BATCH_LIMIT = 10;

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) );
		add_action( self::WORKER, array( self::class, 'process' ) );
		add_action( self::RECONCILE, array( self::class, 'reconcile' ) );
		add_action( self::RECOVER, array( self::class, 'recover_queue' ) );
		if ( Config::enrolment_processing() ) {
			if ( ! wp_next_scheduled( self::RECONCILE ) ) {
				wp_schedule_event( time() + 300, 'hourly', self::RECONCILE );
			}
			if ( ! wp_next_scheduled( self::RECOVER ) ) {
				wp_schedule_event( time() + 60, 'oac_minutely', self::RECOVER );
			}
		} else {
			wp_clear_scheduled_hook( self::RECONCILE );
			wp_clear_scheduled_hook( self::RECOVER );
		}
	}

	public static function cron_schedules( array $schedules ): array {
		$schedules['oac_minutely'] = array(
			'interval' => 60,
			'display' => 'Once per minute',
		);
		return $schedules;
	}

	public static function extract( $payload ): array {
		$location = is_object( $payload->location ?? null ) ? ( $payload->location->id ?? null ) : null;
		$contact = $payload->contact_id ?? null;
		$payment = is_object( $payload->payment ?? null ) ? $payload->payment : null;
		$customer = is_object( $payment->customer ?? null ) ? ( $payment->customer->id ?? null ) : null;
		$order = $payment->order_id ?? null;
		$transaction = $payment->transaction_id ?? null;
		$custom = $payload->customData ?? null;
		$custom_transaction = is_object( $custom ) ? ( $custom->transaction_id ?? null ) : null;
		$custom_customer = is_object( $custom ) ? ( $custom->customer_id ?? null ) : null;
		$event_type = is_object( $custom ) ? ( $custom->event_type ?? null ) : null;
		$status = $payment->payment_status ?? null;

		if ( ! is_string( $location ) || $location !== Config::ids()['location_id']
			|| ! self::id( $contact ) || ! self::id( $order ) || ! self::id( $transaction )
			|| $contact !== $customer || $contact !== $custom_customer || $transaction !== $custom_transaction
			|| 'succeeded' !== strtolower( (string) $status )
			|| ! in_array( strtolower( str_replace( ' ', '_', (string) $event_type ) ), array( 'payment_received', 'paymentreceived' ), true ) ) {
			return array( 'error' => 'webhook_contract' );
		}
		$amount = is_object( $custom ) ? self::minor( $custom->payment_amount ?? null ) : null;
		if ( null === $amount || 'INR' !== strtoupper( (string) ( $custom->currency ?? '' ) )
			|| 'website' !== strtolower( (string) ( $custom->payment_source ?? '' ) )
			|| 'razorpay' !== strtolower( (string) ( $custom->payment_gateway ?? '' ) ) ) {
			return array( 'error' => 'webhook_metadata' );
		}
		return array(
			'location_id' => $location, 'contact_id' => $contact, 'order_id' => $order,
			'transaction_id' => $transaction, 'webhook_amount_minor' => $amount,
		);
	}

	private static function id( $value ): bool {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $value );
	}

	private static function minor( $value ): ?int {
		if ( is_float( $value ) && is_finite( $value ) ) {
			$value = json_encode( $value, JSON_PRESERVE_ZERO_FRACTION );
		}
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}
		if ( ! preg_match( '/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/D', (string) $value, $parts ) ) {
			return null;
		}
		$digits = ltrim( $parts[1] . str_pad( $parts[2] ?? '', 2, '0' ), '0' );
		return '' === $digits ? 0 : ( (string) (int) $digits === $digits ? (int) $digits : null );
	}

	private static function key( string $location, string $order ): string {
		return self::JOB_PREFIX . hash( 'sha256', $location . '|' . $order );
	}

	private static function schedule_worker( string $key, int $when ): bool {
		if ( false !== wp_next_scheduled( self::WORKER, array( $key ) ) ) {
			return true;
		}
		$result = wp_schedule_single_event( $when, self::WORKER, array( $key ) );
		return ( false !== $result && ! is_wp_error( $result ) )
			|| false !== wp_next_scheduled( self::WORKER, array( $key ) );
	}

	private static function schedule_job( string $key, array $job ): bool {
		$status = $job['status'] ?? '';
		if ( 'retry_wait' === $status ) {
			$when = $job['next_retry_at'] ?? null;
			return is_int( $when ) && $when > 0 && self::schedule_worker( $key, $when );
		}
		if ( in_array( $status, array( 'queued', 'processing' ), true ) ) {
			return self::schedule_worker( $key, time() + 5 );
		}
		return false;
	}

	private static function lock( string $name, int $wait = 0 ): bool {
		global $wpdb;
		$lock = 'oac_enr_' . substr( hash( 'sha256', $wpdb->options . '|' . $name ), 0, 40 );
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,%d)', $lock, $wait ) );
	}

	private static function unlock( string $name ): void {
		global $wpdb;
		$lock = 'oac_enr_' . substr( hash( 'sha256', $wpdb->options . '|' . $name ), 0, 40 );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}

	private static function enqueue_ids( array $ids, string $source ): bool {
		if ( ! Config::enrolment_processing() || ! self::id( $ids['location_id'] ?? null )
			|| $ids['location_id'] !== Config::ids()['location_id']
			|| ! self::id( $ids['order_id'] ?? null ) || ! self::id( $ids['transaction_id'] ?? null )
			|| ! self::id( $ids['contact_id'] ?? null ) || ! in_array( $source, array( 'webhook', 'reconciliation' ), true ) ) {
			return false;
		}
		$lock_name = 'order_' . hash( 'sha256', $ids['location_id'] . '|' . $ids['order_id'] );
		if ( ! self::lock( $lock_name, 1 ) ) {
			return false;
		}
		try {
			$key = self::key( $ids['location_id'], $ids['order_id'] );
			wp_cache_delete( $key, 'options' );
			$job = get_option( $key, null );
			if ( null !== $job ) {
				if ( ! is_array( $job ) ) {
					return false;
				}
				if ( $job['transaction_id'] !== $ids['transaction_id'] || $job['contact_id'] !== $ids['contact_id'] ) {
					$job['status'] = 'quarantined';
					$job['error'] = 'identity_conflict';
					update_option( $key, $job, false );
					return true;
				}
				if ( ! in_array( $job['status'], array( 'completed', 'quarantined', 'failed', 'manual_review' ), true ) ) {
					self::schedule_job( $key, $job );
				}
				return true;
			}
			$job = array(
				'id' => substr( hash( 'sha256', $key ), 0, 32 ),
				'location_id' => $ids['location_id'], 'order_id' => $ids['order_id'],
				'transaction_id' => $ids['transaction_id'], 'contact_id' => $ids['contact_id'],
				'source' => $source, 'created_at' => time(), 'updated_at' => time(),
				'status' => 'queued', 'attempts' => 0, 'error' => null, 'next_retry_at' => null, 'items' => array(),
				'notification' => 'pending',
				'webhook_amount_minor' => $ids['webhook_amount_minor'] ?? null,
			);
			if ( ! add_option( $key, $job, '', false ) ) {
				return false;
			}
			$index = (array) get_option( self::INDEX, array() );
			array_unshift( $index, $key );
			update_option( self::INDEX, array_values( array_unique( $index ) ), false );
			self::schedule_worker( $key, time() + 5 );
			return true;
		} finally {
			self::unlock( $lock_name );
		}
	}

	public static function enqueue_webhook( $payload ): bool {
		$data = self::extract( $payload );
		if ( isset( $data['error'] ) ) {
			return self::quarantine_webhook( $payload, $data['error'] );
		}
		return self::enqueue_ids( $data, 'webhook' );
	}

	private static function quarantine_webhook( $payload, string $reason ): bool {
		$location = is_object( $payload->location ?? null ) ? ( $payload->location->id ?? null ) : null;
		$contact = $payload->contact_id ?? null;
		$payment = is_object( $payload->payment ?? null ) ? $payload->payment : null;
		$order = $payment->order_id ?? null;
		$transaction = $payment->transaction_id ?? null;
		if ( ! Config::enrolment_processing() || Config::ids()['location_id'] !== $location
			|| ! self::id( $contact ) || ! self::id( $order ) || ! self::id( $transaction ) ) {
			return false;
		}
		$lock_name = 'order_' . hash( 'sha256', $location . '|' . $order );
		if ( ! self::lock( $lock_name, 1 ) ) {
			return false;
		}
		try {
			$key = self::key( $location, $order );
			$job = array(
				'id' => substr( hash( 'sha256', $key ), 0, 32 ),
				'location_id' => $location, 'order_id' => $order,
				'transaction_id' => $transaction, 'contact_id' => $contact,
				'source' => 'webhook', 'created_at' => time(), 'updated_at' => time(),
				'status' => 'quarantined', 'attempts' => 0, 'error' => $reason, 'items' => array(),
				'notification' => 'not_sent',
				'webhook_amount_minor' => null,
			);
			wp_cache_delete( $key, 'options' );
			$existing = get_option( $key, null );
			if ( is_array( $existing ) ) {
				$existing['status'] = 'quarantined';
				$existing['error'] = 'identity_conflict';
				return update_option( $key, $existing, false ) || get_option( $key ) === $existing;
			}
			if ( ! add_option( $key, $job, '', false ) ) {
				return false;
			}
			$index = (array) get_option( self::INDEX, array() );
			array_unshift( $index, $key );
			update_option( self::INDEX, array_values( array_unique( $index ) ), false );
			return true;
		} finally {
			self::unlock( $lock_name );
		}
	}

	private static function api( string $path, string $version ) {
		$result = GHL_API::processing_get( $path, $version );
		if ( is_string( $result ) ) {
			throw new \RuntimeException( $result );
		}
		return $result;
	}

	private static function write( string $path, string $version, string $method, array $body, string $operation = '' ) {
		$result = GHL_API::processing_write( $path, $version, $method, $body );
		if ( 'http_409' === $result ) {
			return 'conflict';
		}
		if ( is_string( $result ) && 'conflict' !== $result ) {
			throw new \RuntimeException( '' !== $operation ? $operation . '_' . $result : $result );
		}
		return $result;
	}

	private static function record_items( object $order, array $job ): array {
		$list = $order->items ?? null;
		if ( ! is_array( $list ) || ! $list || count( $list ) > 100 ) {
			throw new \RuntimeException( 'order_items' );
		}
		$rows = Mappings::all();
		$seen = array();
		$seen_courses = array();
		$items = array();
		$total = 0;
		foreach ( $list as $item ) {
			if ( ! is_object( $item ) || ! is_object( $item->product ?? null ) || ! is_object( $item->price ?? null ) ) {
				throw new \RuntimeException( 'order_line' );
			}
			$product = $item->product->_id ?? null;
			$price = $item->price->_id ?? null;
			$line = $item->lineItemId ?? null;
			$qty = $item->qty ?? null;
			$amount = self::minor( $item->price->amount ?? null );
			if ( ! is_string( $product ) || ! is_string( $price ) || ! self::id( $line ) || isset( $seen[ $line ] )
				|| ( ! is_int( $qty ) && ! is_float( $qty ) && ! ( is_string( $qty ) && preg_match( '/^(?:1|1\.0+)$/D', $qty ) ) )
				|| 1.0 !== (float) $qty || null === $amount || $amount <= 0 ) {
				throw new \RuntimeException( 'order_line' );
			}
			$seen[ $line ] = true;
			$match = null;
			foreach ( $rows as $key => $mapping ) {
				if ( $product === $mapping['product'] && $price === $mapping['price'] ) {
					if ( $match ) {
						throw new \RuntimeException( 'ambiguous_mapping' );
					}
					$match = array( 'key' => $key, 'mapping' => $mapping );
				}
			}
			if ( ! $match || empty( $match['mapping']['enabled'] ) || ! Mappings::valid( $match['mapping'] )
				|| '' === $match['mapping']['enum'] || isset( $seen_courses[ $match['key'] ] ) ) {
				throw new \RuntimeException( 'unknown_mapping' );
			}
			$seen_courses[ $match['key'] ] = true;
			$total += $amount;
			if ( $total > PHP_INT_MAX ) {
				throw new \RuntimeException( 'amount_overflow' );
			}
			$items[] = array(
				'line_id' => $line, 'course_key' => $match['key'], 'product_id' => $product,
				'price_id' => $price, 'amount_minor' => $amount,
				'enrolment_id' => self::enrolment_id( $match['key'], $line, $job['location_id'] . '|' . $job['order_id'] ),
				'grant' => 'pending', 'record' => 'pending', 'association' => 'pending',
				'tags' => 'pending', 'tag_repair' => 'pending', 'contact_type' => 'pending', 'contact_tags' => 'pending',
				'record_id' => null, 'error' => null,
			);
		}
		return array( 'items' => $items, 'total_minor' => $total );
	}

	private static function enrolment_id( string $course, string $line, string $order ): string {
		$prefix = 'master' === $course ? 'OAC-MA-' : 'OAC-' . strtoupper( $course ) . '-';
		return $prefix . substr( hash( 'sha256', $order . '|' . $line ), 0, 32 );
	}

	private static function order( array $job ): object {
		$query = http_build_query( array( 'altId' => $job['location_id'], 'altType' => 'location' ), '', '&', PHP_QUERY_RFC3986 );
		$response = self::api( '/payments/orders/' . rawurlencode( $job['order_id'] ) . '?' . $query, '2021-07-28' );
		$order = $response->order ?? $response;
		if ( ! is_object( $order ) ) {
			throw new \RuntimeException( 'order_response' );
		}
		if ( ( $order->_id ?? null ) !== $job['order_id'] ) {
			throw new \RuntimeException( 'order_id_mismatch' );
		}
		if ( ( $order->contactId ?? null ) !== $job['contact_id'] ) {
			throw new \RuntimeException( 'order_contact_mismatch' );
		}
		if ( property_exists( $order, 'locationId' ) && $order->locationId !== $job['location_id'] ) {
			throw new \RuntimeException( 'order_location_conflict' );
		}
		if ( ( $order->altId ?? null ) !== $job['location_id'] ) {
			throw new \RuntimeException( 'order_alt_id_mismatch' );
		}
		if ( 'location' !== ( $order->altType ?? null ) ) {
			throw new \RuntimeException( 'order_alt_type_mismatch' );
		}
		// transaction() decides whether a cancelled, unpaid order was paid by a retry.
		if ( ! GHL_API::cancelled_unpaid( $order ) ) {
			if ( 'completed' !== strtolower( (string) ( $order->status ?? '' ) ) ) {
				throw new \RuntimeException( 'order_status' );
			}
			if ( 'paid' !== strtolower( (string) ( $order->paymentStatus ?? '' ) ) ) {
				throw new \RuntimeException( 'order_payment_status' );
			}
		}
		if ( 'INR' !== strtoupper( (string) ( $order->currency ?? '' ) ) ) {
			throw new \RuntimeException( 'order_currency' );
		}
		$created = is_string( $order->createdAt ?? null ) ? strtotime( $order->createdAt ) : false;
		$start = strtotime( OAC_COMMERCE_ENROLMENT_START_AT );
		if ( false === $created || false === $start ) {
			throw new \RuntimeException( 'order_date' );
		}
		if ( $created < $start ) {
			throw new \RuntimeException( 'order_before_start' );
		}
		return $order;
	}

	private static function transaction( array $job, object $order ): object {
		$transactions = array();
		$total = null;
		for ( $offset = 0; $offset < 1000; $offset += 10 ) {
			$query = http_build_query( array(
				'altId' => $job['location_id'], 'altType' => 'location', 'paymentMode' => 'live',
				'entityId' => $job['order_id'], 'limit' => 10, 'offset' => $offset,
			), '', '&', PHP_QUERY_RFC3986 );
			$page = self::api( '/payments/transactions?' . $query, 'v3' );
			$list = $page->data ?? $page->transactions ?? null;
			$count = $page->totalCount ?? $page->total ?? null;
			if ( ! is_array( $list ) || count( $list ) > 10 || ! is_int( $count ) || $count < 0
				|| ( null !== $total && $total !== $count ) || ( ! $list && $offset < $count ) ) {
				throw new \RuntimeException( 'transaction_pagination' );
			}
			$total = $count;
			foreach ( $list as $row ) {
				if ( ! is_object( $row ) || ! self::id( $row->_id ?? null ) || isset( $transactions[ $row->_id ] ) ) {
					throw new \RuntimeException( 'transaction_pagination' );
				}
				$transactions[ $row->_id ] = $row;
			}
			if ( count( $transactions ) >= $total ) {
				break;
			}
		}
		if ( null === $total || count( $transactions ) !== $total || ! isset( $transactions[ $job['transaction_id'] ] ) ) {
			throw new \RuntimeException( 'transaction_missing' );
		}
		$txn = $transactions[ $job['transaction_id'] ];
		$succeeded = array_filter( $transactions, static function ( $row ) use ( $job ) {
			return 'succeeded' === strtolower( (string) ( $row->status ?? '' ) )
				&& 'order' === strtolower( (string) ( $row->entityType ?? '' ) )
				&& $job['order_id'] === ( $row->entityId ?? null );
		} );
		if ( 1 !== count( $succeeded ) || ! isset( $succeeded[ $job['transaction_id'] ] ) ) {
			throw new \RuntimeException( 'ambiguous_transaction' );
		}
		if ( 'succeeded' !== strtolower( (string) ( $txn->status ?? '' ) )
			|| 'order' !== strtolower( (string) ( $txn->entityType ?? '' ) )
			|| $job['order_id'] !== ( $txn->entityId ?? null )
			|| 'INR' !== strtoupper( (string) ( $txn->currency ?? '' ) )
			|| 0 !== self::minor( $txn->amountRefunded ?? null ) ) {
			throw new \RuntimeException( 'transaction_authority' );
		}
		if ( GHL_API::cancelled_unpaid( $order ) && ! GHL_API::paid_by_retry( $order, $txn, $transactions ) ) {
			throw new \RuntimeException( 'order_status' );
		}
		$order_amount = self::minor( $order->amount ?? null );
		$txn_amount = self::minor( $txn->amount ?? null );
		if ( null === $order_amount || null === $txn_amount || $order_amount !== $txn_amount ) {
			throw new \RuntimeException( 'payment_amount' );
		}
		self::validate_payment_mode( $order, $txn );
		return $txn;
	}

	private static function validate_payment_mode( object $order, object $transaction ): void {
		if ( ! property_exists( $order, 'liveMode' ) || ! is_bool( $order->liveMode ) ) {
			throw new \RuntimeException( 'order_live_mode_missing' );
		}
		if ( ! property_exists( $transaction, 'liveMode' ) || ! is_bool( $transaction->liveMode ) ) {
			throw new \RuntimeException( 'transaction_live_mode_missing' );
		}
		if ( $order->liveMode !== $transaction->liveMode ) {
			throw new \RuntimeException( 'payment_mode_conflict' );
		}
		// Live site: only real payments grant access. Test-mode orders never do.
		if ( true !== $order->liveMode ) {
			throw new \RuntimeException( 'payment_test_mode' );
		}
		if ( ( property_exists( $order, 'markAsTest' ) && false !== $order->markAsTest )
			|| ( property_exists( $transaction, 'markAsTest' ) && false !== $transaction->markAsTest ) ) {
			throw new \RuntimeException( 'payment_marked_test' );
		}
		if ( ! property_exists( $transaction, 'paymentProviderType' ) || ! is_string( $transaction->paymentProviderType ) ) {
			throw new \RuntimeException( 'transaction_provider_type_missing' );
		}
		if ( 'custom-provider' !== $transaction->paymentProviderType ) {
			throw new \RuntimeException( 'transaction_provider_type' );
		}
		if ( ! is_object( $transaction->customProvider ?? null ) ) {
			throw new \RuntimeException( 'transaction_custom_provider_missing' );
		}
		if ( ! is_string( $transaction->customProvider->name ?? null ) ) {
			throw new \RuntimeException( 'transaction_provider_name_missing' );
		}
		if ( 'razorpay' !== strtolower( $transaction->customProvider->name ) ) {
			throw new \RuntimeException( 'transaction_provider_name' );
		}
		if ( ! is_string( $transaction->paymentProviderConnectedAccount ?? null )
			|| '' === $transaction->paymentProviderConnectedAccount ) {
			throw new \RuntimeException( 'transaction_provider_account_missing' );
		}
		if ( 0 === stripos( $transaction->paymentProviderConnectedAccount, 'rzp_test_' ) ) {
			throw new \RuntimeException( 'transaction_provider_account_test' );
		}
	}

	private static function contact( array $job, string $operation = 'contact_read' ): object {
		try {
			$response = self::api( '/contacts/' . rawurlencode( $job['contact_id'] ), '2021-07-28' );
		} catch ( \Throwable $error ) {
			if ( 'contact_not_found' === $error->getMessage() ) {
				throw new \RuntimeException( 'contact_not_found' );
			}
			$code = preg_match( '/^[a-z0-9_]{3,48}$/D', $error->getMessage() ) ? $error->getMessage() : 'failed';
			throw new \RuntimeException( $operation . '_' . $code );
		}
		$contact = $response->contact ?? $response;
		if ( ! is_object( $contact ) || ( $contact->id ?? null ) !== $job['contact_id']
			|| ( $contact->locationId ?? null ) !== $job['location_id'] ) {
			throw new \RuntimeException( 'contact_identity' );
		}
		return $contact;
	}

	private static function existing_records( array $job ): array {
		$found = array();
		$skip = 0;
		$expected = null;
		do {
			$query = http_build_query( array(
				'locationId' => $job['location_id'], 'associationIds' => self::ASSOCIATION,
				'skip' => $skip, 'limit' => 50,
			), '', '&', PHP_QUERY_RFC3986 );
			$page = self::api( '/associations/relations/' . rawurlencode( $job['contact_id'] ) . '?' . $query, 'v3' );
			$list = $page->relations ?? null;
			$count = $page->total ?? null;
			if ( ! is_array( $list ) || count( $list ) > 50 || ! is_int( $count ) || ( null !== $expected && $expected !== $count ) ) {
				throw new \RuntimeException( 'association_pagination' );
			}
			$expected = $count;
			foreach ( $list as $relation ) {
				if ( ! is_object( $relation ) || self::ASSOCIATION !== ( $relation->associationId ?? null )
					|| $job['contact_id'] !== ( $relation->firstRecordId ?? null )
					|| $job['location_id'] !== ( $relation->locationId ?? null )
					|| ! self::id( $relation->secondRecordId ?? null ) ) {
					throw new \RuntimeException( 'association_identity' );
				}
				$record = self::api( '/objects/' . self::OBJECT . '/records/' . rawurlencode( $relation->secondRecordId ), 'v3' )->record ?? null;
				if ( ! is_object( $record ) || $relation->secondRecordId !== ( $record->id ?? null )
					|| $job['location_id'] !== ( $record->locationId ?? null ) || ! is_object( $record->properties ?? null ) ) {
					throw new \RuntimeException( 'record_identity' );
				}
				$found[] = $record;
			}
			$skip += count( $list );
			if ( $skip > 5000 || ( ! $list && $skip < $count ) ) {
				throw new \RuntimeException( 'association_pagination' );
			}
		} while ( $skip < $expected );
		return $found;
	}

	private static function lms_enrolled( string $product, string $contact, string $location ): bool {
		$params = array( 'locationId' => $location, 'limit' => 50 );
		$seen = array();
		$found = false;
		do {
			$page = self::api( '/courses/products/' . rawurlencode( $product ) . '/enrollments?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ), 'v3' );
			if ( ! is_array( $page->enrollments ?? null ) || ! property_exists( $page, 'nextCursor' ) ) {
				throw new \RuntimeException( 'enrolment_pagination' );
			}
			foreach ( $page->enrollments as $entry ) {
				if ( ! is_object( $entry ) || $product !== ( $entry->productId ?? null ) || ! self::id( $entry->contactId ?? null ) ) {
					throw new \RuntimeException( 'enrolment_identity' );
				}
				$found = $found || $contact === $entry->contactId;
			}
			$cursor = $page->nextCursor;
			if ( null === $cursor ) {
				break;
			}
			if ( ! is_string( $cursor ) || '' === $cursor || isset( $seen[ $cursor ] ) ) {
				throw new \RuntimeException( 'enrolment_pagination' );
			}
			$seen[ $cursor ] = true;
			$params['cursor'] = $cursor;
		} while ( true );
		return $found;
	}

	private static function local_dates( object $order, array $mapping ): array {
		$created = $order->createdAt ?? null;
		if ( ! is_string( $created ) ) {
			throw new \RuntimeException( 'order_date' );
		}
		try {
			$zone = new \DateTimeZone( 'Asia/Kolkata' );
			$date = ( new \DateTimeImmutable( $created ) )->setTimezone( $zone );
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'order_date' );
		}
		if ( ! preg_match( '/^[1-9][0-9]{0,3}$/D', $mapping['duration'] ?? '' ) ) {
			throw new \RuntimeException( 'offer_duration' );
		}
		return array( $date->format( 'Y-m-d' ), $date->modify( '+' . (int) $mapping['duration'] . ' days' )->format( 'Y-m-d' ) );
	}

	private static function save( string $key, array &$job ): void {
		$job['updated_at'] = time();
		if ( ! update_option( $key, $job, false ) ) {
			wp_cache_delete( $key, 'options' );
			if ( get_option( $key ) !== $job ) {
				throw new \RuntimeException( 'queue_write' );
			}
		}
	}

	public static function process( string $key ): void {
		if ( ! Config::enrolment_execution_context() ) {
			return;
		}
		update_option( self::WORKER_HEALTH, array( 'last_worker_execution_at' => time() ), false );
		if ( ! Config::enrolment_processing() || 0 !== strpos( $key, self::JOB_PREFIX ) ) {
			return;
		}
		$job_hash = substr( $key, strlen( self::JOB_PREFIX ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $job_hash ) ) {
			return;
		}
		$order_lock = 'order_' . $job_hash;
		if ( ! self::lock( $order_lock, 0 ) ) {
			self::schedule_worker( $key, time() + 30 );
			return;
		}
		try {
			wp_cache_delete( $key, 'options' );
			$job = get_option( $key, null );
			if ( ! is_array( $job ) || in_array( $job['status'] ?? '', array( 'completed', 'quarantined', 'failed', 'manual_review' ), true ) ) {
				return;
			}
			if ( 'retry_wait' === ( $job['status'] ?? '' ) ) {
				$retry_at = $job['next_retry_at'] ?? null;
				if ( ! is_int( $retry_at ) || $retry_at < 1 ) {
					$job['status'] = 'manual_review';
					$job['error'] = 'retry_timestamp_invalid';
					self::save( $key, $job );
					return;
				}
				if ( ( $job['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
					$job['status'] = 'failed';
					$job['error'] = 'retry_limit_exhausted';
					$job['next_retry_at'] = null;
					self::save( $key, $job );
					return;
				}
				if ( $retry_at > time() ) {
					self::schedule_worker( $key, $retry_at );
					return;
				}
			}
			if ( 'processing' === ( $job['status'] ?? '' ) && ( $job['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
				$job['status'] = 'failed';
				$job['error'] = 'worker_interrupted_max_attempts';
				$job['next_retry_at'] = null;
				self::save( $key, $job );
				return;
			}
			if ( 'sending' === ( $job['notification'] ?? '' ) ) {
				$job['status'] = 'manual_review';
				$job['notification'] = 'uncertain';
				$job['error'] = 'notification_uncertain';
				self::save( $key, $job );
				return;
			}
			$job['status'] = 'processing';
			$job['next_retry_at'] = null;
			++$job['attempts'];
			$job['error'] = null;
			self::save( $key, $job );
			$order = self::order( $job );
			self::transaction( $job, $order );
			self::contact( $job );
			$resolved = self::record_items( $order, $job );
			$order_minor = self::minor( $order->amount ?? null );
			if ( null === $order_minor
				|| ! Catalogue::charge_matches( array_column( $resolved['items'], 'amount_minor' ), $order_minor )
				|| ( null !== $job['webhook_amount_minor'] && $job['webhook_amount_minor'] !== $order_minor ) ) {
				throw new \RuntimeException( 'payment_allocation' );
			}
			if ( ! $job['items'] ) {
				$job['items'] = $resolved['items'];
				self::save( $key, $job );
			} elseif ( array_column( $job['items'], 'line_id' ) !== array_column( $resolved['items'], 'line_id' ) ) {
				throw new \RuntimeException( 'order_changed' );
			}
			$records = self::existing_records( $job );
			$mappings = Mappings::all();
			foreach ( $job['items'] as &$item ) {
				if ( ! isset( $mappings[ $item['course_key'] ] ) || ! Mappings::valid( $mappings[ $item['course_key'] ] ) ) {
					throw new \RuntimeException( 'unknown_mapping' );
				}
				$mapping = $mappings[ $item['course_key'] ];
				foreach ( $records as $record ) {
					$props = $record->properties;
					if ( ( $props->payment_reference_id ?? null ) === $job['transaction_id']
						&& ( $props->course_name ?? null ) === $mapping['enum'] ) {
						$item['grant'] = $item['record'] = $item['association'] = 'complete';
						$item['record_id'] = $record->id;
						break;
					}
				}
				self::line( $key, $job, $item, $mapping, $order, $records );
				self::save( $key, $job );
			}
			unset( $item );
			if ( ! self::notify_internal( $key, $job ) ) {
				return;
			}
			$job['status'] = 'completed';
			$job['next_retry_at'] = null;
			$job['error'] = null;
			self::save( $key, $job );
		} catch ( \Throwable $error ) {
			$reason = preg_match( '/^[a-z0-9_]{3,48}$/D', $error->getMessage() ) ? $error->getMessage() : 'processing_error';
			$terminal = in_array( $reason, array(
				'order_response', 'order_id_mismatch', 'order_contact_mismatch', 'order_location_conflict',
				'order_alt_id_mismatch', 'order_alt_type_mismatch', 'order_status', 'order_payment_status',
				'order_currency', 'order_date', 'order_before_start', 'transaction_authority', 'transaction_missing', 'payment_amount',
				'order_live_mode_missing', 'transaction_live_mode_missing', 'payment_mode_conflict', 'payment_test_mode', 'payment_marked_test',
				'transaction_provider_type_missing', 'transaction_provider_type', 'transaction_custom_provider_missing',
				'transaction_provider_name_missing', 'transaction_provider_name', 'transaction_provider_account_missing',
				'transaction_provider_account_test', 'contact_identity', 'order_items', 'order_line', 'unknown_mapping',
				'ambiguous_mapping', 'payment_allocation', 'order_changed', 'webhook_contract',
				'webhook_metadata', 'identity_conflict', 'duplicate_purchase', 'already_enrolled',
				'record_conflict', 'amount_overflow', 'ambiguous_transaction',
			), true );
			wp_cache_delete( $key, 'options' );
			$job = get_option( $key, array() );
			if ( ! is_array( $job ) ) {
				return;
			}
			foreach ( $job['items'] ?? array() as &$failed_item ) {
				if ( 'complete' !== ( $failed_item['grant'] ?? '' ) || 'complete' !== ( $failed_item['record'] ?? '' )
					|| 'complete' !== ( $failed_item['association'] ?? '' ) || 'complete' !== ( $failed_item['tags'] ?? '' ) ) {
					$failed_item['error'] = $reason;
				}
			}
			unset( $failed_item );
			$job['status'] = 'contact_not_found' === $reason
				? 'manual_review'
				: ( $terminal ? 'quarantined' : ( $job['attempts'] >= self::MAX_ATTEMPTS ? 'failed' : 'retry_wait' ) );
			$job['error'] = $reason;
			$delay = array( 60, 300, 900, 3600 );
			$job['next_retry_at'] = 'retry_wait' === $job['status']
				? time() + $delay[ min( count( $delay ) - 1, max( 0, $job['attempts'] - 1 ) ) ]
				: null;
			try {
				self::save( $key, $job );
			} catch ( \Throwable $ignored ) {
				return;
			}
			if ( 'retry_wait' === $job['status'] ) {
				self::schedule_worker( $key, (int) $job['next_retry_at'] );
			}
		} finally {
			self::unlock( $order_lock );
		}
	}

	private static function recovery_keys( string $cursor ): array {
		global $wpdb;
		$pattern = $wpdb->esc_like( self::JOB_PREFIX ) . '%';
		$query = $wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name ASC LIMIT %d",
			$pattern,
			$cursor,
			self::RECOVERY_SCAN_LIMIT
		);
		$keys = $wpdb->get_col( $query );
		if ( ! is_array( $keys ) ) {
			throw new \RuntimeException( 'queue_recovery_query' );
		}
		return array_values( array_filter( $keys, static function ( $key ) {
			return is_string( $key ) && preg_match( '/^oac_enrolment_job_[a-f0-9]{64}$/D', $key );
		} ) );
	}

	public static function recover_queue(): void {
		if ( ! Config::enrolment_processing() || ! self::lock( 'queue_recovery', 0 ) ) {
			return;
		}
		$health = get_option( self::HEALTH, array() );
		$health = is_array( $health ) ? $health : array();
		$now = time();
		try {
			$cursor = is_string( $health['recovery_cursor'] ?? null ) ? $health['recovery_cursor'] : '';
			$keys = self::recovery_keys( $cursor );
			if ( ! $keys && '' !== $cursor ) {
				$cursor = '';
				$keys = self::recovery_keys( '' );
			}
			$index = (array) get_option( self::INDEX, array() );
			$index = array_values( array_unique( array_merge( $index, $keys ) ) );
			$scanned_to = $cursor;
			$scheduled = 0;
			$scan_complete = count( $keys ) < self::RECOVERY_SCAN_LIMIT;
			foreach ( $keys as $key ) {
				if ( $scheduled >= self::RECOVERY_BATCH_LIMIT ) {
					$scan_complete = false;
					break;
				}
				$scanned_to = $key;
				$job = get_option( $key, null );
				if ( ! is_array( $job ) || self::key(
					(string) ( $job['location_id'] ?? '' ),
					(string) ( $job['order_id'] ?? '' )
				) !== $key || Config::ids()['location_id'] !== ( $job['location_id'] ?? null ) ) {
					continue;
				}
				$status = $job['status'] ?? '';
				$retry_at = $job['next_retry_at'] ?? null;
				$eligible = in_array( $status, array( 'queued', 'processing' ), true )
					|| ( 'retry_wait' === $status && is_int( $retry_at ) && $retry_at > 0 );
				if ( ! $eligible || false !== wp_next_scheduled( self::WORKER, array( $key ) ) ) {
					continue;
				}
				$order_lock = 'order_' . substr( $key, strlen( self::JOB_PREFIX ) );
				if ( ! self::lock( $order_lock, 0 ) ) {
					continue;
				}
				try {
					wp_cache_delete( $key, 'options' );
					$job = get_option( $key, null );
					if ( ! is_array( $job )
						|| self::key( (string) ( $job['location_id'] ?? '' ), (string) ( $job['order_id'] ?? '' ) ) !== $key
						|| Config::ids()['location_id'] !== ( $job['location_id'] ?? null ) ) {
						continue;
					}
					$status = $job['status'] ?? '';
					$retry_at = $job['next_retry_at'] ?? null;
					if ( false !== wp_next_scheduled( self::WORKER, array( $key ) ) ) {
						continue;
					}
					if ( in_array( $status, array( 'processing', 'retry_wait' ), true )
						&& ( $job['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) {
						$job['status'] = 'failed';
						$job['error'] = 'processing' === $status ? 'worker_interrupted_max_attempts' : 'retry_limit_exhausted';
						$job['next_retry_at'] = null;
						self::save( $key, $job );
						continue;
					}
					if ( 'retry_wait' === $status && ( ! is_int( $retry_at ) || $retry_at < 1 ) ) {
						continue;
					}
					if ( ! in_array( $status, array( 'queued', 'processing', 'retry_wait' ), true ) ) {
						continue;
					}
					$when = 'retry_wait' === $status ? $retry_at : time() + 5;
					if ( ! self::schedule_worker( $key, $when ) ) {
						throw new \RuntimeException( 'queue_recovery_schedule' );
					}
					++$scheduled;
				} finally {
					self::unlock( $order_lock );
				}
			}
			$health['recovery_cursor'] = $scan_complete ? '' : $scanned_to;
			$health['last_recovery_at'] = $now;
			$health['last_successful_recovery_at'] = $now;
			$health['last_recovery_error'] = null;
			$health['recovered_event_count'] = $scheduled;
			update_option( self::INDEX, $index, false );
			update_option( self::HEALTH, $health, false );
		} catch ( \Throwable $error ) {
			$health['last_recovery_at'] = $now;
			$health['last_recovery_error'] = self::safe_error( $error );
			update_option( self::HEALTH, $health, false );
		} finally {
			self::unlock( 'queue_recovery' );
		}
	}

	private static function notify_internal( string $key, array &$job ): bool {
		if ( ! defined( 'OAC_COMMERCE_INTERNAL_NOTIFICATION_WORKFLOW_ID' ) ) {
			$job['notification'] = 'not_configured';
			self::save( $key, $job );
			return true;
		}
		$workflow = OAC_COMMERCE_INTERNAL_NOTIFICATION_WORKFLOW_ID;
		if ( ! is_string( $workflow ) || ! preg_match( '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $workflow ) ) {
			$job['status'] = 'manual_review';
			$job['notification'] = 'invalid_configuration';
			$job['error'] = 'notification_configuration';
			self::save( $key, $job );
			return false;
		}
		if ( 'sent' === ( $job['notification'] ?? '' ) ) {
			return true;
		}
		$job['notification'] = 'sending';
		self::save( $key, $job );
		try {
			$result = self::write(
				'/contacts/' . rawurlencode( $job['contact_id'] ) . '/workflow/' . rawurlencode( $workflow ),
				'2021-07-28', 'POST', array()
			);
			if ( 'conflict' === $result || ! is_object( $result ) ) {
				throw new \RuntimeException( 'notification_uncertain' );
			}
			$job['notification'] = 'sent';
			self::save( $key, $job );
			return true;
		} catch ( \Throwable $error ) {
			$job['status'] = 'manual_review';
			$job['notification'] = 'uncertain';
			$job['error'] = 'notification_uncertain';
			self::save( $key, $job );
			return false;
		}
	}

	private static function line( string $key, array &$job, array &$item, array $mapping, object $order, array $records ): void {
		$line_lock = 'contact_course_' . hash( 'sha256', $job['location_id'] . '|' . $job['contact_id'] . '|' . $mapping['lms'] );
		if ( ! self::lock( $line_lock, 0 ) ) {
			throw new \RuntimeException( 'concurrent_course' );
		}
		try {
			if ( in_array( $item['grant'], array( 'pending', 'sending', 'uncertain' ), true ) ) {
				foreach ( $records as $record ) {
					if ( ( $record->properties->course_name ?? null ) === $mapping['enum'] ) {
						throw new \RuntimeException( 'duplicate_purchase' );
					}
				}
				if ( self::lms_enrolled( $mapping['lms'], $job['contact_id'], $job['location_id'] ) ) {
					throw new \RuntimeException( 'duplicate_purchase' );
				}
				$item['grant'] = 'sending';
				self::save( $key, $job );
				$grant = self::write(
					'/courses/enrollments?' . http_build_query( array( 'locationId' => $job['location_id'] ), '', '&', PHP_QUERY_RFC3986 ),
					'v3', 'POST', array( 'contactId' => $job['contact_id'], 'offerId' => $mapping['offer'] )
				);
				if ( 'conflict' === $grant || ! is_object( $grant ) || true === ( $grant->alreadyEnrolled ?? false ) ) {
					throw new \RuntimeException( 'already_enrolled' );
				}
				if ( true !== ( $grant->success ?? null ) && false !== ( $grant->alreadyEnrolled ?? null ) && ! isset( $grant->enrollment ) ) {
					throw new \RuntimeException( 'grant_response' );
				}
				$item['grant'] = 'complete';
				self::save( $key, $job );
			}
			$exists = false;
			foreach ( $records as $record ) {
				if ( ( $record->properties->enrolment_id ?? null ) === $item['enrolment_id'] ) {
					$item['record_id'] = $record->id;
					$exists = true;
					break;
				}
			}
			if ( ! $exists && in_array( $item['record'], array( 'pending', 'creating' ), true ) ) {
				$dates = self::local_dates( $order, $mapping );
				$body = array(
					'locationId' => $job['location_id'],
					'properties' => array(
						'enrolment_id' => $item['enrolment_id'],
						'course_name' => $mapping['enum'],
						'enrolment_date' => $dates[0],
						'enrolment_status' => 'active',
						'payment_status' => 'paid',
						'amount_paid' => array( 'currency' => 'default', 'value' => ( $item['amount_minor'] % 100
							? (float) sprintf( '%d.%02d', intdiv( $item['amount_minor'], 100 ), $item['amount_minor'] % 100 )
							: intdiv( $item['amount_minor'], 100 ) ) ),
						'payment_reference_id' => $job['transaction_id'],
						'access_expiration_date' => $dates[1],
					),
				);
				$item['record'] = 'creating';
				self::save( $key, $job );
				$response = self::write( '/objects/' . self::OBJECT . '/records', 'v3', 'POST', $body );
				if ( 'conflict' === $response ) {
					throw new \RuntimeException( 'record_conflict' );
				}
				$record = is_object( $response ) ? ( $response->record ?? null ) : null;
				$record_id = is_object( $record ) ? ( $record->id ?? $record->_id ?? null ) : null;
				if ( ! self::id( $record_id ) ) {
					throw new \RuntimeException( 'record_response' );
				}
				$item['record_id'] = $record_id;
				self::save( $key, $job );
			}
			$item['record'] = 'complete';
			self::save( $key, $job );
			if ( in_array( $item['association'], array( 'pending', 'linking' ), true ) ) {
				$body = array(
					'locationId' => $job['location_id'], 'associationId' => self::ASSOCIATION,
					'firstRecordId' => $job['contact_id'], 'secondRecordId' => $item['record_id'],
				);
				$item['association'] = 'linking';
				self::save( $key, $job );
				$response = self::write( '/associations/relations', 'v3', 'POST', $body );
				if ( 'conflict' === $response ) {
					$relations = self::existing_records( $job );
					$linked = false;
					foreach ( $relations as $record ) {
						$linked = $linked || $item['record_id'] === $record->id;
					}
					if ( ! $linked ) {
						throw new \RuntimeException( 'association_conflict' );
					}
				}
				$item['association'] = 'complete';
				self::save( $key, $job );
			}
			$required_tags = array_values( array_unique( array_merge(
				array( 'oac-student', 'oac-customer' ),
				array( Mappings::effective_tag( $mapping ) )
			) ) );
			$updated = self::contact( $job );
			if ( 'customer' !== strtolower( (string) ( $updated->type ?? '' ) ) ) {
				$item['contact_type'] = 'updating';
				$item['tags'] = 'updating';
				self::save( $key, $job );
				$result = self::write(
					'/contacts/' . rawurlencode( $job['contact_id'] ),
					'2021-07-28',
					'PUT',
					array( 'type' => 'customer' ),
					'contact_type'
				);
				if ( 'conflict' === $result ) {
					$updated = self::contact( $job, 'contact_type_verify' );
					if ( 'customer' !== strtolower( (string) ( $updated->type ?? '' ) ) ) {
						throw new \RuntimeException( 'contact_type_http_409' );
					}
				}
				$item['contact_type'] = 'complete';
				self::save( $key, $job );
			} else {
				$item['contact_type'] = 'complete';
			}
			if ( array_diff( $required_tags, (array) ( $updated->tags ?? array() ) ) ) {
				$item['contact_tags'] = 'updating';
				$item['tags'] = 'updating';
				self::save( $key, $job );
				$result = self::write(
					'/contacts/' . rawurlencode( $job['contact_id'] ) . '/tags',
					'2021-07-28',
					'POST',
					array( 'tags' => $required_tags ),
					'contact_tags'
				);
				if ( 'conflict' === $result ) {
					$updated = self::contact( $job, 'contact_tags_verify' );
					if ( array_diff( $required_tags, (array) ( $updated->tags ?? array() ) ) ) {
						throw new \RuntimeException( 'contact_tags_http_409' );
					}
				}
				$item['contact_tags'] = 'complete';
				self::save( $key, $job );
			} else {
				$item['contact_tags'] = 'complete';
			}
			$verified = self::contact( $job, 'contact_verify' );
			if ( 'customer' !== strtolower( (string) ( $verified->type ?? '' ) ) ) {
				throw new \RuntimeException( 'contact_type_verify' );
			}
			if ( array_diff( $required_tags, (array) ( $verified->tags ?? array() ) ) ) {
				throw new \RuntimeException( 'contact_tags_verify' );
			}
			$item['tags'] = 'complete';
			$item['error'] = null;
			self::save( $key, $job );
		} finally {
			self::unlock( $line_lock );
		}
	}

	private static function reprocessable_status( array $job ): bool {
		return in_array( $job['status'] ?? '', array( 'quarantined', 'retry_wait' ), true )
			|| ( 'manual_review' === ( $job['status'] ?? '' ) && 'contact_not_found' === ( $job['error'] ?? null ) );
	}

	public static function repair_tags( string $job_id, int $user_id ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! Config::enrolment_processing()
			|| $user_id < 1 || ! preg_match( '/^[a-f0-9]{32}$/D', $job_id ) ) {
			return false;
		}
		foreach ( (array) get_option( self::INDEX, array() ) as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^oac_enrolment_job_[a-f0-9]{64}$/D', $key ) ) {
				continue;
			}
			$job = get_option( $key, null );
			if ( ! is_array( $job ) || ! hash_equals( $job_id, $job['id'] ?? '' )
				|| 'completed' !== ( $job['status'] ?? '' ) ) {
				continue;
			}
			if ( ! self::id( $job['location_id'] ?? null ) || Config::ids()['location_id'] !== $job['location_id']
				|| ! self::id( $job['order_id'] ?? null ) || ! self::id( $job['transaction_id'] ?? null )
				|| ! self::id( $job['contact_id'] ?? null ) || self::key( $job['location_id'], $job['order_id'] ) !== $key
				|| empty( $job['items'] ) || ! is_array( $job['items'] ) ) {
				return false;
			}
			$order_lock = 'order_' . substr( $key, strlen( self::JOB_PREFIX ) );
			if ( ! self::lock( $order_lock, 0 ) ) {
				return false;
			}
			try {
				wp_cache_delete( $key, 'options' );
				$job = get_option( $key, null );
				if ( ! is_array( $job ) || ! hash_equals( $job_id, $job['id'] ?? '' )
					|| 'completed' !== ( $job['status'] ?? '' )
					|| ! self::id( $job['location_id'] ?? null ) || Config::ids()['location_id'] !== $job['location_id']
					|| ! self::id( $job['order_id'] ?? null ) || self::key( $job['location_id'], $job['order_id'] ) !== $key
					|| ! self::id( $job['transaction_id'] ?? null ) || ! self::id( $job['contact_id'] ?? null )
					|| empty( $job['items'] ) || ! is_array( $job['items'] ) ) {
					return false;
				}
				$history = (array) ( $job['manual_tag_repairs'] ?? array() );
				$history[] = array( 'at' => time(), 'user_id' => $user_id, 'status' => 'started', 'error' => null );
				$repair_index = count( $history ) - 1;
				$job['manual_tag_repairs'] = $history;
				self::save( $key, $job );
				$changed = false;
				$mappings = Mappings::all();
				try {
					foreach ( $job['items'] as &$item ) {
						if ( ! is_array( $item ) || ! isset( $mappings[ $item['course_key'] ?? '' ] )
							|| ! Mappings::valid( $mappings[ $item['course_key'] ] )
							|| 'complete' !== ( $item['grant'] ?? '' ) || 'complete' !== ( $item['record'] ?? '' )
							|| 'complete' !== ( $item['association'] ?? '' ) ) {
							throw new \RuntimeException( 'tag_repair_checkpoint' );
						}
						$mapping = $mappings[ $item['course_key'] ];
						$line_lock = 'contact_course_' . hash( 'sha256', $job['location_id'] . '|' . $job['contact_id'] . '|' . $mapping['lms'] );
						if ( ! self::lock( $line_lock, 0 ) ) {
							throw new \RuntimeException( 'tag_repair_concurrent_course' );
						}
						try {
							$required_tags = array_values( array_unique( array(
								'oac-student', 'oac-customer', Mappings::effective_tag( $mapping ),
							) ) );
							if ( in_array( '', $required_tags, true ) ) {
								throw new \RuntimeException( 'tag_repair_mapping' );
							}
							$contact = self::contact( $job, 'tag_repair_contact_read' );
							$missing = array_values( array_diff( $required_tags, (array) ( $contact->tags ?? array() ) ) );
							if ( $missing ) {
								$item['tags'] = 'updating';
								$item['tag_repair'] = 'updating';
								self::save( $key, $job );
								$result = self::write(
									'/contacts/' . rawurlencode( $job['contact_id'] ) . '/tags',
									'2021-07-28',
									'POST',
									array( 'tags' => $missing ),
									'tag_repair_tags'
								);
								if ( 'conflict' === $result ) {
									$contact = self::contact( $job, 'tag_repair_verify' );
									if ( array_diff( $required_tags, (array) ( $contact->tags ?? array() ) ) ) {
										throw new \RuntimeException( 'tag_repair_tags_http_409' );
									}
								}
								$contact = self::contact( $job, 'tag_repair_verify' );
								if ( array_diff( $required_tags, (array) ( $contact->tags ?? array() ) ) ) {
									throw new \RuntimeException( 'tag_repair_tags_verify' );
								}
								$changed = true;
							}
							$item['tags'] = 'complete';
							$item['tag_repair'] = 'complete';
							$item['error'] = null;
							self::save( $key, $job );
						} finally {
							self::unlock( $line_lock );
						}
					}
					unset( $item );
					$job['manual_tag_repairs'][ $repair_index ]['status'] = $changed ? 'completed' : 'no_missing_tags';
					$job['manual_tag_repairs'][ $repair_index ]['finished_at'] = time();
					self::save( $key, $job );
					return true;
				} catch ( \Throwable $error ) {
					unset( $item );
					$reason = preg_match( '/^[a-z0-9_]{3,48}$/D', $error->getMessage() )
						? $error->getMessage()
						: 'tag_repair_failed';
					$job['manual_tag_repairs'][ $repair_index ]['status'] = 'failed';
					$job['manual_tag_repairs'][ $repair_index ]['finished_at'] = time();
					$job['manual_tag_repairs'][ $repair_index ]['error'] = $reason;
					try {
						self::save( $key, $job );
					} catch ( \Throwable $save_error ) {
						return false;
					}
					return false;
				}
			} finally {
				self::unlock( $order_lock );
			}
		}
		return false;
	}

	public static function retry( string $job_id ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! Config::enrolment_processing()
			|| ! preg_match( '/^[a-f0-9]{32}$/D', $job_id ) ) {
			return false;
		}
		foreach ( (array) get_option( self::INDEX, array() ) as $key ) {
			$job = get_option( $key, null );
			if ( is_array( $job ) && hash_equals( $job_id, $job['id'] ?? '' ) && 'failed' === ( $job['status'] ?? '' )
				&& ( $job['attempts'] ?? self::MAX_ATTEMPTS ) < self::MAX_ATTEMPTS + 1 ) {
				$order_lock = 'order_' . substr( $key, strlen( self::JOB_PREFIX ) );
				if ( ! self::lock( $order_lock, 0 ) ) {
					return false;
				}
				try {
					wp_cache_delete( $key, 'options' );
					$job = get_option( $key, null );
					if ( ! is_array( $job ) || ! hash_equals( $job_id, $job['id'] ?? '' )
						|| 'failed' !== ( $job['status'] ?? '' ) ) {
						return false;
					}
					$previous = $job;
					$job['status'] = 'queued';
					$job['error'] = null;
					$job['next_retry_at'] = null;
					self::save( $key, $job );
					if ( ! self::schedule_worker( $key, time() + 5 ) ) {
						$job = $previous;
						self::save( $key, $job );
						return false;
					}
					return true;
				} finally {
					self::unlock( $order_lock );
				}
			}
		}
		return false;
	}

	/**
	 * "Delete" an enrolment job from Diagnostics. The job itself is kept unchanged with a hidden
	 * mark: it is what stops a repeated webhook or the reconciliation from processing the order a
	 * second time, and queue recovery would list it again if it were removed. Only jobs that are
	 * no longer processing can be hidden.
	 */
	public static function hide( string $job_id, int $user_id ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! Config::active()
			|| $user_id < 1 || ! preg_match( '/^[a-f0-9]{32}$/D', $job_id ) ) {
			return false;
		}
		foreach ( (array) get_option( self::INDEX, array() ) as $key ) {
			$job = get_option( $key, null );
			if ( ! is_array( $job ) || ! hash_equals( $job_id, (string) ( $job['id'] ?? '' ) ) ) {
				continue;
			}
			$order_lock = 'order_' . substr( $key, strlen( self::JOB_PREFIX ) );
			if ( ! self::lock( $order_lock, 0 ) ) {
				return false;
			}
			try {
				wp_cache_delete( $key, 'options' );
				$job = get_option( $key, null );
				if ( ! is_array( $job ) || ! hash_equals( $job_id, (string) ( $job['id'] ?? '' ) )
					|| ! in_array( $job['status'] ?? '', array( 'completed', 'failed', 'quarantined', 'manual_review' ), true ) ) {
					return false; // The worker skips these statuses, and holds the same order lock.
				}
				$job['hidden'] = array( 'at' => time(), 'user_id' => $user_id );
				self::save( $key, $job );
				return true;
			} finally {
				self::unlock( $order_lock );
			}
		}
		return false;
	}

	public static function reprocess( string $job_id, int $user_id ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! Config::enrolment_processing()
			|| $user_id < 1 || ! preg_match( '/^[a-f0-9]{32}$/D', $job_id ) ) {
			return false;
		}
		foreach ( (array) get_option( self::INDEX, array() ) as $key ) {
			if ( 0 !== strpos( $key, self::JOB_PREFIX ) || ! preg_match( '/^oac_enrolment_job_[a-f0-9]{64}$/D', $key ) ) {
				continue;
			}
			$job = get_option( $key, null );
			if ( ! is_array( $job ) || ! hash_equals( $job_id, $job['id'] ?? '' )
				|| ! self::reprocessable_status( $job ) ) {
				continue;
			}
			if ( ! self::id( $job['location_id'] ?? null ) || Config::ids()['location_id'] !== $job['location_id']
				|| ! self::id( $job['order_id'] ?? null ) || ! self::id( $job['transaction_id'] ?? null )
				|| ! self::id( $job['contact_id'] ?? null ) || self::key( $job['location_id'], $job['order_id'] ) !== $key ) {
				return false;
			}
			$order_lock = 'order_' . substr( $key, strlen( self::JOB_PREFIX ) );
			if ( ! self::lock( $order_lock, 0 ) ) {
				return false;
			}
			try {
				wp_cache_delete( $key, 'options' );
				$job = get_option( $key, null );
				if ( ! is_array( $job ) || ! hash_equals( $job_id, $job['id'] ?? '' )
					|| ! self::reprocessable_status( $job )
					|| Config::ids()['location_id'] !== ( $job['location_id'] ?? null ) ) {
					return false;
				}
				$previous_status = $job['status'];
				$previous_retry_at = $job['next_retry_at'] ?? null;
				$cleared = wp_clear_scheduled_hook( self::WORKER, array( $key ) );
				if ( false === $cleared || is_wp_error( $cleared ) ) {
					return false;
				}
				$history = (array) ( $job['manual_reprocessing'] ?? array() );
				$history[] = array(
					'at' => time(),
					'user_id' => $user_id,
					'previous_error' => preg_match( '/^[a-z0-9_]{3,48}$/D', $job['error'] ?? '' ) ? $job['error'] : 'unknown',
					'action' => 'retry_wait' === $previous_status ? 'retry_now' : 'reprocess',
					'previous_status' => $previous_status,
				);
				$job['manual_reprocessing'] = $history;
				$job['status'] = 'queued';
				$job['next_retry_at'] = null;
				self::save( $key, $job );
				if ( ! self::schedule_worker( $key, time() ) ) {
					$history[ count( $history ) - 1 ]['schedule_result'] = 'failed';
					$job['manual_reprocessing'] = $history;
					$job['status'] = $previous_status;
					$job['next_retry_at'] = $previous_retry_at;
					self::save( $key, $job );
					if ( 'retry_wait' === $previous_status && is_numeric( $previous_retry_at ) ) {
						self::schedule_worker( $key, max( time(), (int) $previous_retry_at ) );
					}
					return false;
				}
				return true;
			} finally {
				self::unlock( $order_lock );
			}
		}
		return false;
	}

	public static function diagnostics(): array {
		if ( ! Config::active() || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$jobs = array();
		foreach ( (array) get_option( self::INDEX, array() ) as $key ) {
			$job = get_option( $key, null );
			if ( ! is_array( $job ) || ! empty( $job['hidden'] ) ) {
				continue; // Deleted from Diagnostics (hide()).
			}
			$items = array();
			foreach ( (array) $job['items'] as $item ) {
				$items[] = array_intersect_key( $item, array_flip( array(
					'course_key', 'line_id', 'grant', 'record', 'association', 'tags', 'tag_repair', 'error',
				) ) );
			}
			$manual_history = (array) ( $job['manual_reprocessing'] ?? array() );
			$last_manual_reprocess = $manual_history ? $manual_history[ count( $manual_history ) - 1 ] : array();
			$last_manual_at = is_array( $last_manual_reprocess ) && is_int( $last_manual_reprocess['at'] ?? null )
				&& $last_manual_reprocess['at'] > 0 ? $last_manual_reprocess['at'] : null;
			$tag_repair_history = (array) ( $job['manual_tag_repairs'] ?? array() );
			$last_tag_repair = $tag_repair_history ? $tag_repair_history[ count( $tag_repair_history ) - 1 ] : array();
			$repairable_tags = 'completed' === ( $job['status'] ?? '' ) && ! empty( $items );
			foreach ( $items as $item ) {
				$repairable_tags = $repairable_tags && 'complete' === ( $item['grant'] ?? '' )
					&& 'complete' === ( $item['record'] ?? '' ) && 'complete' === ( $item['association'] ?? '' );
			}
			$jobs[] = array(
				'id' => $job['id'], 'order_id' => $job['order_id'], 'transaction_id' => $job['transaction_id'],
				'status' => $job['status'], 'attempts' => $job['attempts'], 'error' => $job['error'],
				'created_at' => $job['created_at'], 'notification' => $job['notification'] ?? 'not_configured',
				'items' => $items, 'retryable' => 'failed' === $job['status'],
				'tags_repairable' => $repairable_tags,
				'tag_repair_count' => count( $tag_repair_history ),
				'last_tag_repair' => isset( $last_tag_repair['at'] ) && is_int( $last_tag_repair['at'] )
					? array(
						'at' => $last_tag_repair['at'],
						'user_id' => is_int( $last_tag_repair['user_id'] ?? null ) ? $last_tag_repair['user_id'] : null,
						'status' => in_array( $last_tag_repair['status'] ?? '', array( 'started', 'completed', 'no_missing_tags', 'failed' ), true )
							? $last_tag_repair['status'] : 'unknown',
						'error' => preg_match( '/^[a-z0-9_]{3,48}$/D', $last_tag_repair['error'] ?? '' )
							? $last_tag_repair['error'] : null,
					)
					: null,
				'reprocessable' => 'quarantined' === $job['status']
					|| ( 'manual_review' === $job['status'] && 'contact_not_found' === ( $job['error'] ?? null ) ),
				'retry_nowable' => 'retry_wait' === $job['status'],
				'deletable' => in_array( $job['status'], array( 'completed', 'failed', 'quarantined', 'manual_review' ), true ),
				'next_retry_at' => $job['next_retry_at'] ?? null,
				'manual_reprocess_count' => count( $manual_history ),
				'last_manual_reprocess' => null === $last_manual_at ? null : array(
					'at' => $last_manual_at,
					'user_id' => is_int( $last_manual_reprocess['user_id'] ?? null ) && $last_manual_reprocess['user_id'] > 0
						? $last_manual_reprocess['user_id'] : null,
					'previous_error' => $last_manual_reprocess['previous_error'] ?? null,
					'action' => in_array( $last_manual_reprocess['action'] ?? '', array( 'retry_now', 'reprocess' ), true )
						? $last_manual_reprocess['action'] : null,
					'previous_status' => $last_manual_reprocess['previous_status'] ?? null,
				),
			);
		}
		return $jobs;
	}

	public static function processing_health(): array {
		if ( ! Config::active() || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$health = get_option( self::HEALTH, array() );
		$health = is_array( $health ) ? $health : array();
		$worker_health = get_option( self::WORKER_HEALTH, array() );
		$worker_health = is_array( $worker_health ) ? $worker_health : array();
		$stranded = 0;
		$next_worker = null;
		foreach ( (array) get_option( self::INDEX, array() ) as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^oac_enrolment_job_[a-f0-9]{64}$/D', $key ) ) {
				continue;
			}
			$job = get_option( $key, null );
			if ( ! is_array( $job ) ) {
				continue;
			}
			$scheduled = wp_next_scheduled( self::WORKER, array( $key ) );
			if ( 'queued' === ( $job['status'] ?? '' ) && false === $scheduled ) {
				++$stranded;
			}
			if ( false !== $scheduled && ( null === $next_worker || $scheduled < $next_worker ) ) {
				$next_worker = $scheduled;
			}
		}
		return array(
			'cli_execution_eligible' => Config::cli_enrolment_eligible(),
			'blocked_reason' => Config::enrolment_block_reason(),
			'last_worker_execution_at' => $worker_health['last_worker_execution_at'] ?? null,
			'last_successful_recovery_at' => $health['last_successful_recovery_at'] ?? null,
			'last_recovery_error' => $health['last_recovery_error'] ?? null,
			'stranded_queued_orders' => $stranded,
			'next_processing_event_at' => $next_worker,
			'next_recovery_event_at' => wp_next_scheduled( self::RECOVER ),
		);
	}

	public static function register_routes(): void {
		register_rest_route( Rest::NS, '/diagnostics/enrolments/(?P<id>[a-f0-9]{32})/retry', array(
			'methods' => 'POST', 'permission_callback' => array( Rest::class, 'permission' ),
			'callback' => static function ( $request ) {
				$id = $request->get_url_params()['id'] ?? '';
				return self::retry( $id )
					? array( 'result' => 'retry_scheduled' )
					: new \WP_Error( 'oac_retry_blocked', 'This failed enrolment cannot be retried.', array( 'status' => 409 ) );
			},
		) );
		register_rest_route( Rest::NS, '/diagnostics/enrolments/(?P<id>[a-f0-9]{32})/reprocess', array(
			'methods' => 'POST', 'permission_callback' => array( Rest::class, 'permission' ),
			'callback' => static function ( $request ) {
				$id = $request->get_url_params()['id'] ?? '';
				$body = $request->get_json_params();
				if ( ! is_array( $body ) || array_diff( array_keys( $body ), array( 'revision', 'confirmed' ) )
					|| ! is_string( $body['revision'] ?? null ) || ! hash_equals( Operations::revision(), $body['revision'] )
					|| true !== ( $body['confirmed'] ?? null ) ) {
					return new \WP_Error( 'oac_reprocess_confirmation', 'Confirm reprocessing the order.', array( 'status' => 400 ) );
				}
				return self::reprocess( $id, (int) get_current_user_id() )
					? array( 'result' => 'reprocess_scheduled' )
					: new \WP_Error( 'oac_reprocess_blocked', 'This order cannot be reprocessed.', array( 'status' => 409 ) );
			},
		) );
		register_rest_route( Rest::NS, '/diagnostics/enrolments/(?P<id>[a-f0-9]{32})/delete', array(
			'methods' => 'POST', 'permission_callback' => array( Rest::class, 'permission' ),
			'callback' => static function ( $request ) {
				$id = $request->get_url_params()['id'] ?? '';
				$body = $request->get_json_params();
				if ( ! is_array( $body ) || array_diff( array_keys( $body ), array( 'revision', 'confirmed' ) )
					|| ! is_string( $body['revision'] ?? null ) || ! hash_equals( Operations::revision(), $body['revision'] )
					|| true !== ( $body['confirmed'] ?? null ) ) {
					return new \WP_Error( 'oac_delete_confirmation', 'Confirm deleting the order from Diagnostics.', array( 'status' => 400 ) );
				}
				return self::hide( $id, (int) get_current_user_id() )
					? array( 'result' => 'deleted' )
					: new \WP_Error( 'oac_delete_blocked', 'Only orders that have finished processing can be deleted.', array( 'status' => 409 ) );
			},
		) );
		register_rest_route( Rest::NS, '/diagnostics/enrolments/delete', array(
			'methods' => 'POST', 'permission_callback' => array( Rest::class, 'permission' ),
			'callback' => static function ( $request ) {
				$body = $request->get_json_params();
				$ids = is_array( $body ) && is_array( $body['ids'] ?? null ) ? array_values( array_unique( $body['ids'] ) ) : array();
				if ( ! is_array( $body ) || array_diff( array_keys( $body ), array( 'revision', 'confirmed', 'ids' ) )
					|| ! is_string( $body['revision'] ?? null ) || ! hash_equals( Operations::revision(), $body['revision'] )
					|| true !== ( $body['confirmed'] ?? null ) || ! $ids || count( $ids ) > 200 ) {
					return new \WP_Error( 'oac_delete_confirmation', 'Choose the orders and confirm deleting them from Diagnostics.', array( 'status' => 400 ) );
				}
				$deleted = 0;
				foreach ( $ids as $id ) {
					$deleted += is_string( $id ) && self::hide( $id, (int) get_current_user_id() ) ? 1 : 0;
				}
				if ( 0 === $deleted ) {
					return new \WP_Error( 'oac_delete_blocked', 'None of these orders could be deleted. Only orders that have finished processing can be.', array( 'status' => 409 ) );
				}
				return array( 'result' => 'deleted', 'count' => $deleted, 'skipped' => count( $ids ) - $deleted );
			},
		) );
		register_rest_route( Rest::NS, '/diagnostics/enrolments/(?P<id>[a-f0-9]{32})/repair-tags', array(
			'methods' => 'POST', 'permission_callback' => array( Rest::class, 'permission' ),
			'callback' => static function ( $request ) {
				$id = $request->get_url_params()['id'] ?? '';
				$body = $request->get_json_params();
				if ( ! is_array( $body ) || array_diff( array_keys( $body ), array( 'revision', 'confirmed' ) )
					|| ! is_string( $body['revision'] ?? null ) || ! hash_equals( Operations::revision(), $body['revision'] )
					|| true !== ( $body['confirmed'] ?? null ) ) {
					return new \WP_Error( 'oac_tag_repair_confirmation', 'Confirm the tag-only repair.', array( 'status' => 400 ) );
				}
				return self::repair_tags( $id, (int) get_current_user_id() )
					? array( 'result' => 'tags_verified' )
					: new \WP_Error( 'oac_tag_repair_blocked', 'Tag repair could not be completed. Review the updated processing status.', array( 'status' => 409 ) );
			},
		) );
	}

	public static function reconcile(): void {
		if ( ! Config::enrolment_processing() ) {
			return;
		}
		if ( ! self::lock( 'reconciliation', 0 ) ) {
			return;
		}
		try {
			self::reconcile_locked();
		} finally {
			self::unlock( 'reconciliation' );
		}
	}

	private static function reconcile_locked(): void {
		$start = strtotime( OAC_COMMERCE_ENROLMENT_START_AT );
		if ( false === $start ) {
			return;
		}
		$option = 'oac_enrolment_reconcile_' . hash( 'sha256', serialize( Config::ids() ) );
		$state = get_option( $option, array( 'watermark' => $start, 'offset' => 0, 'upper' => 0 ) );
		if ( ! is_array( $state ) || ( $state['watermark'] ?? 0 ) < $start ) {
			$state = array( 'watermark' => $start, 'offset' => 0, 'upper' => 0 );
		}
		if ( 0 === $state['upper'] ) {
			$state['upper'] = time();
			$state['offset'] = 0;
		}
		for ( $page_count = 0; $page_count < 5; ++$page_count ) {
			$query = http_build_query( array(
				'altId' => Config::ids()['location_id'], 'altType' => 'location', 'paymentMode' => 'live',
				'limit' => 10, 'offset' => $state['offset'],
			), '', '&', PHP_QUERY_RFC3986 );
			try {
				$page = self::api( '/payments/orders?' . $query, '2021-07-28' );
			} catch ( \Throwable $error ) {
				$state['last_error'] = self::safe_error( $error );
				$state['last_at'] = time();
				update_option( $option, $state, false );
				return;
			}
			$list = $page->data ?? null;
			$count = $page->totalCount ?? null;
			if ( ! is_array( $list ) || count( $list ) > 10 || ! is_int( $count ) || $count < 0 ) {
				$state['last_error'] = 'reconciliation_pagination';
				$state['last_at'] = time();
				update_option( $option, $state, false );
				return;
			}
			foreach ( $list as $order ) {
				$created = is_object( $order ) && is_string( $order->createdAt ?? null ) ? strtotime( $order->createdAt ) : false;
				$retry = is_object( $order ) && GHL_API::cancelled_unpaid( $order );
				if ( false === $created || $created < max( $start, $state['watermark'] - 86400 ) || $created > $state['upper']
					|| ( ! $retry && ( 'completed' !== strtolower( (string) ( $order->status ?? '' ) )
						|| 'paid' !== strtolower( (string) ( $order->paymentStatus ?? '' ) ) ) )
					|| ! self::id( $order->_id ?? null ) || ! self::id( $order->contactId ?? null ) ) {
					continue;
				}
				try {
					$transactions = self::transaction_candidates( $order->_id, Config::ids()['location_id'] );
					if ( $retry && ! $transactions ) {
						continue; // Genuinely cancelled: nothing was paid.
					}
					if ( 1 !== count( $transactions ) ) {
						$state['reviews'][ $order->_id ] = 'ambiguous_transaction';
						continue;
					}
					self::enqueue_ids( array(
						'location_id' => Config::ids()['location_id'], 'order_id' => $order->_id,
						'contact_id' => $order->contactId, 'transaction_id' => $transactions[0],
					), 'reconciliation' );
				} catch ( \Throwable $error ) {
					$state['reviews'][ $order->_id ] = self::safe_error( $error );
					continue;
				}
			}
			$state['offset'] += count( $list );
			if ( $state['offset'] >= $count ) {
				$state['watermark'] = $state['upper'];
				$state['upper'] = 0;
				$state['offset'] = 0;
				break;
			}
			if ( ! $list ) {
				$state['last_error'] = 'reconciliation_pagination';
				$state['last_at'] = time();
				update_option( $option, $state, false );
				return;
			}
		}
		$state['reviews'] = array_slice( (array) ( $state['reviews'] ?? array() ), -50, null, true );
		$state['last_at'] = time();
		$state['last_error'] = null;
		update_option( $option, $state, false );
	}

	private static function safe_error( \Throwable $error ): string {
		return preg_match( '/^[a-z0-9_]{3,48}$/D', $error->getMessage() ) ? $error->getMessage() : 'reconciliation_error';
	}

	public static function reconciliation_diagnostics(): array {
		if ( ! Config::active() || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$option = 'oac_enrolment_reconcile_' . hash( 'sha256', serialize( Config::ids() ) );
		$state = get_option( $option, array() );
		return array(
			'enabled' => Config::enrolment_processing(),
			'watermark' => $state['watermark'] ?? null,
			'last_at' => $state['last_at'] ?? null,
			'last_error' => $state['last_error'] ?? null,
			'manual_review_orders' => (array) ( $state['reviews'] ?? array() ),
		);
	}

	private static function transaction_candidates( string $order, string $location ): array {
		$ids = array();
		$total = null;
		$seen = array();
		for ( $offset = 0; $offset < 1000; $offset += 10 ) {
			$query = http_build_query( array(
				'altId' => $location, 'altType' => 'location', 'paymentMode' => 'live', 'entityId' => $order, 'limit' => 10, 'offset' => $offset,
			), '', '&', PHP_QUERY_RFC3986 );
			$page = self::api( '/payments/transactions?' . $query, 'v3' );
			$list = $page->data ?? $page->transactions ?? null;
			$count = $page->totalCount ?? $page->total ?? null;
			if ( ! is_array( $list ) || count( $list ) > 10 || ! is_int( $count )
				|| ( null !== $total && $total !== $count ) || ( ! $list && $offset < $count ) ) {
				throw new \RuntimeException( 'transaction_pagination' );
			}
			$total = $count;
			foreach ( $list as $transaction ) {
				if ( ! is_object( $transaction ) || ! self::id( $transaction->_id ?? null ) || isset( $seen[ $transaction->_id ] ) ) {
					throw new \RuntimeException( 'transaction_pagination' );
				}
				$seen[ $transaction->_id ] = true;
				if ( 'succeeded' === strtolower( (string) ( $transaction->status ?? '' ) )
					&& 'order' === strtolower( (string) ( $transaction->entityType ?? '' ) )
					&& $order === ( $transaction->entityId ?? null ) ) {
					$ids[] = $transaction->_id;
				}
			}
			if ( count( $seen ) >= $total ) {
				break;
			}
		}
		if ( null === $total || count( $seen ) !== $total ) {
			throw new \RuntimeException( 'transaction_pagination' );
		}
		return array_values( array_unique( $ids ) );
	}
}
