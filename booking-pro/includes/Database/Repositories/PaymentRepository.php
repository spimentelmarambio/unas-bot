<?php
/**
 * Pagos y reembolsos.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;
use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class PaymentRepository extends Repository {

	protected const TABLE = 'payments';

	protected function fields(): array {
		return array(
			'booking_id'         => 'd',
			'gateway'            => 's',
			'kind'               => 's',
			'status'             => 's',
			'amount'             => 'f',
			'currency'           => 's',
			'buy_order'          => 's',
			'session_id'         => 's',
			'token'              => 's',
			'authorization_code' => 's',
			'card_last4'         => 's',
			'payment_type'       => 's',
			'installments'       => 'd',
			'response_code'      => 's',
			'parent_id'          => 'd',
			'failure_reason'     => 's',
			'environment'        => 's',
			'raw'                => 'json',
			'paid_at'            => 'dt?',
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function for_booking( int $booking_id ): array {
		return $this->query( array( 'where' => array( 'booking_id' => $booking_id ), 'order_by' => 'id', 'order' => 'ASC', 'per_page' => 0 ) )['items'];
	}

	/** Bloquea la fila de pago dentro de una transacción y la devuelve. */
	public function lock( int $id ): ?array {
		global $wpdb;
		$t   = $this->table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d FOR UPDATE", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $this->decode( $row ) : null;
	}

	/**
	 * Listado con datos de reserva y cliente.
	 *
	 * @param array<string,mixed> $f status, gateway, kind, from, to, search, booking_id, page, per_page
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function list_detailed( array $f ): array {
		global $wpdb;
		$p  = $this->table();
		$b  = Schema::table( 'bookings' );
		$c  = Schema::table( 'customers' );
		$sv = Schema::table( 'services' );

		$where = array();
		$args  = array();
		foreach ( array( 'status', 'gateway', 'kind' ) as $col ) {
			if ( ! empty( $f[ $col ] ) ) {
				$where[] = "p.{$col} = %s";
				$args[]  = (string) $f[ $col ];
			}
		}
		if ( ! empty( $f['booking_id'] ) ) {
			$where[] = 'p.booking_id = %d';
			$args[]  = (int) $f['booking_id'];
		}
		if ( ! empty( $f['customer_id'] ) ) {
			$where[] = 'b.customer_id = %d';
			$args[]  = (int) $f['customer_id'];
		}
		if ( ! empty( $f['from'] ) ) {
			$where[] = 'p.created_at >= %s';
			$args[]  = $f['from'];
		}
		if ( ! empty( $f['to'] ) ) {
			$where[] = 'p.created_at < %s';
			$args[]  = $f['to'];
		}
		if ( ! empty( $f['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $f['search'] ) . '%';
			$where[] = '(p.buy_order LIKE %s OR p.authorization_code LIKE %s OR b.code LIKE %s OR c.email LIKE %s OR CONCAT(c.first_name, " ", c.last_name) LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like );
		}
		$sql_where = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$from      = "FROM {$p} p LEFT JOIN {$b} b ON b.id = p.booking_id LEFT JOIN {$c} c ON c.id = b.customer_id LEFT JOIN {$sv} s ON s.id = b.service_id";

		$count = "SELECT COUNT(*) {$from} {$sql_where}";
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count, $args ) ) : $wpdb->get_var( $count ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$sql      = "SELECT p.*, b.code AS booking_code, b.start_at AS booking_start, c.email AS customer_email,
				CONCAT(c.first_name, ' ', c.last_name) AS customer_name, s.name AS service_name
			{$from} {$sql_where} ORDER BY p.id DESC";
		$per_page = (int) ( $f['per_page'] ?? 25 );
		$q_args   = $args;
		if ( $per_page > 0 ) {
			$per_page = min( 5000, $per_page );
			$sql     .= ' LIMIT %d OFFSET %d';
			$q_args[] = $per_page;
			$q_args[] = ( max( 1, (int) ( $f['page'] ?? 1 ) ) - 1 ) * $per_page;
		}
		$rows  = $q_args ? $wpdb->get_results( $wpdb->prepare( $sql, $q_args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$items = array();
		foreach ( (array) $rows as $row ) {
			$extra = array(
				'booking_code'   => $row['booking_code'],
				'booking_start'  => $row['booking_start'],
				'customer_email' => $row['customer_email'],
				'customer_name'  => trim( (string) $row['customer_name'] ),
				'service_name'   => $row['service_name'],
			);
			unset( $row['booking_code'], $row['booking_start'], $row['customer_email'], $row['customer_name'], $row['service_name'] );
			$dec = $this->decode( $row );
			unset( $dec['raw'], $dec['token'] ); // Datos crudos y token no se exponen en listados.
			$items[] = array_merge( $dec, $extra );
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
