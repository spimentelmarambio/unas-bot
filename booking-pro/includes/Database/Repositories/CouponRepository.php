<?php
/**
 * Cupones y sus usos.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;
use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class CouponRepository extends Repository {

	protected const TABLE = 'coupons';

	protected function fields(): array {
		return array(
			'code'               => 's',
			'description'        => 's',
			'type'               => 's',
			'value'              => 'f',
			'max_discount'       => 'f?',
			'min_amount'         => 'f',
			'usage_limit'        => 'd',
			'per_customer_limit' => 'd',
			'used_count'         => 'd',
			'starts_at'          => 'dt?',
			'ends_at'            => 'dt?',
			'service_ids'        => 'json',
			'status'             => 's',
		);
	}

	/** @return array<string,mixed>|null */
	public function find_by_code( string $code ): ?array {
		return $this->find_by( 'code', strtoupper( trim( $code ) ) );
	}

	/**
	 * Reserva un uso de forma atómica (respeta el límite global).
	 */
	public function take_use( int $coupon_id ): bool {
		global $wpdb;
		$t    = $this->table();
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET used_count = used_count + 1 WHERE id = %d AND (usage_limit = 0 OR used_count < usage_limit)", $coupon_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === (int) $rows;
	}

	public function release_use( int $coupon_id ): void {
		global $wpdb;
		$t = $this->table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET used_count = GREATEST(used_count - 1, 0) WHERE id = %d", $coupon_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function customer_uses( int $coupon_id, int $customer_id ): int {
		global $wpdb;
		$t = Schema::table( 'coupon_redemptions' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE coupon_id = %d AND customer_id = %d AND released = 0", $coupon_id, $customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function add_redemption( int $coupon_id, int $booking_id, int $customer_id, float $amount ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'coupon_redemptions' ),
			array(
				'coupon_id'   => $coupon_id,
				'booking_id'  => $booking_id,
				'customer_id' => $customer_id,
				'amount'      => $amount,
				'released'    => 0,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%d', '%f', '%d', '%s' )
		);
	}

	/** Marca el uso como liberado (reserva cancelada/expirada) y devuelve el cupo. */
	public function release_redemption( int $booking_id ): void {
		global $wpdb;
		$t   = Schema::table( 'coupon_redemptions' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE booking_id = %d AND released = 0", $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $row ) {
			$wpdb->update( $t, array( 'released' => 1 ), array( 'id' => (int) $row['id'] ), array( '%d' ), array( '%d' ) );
			$this->release_use( (int) $row['coupon_id'] );
		}
	}
}
