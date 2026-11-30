<?php
/**
 * Sucursales.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Database\Repository;
use BookingPro\Integrations\Google\Maps;
use BookingPro\Rest\CrudController;
use BookingPro\Rest\Input;

defined( 'ABSPATH' ) || exit;

final class BranchesController extends CrudController {

	protected function base(): string {
		return 'branches';
	}

	protected function repo(): Repository {
		return $this->plugin()->branches();
	}

	protected function cap(): string {
		return 'bkp_manage_branches';
	}

	protected function read_caps(): array {
		// Los selectores de otras pantallas (reservas, calendario, reportes) necesitan listar sucursales.
		return array( 'bkp_manage_branches', 'bkp_view_dashboard', 'bkp_manage_bookings', 'bkp_manage_services', 'bkp_manage_professionals' );
	}

	protected function object_type(): string {
		return 'branch';
	}

	protected function search_cols(): array {
		return array( 'name', 'address', 'city' );
	}

	protected function rules(): array {
		return array(
			'name'        => array( 'type' => 'str', 'required' => true, 'label' => __( 'El nombre', 'booking-pro' ) ),
			'description' => array( 'type' => 'text', 'default' => '' ),
			'address'     => array( 'type' => 'str', 'max' => 255, 'default' => '' ),
			'city'        => array( 'type' => 'str', 'max' => 120, 'default' => '' ),
			'region'      => array( 'type' => 'str', 'max' => 120, 'default' => '' ),
			'country'     => array( 'type' => 'str', 'max' => 2, 'default' => 'CL' ),
			'lat'         => array( 'type' => 'float', 'null' => true, 'min' => -90, 'max' => 90, 'default' => null ),
			'lng'         => array( 'type' => 'float', 'null' => true, 'min' => -180, 'max' => 180, 'default' => null ),
			'phone'       => array( 'type' => 'str', 'max' => 60, 'default' => '' ),
			'email'       => array( 'type' => 'email', 'default' => '' ),
			'timezone'    => array( 'type' => 'tz', 'default' => '' ),
			'place_id'    => array( 'type' => 'str', 'default' => '' ),
			'status'      => array( 'type' => 'enum', 'values' => array( 'active', 'inactive' ), 'default' => 'active' ),
			'sort_order'  => array( 'type' => 'int', 'default' => 0 ),
		);
	}

	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		if ( isset( $data['name'] ) ) {
			$data['slug'] = Input::slug( (string) $data['name'] );
		}
		return $data;
	}

	protected function present( array $row ): array {
		$row['directions_url'] = Maps::directions_url( $row );
		$row['embed_url']      = Maps::embed_url( $row );
		$row['timezone_effective'] = $this->plugin()->branches()->timezone_of( $row );
		return $row;
	}

	protected function before_delete( array $row ) {
		if ( $this->plugin()->bookings()->count( array( 'branch_id' => (int) $row['id'] ) ) > 0 ) {
			return new \WP_Error( 'bkp_in_use', __( 'Esta sucursal tiene reservas asociadas. Desactívala en lugar de eliminarla.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		global $wpdb;
		$wpdb->delete( \BookingPro\Database\Schema::table( 'service_branches' ), array( 'branch_id' => (int) $row['id'] ), array( '%d' ) );
		$wpdb->delete( \BookingPro\Database\Schema::table( 'professional_branches' ), array( 'branch_id' => (int) $row['id'] ), array( '%d' ) );
		$wpdb->delete( \BookingPro\Database\Schema::table( 'schedules' ), array( 'branch_id' => (int) $row['id'] ), array( '%d' ) );
		return true;
	}

	public function register_routes(): void {
		parent::register_routes();
		register_rest_route(
			self::NS,
			'/branches/geocode',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => function ( \WP_REST_Request $req ) {
					$address = sanitize_text_field( (string) ( $this->body( $req )['address'] ?? '' ) );
					if ( '' === $address ) {
						return $this->invalid( array( 'address' => __( 'Ingresa una dirección.', 'booking-pro' ) ) );
					}
					$res = Maps::geocode( $address );
					return is_wp_error( $res ) ? $res : $this->ok( $res );
				},
				'permission_callback' => $this->can( 'bkp_manage_branches' ),
			)
		);
	}
}
