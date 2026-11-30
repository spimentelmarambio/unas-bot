<?php
/**
 * Capacidades granulares y roles de Booking Pro.
 *
 * Solo se gestionan capacidades `bkp_*`: nunca se tocan capacidades del núcleo de WP.
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	public const CUSTOM_ROLE_PREFIX = 'bkp_custom_';

	/** @return array<string,string> capacidad => etiqueta */
	public static function all(): array {
		return array(
			'bkp_view_dashboard'      => __( 'Ver el dashboard', 'booking-pro' ),
			'bkp_view_all_bookings'   => __( 'Ver reservas de todos los profesionales', 'booking-pro' ),
			'bkp_manage_bookings'     => __( 'Crear y gestionar reservas', 'booking-pro' ),
			'bkp_manage_services'     => __( 'Gestionar servicios', 'booking-pro' ),
			'bkp_manage_professionals' => __( 'Gestionar profesionales y horarios', 'booking-pro' ),
			'bkp_manage_branches'     => __( 'Gestionar sucursales', 'booking-pro' ),
			'bkp_manage_customers'    => __( 'Gestionar clientes', 'booking-pro' ),
			'bkp_view_payments'       => __( 'Ver pagos', 'booking-pro' ),
			'bkp_refund_payments'     => __( 'Reembolsar pagos', 'booking-pro' ),
			'bkp_manage_coupons'      => __( 'Gestionar cupones', 'booking-pro' ),
			'bkp_manage_automations'  => __( 'Gestionar automatizaciones y plantillas', 'booking-pro' ),
			'bkp_manage_integrations' => __( 'Gestionar integraciones', 'booking-pro' ),
			'bkp_view_reports'        => __( 'Ver reportes', 'booking-pro' ),
			'bkp_export_data'         => __( 'Exportar datos (CSV)', 'booking-pro' ),
			'bkp_manage_settings'     => __( 'Gestionar configuración', 'booking-pro' ),
			'bkp_manage_roles'        => __( 'Gestionar roles y permisos', 'booking-pro' ),
			'bkp_view_audit'          => __( 'Ver auditoría', 'booking-pro' ),
		);
	}

	/** @return array<string,array{label:string,caps:string[]}> */
	public static function default_roles(): array {
		$all = array_keys( self::all() );
		return array(
			'bkp_manager'      => array(
				'label' => __( 'Gerente de reservas', 'booking-pro' ),
				'caps'  => array_values( array_diff( $all, array( 'bkp_manage_roles' ) ) ),
			),
			'bkp_receptionist' => array(
				'label' => __( 'Recepcionista', 'booking-pro' ),
				'caps'  => array( 'bkp_view_dashboard', 'bkp_view_all_bookings', 'bkp_manage_bookings', 'bkp_manage_customers', 'bkp_view_payments' ),
			),
			'bkp_professional' => array(
				'label' => __( 'Profesional', 'booking-pro' ),
				'caps'  => array( 'bkp_view_dashboard', 'bkp_manage_bookings' ),
			),
		);
	}

	public static function install(): void {
		foreach ( self::default_roles() as $slug => $def ) {
			$role = get_role( $slug );
			if ( ! $role ) {
				$role = add_role( $slug, $def['label'], array( 'read' => true ) );
			}
			if ( $role ) {
				foreach ( $def['caps'] as $cap ) {
					$role->add_cap( $cap );
				}
			}
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_keys( self::all() ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	public static function uninstall(): void {
		global $wp_roles;
		if ( ! isset( $wp_roles ) ) {
			$wp_roles = wp_roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		$caps = array_keys( self::all() );
		foreach ( $wp_roles->role_objects as $name => $role ) {
			foreach ( $caps as $cap ) {
				$role->remove_cap( $cap );
			}
			if ( isset( self::default_roles()[ $name ] ) || 0 === strpos( $name, self::CUSTOM_ROLE_PREFIX ) ) {
				remove_role( $name );
			}
		}
	}

	/**
	 * Matriz de roles para la UI de permisos.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function roles_matrix(): array {
		$roles = wp_roles()->roles;
		$out   = array();
		foreach ( $roles as $slug => $data ) {
			$caps = array();
			foreach ( array_keys( self::all() ) as $cap ) {
				$caps[ $cap ] = ! empty( $data['capabilities'][ $cap ] );
			}
			$is_bkp = isset( self::default_roles()[ $slug ] ) || 0 === strpos( $slug, self::CUSTOM_ROLE_PREFIX );
			if ( ! $is_bkp && 'administrator' !== $slug && ! array_filter( $caps ) ) {
				continue; // Roles ajenos sin ninguna capacidad nuestra: no se listan.
			}
			$users = count_users();
			$out[] = array(
				'slug'     => $slug,
				'name'     => translate_user_role( $data['name'] ),
				'caps'     => $caps,
				'locked'   => 'administrator' === $slug,
				'custom'   => 0 === strpos( $slug, self::CUSTOM_ROLE_PREFIX ),
				'users'    => (int) ( $users['avail_roles'][ $slug ] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Fija las capacidades de un rol (solo claves bkp_*).
	 *
	 * @param string[] $caps
	 */
	public static function set_role_caps( string $slug, array $caps ): bool {
		if ( 'administrator' === $slug ) {
			return false;
		}
		$role = get_role( $slug );
		if ( ! $role ) {
			return false;
		}
		$known = array_keys( self::all() );
		$caps  = array_intersect( $known, $caps );
		foreach ( $known as $cap ) {
			if ( in_array( $cap, $caps, true ) ) {
				$role->add_cap( $cap );
			} else {
				$role->remove_cap( $cap );
			}
		}
		return true;
	}

	/** Crea un rol personalizado y devuelve su slug (o '' si falla). */
	public static function create_custom_role( string $name, array $caps ): string {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return '';
		}
		$slug = self::CUSTOM_ROLE_PREFIX . substr( sanitize_key( remove_accents( $name ) ), 0, 30 );
		if ( get_role( $slug ) ) {
			return '';
		}
		add_role( $slug, $name, array( 'read' => true ) );
		self::set_role_caps( $slug, $caps );
		return $slug;
	}

	public static function delete_custom_role( string $slug ): bool {
		if ( 0 !== strpos( $slug, self::CUSTOM_ROLE_PREFIX ) || ! get_role( $slug ) ) {
			return false;
		}
		$users = get_users( array( 'role' => $slug, 'number' => 1, 'fields' => 'ID' ) );
		if ( $users ) {
			return false;
		}
		remove_role( $slug );
		return true;
	}

	/**
	 * Si el usuario no puede ver todas las reservas, devuelve el ID de su ficha de
	 * profesional (o -1 si no tiene) para acotar consultas. null = sin restricción.
	 */
	public static function professional_scope(): ?int {
		if ( current_user_can( 'bkp_view_all_bookings' ) ) {
			return null;
		}
		$id = \BookingPro\Plugin::instance()->professionals()->id_for_user( get_current_user_id() );
		return $id ? $id : -1;
	}
}
