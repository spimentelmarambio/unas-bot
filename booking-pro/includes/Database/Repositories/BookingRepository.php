<?php
/**
 * Reservas.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Booking\Statuses;
use BookingPro\Database\Repository;
use BookingPro\Database\Schema;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class BookingRepository extends Repository {

	protected const TABLE = 'bookings';

	protected function fields(): array {
		return array(
			'code'              => 's',
			'customer_id'       => 'd',
			'service_id'        => 'd',
			'professional_id'   => 'd',
			'branch_id'         => 'd',
			'start_at'          => 'dt',
			'end_at'            => 'dt',
			'blocked_start_at'  => 'dt',
			'blocked_end_at'    => 'dt',
			'timezone'          => 's',
			'status'            => 's',
			'participants'      => 'd',
			'price'             => 'f',
			'discount'          => 'f',
			'total'             => 'f',
			'deposit_due'       => 'f',
			'paid'              => 'f',
			'refunded'          => 'f',
			'currency'          => 's',
			'payment_status'    => 's',
			'coupon_id'         => 'd',
			'coupon_code'       => 's',
			'source'            => 's',
			'notes'             => 's?',
			'internal_notes'    => 's?',
			'meeting_url'       => 's',
			'google_event_id'   => 's',
			'google_account_id' => 'd',
			'attribution'       => 'json',
			'ga_client_id'      => 's',
			'series_id'         => 's',
			'cancel_reason'     => 's',
			'cancelled_by'      => 's',
			'cancelled_at'      => 'dt?',
			'hold_expires_at'   => 'dt?',
			'needs_review'      => 'd',
		);
	}

	/** @return array<string,mixed>|null */
	public function find_by_code( string $code ): ?array {
		return $this->find_by( 'code', strtoupper( trim( $code ) ) );
	}

	/** Agrega timestamps numéricos útiles a una fila. */
	public function with_ts( array $b ): array {
		$b['start_ts'] = Tz::from_mysql( $b['start_at'] );
		$b['end_ts']   = Tz::from_mysql( $b['end_at'] );
		return $b;
	}

	/**
	 * Reservas que bloquean disponibilidad de un profesional en un rango (UTC).
	 * Excluye retenciones de pago ya vencidas.
	 *
	 * @param int[] $professional_ids
	 * @return array<int,array<string,mixed>>
	 */
	public function blocking_in_range( array $professional_ids, int $from_ts, int $to_ts, int $exclude_id = 0 ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $professional_ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$t        = $this->table();
		$ph       = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$active   = Statuses::blocking();
		$ph_stat  = implode( ',', array_fill( 0, count( $active ), '%s' ) );
		$args     = array_merge( $ids, $active, array( gmdate( 'Y-m-d H:i:s' ), Tz::to_mysql( $to_ts ), Tz::to_mysql( $from_ts ), $exclude_id ) );
		$sql      = "SELECT * FROM {$t}
			WHERE professional_id IN ({$ph})
			  AND status IN ({$ph_stat})
			  AND (status <> 'pending_payment' OR hold_expires_at IS NULL OR hold_expires_at > %s)
			  AND blocked_start_at < %s AND blocked_end_at > %s
			  AND id <> %d";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( fn( $r ) => $this->with_ts( $this->decode( $r ) ), (array) $rows );
	}

	/**
	 * Reservas de un profesional que chocan con un candidato (núcleo vs bloqueo ampliado, ambos sentidos).
	 * Se usa DENTRO de la transacción con el profesional bloqueado.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function conflicts( int $professional_id, int $start, int $end, int $blocked_start, int $blocked_end, int $exclude_id = 0 ): array {
		global $wpdb;
		$t       = $this->table();
		$active  = Statuses::blocking();
		$ph_stat = implode( ',', array_fill( 0, count( $active ), '%s' ) );
		$args    = array_merge(
			array( $professional_id ),
			$active,
			array(
				gmdate( 'Y-m-d H:i:s' ),
				$exclude_id,
				Tz::to_mysql( $blocked_end ),
				Tz::to_mysql( $blocked_start ),
				Tz::to_mysql( $end ),
				Tz::to_mysql( $start ),
			)
		);
		$sql     = "SELECT * FROM {$t}
			WHERE professional_id = %d
			  AND status IN ({$ph_stat})
			  AND (status <> 'pending_payment' OR hold_expires_at IS NULL OR hold_expires_at > %s)
			  AND id <> %d
			  AND ( (start_at < %s AND end_at > %s) OR (blocked_start_at < %s AND blocked_end_at > %s) )";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( fn( $r ) => $this->with_ts( $this->decode( $r ) ), (array) $rows );
	}

	/**
	 * Listado con datos relacionados (cliente, servicio, profesional, sucursal).
	 *
	 * @param array<string,mixed> $f from, to (UTC 'Y-m-d H:i:s'), status[], branch_id, professional_id, service_id, customer_id,
	 *                               payment_status, search, source, page, per_page, order_by, order, scope_professional (int|null)
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function list_detailed( array $f ): array {
		global $wpdb;
		$b  = $this->table();
		$c  = Schema::table( 'customers' );
		$s  = Schema::table( 'services' );
		$p  = Schema::table( 'professionals' );
		$br = Schema::table( 'branches' );

		$where = array();
		$args  = array();
		if ( ! empty( $f['from'] ) ) {
			$where[] = 'b.start_at >= %s';
			$args[]  = $f['from'];
		}
		if ( ! empty( $f['to'] ) ) {
			$where[] = 'b.start_at < %s';
			$args[]  = $f['to'];
		}
		if ( ! empty( $f['status'] ) ) {
			$st      = array_values( array_intersect( (array) $f['status'], Statuses::all() ) );
			$where[] = $st ? 'b.status IN (' . implode( ',', array_fill( 0, count( $st ), '%s' ) ) . ')' : '1=0';
			array_push( $args, ...$st );
		}
		foreach ( array( 'branch_id', 'professional_id', 'service_id', 'customer_id' ) as $col ) {
			if ( ! empty( $f[ $col ] ) ) {
				$where[] = "b.{$col} = %d";
				$args[]  = (int) $f[ $col ];
			}
		}
		if ( isset( $f['scope_professional'] ) && null !== $f['scope_professional'] ) {
			$where[] = 'b.professional_id = %d';
			$args[]  = (int) $f['scope_professional'];
		}
		if ( ! empty( $f['payment_status'] ) ) {
			$where[] = 'b.payment_status = %s';
			$args[]  = (string) $f['payment_status'];
		}
		if ( ! empty( $f['source'] ) ) {
			$where[] = 'b.source = %s';
			$args[]  = (string) $f['source'];
		}
		if ( ! empty( $f['needs_review'] ) ) {
			$where[] = 'b.needs_review = 1';
		}
		if ( ! empty( $f['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $f['search'] ) . '%';
			$where[] = '(b.code LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR CONCAT(c.first_name, " ", c.last_name) LIKE %s OR c.email LIKE %s OR c.phone LIKE %s OR c.rut LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like, $like, $like );
		}
		$sql_where = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$from = "FROM {$b} b
			LEFT JOIN {$c} c ON c.id = b.customer_id
			LEFT JOIN {$s} s ON s.id = b.service_id
			LEFT JOIN {$p} p ON p.id = b.professional_id
			LEFT JOIN {$br} br ON br.id = b.branch_id";

		$count_sql = "SELECT COUNT(*) {$from} {$sql_where}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$order_cols = array( 'start_at', 'created_at', 'total', 'status', 'id' );
		$order_by   = in_array( ( $f['order_by'] ?? '' ), $order_cols, true ) ? $f['order_by'] : 'start_at';
		$order      = 'ASC' === strtoupper( (string) ( $f['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$per_page   = (int) ( $f['per_page'] ?? 25 );

		$sql = "SELECT b.*, c.first_name AS customer_first_name, c.last_name AS customer_last_name, c.email AS customer_email,
				c.phone AS customer_phone, c.rut AS customer_rut,
				s.name AS service_name, s.color AS service_color, p.name AS professional_name, p.color AS professional_color,
				br.name AS branch_name
			{$from} {$sql_where} ORDER BY b.{$order_by} {$order}, b.id {$order}";
		$q_args = $args;
		if ( $per_page > 0 ) {
			$per_page = min( 1000, $per_page );
			$sql     .= ' LIMIT %d OFFSET %d';
			$q_args[] = $per_page;
			$q_args[] = ( max( 1, (int) ( $f['page'] ?? 1 ) ) - 1 ) * $per_page;
		}
		$rows = $q_args ? $wpdb->get_results( $wpdb->prepare( $sql, $q_args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$items = array();
		$aliases = array( 'customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone', 'customer_rut', 'service_name', 'service_color', 'professional_name', 'professional_color', 'branch_name' );
		foreach ( (array) $rows as $row ) {
			$extra = array();
			foreach ( $aliases as $alias ) {
				$extra[ $alias ] = (string) ( $row[ $alias ] ?? '' );
				unset( $row[ $alias ] );
			}
			$decoded                       = $this->with_ts( $this->decode( $row ) );
			$decoded['customer_name']      = trim( $extra['customer_first_name'] . ' ' . $extra['customer_last_name'] );
			$decoded['customer_email']     = $extra['customer_email'];
			$decoded['customer_phone']     = $extra['customer_phone'];
			$decoded['customer_rut']       = $extra['customer_rut'];
			$decoded['service_name']       = $extra['service_name'];
			$decoded['service_color']      = $extra['service_color'];
			$decoded['professional_name']  = $extra['professional_name'];
			$decoded['professional_color'] = $extra['professional_color'];
			$decoded['branch_name']        = $extra['branch_name'];
			$items[]                       = $decoded;
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
