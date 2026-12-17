<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Checkout {
	private const TTL = 300;
	private const CART_KEY = 'cart_details_';

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route( Rest::NS, '/checkout/redeem', array(
			'methods' => array( 'POST', 'OPTIONS' ),
			'permission_callback' => array( self::class, 'permission' ),
			'callback' => array( self::class, 'redeem' ),
		) );
	}

	public static function permission( $request ): bool {
		if ( ! Config::staging() || ! in_array( $request->get_method(), array( 'POST', 'OPTIONS' ), true ) ) {
			return false;
		}
		$allowed = Config::checkout_origin();
		if ( '' === $allowed ) {
			return false;
		}
		$origin = $request->get_header( 'Origin' );
		if ( ! is_string( $origin ) || ! hash_equals( $allowed, rtrim( $origin, '/' ) ) ) {
			return false;
		}
		header( 'Access-Control-Allow-Origin: ' . $allowed );
		header( 'Access-Control-Allow-Methods: POST, OPTIONS' );
		header( 'Access-Control-Allow-Headers: Content-Type, Accept' );
		return true;
	}

	public static function issue( string $cart, array $items, ?int $total, string $email = '' ) {
		if ( null === $total || empty( $items ) ) {
			return 'stale';
		}
		$email = strtolower( trim( $email ) );
		$identity = '' !== $email
			? Verification::hash_identity( Config::ids()['location_id'], $email )
			: Verification::identity_hash( $cart );
		if ( '' === $identity ) {
			return 'verify';
		}
		$keys = array_keys( $items );
		$live = Catalogue::authoritative( $keys );
		if ( is_string( $live ) ) {
			return $live;
		}
		$live_total = 0;
		$native = array();
		foreach ( $keys as $key ) {
			if ( ( $live[ $key ]['amount_minor'] ?? null ) !== ( $items[ $key ] ?? null ) ) {
				return 'stale';
			}
			$live_total += $live[ $key ]['amount_minor'];
			$native[] = array(
				'_id' => $live[ $key ]['product'],
				'name' => $live[ $key ]['name'],
				'selectedPrice' => array(
					'_id' => $live[ $key ]['price'], 'name' => $live[ $key ]['name'] . ' @ ' . intdiv( $live[ $key ]['amount_minor'], 100 ),
					'type' => 'one_time', 'currency' => 'INR', 'amount' => intdiv( $live[ $key ]['amount_minor'], 100 ) + ( ( $live[ $key ]['amount_minor'] % 100 ) / 100 ),
					'variantOptionIds' => array(), 'trackInventory' => false, 'isDigitalProduct' => true,
				),
				'quantity' => 1, 'buyNowQuantity' => 1, 'showName' => false, 'isDigitalProduct' => true,
			);
		}
		if ( $live_total !== $total ) {
			return 'stale';
		}
		$checkout = Config::checkout_url();
		if ( '' === $checkout ) {
			return 'configuration';
		}
		$raw = random_bytes( 32 );
		$token = bin2hex( $raw );
		$hash = hash( 'sha256', $token );
		$id = 'oac_checkout_' . $hash;
		$snapshot = array(
			'until' => time() + self::TTL, 'cart' => hash( 'sha256', serialize( array( $cart, $items, $live_total ) ) ),
			'location' => Config::ids()['location_id'], 'store' => Config::ids()['store_id'], 'keys' => $keys,
			'identity' => $identity,
			'email' => '' !== $email ? $email : Verification::verified_email( $cart ),
			'products' => $native,
		);
		if ( ! set_transient( $id, $snapshot, self::TTL ) ) {
			return 'retry';
		}
		$parts = wp_parse_url( $checkout );
		$separator = isset( $parts['query'] ) ? '&' : '';
		$redirect = $checkout . $separator . '#oac_checkout=' . rawurlencode( $token );
		return array( 'redirect' => $redirect );
	}

	public static function redeem( $request ) {
		if ( 'OPTIONS' === $request->get_method() ) {
			return array( 'ok' => true );
		}
		$body = $request->get_json_params();
		$token = is_array( $body ) ? ( $body['token'] ?? '' ) : '';
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return new \WP_Error( 'oac_invalid_checkout', 'Invalid or expired checkout.', array( 'status' => 400 ) );
		}
		$id = 'oac_checkout_' . hash( 'sha256', $token );
		global $wpdb;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', substr( $id, 0, 64 ) ) ) ) {
			return new \WP_Error( 'oac_busy_checkout', 'Checkout is busy. Retry.', array( 'status' => 409 ) );
		}
		try {
			$snapshot = get_transient( $id );
			delete_transient( $id );
			if ( ! is_array( $snapshot ) || ( $snapshot['until'] ?? 0 ) <= time()
				|| Config::ids()['location_id'] !== ( $snapshot['location'] ?? null )
				|| Config::ids()['store_id'] !== ( $snapshot['store'] ?? null )
				|| ! is_array( $snapshot['keys'] ?? null )
				|| ! is_array( $snapshot['products'] ?? null ) ) {
				return new \WP_Error( 'oac_expired_checkout', 'Invalid or expired checkout.', array( 'status' => 410 ) );
			}
			$email = $snapshot['email'] ?? '';
			if ( ! is_string( $email ) || '' === $email || ! hash_equals( $snapshot['identity'], Verification::hash_identity( $snapshot['location'], $email ) ) ) {
				return new \WP_Error( 'oac_identity', 'Return to your cart and sign in again.', array( 'status' => 409 ) );
			}
			$states = GHL_API::eligibility( $email, $snapshot['keys'] );
			foreach ( $snapshot['keys'] as $key ) {
				if ( 'eligible' !== ( $states[ $key ] ?? null ) ) {
					return new \WP_Error( 'oac_enrolment', 'Course access changed. Return to your cart for review.', array( 'status' => 409 ) );
				}
			}
			$live = Catalogue::authoritative( $snapshot['keys'] );
			if ( is_string( $live ) || count( $live ) !== count( $snapshot['keys'] ) ) {
				return new \WP_Error( 'oac_stale_checkout', 'Cart prices or availability changed. Return to the OAC cart.', array( 'status' => 409 ) );
			}
			foreach ( $snapshot['keys'] as $key ) {
				foreach ( $snapshot['products'] as $native ) {
					if ( ( $native['_id'] ?? '' ) === ( $live[ $key ]['product'] ?? '' )
						&& ( $native['selectedPrice']['_id'] ?? '' ) === ( $live[ $key ]['price'] ?? '' ) ) {
						$amount = (float) ( $native['selectedPrice']['amount'] ?? -1 );
						$minor = (int) round( $amount * 100 );
						if ( $minor !== ( $live[ $key ]['amount_minor'] ?? null ) ) {
							return new \WP_Error( 'oac_stale_checkout', 'Cart prices or availability changed. Return to the OAC cart.', array( 'status' => 409 ) );
						}
						continue 2;
					}
				}
				return new \WP_Error( 'oac_stale_checkout', 'Cart prices or availability changed. Return to the OAC cart.', array( 'status' => 409 ) );
			}
			nocache_headers();
			header( 'Cache-Control: private, no-store' );
			$store = Config::ids()['store_id'];
			return array(
				'storage_key' => self::CART_KEY . $store,
				'cart' => array( 'products' => $snapshot['products'] ),
				'email' => is_string( $snapshot['email'] ?? null ) ? $snapshot['email'] : '',
			);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', substr( $id, 0, 64 ) ) );
		}
	}
}
