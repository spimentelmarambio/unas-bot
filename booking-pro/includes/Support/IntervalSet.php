<?php
/**
 * Álgebra de intervalos [inicio, fin) sobre timestamps enteros.
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class IntervalSet {

	/**
	 * Ordena y fusiona intervalos solapados o contiguos.
	 *
	 * @param array<int,array{0:int,1:int}> $intervals
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function merge( array $intervals ): array {
		$valid = array();
		foreach ( $intervals as $iv ) {
			if ( $iv[1] > $iv[0] ) {
				$valid[] = array( (int) $iv[0], (int) $iv[1] );
			}
		}
		usort( $valid, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$out = array();
		foreach ( $valid as $iv ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $iv[0] <= $out[ $last ][1] ) {
				$out[ $last ][1] = max( $out[ $last ][1], $iv[1] );
			} else {
				$out[] = $iv;
			}
		}
		return $out;
	}

	/**
	 * $base menos $remove.
	 *
	 * @param array<int,array{0:int,1:int}> $base
	 * @param array<int,array{0:int,1:int}> $remove
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function subtract( array $base, array $remove ): array {
		$base   = self::merge( $base );
		$remove = self::merge( $remove );
		$out    = array();
		foreach ( $base as $iv ) {
			$cur_start = $iv[0];
			$cur_end   = $iv[1];
			foreach ( $remove as $r ) {
				if ( $r[1] <= $cur_start ) {
					continue;
				}
				if ( $r[0] >= $cur_end ) {
					break;
				}
				if ( $r[0] > $cur_start ) {
					$out[] = array( $cur_start, $r[0] );
				}
				$cur_start = max( $cur_start, $r[1] );
				if ( $cur_start >= $cur_end ) {
					break;
				}
			}
			if ( $cur_start < $cur_end ) {
				$out[] = array( $cur_start, $cur_end );
			}
		}
		return $out;
	}

	/**
	 * ¿Algún intervalo (ya fusionado) contiene completamente [start, end]?
	 *
	 * @param array<int,array{0:int,1:int}> $merged
	 */
	public static function contains( array $merged, int $start, int $end ): bool {
		foreach ( $merged as $iv ) {
			if ( $iv[0] <= $start && $iv[1] >= $end ) {
				return true;
			}
			if ( $iv[0] > $start ) {
				break;
			}
		}
		return false;
	}

	public static function overlaps( int $a_start, int $a_end, int $b_start, int $b_end ): bool {
		return $a_start < $b_end && $a_end > $b_start;
	}

	/** Suma de segundos cubiertos por los intervalos fusionados. */
	public static function total( array $intervals ): int {
		$sum = 0;
		foreach ( self::merge( $intervals ) as $iv ) {
			$sum += $iv[1] - $iv[0];
		}
		return $sum;
	}
}
