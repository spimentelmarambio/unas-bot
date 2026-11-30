<?php
/**
 * Administración: menú, montaje de la SPA React y carga de assets.
 *
 * @package BookingPro
 */

namespace BookingPro\Admin;

use BookingPro\Core\Capabilities;
use BookingPro\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="black"><path d="M7 2a1 1 0 0 1 1 1v1h8V3a1 1 0 1 1 2 0v1h1a3 3 0 0 1 3 3v11a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h1V3a1 1 0 0 1 1-1Zm13 8H4v8a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-8ZM8.7 12.3a1 1 0 0 1 0 1.4l-.3.3h4.6a1 1 0 1 1 0 2H8.4l.3.3a1 1 0 1 1-1.4 1.4l-2-2a1 1 0 0 1 0-1.4l2-2a1 1 0 0 1 1.4 0Z"/></svg>';

	/** @var array<string,string> */
	private static array $hook_map = array();

	/** Secciones del menú: ruta => [título, capacidades (cualquiera)]. */
	private static function sections(): array {
		return array(
			'dashboard'    => array( __( 'Dashboard', 'booking-pro' ), array( 'bkp_view_dashboard' ) ),
			'bookings'     => array( __( 'Reservas', 'booking-pro' ), array( 'bkp_manage_bookings', 'bkp_view_all_bookings' ) ),
			'calendar'     => array( __( 'Calendario', 'booking-pro' ), array( 'bkp_manage_bookings', 'bkp_view_all_bookings' ) ),
			'services'     => array( __( 'Servicios', 'booking-pro' ), array( 'bkp_manage_services' ) ),
			'professionals' => array( __( 'Profesionales', 'booking-pro' ), array( 'bkp_manage_professionals' ) ),
			'branches'     => array( __( 'Sucursales', 'booking-pro' ), array( 'bkp_manage_branches' ) ),
			'customers'    => array( __( 'Clientes', 'booking-pro' ), array( 'bkp_manage_customers' ) ),
			'payments'     => array( __( 'Pagos', 'booking-pro' ), array( 'bkp_view_payments' ) ),
			'coupons'      => array( __( 'Cupones', 'booking-pro' ), array( 'bkp_manage_coupons' ) ),
			'automations'  => array( __( 'Automatizaciones', 'booking-pro' ), array( 'bkp_manage_automations' ) ),
			'integrations' => array( __( 'Integraciones', 'booking-pro' ), array( 'bkp_manage_integrations' ) ),
			'reports'      => array( __( 'Reportes', 'booking-pro' ), array( 'bkp_view_reports' ) ),
			'settings'     => array( __( 'Configuración', 'booking-pro' ), array( 'bkp_manage_settings', 'bkp_manage_roles', 'bkp_view_audit' ) ),
		);
	}

	private static function allowed( array $caps ): bool {
		foreach ( $caps as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_action( 'admin_init', array( self::class, 'maybe_redirect_to_setup' ) );
		add_action( 'in_admin_header', array( self::class, 'hide_foreign_notices' ), 1000 );
		add_filter( 'plugin_action_links_' . plugin_basename( BKP_FILE ), array( self::class, 'action_links' ) );
	}

	public static function menu(): void {
		$items = array();
		foreach ( self::sections() as $route => [ $title, $caps ] ) {
			if ( self::allowed( $caps ) ) {
				$items[ $route ] = array( $title, $caps );
			}
		}
		if ( ! $items ) {
			return;
		}
		$first_cap = 'read';
		$icon      = 'data:image/svg+xml;base64,' . base64_encode( self::ICON_SVG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$first     = (string) array_key_first( $items );

		add_menu_page( 'Booking Pro', 'Booking Pro', $first_cap, 'booking-pro', array( self::class, 'render' ), $icon, 26 );
		foreach ( $items as $route => [ $title ] ) {
			$slug = 'dashboard' === $route ? 'booking-pro' : 'booking-pro-' . $route;
			self::$hook_map[ $slug ] = $route;
			add_submenu_page( 'booking-pro', $title . ' · Booking Pro', $title, $first_cap, $slug, array( self::class, 'render' ) );
		}
		// Si el usuario no ve el dashboard, la primera entrada de submenú debe enrutar a su primera sección.
		if ( 'dashboard' !== $first ) {
			self::$hook_map['booking-pro'] = $first;
		}
		// Página oculta del asistente.
		self::$hook_map['booking-pro-setup'] = 'setup';
		add_submenu_page( '', __( 'Asistente de configuración', 'booking-pro' ), '', $first_cap, 'booking-pro-setup', array( self::class, 'render' ) );
	}

	/** @return string Ruta de la SPA para la página actual. */
	private static function current_route(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lectura de la página solicitada.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return self::$hook_map[ $page ] ?? ( 0 === strpos( $page, 'booking-pro-' ) ? substr( $page, 12 ) : 'dashboard' );
	}

	private static function is_our_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'booking-pro' === $page || 0 === strpos( $page, 'booking-pro-' );
	}

	public static function render(): void {
		echo '<div id="bkp-admin-root" class="bkp-app-mount" data-route="' . esc_attr( self::current_route() ) . '"><div class="bkp-boot"><div class="bkp-boot__spinner" aria-hidden="true"></div><p>' . esc_html__( 'Cargando Booking Pro…', 'booking-pro' ) . '</p></div></div><noscript>' . esc_html__( 'Booking Pro requiere JavaScript.', 'booking-pro' ) . '</noscript>';
	}

	public static function assets(): void {
		if ( ! self::is_our_page() ) {
			return;
		}
		$js  = BKP_DIR . 'assets/build/admin.js';
		$ver = BKP_VERSION . '.' . ( file_exists( $js ) ? filemtime( $js ) : '0' );
		wp_enqueue_media(); // Selector de imágenes para servicios, profesionales y logo.
		wp_enqueue_script( 'bkp-admin', BKP_URL . 'assets/build/admin.js', array( 'wp-element', 'wp-api-fetch', 'wp-i18n' ), $ver, true );
		wp_enqueue_style( 'bkp-admin', BKP_URL . 'assets/build/admin.css', array(), $ver );
		wp_set_script_translations( 'bkp-admin', 'booking-pro', BKP_DIR . 'languages' );

		$caps = array();
		foreach ( array_keys( Capabilities::all() ) as $cap ) {
			$caps[ $cap ] = current_user_can( $cap );
		}
		$sections = array();
		foreach ( self::sections() as $route => [ $title, $c ] ) {
			$sections[ $route ] = array( 'title' => $title, 'allowed' => self::allowed( $c ), 'url' => admin_url( 'admin.php?page=' . ( ( self::$hook_map['booking-pro'] ?? 'dashboard' ) === $route ? 'booking-pro' : 'booking-pro-' . $route ) ) );
		}
		$user = wp_get_current_user();
		$boot = array(
			'root'      => esc_url_raw( rest_url( 'bkp/v1' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'route'     => self::current_route(),
			'home'      => self::$hook_map['booking-pro'] ?? 'dashboard',
			'caps'      => $caps,
			'sections'  => $sections,
			'adminUrl'  => admin_url( 'admin.php' ),
			'user'      => array( 'id' => (int) $user->ID, 'name' => $user->display_name, 'email' => $user->user_email, 'avatar' => get_avatar_url( $user->ID, array( 'size' => 64 ) ) ),
			'currency'  => Settings::str( 'general.currency' ),
			'timezone'  => wp_timezone_string(),
			'locale'    => str_replace( '_', '-', get_user_locale() ),
			'version'   => BKP_VERSION,
			'siteName'  => get_bloginfo( 'name' ),
			'homeUrl'   => home_url( '/' ),
			'setupDone' => Settings::bool( 'setup.completed' ) || Settings::bool( 'setup.dismissed' ),
			'theme'     => get_user_meta( $user->ID, 'bkp_theme', true ) ?: 'auto',
		);
		wp_add_inline_script( 'bkp-admin', 'window.BKP=' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/** @param string $classes */
	public static function body_class( $classes ): string {
		return self::is_our_page() ? $classes . ' bkp-admin-page' : (string) $classes;
	}

	/** Oculta avisos de otros plugins para mantener la interfaz limpia. */
	public static function hide_foreign_notices(): void {
		if ( self::is_our_page() ) {
			remove_all_actions( 'admin_notices' );
			remove_all_actions( 'all_admin_notices' );
			remove_all_actions( 'user_admin_notices' );
		}
	}

	public static function maybe_redirect_to_setup(): void {
		if ( ! get_transient( 'bkp_redirect_setup' ) || wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		delete_transient( 'bkp_redirect_setup' );
		if ( current_user_can( 'bkp_manage_services' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=booking-pro-setup' ) );
			exit;
		}
	}

	/** @param array<int,string> $links */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=booking-pro' ) ) . '">' . esc_html__( 'Abrir panel', 'booking-pro' ) . '</a>' );
		return $links;
	}
}
