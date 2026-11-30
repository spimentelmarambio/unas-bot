<?php
/**
 * Canal WhatsApp Business Cloud API (Meta). Solo mensajes de PLANTILLA aprobada, que es lo
 * que Meta permite para iniciar conversaciones (confirmaciones y recordatorios).
 *
 * Docs: POST https://graph.facebook.com/{version}/{phone-number-id}/messages
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications\Channels;

use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Support\Http;

defined( 'ABSPATH' ) || exit;

final class WhatsAppChannel {

	public const API_VERSION = 'v21.0';

	public static function is_configured(): bool {
		return Settings::bool( 'whatsapp.enabled' )
			&& '' !== Settings::str( 'whatsapp.phone_number_id' )
			&& '' !== Settings::str( 'whatsapp.access_token' );
	}

	/** Convierte a formato internacional sin "+" (569XXXXXXXX). */
	public static function to_wa_id( string $phone ): string {
		return preg_replace( '/\D+/', '', $phone ) ?? '';
	}

	/**
	 * @param string[] $params Parámetros del cuerpo, en el orden de {{1}}, {{2}}…
	 * @return array<string,mixed>|\WP_Error Respuesta de Meta (incluye messages[0].id).
	 */
	public static function send_template( string $to_phone, string $template, string $lang, array $params ) {
		if ( ! self::is_configured() ) {
			return new \WP_Error( 'bkp_wa_config', __( 'WhatsApp no está configurado.', 'booking-pro' ) );
		}
		$to = self::to_wa_id( $to_phone );
		if ( strlen( $to ) < 8 ) {
			return new \WP_Error( 'bkp_wa_phone', __( 'Teléfono inválido para WhatsApp.', 'booking-pro' ) );
		}
		$components = array();
		if ( $params ) {
			$components[] = array(
				'type'       => 'body',
				'parameters' => array_map(
					static fn( string $p ): array => array(
						'type' => 'text',
						'text' => mb_substr( preg_replace( '/[\r\n\t]+/', ' ', $p ) ?? '', 0, 1000 ),
					),
					array_values( $params )
				),
			);
		}
		$body = array(
			'messaging_product' => 'whatsapp',
			'to'                => $to,
			'type'              => 'template',
			'template'          => array(
				'name'       => $template,
				'language'   => array( 'code' => '' !== $lang ? $lang : 'es_CL' ),
				'components' => $components,
			),
		);
		$url  = 'https://graph.facebook.com/' . self::API_VERSION . '/' . rawurlencode( Settings::str( 'whatsapp.phone_number_id' ) ) . '/messages';
		$res  = Http::request( 'POST', $url, array( 'Authorization' => 'Bearer ' . Settings::str( 'whatsapp.access_token' ) ), $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $res['status'] >= 200 && $res['status'] < 300 && is_array( $res['body'] ) ) {
			return $res['body'];
		}
		$msg = is_array( $res['body'] ) && isset( $res['body']['error']['message'] ) ? (string) $res['body']['error']['message'] : 'HTTP ' . $res['status'];
		Logger::warning( 'whatsapp', 'Meta rechazó el mensaje', array( 'http' => $res['status'], 'error' => $msg ) );
		return new \WP_Error( 'bkp_wa_api', $msg, array( 'http' => $res['status'] ) );
	}
}
