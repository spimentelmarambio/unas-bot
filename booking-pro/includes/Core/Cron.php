<?php
/**
 * Tareas programadas (WP-Cron) con latido para detectar cron detenido.
 *
 * Un único evento recurrente cada 5 minutos (`bkp_tick`) que los módulos
 * enganchan, más uno diario (`bkp_daily`).
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class Cron {

	public const TICK  = 'bkp_tick';
	public const DAILY = 'bkp_daily';

	public static function register(): void {
		self::add_schedules_filter();
		add_action( self::TICK, array( self::class, 'heartbeat' ), 1 );
		add_action( self::DAILY, array( Logger::class, 'prune' ) );
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	/** Registra el intervalo de 5 min. También lo necesita la activación, que ocurre tras plugins_loaded. */
	private static function add_schedules_filter(): void {
		if ( has_filter( 'cron_schedules', array( self::class, 'add_schedules' ) ) ) {
			return;
		}
		add_filter( 'cron_schedules', array( self::class, 'add_schedules' ) );
	}

	/** @param array<string,array<string,mixed>> $schedules */
	public static function add_schedules( array $schedules ): array {
		$schedules['bkp_five_minutes'] = array(
			'interval' => 300,
			'display'  => __( 'Cada 5 minutos (Booking Pro)', 'booking-pro' ),
		);
		return $schedules;
	}

	public static function schedule(): void {
		self::add_schedules_filter();
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_event( time() + 60, 'bkp_five_minutes', self::TICK );
		}
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + 300, 'daily', self::DAILY );
		}
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::TICK ) || ! wp_next_scheduled( self::DAILY ) ) {
			self::schedule();
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::TICK );
		wp_clear_scheduled_hook( self::DAILY );
	}

	public static function heartbeat(): void {
		update_option( 'bkp_cron_heartbeat', time(), false );
	}

	/** Segundos desde la última ejecución del cron (null si nunca corrió). */
	public static function seconds_since_heartbeat(): ?int {
		$beat = (int) get_option( 'bkp_cron_heartbeat', 0 );
		return $beat ? time() - $beat : null;
	}
}
