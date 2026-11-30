<?php
/**
 * Tareas periódicas de reservas: expirar retenciones de pago y completar citas pasadas.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Core\Cron;
use BookingPro\Database\Schema;
use BookingPro\Plugin;

defined( 'ABSPATH' ) || exit;

final class Maintenance {

	public static function register(): void {
		add_action( Cron::TICK, array( self::class, 'tick' ) );
	}

	public static function tick(): void {
		$plugin = Plugin::instance();
		$plugin->booking_service()->expire_holds();
		$plugin->payment_service()->expire_stale_payments();
		self::complete_past_bookings( $plugin );
	}

	/**
	 * Marca como "completada" toda reserva confirmada cuyo término fue hace más de 2 horas.
	 * Mantiene las métricas de ocupación y visitas sin trabajo manual.
	 */
	private static function complete_past_bookings( Plugin $plugin ): void {
		global $wpdb;
		$t   = Schema::table( 'bookings' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'confirmed' AND end_at < %s ORDER BY id ASC LIMIT 100", gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $ids as $id ) {
			$plugin->booking_service()->set_status( (int) $id, Statuses::COMPLETED, 'system' );
		}
	}
}
