<?php
/**
 * Registro de eventos y errores (tabla bkp_logs) con redacción de datos sensibles.
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

use BookingPro\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Logger {

	private const SENSITIVE = array( 'token', 'secret', 'authorization', 'password', 'api_key', 'apikey', 'access_token', 'refresh_token', 'client_secret', 'tbk-api-key-secret', 'card_number' );

	/** @param array<string,mixed> $context */
	public static function debug( string $channel, string $message, array $context = array() ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			self::write( 'debug', $channel, $message, $context );
		}
	}

	/** @param array<string,mixed> $context */
	public static function info( string $channel, string $message, array $context = array() ): void {
		self::write( 'info', $channel, $message, $context );
	}

	/** @param array<string,mixed> $context */
	public static function warning( string $channel, string $message, array $context = array() ): void {
		self::write( 'warning', $channel, $message, $context );
	}

	/** @param array<string,mixed> $context */
	public static function error( string $channel, string $message, array $context = array() ): void {
		self::write( 'error', $channel, $message, $context );
	}

	/** @param array<string,mixed> $context */
	private static function write( string $level, string $channel, string $message, array $context ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}
		$context = self::redact( $context );
		$json    = wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );

		// Evita que un fallo de la BD de logs provoque errores en cascada.
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->insert(
			Schema::table( 'logs' ),
			array(
				'level'      => $level,
				'channel'    => substr( $channel, 0, 40 ),
				'message'    => substr( $message, 0, 1000 ),
				'context'    => false === $json ? '{}' : $json,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );

		if ( 'error' === $level && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( '[booking-pro][%s] %s', $channel, $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * @param mixed $data
	 * @return mixed
	 */
	public static function redact( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( $data as $key => $value ) {
			$lower = strtolower( (string) $key );
			$hit   = false;
			foreach ( self::SENSITIVE as $needle ) {
				if ( false !== strpos( $lower, $needle ) ) {
					$hit = true;
					break;
				}
			}
			$out[ $key ] = $hit ? '[redacted]' : self::redact( $value );
		}
		return $out;
	}

	/** Borra registros antiguos y limita el tamaño de la tabla. */
	public static function prune( int $days = 30, int $max_rows = 20000 ): void {
		global $wpdb;
		$table = Schema::table( 'logs' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $count > $max_rows ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $count - $max_rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}
