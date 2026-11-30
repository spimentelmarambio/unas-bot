<?php
/**
 * Plugin Name:       Booking Pro
 * Plugin URI:        https://example.com/booking-pro
 * Description:       Reservas y agendamiento profesional para clínicas, centros de estética, barberías y negocios con citas. Pagos con Webpay Plus, Google Calendar/Meet/Maps/GA4/GTM, CRM y automatizaciones.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Booking Pro
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       booking-pro
 * Domain Path:       /languages
 *
 * @package BookingPro
 */

defined( 'ABSPATH' ) || exit;

define( 'BKP_VERSION', '1.0.0' );
define( 'BKP_FILE', __FILE__ );
define( 'BKP_DIR', plugin_dir_path( __FILE__ ) );
define( 'BKP_URL', plugin_dir_url( __FILE__ ) );
define( 'BKP_MIN_PHP', '8.0' );

if ( version_compare( PHP_VERSION, BKP_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version */
						__( 'Booking Pro requiere PHP %1$s o superior. Tu servidor usa PHP %2$s.', 'booking-pro' ),
						BKP_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

require_once BKP_DIR . 'includes/Autoloader.php';
BookingPro\Autoloader::register( BKP_DIR . 'includes/' );

register_activation_hook( __FILE__, array( BookingPro\Core\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( BookingPro\Core\Lifecycle::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		BookingPro\Plugin::instance()->boot();
	},
	5
);
