<?php
/**
 * Categorías de servicios.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Database\Repository;
use BookingPro\Rest\CrudController;
use BookingPro\Rest\Input;

defined( 'ABSPATH' ) || exit;

final class CategoriesController extends CrudController {

	protected function base(): string {
		return 'categories';
	}

	protected function repo(): Repository {
		return $this->plugin()->repo( 'categories' );
	}

	protected function cap(): string {
		return 'bkp_manage_services';
	}

	protected function object_type(): string {
		return 'category';
	}

	protected function filters( \WP_REST_Request $req ): array {
		return array();
	}

	protected function rules(): array {
		return array(
			'name'       => array( 'type' => 'str', 'required' => true, 'label' => __( 'El nombre', 'booking-pro' ) ),
			'sort_order' => array( 'type' => 'int', 'default' => 0 ),
		);
	}

	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		if ( isset( $data['name'] ) ) {
			$data['slug'] = Input::slug( (string) $data['name'] );
		}
		return $data;
	}

	protected function before_delete( array $row ) {
		global $wpdb;
		$wpdb->update( \BookingPro\Database\Schema::table( 'services' ), array( 'category_id' => 0 ), array( 'category_id' => (int) $row['id'] ), array( '%d' ), array( '%d' ) );
		return true;
	}
}
