<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Operations {
	private const ERRORS = array(
		'credential'   => 'The server credential is missing or invalid.',
		'unauthorized' => 'HighLevel authentication failed.',
		'forbidden'    => 'HighLevel denied access. Check location and scopes.',
		'missing'      => 'HighLevel could not find the requested resource.',
		'transport'    => 'Connection failed or timed out.',
		'limited'      => 'Rate limit reached. Try again later.',
		'unavailable'  => 'HighLevel is temporarily unavailable.',
		'pagination'   => 'Inconsistent catalogue pages. Refresh again.',
		'malformed'    => 'HighLevel returned an invalid response.',
		'mismatch'     => 'The returned location does not match.',
		'configuration' => 'Save both identifiers before refreshing.',
		'invalid'      => 'Check the identifiers, course post and verified CRM value.',
		'duplicate'    => 'A key, payment ID, CRM value or post is already mapped.',
		'write_failed' => 'WordPress could not save the changes.',
		'save_failed'  => 'WordPress could not save the settings.',
		'conflict'     => 'Another operation changed the data or is running. Reload before retrying.',
		'confirm'      => 'Explicit confirmation is required.',
		'blocked'      => 'Access denied.',
	);

	public static function message( string $code ): string {
		return self::ERRORS[ $code ] ?? 'Request failed. Check configuration and retry.';
	}

	public static function revision(): string {
		return hash( 'sha256', serialize( array( Config::ids(), Mappings::all() ) ) );
	}

	// Serialize admin operations per WordPress site. Fail closed if advisory locks are unavailable.
	public static function locked( string $revision, callable $work ) {
		global $wpdb;
		$lock = 'oac_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return 'conflict';
		}
		try {
			// Drop request-local option values read before the lock was acquired.
			foreach ( array( 'notoptions', Config::OPTION ) as $key ) {
				wp_cache_delete( $key, 'options' );
			}
			wp_cache_delete( Mappings::option(), 'options' );
			if ( ! hash_equals( self::revision(), $revision ) ) {
				return 'conflict';
			}
			return $work();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function key(): string {
		return 'oac_status_' . hash( 'sha256', serialize( Config::ids() ) );
	}

	public static function record( string $operation, string $result ): void {
		$history = get_option( self::key(), array() );
		$now = time();
		$ok = in_array( $result, array( 'connected', 'refreshed' ), true );
		$history[ $operation ] = array(
			'at' => $now,
			'success' => $ok,
			'lastSuccess' => $ok ? $now : ( $history[ $operation ]['lastSuccess'] ?? null ),
			'error' => $ok ? null : self::message( $result ),
		);
		update_option( self::key(), $history, false );
	}

	public static function diagnostics( array $data ): array {
		global $wp_version;
		$history = get_option( self::key(), array() );
		$ids = Config::ids();
		$time = $data['time'] ?? null;
		$last = $time ?? $history['refresh']['lastSuccess'] ?? null;
		$state = $time ? 'Current' : 'Unavailable';
		$sync = isset( $history['refresh'] ) ? ( $history['refresh']['success'] ? 'Successful' : 'Failed' ) : 'Not attempted';
		return array(
			'version' => VERSION,
			'wordpress' => $wp_version,
			'php' => PHP_VERSION,
			'environment' => wp_get_environment_type(),
			'credential' => GHL_API::configured(),
			'location' => '' !== $ids['location_id'],
			'store' => '' !== $ids['store_id'],
			'connection' => $history['connection'] ?? null,
			'refresh' => $history['refresh'] ?? null,
			'lastRefresh' => $last,
			'cache' => $state,
			'remaining' => 0,
			'syncStatus' => $sync,
		);
	}
}
