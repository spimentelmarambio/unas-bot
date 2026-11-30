<?php
/**
 * Configuración, asistente inicial, roles/permisos, auditoría y estado del sistema.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Audit;
use BookingPro\Core\Capabilities;
use BookingPro\Core\Cron;
use BookingPro\Core\Settings;
use BookingPro\Database\Migrator;
use BookingPro\Database\Schema;
use BookingPro\Integrations\Google\Analytics;
use BookingPro\Rest\BaseController;

defined( 'ABSPATH' ) || exit;

final class SettingsController extends BaseController {

	public function register_routes(): void {
		$s = 'bkp_manage_settings';
		register_rest_route( self::NS, '/settings', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'get_settings' ), 'permission_callback' => $this->can( array( $s, 'bkp_manage_integrations', 'bkp_manage_automations', 'bkp_manage_services' ) ) ),
			array( 'methods' => 'PUT,POST', 'callback' => array( $this, 'save_settings' ), 'permission_callback' => $this->can( array( $s, 'bkp_manage_integrations', 'bkp_manage_automations' ) ) ),
		) );
		register_rest_route( self::NS, '/system', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'system' ), 'permission_callback' => $this->can( array( $s, 'bkp_view_dashboard' ) ) ),
		) );
		register_rest_route( self::NS, '/setup', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'setup_state' ), 'permission_callback' => $this->can( array( $s, 'bkp_manage_services' ) ) ),
		) );
		register_rest_route( self::NS, '/setup/mark', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'setup_mark' ), 'permission_callback' => $this->can( array( $s, 'bkp_manage_services' ) ) ),
		) );
		register_rest_route( self::NS, '/setup/finish', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'setup_finish' ), 'permission_callback' => $this->can( array( $s, 'bkp_manage_services' ) ) ),
		) );
		register_rest_route( self::NS, '/setup/pages', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'setup_pages' ), 'permission_callback' => $this->can( $s ) ),
		) );

		register_rest_route( self::NS, '/roles', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'roles' ), 'permission_callback' => $this->can( 'bkp_manage_roles' ) ),
			array( 'methods' => 'POST', 'callback' => array( $this, 'create_role' ), 'permission_callback' => $this->can( 'bkp_manage_roles' ) ),
		) );
		register_rest_route( self::NS, '/roles/(?P<slug>[a-z0-9_\-]+)', array(
			array( 'methods' => 'PUT', 'callback' => array( $this, 'update_role' ), 'permission_callback' => $this->can( 'bkp_manage_roles' ) ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'delete_role' ), 'permission_callback' => $this->can( 'bkp_manage_roles' ) ),
		) );
		register_rest_route( self::NS, '/staff', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'staff' ), 'permission_callback' => $this->can( 'bkp_manage_roles' ) ),
			array( 'methods' => 'POST', 'callback' => array( $this, 'assign_role' ), 'permission_callback' => $this->can( 'bkp_manage_roles' ) ),
		) );
		register_rest_route( self::NS, '/audit', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'audit' ), 'permission_callback' => $this->can( 'bkp_view_audit' ) ),
		) );
	}

	/* ---- Ajustes ---------------------------------------------------------------------- */

	public function get_settings() {
		$data          = Settings::for_admin();
		$data['pages'] = array_map(
			static fn( $p ) => array( 'id' => (int) $p->ID, 'title' => $p->post_title ?: '#' . $p->ID, 'url' => (string) get_permalink( $p ) ),
			get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 100, 'orderby' => 'title', 'order' => 'ASC' ) )
		);
		$data['site']  = array( 'timezone' => wp_timezone_string(), 'home' => home_url( '/' ), 'name' => get_bloginfo( 'name' ), 'admin_email' => get_option( 'admin_email' ) );
		return $this->ok( $data );
	}

	public function save_settings( \WP_REST_Request $req ) {
		$body   = $this->body( $req );
		$values = isset( $body['values'] ) && is_array( $body['values'] ) ? $body['values'] : $body;

		// Validaciones con mensajes claros antes de persistir.
		if ( isset( $values['google.ga4_measurement_id'] ) && '' !== $values['google.ga4_measurement_id'] && ! Analytics::valid_ga4( strtoupper( trim( (string) $values['google.ga4_measurement_id'] ) ) ) ) {
			return $this->invalid( array( 'google.ga4_measurement_id' => __( 'El ID de medición de GA4 debe verse así: G-XXXXXXXXXX.', 'booking-pro' ) ) );
		}
		if ( isset( $values['google.gtm_container_id'] ) && '' !== $values['google.gtm_container_id'] && ! Analytics::valid_gtm( strtoupper( trim( (string) $values['google.gtm_container_id'] ) ) ) ) {
			return $this->invalid( array( 'google.gtm_container_id' => __( 'El ID del contenedor de GTM debe verse así: GTM-XXXXXXX.', 'booking-pro' ) ) );
		}
		foreach ( array( 'google.ga4_measurement_id', 'google.gtm_container_id' ) as $k ) {
			if ( isset( $values[ $k ] ) ) {
				$values[ $k ] = strtoupper( trim( (string) $values[ $k ] ) );
			}
		}
		$env = $values['payments.webpay_env'] ?? Settings::str( 'payments.webpay_env' );
		if ( 'production' === $env ) {
			$code   = trim( (string) ( $values['payments.webpay_commerce_code'] ?? Settings::str( 'payments.webpay_commerce_code' ) ) );
			$secret = trim( (string) ( $values['payments.webpay_api_secret'] ?? '' ) );
			if ( '' === $code || ( '' === $secret && '' === Settings::str( 'payments.webpay_api_secret' ) ) ) {
				return $this->invalid( array( 'payments.webpay_env' => __( 'Para usar Webpay en producción ingresa tu código de comercio y la llave secreta.', 'booking-pro' ) ) );
			}
		}
		if ( isset( $values['payments.deposit_type'], $values['payments.deposit_value'] ) && 'percent' === $values['payments.deposit_type'] && (float) $values['payments.deposit_value'] > 100 ) {
			return $this->invalid( array( 'payments.deposit_value' => __( 'El abono porcentual no puede superar 100%.', 'booking-pro' ) ) );
		}

		$changed = Settings::patch( $values );
		if ( $changed ) {
			$safe = array();
			foreach ( $changed as $k ) {
				$safe[ $k ] = ( Settings::schema()[ $k ]['secret'] ?? false ) ? '[secreto actualizado]' : ( $values[ $k ] ?? null );
			}
			Audit::record( 'settings.update', 'settings', 0, null, $safe );
		}
		return $this->get_settings();
	}

	/* ---- Sistema ---------------------------------------------------------------------- */

	public function system() {
		global $wpdb;
		$beat = Cron::seconds_since_heartbeat();
		return $this->ok(
			array(
				'plugin_version' => BKP_VERSION,
				'db_version'     => Migrator::current_version(),
				'schema_version' => Schema::VERSION,
				'php'            => PHP_VERSION,
				'wp'             => get_bloginfo( 'version' ),
				'mysql'          => $wpdb->db_version(),
				'https'          => is_ssl(),
				'timezone'       => wp_timezone_string(),
				'cron_seconds'   => $beat,
				'cron_ok'        => null !== $beat && $beat < 20 * MINUTE_IN_SECONDS,
				'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'sodium'         => function_exists( 'sodium_crypto_secretbox' ),
				'home'           => home_url( '/' ),
				'cron_url'       => site_url( 'wp-cron.php' ),
			)
		);
	}

	/* ---- Asistente ----------------------------------------------------------------------- */

	/** @return array<string,mixed> */
	private function steps(): array {
		$marked = (array) Settings::get( 'setup.steps_done', array() );
		$steps  = array(
			'business'      => array( 'title' => __( 'Información del negocio', 'booking-pro' ), 'optional' => false, 'done' => in_array( 'business', $marked, true ) ),
			'branches'      => array( 'title' => __( 'Sucursales', 'booking-pro' ), 'optional' => false, 'done' => $this->plugin()->branches()->count() > 0 ),
			'services'      => array( 'title' => __( 'Servicios', 'booking-pro' ), 'optional' => false, 'done' => $this->plugin()->services()->count() > 0 ),
			'professionals' => array( 'title' => __( 'Profesionales', 'booking-pro' ), 'optional' => false, 'done' => $this->plugin()->professionals()->count() > 0 ),
			'schedules'     => array( 'title' => __( 'Horarios', 'booking-pro' ), 'optional' => false, 'done' => $this->plugin()->repo( 'schedules' )->count() > 0 ),
			'google'        => array( 'title' => __( 'Integración con Google', 'booking-pro' ), 'optional' => true, 'done' => $this->plugin()->repo( 'google_accounts' )->count() > 0 || in_array( 'google', $marked, true ) ),
			'webpay'        => array( 'title' => __( 'Pagos con Webpay', 'booking-pro' ), 'optional' => true, 'done' => 'none' !== Settings::str( 'payments.mode' ) || in_array( 'webpay', $marked, true ) ),
			'form'          => array( 'title' => __( 'Formulario de reservas', 'booking-pro' ), 'optional' => true, 'done' => in_array( 'form', $marked, true ) ),
		);
		$done   = count( array_filter( $steps, static fn( $s ) => $s['done'] ) );
		return array(
			'steps'     => $steps,
			'done'      => $done,
			'total'     => count( $steps ),
			'percent'   => (int) round( $done / count( $steps ) * 100 ),
			'completed' => Settings::bool( 'setup.completed' ),
			'dismissed' => Settings::bool( 'setup.dismissed' ),
		);
	}

	public function setup_state() {
		return $this->ok( $this->steps() );
	}

	public function setup_mark( \WP_REST_Request $req ) {
		$body = $this->body( $req );
		$step = sanitize_key( (string) ( $body['step'] ?? '' ) );
		if ( ! isset( $this->steps()['steps'][ $step ] ) ) {
			return $this->invalid( array( 'step' => __( 'Paso desconocido.', 'booking-pro' ) ) );
		}
		$marked = (array) Settings::get( 'setup.steps_done', array() );
		$marked[] = $step;
		Settings::patch( array( 'setup.steps_done' => $marked ) );
		if ( ! empty( $body['dismiss'] ) ) {
			Settings::patch( array( 'setup.dismissed' => true ) );
		}
		return $this->ok( $this->steps() );
	}

	public function setup_finish() {
		Settings::patch( array( 'setup.completed' => true ) );
		Audit::record( 'setup.finish', 'settings' );
		return $this->ok( $this->steps() );
	}

	/** Crea las páginas con el formulario y la gestión de reservas. */
	public function setup_pages() {
		$make = function ( string $title, string $slug, string $content, string $setting ): int {
			$existing = (int) Settings::get( $setting, 0 );
			if ( $existing && 'publish' === get_post_status( $existing ) ) {
				return $existing;
			}
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_content' => $content,
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return 0;
			}
			Settings::patch( array( $setting => (int) $id ) );
			return (int) $id;
		};
		$booking = $make( __( 'Reservar hora', 'booking-pro' ), 'reservar', '<!-- wp:shortcode -->[booking_pro]<!-- /wp:shortcode -->', 'general.booking_page_id' );
		$manage  = $make( __( 'Gestionar mi reserva', 'booking-pro' ), 'mi-reserva', '<!-- wp:shortcode -->[booking_pro_manage]<!-- /wp:shortcode -->', 'general.manage_page_id' );
		return $this->ok(
			array(
				'booking_page' => array( 'id' => $booking, 'url' => $booking ? (string) get_permalink( $booking ) : '' ),
				'manage_page'  => array( 'id' => $manage, 'url' => $manage ? (string) get_permalink( $manage ) : '' ),
			)
		);
	}

	/* ---- Roles y permisos --------------------------------------------------------------- */

	public function roles() {
		return $this->ok(
			array(
				'capabilities' => Capabilities::all(),
				'roles'        => Capabilities::roles_matrix(),
				'all_roles'    => array_map(
					static fn( $slug, $r ) => array( 'slug' => $slug, 'name' => translate_user_role( $r['name'] ) ),
					array_keys( wp_roles()->roles ),
					array_values( wp_roles()->roles )
				),
			)
		);
	}

	public function update_role( \WP_REST_Request $req ) {
		$body = $this->body( $req );
		$slug = sanitize_key( (string) $req['slug'] );
		$old  = get_role( $slug ) ? array_keys( array_filter( (array) get_role( $slug )->capabilities, static fn( $v, $k ) => $v && 0 === strpos( (string) $k, 'bkp_' ), ARRAY_FILTER_USE_BOTH ) ) : array();
		if ( ! Capabilities::set_role_caps( $slug, array_map( 'sanitize_key', (array) ( $body['caps'] ?? array() ) ) ) ) {
			return new \WP_Error( 'bkp_role', __( 'Este rol no se puede modificar.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		Audit::record( 'role.update', 'role', 0, array( 'role' => $slug, 'caps' => $old ), array( 'role' => $slug, 'caps' => (array) ( $body['caps'] ?? array() ) ) );
		return $this->roles();
	}

	public function create_role( \WP_REST_Request $req ) {
		$body = $this->body( $req );
		$slug = Capabilities::create_custom_role( (string) ( $body['name'] ?? '' ), array_map( 'sanitize_key', (array) ( $body['caps'] ?? array() ) ) );
		if ( '' === $slug ) {
			return $this->invalid( array( 'name' => __( 'Ingresa un nombre único para el rol.', 'booking-pro' ) ) );
		}
		Audit::record( 'role.create', 'role', 0, null, array( 'role' => $slug ) );
		return $this->roles();
	}

	public function delete_role( \WP_REST_Request $req ) {
		if ( ! Capabilities::delete_custom_role( sanitize_key( (string) $req['slug'] ) ) ) {
			return new \WP_Error( 'bkp_role', __( 'Solo se pueden eliminar roles personalizados sin usuarios asignados.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		Audit::record( 'role.delete', 'role', 0, array( 'role' => (string) $req['slug'] ) );
		return $this->roles();
	}

	public function staff() {
		$out   = array();
		$roles = array_keys( array_filter( wp_roles()->roles, static fn( $r ) => ! empty( array_filter( array_keys( (array) $r['capabilities'] ), static fn( $c ) => 0 === strpos( (string) $c, 'bkp_' ) ) ) ) );
		foreach ( get_users( array( 'role__in' => $roles, 'number' => 200, 'orderby' => 'display_name' ) ) as $u ) {
			$out[] = array(
				'id'    => (int) $u->ID,
				'name'  => $u->display_name,
				'email' => $u->user_email,
				'roles' => array_values( $u->roles ),
			);
		}
		return $this->ok( $out );
	}

	/** Asigna (o quita) un rol de Booking Pro a un usuario existente. */
	public function assign_role( \WP_REST_Request $req ) {
		$body  = $this->body( $req );
		$user  = get_userdata( (int) ( $body['user_id'] ?? 0 ) );
		$slug  = sanitize_key( (string) ( $body['role'] ?? '' ) );
		$role  = get_role( $slug );
		$allowed = array_keys( Capabilities::default_roles() );
		if ( ! $user || ! $role || ( ! in_array( $slug, $allowed, true ) && 0 !== strpos( $slug, Capabilities::CUSTOM_ROLE_PREFIX ) ) ) {
			return $this->invalid( array( 'role' => __( 'Usuario o rol inválido.', 'booking-pro' ) ) );
		}
		// Protección: nadie puede quitarse a sí mismo el acceso de administrador por esta vía.
		if ( ! empty( $body['remove'] ) ) {
			if ( (int) $user->ID === get_current_user_id() && in_array( 'administrator', $user->roles, true ) ) {
				return new \WP_Error( 'bkp_role', __( 'No puedes modificar tu propio rol de administrador.', 'booking-pro' ), array( 'status' => 400 ) );
			}
			$user->remove_role( $slug );
		} else {
			$user->add_role( $slug );
		}
		Audit::record( 'role.assign', 'user', (int) $user->ID, null, array( 'role' => $slug, 'remove' => ! empty( $body['remove'] ) ) );
		return $this->staff();
	}

	public function audit( \WP_REST_Request $req ) {
		$pg  = $this->pagination( $req, 30 );
		$res = Audit::query(
			array(
				'page'        => $pg['page'],
				'per_page'    => $pg['per_page'],
				'action'      => sanitize_text_field( (string) $req->get_param( 'action' ) ),
				'object_type' => sanitize_key( (string) $req->get_param( 'object_type' ) ),
				'user_id'     => (int) $req->get_param( 'user_id' ),
			)
		);
		return $this->paged( $this->ok( $res['items'] ), $res['total'], $pg['per_page'] );
	}
}
