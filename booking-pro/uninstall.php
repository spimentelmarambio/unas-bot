<?php
/**
 * Desinstalación de Booking Pro.
 *
 * Por seguridad, los datos (reservas, clientes, pagos) se CONSERVAN salvo que el administrador
 * haya desmarcado "Conservar los datos al desinstalar el plugin" en Configuración → Sistema y privacidad.
 * Siempre se limpian las tareas programadas y los transients (son datos temporales).
 *
 * @package BookingPro
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'BKP_DIR' ) ) {
	define( 'BKP_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! class_exists( 'BookingPro\\Autoloader', false ) ) {
	require_once BKP_DIR . 'includes/Autoloader.php';
	BookingPro\Autoloader::register( BKP_DIR . 'includes/' );
}

/**
 * Limpia un sitio (el actual del contexto).
 */
function bkp_uninstall_site(): void {
	global $wpdb;

	// Tareas programadas y datos temporales: siempre.
	wp_clear_scheduled_hook( BookingPro\Core\Cron::TICK );
	wp_clear_scheduled_hook( BookingPro\Core\Cron::DAILY );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_bkp\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bkp\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	if ( BookingPro\Core\Settings::bool( 'privacy.keep_data_on_uninstall' ) ) {
		return;
	}

	// Eliminación completa a petición expresa del administrador.
	BookingPro\Database\Schema::drop_all();
	BookingPro\Core\Capabilities::uninstall();
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bkp\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'bkp\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $bkp_blog_id ) {
		switch_to_blog( (int) $bkp_blog_id );
		bkp_uninstall_site();
		restore_current_blog();
	}
} else {
	bkp_uninstall_site();
}
