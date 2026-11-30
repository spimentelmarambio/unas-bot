<?php
/**
 * Bloqueos, vacaciones y feriados.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class TimeOffRepository extends Repository {

	protected const TABLE = 'time_off';

	protected function fields(): array {
		return array(
			'professional_id' => 'd',
			'branch_id'       => 'd',
			'kind'            => 's',
			'reason'          => 's',
			'start_at'        => 'dt',
			'end_at'          => 'dt',
			'yearly'          => 'd',
			'created_by'      => 'd',
		);
	}

	/**
	 * Bloqueos que afectan a un profesional/sucursal en un rango UTC (incluye los anuales).
	 *
	 * @return array<int,array{0:int,1:int}> intervalos [inicio, fin) en timestamps
	 */
	public function intervals_for( int $professional_id, int $branch_id, int $from_ts, int $to_ts ): array {
		global $wpdb;
		$t   = $this->table();
		$sql = "SELECT * FROM {$t}
			WHERE (professional_id = 0 OR professional_id = %d)
			  AND (branch_id = 0 OR branch_id = %d)
			  AND ( (yearly = 0 AND start_at < %s AND end_at > %s) OR yearly = 1 )";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $professional_id, $branch_id, Tz::to_mysql( $to_ts ), Tz::to_mysql( $from_ts ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$s = Tz::from_mysql( $r['start_at'] );
			$e = Tz::from_mysql( $r['end_at'] );
			if ( (int) $r['yearly'] ) {
				// Repite el bloqueo en cada año que cruza el rango.
				$y_from = (int) gmdate( 'Y', $from_ts ) - 1;
				$y_to   = (int) gmdate( 'Y', $to_ts ) + 1;
				$span   = $e - $s;
				for ( $y = $y_from; $y <= $y_to; $y++ ) {
					$ns = strtotime( $y . gmdate( '-m-d H:i:s', $s ) . ' UTC' );
					if ( false !== $ns && $ns < $to_ts && $ns + $span > $from_ts ) {
						$out[] = array( $ns, $ns + $span );
					}
				}
				continue;
			}
			$out[] = array( $s, $e );
		}
		return $out;
	}
}
