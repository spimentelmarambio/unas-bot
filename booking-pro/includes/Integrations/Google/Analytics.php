<?php
/**
 * Google Analytics 4 y Google Tag Manager.
 *
 * - Inyección de gtag.js / contenedor GTM (solo páginas de reserva por defecto, o todo el sitio).
 * - Eventos del embudo en el navegador (dataLayer) los emite el widget público.
 * - Conversiones en servidor con el Measurement Protocol (solo si el navegador entregó el
 *   client_id real de la cookie _ga, es decir, si hubo consentimiento de analítica).
 *
 * @package BookingPro
 */

namespace BookingPro\Integrations\Google;

use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Plugin;
use BookingPro\Support\Http;

defined( 'ABSPATH' ) || exit;

final class Analytics {

	public static function register(): void {
		add_action( 'bkp_payment_paid', array( self::class, 'on_payment_paid' ), 20, 2 );
		add_action( 'bkp_booking_confirmed', array( self::class, 'on_confirmed' ), 20, 2 );
	}

	/** Valida un ID de medición GA4 (G-XXXXXXXX). */
	public static function valid_ga4( string $id ): bool {
		return (bool) preg_match( '/^G-[A-Z0-9]{4,20}$/', $id );
	}

	/** Valida un ID de contenedor GTM (GTM-XXXXXX). */
	public static function valid_gtm( string $id ): bool {
		return (bool) preg_match( '/^GTM-[A-Z0-9]{4,12}$/', $id );
	}

	/**
	 * Snippet para <head>. $force: la página contiene el widget de reservas.
	 */
	public static function head_snippet( bool $force ): string {
		$mode = Settings::str( 'google.analytics_mode' );
		if ( 'off' === $mode || ( 'sitewide' !== $mode && ! $force ) ) {
			return '';
		}
		$gtm = strtoupper( Settings::str( 'google.gtm_container_id' ) );
		$ga4 = strtoupper( Settings::str( 'google.ga4_measurement_id' ) );
		$out = '<script>window.dataLayer=window.dataLayer||[];</script>' . "\n";
		if ( self::valid_gtm( $gtm ) ) {
			$out .= "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','" . esc_js( $gtm ) . "');</script>\n";
		} elseif ( self::valid_ga4( $ga4 ) ) {
			$out .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . esc_attr( $ga4 ) . '"></script>' . "\n";
			$out .= "<script>function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . esc_js( $ga4 ) . "');</script>\n";
		}
		return $out;
	}

	/** <noscript> de GTM para el inicio de <body>. */
	public static function body_snippet( bool $force ): string {
		$mode = Settings::str( 'google.analytics_mode' );
		$gtm  = strtoupper( Settings::str( 'google.gtm_container_id' ) );
		if ( 'off' === $mode || ( 'sitewide' !== $mode && ! $force ) || ! self::valid_gtm( $gtm ) ) {
			return '';
		}
		return '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . esc_attr( $gtm ) . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>';
	}

	/** @param array<string,mixed> $booking */
	public static function on_confirmed( array $booking, string $why = '' ): void {
		// Si hubo pago, la conversión se envía en bkp_payment_paid (evento "purchase").
		if ( 'payment' === $why || (float) $booking['paid'] > 0 ) {
			return;
		}
		self::send_event( $booking, 'booking_confirmed', 0.0 );
	}

	/**
	 * @param array<string,mixed>      $payment
	 * @param array<string,mixed>|null $booking
	 */
	public static function on_payment_paid( array $payment, ?array $booking ): void {
		if ( ! $booking || 'charge' !== $payment['kind'] ) {
			return;
		}
		self::send_event( $booking, 'purchase', (float) $payment['amount'] );
	}

	/** @param array<string,mixed> $booking */
	private static function send_event( array $booking, string $name, float $value ): void {
		$id     = strtoupper( Settings::str( 'google.ga4_measurement_id' ) );
		$secret = Settings::str( 'google.ga4_api_secret' );
		$client = (string) $booking['ga_client_id'];
		if ( ! self::valid_ga4( $id ) || '' === $secret || '' === $client ) {
			return; // Sin client_id real no hay consentimiento de analítica: no se envía nada.
		}
		$service = Plugin::instance()->services()->find( (int) $booking['service_id'] );
		$attr    = (array) $booking['attribution'];
		$params  = array(
			'transaction_id' => (string) $booking['code'],
			'currency'       => (string) $booking['currency'],
			'value'          => $value,
			'items'          => array(
				array(
					'item_id'   => (string) $booking['service_id'],
					'item_name' => (string) ( $service['name'] ?? 'Reserva' ),
					'price'     => (float) $booking['total'],
					'quantity'  => (int) $booking['participants'],
				),
			),
		);
		foreach ( array( 'utm_source' => 'campaign_source', 'utm_medium' => 'campaign_medium', 'utm_campaign' => 'campaign' ) as $from => $to ) {
			if ( ! empty( $attr[ $from ] ) ) {
				$params[ $to ] = (string) $attr[ $from ];
			}
		}
		$url = 'https://www.google-analytics.com/mp/collect?' . http_build_query( array( 'measurement_id' => $id, 'api_secret' => $secret ), '', '&', PHP_QUERY_RFC3986 );
		$res = Http::request(
			'POST',
			$url,
			array(),
			array(
				'client_id' => $client,
				'events'    => array( array( 'name' => $name, 'params' => $params ) ),
			),
			8
		);
		if ( is_wp_error( $res ) || $res['status'] >= 300 ) {
			Logger::warning( 'ga4', 'No se pudo enviar el evento al Measurement Protocol', array( 'event' => $name, 'status' => is_wp_error( $res ) ? $res->get_error_message() : $res['status'] ) );
		}
	}
}
