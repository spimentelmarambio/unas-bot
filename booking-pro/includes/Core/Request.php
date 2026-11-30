<?php
/**
 * Utilidades de petición (IP, huella para rate-limit).
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class Request {

	/**
	 * IP del cliente. Solo se confía en REMOTE_ADDR salvo que el sitio, detrás de un
	 * proxy conocido, habilite explícitamente cabeceras con el filtro.
	 */
	public static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Permite resolver la IP real detrás de un proxy/CDN de confianza.
		 *
		 * @param string $ip IP resuelta desde REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'bkp_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** IP anonimizada con sal: sirve para auditoría sin almacenar el dato personal en claro. */
	public static function ip_hash(): string {
		$ip = self::ip();
		return '' === $ip ? '' : substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) ), 0, 24 );
	}
}
