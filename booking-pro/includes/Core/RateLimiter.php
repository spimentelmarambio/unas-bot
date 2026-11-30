<?php
/**
 * Límite de tasa simple basado en transients (por huella de IP).
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class RateLimiter {

	/**
	 * Registra un intento y devuelve true si aún está dentro del límite.
	 *
	 * @param string $bucket  Nombre lógico (p.ej. "create_booking").
	 * @param int    $limit   Máximo de intentos por ventana.
	 * @param int    $window  Segundos de la ventana.
	 */
	public static function allow( string $bucket, int $limit, int $window ): bool {
		/**
		 * Ajusta el límite por cubeta (p.ej. una recepción que reserva por el formulario público
		 * desde una misma IP puede necesitar un límite mayor).
		 *
		 * @param int    $limit  Intentos permitidos por ventana.
		 * @param string $bucket Nombre de la cubeta.
		 * @param int    $window Segundos de la ventana.
		 */
		$limit = (int) apply_filters( 'bkp_rate_limit', $limit, $bucket, $window );
		$id    = Request::ip_hash();
		$key = 'bkp_rl_' . md5( $bucket . '|' . ( '' === $id ? 'anon' : $id ) );
		$hit = (int) get_transient( $key );
		if ( $hit >= $limit ) {
			return false;
		}
		set_transient( $key, $hit + 1, $window );
		return true;
	}
}
