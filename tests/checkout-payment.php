<?php
namespace OAC\Commerce;

if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'OAC_GHL_TOKEN', 'checkout_fixture_token_only' );

class Config {
	public static $staging = true;
	public static function active(): bool { return self::$staging; }
	public static function ids(): array {
		return array( 'location_id' => 'x31fkxV6KjWe48HYdq6S', 'store_id' => '' );
	}
}

class Catalogue {
	public static function syncing(): bool { return false; }
	// Same rule as the plugin; tests/taxes.php covers the real implementation.
	public static function charge_matches( array $amounts, int $charged ): bool {
		$subtotal = array_sum( $amounts );
		$max_tax = 0;
		foreach ( $amounts as $amount ) {
			$max_tax += intdiv( $amount, 100 ) * 18 + intdiv( ( $amount % 100 ) * 18 + 50, 100 ) + 1;
		}
		return $amounts && $charged >= $subtotal && $charged <= $subtotal + $max_tax;
	}
	public static function minor( $amount ): ?int {
		if ( is_float( $amount ) ) {
			$amount = json_encode( $amount );
		}
		if ( ! is_int( $amount ) && ! is_string( $amount ) ) {
			return null;
		}
		if ( ! preg_match( '/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/D', (string) $amount, $parts ) ) {
			return null;
		}
		$digits = ltrim( $parts[1] . str_pad( $parts[2] ?? '', 2, '0' ), '0' );
		return '' !== $digits && (string) (int) $digits === $digits ? (int) $digits : null;
	}
}

class Fixture {
	public static $contact;
	public static $order;
	public static $orders = array();
	public static $transactions = array();
	public static $failure = false;
	public static $versions = array();
	public static $urls = array();

	public static function reset( int $course_count = 1 ): void {
		$products = array( '6ae4920612b740aa9cb45ecf', str_repeat( 'a', 24 ) );
		$prices = array( '6ae4920612b740aa9cb45ed7', str_repeat( 'b', 24 ) );
		$lines = array( '7ce4af1c-e269-4757-ac02-5e2e6d6bb85e', 'fixture-line-0002' );
		$items = array();
		for ( $i = 0; $i < $course_count; ++$i ) {
			$items[] = (object) array(
				'product' => (object) array( '_id' => $products[ $i ] ),
				'price' => (object) array( '_id' => $prices[ $i ], 'amount' => 12999.00 ),
				'qty' => 1,
				'lineItemId' => $lines[ $i ],
			);
		}
		$total = 12999 * $course_count;
		self::$contact = (object) array(
			'id' => 'LKiwv0UZqDk8kaAthiEq',
			'locationId' => 'x31fkxV6KjWe48HYdq6S',
			'email' => 'student@example.org',
		);
		self::$order = (object) array(
			'_id' => '6b238e79c3242480e497237c',
			'altId' => 'x31fkxV6KjWe48HYdq6S',
			'altType' => 'location',
			'contactId' => self::$contact->id,
			'createdAt' => gmdate( 'c' ),
			'status' => 'completed',
			'paymentStatus' => 'paid',
			'currency' => 'INR',
			'amount' => $total,
			'items' => $items,
			'liveMode' => true,
		);
		self::$orders = array( self::order_row() );
		self::$transactions = array( (object) array(
			'_id' => '6b238e7a86dba254154ab3ba',
			'status' => 'succeeded',
			'entityType' => 'order',
			'entityId' => self::$order->_id,
			'currency' => 'INR',
			'amount' => $total,
			'amountRefunded' => 0,
			'liveMode' => true,
			'paymentProviderType' => 'custom-provider',
			'customProvider' => (object) array( 'name' => 'Razorpay' ),
			'paymentProviderConnectedAccount' => 'rzp_live_fixture',
		) );
		self::$failure = false;
		self::$versions = array();
		self::$urls = array();
	}

	public static function order_row( ?string $id = null, ?string $created_at = null ): object {
		return (object) array(
			'_id' => $id ?: self::$order->_id,
			'altId' => 'x31fkxV6KjWe48HYdq6S',
			'altType' => 'location',
			'contactId' => self::$contact->id,
			'createdAt' => $created_at ?: self::$order->createdAt,
		);
	}

