<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Checkout {
	private const TTL = 300;
	private const SESSION_TTL = 3600;
	private const CART_KEY = 'cart_details_';
	private static $page_issues = array();

	public static function register(): void {
		add_shortcode( 'oac_checkout', array( self::class, 'render_checkout' ) );
		add_shortcode( 'oac_order_confirmation', array( self::class, 'render_confirmation' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'admin_init', array( self::class, 'ensure_pages' ) );
		add_action( 'admin_notices', array( self::class, 'page_notices' ) );
		add_action( 'template_redirect', array( self::class, 'private_pages' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'page_assets' ), 20 );
	}

	public static function private_pages(): void {
		if ( ! Config::active() || ! is_page( array( 'checkout', 'order-confirmation' ) ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store' );
	}

	/** Load styles in the head so the page does not flash unstyled before the shortcode runs. */
	public static function page_assets(): void {
		if ( Config::active() && is_page( array( 'checkout', 'order-confirmation' ) ) ) {
			self::enqueue_assets();
		}
	}

	public static function ensure_pages(): void {
		self::$page_issues = array();
		if ( ! Config::active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		foreach ( array(
			'checkout' => array( 'Checkout', '[oac_checkout]' ),
			'order-confirmation' => array( 'Order Confirmation', '[oac_order_confirmation]' ),
		) as $slug => $page ) {
			$existing = get_page_by_path( $slug, OBJECT, 'page' );
			if ( $existing ) {
				if ( false === strpos( (string) $existing->post_content, $page[1] ) ) {
					self::$page_issues[] = $slug;
				}
				continue;
			}
			$created = wp_insert_post( array(
				'post_type' => 'page',
				'post_status' => 'publish',
				'post_title' => $page[0],
				'post_name' => $slug,
				'post_content' => $page[1],
			), true );
			$created_page = is_wp_error( $created ) || ! $created ? null : get_post( $created );
			if ( ! $created_page || $slug !== ( $created_page->post_name ?? null ) ) {
				self::$page_issues[] = $slug;
			}
		}
	}

	public static function page_notices(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::$page_issues ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html( 'OAC Commerce could not provision or connect the following page(s): ' . implode( ', ', self::$page_issues ) . '. Add the matching [oac_checkout] or [oac_order_confirmation] shortcode without replacing existing page content.' );
		echo '</p></div>';
	}

	public static function routes(): void {
		register_rest_route( Rest::NS, '/checkout/redeem', array(
			'methods' => array( 'POST', 'OPTIONS' ),
			'permission_callback' => array( self::class, 'permission' ),
			'callback' => array( self::class, 'redeem' ),
		) );
		register_rest_route( Rest::NS, '/checkout/resume', array(
			'methods' => 'POST',
			'permission_callback' => array( self::class, 'resume_permission' ),
			'callback' => array( self::class, 'resume' ),
		) );
		register_rest_route( Rest::NS, '/checkout/status', array(
			'methods' => 'GET',
			'permission_callback' => array( self::class, 'status_permission' ),
			'callback' => array( self::class, 'confirmation_status' ),
		) );
	}

	public static function permission( $request ): bool {
		if ( ! Config::active() || ! in_array( $request->get_method(), array( 'POST', 'OPTIONS' ), true ) ) {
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

	public static function status_permission( $request ) {
		if ( ! Config::active() || 'GET' !== $request->get_method() || ! is_user_logged_in()
			|| ! Account::customer( wp_get_current_user() )
			|| ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return new \WP_Error( 'oac_checkout_status_blocked', 'Sign in to view this order status.', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function render_checkout(): string {
		if ( ! Config::active() ) {
			return '';
		}
		self::enqueue_assets();
		if ( ! is_user_logged_in() || ! Account::customer( wp_get_current_user() ) ) {
			return '<section class="oac-checkout">' . self::steps( 2 ) . '<div class="oac-checkout-panel"><h2>Sign in to continue</h2><p>Sign in with the student account you used for this purchase.</p><div class="oac-checkout-actions"><a class="oac-checkout-button" href="' . esc_url( add_query_arg( 'redirect_to', rawurlencode( get_permalink() ), home_url( '/login/' ) ) ) . '">Sign in</a><a href="' . esc_url( home_url( '/cart/' ) ) . '">Return to cart</a></div></div></section>';
		}
		$checkout_url = Config::checkout_url();
		$origin = Config::checkout_origin();
		if ( '' === $checkout_url || '' === $origin ) {
			return '<section class="oac-checkout">' . self::steps( 2 ) . '<div class="oac-checkout-panel"><h2>Checkout is unavailable</h2><p>Your cart is saved. Please contact support to complete your purchase.</p><div class="oac-checkout-actions"><a class="oac-checkout-button" href="' . esc_url( home_url( '/contact-us/' ) ) . '">Contact support</a><a href="' . esc_url( home_url( '/cart/' ) ) . '">Return to cart</a></div></div></section>';
		}
		return '<section class="oac-checkout" data-oac-checkout data-checkout-url="' . esc_attr( $checkout_url )
			. '" data-checkout-origin="' . esc_attr( $origin ) . '" data-confirmation-url="' . esc_attr( home_url( '/order-confirmation/' ) )
			. '" data-cart-url="' . esc_attr( home_url( '/cart/' ) ) . '" data-resume-url="' . esc_attr( rest_url( Rest::NS . '/checkout/resume' ) )
			. '" data-resume-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '">'
			. self::steps( 2 )
			. '<p class="oac-checkout-account">Your courses will be added to <strong>' . esc_html( wp_get_current_user()->user_email ) . '</strong>. Use this email in the form below.</p>'
			. '<div class="oac-checkout-loading" data-oac-checkout-loading role="status" aria-live="polite"><p>Opening your secure checkout…</p>'
			. '<div class="oac-checkout-skeleton" aria-hidden="true"><div><span></span><span></span><span></span><span></span></div><div><span></span><span></span><span></span></div></div></div>'
			. '<iframe class="oac-checkout-frame" data-oac-checkout-frame title="Secure OAC checkout" loading="eager" allow="payment" referrerpolicy="strict-origin-when-cross-origin" hidden></iframe>'
			. '<div class="oac-checkout-panel" data-oac-checkout-error role="alert" hidden><h2>Checkout did not open</h2><p data-oac-checkout-message>Checkout could not be initialized.</p>'
			. '<div class="oac-checkout-actions"><a class="oac-checkout-button" href="' . esc_url( home_url( '/cart/' ) ) . '">Return to your cart</a><a href="" data-oac-checkout-retry>Try again</a><a data-oac-checkout-fallback target="_blank" rel="noopener noreferrer" hidden>Open checkout in a new tab</a></div></div>'
			. '</section>';
	}

	public static function render_confirmation(): string {
		if ( ! Config::active() ) {
			return '';
		}
		self::enqueue_assets();
		$my_courses = home_url( '/my-courses/' );
		$support = home_url( '/contact-us/' );
		if ( ! is_user_logged_in() || ! Account::customer( wp_get_current_user() ) ) {
			return '<section class="oac-confirmation">' . self::steps( 3 ) . '<div class="oac-checkout-panel"><h2>Sign in to see your order</h2><p>Sign in with the student account used at checkout to view your payment and course access status.</p><div class="oac-checkout-actions"><a class="oac-checkout-button" href="' . esc_url( add_query_arg( 'redirect_to', rawurlencode( get_permalink() ), home_url( '/login/' ) ) ) . '">Sign in</a><a href="' . esc_url( $support ) . '">Contact support</a></div></div></section>';
		}
		return '<section class="oac-confirmation" data-oac-order-confirmation data-status-url="' . esc_attr( rest_url( Rest::NS . '/checkout/status' ) )
			. '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-my-courses-url="' . esc_attr( $my_courses )
			. '" data-support-url="' . esc_attr( $support ) . '">'
			. self::steps( 3 ) . '<div class="oac-checkout-panel">'
			. '<div data-oac-confirmation-status role="status" aria-live="polite"><h2>Verifying your payment</h2><p>We are checking your order directly with the payment and course systems. This page visit does not confirm payment.</p></div>'
			. '<ul class="oac-confirmation-courses" data-oac-confirmation-courses hidden></ul>'
			. '<div class="oac-checkout-actions"><a class="oac-checkout-button" data-oac-my-courses href="' . esc_url( $my_courses ) . '" hidden>Access My Courses</a><a data-oac-support href="' . esc_url( $support ) . '">Contact support</a></div></div>'
			. '</section>';
	}

	private static function steps( int $current ): string {
		$html = '<ol class="oac-checkout-steps" aria-label="Checkout progress">';
		foreach ( array( 1 => 'Cart', 2 => 'Payment', 3 => 'Confirmation' ) as $number => $label ) {
			$text = 1 === $number && 2 === $current
				? '<a href="' . esc_url( home_url( '/cart/' ) ) . '">' . $label . '</a>'
				: '<span>' . $label . '</span>';
			$html .= '<li' . ( $number === $current ? ' aria-current="step"' : '' ) . '>' . $text . '</li>';
		}
		return $html . '</ol>';
	}

	private static function enqueue_assets(): void {
		$base = plugin_dir_path( PLUGIN_FILE ) . 'assets/';
		$url = plugin_dir_url( PLUGIN_FILE ) . 'assets/';
		wp_enqueue_style( 'oac-checkout', $url . 'checkout.css', array(), filemtime( $base . 'checkout.css' ) ?: null );
		wp_enqueue_script( 'oac-checkout', $url . 'checkout.js', array(), filemtime( $base . 'checkout.js' ) ?: null, true );
	}

	public static function issue( string $cart, array $items, ?int $total, string $email = '', int $user_id = 0 ) {
		if ( ! Config::active() ) {
			return 'configuration';
		}
		if ( null === $total || empty( $items ) ) {
			return 'stale';
		}
		if ( $user_id < 1 || ! is_user_logged_in() || get_current_user_id() !== $user_id
			|| ! Account::customer( wp_get_current_user() ) ) {
			return 'verify';
		}
		$email = strtolower( trim( $email ) );
		$identity = '' !== $email
			? Verification::hash_identity( Config::ids()['location_id'], $email )
			: Verification::identity_hash( $cart );
		if ( '' === $identity || ! is_email( $email ) ) {
			return 'verify';
		}
		$keys = array_keys( $items );
		$live = Catalogue::authoritative( $keys );
		if ( is_string( $live ) ) {
			return $live;
		}
		$live_total = 0;
		$native = array();
		$confirmation_items = array();
		foreach ( $keys as $key ) {
			if ( ( $live[ $key ]['amount_minor'] ?? null ) !== ( $items[ $key ] ?? null ) ) {
				return 'stale';
			}
			$live_total += $live[ $key ]['amount_minor'];
			$confirmation_items[] = array(
				'key' => $key,
				'name' => $live[ $key ]['name'],
				'product' => $live[ $key ]['product'],
				'price' => $live[ $key ]['price'],
				'amount_minor' => $live[ $key ]['amount_minor'],
			);
			$native[] = self::native_product( $live[ $key ] );
		}
		if ( $live_total !== $total ) {
			return 'stale';
		}
		$checkout = Config::checkout_url();
		$local_checkout = home_url( '/checkout/' );
		$parts = wp_parse_url( $local_checkout );
		if ( '' === $checkout || ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' )
			|| Config::host() !== strtolower( $parts['host'] ?? '' ) || 443 !== ( $parts['port'] ?? 443 )
			|| '/checkout/' !== ( $parts['path'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return 'configuration';
		}
		$lock = self::user_lock_name( $user_id );
		global $wpdb;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return 'busy';
		}
		try {
			$raw = random_bytes( 32 );
			$token = bin2hex( $raw );
			$hash = hash( 'sha256', $token );
			$id = 'oac_checkout_' . $hash;
			$context_id = 'oac_checkout_context_' . bin2hex( random_bytes( 16 ) );
			$now = time();
			$session = array(
				'id' => $context_id,
				'user_id' => $user_id,
				'email' => $email,
				'email_hash' => hash( 'sha256', $email ),
				'issued_at' => $now,
				'until' => $now + self::SESSION_TTL,
				'cart_id' => $cart,
				'items' => $confirmation_items,
				'total_minor' => $live_total,
				'redeemed' => false,
				'token_id' => $id,
			);
			$snapshot = array(
				'until' => $now + self::TTL,
				'cart' => hash( 'sha256', serialize( array( $cart, $items, $live_total ) ) ),
				'location' => Config::ids()['location_id'],
				'store' => Config::ids()['store_id'],
				'keys' => $keys,
				'identity' => $identity,
				'email' => $email,
				'products' => $native,
				'user_id' => $user_id,
				'confirmation_id' => $context_id,
			);
			$latest_key = 'oac_checkout_latest_' . $user_id;
			$previous_latest = get_transient( $latest_key );
			if ( ! set_transient( $context_id, $session, self::SESSION_TTL )
				|| ! set_transient( $id, $snapshot, self::TTL )
				|| ! set_transient( $latest_key, $context_id, self::SESSION_TTL ) ) {
				delete_transient( $context_id );
				delete_transient( $id );
				if ( false === $previous_latest ) {
					delete_transient( $latest_key );
				} else {
					set_transient( $latest_key, $previous_latest, self::SESSION_TTL );
				}
				return 'retry';
			}
			return array( 'redirect' => $local_checkout . '?oac_context=' . rawurlencode( $context_id ) . '#oac_checkout=' . rawurlencode( $token ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function resume_permission( $request ) {
		if ( ! Config::active() || 'POST' !== $request->get_method() || ! is_user_logged_in()
			|| ! Account::customer( wp_get_current_user() )
			|| ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return new \WP_Error( 'oac_checkout_resume_blocked', 'Sign in to continue checkout.', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function resume( $request ) {
		nocache_headers();
		header( 'Cache-Control: private, no-store' );
		$body = $request->get_json_params();
		$context_id = is_array( $body ) ? ( $body['context_id'] ?? '' ) : '';
		$user_id = get_current_user_id();
		if ( ! is_string( $context_id ) || '' === $context_id ) {
			$context_id = get_transient( 'oac_checkout_latest_' . $user_id );
		}
		if ( ! is_string( $context_id ) || ! preg_match( '/^oac_checkout_context_[a-f0-9]{32}$/D', $context_id ) ) {
			return new \WP_Error( 'oac_checkout_resume_expired', 'This checkout session expired. Return to your cart and start checkout again.', array( 'status' => 410 ) );
		}

		$user_lock = self::user_lock_name( $user_id );
		global $wpdb;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $user_lock ) ) ) {
			return new \WP_Error( 'oac_checkout_resume_busy', 'Checkout is being updated. Please retry.', array( 'status' => 409 ) );
		}
		try {
			$latest = get_transient( 'oac_checkout_latest_' . $user_id );
			$session = get_transient( $context_id );
			$user = wp_get_current_user();
			$email = strtolower( trim( sanitize_email( $user->user_email ?? '' ) ) );
			if ( ! is_string( $latest ) || ! hash_equals( $latest, $context_id )
				|| ! is_array( $session ) || ! self::valid_context( $session )
				|| ! array_key_exists( 'token_id', $session )
				|| ( $session['until'] ?? 0 ) <= time()
				|| ( $session['user_id'] ?? null ) !== $user_id
				|| ! is_email( $email ) || ! hash_equals( (string) ( $session['email_hash'] ?? '' ), hash( 'sha256', $email ) ) ) {
				return new \WP_Error( 'oac_checkout_resume_expired', 'This checkout session expired. Return to your cart and start checkout again.', array( 'status' => 410 ) );
			}

			if ( ! empty( $session['redeemed'] ) ) {
				$payment = GHL_API::checkout_payment_status( $session, $email );
				if ( 'confirmed' === ( $payment['status'] ?? '' ) ) {
					return new \WP_Error( 'oac_checkout_already_confirmed', 'Payment may already be confirmed. Check your order status before paying again.', array( 'status' => 409 ) );
				}
				if ( 'pending' !== ( $payment['status'] ?? '' ) ) {
					return new \WP_Error( 'oac_checkout_resume_review', 'This checkout cannot be safely resumed. Return to your cart or contact support.', array( 'status' => 409 ) );
				}
			}

			$expected_cart = array();
			foreach ( $session['items'] as $item ) {
				$expected_cart[ $item['key'] ] = $item['amount_minor'];
			}
			$current_cart = get_transient( $session['cart_id'] );
			if ( ! is_array( $current_cart ) ) {
				return new \WP_Error( 'oac_checkout_resume_stale', 'Your cart changed. Return to your cart and review it before checkout.', array( 'status' => 409 ) );
			}
			ksort( $expected_cart, SORT_STRING );
			ksort( $current_cart, SORT_STRING );
			if ( $expected_cart !== $current_cart ) {
				return new \WP_Error( 'oac_checkout_resume_stale', 'Your cart changed. Return to your cart and review it before checkout.', array( 'status' => 409 ) );
			}

			$keys = array_column( $session['items'], 'key' );
			$eligibility = GHL_API::eligibility( $email, $keys );
			foreach ( $keys as $key ) {
				if ( 'eligible' !== ( $eligibility[ $key ] ?? null ) ) {
					return new \WP_Error( 'oac_checkout_resume_eligibility', 'Course access changed. Return to your cart for review.', array( 'status' => 409 ) );
				}
			}
			$live = Catalogue::authoritative( $keys );
			if ( is_string( $live ) || count( $live ) !== count( $keys ) ) {
				return new \WP_Error( 'oac_checkout_resume_stale', 'Cart prices or availability changed. Return to your cart for review.', array( 'status' => 409 ) );
			}
			$products = self::resume_products( $session['items'], $live );
			if ( null === $products ) {
				return new \WP_Error( 'oac_checkout_resume_stale', 'Cart prices or availability changed. Return to your cart for review.', array( 'status' => 409 ) );
			}

			$remaining = min( self::TTL, $session['until'] - time() );
			if ( $remaining < 1 ) {
				return new \WP_Error( 'oac_checkout_resume_expired', 'This checkout session expired. Return to your cart and start checkout again.', array( 'status' => 410 ) );
			}
			$token = bin2hex( random_bytes( 32 ) );
			$id = 'oac_checkout_' . hash( 'sha256', $token );
			$snapshot = array(
				'until' => time() + $remaining,
				'cart' => hash( 'sha256', serialize( array( $session['cart_id'], $expected_cart, $session['total_minor'] ) ) ),
				'location' => Config::ids()['location_id'],
				'store' => Config::ids()['store_id'],
				'keys' => $keys,
				'identity' => Verification::hash_identity( Config::ids()['location_id'], $email ),
				'email' => $email,
				'products' => $products,
				'user_id' => $user_id,
				'confirmation_id' => $context_id,
			);
			$previous_token = $session['token_id'] ?? '';
			$session['token_id'] = $id;
			if ( ! set_transient( $id, $snapshot, $remaining ) ) {
				return new \WP_Error( 'oac_checkout_resume_storage', 'Checkout could not be resumed. Please retry.', array( 'status' => 503 ) );
			}
			if ( ! set_transient( $context_id, $session, max( 1, $session['until'] - time() ) ) ) {
				delete_transient( $id );
				return new \WP_Error( 'oac_checkout_resume_storage', 'Checkout could not be resumed. Please retry.', array( 'status' => 503 ) );
			}
			if ( is_string( $previous_token ) && preg_match( '/^oac_checkout_[a-f0-9]{64}$/D', $previous_token )
				&& $previous_token !== $id ) {
				delete_transient( $previous_token );
			}
			return array( 'token' => $token );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $user_lock ) );
		}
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
		$user_lock = '';
		$user_lock_acquired = false;
		try {
			$snapshot = get_transient( $id );
			if ( ! is_array( $snapshot ) || ! is_int( $snapshot['user_id'] ?? null ) || $snapshot['user_id'] < 1 ) {
				delete_transient( $id );
				return new \WP_Error( 'oac_expired_checkout', 'Invalid or expired checkout.', array( 'status' => 410 ) );
			}
			$user_lock = self::user_lock_name( $snapshot['user_id'] );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $user_lock ) ) ) {
				return new \WP_Error( 'oac_busy_checkout', 'Checkout is busy. Retry.', array( 'status' => 409 ) );
			}
			$user_lock_acquired = true;
			$snapshot = get_transient( $id );
			delete_transient( $id );
			if ( ! is_array( $snapshot ) || ( $snapshot['until'] ?? 0 ) <= time()
				|| Config::ids()['location_id'] !== ( $snapshot['location'] ?? null )
				|| Config::ids()['store_id'] !== ( $snapshot['store'] ?? null )
				|| ! is_array( $snapshot['keys'] ?? null )
				|| ! is_array( $snapshot['products'] ?? null )
				|| ! is_string( $snapshot['identity'] ?? null )
				|| ! is_int( $snapshot['user_id'] ?? null ) || $snapshot['user_id'] < 1
				|| ! is_string( $snapshot['confirmation_id'] ?? null )
				|| ! preg_match( '/^oac_checkout_context_[a-f0-9]{32}$/D', $snapshot['confirmation_id'] ) ) {
				return new \WP_Error( 'oac_expired_checkout', 'Invalid or expired checkout.', array( 'status' => 410 ) );
			}
			$email = $snapshot['email'] ?? '';
			if ( ! is_string( $email ) || '' === $email || ! is_email( $email )
				|| ! hash_equals( $snapshot['identity'], Verification::hash_identity( $snapshot['location'], $email ) ) ) {
				return new \WP_Error( 'oac_identity', 'Return to your cart and sign in again.', array( 'status' => 409 ) );
			}
			$session = get_transient( $snapshot['confirmation_id'] );
			if ( ! is_array( $session ) || ! self::valid_context( $session )
				|| $session['until'] <= time()
				|| $snapshot['confirmation_id'] !== ( $session['id'] ?? null )
				|| ( $session['user_id'] ?? null ) !== $snapshot['user_id']
				|| ( $session['email'] ?? null ) !== $email
				|| ( array_key_exists( 'token_id', $session ) && $session['token_id'] !== $id ) ) {
				return new \WP_Error( 'oac_checkout_context', 'Checkout could not be connected to your order. Return to your cart.', array( 'status' => 409 ) );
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
			$session['redeemed'] = true;
			$session['token_id'] = '';
			$session['redeemed_at'] = time();
			if ( ! set_transient( $snapshot['confirmation_id'], $session, max( 1, $session['until'] - time() ) ) ) {
				return new \WP_Error( 'oac_checkout_context', 'Checkout could not be connected to your order. Return to your cart.', array( 'status' => 503 ) );
			}
			nocache_headers();
			header( 'Cache-Control: private, no-store' );
			$store = Config::ids()['store_id'];
			return array(
				'storage_key' => self::CART_KEY . $store,
				'cart' => array( 'products' => $snapshot['products'] ),
				'email' => $email,
			);
		} finally {
			if ( $user_lock_acquired ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $user_lock ) );
			}
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', substr( $id, 0, 64 ) ) );
		}
	}

	private static function resume_products( array $items, array $live ): ?array {
		$products = array();
		foreach ( $items as $item ) {
			$course = $live[ $item['key'] ] ?? null;
			if ( ! is_array( $course ) || $item['product'] !== ( $course['product'] ?? null )
				|| $item['price'] !== ( $course['price'] ?? null )
				|| $item['amount_minor'] !== ( $course['amount_minor'] ?? null ) ) {
				return null;
			}
			$products[] = self::native_product( $course );
		}
		return $products ?: null;
	}

	private static function native_product( array $course ): array {
		return array(
			'_id' => $course['product'],
			'name' => $course['name'],
			'selectedPrice' => array(
				'_id' => $course['price'],
				'name' => $course['name'] . ' @ ' . intdiv( $course['amount_minor'], 100 ),
				'type' => 'one_time',
				'currency' => 'INR',
				'amount' => intdiv( $course['amount_minor'], 100 ) + ( ( $course['amount_minor'] % 100 ) / 100 ),
				'variantOptionIds' => array(),
				'trackInventory' => false,
				'isDigitalProduct' => true,
			),
			'quantity' => 1,
			'buyNowQuantity' => 1,
			'showName' => false,
			'isDigitalProduct' => true,
		);
	}

	private static function user_lock_name( int $user_id ): string {
		return 'oac_checkout_' . substr( hash( 'sha256', (string) $user_id ), 0, 40 );
	}

	public static function confirmation_status( $request ) {
		nocache_headers();
		header( 'Cache-Control: private, no-store' );
		$user = wp_get_current_user();
		$user_id = get_current_user_id();
		$latest = get_transient( 'oac_checkout_latest_' . $user_id );
		if ( ! is_string( $latest ) || ! preg_match( '/^oac_checkout_context_[a-f0-9]{32}$/D', $latest ) ) {
			return array( 'status' => 'not_found' );
		}
		$session = get_transient( $latest );
		$email = strtolower( trim( sanitize_email( $user->user_email ?? '' ) ) );
		if ( ! is_array( $session ) || ! self::valid_context( $session ) || ( $session['until'] ?? 0 ) <= time()
			|| ( $session['user_id'] ?? null ) !== $user_id
			|| ! is_email( $email ) || ! hash_equals( (string) ( $session['email_hash'] ?? '' ), hash( 'sha256', $email ) ) ) {
			return array( 'status' => 'not_found' );
		}
		if ( empty( $session['redeemed'] ) ) {
			return array( 'status' => 'pending' );
		}
		$cached_at = $session['payment_verified_at'] ?? 0;
		$cached_reference = $session['payment_reference'] ?? '';
		$using_cached_payment = is_int( $cached_at ) && $cached_at <= time() && $cached_at > time() - 300
			&& is_string( $cached_reference );
		if ( $using_cached_payment ) {
			$payment = array( 'status' => 'confirmed', 'reference' => $cached_reference );
		} else {
			$payment = GHL_API::checkout_payment_status( $session, $email );
		}
		$status = $payment['status'] ?? 'unavailable';
		$response = array(
			'status' => $status,
			'reference' => $payment['reference'] ?? '',
			'courses' => array(),
			'enrolment' => '',
			'cart_cleared' => false,
		);
		if ( 'confirmed' !== $status ) {
			return $response;
		}
		if ( ! $using_cached_payment ) {
			$session['payment_verified_at'] = time();
			$session['payment_reference'] = is_string( $payment['reference'] ?? null ) ? substr( $payment['reference'], -8 ) : '';
		}
		$eligibility_cache = $session['eligibility_cache'] ?? array();
		if ( ! is_array( $eligibility_cache ) || ( $eligibility_cache['until'] ?? 0 ) <= time()
			|| ! is_array( $eligibility_cache['states'] ?? null ) ) {
			$eligibility_cache = array(
				'until' => time() + 8,
				'states' => GHL_API::eligibility( $email, array_column( $session['items'], 'key' ) ),
			);
		}
		$response['cart_cleared'] = Cart::clear_paid( $session['cart_id'], $session['items'] );
		$session['eligibility_cache'] = $eligibility_cache;
		if ( ! set_transient( $latest, $session, max( 1, $session['until'] - time() ) ) ) {
			$session['payment_verified_at'] = 0;
		}
		$states = $eligibility_cache['states'];
		$all_owned = true;
		$needs_review = false;
		foreach ( $session['items'] as $item ) {
			$state = $states[ $item['key'] ] ?? 'review';
			$all_owned = $all_owned && 'owned' === $state;
			$needs_review = $needs_review || 'review' === $state;
			$response['courses'][] = array(
				'name' => $item['name'],
				'status' => 'owned' === $state ? 'completed' : ( 'review' === $state ? 'review' : 'processing' ),
			);
		}
		$response['enrolment'] = $all_owned ? 'completed' : ( $needs_review ? 'review' : 'processing' );
		return $response;
	}

	private static function valid_context( array $session ): bool {
		if ( ! is_string( $session['id'] ?? null ) || ! preg_match( '/^oac_checkout_context_[a-f0-9]{32}$/D', $session['id'] )
			|| ! is_int( $session['user_id'] ?? null ) || $session['user_id'] < 1
			|| ! is_string( $session['email'] ?? null ) || ! is_email( $session['email'] )
			|| ! is_string( $session['email_hash'] ?? null ) || ! hash_equals( hash( 'sha256', $session['email'] ), $session['email_hash'] )
			|| ! is_int( $session['issued_at'] ?? null ) || ! is_int( $session['until'] ?? null )
			|| $session['issued_at'] > time() || $session['until'] <= $session['issued_at']
			|| ! is_string( $session['cart_id'] ?? null ) || ! preg_match( '/^oac_cart_[a-f0-9]{64}$/D', $session['cart_id'] )
			|| ! is_array( $session['items'] ?? null ) || ! $session['items'] || count( $session['items'] ) > 100
			|| ! is_int( $session['total_minor'] ?? null ) || $session['total_minor'] < 1
			|| ! is_bool( $session['redeemed'] ?? null )
			|| ( array_key_exists( 'token_id', $session ) && ( ! is_string( $session['token_id'] )
				|| ( '' !== $session['token_id'] && ! preg_match( '/^oac_checkout_[a-f0-9]{64}$/D', $session['token_id'] ) ) ) ) ) {
			return false;
		}
		$keys = array();
		$total = 0;
		foreach ( $session['items'] as $item ) {
			if ( ! is_array( $item ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $item['key'] ?? '' )
				|| isset( $keys[ $item['key'] ] ) || ! is_string( $item['name'] ?? null )
				|| ! preg_match( '/^[a-f0-9]{24}$/D', $item['product'] ?? '' )
				|| ! preg_match( '/^[a-f0-9]{24}$/D', $item['price'] ?? '' )
				|| ! is_int( $item['amount_minor'] ?? null ) || $item['amount_minor'] < 1
				|| $item['amount_minor'] > PHP_INT_MAX - $total ) {
				return false;
			}
			$keys[ $item['key'] ] = true;
			$total += $item['amount_minor'];
		}
		return $total === $session['total_minor'];
	}
}
