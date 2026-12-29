<?php
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'OAC_GHL_TOKEN', 'engine_fixture_token_only' );
define( 'WP_CLI', true );
define( 'OAC_COMMERCE_ENROLMENT_ENABLED', true );
define( 'OAC_COMMERCE_ENROLMENT_START_AT', '2026-12-17T00:00:00+00:00' );
define( 'OAC_COMMERCE_INTERNAL_NOTIFICATION_WORKFLOW_ID', '33333333-4444-4555-8666-777777777777' );

class Catalogue {
	public static function syncing() { return false; }
	// Same rule as the plugin; tests/taxes.php covers the real implementation.
	public static function charge_matches( array $amounts, int $charged ): bool {
		$max_tax = 0;
		foreach ( $amounts as $amount ) {
			$max_tax += intdiv( $amount, 100 ) * 18 + intdiv( ( $amount % 100 ) * 18 + 50, 100 ) + 1;
		}
		return $amounts && $charged >= array_sum( $amounts ) && $charged <= array_sum( $amounts ) + $max_tax;
	}
}
class Database {
	public $options = 'engine_fixture_options';
	public $busy = false;
	public function prepare( $query, $name = null, $wait = null ) {
		$args = array_slice( func_get_args(), 1 );
		foreach ( $args as $argument ) {
			$replacement = is_int( $argument ) ? (string) $argument : "'" . str_replace( "'", "''", (string) $argument ) . "'";
			$query = preg_replace( '/%[sd]/', $replacement, $query, 1 );
		}
		return $query;
	}
	public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }
	public function get_col( $query ) {
		if ( ! preg_match( "/option_name > '([^']*)'/", $query, $match ) ) return null;
		$keys = array();
		foreach ( array_keys( $GLOBALS['options'] ) as $key ) {
			if ( preg_match( '/^oac_enrolment_job_[a-f0-9]{64}$/D', $key ) && $key > $match[1] ) $keys[] = $key;
		}
		sort( $keys, SORT_STRING );
		return array_slice( $keys, 0, 100 );
	}
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) return 1;
		return $this->busy ? 0 : 1;
	}
}
class Fixture {
	public static $order;
	public static $transaction;
	public static $contact;
	public static $enrolments = array();
	public static $records = array();
	public static $relations = array();
	public static $writes = array();
	public static $fail = array();
	public static $orders = array();
	public static $notifications = 0;
	public static $other_attempts = array();

	public static function reset( array $items = array() ): void {
		$amount = array_sum( array_column( $items, 'amount_minor' ) );
		$order_items = array();
		foreach ( $items as $item ) {
			$order_items[] = (object) array(
				'product' => (object) array( '_id' => $item['product'] ),
				'price' => (object) array( '_id' => $item['price'], 'amount' => $item['amount_minor'] / 100 ),
				'qty' => 1, 'lineItemId' => $item['line'],
			);
		}
		self::$order = (object) array(
			'_id' => 'order123',
			'altId' => 'x31fkxV6KjWe48HYdq6S', 'altType' => 'location',
			'contactId' => 'contact123', 'status' => 'completed', 'paymentStatus' => 'paid',
			'currency' => 'INR', 'amount' => $amount / 100, 'items' => $order_items,
			'createdAt' => '2026-12-17T06:00:00+00:00', 'liveMode' => true,
		);
		self::$transaction = (object) array(
			'_id' => 'trans123', 'status' => 'succeeded', 'entityType' => 'order',
			'entityId' => 'order123', 'currency' => 'INR', 'amount' => $amount / 100,
			'amountRefunded' => 0, 'liveMode' => true,
			'paymentProviderType' => 'custom-provider',
			'customProvider' => (object) array( 'name' => 'Razorpay' ),
			'paymentProviderConnectedAccount' => 'rzp_live_fixture',
		);
		self::$contact = (object) array(
			'id' => 'contact123', 'locationId' => 'x31fkxV6KjWe48HYdq6S',
			'type' => 'lead', 'tags' => array( 'unrelated-tag' ),
		);
		self::$enrolments = array();
		self::$records = array();
		self::$relations = array();
		self::$writes = array();
		self::$fail = array();
		self::$orders = array();
		self::$notifications = 0;
		self::$other_attempts = array();
	}

