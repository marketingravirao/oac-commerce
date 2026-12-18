<?php
namespace OAC\Commerce;
defined( 'ABSPATH' ) || exit;

trait Enrolment {
	private const ASSOCIATION = '6b1d021f3e74c65a9f0c16a8';

	private static function student_get( string $path, array $params = array() ) {
		$query = $params ? '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) : '';
		$result = self::get( $path . $query, 'v3', true );
		if ( ! is_object( $result ) || isset( $result->error ) || false === ( $result->success ?? true ) ) {
			throw new \RuntimeException();
		}
		return $result;
	}

	private static function record_ids( string $contact, string $location ): array {
		$ids = array();
		$seen = array();
		$skip = 0;
		$expected = null;
		do {
			$data = self::student_get( '/associations/relations/' . rawurlencode( $contact ), array(
				'locationId' => $location, 'associationIds' => self::ASSOCIATION, 'skip' => $skip, 'limit' => 50,
			) );
			$list = $data->relations ?? null;
			if ( ! is_array( $list ) || count( $list ) > 50 ) {
				throw new \RuntimeException();
			}
			foreach ( $list as $rel ) {
				$id = $rel->secondRecordId ?? null;
				if ( self::ASSOCIATION !== ( $rel->associationId ?? null ) || $contact !== ( $rel->firstRecordId ?? null )
					|| $location !== ( $rel->locationId ?? $location ) || ! is_string( $id ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $id ) ) {
					throw new \RuntimeException();
				}
				$ids[ $id ] = $id;
			}
			$skip += count( $list );
			$total = $data->total ?? null;
			if ( $skip > count( $list ) && $total !== $expected ) {
				throw new \RuntimeException();
			}
			$expected = $total;
			$signature = hash( 'sha256', serialize( $list ) );
			if ( isset( $seen[ $signature ] ) || ( null !== $total && ( ! is_int( $total ) || $total < $skip || ( ! $list && $skip < $total ) ) ) ) {
				throw new \RuntimeException();
			}
			$seen[ $signature ] = true;
		} while ( null === $total ? 50 === count( $list ) : $skip < $total );
		return $ids;
	}

	private static function lms_match( string $product, string $contact, string $location ): bool {
		$params = array( 'locationId' => $location, 'limit' => 50 );
		$seen = array();
		$match = false;
		do {
			$page = self::student_get( '/courses/products/' . rawurlencode( $product ) . '/enrollments', $params );
			if ( ! is_array( $page->enrollments ?? null ) || ! property_exists( $page, 'nextCursor' ) ) {
				throw new \RuntimeException();
			}
			foreach ( $page->enrollments as $entry ) {
				if ( $product !== ( $entry->productId ?? null ) || ! is_string( $entry->contactId ?? null ) || '' === $entry->contactId ) {
					throw new \RuntimeException();
				}
				if ( $entry->contactId === $contact ) {
					if ( $match ) {
						throw new \RuntimeException();
					}
					$match = true;
				}
			}
			$cursor = $page->nextCursor;
			if ( null === $cursor ) {
				break;
			}
			if ( ! is_string( $cursor ) || '' === $cursor || isset( $seen[ $cursor ] ) ) {
				throw new \RuntimeException();
			}
			$seen[ $cursor ] = true;
			$params['cursor'] = $cursor;
		} while ( true );
		return $match;
	}

