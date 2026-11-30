<?php
/**
 * Profesionales y sus vínculos (servicios, sucursales).
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;
use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class ProfessionalRepository extends Repository {

	protected const TABLE = 'professionals';

	protected function fields(): array {
		return array(
			'wp_user_id' => 'd',
			'name'       => 's',
			'title'      => 's',
			'email'      => 's',
			'phone'      => 's',
			'bio'        => 's?',
			'photo_id'   => 'd',
			'color'      => 's',
			'status'     => 's',
			'sort_order' => 'd',
		);
	}

	public function id_for_user( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$row = $this->find_by( 'wp_user_id', $user_id );
		return $row ? (int) $row['id'] : 0;
	}

	/**
	 * @return array<int,array{service_id:int,price_override:?float,duration_override_min:?int}>
	 */
	public function service_links( int $professional_id ): array {
		global $wpdb;
		$table = Schema::table( 'professional_services' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT service_id, price_override, duration_override_min FROM {$table} WHERE professional_id = %d", $professional_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'service_id'            => (int) $r['service_id'],
				'price_override'        => null === $r['price_override'] ? null : (float) $r['price_override'],
				'duration_override_min' => null === $r['duration_override_min'] ? null : (int) $r['duration_override_min'],
			);
		}
		return $out;
	}

	/** @param array<int,array<string,mixed>> $links [{service_id, price_override?, duration_override_min?}] */
	public function set_services( int $professional_id, array $links ): void {
		$items = array();
		foreach ( $links as $l ) {
			$items[] = array(
				'id'                    => (int) ( $l['service_id'] ?? 0 ),
				'price_override'        => isset( $l['price_override'] ) && '' !== $l['price_override'] ? (float) $l['price_override'] : null,
				'duration_override_min' => isset( $l['duration_override_min'] ) && '' !== $l['duration_override_min'] ? max( 5, (int) $l['duration_override_min'] ) : null,
			);
		}
		$this->sync_pivot( 'professional_services', 'professional_id', $professional_id, 'service_id', $items, array( 'price_override', 'duration_override_min' ) );
	}

	/** @return int[] */
	public function branch_ids( int $professional_id ): array {
		global $wpdb;
		$table = Schema::table( 'professional_branches' );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT branch_id FROM {$table} WHERE professional_id = %d", $professional_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @param int[] $branch_ids */
	public function set_branches( int $professional_id, array $branch_ids ): void {
		$this->sync_pivot( 'professional_branches', 'professional_id', $professional_id, 'branch_id', $branch_ids );
	}

	/**
	 * Profesionales activos que dan un servicio en una sucursal.
	 *
	 * @return array<int,array<string,mixed>> con price_override y duration_override_min
	 */
	public function candidates( int $service_id, int $branch_id ): array {
		global $wpdb;
		$p   = $this->table();
		$ps  = Schema::table( 'professional_services' );
		$pb  = Schema::table( 'professional_branches' );
		$sql = "SELECT p.*, ps.price_override, ps.duration_override_min
			FROM {$p} p
			INNER JOIN {$ps} ps ON ps.professional_id = p.id AND ps.service_id = %d
			INNER JOIN {$pb} pb ON pb.professional_id = p.id AND pb.branch_id = %d
			WHERE p.status = 'active'
			ORDER BY p.sort_order ASC, p.name ASC";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $service_id, $branch_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$po                         = $r['price_override'];
			$do                         = $r['duration_override_min'];
			$r                          = $this->decode( $r );
			$r['price_override']        = null === $po ? null : (float) $po;
			$r['duration_override_min'] = null === $do ? null : (int) $do;
			$out[]                      = $r;
		}
		return $out;
	}

	/** Datos con vínculos para la UI de administración. */
	public function with_links( array $pro ): array {
		$pro['services'] = $this->service_links( (int) $pro['id'] );
		$pro['branches'] = $this->branch_ids( (int) $pro['id'] );
		return $pro;
	}
}
