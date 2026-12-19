<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Rest {
	public const NS = 'oac-commerce/v1';

	public static function register(): void {
		Payment_Webhook::register();
		Enrolment_Processor::register_routes();
		$paths = array(
			'settings' => array( 'GET', 'PUT' ),
			'connection' => array( 'POST' ),
			'catalogue' => array( 'GET' ),
			'catalogue/refresh' => array( 'POST' ),
			'mappings' => array( 'GET', 'POST' ),
			'mappings/(?P<key>[a-z][a-z0-9_-]{0,63})' => array( 'PUT', 'DELETE' ),
			'posts' => array( 'GET' ),
			'diagnostics' => array( 'GET' ),
			'diagnostics/payment/clear' => array( 'POST' ),
			'overview' => array( 'GET' ),
		);
		foreach ( $paths as $path => $methods ) {
			foreach ( $methods as $method ) {
				register_rest_route( self::NS, '/' . $path, array(
					'methods' => $method,
					'permission_callback' => array( self::class, 'permission' ),
					'callback' => static function ( $request ) use ( $path, $method ) {
						return self::dispatch( $request, $path, $method );
					},
				) );
			}
		}
	}

	private static function error( string $code, int $status ) {
		return new \WP_Error( 'oac_' . $code, Operations::message( $code ), array( 'status' => $status ) );
	}

	public static function permission( $request ) {
		$user = get_current_user_id();
		if ( ! $user || $user !== wp_validate_auth_cookie( '', 'logged_in' ) ) {
			return self::error( 'blocked', 401 );
		}
		if ( ! current_user_can( 'manage_options' ) || ! Config::active()
			|| ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ) ?? '', 'wp_rest' ) ) {
			return self::error( 'blocked', 403 );
		}
		return true;
	}

	private static function dispatch( $request, string $path, string $method ) {
		if ( 'GET' === $method ) {
			if ( 'posts' === $path ) {
				$q = $request->get_query_params()['search'] ?? '';
				if ( ! is_string( $q ) || strlen( $q ) > 150 ) {
					return self::error( 'invalid', 400 );
				}
				$posts = get_posts( array(
					'post_type' => 'course', 'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ), 'posts_per_page' => 30,
					's' => sanitize_text_field( $q ), 'orderby' => 'title', 'order' => 'ASC',
				) );
				return array_map( static function ( $post ) {
					return array( 'value' => (string) $post->ID, 'label' => wp_strip_all_tags( $post->post_title ) . ' (#' . $post->ID . ')' );
				}, $posts );
			}
			return self::snapshot( $path );
		}

		$body = $request->get_json_params();
		$key = $request->get_url_params()['key'] ?? '';
		if ( ! is_array( $body ) || ! is_string( $body['revision'] ?? null )
			|| ! preg_match( '/^[0-9a-f]{64}$/D', $body['revision'] ) ) {
			return self::error( 'invalid', 400 );
		}
		$allowed = array( 'revision' );
		if ( 'settings' === $path ) {
			$allowed[] = 'ids';
			$allowed[] = 'checkout_url';
		} elseif ( 0 === strpos( $path, 'mappings' ) ) {
			$allowed[] = 'confirmed';
			if ( 'DELETE' !== $method ) {
				$allowed[] = 'mapping';
			}
		}
		if ( array_diff( array_keys( $body ), $allowed )
			|| ( array_key_exists( 'confirmed', $body ) && ! is_bool( $body['confirmed'] ) ) ) {
			return self::error( 'invalid', 400 );
		}
		if ( 'diagnostics/payment/clear' === $path ) {
			if ( ! hash_equals( Operations::revision(), $body['revision'] ) ) {
				return self::error( 'conflict', 409 );
			}
			return Payment_Webhook::clear() ? array( 'result' => 'cleared' ) : self::error( 'write_failed', 503 );
		}
		$result = Operations::locked( $body['revision'], static function () use ( $path, $method, $body, $key ) {
			if ( 'settings' === $path ) {
				$ids = $body['ids'] ?? null;
				if ( ! is_array( $ids ) || array_diff_key( $ids, Config::ids() ) ) {
					return 'invalid';
				}
				if ( array_key_exists( 'checkout_url', $body ) ) {
					$checkout = Config::save_checkout_url( is_string( $body['checkout_url'] ) ? $body['checkout_url'] : '' );
					if ( 'saved' !== $checkout ) {
						return $checkout;
					}
				}
				return Config::save( $ids );
			}
			if ( 'connection' === $path ) {
				$code = GHL_API::test_location();
				Operations::record( 'connection', $code );
				return $code;
			}
			if ( 'catalogue/refresh' === $path ) {
				$data = Catalogue::read( true );
				$code = $data['error'] ?? 'refreshed';
				Operations::record( 'refresh', $code );
				return $code;
			}
			$remove = 'DELETE' === $method;
			$row = $body['mapping'] ?? array();
			if ( ! $remove && ( ! is_array( $row ) || ! is_bool( $row['enabled'] ?? null )
				|| array_diff_key( $row, Mappings::LABELS + array( 'enabled' => true ) ) ) ) {
				return 'invalid';
			}
			if ( ( $remove || $row['enabled'] ) && true !== ( $body['confirmed'] ?? null ) ) {
				return 'confirm';
			}
			if ( ! $remove ) {
				$row['enabled'] = $row['enabled'] ? '1' : '0';
			}
			return Mappings::change( $key, $row, $remove );
		} );
		if ( in_array( $result, array( 'saved', 'connected', 'refreshed' ), true ) ) {
			return array( 'result' => $result );
		}
		$status = array( 'invalid' => 400, 'confirm' => 400, 'configuration' => 400, 'duplicate' => 409,
			'conflict' => 409, 'blocked' => 403, 'limited' => 429, 'write_failed' => 500, 'save_failed' => 500 );
		return self::error( $result, $status[ $result ] ?? 502 );
	}

	private static function snapshot( string $path ): array {
		$data = Catalogue::read();
		$rows = Mappings::all();
		$out = array( 'revision' => Operations::revision(), 'status' => Operations::diagnostics( $data ) );
		if ( 'settings' === $path ) {
			$out['ids'] = Config::ids();
			$out['checkout_url'] = Config::checkout_url();
		} elseif ( 'diagnostics' === $path ) {
			$out['paymentWebhook'] = Payment_Webhook::diagnostics();
			$out['checkout_url'] = Config::checkout_url();
		} elseif ( 'overview' === $path ) {
			$out['total'] = count( $rows );
			$out['incomplete'] = count( array_filter( $rows, static function ( $row ) {
				return empty( $row['enum'] ) || ! Mappings::valid( $row );
			} ) );
			$out['enabled'] = count( array_filter( array_column( $rows, 'enabled' ) ) );
			$out['eligible'] = isset( $data['time'] ) ? count( $data['courses'] ) : null;
		} elseif ( 'catalogue' === $path || 'mappings' === $path ) {
			$out['rows'] = array();
			foreach ( $rows as $key => $row ) {
				$post = $row['post'];
				$title = $post && 'course' === get_post_type( (int) $post ) && in_array( get_post_status( (int) $post ), array( 'publish', 'draft', 'pending', 'future', 'private' ), true )
					? wp_strip_all_tags( get_the_title( (int) $post ) ) . ' (#' . $post . ')' : '';
				$image = $title && function_exists( 'get_the_post_thumbnail_url' ) ? get_the_post_thumbnail_url( (int) $post, 'thumbnail' ) : false;
				$out['rows'][] = array(
					'thumbnail' => $image && wp_parse_url( $image, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ? esc_url_raw( $image, array( 'https' ) ) : null,
					'mapping' => array_intersect_key( $row, Mappings::LABELS + array( 'enabled' => true ) ),
					'editUrl' => $title && current_user_can( 'edit_post', (int) $post ) ? get_edit_post_link( (int) $post, 'raw' ) : null,
					'productName' => get_option( Catalogue::option(), array() )['products'][ $row['product'] ]['name'] ?? '',
					'postTitle' => $title ? $title . ' · ' . get_post_status( (int) $post ) : '', 'quote' => $data['preview'][ $key ] ?? null,
					'eligible' => isset( $data['courses'][ $key ] ),
				);
			}
		}
		return $out;
	}
}
