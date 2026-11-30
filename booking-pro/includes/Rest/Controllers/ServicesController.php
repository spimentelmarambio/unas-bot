<?php
/**
 * Servicios.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Settings;
use BookingPro\Database\Repository;
use BookingPro\Rest\CrudController;
use BookingPro\Rest\Input;

defined( 'ABSPATH' ) || exit;

final class ServicesController extends CrudController {

	protected function base(): string {
		return 'services';
	}

	protected function repo(): Repository {
		return $this->plugin()->services();
	}

	protected function cap(): string {
		return 'bkp_manage_services';
	}

	protected function read_caps(): array {
		return array( 'bkp_manage_services', 'bkp_view_dashboard', 'bkp_manage_bookings', 'bkp_manage_professionals', 'bkp_manage_coupons', 'bkp_view_reports' );
	}

	protected function object_type(): string {
		return 'service';
	}

	protected function filters( \WP_REST_Request $req ): array {
		$where = parent::filters( $req );
		if ( $req->get_param( 'category_id' ) ) {
			$where['category_id'] = (int) $req->get_param( 'category_id' );
		}
		return $where;
	}

	protected function rules(): array {
		return array(
			'name'              => array( 'type' => 'str', 'required' => true, 'label' => __( 'El nombre', 'booking-pro' ) ),
			'description'       => array( 'type' => 'text', 'default' => '' ),
			'category_id'       => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'duration_min'      => array( 'type' => 'int', 'min' => 5, 'max' => 1440, 'required' => true, 'label' => __( 'La duración', 'booking-pro' ) ),
			'buffer_before_min' => array( 'type' => 'int', 'min' => 0, 'max' => 480, 'default' => 0 ),
			'buffer_after_min'  => array( 'type' => 'int', 'min' => 0, 'max' => 480, 'default' => 0 ),
			'price'             => array( 'type' => 'float', 'min' => 0, 'default' => 0 ),
			'currency'          => array( 'type' => 'enum', 'values' => array( 'CLP', 'USD', 'EUR' ), 'default' => Settings::str( 'general.currency' ) ),
			'capacity'          => array( 'type' => 'int', 'min' => 1, 'max' => 500, 'default' => 1 ),
			'is_online'         => array( 'type' => 'bool', 'default' => 0 ),
			'payment_mode'      => array( 'type' => 'enum', 'values' => array( 'inherit', 'none', 'optional', 'required' ), 'default' => 'inherit' ),
			'deposit_type'      => array( 'type' => 'enum', 'values' => array( 'inherit', 'none', 'percent', 'fixed' ), 'default' => 'inherit' ),
			'deposit_value'     => array( 'type' => 'float', 'min' => 0, 'default' => 0 ),
			'min_notice_min'    => array( 'type' => 'int', 'null' => true, 'min' => 0, 'default' => null ),
			'max_advance_days'  => array( 'type' => 'int', 'null' => true, 'min' => 1, 'max' => 730, 'default' => null ),
			'color'             => array( 'type' => 'color', 'default' => '#14B8A6' ),
			'image_id'          => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'status'            => array( 'type' => 'enum', 'values' => array( 'active', 'inactive' ), 'default' => 'active' ),
			'sort_order'        => array( 'type' => 'int', 'default' => 0 ),
		);
	}

	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		if ( isset( $data['name'] ) ) {
			$data['slug'] = Input::slug( (string) $data['name'] );
		}
		if ( isset( $data['deposit_type'] ) && 'percent' === $data['deposit_type'] && ( $data['deposit_value'] ?? 0 ) > 100 ) {
			return $this->invalid( array( 'deposit_value' => __( 'El abono porcentual no puede superar 100%.', 'booking-pro' ) ) );
		}
		return $data;
	}

	protected function after_save( int $id, array $body, bool $created ) {
		if ( isset( $body['branch_ids'] ) ) {
			$valid = array_keys( $this->plugin()->branches()->find_many( (array) $body['branch_ids'] ) );
			$this->plugin()->services()->set_branches( $id, $valid );
		}
		return true;
	}

	protected function present( array $row ): array {
		$row['branch_ids'] = $this->plugin()->services()->branch_ids( (int) $row['id'] );
		$row['image_url']  = $row['image_id'] ? (string) wp_get_attachment_image_url( (int) $row['image_id'], 'medium' ) : '';
		return $row;
	}

	protected function before_delete( array $row ) {
		if ( $this->plugin()->bookings()->count( array( 'service_id' => (int) $row['id'] ) ) > 0 ) {
			return new \WP_Error( 'bkp_in_use', __( 'Este servicio tiene reservas asociadas. Desactívalo en lugar de eliminarlo.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		global $wpdb;
		$wpdb->delete( \BookingPro\Database\Schema::table( 'service_branches' ), array( 'service_id' => (int) $row['id'] ), array( '%d' ) );
		$wpdb->delete( \BookingPro\Database\Schema::table( 'professional_services' ), array( 'service_id' => (int) $row['id'] ), array( '%d' ) );
		return true;
	}
}
