<?php
/**
 * Cola y bitácora de notificaciones.
 *
 * @package BookingPro
 */

namespace BookingPro\Database\Repositories;

use BookingPro\Database\Repository;

defined( 'ABSPATH' ) || exit;

final class NotificationRepository extends Repository {

	protected const TABLE = 'notifications';

	protected function fields(): array {
		return array(
			'booking_id'   => 'd',
			'event_key'    => 's',
			'template'     => 's',
			'channel'      => 's',
			'audience'     => 's',
			'recipient'    => 's',
			'rcpt_hash'    => 's',
			'subject'      => 's',
			'body'         => 's?',
			'status'       => 's',
			'attempts'     => 'd',
			'scheduled_at' => 'dt',
			'sent_at'      => 'dt?',
			'last_error'   => 's',
		);
	}

	/**
	 * Encola de forma idempotente: si ya existe (booking, evento, canal, destinatario) no hace nada.
	 *
	 * @param array<string,mixed> $row
	 * @return int ID nuevo o 0 si ya existía.
	 */
	public function enqueue( array $row ): int {
		global $wpdb;
		$row['rcpt_hash'] = md5( strtolower( (string) ( $row['recipient'] ?? '' ) ) );
		$row['status']    = $row['status'] ?? 'pending';
		$row['attempts']  = 0;
		$t                = $this->table();

		$exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id FROM {$t} WHERE booking_id = %d AND event_key = %s AND channel = %s AND rcpt_hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $row['booking_id'],
				(string) $row['event_key'],
				(string) $row['channel'],
				$row['rcpt_hash']
			)
		);
		if ( $exists ) {
			return 0;
		}
		return $this->insert( $row );
	}

	/** @return array<int,array<string,mixed>> */
	public function due( int $limit = 25 ): array {
		global $wpdb;
		$t    = $this->table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'pending' AND scheduled_at <= %s ORDER BY scheduled_at ASC, id ASC LIMIT %d", gmdate( 'Y-m-d H:i:s' ), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( $this, 'decode' ), (array) $rows );
	}

	/** Intenta reclamar una fila para enviarla (evita envíos dobles entre procesos). */
	public function claim( int $id ): bool {
		global $wpdb;
		$t = $this->table();
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'sending', attempts = attempts + 1, updated_at = %s WHERE id = %d AND status = 'pending'", gmdate( 'Y-m-d H:i:s' ), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Cancela recordatorios pendientes de una reserva (p.ej. al cancelar/reprogramar). */
	public function cancel_pending( int $booking_id, string $prefix = 'reminder' ): void {
		global $wpdb;
		$t = $this->table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'cancelled', updated_at = %s WHERE booking_id = %d AND status = 'pending' AND event_key LIKE %s", gmdate( 'Y-m-d H:i:s' ), $booking_id, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Rescata filas atascadas en "sending" (proceso caído). */
	public function rescue_stuck(): void {
		global $wpdb;
		$t = $this->table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'pending' WHERE status = 'sending' AND updated_at < %s", gmdate( 'Y-m-d H:i:s', time() - 600 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
