<?php
/**
 * Cifrado de secretos en reposo (libsodium secretbox).
 *
 * La clave se deriva de las salts de WordPress: si se rotan, los secretos
 * guardados dejan de poder descifrarse y hay que reingresarlos.
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class Crypto {

	private const PREFIX = 'bkp1:';

	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) . '|bkp', true );
	}

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * @return string Texto plano, o '' si el valor está vacío/ilegible.
	 */
	public static function decrypt( string $stored ): string {
		if ( '' === $stored || 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}

	public static function is_encrypted( string $value ): bool {
		return 0 === strpos( $value, self::PREFIX );
	}

	/** Pista visible de un secreto (últimos 4 caracteres). */
	public static function hint( string $plain ): string {
		$len = strlen( $plain );
		if ( 0 === $len ) {
			return '';
		}
		return '••••' . substr( $plain, -min( 4, $len ) );
	}
}
