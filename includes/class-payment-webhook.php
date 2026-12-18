<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Payment_Webhook {
	private const PATH = '/webhooks/payment';
	private const TTL = 86400;
	private const LIMIT = 65536;
	private const INDEX = 'oac_payment_diagnostics';
	private const ATTEMPT = 'oac_payment_last_rejection';
	private const IDS = array( 'transaction_id', 'customer_id', 'contact_id', 'order_id', 'payment_id', 'location_id' );
	private const META = array( 'event_type', 'payment_status', 'payment_amount', 'currency', 'payment_source', 'payment_gateway', 'payment_date' );
	private const CONTAINERS = array( 'custom_data', 'custom', 'custom_fields', 'contact_custom_fields', 'data', 'payload', 'body', 'payment', 'transaction', 'order', 'event', 'webhook', 'webhook_data', 'location', 'contact', 'customer', 'metadata', 'attributes', 'fields' );

	public static function register(): void {
		register_rest_route( Rest::NS, self::PATH, array(
			'methods' => 'POST',
			'permission_callback' => array( self::class, 'permission' ),
			'callback' => array( self::class, 'receive' ),
		) );
		// WordPress normally parses JSON before running the route permission callback.
		add_filter( 'rest_pre_dispatch', array( self::class, 'preflight' ), 5, 3 );
	}

	private static function error( string $reason, int $status ): \WP_Error {
		return new \WP_Error( 'oac_webhook_' . $reason, 'Payment webhook not accepted.', array( 'status' => $status ) );
	}

	public static function permission( $request ) {
		if ( ! Config::webhook_receiver_enabled() ) {
			return self::error( 'disabled', 403 );
		}
		if ( 'POST' !== $request->get_method() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return self::error( 'method', 405 );
		}
		if ( ! Config::webhook_configured() ) {
			return self::error( 'configuration', 503 );
		}
		if ( ! Config::webhook_matches( $request->get_header( 'X-OAC-Webhook-Secret' ) ) ) {
			return self::error( 'unauthorized', 401 );
		}
		if ( '' === Config::ids()['location_id'] ) {
			return self::error( 'configuration', 503 );
		}
		return true;
	}

	public static function preflight( $result, $server, $request ) {
		if ( null !== $result || 0 !== strcasecmp( $request->get_route(), '/' . Rest::NS . self::PATH )
			|| 'POST' !== $request->get_method() ) {
			return $result;
		}
		$permission = self::permission( $request );
		if ( true !== $permission ) {
			if ( 'oac_webhook_unauthorized' === $permission->get_error_code() ) {
				// No unauthenticated bodies, headers or event slots. Bound writes on repeated failures.
				$last = get_transient( self::ATTEMPT );
				if ( ( $last['at'] ?? 0 ) <= time() - 60 ) {
					self::rejection( 'Failed', 'Not checked' );
				}
			}
			return $permission;
		}
		$payload = self::payload( $request );
		return $payload instanceof \WP_Error ? $payload : null;
	}

	private static function payload( $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::LIMIT || (int) $request->get_header( 'Content-Length' ) > self::LIMIT ) {
			return self::invalid( 'oversized', 413 );
		}
		if ( ! $request->is_json_content_type() ) {
			return self::invalid( 'content_type', 415 );
		}
		$payload = json_decode( $body, false, 24 );
		if ( ! is_object( $payload ) || ! (array) $payload ) {
			return self::invalid( 'invalid_json', 400 );
		}
		return $payload;
	}

	private static function rejection( string $auth, string $validation ): void {
		set_transient( self::ATTEMPT, array(
			'at' => time(), 'authentication' => $auth, 'validation' => $validation,
		), self::TTL );
	}

	private static function invalid( string $code, int $status ): \WP_Error {
		self::rejection( 'Passed', ucfirst( str_replace( '_', ' ', $code ) ) );
		return self::error( $code, $status );
	}

	public static function receive( $request ) {
		$payload = self::payload( $request );
		if ( $payload instanceof \WP_Error ) {
			return $payload;
		}
		$event = array(
			'id' => wp_generate_uuid4(), 'at' => time(), 'authentication' => 'Passed',
			'validation' => 'Valid JSON', 'location' => 'Absent',
			'identifiers' => array(), 'metadata' => array(), 'structure' => array(),
		);
		$location = Config::ids()['location_id'];
		if ( ! self::inspect( $payload, '$', '', true, $location, $event ) ) {
			return self::invalid( 'location_mismatch', 422 );
		}
		if ( Config::webhook_diagnostics() && ! self::store( $event ) ) {
			return self::error( 'storage', 503 );
		}
		if ( Config::enrolment_processing() && ! Enrolment_Processor::enqueue_webhook( $payload ) ) {
			return self::error( 'queue', 503 );
		}
		return new \WP_REST_Response( array( 'diagnostic_event_id' => $event['id'] ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	private static function key( string $key ): string {
		$key = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key );
		return strtolower( str_replace( array( '-', ' ', '.' ), '_', $key ) );
	}

	// Traverse the entire bounded document for location checks, even after the display limit.
	private static function inspect( $node, string $path, string $parent, bool $trusted, string $location, array &$event ): bool {
		$index = 0;
		foreach ( $node as $raw => $value ) {
			++$index;
			$key = self::key( (string) $raw );
			$field = $key;
			// Some workflow fields may arrive as {key/name, value} pairs.
			if ( 'value' === $key && is_object( $node ) && in_array( $parent, array( 'custom_data', 'custom_fields', 'contact_custom_fields', 'fields' ), true ) ) {
				$pair = $node->key ?? $node->name ?? null;
				if ( is_string( $pair ) ) {
					$field = self::key( $pair );
				}
			}
			if ( in_array( $key, array( 'id', '_id' ), true ) && in_array( $parent, array( 'location', 'contact', 'customer', 'order', 'transaction', 'payment' ), true ) ) {
				$field = $parent . '_id';
			}
			if ( 'location_id' === $field || ( 'location' === $key && ! is_object( $value ) ) ) {
				if ( ! is_string( $value ) || ! hash_equals( $location, $value ) ) {
					return false;
				}
				$event['location'] = 'Matched';
			}
			$container = in_array( $key, self::CONTAINERS, true );
			$id = in_array( $field, self::IDS, true );
			$meta = in_array( $field, self::META, true );
			$known = $container || $id || $meta || in_array( $key, array( 'custom_fields', 'contact_custom_fields', 'email', 'phone', 'first_name', 'last_name', 'address', 'key', 'name', 'value', 'id', '_id' ), true );
			// Preserve recognised wire spelling, never arbitrary labels, dynamic keys or contact values.
			$label = $known ? $raw : 'field_' . $index;
			if ( 'value' === $key && ( $id || $meta ) ) {
				$label .= '(' . $field . ')';
			}
			$next = is_array( $node ) ? $path . '[' . $raw . ']' : $path . '.' . $label;
			$nested = is_array( $value ) || is_object( $value );
			if ( count( $event['structure'] ) < 200 ) {
				$event['structure'][ $next ] = is_object( $value ) ? 'object' : get_debug_type( $value );
			} else {
				$event['truncated'] = true;
			}
			if ( $nested ) {
				$child = is_array( $node ) ? $parent : $key;
				$extract = $trusted && ( $container || is_array( $node ) ) && ! in_array( $parent, array( 'contact', 'customer', 'location' ), true );
				if ( ! self::inspect( $value, $next, $child, $extract, $location, $event ) ) {
					return false;
				}
			} elseif ( $trusted && ( $id || $meta ) && ( ! in_array( $parent, array( 'contact', 'customer', 'location' ), true ) || $field === $parent . '_id' ) ) {
				$bucket = $id ? 'identifiers' : 'metadata';
				if ( count( $event[ $bucket ] ) < 24 ) {
					$event[ $bucket ][ $next ] = self::safe_value( $field, $value, $id );
				}
			}
		}
		return true;
	}

	private static function safe_value( string $field, $value, bool $identifier ) {
		if ( ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) )
			|| ( is_float( $value ) && ( ! is_finite( $value ) || $identifier ) ) ) {
			return '[redacted]';
		}
		$text = (string) $value;
		if ( strlen( $text ) > 96 || str_contains( $text, OAC_COMMERCE_WEBHOOK_SECRET ) || GHL_API::contains_token( $text )
			|| preg_match( '/(?:secret|bearer|password|token|sk_live|sk_test|rzp_|eyJ.*\.)/i', $text )
			|| ( 'payment_date' !== $field && preg_match( '/(?:\d[ -]?){13,19}/', $text ) ) ) {
			return '[redacted]';
		}
		// No free-form text or account objects.
		$patterns = array(
			'payment_amount' => '/^-?\d{1,12}(?:\.\d{1,8})?$/D',
			'currency' => '/^[a-z]{3}$/iD',
			'payment_date' => '/^(?:\d{10}|\d{13}|\d{1,4}[-\/]\d{1,2}[-\/]\d{1,4}(?:[ Tt]\d{1,2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?(?:[Zz]|[+-]\d{2}:?\d{2})?)?)$/D',
		);
		$pattern = $identifier ? '/^[A-Za-z0-9_-][A-Za-z0-9_.:-]{0,95}$/D'
			: ( $patterns[ $field ] ?? '/^[a-z][a-z0-9_. -]{0,47}$/iD' );
		return preg_match( $pattern, $text ) ? $value : '[redacted]';
	}

	private static function events(): array {
		$events = array();
		foreach ( (array) ( get_transient( self::INDEX ) ?: array() ) as $id ) {
			$event = get_transient( self::INDEX . '_' . $id );
			if ( is_array( $event ) && ( $event['at'] ?? 0 ) > time() - self::TTL ) {
				$events[] = $event;
			}
		}
		return $events;
	}

	// Separate TTLs prevent a new delivery from extending an older event's lifetime.
	// Serialize appends and clears without holding the catalogue refresh lock.
	private static function store( ?array $event ): bool {
		global $wpdb;
		$lock = 'oac_hook_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,1)', $lock ) ) ) {
			return false;
		}
		try {
			$ids = (array) ( get_transient( self::INDEX ) ?: array() );
			if ( null === $event ) {
				foreach ( $ids as $id ) {
					delete_transient( self::INDEX . '_' . $id );
				}
				delete_transient( self::INDEX );
				delete_transient( self::ATTEMPT );
				return false === get_transient( self::INDEX ) && false === get_transient( self::ATTEMPT );
			}
			$key = self::INDEX . '_' . $event['id'];
			if ( ! set_transient( $key, $event, self::TTL ) ) {
				return false;
			}
			array_unshift( $ids, $event['id'] );
			if ( ! set_transient( self::INDEX, array_slice( $ids, 0, 10 ), self::TTL ) ) {
				delete_transient( $key );
				return false;
			}
			foreach ( array_slice( $ids, 10 ) as $old ) {
				delete_transient( self::INDEX . '_' . $old );
			}
			delete_transient( self::ATTEMPT );
			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function clear(): bool {
		return Config::active() && current_user_can( 'manage_options' ) && self::store( null );
	}

	public static function diagnostics(): array {
		if ( ! Config::active() || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$events = self::events();
		$last = get_transient( self::ATTEMPT );
		if ( ! is_array( $last ) || $last['at'] <= time() - self::TTL ) {
			$last = isset( $events[0] ) ? array_intersect_key( $events[0], array_flip( array( 'at', 'authentication', 'validation', 'location' ) ) ) : null;
		}
		return array(
			'endpoint' => rest_url( Rest::NS . self::PATH ),
			'configured' => Config::webhook_configured(),
			'enabled' => Config::webhook_diagnostics(),
			'processing_enabled' => Config::enrolment_processing(),
			'enrolment_writes_enabled' => Config::enrolment_processing(),
			'enrolment_gate' => Config::enrolment_processing() ? 'Live enrolment processing enabled' : 'Disabled: set OAC_COMMERCE_ENROLMENT_ENABLED and OAC_COMMERCE_ENROLMENT_START_AT',
			'jobs' => Enrolment_Processor::diagnostics(),
			'processing_health' => Enrolment_Processor::processing_health(),
			'reconciliation' => Enrolment_Processor::reconciliation_diagnostics(),
			'last' => $last,
			'events' => $events,
		);
	}
}
