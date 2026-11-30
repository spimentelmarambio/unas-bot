<?php
/**
 * Clientes (CRM).
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Booking\Statuses;
use BookingPro\Database\Repository;
use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class CustomerRepository extends Repository {

	protected const TABLE = 'customers';

	protected function fields(): array {
		return array(
			'wp_user_id'        => 'd',
			'first_name'        => 's',
			'last_name'         => 's',
			'rut'               => 's',
			'email'             => 's',
			'phone'             => 's',
			'notes'             => 's?',
			'tags'              => 'json',
			'comm_email'        => 'd',
			'comm_whatsapp'     => 'd',
			'marketing_consent' => 'd',
			'consent_at'        => 'dt?',
			'consent_version'   => 's',
			'visits'            => 'd',
			'total_spent'       => 'f',
			'last_booking_at'   => 'dt?',
			'anonymized'        => 'd',
		);
	}

	/** @return array<string,mixed>|null */
	public function find_by_email( string $email ): ?array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return null;
		}
		$t   = $this->table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE email = %s AND anonymized = 0 ORDER BY id ASC LIMIT 1", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $this->decode( $row ) : null;
	}

	/** @return array<string,mixed>|null */
	public function find_by_rut( string $rut ): ?array {
		global $wpdb;
		if ( '' === $rut ) {
			return null;
		}
		$t   = $this->table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE rut = %s AND anonymized = 0 ORDER BY id ASC LIMIT 1", $rut ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $this->decode( $row ) : null;
	}

	/**
	 * Lista con búsqueda avanzada.
	 *
	 * @param array<string,mixed> $f search, tag, has_bookings (bool), min_visits, last_from, last_to, marketing (bool), page, per_page, order_by, order
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function search( array $f ): array {
		global $wpdb;
		$t     = $this->table();
		$where = array( 'anonymized = 0' );
		$args  = array();
		if ( ! empty( $f['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $f['search'] ) . '%';
			$where[] = '(first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name, " ", last_name) LIKE %s OR email LIKE %s OR phone LIKE %s OR rut LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like, $like );
		}
		if ( ! empty( $f['tag'] ) ) {
			$where[] = 'tags LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( wp_json_encode( (string) $f['tag'], JSON_UNESCAPED_UNICODE ) ) . '%';
		}
		if ( ! empty( $f['min_visits'] ) ) {
			$where[] = 'visits >= %d';
			$args[]  = (int) $f['min_visits'];
		}
		if ( ! empty( $f['last_from'] ) ) {
			$where[] = 'last_booking_at >= %s';
			$args[]  = $f['last_from'];
		}
		if ( ! empty( $f['last_to'] ) ) {
			$where[] = 'last_booking_at < %s';
			$args[]  = $f['last_to'];
		}
		if ( ! empty( $f['marketing'] ) ) {
			$where[] = 'marketing_consent = 1';
		}
		$sql_where = 'WHERE ' . implode( ' AND ', $where );

		$count = "SELECT COUNT(*) FROM {$t} {$sql_where}";
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count, $args ) ) : $wpdb->get_var( $count ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$cols     = array( 'created_at', 'last_booking_at', 'visits', 'total_spent', 'first_name', 'last_name', 'id' );
		$order_by = in_array( ( $f['order_by'] ?? '' ), $cols, true ) ? $f['order_by'] : 'created_at';
		$order    = 'ASC' === strtoupper( (string) ( $f['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$per_page = (int) ( $f['per_page'] ?? 25 );
		$sql      = "SELECT * FROM {$t} {$sql_where} ORDER BY {$order_by} {$order}, id {$order}";
		$q_args   = $args;
		if ( $per_page > 0 ) {
			$per_page = min( 5000, $per_page );
			$sql     .= ' LIMIT %d OFFSET %d';
			$q_args[] = $per_page;
			$q_args[] = ( max( 1, (int) ( $f['page'] ?? 1 ) ) - 1 ) * $per_page;
		}
		$rows = $q_args ? $wpdb->get_results( $wpdb->prepare( $sql, $q_args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items' => array_map( array( $this, 'decode' ), (array) $rows ),
			'total' => $total,
		);
	}

	/** Recalcula visitas, gasto y última reserva a partir de las reservas. */
	public function refresh_stats( int $customer_id ): void {
		global $wpdb;
		$b   = Schema::table( 'bookings' );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM(CASE WHEN status IN ('confirmed','completed') THEN 1 ELSE 0 END) AS visits,
					SUM(CASE WHEN status IN ('confirmed','completed') THEN paid - refunded ELSE 0 END) AS spent,
					MAX(CASE WHEN status NOT IN ('cancelled','expired') THEN start_at END) AS last_at
				FROM {$b} WHERE customer_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$customer_id
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return;
		}
		$this->update(
			$customer_id,
			array(
				'visits'          => (int) $row['visits'],
				'total_spent'     => (float) $row['spent'],
				'last_booking_at' => $row['last_at'],
			)
		);
	}

	/** @return string[] Etiquetas únicas existentes. */
	public function all_tags(): array {
		global $wpdb;
		$t    = $this->table();
		$rows = $wpdb->get_col( "SELECT tags FROM {$t} WHERE tags IS NOT NULL AND tags <> '' AND tags <> '[]' LIMIT 5000" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tags = array();
		foreach ( (array) $rows as $json ) {
			foreach ( (array) json_decode( (string) $json, true ) as $tag ) {
				if ( is_string( $tag ) && '' !== $tag ) {
					$tags[ $tag ] = true;
				}
			}
		}
		$out = array_keys( $tags );
		sort( $out );
		return $out;
	}
}
