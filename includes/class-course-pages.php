<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Course_Pages {
	// Only the original importer's exact identifiers are safe for automatic migration.
	private const LEGACY = array(
		'6ae486440a61eed7ee4f28da' => 'predictive-astrologer',
		'6ae4920612b740aa9cb45ecf' => 'professional-astrologer',
		'6ae49259e14442edb6ead49c' => 'master-of-astrology',
		'6ae4928562d254c91de9e540' => 'guru-of-astrology',
	);

	public static function register(): void {
		add_action( 'init', static function () {
			add_filter( 'the_title', static function ( $title, $id = 0 ) {
				if ( $id && 'course' === get_post_type( $id ) ) {
					return self::details( $id )['name'] ?? $title;
				}
				return $title;
			}, 10, 2 );
			add_action( 'add_meta_boxes_course', static function () {
				add_meta_box( 'oac-product', 'OAC Commerce · HighLevel', array( self::class, 'panel' ), 'course', 'normal', 'high' );
			} );
		}, 15 );
	}

	// Run within the catalogue refresh lock. Never rewrite an existing post or publish a draft.
	public static function sync( array $rows, array $products ): ?array {
		$before = $rows;
		$used = array_flip( array_column( $rows, 'post' ) );
		foreach ( $rows as $key => $row ) {
			$product = $row['product'];
			if ( $row['post'] || empty( $products[ $product ]['name'] ) || ! Mappings::valid( $row ) ) {
				continue;
			}
			$meta = array( 'relation' => 'OR', array( 'key' => '_oac_payment_product', 'value' => $product ) );
			if ( isset( self::LEGACY[ $product ] ) ) {
				$meta[] = array( 'key' => '_oac_imported_product', 'value' => self::LEGACY[ $product ] );
			}
			$query = array(
				'post_type' => 'course', 'fields' => 'ids', 'posts_per_page' => 2,
				'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
			);
			$matches = get_posts( $query + array( 'meta_query' => $meta ) );
			if ( $matches ) {
				$id = $matches[0];
				if ( count( $matches ) > 1 || isset( $used[ $id ] ) || 'trash' === get_post_status( $id ) ) {
					continue;
				}
			} else {
				// Leave lookalikes for an administrator to link explicitly.
				$name = $products[ $product ]['name'];
				foreach ( array_unique( array( $name, $row['name'] ) ) as $candidate ) {
					if ( get_posts( $query + array( 'title' => $candidate ) ) ) {
						continue 2;
					}
				}
				$id = wp_insert_post( wp_slash( array(
					'post_type' => 'course', 'post_status' => 'draft', 'post_title' => $name,
					'menu_order' => count( $used ), 'meta_input' => array( '_oac_payment_product' => $product ),
				) ), true );
				if ( is_wp_error( $id ) || ! $id ) {
					return null;
				}
			}
			$used[ $id ] = $key;
			$rows[ $key ]['post'] = (string) $id;
		}
		if ( $rows !== $before && ! update_option( Mappings::option(), $rows, false ) ) {
			return null;
		}
		return $rows;
	}

	public static function linked_ids(): array {
		return Config::staging() ? array_values( array_filter( array_map( 'intval', array_column( Mappings::all(), 'post' ) ) ) ) : array();
	}

	public static function details( int $id ): array {
		if ( ! $id || ! Config::staging() ) {
			return array();
		}
		foreach ( Mappings::all() as $key => $row ) {
			if ( (int) $row['post'] !== $id ) {
				continue;
			}
			$cache = get_option( Catalogue::option(), array() );
			$product = $cache['products'][ $row['product'] ] ?? array();
			$quote = $cache['quotes'][ $row['product'] ][ $row['price'] ] ?? array();
			return $product + $quote + array(
				'key' => $key, 'name' => $row['name'],
				'available' => isset( Catalogue::storefront( $key )[ $key ] ),
			);
		}
		return array();
	}

	public static function panel( $post ): void {
		$data = self::details( $post->ID );
		if ( ! $data ) {
			echo '<p>Link this page in OAC Commerce before accepting purchases.</p>';
		} else {
			$row = Mappings::all()[ $data['key'] ];
			echo '<h3>' . esc_html( $data['name'] ) . '</h3>';
			if ( ! empty( $data['image'] ) ) {
				echo '<img width="160" alt="" src="' . esc_url( $data['image'] ) . '">';
			}
			echo '<p>' . esc_html( $data['description'] ?? '' ) . '</p>';
			echo '<p>' . ( $data['available'] ? 'Available' : 'Purchasing unavailable' ) . '</p>';
			foreach ( array( 'amount_minor' => 'Price', 'compare_minor' => 'Original price' ) as $field => $label ) {
				if ( isset( $data[ $field ] ) ) {
					echo '<p>' . esc_html( $label . ' · ₹' . number_format( $data[ $field ] / 100, 2 ) ) . '</p>';
				}
			}
			if ( current_user_can( 'manage_options' ) ) {
				foreach ( array( 'product', 'price', 'lms', 'offer', 'enum' ) as $field ) {
					echo '<p>' . esc_html( Mappings::LABELS[ $field ] ) . ' <code>' . esc_html( $row[ $field ] ) . '</code></p>';
				}
			}
			echo '<p>The synced name appears on the site. The WordPress title is a local fallback. Use the editor for additional website content.</p>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=oac-courses' ) ) . '">Manage courses and refresh HighLevel data</a>';
		}
	}
}
