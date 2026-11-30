<?php
/**
 * Motor de disponibilidad. DOMINIO PURO: sin WordPress, sin base de datos.
 *
 * Trabaja solo con timestamps UTC e intervalos. La capa de datos (AvailabilityService)
 * le entrega turnos, bloqueos y reservas ya cargados; así se prueba con tests rápidos.
 *
 * Reglas:
 *  - Un horario es válido si el *núcleo* [inicio, fin) cabe completo dentro de un turno.
 *  - Los buffers (antes/después) pueden salirse del turno pero no pisar nada.
 *  - Dos reservas chocan si el núcleo de una pisa el bloqueo ampliado de la otra
 *    (hueco requerido = max(after₁, before₂), no la suma).
 *  - Bloqueos (feriados, vacaciones, Google ocupado) chocan con el bloqueo ampliado.
 *  - Servicios grupales (capacity > 1): reservas del MISMO servicio con el MISMO inicio
 *    comparten cupo; cualquier otro solape bloquea.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Support\IntervalSet;

defined( 'ABSPATH' ) || exit;

final class AvailabilityEngine {

	/**
	 * @param array<string,mixed> $in {
	 *   now:int, range_from:int, range_to:int, step:int(min), participants:int,
	 *   service: {id, duration, buffer_before, buffer_after, capacity, min_notice_min, max_advance_days},
	 *   professionals: array<int,{id:int, duration:?int, shifts:array<int,array{0:int,1:int}>, busy:array<int,array<string,mixed>>}>
	 * }
	 * @return array<int,array{start:int,options:array<int,array{professional_id:int,end:int,spots:int}>}> ordenado por inicio
	 */
	public function slots( array $in ): array {
		$service      = $in['service'];
		$now          = (int) $in['now'];
		$step         = max( 1, (int) $in['step'] ) * 60;
		$participants = max( 1, (int) ( $in['participants'] ?? 1 ) );
		$capacity     = max( 1, (int) ( $service['capacity'] ?? 1 ) );
		if ( $participants > $capacity ) {
			return array();
		}

		$earliest = $now + max( 0, (int) $service['min_notice_min'] ) * 60;
		$latest   = $now + max( 1, (int) $service['max_advance_days'] ) * 86400;
		$from     = max( (int) $in['range_from'], $earliest );
		$to       = min( (int) $in['range_to'], $latest );
		if ( $to <= $from ) {
			return array();
		}

		$by_start = array();
		foreach ( $in['professionals'] as $pro ) {
			$duration = ( isset( $pro['duration'] ) && $pro['duration'] > 0 ? (int) $pro['duration'] : (int) $service['duration'] ) * 60;
			if ( $duration <= 0 ) {
				continue;
			}
			$busy = $pro['busy'];
			foreach ( IntervalSet::merge( $pro['shifts'] ) as $shift ) {
				$t = $shift[0];
				// Avanza al primer inicio permitido sin romper la grilla del turno.
				if ( $t < $from ) {
					$t += (int) ceil( ( $from - $t ) / $step ) * $step;
				}
				for ( ; $t + $duration <= $shift[1] && $t < $to; $t += $step ) {
					$spots = $this->spots_left( $service, $busy, $t, $t + $duration, $participants, $capacity );
					if ( null === $spots ) {
						continue;
					}
					$by_start[ $t ][] = array(
						'professional_id' => (int) $pro['id'],
						'end'             => $t + $duration,
						'spots'           => $spots,
					);
				}
			}
		}

		ksort( $by_start );
		$out = array();
		foreach ( $by_start as $start => $options ) {
			$out[] = array(
				'start'   => (int) $start,
				'options' => $options,
			);
		}
		return $out;
	}

	/**
	 * ¿Se puede reservar [start, end) para este profesional? Devuelve cupos restantes o null si choca.
	 *
	 * @param array<string,mixed>            $service
	 * @param array<int,array<string,mixed>> $busy
	 */
	public function spots_left( array $service, array $busy, int $start, int $end, int $participants, int $capacity ): ?int {
		$blocked_start = $start - max( 0, (int) $service['buffer_before'] ) * 60;
		$blocked_end   = $end + max( 0, (int) $service['buffer_after'] ) * 60;
		$group_taken   = 0;

		foreach ( $busy as $b ) {
			if ( 'block' === $b['type'] ) {
				if ( IntervalSet::overlaps( $b['start'], $b['end'], $blocked_start, $blocked_end ) ) {
					return null;
				}
				continue;
			}
			// Reserva existente.
			if ( $capacity > 1 && (int) $b['service_id'] === (int) $service['id'] && (int) $b['start'] === $start ) {
				$group_taken += max( 1, (int) $b['participants'] );
				continue;
			}
			if ( IntervalSet::overlaps( $b['start'], $b['end'], $blocked_start, $blocked_end )
				|| IntervalSet::overlaps( $b['blocked_start'], $b['blocked_end'], $start, $end ) ) {
				return null;
			}
		}

		$remaining = $capacity - $group_taken;
		return $remaining >= $participants ? $remaining : null;
	}
}
