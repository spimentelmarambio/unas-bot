<?php
/**
 * Webhooks entrantes seguros. Hoy: WhatsApp Business Cloud API (verificación + estados de entrega).
 *
 * - GET  verificación del webhook (hub.challenge) con token secreto comparado en tiempo constante.
 * - POST firma HMAC-SHA256 (X-Hub-Signature-256) con el "app secret" de Meta sobre el cuerpo crudo.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Rest\BaseController;

defined( 'ABSPATH' ) || exit;

final class WebhooksController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NS, '/webhooks/whatsapp', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'verify' ), 'permission_callback' => '__return_true' ),
			array( 'methods' => 'POST', 'callback' => array( $this, 'receive' ), 'permission_callback' => '__return_true' ),
		) );
	}

	public function verify( \WP_REST_Request $req ) {
		$mode      = (string) $req->get_param( 'hub_mode' );
		$token     = (string) $req->get_param( 'hub_verify_token' );
		$challenge = (string) $req->get_param( 'hub_challenge' );
		$expected  = Settings::str( 'whatsapp.verify_token' );
		if ( 'subscribe' === $mode && '' !== $expected && hash_equals( $expected, $token ) && preg_match( '/^[A-Za-z0-9_\-]{1,200}$/', $challenge ) ) {
			// Meta espera el challenge en texto plano, no JSON.
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo $challenge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- validado con regex estricta arriba.
			exit;
		}
		return new \WP_Error( 'bkp_forbidden', 'Forbidden', array( 'status' => 403 ) );
	}

	public function receive( \WP_REST_Request $req ) {
		$secret = Settings::str( 'whatsapp.app_secret' );
		$raw    = $req->get_body();
		$sig    = (string) $req->get_header( 'x_hub_signature_256' );
		if ( '' === $secret || 0 !== strpos( $sig, 'sha256=' ) || ! hash_equals( hash_hmac( 'sha256', $raw, $secret ), substr( $sig, 7 ) ) ) {
			Logger::warning( 'whatsapp', 'Webhook con firma inválida rechazado' );
			return new \WP_Error( 'bkp_forbidden', 'Invalid signature', array( 'status' => 403 ) );
		}
		$data = json_decode( $raw, true );
		foreach ( (array) ( $data['entry'] ?? array() ) as $entry ) {
			foreach ( (array) ( $entry['changes'] ?? array() ) as $change ) {
				foreach ( (array) ( $change['value']['statuses'] ?? array() ) as $st ) {
					if ( in_array( $st['status'] ?? '', array( 'failed' ), true ) ) {
						Logger::warning( 'whatsapp', 'Entrega fallida reportada por Meta', array( 'errors' => $st['errors'] ?? array() ) );
					}
				}
			}
		}
		return $this->ok( array( 'received' => true ) );
	}
}
