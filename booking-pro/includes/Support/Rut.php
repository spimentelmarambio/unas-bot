<?php
/**
 * RUT chileno: normalización, validación (módulo 11) y formato.
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class Rut {

	/**
	 * Devuelve el RUT en forma canónica "12345678-5" o '' si es estructuralmente inválido.
	 * No verifica el dígito (ver is_valid()).
	 */
	public static function normalize( string $rut ): string {
		$clean = strtoupper( preg_replace( '/[^0-9kK]/', '', $rut ) ?? '' );
		if ( strlen( $clean ) < 2 || strlen( $clean ) > 9 ) {
			return '';
		}
		$body = substr( $clean, 0, -1 );
		$dv   = substr( $clean, -1 );
		if ( ! ctype_digit( $body ) ) {
			return '';
		}
		$body = ltrim( $body, '0' );
		if ( '' === $body ) {
			return '';
		}
		return $body . '-' . $dv;
	}

	/** Calcula el dígito verificador para el cuerpo numérico. */
	public static function check_digit( string $body ): string {
		$sum    = 0;
		$factor = 2;
		for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
			$sum   += (int) $body[ $i ] * $factor;
			$factor = 7 === $factor ? 2 : $factor + 1;
		}
		$rest = 11 - ( $sum % 11 );
		if ( 11 === $rest ) {
			return '0';
		}
		if ( 10 === $rest ) {
			return 'K';
		}
		return (string) $rest;
	}

	public static function is_valid( string $rut ): bool {
		$norm = self::normalize( $rut );
		if ( '' === $norm ) {
			return false;
		}
		[ $body, $dv ] = explode( '-', $norm );
		return self::check_digit( $body ) === $dv;
	}

	/** "12345678-5" => "12.345.678-5". */
	public static function format( string $rut ): string {
		$norm = self::normalize( $rut );
		if ( '' === $norm ) {
			return $rut;
		}
		[ $body, $dv ] = explode( '-', $norm );
		return number_format( (int) $body, 0, '', '.' ) . '-' . $dv;
	}
}
