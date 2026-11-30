<?php
/**
 * Estados de reserva y sus transiciones válidas.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

defined( 'ABSPATH' ) || exit;

final class Statuses {

	public const PENDING         = 'pending';
	public const PENDING_PAYMENT = 'pending_payment';
	public const CONFIRMED       = 'confirmed';
	public const COMPLETED       = 'completed';
	public const CANCELLED       = 'cancelled';
	public const NO_SHOW         = 'no_show';
	public const EXPIRED         = 'expired';

	/** @return string[] */
	public static function all(): array {
		return array( self::PENDING, self::PENDING_PAYMENT, self::CONFIRMED, self::COMPLETED, self::CANCELLED, self::NO_SHOW, self::EXPIRED );
	}

	/** Estados que ocupan agenda. */
	public static function blocking(): array {
		return array( self::PENDING, self::PENDING_PAYMENT, self::CONFIRMED, self::COMPLETED );
	}

	/** Estados "vivos": se pueden reprogramar/cancelar. */
	public static function open(): array {
		return array( self::PENDING, self::PENDING_PAYMENT, self::CONFIRMED );
	}

	/** @return array<string,string> */
	public static function labels(): array {
		return array(
			self::PENDING         => __( 'Pendiente', 'booking-pro' ),
			self::PENDING_PAYMENT => __( 'Esperando pago', 'booking-pro' ),
			self::CONFIRMED       => __( 'Confirmada', 'booking-pro' ),
			self::COMPLETED       => __( 'Completada', 'booking-pro' ),
			self::CANCELLED       => __( 'Cancelada', 'booking-pro' ),
			self::NO_SHOW         => __( 'No asistió', 'booking-pro' ),
			self::EXPIRED         => __( 'Expirada', 'booking-pro' ),
		);
	}

	/** @return array<string,string[]> */
	public static function transitions(): array {
		return array(
			self::PENDING         => array( self::CONFIRMED, self::CANCELLED, self::EXPIRED ),
			self::PENDING_PAYMENT => array( self::CONFIRMED, self::CANCELLED, self::EXPIRED ),
			self::CONFIRMED       => array( self::COMPLETED, self::CANCELLED, self::NO_SHOW ),
			self::COMPLETED       => array( self::NO_SHOW, self::CONFIRMED ),
			self::NO_SHOW         => array( self::CONFIRMED, self::COMPLETED ),
			self::CANCELLED       => array( self::CONFIRMED, self::PENDING ),
			self::EXPIRED         => array( self::CONFIRMED, self::PENDING ),
		);
	}

	public static function can_transition( string $from, string $to ): bool {
		return in_array( $to, self::transitions()[ $from ] ?? array(), true );
	}

	/** Estados que ocupan agenda de nuevo al reactivar (requieren revalidar conflicto). */
	public static function needs_slot( string $status ): bool {
		return in_array( $status, self::blocking(), true );
	}
}
