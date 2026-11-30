<?php
/**
 * Categorías de servicios.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;

defined( 'ABSPATH' ) || exit;

final class CategoryRepository extends Repository {

	protected const TABLE = 'service_categories';

	protected function fields(): array {
		return array(
			'name'       => 's',
			'slug'       => 's',
			'sort_order' => 'd',
		);
	}
}
