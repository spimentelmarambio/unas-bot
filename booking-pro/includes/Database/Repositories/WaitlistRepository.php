<?php
/**
 * Lista de espera.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;

defined( 'ABSPATH' ) || exit;

final class WaitlistRepository extends Repository {

	protected const TABLE = 'waitlist';

	protected function fields(): array {
		return array(
			'service_id'      => 'd',
			'professional_id' => 'd',
			'branch_id'       => 'd',
			'desired_date'    => 's',
			'name'            => 's',
			'email'           => 's',
			'phone'           => 's',
			'status'          => 's',
			'notified_at'     => 'dt?',
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function waiting_for( int $service_id, int $branch_id, string $date ): array {
		return $this->query(
			array(
				'where'    => array(
					'service_id'   => $service_id,
					'branch_id'    => $branch_id,
					'desired_date' => $date,
					'status'       => 'waiting',
				),
				'order_by' => 'id',
				'order'    => 'ASC',
				'per_page' => 50,
			)
		)['items'];
	}
}
