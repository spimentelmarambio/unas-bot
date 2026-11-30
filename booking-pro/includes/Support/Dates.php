<?php
/**
 * Formato de fechas legibles, independiente de la configuración de idioma del sitio
 * (los nombres pasan por i18n para que se puedan traducir).
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class Dates {

	/** @return string[] índice 1 (lunes) … 7 (domingo) */
	private static function days(): array {
		return array(
			1 => __( 'lunes', 'booking-pro' ),
			2 => __( 'martes', 'booking-pro' ),
			3 => __( 'miércoles', 'booking-pro' ),
			4 => __( 'jueves', 'booking-pro' ),
			5 => __( 'viernes', 'booking-pro' ),
			6 => __( 'sábado', 'booking-pro' ),
			7 => __( 'domingo', 'booking-pro' ),
		);
	}

	/** @return string[] índice 1…12 */
	private static function months(): array {
		return array(
			1  => __( 'enero', 'booking-pro' ),
			2  => __( 'febrero', 'booking-pro' ),
			3  => __( 'marzo', 'booking-pro' ),
			4  => __( 'abril', 'booking-pro' ),
			5  => __( 'mayo', 'booking-pro' ),
			6  => __( 'junio', 'booking-pro' ),
			7  => __( 'julio', 'booking-pro' ),
			8  => __( 'agosto', 'booking-pro' ),
			9  => __( 'septiembre', 'booking-pro' ),
			10 => __( 'octubre', 'booking-pro' ),
			11 => __( 'noviembre', 'booking-pro' ),
			12 => __( 'diciembre', 'booking-pro' ),
		);
	}

	/** "martes 3 de diciembre de 2030" */
	public static function long( int $ts, string $tz ): string {
		$d = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( Tz::zone( $tz ) );
		return sprintf(
			/* translators: 1: weekday, 2: day number, 3: month name, 4: year */
			__( '%1$s %2$d de %3$s de %4$d', 'booking-pro' ),
			self::days()[ (int) $d->format( 'N' ) ],
			(int) $d->format( 'j' ),
			self::months()[ (int) $d->format( 'n' ) ],
			(int) $d->format( 'Y' )
		);
	}

	/** "03/12/2030" */
	public static function short( int $ts, string $tz ): string {
		return Tz::format( $ts, $tz, 'd/m/Y' );
	}

	public static function time( int $ts, string $tz ): string {
		return Tz::format( $ts, $tz, 'H:i' );
	}
}