	public static function transport( string $url, array $args ) {
		self::$urls[] = $url;
		$path = parse_url( $url, PHP_URL_PATH );
		$query = array();
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		self::$versions[ $path ][] = $args['headers']['Version'] ?? '';
		if ( 0 !== strpos( $url, 'https://services.leadconnectorhq.com/' )
			|| 'Bearer checkout_fixture_token_only' !== ( $args['headers']['Authorization'] ?? '' )
			|| true !== ( $args['sslverify'] ?? false ) || 0 !== ( $args['redirection'] ?? -1 ) ) {
			throw new \RuntimeException( 'Unsafe API transport' );
		}
		if ( true === self::$failure || self::$failure === $path ) {
			return new \Exception( 'transport fixture' );
		}
		if ( '/contacts/lookup' === $path ) {
			return self::response( 200, array( 'contacts' => array( self::$contact ), 'total' => 1 ) );
		}
		if ( '/contacts/' . self::$contact->id === $path ) {
			return self::response( 200, array( 'contact' => self::$contact ) );
		}
		if ( '/payments/orders' === $path ) {
			if ( 'v3' !== ( $args['headers']['Version'] ?? '' ) || 'location' !== ( $query['altType'] ?? '' ) ) {
				return self::response( 400, array() );
			}
			$list = array_slice( self::$orders, (int) ( $query['offset'] ?? 0 ), (int) ( $query['limit'] ?? 10 ) );
			return self::response( 200, array( 'data' => $list, 'totalCount' => count( self::$orders ) ) );
		}
		if ( preg_match( '~^/payments/orders/([^/]+)$~', $path ) ) {
			if ( '2021-07-28' !== ( $args['headers']['Version'] ?? '' ) || 'location' !== ( $query['altType'] ?? '' ) ) {
				return self::response( 400, array() );
			}
			return self::response( 200, array( 'order' => self::$order ) );
		}
		if ( '/payments/transactions' === $path ) {
			if ( 'v3' !== ( $args['headers']['Version'] ?? '' ) || self::$order->_id !== ( $query['entityId'] ?? '' ) ) {
				return self::response( 400, array() );
			}
			$list = array_slice( self::$transactions, (int) ( $query['offset'] ?? 0 ), (int) ( $query['limit'] ?? 10 ) );
			return self::response( 200, array( 'data' => $list, 'totalCount' => count( self::$transactions ) ) );
		}
		throw new \RuntimeException( 'Unexpected fixture API request: ' . $path );
	}

	private static function response( int $status, array $data ): array {
		return array( $status, json_encode( $data, JSON_PRESERVE_ZERO_FRACTION ) );
	}
}

function wp_remote_retrieve_response_code( $response ) { return $response[0]; }
function wp_remote_retrieve_body( $response ) { return $response[1]; }
function wp_safe_remote_get( $url, $args ) { return Fixture::transport( $url, $args ); }
function is_wp_error( $value ) { return $value instanceof \Exception; }
function is_email( $value ) { return is_string( $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function check_status( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $label . PHP_EOL );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

require __DIR__ . '/../includes/class-enrolment.php';
require __DIR__ . '/../includes/class-ghl-api.php';

$checks = 0;
Fixture::reset();
$session = array(
	'issued_at' => time() - 10,
	'until' => time() + 3600,
	'items' => array( array(
		'key' => 'master',
		'name' => 'Master of Astrology',
		'product' => '6ae4920612b740aa9cb45ecf',
		'price' => '6ae4920612b740aa9cb45ed7',
		'amount_minor' => 1299900,
	) ),
	'total_minor' => 1299900,
);
check_status( 'confirmed' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'verified single-course payment confirms from authoritative APIs' );
check_status( in_array( '2021-07-28', Fixture::$versions['/payments/orders/6b238e79c3242480e497237c'], true )
	&& in_array( 'v3', Fixture::$versions['/payments/transactions'], true ), 'authoritative order and transaction versions are used' );
check_status( in_array( '2021-07-28', Fixture::$versions['/contacts/LKiwv0UZqDk8kaAthiEq'], true ),
	'verified contact detail uses supported version' );
check_status( false === strpos( implode( "\n", Fixture::$urls ), 'checkout_fixture_token_only' ), 'API credential is not reflected in request URLs' );

Fixture::reset( 2 );
$multi = $session;
$multi['items'][] = array(
	'key' => 'course_b',
	'name' => 'Future Course',
	'product' => str_repeat( 'a', 24 ),
	'price' => str_repeat( 'b', 24 ),
	'amount_minor' => 1299900,
);
$multi['total_minor'] = 2599800;
check_status( 'confirmed' === GHL_API::checkout_payment_status( $multi, 'student@example.org' )['status'],
	'verified multi-course line items confirm as a single payment' );

// GHL decides tax by billing location: India adds 18% GST, international adds none.
foreach ( array( 'India GST' => '15338.82', 'no tax' => 12999, 'rounding allowance' => '15338.83' ) as $case => $charged ) {
	Fixture::reset();
	Fixture::$order->amount = $charged;
	Fixture::$transactions[0]->amount = $charged;
	check_status( 'confirmed' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
		'charge with ' . $case . ' confirms' );
}
foreach ( array( 'more than 18% GST' => '15338.84', 'less than the course price' => '12998.99' ) as $case => $charged ) {
	Fixture::reset();
	Fixture::$order->amount = $charged;
	Fixture::$transactions[0]->amount = $charged;
	check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
		'charge with ' . $case . ' requires review' );
}

Fixture::reset();
Fixture::$orders = array();
check_status( 'pending' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'no matching order remains pending' );

Fixture::reset();
Fixture::$orders[] = Fixture::order_row( '6b238e79c3242480e4972380', gmdate( 'c' ) );
check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'multiple recent orders are quarantined as ambiguous' );

