<?php
/**
 * Sucursales.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class BranchRepository extends Repository {

	protected const TABLE = 'branches';

	protected function fields(): array {
		return array(
			'name'        => 's',
			'slug'        => 's',
			'description' => 's?',
			'address'     => 's',
			'city'        => 's',
			'region'      => 's',
			'country'     => 's',
			'lat'         => 'f?',
			'lng'         => 'f?',
			'phone'       => 's',
			'email'       => 's',
			'timezone'    => 's',
			'place_id'    => 's',
			'status'      => 's',
			'sort_order'  => 'd',
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function active(): array {
		return $this->query( array( 'where' => array( 'status' => 'active' ), 'order_by' => 'sort_order', 'order' => 'ASC', 'per_page' => 0 ) )['items'];
	}

	/** Zona horaria efectiva de una sucursal. */
	public function timezone_of( array $branch ): string {
		$tz = (string) ( $branch['timezone'] ?? '' );
		return Tz::is_valid( $tz ) ? $tz : wp_timezone_string();
	}
}
