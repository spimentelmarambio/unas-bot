<?php
/**
 * Servicios.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;
use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class ServiceRepository extends Repository {

	protected const TABLE = 'services';

	protected function fields(): array {
		return array(
			'name'              => 's',
			'slug'              => 's',
			'description'       => 's?',
			'category_id'       => 'd',
			'duration_min'      => 'd',
			'buffer_before_min' => 'd',
			'buffer_after_min'  => 'd',
			'price'             => 'f',
			'currency'          => 's',
			'capacity'          => 'd',
			'is_online'         => 'd',
			'payment_mode'      => 's',
			'deposit_type'      => 's',
			'deposit_value'     => 'f',
			'min_notice_min'    => 'd?',
			'max_advance_days'  => 'd?',
			'color'             => 's',
			'image_id'          => 'd',
			'status'            => 's',
			'sort_order'        => 'd',
		);
	}

	/** @return int[] */
	public function branch_ids( int $service_id ): array {
		global $wpdb;
		$table = Schema::table( 'service_branches' );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT branch_id FROM {$table} WHERE service_id = %d", $service_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int[] $service_ids
	 * @return array<int,int[]> service_id => branch_ids
	 */
	public function branch_map( array $service_ids ): array {
		global $wpdb;
		$service_ids = array_values( array_filter( array_map( 'intval', $service_ids ) ) );
		$out         = array_fill_keys( $service_ids, array() );
		if ( ! $service_ids ) {
			return $out;
		}
		$table = Schema::table( 'service_branches' );
		$ph    = implode( ',', array_fill( 0, count( $service_ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT service_id, branch_id FROM {$table} WHERE service_id IN ({$ph})", $service_ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['service_id'] ][] = (int) $r['branch_id'];
		}
		return $out;
	}

	/** @param int[] $branch_ids */
	public function set_branches( int $service_id, array $branch_ids ): void {
		$this->sync_pivot( 'service_branches', 'service_id', $service_id, 'branch_id', $branch_ids );
	}

	/**
	 * Servicios activos ofrecidos en una sucursal.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function for_branch( int $branch_id ): array {
		global $wpdb;
		$t   = $this->table();
		$pv  = Schema::table( 'service_branches' );
		$sql = "SELECT s.* FROM {$t} s INNER JOIN {$pv} sb ON sb.service_id = s.id WHERE sb.branch_id = %d AND s.status = 'active' ORDER BY s.sort_order ASC, s.name ASC";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $branch_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( $this, 'decode' ), (array) $rows );
	}
}
