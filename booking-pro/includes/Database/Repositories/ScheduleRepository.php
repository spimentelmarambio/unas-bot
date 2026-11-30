<?php
/**
 * Horarios semanales (tramos laborales en hora local de la sucursal).
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;

defined( 'ABSPATH' ) || exit;

final class ScheduleRepository extends Repository {

	protected const TABLE      = 'schedules';
	protected const TIMESTAMPS = false;

	protected function fields(): array {
		return array(
			'professional_id' => 'd',
			'branch_id'       => 'd',
			'weekday'         => 'd',
			'start_time'      => 's',
			'end_time'        => 's',
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function for_professional( int $professional_id, int $branch_id = 0 ): array {
		$where = array( 'professional_id' => $professional_id );
		if ( $branch_id > 0 ) {
			$where['branch_id'] = $branch_id;
		}
		return $this->query( array( 'where' => $where, 'order_by' => 'weekday', 'order' => 'ASC', 'per_page' => 0 ) )['items'];
	}

	/**
	 * Reemplaza todos los tramos de un profesional. Valida formato, orden y solapes.
	 *
	 * @param array<int,array<string,mixed>> $rows [{branch_id, weekday 1-7, start_time 'HH:MM', end_time 'HH:MM'}]
	 * @return true|string true si OK, o mensaje de error.
	 */
	public function replace( int $professional_id, array $rows ) {
		global $wpdb;
		$clean = array();
		foreach ( $rows as $r ) {
			$weekday = (int) ( $r['weekday'] ?? 0 );
			$branch  = (int) ( $r['branch_id'] ?? 0 );
			$start   = (string) ( $r['start_time'] ?? '' );
			$end     = (string) ( $r['end_time'] ?? '' );
			if ( $weekday < 1 || $weekday > 7 || $branch <= 0 ) {
				return __( 'Horario inválido: día o sucursal incorrectos.', 'booking-pro' );
			}
			if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $start ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $end ) ) {
				return __( 'Horario inválido: usa el formato HH:MM.', 'booking-pro' );
			}
			if ( $end <= $start ) {
				return __( 'Horario inválido: la hora de término debe ser posterior a la de inicio.', 'booking-pro' );
			}
			$clean[] = array(
				'professional_id' => $professional_id,
				'branch_id'       => $branch,
				'weekday'         => $weekday,
				'start_time'      => $start,
				'end_time'        => $end,
			);
		}
		// Sin solapes dentro del mismo día y sucursal.
		usort(
			$clean,
			static fn( array $a, array $b ): int => array( $a['branch_id'], $a['weekday'], $a['start_time'] ) <=> array( $b['branch_id'], $b['weekday'], $b['start_time'] )
		);
		for ( $i = 1; $i < count( $clean ); $i++ ) {
			$p = $clean[ $i - 1 ];
			$c = $clean[ $i ];
			if ( $p['branch_id'] === $c['branch_id'] && $p['weekday'] === $c['weekday'] && $c['start_time'] < $p['end_time'] ) {
				return __( 'Horario inválido: hay tramos que se solapan en el mismo día.', 'booking-pro' );
			}
		}

		$wpdb->delete( $this->table(), array( 'professional_id' => $professional_id ), array( '%d' ) );
		foreach ( $clean as $row ) {
			$this->insert( $row );
		}
		return true;
	}
}
