<?php
/**
 * Tokens de acceso sin estado (HMAC), para enlaces de gestión, comprobantes y estado.
 *
 * No se guarda nada en BD: se recalculan con las salts del sitio, por lo que los
 * recordatorios futuros pueden regenerar el enlace sin almacenar el secreto.
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	public static function make( string $purpose, string ...$parts ): string {
		$data = $purpose . '|' . implode( '|', $parts );
		return substr( hash_hmac( 'sha256', $data, wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function check( string $given, string $purpose, string ...$parts ): bool {
		return '' !== $given && hash_equals( self::make( $purpose, ...$parts ), $given );
	}

	/** Token de acceso a una reserva (gestión, confirmación, .ics). */
	public static function booking( array $booking ): string {
		return self::make( 'booking', (string) $booking['id'], (string) $booking['code'] );
	}

	public static function booking_ok( array $booking, string $given ): bool {
		return self::check( $given, 'booking', (string) $booking['id'], (string) $booking['code'] );
	}

	/** Token del comprobante de un pago. */
	public static function receipt( array $payment ): string {
		return self::make( 'receipt', (string) $payment['id'], (string) $payment['buy_order'] );
	}

	public static function receipt_ok( array $payment, string $given ): bool {
		return self::check( $given, 'receipt', (string) $payment['id'], (string) $payment['buy_order'] );
	}

	/** Genera un código de reserva legible (sin caracteres ambiguos). */
	public static function booking_code( int $length = 10 ): string {
		$alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
		$max      = strlen( $alphabet ) - 1;
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, $max ) ];
		}
		return $out;
	}
}