	private static function active( $props ): bool {
		$date = $props->access_expiration_date ?? '';
		if ( ! is_string( $date ) || ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d))?$/D', $date, $parts )
			|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
			|| 'active' !== strtolower( $props->enrolment_status ?? '' ) || 'paid' !== strtolower( $props->payment_status ?? '' ) ) {
			return false;
		}
		$zone = new \DateTimeZone( 'Asia/Kolkata' );
		$end = ( new \DateTimeImmutable( $date, $zone ) )->setTimezone( $zone );
		return $end->format( 'Y-m-d' ) >= ( new \DateTimeImmutable( 'now', $zone ) )->format( 'Y-m-d' );
	}

	// Called only after proof of mailbox ownership. Never return provider objects.
	public static function eligibility( string $email, array $keys ): array {
		$review = array_fill_keys( $keys, 'review' );
		try {
			$location = Config::ids()['location_id'];
			$rows = Mappings::all();
			foreach ( $keys as $key ) {
				if ( empty( $rows[ $key ]['enabled'] ) || ! Mappings::valid( $rows[ $key ] ) ) {
					return $review;
				}
			}
			$lookup = self::student_get( '/contacts/lookup', array( 'locationId' => $location, 'email' => $email ) );
			$contacts = $lookup->contacts ?? null;
			if ( ! is_array( $contacts ) || count( $contacts ) > 1 || ! empty( $lookup->nextCursor ) || ! empty( $lookup->hasMore ) || ( $lookup->total ?? count( $contacts ) ) !== count( $contacts ) ) {
				return $review;
			}
			if ( ! $contacts ) {
				return array_fill_keys( $keys, 'eligible' );
			}
			$c = $contacts[0];
			$id = $c->id ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $id ) || $location !== ( $c->locationId ?? null )
				|| $email !== strtolower( $c->email ?? '' ) ) {
				return $review;
			}
			$records = array();
			foreach ( self::record_ids( $id, $location ) as $rid ) {
				$r = self::student_get( '/objects/custom_objects.course_enrolments/records/' . rawurlencode( $rid ) )->record ?? null;
				$name = $r->properties->course_name ?? null;
				if ( $rid !== ( $r->id ?? null ) || $location !== ( $r->locationId ?? $location ) || ! is_string( $name )
					|| '' === $name || ! in_array( $name, array_column( $rows, 'enum' ), true ) ) {
					return $review;
				}
				$records[ $name ][] = $r->properties;
			}
			$out = $review;
			foreach ( $keys as $key ) {
				$matches = $records[ $rows[ $key ]['enum'] ] ?? array();
				$lms = self::lms_match( $rows[ $key ]['lms'], $id, $location );
				if ( ! $matches && ! $lms ) {
					$out[ $key ] = 'eligible';
				} elseif ( 1 === count( $matches ) && $lms && self::active( $matches[0] ) ) {
					$out[ $key ] = 'owned';
				}
			}
			return $out;
		} catch ( \Throwable $e ) {
			return $review;
		}
	}

	public static function contact_status( string $email ): string {
		try {
			$location = Config::ids()['location_id'];
			$lookup = self::student_get( '/contacts/lookup', array( 'locationId' => $location, 'email' => $email ) );
			$contacts = $lookup->contacts ?? null;
			if ( ! is_array( $contacts ) || count( $contacts ) > 1
				|| ! empty( $lookup->nextCursor ) || ! empty( $lookup->hasMore )
				|| ( $lookup->total ?? count( $contacts ) ) !== count( $contacts ) ) {
				return 'ambiguous';
			}
			if ( ! $contacts ) {
				return 'new';
			}
			$c = $contacts[0];
			$id = $c->id ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $id )
				|| $location !== ( $c->locationId ?? null )
				|| strtolower( trim( $email ) ) !== strtolower( $c->email ?? '' ) ) {
				return 'ambiguous';
			}
			return 'existing';
		} catch ( \Throwable $e ) {
			return 'ambiguous';
		}
	}

	public static function resolve_contact( string $email ): array {
		try {
			$location = Config::ids()['location_id'];
			$lookup = self::student_get( '/contacts/lookup', array( 'locationId' => $location, 'email' => $email ) );
			$contacts = $lookup->contacts ?? null;
			if ( ! is_array( $contacts ) || count( $contacts ) > 1
				|| ! empty( $lookup->nextCursor ) || ! empty( $lookup->hasMore )
				|| ( $lookup->total ?? count( $contacts ) ) !== count( $contacts ) ) {
				return array( 'status' => 'ambiguous' );
			}
			if ( ! $contacts ) {
				return array( 'status' => 'new' );
			}
			$c = $contacts[0];
			$id = $c->id ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $id )
				|| $location !== ( $c->locationId ?? null )
				|| strtolower( trim( $email ) ) !== strtolower( $c->email ?? '' ) ) {
				return array( 'status' => 'ambiguous' );
			}
			return array( 'status' => 'existing', 'id' => $id );
		} catch ( \Throwable $e ) {
			return array( 'status' => 'ambiguous' );
		}
	}
	// Return only customer-facing fields after checking every row against the verified mailbox.
	public static function orders( string $email, int $page ): ?array {
		$contact = self::resolve_contact( strtolower( trim( $email ) ) );
		if ( 'new' === $contact['status'] ) {
			return array( 'rows' => array(), 'more' => false );
		}
		if ( 'existing' !== $contact['status'] || $page < 1 || $page > 1000 ) {
			return null;
		}
		$location = Config::ids()['location_id'];
		try {
			$response = self::student_get( '/payments/orders', array(
				'altId' => $location, 'altType' => 'location', 'paymentMode' => 'live', 'contactId' => $contact['id'],
				'limit' => 10, 'offset' => 10 * ( $page - 1 ),
			) );
			if ( ! is_array( $response->data ?? null ) || ! is_int( $response->totalCount ?? null )
				|| count( $response->data ) > 10 || $response->totalCount < count( $response->data ) ) {
				return null;
			}
			$rows = array();
			foreach ( $response->data as $order ) {
				if ( ( $order->contactId ?? '' ) !== $contact['id'] || ( $order->altId ?? '' ) !== $location
					|| 'location' !== ( $order->altType ?? '' ) || ( $order->locationId ?? $location ) !== $location
					|| ! preg_match( '/^[a-zA-Z0-9_-]{6,80}$/D', $order->_id ?? '' )
					|| ! preg_match( '/^\d{4}-\d\d-\d\dT/', $order->createdAt ?? '' )
					|| ! preg_match( '/^[a-zA-Z_ -]{1,32}$/D', $order->status ?? '' ) ) {
					return null;
				}
				$amount = $order->amount ?? null;
				$currency = $order->currency ?? '';
				$rows[] = array(
					'reference' => substr( $order->_id, -8 ),
					'date' => ( new \DateTimeImmutable( $order->createdAt ) )->setTimezone( new \DateTimeZone( 'Asia/Kolkata' ) )->format( 'j M Y' ),
					'status' => ucfirst( str_replace( '_', ' ', strtolower( $order->status ) ) ),
					'total' => ( is_int( $amount ) || is_float( $amount ) ) && preg_match( '/^[A-Z]{3}$/D', $currency )
						? $currency . ' ' . number_format( $amount, 2 ) : '—',
				);
			}
			return array( 'rows' => $rows, 'more' => 10 * $page < $response->totalCount );
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