	public static function transport( string $url, array $args ) {
		$path = parse_url( $url, PHP_URL_PATH );
		$query = array();
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$version = $args['headers']['Version'] ?? '';
		if ( 0 !== strpos( $url, 'https://services.leadconnectorhq.com/' )
			|| 'Bearer engine_fixture_token_only' !== ( $args['headers']['Authorization'] ?? '' )
			|| 0 !== $args['redirection'] || true !== $args['sslverify'] ) {
			throw new \RuntimeException( 'Unsafe API transport' );
		}
		if ( 'GET' === ( $args['method'] ?? 'GET' ) ) {
			if ( preg_match( '~^/payments/orders/[^/]+$~', $path ) ) {
				if ( ! empty( self::$fail['order_timeout'] ) ) {
					self::$fail['order_timeout'] = false;
					return new \Exception( 'timeout' );
				}
				if ( '2021-07-28' !== $version || 'location' !== ( $query['altType'] ?? '' ) ) return self::response( 400, array() );
				return self::response( 200, array( 'order' => self::$order ) );
			}
			if ( '/payments/transactions' === $path ) {
				if ( 'v3' !== $version || self::$transaction->entityId !== ( $query['entityId'] ?? '' ) ) return self::response( 400, array() );
				return self::response( 200, array(
					'data' => array_merge( array( self::$transaction ), self::$other_attempts ), 'totalCount' => 1 + count( self::$other_attempts ),
				) );
			}
			if ( '/payments/orders' === $path ) {
				if ( ! empty( self::$fail['orders_timeout'] ) ) {
					self::$fail['orders_timeout'] = false;
					return new \Exception( 'timeout' );
				}
				if ( '2021-07-28' !== $version ) return self::response( 400, array() );
				return self::response( 200, array( 'data' => self::$orders, 'totalCount' => count( self::$orders ) ) );
			}
			if ( '/contacts/contact123' === $path ) {
				if ( isset( self::$fail['contact_response'] ) ) {
					$error = self::$fail['contact_response'];
					return self::response( $error['status'], $error['body'] );
				}
				return self::response( 200, array( 'contact' => self::$contact ) );
			}
			if ( '/associations/relations/contact123' === $path ) {
				return self::response( 200, array( 'relations' => self::$relations, 'total' => count( self::$relations ) ) );
			}
			if ( preg_match( '~^/objects/custom_objects\.course_enrolments/records/([^/]+)$~', $path, $match ) ) {
				foreach ( self::$records as $record ) {
					if ( $record->id === rawurldecode( $match[1] ) ) return self::response( 200, array( 'record' => $record ) );
				}
				return self::response( 404, array() );
			}
			if ( preg_match( '~^/courses/products/([^/]+)/enrollments$~', $path, $match ) ) {
				$list = array_values( array_filter( self::$enrolments, static function ( $entry ) use ( $match ) {
					return $match[1] === $entry->productId;
				} ) );
				return self::response( 200, array( 'enrollments' => $list, 'nextCursor' => null ) );
			}
		}
		$method = $args['method'] ?? '';
		$body = json_decode( $args['body'] ?? '{}', true );
		if ( 'POST' === $method && false !== strpos( $path, '/courses/enrollments' ) ) {
			self::$writes[] = array( 'grant', $body );
			if ( ! empty( self::$fail['grant_timeout_after_write'] ) ) {
				self::$fail['grant_timeout_after_write'] = false;
				self::$enrolments[] = (object) array( 'productId' => self::product_for_offer( $body['offerId'] ), 'contactId' => 'contact123' );
				return new \Exception( 'timeout' );
			}
			self::$enrolments[] = (object) array( 'productId' => Fixture::product_for_offer( $body['offerId'] ), 'contactId' => $body['contactId'] );
			return self::response( 200, array( 'success' => true, 'alreadyEnrolled' => false ) );
		}
		if ( 'POST' === $method && false !== strpos( $path, '/objects/custom_objects.course_enrolments/records' ) ) {
			self::$writes[] = array( 'record', $body );
			if ( ! empty( self::$fail['record'] ) ) {
				--self::$fail['record'];
				return self::response( 503, array() );
			}
			$record = (object) array(
				'id' => 'record' . ( count( self::$records ) + 1 ),
				'locationId' => $body['locationId'], 'properties' => (object) $body['properties'],
			);
			self::$records[] = $record;
			return self::response( 201, array( 'record' => $record ) );
		}
		if ( 'POST' === $method && '/associations/relations' === $path ) {
			self::$writes[] = array( 'association', $body );
			self::$relations[] = (object) array(
				'associationId' => $body['associationId'], 'firstRecordId' => $body['firstRecordId'],
				'secondRecordId' => $body['secondRecordId'], 'locationId' => $body['locationId'],
			);
			return self::response( 201, array( 'success' => true ) );
		}
		if ( 'PUT' === $method && '/contacts/contact123' === $path ) {
			if ( '2021-07-28' !== $version || array( 'type' ) !== array_keys( $body ) || 'customer' !== ( $body['type'] ?? null ) ) {
				return self::response( 400, array() );
			}
			self::$writes[] = array( 'contact_type', $body );
			if ( isset( self::$fail['contact_type_status'] ) ) {
				$status = self::$fail['contact_type_status'];
				unset( self::$fail['contact_type_status'] );
				return self::response( $status, array() );
			}
			self::$contact->type = $body['type'];
			if ( ! empty( self::$fail['contact_type_timeout_after_write'] ) ) {
				self::$fail['contact_type_timeout_after_write'] = false;
				return new \Exception( 'timeout after contact type update' );
			}
			return self::response( 200, array( 'success' => true ) );
		}
		if ( 'POST' === $method && '/contacts/contact123/tags' === $path ) {
			if ( '2021-07-28' !== $version || array( 'tags' ) !== array_keys( $body ) || ! is_array( $body['tags'] ) ) {
				return self::response( 400, array() );
			}
			self::$writes[] = array( 'contact_tags', $body );
			self::$contact->tags = array_values( array_unique( array_merge( self::$contact->tags, $body['tags'] ) ) );
			if ( ! empty( self::$fail['contact_tags_timeout_after_write'] ) ) {
				self::$fail['contact_tags_timeout_after_write'] = false;
				return new \Exception( 'timeout after contact tags update' );
			}
			return self::response( 200, array( 'success' => true ) );
		}
		if ( 'POST' === $method && preg_match( '~^/contacts/contact123/workflow/[^/]+$~', $path ) ) {
			++self::$notifications;
			self::$writes[] = array( 'notification', $body );
			if ( ! empty( self::$fail['notification_timeout'] ) ) {
				self::$fail['notification_timeout'] = false;
				return new \Exception( 'timeout after workflow trigger' );
			}
			return self::response( 200, array( 'success' => true ) );
		}
		throw new \RuntimeException( 'Unexpected fixture API request: ' . $method . ' ' . $path );
	}

	private static function response( int $status, array $data ) { return array( $status, json_encode( $data, JSON_PRESERVE_ZERO_FRACTION ) ); }
	private static function product_for_offer( string $offer ): string {
		foreach ( Mappings::all() as $row ) if ( $row['offer'] === $offer ) return $row['lms'];
		return 'unknown';
	}
}

foreach ( array( 'config', 'enrolment', 'ghl-api', 'mappings', 'enrolment-processor' ) as $module ) {
	require __DIR__ . '/../includes/class-' . $module . '.php';
}

