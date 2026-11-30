<?php
/**
 * Cliente HTTP delgado sobre wp_remote_request (JSON in/out, errores normalizados).
 *
 * Toda integración externa (Transbank, Google, Meta) pasa por aquí, de modo que las
 * pruebas pueden interceptarla con el filtro estándar `pre_http_request`.
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class Http {

	/**
	 * @param array<string,string>     $headers
	 * @param array<mixed>|string|null $body    Array => JSON; string => tal cual.
	 * @return array{status:int,body:mixed,raw:string}|\WP_Error WP_Error solo ante fallo de red/TLS.
	 */
	public static function request( string $method, string $url, array $headers = array(), $body = null, int $timeout = 25 ) {
		$args = array(
			'method'      => strtoupper( $method ),
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => $headers,
			'sslverify'   => true,
		);
		if ( is_array( $body ) ) {
			$args['body']                    = wp_json_encode( $body );
			$args['headers']['Content-Type'] = $args['headers']['Content-Type'] ?? 'application/json';
		} elseif ( is_string( $body ) ) {
			$args['body'] = $body;
		}
		$args['headers']['Accept'] = $args['headers']['Accept'] ?? 'application/json';

		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'bkp_http', $res->get_error_message(), array( 'url_host' => wp_parse_url( $url, PHP_URL_HOST ) ) );
		}
		$raw     = (string) wp_remote_retrieve_body( $res );
		$decoded = json_decode( $raw, true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $res ),
			'body'   => null === $decoded && '' !== $raw && JSON_ERROR_NONE !== json_last_error() ? $raw : $decoded,
			'raw'    => $raw,
		);
	}

	/** Codifica un array como application/x-www-form-urlencoded. */
	public static function form( array $fields ): string {
		return http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 );
	}
}