Fixture::reset();
Fixture::$transactions[] = clone Fixture::$transactions[0];
Fixture::$transactions[1]->_id = 'second-success-0001';
check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'multiple successful transactions are quarantined as ambiguous' );

Fixture::reset();
for ( $i = 0; $i < 11; ++$i ) {
	Fixture::$orders[] = Fixture::order_row( 'history_' . str_pad( (string) $i, 6, '0', STR_PAD_LEFT ), gmdate( 'c', time() - 3600 ) );
}
for ( $i = 0; $i < 10; ++$i ) {
	Fixture::$transactions[] = (object) array(
		'_id' => 'failed_' . str_pad( (string) $i, 6, '0', STR_PAD_LEFT ),
		'status' => 'failed', 'entityType' => 'order', 'entityId' => Fixture::$order->_id,
	);
}
check_status( 'confirmed' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'order and transaction pagination locates the exact matching records' );
check_status( count( array_filter( Fixture::$urls, static function ( $url ) {
	return false !== strpos( $url, '/payments/orders?' ) && false !== strpos( $url, 'offset=10' );
} ) ) > 0 && count( array_filter( Fixture::$urls, static function ( $url ) {
	return false !== strpos( $url, '/payments/transactions?' ) && false !== strpos( $url, 'offset=10' );
} ) ) > 0, 'both authoritative API lists paginate' );
$list_urls = array_filter( Fixture::$urls, static function ( $url ) {
	return false !== strpos( $url, '/payments/orders?' ) || false !== strpos( $url, '/payments/transactions?' );
} );
check_status( $list_urls && count( $list_urls ) === count( array_filter( $list_urls, static function ( $url ) {
	return false !== strpos( $url, 'paymentMode=live' );
} ) ), 'order and transaction lists ask GHL for live payments only' );

Fixture::reset();
Fixture::$transactions = array( 'not-an-object' );
check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'malformed transaction response fails closed' );

foreach ( array(
	'refund' => static function () { Fixture::$transactions[0]->amountRefunded = 100; },
	'transaction_test_mode' => static function () { Fixture::$transactions[0]->liveMode = false; },
	'order_test_mode' => static function () { Fixture::$order->liveMode = false; },
	'both_test_mode' => static function () { Fixture::$order->liveMode = Fixture::$transactions[0]->liveMode = false; },
	'test_marker_conflict' => static function () { Fixture::$transactions[0]->markAsTest = true; },
	'test_provider_account' => static function () { Fixture::$transactions[0]->paymentProviderConnectedAccount = 'rzp_test_fixture'; },
	'empty_provider_account' => static function () { Fixture::$transactions[0]->paymentProviderConnectedAccount = ''; },
	'provider_name' => static function () { Fixture::$transactions[0]->customProvider->name = 'Other'; },
	'payment_amount' => static function () { Fixture::$transactions[0]->amount = 12998; },
	'currency' => static function () { Fixture::$order->currency = 'USD'; },
	'quantity' => static function () { Fixture::$order->items[0]->qty = 2; },
	'identity' => static function () { Fixture::$order->contactId = 'different-contact'; },
	'missing_order_live_mode' => static function () { unset( Fixture::$order->liveMode ); },
	'missing_transaction_live_mode' => static function () { unset( Fixture::$transactions[0]->liveMode ); },
	'missing_provider_type' => static function () { unset( Fixture::$transactions[0]->paymentProviderType ); },
	'missing_provider_account' => static function () { unset( Fixture::$transactions[0]->paymentProviderConnectedAccount ); },
	'missing_refund_amount' => static function () { unset( Fixture::$transactions[0]->amountRefunded ); },
) as $case => $mutate ) {
	Fixture::reset();
	$mutate();
	check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
		$case . ' mismatch fails closed' );
}