$wpdb = new Database();
$options = array(
	'home' => 'https://onlineastrologyclasses.com',
	'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
);
$row_a = array(
	'key' => 'course_a', 'name' => 'Course A', 'product' => str_repeat( 'a', 24 ), 'price' => str_repeat( 'b', 24 ),
	'lms' => '11111111-2222-4333-8444-555555555555', 'offer' => '11111111-2222-4333-8444-666666666666',
	'duration' => '180', 'tag' => 'oac-course-a', 'enum' => 'course_a', 'post' => '', 'enabled' => true,
);
$row_b = array(
	'key' => 'course_b', 'name' => 'Course B', 'product' => str_repeat( 'c', 24 ), 'price' => str_repeat( 'd', 24 ),
	'lms' => '22222222-3333-4444-8555-666666666666', 'offer' => '22222222-3333-4444-8555-777777777777',
	'duration' => '90', 'tag' => '', 'enum' => 'course_b', 'post' => '', 'enabled' => true,
);
$options[ Mappings::option() ] = array( 'course_a' => $row_a, 'course_b' => $row_b );
$GLOBALS['checks'] = 0;
$environment = 'production';
$ssl = true;
$_SERVER = array( 'HTTP_HOST' => 'onlineastrologyclasses.com' );
function check( bool $condition, string $label ): void {
	if ( ! $condition ) throw new \RuntimeException( $label );
	++$GLOBALS['checks'];
}
function wp_get_environment_type() { return $GLOBALS['environment']; }
function is_ssl() { return $GLOBALS['ssl']; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = false ) {
	if ( ( $GLOBALS['options'][ $key ] ?? null ) === $value ) return false;
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function add_option( $key, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $key, $GLOBALS['options'] ) ) return false;
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function wp_cache_delete( $key, $group = '' ) {}
function current_user_can( $cap ) { return 'manage_options' === $cap && ( $GLOBALS['admin_enabled'] ?? true ); }
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
function getenv( $name ) { return false; }
function get_post_type( $id ) { return ''; }
function get_post_status( $id ) { return ''; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( (array) ( $GLOBALS['scheduled'] ?? array() ) as $event ) {
		if ( $hook === $event['hook'] && $args === $event['args'] ) return $event['time'];
	}
	return false;
}
function wp_schedule_event( $time, $period, $hook ) {
	if ( false !== wp_next_scheduled( $hook ) ) return false;
	$GLOBALS['scheduled'][] = array( 'time' => $time, 'hook' => $hook, 'args' => array(), 'period' => $period );
	return true;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$scheduled = (array) ( $GLOBALS['scheduled'] ?? array() );
	$GLOBALS['scheduled'] = array_values( array_filter( $scheduled, static function ( $event ) use ( $hook, $args ) {
		return $hook !== $event['hook'] || $args !== $event['args'];
	} ) );
	return count( $scheduled ) - count( $GLOBALS['scheduled'] );
}
function wp_schedule_single_event( $time, $hook, $args = array() ) {
	if ( false !== wp_next_scheduled( $hook, $args ) ) return true;
	$GLOBALS['scheduled'][] = array( 'time' => $time, 'hook' => $hook, 'args' => $args );
	return true;
}
function wp_safe_remote_get( $url, $args ) { return Fixture::transport( $url, $args ); }
function wp_safe_remote_request( $url, $args ) { return Fixture::transport( $url, $args ); }
function is_wp_error( $value ) { return $value instanceof \Exception; }
function wp_remote_retrieve_response_code( $response ) { return $response[0]; }
function wp_remote_retrieve_body( $response ) { return $response[1]; }
function process_key(): string {
	foreach ( array_keys( $GLOBALS['options'] ) as $key ) if ( preg_match( '/^oac_enrolment_job_[a-f0-9]{64}$/D', $key ) ) return $key;
	throw new \RuntimeException( 'Missing persistent job' );
}
function job(): array { return get_option( process_key() ); }
function process_due( string $key ): void {
	$job = get_option( $key, array() );
	if ( 'retry_wait' === ( $job['status'] ?? '' ) ) {
		$job['next_retry_at'] = time() - 1;
		update_option( $key, $job, false );
	}
	wp_clear_scheduled_hook( 'oac_process_payment_order', array( $key ) );
	Enrolment_Processor::process( $key );
}
function payload( string $order = 'order123', string $transaction = 'trans123', string $contact = 'contact123' ): object {
	return json_decode( json_encode( array(
		'location' => array( 'id' => Config::ids()['location_id'] ), 'contact_id' => $contact,
		'payment' => array(
			'customer' => array( 'id' => $contact ), 'order_id' => $order,
			'transaction_id' => $transaction, 'payment_status' => 'succeeded',
		),
		'customData' => array(
			'event_type' => 'Payment Received', 'transaction_id' => $transaction,
			'customer_id' => $contact, 'payment_amount' => '12999.00',
			'currency' => 'INR', 'payment_source' => 'website', 'payment_gateway' => 'Razorpay',
		),
	) ) );
}

Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line001', 'amount_minor' => 1299900 ) ) );
check( ! property_exists( Fixture::$order, 'locationId' ), 'authoritative order fixture omits top-level locationId' );
check( ! property_exists( Fixture::$order, 'markAsTest' ) && ! property_exists( Fixture::$transaction, 'markAsTest' ),
	'live mode does not require markAsTest' );
check( Config::enrolment_processing(), 'explicit enrolment gate opens' );
$saved_server = $_SERVER;
$ssl = false;
$_SERVER = array();
check( Config::enrolment_processing(), 'trusted WP-CLI does not require HTTP host or SSL state' );
$environment = 'development';
check( ! Config::enrolment_processing(), 'WP-CLI rejects a development environment' );
$environment = 'production';
foreach ( array( 'home', 'siteurl' ) as $url_key ) {
	$saved_url = $options[ $url_key ];
	$options[ $url_key ] = 'https://onlineastrologyclasses.com.evil.example';
	check( ! Config::enrolment_processing(), 'WP-CLI rejects an unsafe ' . $url_key . ' URL' );
	$options[ $url_key ] = $saved_url;
}
$_SERVER = $saved_server;
$ssl = true;
check( Enrolment_Processor::enqueue_webhook( payload() ), 'enqueue authenticated-contract fixture' );
$key = process_key();
$GLOBALS['wpdb']->busy = true;
Enrolment_Processor::process( $key );
check( 'queued' === job()['status'], 'concurrent worker rescheduled without processing' );
$GLOBALS['wpdb']->busy = false;
Enrolment_Processor::process( $key );
check( 'completed' === job()['status'] && 1 === count( array_filter( Fixture::$writes, static function ( $write ) { return 'grant' === $write[0]; } ) ), 'single-course processing completes with one LMS grant' );
check( in_array( 'unrelated-tag', Fixture::$contact->tags, true ), 'preserve unrelated CRM tags' );
check( 'customer' === Fixture::$contact->type && in_array( 'oac-course-a', Fixture::$contact->tags, true ), 'set customer type and mapped course tag' );
check( '2027-06-15' === Fixture::$records[0]->properties->access_expiration_date, 'expiry uses mapped 180 days in local timezone' );
check( 1 === Fixture::$notifications && 'sent' === job()['notification'], 'shared internal notification workflow sent once' );
$writes = count( Fixture::$writes );
check( Enrolment_Processor::enqueue_webhook( payload() ), 'duplicate delivery accepted idempotently' );
Enrolment_Processor::process( $key );
check( $writes === count( Fixture::$writes ), 'duplicate delivery creates no repeated writes' );
check( 1 === Fixture::$notifications, 'duplicate delivery does not repeat internal notification' );
$repair_job = job();
$repair_job['status'] = 'completed';
$repair_tag = 'oac-course-a';
Fixture::$contact->tags = array_values( array_diff( Fixture::$contact->tags, array( $repair_tag ) ) );
$before_repair = count( Fixture::$writes );
$before_grants = count( Fixture::$enrolments );
$before_records = count( Fixture::$records );
$before_notifications = Fixture::$notifications;
$repair_job['status'] = 'quarantined';
update_option( process_key(), $repair_job, false );
check( ! Enrolment_Processor::repair_tags( $repair_job['id'], 17 ), 'tag repair is limited to completed orders' );
$repair_job['status'] = 'completed';
update_option( process_key(), $repair_job, false );
$GLOBALS['admin_enabled'] = false;
check( ! Enrolment_Processor::repair_tags( $repair_job['id'], 17 ), 'tag repair requires administrator capability' );
$GLOBALS['admin_enabled'] = true;
$GLOBALS['wpdb']->busy = true;
check( ! Enrolment_Processor::repair_tags( $repair_job['id'], 17 ), 'tag repair respects the order lock' );
$GLOBALS['wpdb']->busy = false;
check( Enrolment_Processor::repair_tags( $repair_job['id'], 17 ), 'administrator repairs missing tags on a completed order' );
$after_repair = job();
$repair_writes = array_slice( Fixture::$writes, $before_repair );
check( 1 === count( $repair_writes ) && 'contact_tags' === $repair_writes[0][0]
	&& array( 'tags' => array( $repair_tag ) ) === $repair_writes[0][1], 'tag repair adds only missing tags through the additive endpoint' );
