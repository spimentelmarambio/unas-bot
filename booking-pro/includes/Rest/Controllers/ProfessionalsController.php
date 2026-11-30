<?php
/**
 * Profesionales: ficha, servicios que atienden, sucursales y horario semanal.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Database\Repository;
use BookingPro\Rest\CrudController;

defined( 'ABSPATH' ) || exit;

final class ProfessionalsController extends CrudController {

	protected function base(): string {
		return 'professionals';
	}

	protected function repo(): Repository {
		return $this->plugin()->professionals();
	}

	protected function cap(): string {
		return 'bkp_manage_professionals';
	}

	protected function read_caps(): array {
		return array( 'bkp_manage_professionals', 'bkp_view_dashboard', 'bkp_manage_bookings', 'bkp_manage_services', 'bkp_view_reports' );
	}

	protected function object_type(): string {
		return 'professional';
	}

	protected function search_cols(): array {
		return array( 'name', 'email', 'title' );
	}

	protected function rules(): array {
		return array(
			'name'       => array( 'type' => 'str', 'required' => true, 'label' => __( 'El nombre', 'booking-pro' ) ),
			'title'      => array( 'type' => 'str', 'default' => '' ),
			'email'      => array( 'type' => 'email', 'default' => '' ),
			'phone'      => array( 'type' => 'str', 'max' => 60, 'default' => '' ),
			'bio'        => array( 'type' => 'text', 'default' => '' ),
			'photo_id'   => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'color'      => array( 'type' => 'color', 'default' => '#0B2A5B' ),
			'wp_user_id' => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'status'     => array( 'type' => 'enum', 'values' => array( 'active', 'inactive' ), 'default' => 'active' ),
			'sort_order' => array( 'type' => 'int', 'default' => 0 ),
		);
	}

	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		if ( ! empty( $data['wp_user_id'] ) ) {
			if ( ! get_userdata( (int) $data['wp_user_id'] ) ) {
				return $this->invalid( array( 'wp_user_id' => __( 'El usuario de WordPress no existe.', 'booking-pro' ) ) );
			}
			$taken = $this->plugin()->professionals()->id_for_user( (int) $data['wp_user_id'] );
			if ( $taken && ( ! $existing || $taken !== (int) $existing['id'] ) ) {
				return $this->invalid( array( 'wp_user_id' => __( 'Ese usuario ya está vinculado a otro profesional.', 'booking-pro' ) ) );
			}
		}
		return $data;
	}

	protected function after_save( int $id, array $body, bool $created ) {
		$repo = $this->plugin()->professionals();
		if ( isset( $body['services'] ) ) {
			$valid = $this->plugin()->services()->find_many( array_map( static fn( $l ) => (int) ( $l['service_id'] ?? 0 ), (array) $body['services'] ) );
			$links = array_values( array_filter( (array) $body['services'], static fn( $l ) => isset( $valid[ (int) ( $l['service_id'] ?? 0 ) ] ) ) );
			$repo->set_services( $id, $links );
		}
		if ( isset( $body['branches'] ) ) {
			$repo->set_branches( $id, array_keys( $this->plugin()->branches()->find_many( (array) $body['branches'] ) ) );
		}
		if ( isset( $body['schedule'] ) ) {
			// Solo se aceptan horarios en sucursales donde el profesional trabaja.
			$allowed = $repo->branch_ids( $id );
			$rows    = array_values( array_filter( (array) $body['schedule'], static fn( $r ) => in_array( (int) ( $r['branch_id'] ?? 0 ), $allowed, true ) ) );
			$res     = $this->plugin()->repo( 'schedules' )->replace( $id, $rows );
			if ( true !== $res ) {
				return new \WP_Error( 'bkp_schedule', (string) $res, array( 'status' => 422 ) );
			}
		}
		return true;
	}

	protected function present( array $row ): array {
		$id                  = (int) $row['id'];
		$row                 = $this->plugin()->professionals()->with_links( $row );
		$row['schedule']     = array_map(
			static fn( $r ) => array(
				'branch_id'  => (int) $r['branch_id'],
				'weekday'    => (int) $r['weekday'],
				'start_time' => $r['start_time'],
				'end_time'   => $r['end_time'],
			),
			$this->plugin()->repo( 'schedules' )->for_professional( $id )
		);
		$row['photo_url']    = $row['photo_id'] ? (string) wp_get_attachment_image_url( (int) $row['photo_id'], 'medium' ) : '';
		$google              = $this->plugin()->repo( 'google_accounts' )->for_professional( $id );
		$row['google']       = $google ? $this->plugin()->repo( 'google_accounts' )->public_view( $google ) : null;
		$user                = $row['wp_user_id'] ? get_userdata( (int) $row['wp_user_id'] ) : false;
		$row['wp_user_name'] = $user ? $user->display_name : '';
		return $row;
	}

	protected function before_delete( array $row ) {
		if ( $this->plugin()->bookings()->count( array( 'professional_id' => (int) $row['id'] ) ) > 0 ) {
			return new \WP_Error( 'bkp_in_use', __( 'Este profesional tiene reservas asociadas. Desactívalo en lugar de eliminarlo.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		$account = $this->plugin()->repo( 'google_accounts' )->for_professional( (int) $row['id'] );
		if ( $account ) {
			\BookingPro\Integrations\Google\OAuth::disconnect( (int) $account['id'] );
		}
		global $wpdb;
		foreach ( array( 'professional_services', 'professional_branches', 'schedules', 'time_off' ) as $t ) {
			$wpdb->delete( \BookingPro\Database\Schema::table( $t ), array( 'professional_id' => (int) $row['id'] ), array( '%d' ) );
		}
		return true;
	}

	public function register_routes(): void {
		parent::register_routes();
		register_rest_route(
			self::NS,
			'/wp-users',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => function ( \WP_REST_Request $req ) {
					$users = get_users(
						array(
							'search'         => '*' . esc_attr( (string) $req->get_param( 'search' ) ) . '*',
							'number'         => 30,
							'fields'         => array( 'ID', 'display_name', 'user_email' ),
							'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
						)
					);
					return $this->ok( array_map( static fn( $u ) => array( 'id' => (int) $u->ID, 'name' => $u->display_name, 'email' => $u->user_email ), $users ) );
				},
				'permission_callback' => $this->can( 'bkp_manage_professionals' ),
			)
		);
	}
}
