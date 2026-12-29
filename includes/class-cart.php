<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Cart {
	private const COOKIE = '__Host-oac_cart';
	private const TTL = 86400;

	public static function register(): void {
		add_shortcode( 'oac_cart', array( self::class, 'render' ) );
		foreach ( array( 'wp_ajax_oac_cart', 'wp_ajax_nopriv_oac_cart' ) as $hook ) {
			add_action( $hook, array( self::class, 'endpoint' ) );
		}
	}

	public static function render(): string {
		if ( ! Config::active() ) {
			return '';
		}
		$url = plugin_dir_url( PLUGIN_FILE ) . 'assets/cart.';
		$css = plugin_dir_path( PLUGIN_FILE ) . 'assets/cart.css';
		$js = plugin_dir_path( PLUGIN_FILE ) . 'assets/cart.js';
		wp_enqueue_style( 'oac-cart', $url . 'css', array(), filemtime( $css ) ?: null );
		wp_enqueue_script( 'oac-cart', $url . 'js', array(), filemtime( $js ) ?: null, true );
		$covers = array();
		foreach ( Mappings::all() as $key => $row ) {
			$post = (int) ( $row['post'] ?? 0 );
			if ( empty( $row['enabled'] ) || ! $post || 'course' !== get_post_type( $post )
				|| 'publish' !== get_post_status( $post ) || post_password_required( $post ) ) {
				continue;
			}
			$url = function_exists( 'oac_course_cover_url' ) ? oac_course_cover_url( $post ) : get_the_post_thumbnail_url( $post, 'medium' );
			if ( $url ) {
				$covers[ $key ] = esc_url_raw( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ), array( 'https' ) );
			}
		}
		return '<section class="oac-cart" data-covers="' . esc_attr( wp_json_encode( $covers ) ) . '" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"><p role="status">Loading courses…</p></section>';
	}

	public static function clear_paid( string $cart_id, array $purchased ): bool {
		if ( ! Config::active() || ! is_user_logged_in() || ! Account::customer( wp_get_current_user() )
			|| ! preg_match( '/^oac_cart_[a-f0-9]{64}$/D', $cart_id ) || ! $purchased ) {
			return false;
		}
		$expected = array();
		foreach ( $purchased as $item ) {
			if ( ! is_array( $item ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $item['key'] ?? '' )
				|| ! is_int( $item['amount_minor'] ?? null ) || $item['amount_minor'] < 1
				|| isset( $expected[ $item['key'] ] ) ) {
				return false;
			}
			$expected[ $item['key'] ] = $item['amount_minor'];
		}

		$cookie = $_COOKIE[ self::COOKIE ] ?? '';
		$valid = is_string( $cookie ) && preg_match( '/^([0-9a-f]{64})\.([0-9]{10})\.([0-9a-f]{64})$/D', $cookie, $parts )
			&& (int) $parts[2] > time()
			&& hash_equals( hash_hmac( 'sha256', $parts[1] . '.' . $parts[2], wp_salt( 'auth' ) ), $parts[3] );
		if ( ! $valid ) {
			return false;
		}
		$browser = $cookie . '|' . serialize( Config::ids() ) . '|';
		$id = 'oac_cart_' . hash( 'sha256', $browser . get_current_user_id() );
		if ( ! hash_equals( $id, $cart_id ) ) {
			return false;
		}
		global $wpdb;
		$lock = hash( 'sha256', $browser );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return false;
		}
		try {
			$items = get_transient( $id );
			if ( false === $items ) {
				return true;
			}
			if ( ! is_array( $items ) ) {
				return false;
			}
			foreach ( $expected as $key => $amount ) {
				if ( isset( $items[ $key ] ) && $items[ $key ] === $amount ) {
					unset( $items[ $key ] );
				}
			}
			if ( ! $items ) {
				delete_transient( $id );
				return true;
			}
			if ( ! set_transient( $id, $items, max( 1, (int) $parts[2] - time() ) ) ) {
				return false;
			}
			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function endpoint(): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store' );
		$result = self::handle( wp_unslash( $_POST ) );
		wp_send_json( $result, $result['status'] ?? 200 );
	}

	public static function handle( array $input ): array {
		$deny = array( 'status' => 403, 'error' => 'Reload the page to start a new cart session.' );
		if ( ! Config::active() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
			|| Config::origin() !== ( $_SERVER['HTTP_ORIGIN'] ?? '' )
			|| '1' !== ( $_SERVER['HTTP_X_OAC_CART'] ?? '' ) ) {
			return $deny;
		}
		$op = $input['op'] ?? '';
		$key = $input['key'] ?? '';
		$invalid = array( 'status' => 400, 'error' => 'Invalid cart request.' );
		if ( ! in_array( $op, array( 'read', 'summary', 'add', 'remove', 'accept', 'checkout' ), true )
			|| array_diff( array_keys( $input ), array( 'action', 'op', 'key', 'revision', 'email', 'code' ) )
			|| ! is_string( $key ) || ( 'add' === $op
				// add takes one key or, for the Complete Path, up to 20 comma-separated keys in one request.
				? ! preg_match( '/^[a-z][a-z0-9_-]{0,63}(,[a-z][a-z0-9_-]{0,63}){0,19}$/D', $key )
				: ( 'remove' === $op ? ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $key ) : '' !== $key ) ) ) {
			return $invalid;
		}
		if ( 'checkout' === $op && ( ! is_user_logged_in() || ! Account::customer( wp_get_current_user() ) ) ) {
			return array( 'status' => 401, 'error' => 'Please sign in again to continue to checkout.' );
		}
		$secret = wp_salt( 'auth' );
		$cookie = $_COOKIE[ self::COOKIE ] ?? '';
		$valid = is_string( $cookie ) && preg_match( '/^([0-9a-f]{64})\.([0-9]{10})\.([0-9a-f]{64})$/D', $cookie, $parts )
			&& $parts[2] > time() && hash_equals( hash_hmac( 'sha256', $parts[1] . '.' . $parts[2], $secret ), $parts[3] );
		if ( ! $valid ) {
			if ( ! in_array( $op, array( 'read', 'summary' ), true ) ) {
				return $deny;
			}
			$expires = time() + self::TTL;
			$prefix = bin2hex( random_bytes( 32 ) ) . '.' . $expires;
			$cookie = $prefix . '.' . hash_hmac( 'sha256', $prefix, $secret );
			if ( ! setcookie( self::COOKIE, $cookie, array(
				'expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
			) ) ) {
				return $deny;
			}
		} else {
			$expires = (int) $parts[2];
		}
		$browser = $cookie . '|' . serialize( Config::ids() ) . '|';
		$scope = $browser . get_current_user_id();
		$csrf = hash_hmac( 'sha256', 'csrf|' . $scope, $secret );
		$token = $_SERVER['HTTP_X_OAC_CSRF'] ?? '';
		if ( ! in_array( $op, array( 'read', 'summary' ), true ) && ( ! is_string( $token ) || ! hash_equals( $csrf, $token ) ) ) {
			return $deny;
		}

		$courses = Catalogue::storefront();
		$id = 'oac_cart_' . hash( 'sha256', $scope );
		global $wpdb;
		// Serialize guest transfer and cart edits in the same browser.
		$lock = hash( 'sha256', $browser );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return array( 'status' => 409, 'error' => 'Cart is busy. Reload to retry.' );
		}
		try {
			$items = get_transient( $id );
			$items = is_array( $items ) ? $items : array();
			if ( is_user_logged_in() && in_array( $op, array( 'read', 'summary' ), true ) ) {
				$guest = 'oac_cart_' . hash( 'sha256', $browser . '0' );
				$pending = get_transient( $guest );
				if ( is_array( $pending ) && $pending ) {
					$merged = $items + $pending;
					if ( $merged !== $items && ! set_transient( $id, $merged, max( 1, $expires - time() ) ) ) {
						return array( 'status' => 503, 'error' => 'Your selections are saved. Reload to finish signing in.' );
					}
					$items = $merged;
					delete_transient( $guest );
				}
			}
			if ( 'summary' === $op ) {
				return array( 'items' => $items, 'courses' => $courses );
			}
			$revision = self::revision( $items, $courses );
			if ( 'read' !== $op && ( $input['revision'] ?? '' ) !== $revision ) {
				return array( 'status' => 409, 'error' => 'Cart or prices changed. Reload to review.' );
			}
			$before = $items;
			if ( 'add' === $op ) {
				$keys = array_unique( explode( ',', $key ) );
				if ( array_diff( $keys, array_keys( $courses ) ) ) {
					return $invalid;
				}
				foreach ( $keys as $course ) {
					// A repeated add must never acknowledge a changed price.
					$items[ $course ] = $items[ $course ] ?? $courses[ $course ]['amount_minor'];
				}
			} elseif ( 'remove' === $op ) {
				unset( $items[ $key ] );
			} elseif ( 'accept' === $op ) {
				foreach ( $items as $course => $amount ) {
					if ( ! isset( $courses[ $course ] ) ) {
						return $invalid;
					}
					$items[ $course ] = $courses[ $course ]['amount_minor'];
				}
			}
			$total = 0;
			$changed = false;
			foreach ( $items as $course => $amount ) {
				$current = $courses[ $course ]['amount_minor'] ?? null;
				if ( null === $current || $current > PHP_INT_MAX - $total ) {
					$total = null;
					break;
				}
				$changed = $changed || $amount !== $current;
				$total += $current;
			}
			if ( $items !== $before && ! set_transient( $id, $items, max( 1, $expires - time() ) ) ) {
				return array( 'status' => 503, 'error' => 'Could not save cart. Reload and try again.' );
			}
			if ( is_user_logged_in() ) {
				$user = wp_get_current_user();
				$email = sanitize_email( $user->user_email );
				$result = array();
				if ( ! Account::customer( $user ) ) {
					$result = array_fill_keys( array_keys( $items ), 'review' );
				} elseif ( $items && ! $changed && null !== $total ) {
					$result = Account::course_states( array_keys( $items ), 'checkout' === $op );
				}
				$student = array(
					'verified' => true,
					'email' => $email,
					'courses' => $result,
					'message' => Account::customer( $user ) ? '' : 'staff',
					'profile' => Account::customer( $user ) && Profile::complete( (int) $user->ID ),
				);
				if ( 'checkout' === $op ) {
					$payable = array();
					$blocked = false;
					foreach ( array_keys( $items ) as $course ) {
						if ( 'eligible' === ( $result[ $course ] ?? null ) ) {
							$payable[] = $course;
						} elseif ( 'owned' !== ( $result[ $course ] ?? null ) ) {
							$blocked = true;
						}
					}
					if ( ! $student['profile'] ) {
						// Contact details and Terms acceptance come before any course is reserved.
						$student['message'] = Account::customer( $user ) ? 'profile' : 'staff';
					} elseif ( $changed || null === $total ) {
						$student['message'] = 'stale';
					} elseif ( $blocked ) {
						$student['message'] = 'review';
					} elseif ( count( $payable ) !== count( $items ) ) {
						$student['message'] = 'remove_owned';
					} elseif ( ! $payable ) {
						$student['message'] = 'nothing_payable';
					} else {
						$student['message'] = Verification::reserve_courses( $email, $payable, $id ) ? 'reserved' : 'busy';
					}
				}
			} else {
				$student = array( 'verified' => false, 'courses' => array(), 'message' => '' );
			}
			$payable_items = array();
			$payable_total = 0;
			foreach ( $items as $course => $amount ) {
				$current = $courses[ $course ]['amount_minor'] ?? null;
				$state = $student['courses'][ $course ] ?? null;
				if ( null !== $current && 'owned' !== $state && 'eligible' === $state ) {
					$payable_items[ $course ] = $current;
					if ( $payable_total > PHP_INT_MAX - $current ) {
						$payable_total = null;
						break;
					}
					$payable_total += $current;
				}
			}
			if ( empty( $student['courses'] ) ) {
				$payable_items = array();
				$payable_total = 0;
			}
			if ( 'checkout' === $op ) {
				if ( 'reserved' !== ( $student['message'] ?? '' ) ) {
					return array(
						'student' => $student, 'remaining' => 0, 'csrf' => $csrf, 'revision' => self::revision( $items, $courses ),
						'courses' => $courses, 'items' => $items, 'currency' => 'INR', 'changed' => $changed, 'total_minor' => $total,
						'payable_items' => $payable_items, 'payable_total_minor' => $payable_total,
						'summary' => Catalogue::totals( array_keys( $items ), $courses ),
						'payable_summary' => Catalogue::totals( array_keys( $payable_items ), $courses ),
						'status' => 409,
					);
				}
				$issued = Checkout::issue( $id, $payable_items, $payable_total, $email, get_current_user_id() );
				if ( is_string( $issued ) ) {
					$student['message'] = $issued;
				} else {
					$student['checkout'] = $issued['redirect'];
				}
			}
			return array(
				'student' => $student,
				'remaining' => 0, 'csrf' => $csrf, 'revision' => self::revision( $items, $courses ),
				'courses' => $courses, 'items' => $items, 'currency' => 'INR',
				'changed' => $changed, 'total_minor' => $total,
				'payable_items' => $payable_items, 'payable_total_minor' => $payable_total,
				'summary' => Catalogue::totals( array_keys( $items ), $courses ),
				'payable_summary' => Catalogue::totals( array_keys( $payable_items ), $courses ),
			);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function revision( array $items, array $courses ): string {
		return hash( 'sha256', serialize( array( $items, $courses ) ) );
	}
}
