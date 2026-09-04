<?php
/**
 * At-rest encryption for OAuth credentials and tokens.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts/decrypts secrets with a key derived from the WordPress salts.
 *
 * Sodium (XSalsa20-Poly1305) is preferred; OpenSSL AES-256-GCM is the fallback.
 * Ciphertexts are self-describing so the algorithm can change without breaking
 * previously stored values.
 */
class M365OM_Crypto {

	const PREFIX_SODIUM  = 'm365om.s1.';
	const PREFIX_OPENSSL = 'm365om.o1.';

	/**
	 * Whether any supported cipher is available on this server.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return self::has_sodium() || self::has_openssl();
	}

	/**
	 * Human readable name of the cipher that will actually be used.
	 *
	 * @return string
	 */
	public static function backend(): string {
		if ( self::has_sodium() ) {
			return __( 'Sodium (XSalsa20-Poly1305)', 'microsoft-365-oauth-mailer' );
		}

		if ( self::has_openssl() ) {
			return __( 'OpenSSL (AES-256-GCM)', 'microsoft-365-oauth-mailer' );
		}

		return __( 'None available', 'microsoft-365-oauth-mailer' );
	}

	/**
	 * Sodium availability.
	 *
	 * @return bool
	 */
	private static function has_sodium(): bool {
		return function_exists( 'sodium_crypto_secretbox' )
			&& function_exists( 'sodium_crypto_secretbox_open' )
			&& defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' );
	}

	/**
	 * OpenSSL availability (GCM requires PHP 7.1+/OpenSSL 1.0.1+).
	 *
	 * @return bool
	 */
	private static function has_openssl(): bool {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'openssl_decrypt' )
			&& in_array( 'aes-256-gcm', array_map( 'strtolower', (array) openssl_get_cipher_methods() ), true );
	}

	/**
	 * Derive a 32 byte key from the site's auth salts.
	 *
	 * Rotating the WordPress salts intentionally invalidates stored tokens,
	 * which then simply requires reconnecting Microsoft 365.
	 *
	 * @return string Raw 32 byte key.
	 */
	private static function key(): string {
		$material = wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) . '|m365om';

		return hash( 'sha256', $material, true );
	}

	/**
	 * Encrypt a value for storage.
	 *
	 * @param string $plaintext Value to protect.
	 * @return string|false Portable ciphertext, or false on failure.
	 */
	public static function encrypt( string $plaintext ) {
		if ( '' === $plaintext ) {
			return '';
		}

		try {
			if ( self::has_sodium() ) {
				$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, self::key() );

				return self::PREFIX_SODIUM . base64_encode( $nonce . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}

			if ( self::has_openssl() ) {
				$iv         = random_bytes( 12 );
				$tag        = '';
				$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16 );

				if ( false === $ciphertext ) {
					return false;
				}

				return self::PREFIX_OPENSSL . base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		} catch ( Exception $e ) {
			M365OM_Logger::log( 'Encryption failed: ' . $e->getMessage() );

			return false;
		}

		M365OM_Logger::log( 'Encryption unavailable: neither Sodium nor OpenSSL AES-256-GCM is present.' );

		return false;
	}

	/**
	 * Decrypt a stored value.
	 *
	 * @param string $payload Stored ciphertext.
	 * @return string|false Plaintext, or false when it cannot be decrypted.
	 */
	public static function decrypt( string $payload ) {
		if ( '' === $payload ) {
			return '';
		}

		try {
			if ( str_starts_with( $payload, self::PREFIX_SODIUM ) ) {
				if ( ! self::has_sodium() ) {
					return false;
				}

				$raw = base64_decode( substr( $payload, strlen( self::PREFIX_SODIUM ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

				if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
					return false;
				}

				$nonce      = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$ciphertext = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

				return sodium_crypto_secretbox_open( $ciphertext, $nonce, self::key() );
			}

			if ( str_starts_with( $payload, self::PREFIX_OPENSSL ) ) {
				if ( ! self::has_openssl() ) {
					return false;
				}

				$raw = base64_decode( substr( $payload, strlen( self::PREFIX_OPENSSL ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

				if ( false === $raw || strlen( $raw ) <= 28 ) {
					return false;
				}

				$iv         = substr( $raw, 0, 12 );
				$tag        = substr( $raw, 12, 16 );
				$ciphertext = substr( $raw, 28 );

				return openssl_decrypt( $ciphertext, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
			}
		} catch ( Exception $e ) {
			M365OM_Logger::log( 'Decryption failed.' );

			return false;
		}

		// Unknown format: refuse rather than returning attacker-controlled bytes.
		return false;
	}
}
