<?php
/**
 * Integraciones: estado, pruebas de conexión y administración de cuentas de Google.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Audit;
use BookingPro\Core\Settings;
use BookingPro\Integrations\Google\Analytics;
use BookingPro\Integrations\Google\CalendarApi;
use BookingPro\Integrations\Google\GoogleModule;
use BookingPro\Integrations\Google\Maps;
use BookingPro\Integrations\Google\OAuth;
use BookingPro\Notifications\Channels\EmailChannel;
use BookingPro\Notifications\Channels\WhatsAppChannel;
use BookingPro\Payments\Webpay\WebpayClient;
use BookingPro\Payments\Webpay\WebpayGateway;
use BookingPro\Rest\BaseController;

defined( 'ABSPATH' ) || exit;

final class IntegrationsController extends BaseController {

	public function register_routes(): void {
		$cap = 'bkp_manage_integrations';
		$r   = array(
			'/integrations/status'            => array( 'GET', 'status' ),
			'/integrations/webpay/test'       => array( 'POST', 'test_webpay' ),
			'/integrations/google/connect'    => array( 'POST', 'google_connect' ),
			'/integrations/google/disconnect' => array( 'POST', 'google_disconnect' ),
			'/integrations/google/sync'       => array( 'POST', 'google_sync' ),
			'/integrations/google/calendars'  => array( 'GET', 'google_calendars' ),
			'/integrations/google/calendar'   => array( 'POST', 'google_set_calendar' ),
			'/integrations/maps/test'         => array( 'POST', 'test_maps' ),
			'/integrations/whatsapp/test'     => array( 'POST', 'test_whatsapp' ),
			'/integrations/email/test'        => array( 'POST', 'test_email' ),
		);
		foreach ( $r as $path => [ $method, $cb ] ) {
			register_rest_route( self::NS, $path, array(
				array( 'methods' => $method, 'callback' => array( $this, $cb ), 'permission_callback' => $this->can( $cap ) ),
			) );
		}
	}

	public function status() {
		$wp      = new WebpayGateway();
		$env     = Settings::str( 'payments.webpay_env' );
		$own     = '' !== trim( Settings::str( 'payments.webpay_commerce_code' ) ) && '' !== trim( Settings::str( 'payments.webpay_api_secret' ) );
		$accounts = array();
		foreach ( $this->plugin()->repo( 'google_accounts' )->query( array( 'per_page' => 0 ) )['items'] as $a ) {
			$pro        = $a['professional_id'] ? $this->plugin()->professionals()->find( (int) $a['professional_id'] ) : null;
			$accounts[] = array_merge( $this->plugin()->repo( 'google_accounts' )->public_view( $a ), array( 'professional_name' => $pro['name'] ?? '' ) );
		}
		$ga4 = Settings::str( 'google.ga4_measurement_id' );
		$gtm = Settings::str( 'google.gtm_container_id' );
		return $this->ok(
			array(
				'webpay'    => array(
					'configured'           => $wp->is_configured(),
					'environment'          => $env,
					'own_credentials'      => $own,
					'using_public_test'    => 'production' !== $env && ! $own,
					'return_url'           => $wp->return_url(),
					'https'                => is_ssl(),
					'commerce_code_hint'   => Settings::str( 'payments.webpay_commerce_code' ),
				),
				'google'    => array(
					'configured'   => OAuth::is_configured(),
					'redirect_uri' => OAuth::redirect_uri(),
					'accounts'     => $accounts,
					'scopes'       => OAuth::SCOPES,
				),
				'maps'      => array( 'key_set' => '' !== Settings::str( 'google.maps_api_key' ) ),
				'analytics' => array(
					'ga4_valid'      => Analytics::valid_ga4( $ga4 ),
					'gtm_valid'      => Analytics::valid_gtm( $gtm ),
					'server_events'  => Analytics::valid_ga4( $ga4 ) && '' !== Settings::str( 'google.ga4_api_secret' ),
					'mode'           => Settings::str( 'google.analytics_mode' ),
				),
				'whatsapp'  => array(
					'configured'  => WhatsAppChannel::is_configured(),
					'webhook_url' => rest_url( self::NS . '/webhooks/whatsapp' ),
				),
				'business_profile' => array(
					'place_id'        => Settings::str( 'google.place_id' ),
					'review_url'      => Settings::str( 'google.review_url' ),
					'appointment_url' => $this->appointment_url(),
				),
			)
		);
	}

	/** URL de reserva con UTM para pegar en el perfil de empresa de Google (Business Profile). */
	private function appointment_url(): string {
		$page = (int) Settings::get( 'general.booking_page_id', 0 );
		$base = $page && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : home_url( '/' );
		return add_query_arg( array( 'utm_source' => 'google', 'utm_medium' => 'organic', 'utm_campaign' => 'business_profile' ), $base );
	}

	/**
	 * Prueba credenciales creando (sin pagar) una transacción en Webpay.
	 * Una transacción creada que nadie paga expira sola: no genera cobros ni registros.
	 */
	public function test_webpay() {
		$gw     = new WebpayGateway();
		$client = $gw->client();
		$res    = $client->create( 'TEST' . substr( bin2hex( random_bytes( 6 ) ), 0, 12 ), 'bkp-test', 50, $gw->return_url() );
		if ( is_wp_error( $res ) ) {
			return $this->ok(
				array(
					'ok'          => false,
					'message'     => $res->get_error_message(),
					'environment' => $client->environment(),
				)
			);
		}
		return $this->ok(
			array(
				'ok'          => true,
				'message'     => __( 'Conexión exitosa: Webpay aceptó las credenciales y creó una transacción de prueba (no se cobró nada).', 'booking-pro' ),
				'environment' => $client->environment(),
				'host'        => WebpayClient::HOSTS[ $client->environment() ],
			)
		);
	}

	public function google_connect( \WP_REST_Request $req ) {
		$pid = (int) ( $this->body( $req )['professional_id'] ?? 0 );
		if ( $pid && ! $this->plugin()->professionals()->find( $pid ) ) {
			return $this->not_found();
		}
		$url = OAuth::auth_url( $pid );
		return is_wp_error( $url ) ? $url : $this->ok( array( 'url' => $url ) );
	}

	public function google_disconnect( \WP_REST_Request $req ) {
		$ok = OAuth::disconnect( (int) ( $this->body( $req )['account_id'] ?? 0 ) );
		return $ok ? $this->ok( array( 'disconnected' => true ) ) : $this->not_found();
	}

	/** Fuerza la sincronización ahora (saliente + entrante) de una cuenta. */
	public function google_sync( \WP_REST_Request $req ) {
		$acc = $this->plugin()->repo( 'google_accounts' )->find( (int) ( $this->body( $req )['account_id'] ?? 0 ) );
		if ( ! $acc ) {
			return $this->not_found();
		}
		$sync = GoogleModule::sync();
		$sync->run_jobs( 50 );
		$sync->pull( $acc );
		$fresh = $this->plugin()->repo( 'google_accounts' )->find( (int) $acc['id'] );
		return $this->ok( $this->plugin()->repo( 'google_accounts' )->public_view( (array) $fresh ) );
	}

	public function google_calendars( \WP_REST_Request $req ) {
		$acc = $this->plugin()->repo( 'google_accounts' )->find( (int) $req->get_param( 'account_id' ) );
		if ( ! $acc ) {
			return $this->not_found();
		}
		$list = ( new CalendarApi( $acc ) )->list_calendars();
		if ( is_wp_error( $list ) ) {
			return new \WP_Error( 'bkp_google', $list->get_error_message(), array( 'status' => 502 ) );
		}
		return $this->ok( array_map( static fn( $c ) => array( 'id' => (string) $c['id'], 'name' => (string) ( $c['summary'] ?? $c['id'] ), 'primary' => ! empty( $c['primary'] ) ), $list ) );
	}

	public function google_set_calendar( \WP_REST_Request $req ) {
		$body = $this->body( $req );
		$acc  = $this->plugin()->repo( 'google_accounts' )->find( (int) ( $body['account_id'] ?? 0 ) );
		if ( ! $acc ) {
			return $this->not_found();
		}
		$this->plugin()->repo( 'google_accounts' )->update( (int) $acc['id'], array( 'calendar_id' => sanitize_text_field( (string) ( $body['calendar_id'] ?? 'primary' ) ), 'sync_token' => '' ) );
		Audit::record( 'google.calendar', 'google_account', (int) $acc['id'], null, array( 'calendar_id' => $body['calendar_id'] ?? 'primary' ) );
		return $this->ok( array( 'updated' => true ) );
	}

	public function test_maps() {
		$res = Maps::geocode( 'Plaza de Armas, Santiago, Chile' );
		return $this->ok( is_wp_error( $res ) ? array( 'ok' => false, 'message' => $res->get_error_message() ) : array( 'ok' => true, 'message' => sprintf( /* translators: %s: address */ __( 'Conexión exitosa: Google resolvió "%s".', 'booking-pro' ), $res['formatted'] ) ) );
	}

	public function test_whatsapp( \WP_REST_Request $req ) {
		$body = $this->body( $req );
		$to   = sanitize_text_field( (string) ( $body['to'] ?? '' ) );
		$tpl  = sanitize_text_field( (string) ( $body['template'] ?? Settings::str( 'whatsapp.template_confirmation' ) ) );
		if ( '' === $tpl ) {
			return $this->invalid( array( 'template' => __( 'Indica el nombre de la plantilla aprobada en Meta.', 'booking-pro' ) ) );
		}
		$res = WhatsAppChannel::send_template( $to, $tpl, Settings::str( 'whatsapp.template_lang' ), array( 'Prueba', 'Servicio de prueba', 'hoy', '10:00' ) );
		return $this->ok( is_wp_error( $res ) ? array( 'ok' => false, 'message' => $res->get_error_message() ) : array( 'ok' => true, 'message' => __( 'Mensaje enviado a WhatsApp.', 'booking-pro' ) ) );
	}

	public function test_email( \WP_REST_Request $req ) {
		$to = sanitize_email( (string) ( $this->body( $req )['to'] ?? wp_get_current_user()->user_email ) );
		if ( ! is_email( $to ) ) {
			return $this->invalid( array( 'to' => __( 'Correo inválido.', 'booking-pro' ) ) );
		}
		$res = EmailChannel::send( $to, '[Booking Pro] Correo de prueba', '<p>Este es un correo de prueba de Booking Pro. Si lo ves, el envío funciona.</p>', 'Este es un correo de prueba de Booking Pro.' );
		return $this->ok( is_wp_error( $res ) ? array( 'ok' => false, 'message' => $res->get_error_message() ) : array( 'ok' => true, 'message' => sprintf( /* translators: %s: email */ __( 'Correo de prueba enviado a %s.', 'booking-pro' ), $to ) ) );
	}
}
