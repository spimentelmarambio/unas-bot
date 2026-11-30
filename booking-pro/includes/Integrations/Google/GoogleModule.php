<?php
/**
 * Módulo Google: engancha reservas ↔ Calendar/Meet, disponibilidad externa, OAuth y analítica.
 *
 * @package BookingPro
 */

namespace BookingPro\Integrations\Google;

use BookingPro\Core\Cron;
use BookingPro\Core\Logger;
use BookingPro\Plugin;

defined( 'ABSPATH' ) || exit;

final class GoogleModule {

	private static ?CalendarSync $sync = null;

	public static function sync(): CalendarSync {
		if ( null === self::$sync ) {
			self::$sync = new CalendarSync( Plugin::instance() );
		}
		return self::$sync;
	}

	public static function register(): void {
		Analytics::register();

		add_action( 'bkp_booking_confirmed', static fn( array $b ) => self::sync()->enqueue( (int) $b['id'], 'upsert' ) );
		add_action( 'bkp_booking_rescheduled', static fn( array $new ) => self::sync()->enqueue( (int) $new['id'], 'upsert' ) );
		add_action( 'bkp_booking_cancelled', static fn( array $b ) => self::sync()->enqueue( (int) $b['id'], 'delete' ) );
		add_action( 'bkp_booking_expired', static fn( array $b ) => self::sync()->enqueue( (int) $b['id'], 'delete' ) );

		// Disponibilidad: los eventos ajenos del calendario del profesional bloquean horarios.
		add_filter(
			'bkp_external_busy',
			static function ( array $intervals, int $pro_id, int $from, int $to ): array {
				return array_merge( $intervals, self::sync()->busy_intervals( $pro_id, $from, $to ) );
			},
			10,
			4
		);

		// Los trabajos se ejecutan ANTES de enviar los correos (prioridad 4 < 5) para que el enlace de Meet exista.
		add_action( 'shutdown', static fn() => self::run_jobs_safely(), 4 );
		add_action(
			Cron::TICK,
			static function (): void {
				self::run_jobs_safely();
				try {
					self::sync()->pull_all();
				} catch ( \Throwable $e ) {
					Logger::error( 'google', 'Falló la sincronización entrante: ' . $e->getMessage() );
				}
			}
		);

		add_action( 'admin_post_bkp_google_callback', array( self::class, 'handle_callback' ) );
	}

	private static function run_jobs_safely(): void {
		try {
			self::sync()->run_jobs();
		} catch ( \Throwable $e ) {
			Logger::error( 'google', 'Falló la sincronización saliente: ' . $e->getMessage() );
		}
	}

	/** Retorno del consentimiento OAuth de Google. */
	public static function handle_callback(): void {
		$target = admin_url( 'admin.php?page=booking-pro-integrations' );
		if ( ! current_user_can( 'bkp_manage_integrations' ) ) {
			wp_die( esc_html__( 'No tienes permiso para conectar cuentas de Google.', 'booking-pro' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- el parámetro `state` firmado (HMAC, caducidad, usuario) cumple la función del nonce.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		$parsed = OAuth::read_state( $state );
		if ( ! $parsed ) {
			wp_safe_redirect( add_query_arg( array( 'google' => 'error', 'msg' => rawurlencode( __( 'La solicitud de conexión caducó o no es válida. Inténtalo de nuevo.', 'booking-pro' ) ) ), $target ) );
			exit;
		}
		if ( '' !== $error || '' === $code ) {
			wp_safe_redirect( add_query_arg( array( 'google' => 'error', 'msg' => rawurlencode( 'access_denied' === $error ? __( 'Cancelaste la autorización en Google.', 'booking-pro' ) : __( 'Google no devolvió un código de autorización.', 'booking-pro' ) ) ), $target ) );
			exit;
		}
		$res = OAuth::exchange_code( $code, $parsed['p'] );
		if ( is_wp_error( $res ) ) {
			wp_safe_redirect( add_query_arg( array( 'google' => 'error', 'msg' => rawurlencode( $res->get_error_message() ) ), $target ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( 'google', 'connected', $target ) );
		exit;
	}
}
