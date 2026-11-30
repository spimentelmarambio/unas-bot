<?php
/**
 * Política de cancelación y reprogramación.
 *
 * El personal (admin/profesional) siempre puede actuar; el cliente solo dentro de la
 * ventana configurada y si el estado de la reserva lo permite.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Policy {

	/**
	 * @return array{allowed:bool,reason:string,refund:string} refund: full|manual|none
	 */
	public static function cancel( array $booking, string $actor, ?int $now = null ): array {
		$now = $now ?? time();
		if ( ! in_array( $booking['status'], Statuses::open(), true ) ) {
			return array( 'allowed' => false, 'reason' => __( 'Esta reserva ya no se puede cancelar.', 'booking-pro' ), 'refund' => 'none' );
		}
		if ( 'customer' !== $actor ) {
			return array( 'allowed' => true, 'reason' => '', 'refund' => 'manual' );
		}
		if ( ! Settings::bool( 'policy.allow_cancel' ) ) {
			return array( 'allowed' => false, 'reason' => __( 'Las cancelaciones en línea están deshabilitadas. Contáctanos directamente.', 'booking-pro' ), 'refund' => 'none' );
		}
		$hours = Settings::int( 'policy.cancel_hours' );
		if ( $booking['start_ts'] - $now < $hours * 3600 ) {
			return array(
				'allowed' => false,
				'reason'  => sprintf(
					/* translators: %d: hours */
					__( 'Solo puedes cancelar hasta %d horas antes de la cita. Contáctanos directamente.', 'booking-pro' ),
					$hours
				),
				'refund'  => 'none',
			);
		}
		$mode   = Settings::str( 'policy.refund_mode' );
		$refund = 'auto' === $mode ? 'full' : ( 'none' === $mode ? 'none' : 'manual' );
		return array( 'allowed' => true, 'reason' => '', 'refund' => $refund );
	}

	/** @return array{allowed:bool,reason:string} */
	public static function reschedule( array $booking, string $actor, ?int $now = null ): array {
		$now = $now ?? time();
		if ( ! in_array( $booking['status'], Statuses::open(), true ) ) {
			return array( 'allowed' => false, 'reason' => __( 'Esta reserva ya no se puede reprogramar.', 'booking-pro' ) );
		}
		if ( 'customer' !== $actor ) {
			return array( 'allowed' => true, 'reason' => '' );
		}
		if ( ! Settings::bool( 'policy.allow_reschedule' ) ) {
			return array( 'allowed' => false, 'reason' => __( 'Las reprogramaciones en línea están deshabilitadas. Contáctanos directamente.', 'booking-pro' ) );
		}
		$hours = Settings::int( 'policy.reschedule_hours' );
		if ( $booking['start_ts'] - $now < $hours * 3600 ) {
			return array(
				'allowed' => false,
				'reason'  => sprintf(
					/* translators: %d: hours */
					__( 'Solo puedes reprogramar hasta %d horas antes de la cita. Contáctanos directamente.', 'booking-pro' ),
					$hours
				),
			);
		}
		return array( 'allowed' => true, 'reason' => '' );
	}
}
