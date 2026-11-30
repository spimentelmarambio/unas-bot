<?php
/**
 * Google Maps: indicaciones, mapa incrustado y geocodificación de sucursales.
 *
 * - Cómo llegar: URL oficial de Maps URLs (https://developers.google.com/maps/documentation/urls) — no requiere llave.
 * - Mapa incrustado: Maps Embed API (requiere llave; es gratuita).
 * - Geocodificación: Geocoding API (requiere llave sin restricción de referente, pues se llama desde el servidor).
 *
 * @package BookingPro
 */

namespace BookingPro\Integrations\Google;

use BookingPro\Core\Settings;
use BookingPro\Support\Http;

defined( 'ABSPATH' ) || exit;

final class Maps {

	/** @param array<string,mixed> $branch */
	private static function query( array $branch ): string {
		if ( null !== $branch['lat'] && null !== $branch['lng'] && ( (float) $branch['lat'] || (float) $branch['lng'] ) ) {
			return (float) $branch['lat'] . ',' . (float) $branch['lng'];
		}
		return trim( implode( ', ', array_filter( array( $branch['address'] ?? '', $branch['city'] ?? '', $branch['region'] ?? '', 'CL' === ( $branch['country'] ?? '' ) ? 'Chile' : ( $branch['country'] ?? '' ) ) ) ) );
	}

	/** Enlace "Cómo llegar" (abre Google Maps con la ruta hacia la sucursal). */
	public static function directions_url( array $branch ): string {
		$q = self::query( $branch );
		if ( '' === $q ) {
			return '';
		}
		$args = array(
			'api'         => 1,
			'destination' => $q,
		);
		if ( ! empty( $branch['place_id'] ) ) {
			$args['destination_place_id'] = $branch['place_id'];
		}
		return 'https://www.google.com/maps/dir/?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/** URL del iframe de Maps Embed API, o '' si no hay llave o dirección. */
	public static function embed_url( array $branch ): string {
		$key = Settings::str( 'google.maps_api_key' );
		$q   = self::query( $branch );
		if ( '' === $key || '' === $q ) {
			return '';
		}
		return 'https://www.google.com/maps/embed/v1/place?' . http_build_query( array( 'key' => $key, 'q' => $q, 'zoom' => 15 ), '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Imagen de mapa estático para correos. Desactivada por defecto: una llave con restricción de
	 * referente no carga en clientes de correo. Actívala con add_filter('bkp_email_static_map','__return_true').
	 */
	public static function static_map_html( array $branch ): string {
		$key = Settings::str( 'google.maps_api_key' );
		$q   = self::query( $branch );
		if ( '' === $key || '' === $q || ! apply_filters( 'bkp_email_static_map', false ) ) {
			return '';
		}
		$src = 'https://maps.googleapis.com/maps/api/staticmap?' . http_build_query(
			array(
				'center'  => $q,
				'zoom'    => 15,
				'size'    => '560x220',
				'scale'   => 2,
				'markers' => 'color:0x0B2A5B|' . $q,
				'key'     => $key,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		return '<p style="margin:8px 0;"><img src="' . esc_url( $src ) . '" alt="" width="560" style="max-width:100%;border-radius:12px;border:1px solid #E6EAF1;"></p>';
	}

	/**
	 * Geocodifica una dirección con la Geocoding API.
	 *
	 * @return array{lat:float,lng:float,place_id:string,formatted:string}|\WP_Error
	 */
	public static function geocode( string $address ) {
		$key = Settings::str( 'google.maps_api_key' );
		if ( '' === $key ) {
			return new \WP_Error( 'bkp_maps_key', __( 'Configura la llave de Google Maps en Integraciones.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		$url = 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query( array( 'address' => $address, 'key' => $key, 'language' => 'es', 'region' => 'cl' ), '', '&', PHP_QUERY_RFC3986 );
		$res = Http::request( 'GET', $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body   = is_array( $res['body'] ) ? $res['body'] : array();
		$status = (string) ( $body['status'] ?? '' );
		if ( 'OK' !== $status || empty( $body['results'][0] ) ) {
			$msg = 'ZERO_RESULTS' === $status
				? __( 'Google no encontró esa dirección.', 'booking-pro' )
				: sprintf(
					/* translators: 1: status code, 2: error message */
					__( 'Google Maps respondió: %1$s %2$s', 'booking-pro' ),
					$status ?: 'HTTP ' . $res['status'],
					(string) ( $body['error_message'] ?? '' )
				);
			return new \WP_Error( 'bkp_maps_geocode', trim( $msg ), array( 'status' => 502 ) );
		}
		$r = $body['results'][0];
		return array(
			'lat'       => (float) $r['geometry']['location']['lat'],
			'lng'       => (float) $r['geometry']['location']['lng'],
			'place_id'  => (string) ( $r['place_id'] ?? '' ),
			'formatted' => (string) ( $r['formatted_address'] ?? '' ),
		);
	}
}
