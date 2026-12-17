<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Mappings {
	public const LABELS = array(
		'key'     => 'Stable course key',
		'name'    => 'Fallback name',
		'product' => 'Payment product ID',
		'price'   => 'Payment price ID',
		'lms'     => 'LMS product ID',
		'offer'   => 'LMS offer ID',
		'duration' => 'Access duration (days)',
		'tag'     => 'Enrolment tag override (optional)',
		'enum'    => 'Verified CRM course value',
		'post'    => 'WordPress course post ID (optional)',
	);

	public static function option(): string {
		return 'oac_courses_' . hash( 'sha256', serialize( Config::ids() ) );
	}

	public static function all(): array {
		$saved = get_option( self::option(), null );
		if ( null !== $saved ) {
			if ( ! is_array( $saved ) ) {
				return array();
			}
			foreach ( $saved as &$row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$row += array( 'duration' => '180', 'tag' => '' );
			}
			unset( $row );
			return $saved;
		}
		$rows = array();
		if ( 'x31fkxV6KjWe48HYdq6S' !== Config::ids()['location_id'] ) {
			return $rows;
		}
		// START.md section 4. No price snapshots or inferred CRM values.
		$seeds = array(
			array( 'predictive', 'Predictive Astrology', '6ae486440a61eed7ee4f28da', '6ae486440a61eed7ee4f28e2', 'cedc34b1-ae7f-49a6-86a7-0653b9768603', '0d522ef2-e794-4cdb-a6b4-08dc73b260bb', '' ),
			array( 'professional', 'Professional Astrologer', '6ae4920612b740aa9cb45ecf', '6ae4920612b740aa9cb45ed7', '7e27c34a-a61b-4461-a195-7da3d8d57f94', '7d604fb7-4116-419e-be7c-ad3d81df0f41', '' ),
			array( 'master', 'Master of Astrology', '6ae49259e14442edb6ead49c', '6ae49259e14442edb6ead4a4', '30216d81-4fdb-40a2-855a-edf4992b348e', '33a769f2-8376-4df8-826f-f3fb91cb89e6', 'master_of_astrology' ),
			array( 'guru', 'Guru of Astrology', '6ae4928562d254c91de9e540', '6ae4928562d254c91de9e548', 'ed7dd132-0055-457a-94d7-ac24dda93db7', '3f1f6753-e98e-446d-bb73-144c1bcaff87', '' ),
		);
		foreach ( $seeds as $seed ) {
			$rows[ $seed[0] ] = array(
				'key' => $seed[0],
				'name' => $seed[1],
				'product' => $seed[2],
				'price' => $seed[3],
				'lms' => $seed[4],
				'offer' => $seed[5],
				'duration' => '180',
				'tag' => 'master' === $seed[0] ? 'oac-enrolled-master-astrologer' : '',
				'enum' => $seed[6],
				'post' => '',
				'enabled' => false,
			);
		}
		return $rows;
	}

	public static function valid( array $row, bool $editing = false ): bool {
		foreach ( self::LABELS as $key => $label ) {
			if ( ! isset( $row[ $key ] ) || ! is_string( $row[ $key ] ) ) {
				return false;
			}
		}
		$uuid = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD';
		return is_bool( $row['enabled'] ?? null )
			&& preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $row['key'] )
			&& '' !== trim( $row['name'] ) && strlen( $row['name'] ) <= 240
			&& preg_match( '/^[a-f0-9]{24}$/D', $row['product'] )
			&& preg_match( '/^[a-f0-9]{24}$/D', $row['price'] )
			&& preg_match( $uuid, $row['lms'] ) && preg_match( $uuid, $row['offer'] )
			&& preg_match( '/^[1-9][0-9]{0,3}$/D', $row['duration'] )
			&& (int) $row['duration'] <= 3650
			&& ( '' === $row['tag'] || preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,99}$/D', $row['tag'] ) )
			&& ( ( ! $row['enabled'] && '' === $row['enum'] ) || preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', $row['enum'] ) )
			&& ( '' === $row['post'] || ( preg_match( '/^[1-9][0-9]*$/D', $row['post'] )
				&& (string) (int) $row['post'] === $row['post'] && 'course' === get_post_type( (int) $row['post'] )
				&& in_array( get_post_status( (int) $row['post'] ), $editing ? array( 'publish', 'draft', 'pending', 'future', 'private' ) : array( 'publish' ), true ) ) );
	}

	public static function effective_tag( array $row ): string {
		if ( is_string( $row['tag'] ?? null ) && '' !== $row['tag'] ) {
			return $row['tag'];
		}
		$key = $row['key'] ?? null;
		return is_string( $key ) && preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $key )
			? 'oac-enrolled-' . $key
			: '';
	}

	public static function change( string $original, array $input, bool $remove = false ): string {
		if ( ! current_user_can( 'manage_options' ) || ! Config::staging() || ! Config::ids()['location_id'] ) {
			return 'blocked';
		}
		$rows = self::all();
		if ( '' !== $original && ! isset( $rows[ $original ] ) ) {
			return 'invalid';
		}
		if ( $remove && '' !== $original ) {
			unset( $rows[ $original ] );
		} else {
			$row = array_intersect_key( $input, self::LABELS );
			$row['enabled'] = '1' === ( $input['enabled'] ?? '' );
			if ( ! self::valid( $row, true ) || ( '' !== $original && $original !== $row['key'] ) ) {
				return 'invalid';
			}
			$row['name'] = sanitize_text_field( $row['name'] );
			if ( '' === $row['name'] ) {
				return 'invalid';
			}
			foreach ( $rows as $key => $other ) {
				if ( $key === $original ) {
					continue;
				}
				foreach ( array( 'key', 'product', 'price', 'tag', 'enum', 'post' ) as $field ) {
					if ( '' !== $row[ $field ] && $row[ $field ] === $other[ $field ] ) {
						return 'duplicate';
					}
				}
			}
			$rows[ $row['key'] ] = $row;
		}
		if ( get_option( self::option() ) !== $rows && ! update_option( self::option(), $rows, false ) ) {
			return 'write_failed';
		}
		return 'saved';
	}
}
