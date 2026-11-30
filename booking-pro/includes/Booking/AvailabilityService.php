<?php
/**
 * Disponibilidad en tiempo real: reúne datos de WordPress (turnos, bloqueos, reservas,
 * calendarios externos) y se los entrega al AvailabilityEngine (dominio puro).
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Core\Settings;
use BookingPro\Plugin;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class AvailabilityService {

	public const MAX_RANGE_DAYS = 62;

	private Plugin $plugin;
	private AvailabilityEngine $engine;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->engine = new AvailabilityEngine();
	}

	/**
	 * Carga y valida servicio + sucursal. El servicio debe estar activo y ofrecerse en la sucursal.
	 *
	 * @return array{service:array<string,mixed>,branch:array<string,mixed>,tz:string}|\WP_Error
	 */
	public function context( int $service_id, int $branch_id ) {
		$service = $this->plugin->services()->find( $service_id );
		$branch  = $this->plugin->branches()->find( $branch_id );
		if ( ! $service || 'active' !== $service['status'] ) {
			return new \WP_Error( 'bkp_service', __( 'El servicio no está disponible.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		if ( ! $branch || 'active' !== $branch['status'] ) {
			return new \WP_Error( 'bkp_branch', __( 'La sucursal no está disponible.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $branch_id, $this->plugin->services()->branch_ids( $service_id ), true ) ) {
			return new \WP_Error( 'bkp_service_branch', __( 'Este servicio no se ofrece en la sucursal elegida.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		return array(
			'service' => $service,
			'branch'  => $branch,
			'tz'      => $this->plugin->branches()->timezone_of( $branch ),
		);
	}

	/**
	 * Horarios libres agrupados por día local de la sucursal.
	 *
	 * @param array<string,mixed> $q service_id, branch_id, professional_id (0=cualquiera), from, to (Y-m-d locales), participants,
	 *                               exclude_booking_id, ignore_notice (bool)
	 * @return array<string,mixed>|\WP_Error
	 */
	public function days( array $q ) {
		$ctx = $this->context( (int) $q['service_id'], (int) $q['branch_id'] );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$from = (string) $q['from'];
		$to   = (string) $q['to'];
		if ( ! Tz::is_date( $from ) || ! Tz::is_date( $to ) || $to < $from ) {
			return new \WP_Error( 'bkp_range', __( 'Rango de fechas inválido.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		if ( count( Tz::dates_between( $from, $to ) ) > self::MAX_RANGE_DAYS ) {
			return new \WP_Error( 'bkp_range', __( 'El rango de fechas es demasiado grande.', 'booking-pro' ), array( 'status' => 400 ) );
		}

		$service   = $ctx['service'];
		$tz        = $ctx['tz'];
		$all_pros  = $this->plugin->professionals()->candidates( (int) $service['id'], (int) $q['branch_id'] );
		$wanted    = (int) ( $q['professional_id'] ?? 0 );
		$pros      = $wanted > 0 ? array_values( array_filter( $all_pros, static fn( $p ) => (int) $p['id'] === $wanted ) ) : $all_pros;
		$day_slots = array();
		$pro_index = array();
		foreach ( $pros as $p ) {
			$pro_index[ (int) $p['id'] ] = $p;
		}

		if ( $pros ) {
			$range_from = Tz::local_to_ts( $from, '00:00', $tz );
			$to_next    = ( new \DateTimeImmutable( $to, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
			$range_to   = Tz::local_to_ts( $to_next, '00:00', $tz );

			$input = array(
				'now'           => time(),
				'range_from'    => $range_from,
				'range_to'      => $range_to,
				'step'          => Settings::int( 'general.slot_interval' ),
				'participants'  => max( 1, (int) ( $q['participants'] ?? 1 ) ),
				'service'       => array(
					'id'               => (int) $service['id'],
					'duration'         => (int) $service['duration_min'],
					'buffer_before'    => (int) $service['buffer_before_min'],
					'buffer_after'     => (int) $service['buffer_after_min'],
					'capacity'         => max( 1, (int) $service['capacity'] ),
					'min_notice_min'   => ! empty( $q['ignore_notice'] ) ? 0 : ( null !== $service['min_notice_min'] ? (int) $service['min_notice_min'] : Settings::int( 'general.min_notice_hours' ) * 60 ),
					'max_advance_days' => ! empty( $q['ignore_notice'] ) ? 3650 : ( null !== $service['max_advance_days'] ? (int) $service['max_advance_days'] : Settings::int( 'general.max_advance_days' ) ),
				),
				'professionals' => $this->professionals_input( $pros, (int) $q['branch_id'], $tz, $from, $to, $range_from, $range_to, (int) ( $q['exclude_booking_id'] ?? 0 ) ),
			);

			foreach ( $this->engine->slots( $input ) as $slot ) {
				$date       = Tz::format( $slot['start'], $tz, 'Y-m-d' );
				$max_spots  = 0;
				$option_ids = array();
				foreach ( $slot['options'] as $o ) {
					$option_ids[] = $o['professional_id'];
					$max_spots    = max( $max_spots, $o['spots'] );
				}
				$day_slots[ $date ][] = array(
					'ts'               => $slot['start'],
					'time'             => Tz::format( $slot['start'], $tz, 'H:i' ),
					'end_ts'           => $slot['options'][0]['end'],
					'professional_ids' => $option_ids,
					'spots'            => $max_spots,
					'options'          => $slot['options'],
				);
			}
		}

		return array(
			'timezone' => $tz,
			'days'     => $day_slots,
			'service'  => array(
				'id'       => (int) $service['id'],
				'duration' => (int) $service['duration_min'],
				'capacity' => (int) $service['capacity'],
			),
		);
	}

	/**
	 * Opciones de profesional para un inicio exacto. Valida que el horario esté realmente libre.
	 *
	 * @return array<int,array{professional_id:int,end:int,spots:int}>|\WP_Error
	 */
	public function options_at( int $service_id, int $branch_id, int $start_ts, int $professional_id, int $participants, int $exclude_booking_id = 0, bool $ignore_notice = false ) {
		$ctx = $this->context( $service_id, $branch_id );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$date = Tz::format( $start_ts, $ctx['tz'], 'Y-m-d' );
		$res  = $this->days(
			array(
				'service_id'         => $service_id,
				'branch_id'          => $branch_id,
				'professional_id'    => $professional_id,
				'from'               => $date,
				'to'                 => $date,
				'participants'       => $participants,
				'exclude_booking_id' => $exclude_booking_id,
				'ignore_notice'      => $ignore_notice,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		foreach ( $res['days'][ $date ] ?? array() as $slot ) {
			if ( (int) $slot['ts'] === $start_ts ) {
				return $slot['options'];
			}
		}
		return array();
	}

	/**
	 * @param array<int,array<string,mixed>> $pros
	 * @return array<int,array<string,mixed>>
	 */
	private function professionals_input( array $pros, int $branch_id, string $tz, string $from, string $to, int $range_from, int $range_to, int $exclude_booking_id ): array {
		$ids      = array_map( static fn( $p ) => (int) $p['id'], $pros );
		$bookings = $this->plugin->bookings()->blocking_in_range( $ids, $range_from - DAY_IN_SECONDS, $range_to + DAY_IN_SECONDS, $exclude_booking_id );
		$by_pro   = array();
		foreach ( $bookings as $b ) {
			$by_pro[ (int) $b['professional_id'] ][] = array(
				'type'          => 'booking',
				'service_id'    => (int) $b['service_id'],
				'start'         => $b['start_ts'],
				'end'           => $b['end_ts'],
				'blocked_start' => Tz::from_mysql( $b['blocked_start_at'] ),
				'blocked_end'   => Tz::from_mysql( $b['blocked_end_at'] ),
				'participants'  => (int) $b['participants'],
			);
		}

		$out = array();
		foreach ( $pros as $p ) {
			$pid       = (int) $p['id'];
			$schedule  = $this->plugin->repo( 'schedules' )->for_professional( $pid, $branch_id );
			$busy      = $by_pro[ $pid ] ?? array();
			$time_off  = $this->plugin->repo( 'time_off' )->intervals_for( $pid, $branch_id, $range_from - DAY_IN_SECONDS, $range_to + DAY_IN_SECONDS );
			foreach ( $time_off as $iv ) {
				$busy[] = array( 'type' => 'block', 'start' => $iv[0], 'end' => $iv[1] );
			}
			/**
			 * Intervalos ocupados provenientes de calendarios externos (Google Calendar, etc.).
			 *
			 * @param array<int,array{0:int,1:int}> $intervals Lista de [inicio, fin) UTC.
			 * @param int                            $pid       ID de profesional.
			 * @param int                            $from      Timestamp inicial.
			 * @param int                            $to        Timestamp final.
			 */
			$external = (array) apply_filters( 'bkp_external_busy', array(), $pid, $range_from, $range_to );
			foreach ( $external as $iv ) {
				if ( isset( $iv[0], $iv[1] ) ) {
					$busy[] = array( 'type' => 'block', 'start' => (int) $iv[0], 'end' => (int) $iv[1] );
				}
			}
			$out[] = array(
				'id'       => $pid,
				'duration' => $p['duration_override_min'],
				'shifts'   => ShiftExpander::expand( $schedule, $tz, $from, $to ),
				'busy'     => $busy,
			);
		}
		return $out;
	}

	/**
	 * Elige un profesional entre las opciones libres según la estrategia configurada.
	 *
	 * @param array<int,array{professional_id:int}> $options
	 */
	public function pick( array $options, int $service_id, int $start_ts, string $tz ): int {
		if ( 1 === count( $options ) ) {
			return (int) $options[0]['professional_id'];
		}
		$strategy = Settings::str( 'general.assignment' );
		$ids      = array_map( static fn( $o ) => (int) $o['professional_id'], $options );

		if ( 'least_busy' === $strategy ) {
			$date  = Tz::format( $start_ts, $tz, 'Y-m-d' );
			$from  = Tz::local_to_ts( $date, '00:00', $tz );
			$to    = $from + DAY_IN_SECONDS;
			$count = array_fill_keys( $ids, 0 );
			foreach ( $this->plugin->bookings()->blocking_in_range( $ids, $from, $to ) as $b ) {
				if ( $b['start_ts'] >= $from && $b['start_ts'] < $to ) {
					++$count[ (int) $b['professional_id'] ];
				}
			}
			asort( $count ); // Estable: a igualdad conserva el orden de $ids.
			return (int) array_key_first( $count );
		}

		if ( 'round_robin' === $strategy ) {
			$key  = 'bkp_rr_' . $service_id;
			$last = (int) get_option( $key, 0 );
			$next = $ids[0];
			foreach ( $ids as $id ) {
				if ( $id > $last ) {
					$next = $id;
					break;
				}
			}
			update_option( $key, $next, false );
			return $next;
		}

		return $ids[0];
	}
}
