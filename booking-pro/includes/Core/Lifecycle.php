<?php
/**
 * Activación / desactivación (compatible con multisitio).
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

use BookingPro\Database\Migrator;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	private static function activate_site(): void {
		Migrator::run( true );
		Capabilities::install();
		Cron::schedule();
		if ( ! get_option( 'bkp_installed_at' ) ) {
			add_option( 'bkp_installed_at', time(), '', false );
		}
		// Lleva al asistente de configuración en el primer ingreso al panel.
		if ( ! Settings::bool( 'setup.completed' ) ) {
			set_transient( 'bkp_redirect_setup', 1, 60 );
		}
	}

	public static function deactivate(): void {
		Cron::unschedule();
	}
}
