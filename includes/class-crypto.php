<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Encryption at rest for Zoom credentials and joining details (AES-256-GCM, OpenSSL).
 *
 * The key is the constant OAC_ZOOM_ENCRYPTION_KEY in wp-config.php, so it is not in the database:
 * a copy of the database alone does not reveal the secrets. Values look like "oacenc:v1:<base64>".
 */
final class Crypto {
	private const PREFIX = 'oacenc:v1:';
	private const CIPHER = 'aes-256-gcm';

	/** Whether a usable key is configured (at least 32 characters) and OpenSSL supports the cipher. */
	public static function ready(): bool {
		return null !== self::key();
	}

	private static function key(): ?string {
		if ( ! defined( 'OAC_ZOOM_ENCRYPTION_KEY' ) || ! is_string( OAC_ZOOM_ENCRYPTION_KEY ) || strlen( OAC_ZOOM_ENCRYPTION_KEY ) < 32
			|| ! function_exists( 'openssl_encrypt' ) || ! in_array( self::CIPHER, openssl_get_cipher_methods(), true ) ) {
			return null;
		}
		// Derive a fixed-length key; the label keeps it apart from any other use of the same constant.
		return hash_hmac( 'sha256', 'oac-commerce zoom v1', OAC_ZOOM_ENCRYPTION_KEY, true );
	}

	public static function is_encrypted( $value ): bool {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	/** Encrypt a string. Returns null when no key is configured (callers must then refuse to store secrets). */
	public static function encrypt( string $plain ): ?string {
		$key = self::key();
		if ( null === $key ) {
			return null;
		}
		$iv = random_bytes( 12 );
		$tag = '';
		$cipher = openssl_encrypt( $plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, self::PREFIX, 16 );
		if ( false === $cipher || 16 !== strlen( $tag ) ) {
			return null;
		}
		return self::PREFIX . base64_encode( $iv . $tag . $cipher );
	}

	/** Decrypt a value made by encrypt(). Returns null when it was tampered with or the key changed. */
	public static function decrypt( $value ): ?string {
		$key = self::key();
		if ( null === $key || ! self::is_encrypted( $value ) ) {
			return null;
		}
		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) < 28 ) {
			return null;
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), self::PREFIX );
		return false === $plain ? null : $plain;
	}
}
