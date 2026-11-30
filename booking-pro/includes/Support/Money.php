<?php
/**
 * Formato y redondeo de montos.
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class Money {

	/** Decimales por moneda (CLP no tiene decimales). */
	public static function decimals( string $currency ): int {
		return 'CLP' === strtoupper( $currency ) ? 0 : 2;
	}

	public static function round( float $amount, string $currency ): float {
		return round( $amount, self::decimals( $currency ) );
	}

	/** Formato legible en es-CL: $12.990 · US$ 12,50 · € 12,50. */
	public static function format( float $amount, string $currency = 'CLP' ): string {
		$currency = strtoupper( $currency );
		$dec      = self::decimals( $currency );
		$num      = number_format( $amount, $dec, ',', '.' );
		switch ( $currency ) {
			case 'CLP':
				return '$' . $num;
			case 'USD':
				return 'US$ ' . $num;
			case 'EUR':
				return '€ ' . $num;
			default:
				return $currency . ' ' . $num;
		}
	}

	/** Descuento porcentual/fijo sobre un monto, sin pasar de 0. */
	public static function discount( float $amount, string $type, float $value, ?float $cap = null ): float {
		$disc = 'percent' === $type ? $amount * ( min( 100.0, max( 0.0, $value ) ) / 100 ) : max( 0.0, $value );
		if ( null !== $cap && $cap > 0 ) {
			$disc = min( $disc, $cap );
		}
		return min( $amount, $disc );
	}
}