Fixture::reset();
Fixture::$order->paymentStatus = 'failed';
check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'conflicting completed-order and failed-payment statuses require review' );

foreach ( array( 'failed', 'cancelled' ) as $status ) {
	Fixture::reset();
	Fixture::$order->status = $status;
	Fixture::$order->paymentStatus = $status;
	$expected = 'cancelled' === $status ? 'cancelled' : 'failed';
	check_status( $expected === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
		'explicit ' . $status . ' payment status is reported safely' );
}

// Live order shape: first card declined, second card paid, order left cancelled and unpaid.
$retry_case = static function (): void {
	Fixture::reset();
	Fixture::$order->status = 'cancelled';
	Fixture::$order->paymentStatus = 'unpaid';
	Fixture::$transactions[0]->createdAt = '2026-12-20T07:55:46.714Z';
	Fixture::$transactions[0]->chargeId = 'pay_FixturePaid01';
	Fixture::$transactions[0]->chargeSnapshot = (object) array( 'id' => 'pay_FixturePaid01', 'captured' => true, 'amount_refunded' => 0, 'refund_status' => null );
	Fixture::$transactions[] = (object) array(
		'_id' => 'declined_000001', 'status' => 'failed', 'entityType' => 'order',
		'entityId' => Fixture::$order->_id, 'createdAt' => '2026-12-20T07:54:08.478Z',
	);
};
foreach ( array(
	'paid retry after a declined card' => array( 'confirmed', static function () {} ),
	'paid retry without a failed attempt' => array( 'review', static function () { array_pop( Fixture::$transactions ); } ),
	'uncaptured retry' => array( 'review', static function () { Fixture::$transactions[0]->chargeSnapshot->captured = false; } ),
	'refunded retry charge' => array( 'review', static function () { Fixture::$transactions[0]->chargeSnapshot->amount_refunded = 100; } ),
	'refunded retry transaction' => array( 'review', static function () { Fixture::$transactions[0]->amountRefunded = 100; } ),
	'charge that does not match' => array( 'review', static function () { Fixture::$transactions[0]->chargeSnapshot->id = 'pay_FixtureOther1'; } ),
	'failure after the payment' => array( 'review', static function () { Fixture::$transactions[1]->createdAt = '2026-12-20T07:59:00.000Z'; } ),
	'test-mode retry' => array( 'review', static function () { Fixture::$transactions[0]->liveMode = false; } ),
	'wrong retry amount' => array( 'review', static function () { Fixture::$transactions[0]->amount = 12998; } ),
	'two paid retries' => array( 'review', static function () { Fixture::$transactions[1]->status = 'succeeded'; } ),
	'retry still in progress' => array( 'pending', static function () { Fixture::$transactions[0]->status = 'pending'; } ),
	'every attempt failed' => array( 'cancelled', static function () { Fixture::$transactions[0]->status = 'failed'; } ),
) as $case => $expect ) {
	$retry_case();
	$expect[1]();
	check_status( $expect[0] === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
		'cancelled order: ' . $case . ' is ' . $expect[0] );
}

Fixture::reset();
Fixture::$contact->email = 'someone-else@example.org';
check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'contact identity mismatch fails closed' );

Fixture::reset();
Fixture::$failure = '/payments/orders';
check_status( 'unavailable' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'API timeout is surfaced as unavailable without trusting client navigation' );

Fixture::reset();
Config::$staging = false;
check_status( 'review' === GHL_API::checkout_payment_status( $session, 'student@example.org' )['status'],
	'payment status lookup is disabled when the site guard fails' );
Config::$staging = true;

echo 'PASS: ' . $checks . " checkout payment verification checks.\n";