check( 'completed' === $after_repair['status'] && 'complete' === $after_repair['items'][0]['tags']
	&& 'complete' === $after_repair['items'][0]['grant'] && 'complete' === $after_repair['items'][0]['record']
	&& 'complete' === $after_repair['items'][0]['association'], 'tag repair verifies tags without changing completed fulfilment checkpoints' );
check( $before_grants === count( Fixture::$enrolments ) && $before_records === count( Fixture::$records )
	&& $before_notifications === Fixture::$notifications
	&& 17 === $after_repair['manual_tag_repairs'][0]['user_id']
	&& 'completed' === $after_repair['manual_tag_repairs'][0]['status'], 'tag repair audit records actor without grants, records or notifications' );
$before_repeat_repair = count( Fixture::$writes );
check( Enrolment_Processor::repair_tags( $repair_job['id'], 17 )
	&& $before_repeat_repair === count( Fixture::$writes )
	&& 'no_missing_tags' === job()['manual_tag_repairs'][1]['status'], 'repeated tag repair verifies existing tags without duplicate writes' );
Fixture::$contact->tags = array_values( array_diff( Fixture::$contact->tags, array( $repair_tag ) ) );
Fixture::$fail['contact_tags_timeout_after_write'] = true;
check( ! Enrolment_Processor::repair_tags( $repair_job['id'], 17 )
	&& 'tag_repair_tags_transport' === job()['manual_tag_repairs'][2]['error']
	&& 'updating' === job()['items'][0]['tags'], 'tag repair records timeout after additive write for safe recovery' );
$before_timeout_recovery = count( Fixture::$writes );
check( Enrolment_Processor::repair_tags( $repair_job['id'], 17 )
	&& $before_timeout_recovery === count( Fixture::$writes )
	&& 'complete' === job()['items'][0]['tags'], 'tag repair recovers a timeout by verifying existing tags' );
$completed_job = job();
$completed_checkpoints = $completed_job['items'];
$completed_attempts = $completed_job['attempts'];
$completed_job['status'] = 'quarantined';
$completed_job['error'] = 'duplicate_purchase';
update_option( process_key(), $completed_job, false );
check( Enrolment_Processor::reprocess( $completed_job['id'], 17 ), 'administrator can reprocess a quarantined job' );
$queued_job = job();
check( 'queued' === $queued_job['status'] && $completed_job['id'] === $queued_job['id']
	&& $completed_attempts === $queued_job['attempts']
	&& $completed_checkpoints === $queued_job['items'], 'reprocess preserves attempts and completed checkpoints' );
check( 1 === count( $queued_job['manual_reprocessing'] ) && 17 === $queued_job['manual_reprocessing'][0]['user_id']
	&& 'duplicate_purchase' === $queued_job['manual_reprocessing'][0]['previous_error'], 'manual reprocessing is audited' );
$writes = count( Fixture::$writes );
Enrolment_Processor::process( process_key() );
check( 'completed' === job()['status'] && $writes === count( Fixture::$writes ), 'reprocess repeats validations without duplicate writes' );
// Deleting from Diagnostics hides the job but keeps it as the guard against processing the order again.
$hide_job = job();
$listed = static fn( $id ) => (bool) array_filter( Enrolment_Processor::diagnostics(), static fn( $entry ) => $id === $entry['id'] );
check( $listed( $hide_job['id'] ), 'a completed job is listed before it is deleted' );
$GLOBALS['admin_enabled'] = false;
check( ! Enrolment_Processor::hide( $hide_job['id'], 17 ) && empty( job()['hidden'] ), 'only administrators can delete a job' );
$GLOBALS['admin_enabled'] = true;
$running = $hide_job;
$running['status'] = 'queued';
update_option( process_key(), $running, false );
check( ! Enrolment_Processor::hide( $hide_job['id'], 17 ), 'a job still processing cannot be deleted' );
update_option( process_key(), $hide_job, false );
check( ! Enrolment_Processor::hide( 'not-a-job-id', 17 ), 'an invalid ID is refused' );
check( Enrolment_Processor::hide( $hide_job['id'], 17 ), 'a completed job can be deleted' );
check( 'completed' === job()['status'] && $hide_job['id'] === job()['id'] && 17 === job()['hidden']['user_id']
	&& $hide_job['items'] === job()['items'], 'the job is kept unchanged, with who deleted it' );
check( ! $listed( $hide_job['id'] ), 'a deleted job is not listed' );
unset( $GLOBALS['options'][ process_key() ]['hidden'] );
$quarantined_job = job();
$quarantined_job['status'] = 'quarantined';
update_option( process_key(), $quarantined_job, false );
$GLOBALS['wpdb']->busy = true;
check( ! Enrolment_Processor::reprocess( $quarantined_job['id'], 17 ), 'reprocess refuses a concurrent order lock' );
$GLOBALS['wpdb']->busy = false;
$environment = 'development';
check( ! Enrolment_Processor::reprocess( $quarantined_job['id'], 17 ), 'development environment blocks manual reprocessing' );
$environment = 'production';

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_contact_timeout', 'amount_minor' => 1299900 ) ) );
Fixture::$fail['contact_type_timeout_after_write'] = true;
Fixture::$fail['contact_tags_timeout_after_write'] = true;
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
check( 'retry_wait' === job()['status'] && 'contact_type_transport' === job()['error']
	&& 'updating' === job()['items'][0]['contact_type'], 'type timeout records uncertain checkpoint without losing prior grants' );
process_due( $key );
check( 'retry_wait' === job()['status'] && 'contact_tags_transport' === job()['error']
	&& 'complete' === job()['items'][0]['contact_type'] && 'updating' === job()['items'][0]['contact_tags'],
	'tag timeout recovers after independently completed type update' );
check( 'customer' === Fixture::$contact->type && in_array( 'unrelated-tag', Fixture::$contact->tags, true )
	&& in_array( 'oac-course-a', Fixture::$contact->tags, true ), 'additive tag endpoint retains unrelated tags' );
