<?php
/**
 * Base de los controladores REST (namespace bkp/v1).
 *
 * Seguridad: toda ruta administrativa declara un permission_callback con una capacidad
 * granular. La autenticación por cookie de WordPress exige el nonce `X-WP-Nonce` (protección
 * CSRF) — sin él, el usuario se trata como anónimo y las rutas responden 401/403.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest;

use BookingPro\Plugin;

defined( 'ABSPATH' ) || exit;

abstract class BaseController {

	public const NS = 'bkp/v1';

	abstract public function register_routes(): void;

	protected function plugin(): Plugin {
		return Plugin::instance();
	}

	/**
	 * permission_callback que exige una capacidad (o cualquiera de varias).
	 *
	 * @param string|string[] $caps
	 */
	protected function can( $caps ): callable {
		$caps = (array) $caps;
		return static function () use ( $caps ) {
			foreach ( $caps as $cap ) {
				if ( current_user_can( $cap ) ) {
					return true;
				}
			}
			return new \WP_Error(
				is_user_logged_in() ? 'bkp_forbidden' : 'bkp_unauthorized',
				__( 'No tienes permiso para realizar esta acción.', 'booking-pro' ),
				array( 'status' => is_user_logged_in() ? 403 : 401 )
			);
		};
	}

	/** @param mixed $data */
	protected function ok( $data, int $status = 200 ): \WP_REST_Response {
		return new \WP_REST_Response( $data, $status );
	}

	/** @param array<string,string> $fields errores por campo */
	protected function invalid( array $fields ): \WP_Error {
		return new \WP_Error(
			'bkp_validation',
			(string) reset( $fields ),
			array(
				'status' => 422,
				'fields' => $fields,
			)
		);
	}

	protected function not_found( string $what = '' ): \WP_Error {
		return new \WP_Error( 'bkp_not_found', '' !== $what ? $what : __( 'No encontrado.', 'booking-pro' ), array( 'status' => 404 ) );
	}

	/**
	 * Cuerpo JSON (o form) como array.
	 *
	 * @return array<string,mixed>
	 */
	protected function body( \WP_REST_Request $req ): array {
		$json = $req->get_json_params();
		return is_array( $json ) ? $json : (array) $req->get_body_params();
	}

	/** Convierte 'Y-m-d' local (zona del sitio) a [inicio, fin) UTC 'Y-m-d H:i:s'. */
	protected function range_utc( ?string $from, ?string $to ): array {
		$tz   = wp_timezone_string();
		$out  = array( null, null );
		if ( $from && \BookingPro\Support\Tz::is_date( $from ) ) {
			$out[0] = \BookingPro\Support\Tz::to_mysql( \BookingPro\Support\Tz::local_to_ts( $from, '00:00', $tz ) );
		}
		if ( $to && \BookingPro\Support\Tz::is_date( $to ) ) {
			$next   = ( new \DateTimeImmutable( $to, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
			$out[1] = \BookingPro\Support\Tz::to_mysql( \BookingPro\Support\Tz::local_to_ts( $next, '00:00', $tz ) );
		}
		return $out;
	}

	protected function pagination( \WP_REST_Request $req, int $default = 25 ): array {
		return array(
			'page'     => max( 1, (int) $req->get_param( 'page' ) ),
			'per_page' => max( 1, min( 200, (int) ( $req->get_param( 'per_page' ) ?: $default ) ) ),
		);
	}

	protected function paged( \WP_REST_Response $res, int $total, int $per_page ): \WP_REST_Response {
		$res->header( 'X-WP-Total', (string) $total );
		$res->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / max( 1, $per_page ) ) ) );
		return $res;
	}
}
