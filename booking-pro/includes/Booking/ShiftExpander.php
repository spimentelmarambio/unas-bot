<?php
/**
 * Convierte horarios semanales locales en intervalos UTC para un rango de fechas.
 * Usa la zona IANA de la sucursal, por lo que respeta cambios de horario de verano.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Support\IntervalSet;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class ShiftExpander {

	/**
	 * @param array<int,array<string,mixed>> $rows  [{weekday 1-7 (ISO), start_time 'HH:MM', end_time 'HH:MM'}]
	 * @param string                         $from  Fecha local inicial 'Y-m-d' (inclusive).
	 * @param string                         $to    Fecha local final 'Y-m-d' (inclusive).
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function expand( array $rows, string $tz, string $from, string $to ): array {
		$by_day = array();
		foreach ( $rows as $r ) {
			$by_day[ (int) $r['weekday'] ][] = array( (string) $r['start_time'], (string) $r['end_time'] );
		}
		$out = array();
		foreach ( Tz::dates_between( $from, $to ) as $date ) {
			$wd = (int) ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->format( 'N' );
			foreach ( $by_day[ $wd ] ?? array() as $range ) {
				$start = Tz::local_to_ts( $date, $range[0], $tz );
				$end   = Tz::local_to_ts( $date, $range[1], $tz );
				if ( $start > 0 && $end > $start ) {
					$out[] = array( $start, $end );
				}
			}
		}
		return IntervalSet::merge( $out );
	}
}
