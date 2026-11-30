<?php
/**
 * Auditoría de acciones administrativas.
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Audit {

	/**
	 * @param mixed $before Estado anterior (se redacta).
	 * @param mixed $after  Estado posterior (se redacta).
	 */
	public static function record( string $action, string $object_type, int $object_id = 0, $before = null, $after = null ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'audit_log' ),
			array(
				'user_id'     => get_current_user_id(),
				'action'      => substr( $action, 0, 60 ),
				'object_type' => substr( $object_type, 0, 40 ),
				'object_id'   => $object_id,
				'before_data' => null === $before ? null : wp_json_encode( Logger::redact( (array) $before ), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ),
				'after_data'  => null === $after ? null : wp_json_encode( Logger::redact( (array) $after ), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ),
				'ip_hash'     => Request::ip_hash(),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * @param array<string,mixed> $args page, per_page, action, object_type, user_id
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		$table = Schema::table( 'audit_log' );
		$where = array( '1=1' );
		$vals  = array();
		foreach ( array( 'action' => '%s', 'object_type' => '%s', 'user_id' => '%d' ) as $col => $fmt ) {
			if ( ! empty( $args[ $col ] ) ) {
				$where[] = "{$col} = {$fmt}";
				$vals[]  = $args[ $col ];
			}
		}
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 30 ) ) );
		$offset   = max( 0, ( (int) ( $args['page'] ?? 1 ) - 1 ) * $per_page );
		$sql_w    = implode( ' AND ', $where );

		$total = (int) ( $vals
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}", $vals ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$q_vals = array_merge( $vals, array( $per_page, $offset ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY id DESC LIMIT %d OFFSET %d", $q_vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$users = array();
		foreach ( (array) $rows as &$row ) {
			$uid = (int) $row['user_id'];
			if ( ! isset( $users[ $uid ] ) ) {
				$u            = $uid ? get_userdata( $uid ) : false;
				$users[ $uid ] = $u ? $u->display_name : __( 'Sistema', 'booking-pro' );
			}
			$row['id']          = (int) $row['id'];
			$row['user_id']     = $uid;
			$row['object_id']   = (int) $row['object_id'];
			$row['user_name']   = $users[ $uid ];
			$row['before_data'] = $row['before_data'] ? json_decode( $row['before_data'], true ) : null;
			$row['after_data']  = $row['after_data'] ? json_decode( $row['after_data'], true ) : null;
		}
		unset( $row );

		return array(
			'items' => array_values( (array) $rows ),
			'total' => $total,
		);
	}
}
