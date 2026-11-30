<?php
/**
 * Bloqueos de agenda: feriados, vacaciones y bloqueos manuales.
 * Entrada/salida en hora local (zona de la sucursal, o del sitio); se almacena en UTC.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Database\Repository;
use BookingPro\Rest\CrudController;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class TimeOffController extends CrudController {

	protected function base(): string {
		return 'time-off';
	}

	protected function repo(): Repository {
		return $this->plugin()->repo( 'time_off' );
	}

	protected function cap(): string {
		return 'bkp_manage_professionals';
	}

	protected function read_caps(): array {
		return array( 'bkp_manage_professionals', 'bkp_manage_bookings' );
	}

	protected function object_type(): string {
		return 'time_off';
	}

	protected function search_cols(): array {
		return array( 'reason' );
	}

	protected function default_order(): array {
		return array( 'start_at', 'DESC' );
	}

	protected function filters( \WP_REST_Request $req ): array {
		$where = array();
		foreach ( array( 'professional_id', 'branch_id' ) as $col ) {
			if ( null !== $req->get_param( $col ) && '' !== $req->get_param( $col ) ) {
				$where[ $col ] = (int) $req->get_param( $col );
			}
		}
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'from' ), (string) $req->get_param( 'to' ) );
		if ( $from ) {
			$where[] = array( 'end_at', '>', $from );
		}
		if ( $to ) {
			$where[] = array( 'start_at', '<', $to );
		}
		return $where;
	}

	protected function rules(): array {
		return array(
			'professional_id' => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'branch_id'       => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'kind'            => array( 'type' => 'enum', 'values' => array( 'block', 'holiday', 'vacation' ), 'default' => 'block' ),
			'reason'          => array( 'type' => 'str', 'max' => 255, 'default' => '' ),
			'yearly'          => array( 'type' => 'bool', 'default' => 0 ),
			'start'           => array( 'type' => 'str', 'max' => 20, 'required' => true, 'label' => __( 'El inicio', 'booking-pro' ) ),
			'end'             => array( 'type' => 'str', 'max' => 20, 'required' => true, 'label' => __( 'El término', 'booking-pro' ) ),
		);
	}

	private function tz_for( int $branch_id ): string {
		$branch = $branch_id ? $this->plugin()->branches()->find( $branch_id ) : null;
		return $branch ? $this->plugin()->branches()->timezone_of( $branch ) : wp_timezone_string();
	}

	/** Acepta "Y-m-d" (día completo) o "Y-m-d\TH:i" / "Y-m-d H:i". */
	private function parse_local( string $v, string $tz, bool $end_of_day ): int {
		$v = str_replace( 'T', ' ', trim( $v ) );
		if ( Tz::is_date( $v ) ) {
			if ( $end_of_day ) {
				$next = ( new \DateTimeImmutable( $v, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
				return Tz::local_to_ts( $next, '00:00', $tz );
			}
			return Tz::local_to_ts( $v, '00:00', $tz );
		}
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})/', $v, $m ) && Tz::is_date( $m[1] ) ) {
			return Tz::local_to_ts( $m[1], $m[2], $tz );
		}
		return 0;
	}

	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		$data['created_by'] = get_current_user_id();
		if ( $existing && ! isset( $data['start'] ) && ! isset( $data['end'] ) ) {
			return $data; // Edición que no toca las fechas.
		}
		$branch_id = (int) ( $data['branch_id'] ?? $existing['branch_id'] ?? 0 );
		$tz        = $this->tz_for( $branch_id );
		$prev      = $existing ? $this->present( $existing ) : array();
		$raw_start = (string) ( $data['start'] ?? $prev['start'] ?? '' );
		$raw_end   = (string) ( $data['end'] ?? $prev['end'] ?? '' );
		$start     = $this->parse_local( $raw_start, $tz, false );
		$end       = $this->parse_local( $raw_end, $tz, Tz::is_date( $raw_end ) );
		if ( ! $start || ! $end ) {
			return $this->invalid( array( 'start' => __( 'Las fechas no son válidas.', 'booking-pro' ) ) );
		}
		if ( $end <= $start ) {
			return $this->invalid( array( 'end' => __( 'El término debe ser posterior al inicio.', 'booking-pro' ) ) );
		}
		unset( $data['start'], $data['end'] );
		$data['start_at'] = Tz::to_mysql( $start );
		$data['end_at']   = Tz::to_mysql( $end );
		return $data;
	}

	protected function present( array $row ): array {
		$tz              = $this->tz_for( (int) $row['branch_id'] );
		$row['start']    = Tz::format( Tz::from_mysql( $row['start_at'] ), $tz, 'Y-m-d\TH:i' );
		$row['end']      = Tz::format( Tz::from_mysql( $row['end_at'] ), $tz, 'Y-m-d\TH:i' );
		$row['timezone'] = $tz;
		return $row;
	}
}