$type_writes = array_values( array_filter( Fixture::$writes, static function ( $write ) { return 'contact_type' === $write[0]; } ) );
$tag_writes = array_values( array_filter( Fixture::$writes, static function ( $write ) { return 'contact_tags' === $write[0]; } ) );
check( 1 === count( $type_writes ) && array( 'type' => 'customer' ) === $type_writes[0][1]
	&& 1 === count( $tag_writes ) && array( 'tags' => array( 'oac-student', 'oac-customer', 'oac-course-a' ) ) === $tag_writes[0][1],
	'contact updates use separate verified API contracts' );
process_due( $key );
check( 'completed' === job()['status'], 'contact update retries finish after idempotent verification' );
$writes = count( Fixture::$writes );
Enrolment_Processor::process( $key );
check( $writes === count( Fixture::$writes ), 'repeated completed processing skips contact updates and notifications' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_contact_satisfied', 'amount_minor' => 1299900 ) ) );
Fixture::$contact->type = 'customer';
Fixture::$contact->tags = array( 'unrelated-tag', 'oac-student', 'oac-customer', 'oac-course-a' );
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
$contact_writes = array_filter( Fixture::$writes, static function ( $write ) {
	return in_array( $write[0], array( 'contact_type', 'contact_tags' ), true );
} );
check( 'completed' === job()['status'] && empty( $contact_writes ), 'satisfied contact type and tags skip both update operations' );
check( in_array( 'unrelated-tag', Fixture::$contact->tags, true ), 'pre-existing unrelated tags remain unchanged' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_contact_http', 'amount_minor' => 1299900 ) ) );
Fixture::$fail['contact_type_status'] = 422;
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
check( 'retry_wait' === job()['status'] && 'contact_type_http_422' === job()['error'],
	'contact operation errors retain their operation and HTTP status' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_contact_deleted', 'amount_minor' => 1299900 ) ) );
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
$preserved_job = job();
$preserved_records = Fixture::$records;
$preserved_writes = Fixture::$writes;
$grant_count = count( Fixture::$enrolments );
$preserved_job['status'] = 'queued';
update_option( $key, $preserved_job, false );
wp_clear_scheduled_hook( 'oac_process_payment_order', array( $key ) );
Fixture::$fail['contact_response'] = array( 'status' => 400, 'body' => array( 'message' => 'Contact not found' ) );
Enrolment_Processor::process( $key );
$missing_contact_job = job();
$contact_diagnostics = array_values( array_filter( Enrolment_Processor::diagnostics(), static function ( $entry ) use ( $missing_contact_job ) {
	return $entry['id'] === $missing_contact_job['id'];
} ) );
check( 'manual_review' === $missing_contact_job['status'] && 'contact_not_found' === $missing_contact_job['error']
	&& $preserved_job['items'] === $missing_contact_job['items']
	&& $preserved_records === Fixture::$records && $preserved_writes === Fixture::$writes
	&& $grant_count === count( Fixture::$enrolments )
	&& false === wp_next_scheduled( 'oac_process_payment_order', array( $key ) ),
	'explicit contact-not-found HTTP 400 stops retries and preserves checkpoints and payment records' );
check( 1 === count( $contact_diagnostics ) && true === $contact_diagnostics[0]['reprocessable'],
	'contact-not-found manual review remains administrator-reprocessable' );
unset( Fixture::$fail['contact_response'] );
check( Enrolment_Processor::reprocess( $missing_contact_job['id'], 17 ), 'admin can reprocess missing contact after resolution' );
$reprocessed_missing_contact = job();
check( 'queued' === $reprocessed_missing_contact['status']
	&& $preserved_job['items'] === $reprocessed_missing_contact['items']
	&& 'manual_review' === $reprocessed_missing_contact['manual_reprocessing'][0]['previous_status'],
	'manual contact reprocessing preserves completed steps and records its audit' );
wp_clear_scheduled_hook( 'oac_process_payment_order', array( $key ) );
Enrolment_Processor::process( $key );
check( 'completed' === job()['status'] && $grant_count === count( Fixture::$enrolments )
	&& $preserved_records === Fixture::$records && $preserved_writes === Fixture::$writes,
	'reprocessing resolved contact does not recreate contact or duplicate payment fulfilment' );

foreach ( array(
	array( 404, 'Contact not found', 'manual_review', 'contact_not_found' ),
	array( 400, 'Invalid request', 'retry_wait', 'contact_read_http_400' ),
	array( 404, 'Not found', 'retry_wait', 'contact_read_http_404' ),
) as $contact_error_case ) {
	$GLOBALS['options'] = array(
		'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
		Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
		Mappings::option() => array( 'course_a' => $row_a ),
	);
	Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_contact_error_' . $contact_error_case[0], 'amount_minor' => 1299900 ) ) );
	Fixture::$fail['contact_response'] = array(
		'status' => $contact_error_case[0], 'body' => array( 'message' => $contact_error_case[1] ),
	);
	Enrolment_Processor::enqueue_webhook( payload() );
	$key = process_key();
	Enrolment_Processor::process( $key );
	check( $contact_error_case[2] === job()['status'] && $contact_error_case[3] === job()['error'],
		'contact error classification requires exact message and an allowed HTTP status' );
}

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a, 'course_b' => $row_b ),
);
Fixture::reset( array(
	array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line002', 'amount_minor' => 1299900 ),
	array( 'product' => $row_b['product'], 'price' => $row_b['price'], 'line' => 'line003', 'amount_minor' => 1299900 ),
) );
Fixture::$transaction->customProvider->name = 'rAzOrPaY';
$multi = payload();
$multi->customData->payment_amount = '25998.00';
Enrolment_Processor::enqueue_webhook( $multi );
$key = process_key();
Enrolment_Processor::process( $key );
check( 'completed' === job()['status'] && 2 === count( Fixture::$records ), 'multi-course order processed independently' );
check( in_array( 'oac-enrolled-course_b', Fixture::$contact->tags, true ), 'empty course tag override derives from the stable mapping key' );
check( 2 === count( array_filter( Fixture::$writes, static function ( $write ) { return 'grant' === $write[0]; } ) ), 'grant one offer per mapped line item' );
check( '2027-03-17' === Fixture::$records[1]->properties->access_expiration_date, 'per-course offer duration applied' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line004', 'amount_minor' => 1299900 ) ) );
Fixture::$fail['record'] = 1;
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
check( 'retry_wait' === job()['status'] && 'complete' === job()['items'][0]['grant'], 'partial failure checkpoints successful grant' );
process_due( $key );
check( 'completed' === job()['status'] && 1 === count( array_filter( Fixture::$writes, static function ( $write ) { return 'grant' === $write[0]; } ) ), 'retry resumes without duplicate grant' );

Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_retry', 'amount_minor' => 1299900 ) ) );
$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::$fail['order_timeout'] = true;
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
check( 'retry_wait' === job()['status'] && 0 === count( Fixture::$writes )
	&& job()['next_retry_at'] > time(), 'authoritative API timeout records its scheduled retry time' );
$retry_job = job();
$visible_jobs = Enrolment_Processor::diagnostics();
$visible_retry = array_values( array_filter( $visible_jobs, static function ( $entry ) use ( $retry_job ) {
	return $entry['id'] === $retry_job['id'];
} ) );
check( 1 === count( $visible_retry ) && true === $visible_retry[0]['retry_nowable']
	&& $retry_job['next_retry_at'] === $visible_retry[0]['next_retry_at'], 'diagnostics expose retry-wait state and due time' );
$retry_attempts = $retry_job['attempts'];
$retry_checkpoints = $retry_job['items'];
check( Enrolment_Processor::reprocess( $retry_job['id'], 17 ), 'administrator can override retry wait' );
$retry_queued = job();
check( 'queued' === $retry_queued['status'] && null === $retry_queued['next_retry_at']
	&& $retry_attempts === $retry_queued['attempts'] && $retry_checkpoints === $retry_queued['items'],
	'immediate retry preserves attempts and checkpoints' );
check( 'retry_now' === $retry_queued['manual_reprocessing'][0]['action']
	&& 'retry_wait' === $retry_queued['manual_reprocessing'][0]['previous_status'], 'manual retry action is audited' );
$matching_events = array_values( array_filter( $GLOBALS['scheduled'], static function ( $event ) use ( $key ) {
	return 'oac_process_payment_order' === $event['hook'] && array( $key ) === $event['args'];
} ) );
check( 1 === count( $matching_events ) && $matching_events[0]['time'] <= time() + 1,
	'immediate retry replaces delayed/duplicate events with one due event' );
check( ! Enrolment_Processor::reprocess( $retry_job['id'], 17 ) && 1 === count( array_filter(
	$GLOBALS['scheduled'], static function ( $event ) use ( $key ) {
		return 'oac_process_payment_order' === $event['hook'] && array( $key ) === $event['args'];
	}
) ), 'repeated submission cannot schedule duplicate processing' );
Enrolment_Processor::process( $key );
check( 'completed' === job()['status'], 'transient authoritative API timeout recovers' );

Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_manual', 'amount_minor' => 1299900 ) ) );
$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::$fail['record'] = 5;
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
for ( $attempt = 0; $attempt < 5; ++$attempt ) process_due( $key );
check( 'failed' === job()['status'] && 1 === count( Fixture::$enrolments ), 'bounded automatic attempts retain completed LMS grant' );
check( Enrolment_Processor::retry( job()['id'] ), 'authorized manual retry schedules failed job' );
Enrolment_Processor::process( $key );
check( 'completed' === job()['status'] && 1 === count( Fixture::$enrolments ), 'manual retry resumes without duplicate LMS grant' );

Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line005', 'amount_minor' => 1299900 ) ) );
Fixture::$fail['grant_timeout_after_write'] = true;
$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
process_due( $key );
check( 'quarantined' === job()['status'] && 1 === count( Fixture::$writes ), 'ambiguous grant timeout is reviewed without repeating grant' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line008', 'amount_minor' => 1299900 ) ) );
Fixture::$fail['notification_timeout'] = true;
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
process_due( $key );
check( 'manual_review' === job()['status'] && 1 === Fixture::$notifications, 'notification timeout is not blindly redelivered' );

$cases = array(
	'refund' => array( static function () { Fixture::$transaction->amountRefunded = 100; }, 'transaction_authority' ),
	'unknown mapping' => array( static function () { Fixture::$order->items[0]->product->_id = str_repeat( 'e', 24 ); }, 'unknown_mapping' ),
	'contact mismatch' => array( static function () { Fixture::$contact->id = 'othercontact'; }, 'contact_identity' ),
	'order before processing boundary' => array( static function () { Fixture::$order->createdAt = '2026-12-16T23:59:59+00:00'; }, 'order_before_start' ),
	'webhook amount mismatch' => array( static function () {}, 'payment_allocation' ),
	'charge above 18% GST' => array( static function () { Fixture::$order->amount = Fixture::$transaction->amount = 15338.84; }, 'payment_allocation', '15338.84' ),
	'charge below course price' => array( static function () { Fixture::$order->amount = Fixture::$transaction->amount = 12998.99; }, 'payment_allocation', '12998.99' ),
	'missing order live mode' => array( static function () { unset( Fixture::$order->liveMode ); }, 'order_live_mode_missing' ),
	'missing transaction live mode' => array( static function () { unset( Fixture::$transaction->liveMode ); }, 'transaction_live_mode_missing' ),
	'conflicting live modes' => array( static function () { Fixture::$order->liveMode = false; }, 'payment_mode_conflict' ),
	'reverse conflicting live modes' => array( static function () { Fixture::$transaction->liveMode = false; }, 'payment_mode_conflict' ),
	'test modes' => array( static function () { Fixture::$order->liveMode = Fixture::$transaction->liveMode = false; }, 'payment_test_mode' ),
	'order marked as test' => array( static function () { Fixture::$order->markAsTest = true; }, 'payment_marked_test' ),
	'transaction marked as test' => array( static function () { Fixture::$transaction->markAsTest = true; }, 'payment_marked_test' ),
	'missing provider type' => array( static function () { unset( Fixture::$transaction->paymentProviderType ); }, 'transaction_provider_type_missing' ),
	'wrong provider type' => array( static function () { Fixture::$transaction->paymentProviderType = 'razorpay'; }, 'transaction_provider_type' ),
	'missing custom provider' => array( static function () { unset( Fixture::$transaction->customProvider ); }, 'transaction_custom_provider_missing' ),
	'missing provider name' => array( static function () { unset( Fixture::$transaction->customProvider->name ); }, 'transaction_provider_name_missing' ),
	'wrong provider name' => array( static function () { Fixture::$transaction->customProvider->name = 'Other'; }, 'transaction_provider_name' ),
	'missing provider account' => array( static function () { unset( Fixture::$transaction->paymentProviderConnectedAccount ); }, 'transaction_provider_account_missing' ),
	'test provider account' => array( static function () { Fixture::$transaction->paymentProviderConnectedAccount = 'rzp_test_fixture'; }, 'transaction_provider_account_test' ),
);
foreach ( $cases as $label => $case ) {
	$GLOBALS['options'] = array(
		'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
		Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
		Mappings::option() => array( 'course_a' => $row_a ),
	);
	Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line006', 'amount_minor' => 1299900 ) ) );
	$case[0]();
	$event = payload();
	if ( 'webhook amount mismatch' === $label ) $event->customData->payment_amount = '1.00';
	if ( isset( $case[2] ) ) $event->customData->payment_amount = $case[2];
	Enrolment_Processor::enqueue_webhook( $event );
	$key = process_key();
	Enrolment_Processor::process( $key );
	check( 'quarantined' === job()['status'] && $case[1] === job()['error'] && empty( Fixture::$writes ),
		$label . ' quarantined with specific error before writes' );
}

// GHL adds GST for Indian billing addresses: a live charge of the course price
// plus 18% GST is a valid payment and grants the course.
$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_gst', 'amount_minor' => 1299900 ) ) );
Fixture::$order->amount = Fixture::$transaction->amount = 15338.82;
$event = payload();
$event->customData->payment_amount = '15338.82';
Enrolment_Processor::enqueue_webhook( $event );
Enrolment_Processor::process( process_key() );
check( 'completed' === job()['status'] && 1 === count( array_filter( Fixture::$writes, static function ( $write ) { return 'grant' === $write[0]; } ) ),
	'live payment including India GST completes with one LMS grant' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_location_conflict', 'amount_minor' => 1299900 ) ) );
Fixture::$order->locationId = 'conflicting-location';
Enrolment_Processor::enqueue_webhook( payload() );
$key = process_key();
Enrolment_Processor::process( $key );
check( 'quarantined' === job()['status'] && 'order_location_conflict' === job()['error'] && empty( Fixture::$writes ),
	'conflicting optional order location is quarantined before writes' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line007', 'amount_minor' => 1299900 ) ) );
Fixture::$orders = array(
	(object) array( '_id' => 'oldorder1', 'contactId' => 'contact123', 'createdAt' => '2026-12-16T00:00:00+00:00', 'status' => 'completed', 'paymentStatus' => 'paid' ),
	(object) array( '_id' => 'neworder1', 'contactId' => 'contact123', 'createdAt' => '2026-12-17T06:00:00+00:00', 'status' => 'completed', 'paymentStatus' => 'paid' ),
);
Fixture::$transaction->_id = 'transnew1';
Fixture::$transaction->entityId = 'neworder1';
Enrolment_Processor::reconcile();
$reconciled = array();
foreach ( (array) get_option( 'oac_enrolment_job_index', array() ) as $job_key ) $reconciled[] = get_option( $job_key );
check( 1 === count( $reconciled ) && 'neworder1' === $reconciled[0]['order_id'], 'reconciliation respects start boundary and persists missed event' );
Fixture::$fail['orders_timeout'] = true;
Enrolment_Processor::reconcile();
$reconciliation = Enrolment_Processor::reconciliation_diagnostics();
check( 'transport' === $reconciliation['last_error'], 'reconciliation API failures are surfaced safely' );

$GLOBALS['options'] = array(
	'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
	Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
	Mappings::option() => array( 'course_a' => $row_a ),
);
$GLOBALS['scheduled'] = array();
$GLOBALS['hooks'] = array();
Enrolment_Processor::register();
check( false !== wp_next_scheduled( 'oac_recover_enrolment_queue' )
	&& 'oac_minutely' === array_values( array_filter( $GLOBALS['scheduled'], static function ( $event ) {
		return 'oac_recover_enrolment_queue' === $event['hook'];
	} ) )[0]['period'], 'enabled existing installs register recurring queue recovery on bootstrap' );
$make_recovery_job = static function ( string $order, string $status, int $attempts = 0, $retry_at = null, array $items = array() ): array {
	$key = 'oac_enrolment_job_' . hash( 'sha256', Config::ids()['location_id'] . '|' . $order );
	return array(
		'key' => $key,
		'job' => array(
			'id' => substr( hash( 'sha256', $key ), 0, 32 ),
			'location_id' => Config::ids()['location_id'], 'order_id' => $order,
			'transaction_id' => 'transaction_' . substr( $order, -8 ), 'contact_id' => 'contact123',
			'status' => $status, 'attempts' => $attempts, 'next_retry_at' => $retry_at,
			'items' => $items, 'error' => null, 'created_at' => time(), 'updated_at' => time(),
			'notification' => 'pending',
		),
	);
};
$recovery_jobs = array();
for ( $index = 0; $index < 12; ++$index ) {
	$recovery_jobs[] = $make_recovery_job( 'queued_recovery_' . sprintf( '%02d', $index ), 'queued' );
}
$future_retry_at = time() + 600;
$future_retry = $make_recovery_job( 'future_retry_order', 'retry_wait', 2, $future_retry_at );
$due_retry = $make_recovery_job( 'due_retry_order', 'retry_wait', 2, time() - 1 );
$checkpoint = array( array( 'line_id' => 'line_checkpoint', 'grant' => 'complete', 'record' => 'complete' ) );
$interrupted = $make_recovery_job( 'interrupted_order', 'processing', 1, null, $checkpoint );
$terminal_quarantine = $make_recovery_job( 'quarantined_order', 'quarantined' );
$terminal_completed = $make_recovery_job( 'completed_order', 'completed' );
foreach ( array( $future_retry, $due_retry, $interrupted, $terminal_quarantine, $terminal_completed ) as $entry ) {
	$recovery_jobs[] = $entry;
}
$recovery_keys = array();
foreach ( $recovery_jobs as $entry ) {
	$options[ $entry['key'] ] = $entry['job'];
	$recovery_keys[ $entry['job']['order_id'] ] = $entry['key'];
}
Enrolment_Processor::recover_queue();
$worker_events = static function () {
	return array_values( array_filter( $GLOBALS['scheduled'], static function ( $event ) {
		return 'oac_process_payment_order' === $event['hook'];
	} ) );
};
check( 10 === count( $worker_events() ), 'queue recovery schedules a bounded batch of ten orders' );
$health = Enrolment_Processor::processing_health();
$expected_stranded = 0;
foreach ( $recovery_jobs as $entry ) {
	if ( 'queued' === $entry['job']['status'] && false === wp_next_scheduled( 'oac_process_payment_order', array( $entry['key'] ) ) ) {
		++$expected_stranded;
	}
}
check( $expected_stranded === $health['stranded_queued_orders']
	&& true === $health['cli_execution_eligible'] && null !== $health['last_successful_recovery_at']
	&& null !== $health['next_processing_event_at'] && null !== $health['next_recovery_event_at'],
	'diagnostics report CLI eligibility, successful recovery and stranded queued jobs' );
$find_worker_event = static function ( string $key ) use ( $worker_events ): array {
	return array_values( array_filter( $worker_events(), static function ( $event ) use ( $key ) {
		return array( $key ) === $event['args'];
	} ) );
};
Enrolment_Processor::recover_queue();
check( 15 === count( $worker_events() ), 'successive bounded recovery passes resume queue scanning' );
check( 1 === count( $find_worker_event( $future_retry['key'] ) )
	&& $future_retry_at === $find_worker_event( $future_retry['key'] )[0]['time'],
	'future retry recovery preserves its backoff timestamp' );
check( 1 === count( $find_worker_event( $due_retry['key'] ) )
	&& $find_worker_event( $due_retry['key'] )[0]['time'] <= time(),
	'due retry recovery schedules without bypassing due time' );
check( 1 === count( $find_worker_event( $interrupted['key'] ) )
	&& $checkpoint === get_option( $interrupted['key'] )['items'],
	'interrupted workers recover without changing completed checkpoints' );
check( ! $find_worker_event( $terminal_quarantine['key'] ) && ! $find_worker_event( $terminal_completed['key'] ),
	'recovery excludes quarantined and completed jobs' );
check( in_array( $recovery_keys['queued_recovery_00'], get_option( 'oac_enrolment_job_index', array() ), true ),
	'recovery discovers queued options missing from the prior capped index' );
$events_before_repeat = count( $worker_events() );
Enrolment_Processor::recover_queue();
check( $events_before_repeat === count( $worker_events() ), 'repeated recovery does not duplicate scheduled jobs' );
$future_job = get_option( $future_retry['key'] );
wp_clear_scheduled_hook( 'oac_process_payment_order', array( $future_retry['key'] ) );
$attempts_before_early_worker = $future_job['attempts'];
$writes_before_early_worker = count( Fixture::$writes );
Enrolment_Processor::process( $future_retry['key'] );
check( 'retry_wait' === get_option( $future_retry['key'] )['status']
	&& $attempts_before_early_worker === get_option( $future_retry['key'] )['attempts']
	&& $writes_before_early_worker === count( Fixture::$writes )
	&& $future_retry_at === $find_worker_event( $future_retry['key'] )[0]['time'],
	'worker invocation cannot bypass a future retry backoff' );
$GLOBALS['wpdb']->busy = true;
$events_before_lock = count( $worker_events() );
Enrolment_Processor::recover_queue();
check( $events_before_lock === count( $worker_events() ), 'concurrent recovery execution is locked out' );
$GLOBALS['wpdb']->busy = false;
$job_without_history = array_values( array_filter( Enrolment_Processor::diagnostics(), static function ( $job ) {
	return 'queued_recovery_00' === $job['order_id'];
} ) );
check( 1 === count( $job_without_history ) && null === $job_without_history[0]['last_manual_reprocess'],
	'diagnostics return null manual history when no reprocessing occurred' );

// Live order shape: first card declined, second card paid, order left cancelled and unpaid.
$paid_retry = static function () use ( $row_a ): void {
	$GLOBALS['options'] = array(
		'home' => 'https://onlineastrologyclasses.com', 'siteurl' => 'https://onlineastrologyclasses.com',
		Config::OPTION => array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' ),
		Mappings::option() => array( 'course_a' => $row_a ),
	);
	$GLOBALS['scheduled'] = array();
	Fixture::reset( array( array( 'product' => $row_a['product'], 'price' => $row_a['price'], 'line' => 'line_retry', 'amount_minor' => 1299900 ) ) );
	Fixture::$order->status = 'cancelled';
	Fixture::$order->paymentStatus = 'unpaid';
	Fixture::$transaction->createdAt = '2026-12-17T06:02:00.000Z';
	Fixture::$transaction->chargeId = 'pay_FixturePaid01';
	Fixture::$transaction->chargeSnapshot = (object) array( 'id' => 'pay_FixturePaid01', 'captured' => true, 'amount_refunded' => 0, 'refund_status' => null );
	Fixture::$other_attempts = array( (object) array(
		'_id' => 'declined1', 'status' => 'failed', 'entityType' => 'order', 'entityId' => 'order123', 'createdAt' => '2026-12-17T06:00:01.000Z',
	) );
	Fixture::$orders = array( Fixture::$order );
};
$paid_retry();
Enrolment_Processor::enqueue_webhook( payload() );
Enrolment_Processor::process( process_key() );
check( 'completed' === job()['status'] && 1 === count( Fixture::$enrolments ) && 1 === count( Fixture::$records ),
	'a paid retry on a cancelled order grants the course once' );
$writes = count( Fixture::$writes );
Enrolment_Processor::enqueue_webhook( payload() );
Enrolment_Processor::process( process_key() );
check( $writes === count( Fixture::$writes ), 'a repeated paid-retry webhook does not grant again' );
foreach ( array(
	'cancelled order without a failed attempt' => static function () { Fixture::$other_attempts = array(); },
	'uncaptured charge' => static function () { Fixture::$transaction->chargeSnapshot->captured = false; },
	'refunded charge' => static function () { Fixture::$transaction->chargeSnapshot->amount_refunded = 100; },
	'failure after payment' => static function () { Fixture::$other_attempts[0]->createdAt = '2026-12-17T07:00:00.000Z'; },
	'another attempt in progress' => static function () { Fixture::$other_attempts[0]->status = 'pending'; },
	'refunded order' => static function () { Fixture::$order->paymentStatus = 'refunded'; },
) as $label => $mutate ) {
	$paid_retry();
	$mutate();
	Enrolment_Processor::enqueue_webhook( payload() );
	Enrolment_Processor::process( process_key() );
	check( 'quarantined' === job()['status'] && 'order_status' === job()['error'] && empty( Fixture::$writes ),
		$label . ' is held before any write' );
}
$paid_retry();
Enrolment_Processor::reconcile();
check( 'queued' === job()['status'] && 'order123' === job()['order_id'], 'reconciliation finds a paid retry on a cancelled order' );
$paid_retry();
Fixture::$transaction->status = 'failed';
Enrolment_Processor::reconcile();
check( array() === (array) get_option( 'oac_enrolment_job_index', array() )
	&& array() === Enrolment_Processor::reconciliation_diagnostics()['manual_review_orders'], 'reconciliation ignores genuinely cancelled orders' );
$paid_retry();
Enrolment_Processor::enqueue_webhook( payload() );

$environment = 'development';
$writes = count( Fixture::$writes );
check( ! Config::enrolment_processing(), 'development environment disables processing despite constants' );
Enrolment_Processor::process( process_key() );
check( $writes === count( Fixture::$writes ), 'environment guard blocks all writes' );
Enrolment_Processor::recover_queue();
check( 1 === count( $worker_events() ), 'development environment blocks queue recovery from scheduling jobs' );
echo 'PASS: ' . $GLOBALS['checks'] . " enrolment-engine fixture checks.\n";
