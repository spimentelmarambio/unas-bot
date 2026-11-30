<?php
/**
 * Conversión de fechas entre UTC (almacenamiento) y la zona de cada sucursal.
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class Tz {

	public static function zone( string $tz ): \DateTimeZone {
		if ( '' !== $tz ) {
			try {
				return new \DateTimeZone( $tz );
			} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Cae al valor por defecto.
			}
		}
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
	}

	public static function is_valid( string $tz ): bool {
		return '' !== $tz && in_array( $tz, \DateTimeZone::listIdentifiers(), true );
	}

	/** Timestamp -> "Y-m-d H:i:s" en UTC. */
	public static function to_mysql( int $ts ): string {
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/** "Y-m-d H:i:s" (UTC) -> timestamp. */
	public static function from_mysql( ?string $dt ): int {
		if ( null === $dt || '' === $dt || '0000-00-00 00:00:00' === $dt ) {
			return 0;
		}
		$d = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $dt, new \DateTimeZone( 'UTC' ) );
		return $d ? $d->getTimestamp() : 0;
	}

	/** Fecha y hora locales (en $tz) -> timestamp. Devuelve 0 si el formato es inválido. */
	public static function local_to_ts( string $date, string $time, string $tz ): int {
		$fmt = strlen( $time ) > 5 ? 'Y-m-d H:i:s' : 'Y-m-d H:i';
		$d   = \DateTimeImmutable::createFromFormat( '!' . $fmt, $date . ' ' . $time, self::zone( $tz ) );
		return $d ? $d->getTimestamp() : 0;
	}

	public static function format( int $ts, string $tz, string $format = 'Y-m-d H:i' ): string {
		return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( self::zone( $tz ) )->format( $format );
	}

	/** ISO 8601 en UTC con sufijo Z. */
	public static function iso( int $ts ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	/** RFC 3339 en la zona indicada (para Google Calendar). */
	public static function rfc3339( int $ts, string $tz ): string {
		return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( self::zone( $tz ) )->format( 'c' );
	}

	/**
	 * Lista de fechas locales "Y-m-d" entre dos fechas inclusive.
	 *
	 * @return string[]
	 */
	public static function dates_between( string $from, string $to ): array {
		$out = array();
		$cur = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from, new \DateTimeZone( 'UTC' ) );
		$end = \DateTimeImmutable::createFromFormat( '!Y-m-d', $to, new \DateTimeZone( 'UTC' ) );
		if ( ! $cur || ! $end ) {
			return $out;
		}
		$guard = 0;
		while ( $cur <= $end && $guard++ < 800 ) {
			$out[] = $cur->format( 'Y-m-d' );
			$cur   = $cur->modify( '+1 day' );
		}
		return $out;
	}

	public static function is_date( string $date ): bool {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
		return $d && $d->format( 'Y-m-d' ) === $date;
	}
}
