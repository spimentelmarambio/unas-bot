<?php
/**
 * Pasarela Webpay Plus (Transbank Chile).
 *
 * @package BookingPro
 */

namespace BookingPro\Payments\Webpay;

use BookingPro\Core\Settings;
use BookingPro\Payments\GatewayInterface;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class WebpayGateway implements GatewayInterface {

	public function id(): string {
		return 'webpay';
	}

	public function label(): string {
		return 'Webpay Plus';
	}

	public function supports_currency( string $currency ): bool {
		return 'CLP' === strtoupper( $currency );
	}

	public function can_refund(): bool {
		return true;
	}

	/** Credenciales efectivas según ambiente. En integración se usan las públicas de Transbank si no hay propias. */
	public function client(): WebpayClient {
		$env    = Settings::str( 'payments.webpay_env' );
		$code   = trim( Settings::str( 'payments.webpay_commerce_code' ) );
		$secret = trim( Settings::str( 'payments.webpay_api_secret' ) );
		if ( 'production' !== $env && ( '' === $code || '' === $secret ) ) {
			$code   = WebpayClient::INTEGRATION_COMMERCE_CODE;
			$secret = WebpayClient::INTEGRATION_API_SECRET;
		}
		return new WebpayClient( $env, $code, $secret );
	}

	public function is_configured(): bool {
		if ( 'production' === Settings::str( 'payments.webpay_env' ) ) {
			return '' !== trim( Settings::str( 'payments.webpay_commerce_code' ) ) && '' !== trim( Settings::str( 'payments.webpay_api_secret' ) );
		}
		return true; // Integración funciona con las credenciales públicas de Transbank.
	}

	public function return_url(): string {
		/**
		 * URL a la que Webpay devuelve al cliente. Debe ser HTTPS en producción.
		 *
		 * @param string $url
		 */
		return (string) apply_filters( 'bkp_webpay_return_url', add_query_arg( 'bkp_endpoint', 'webpay_return', home_url( '/' ) ) );
	}

	public function create_transaction( array $payment, array $booking ) {
		$amount = (int) round( (float) $payment['amount'] );
		if ( $amount < 1 ) {
			return new \WP_Error( 'bkp_webpay_amount', __( 'El monto a pagar no es válido.', 'booking-pro' ) );
		}
		$client = $this->client();
		$res    = $client->create( (string) $payment['buy_order'], (string) $payment['session_id'], $amount, $this->return_url() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'token'    => $res['token'],
			'redirect' => array(
				'url'    => $res['url'],
				'method' => 'POST',
				'fields' => array( 'token_ws' => $res['token'] ),
			),
		);
	}

	/**
	 * Flujos de retorno documentados por Transbank:
	 *  - normal:   token_ws
	 *  - timeout:  TBK_ID_SESION + TBK_ORDEN_COMPRA (sin tokens)
	 *  - abortado: TBK_TOKEN + TBK_ID_SESION + TBK_ORDEN_COMPRA
	 *  - error en el formulario de pago: token_ws + TBK_TOKEN + …
	 */
	public function parse_return( array $request ): array {
		$clean = static function ( $v, string $pattern ): string {
			$v = is_scalar( $v ) ? (string) $v : '';
			return preg_match( $pattern, $v ) ? $v : '';
		};
		$token_ws  = $clean( $request['token_ws'] ?? '', '/^[A-Za-z0-9]{20,100}$/' );
		$tbk_token = $clean( $request['TBK_TOKEN'] ?? '', '/^[A-Za-z0-9]{20,100}$/' );
		$order     = $clean( $request['TBK_ORDEN_COMPRA'] ?? '', '/^[A-Za-z0-9_\-]{1,40}$/' );
		$session   = $clean( $request['TBK_ID_SESION'] ?? '', '/^[A-Za-z0-9_\-]{1,80}$/' );

		if ( '' !== $token_ws && '' === $tbk_token ) {
			return array( 'flow' => 'commit', 'token' => $token_ws, 'buy_order' => '', 'session_id' => '' );
		}
		if ( '' !== $token_ws && '' !== $tbk_token ) {
			return array( 'flow' => 'error', 'token' => $token_ws, 'buy_order' => $order, 'session_id' => $session );
		}
		if ( '' !== $tbk_token ) {
			return array( 'flow' => 'abort', 'token' => $tbk_token, 'buy_order' => $order, 'session_id' => $session );
		}
		if ( '' !== $order ) {
			return array( 'flow' => 'timeout', 'token' => '', 'buy_order' => $order, 'session_id' => $session );
		}
		return array( 'flow' => 'error', 'token' => '', 'buy_order' => '', 'session_id' => '' );
	}

	public function confirm( array $payment ) {
		$res = $this->client()->commit( (string) $payment['token'] );
		return is_wp_error( $res ) ? $res : $this->normalize( $res );
	}

	public function status( array $payment ) {
		$res = $this->client()->status( (string) $payment['token'] );
		return is_wp_error( $res ) ? $res : $this->normalize( $res );
	}

	public function refund( array $payment, float $amount ) {
		$res = $this->client()->refund( (string) $payment['token'], (int) round( $amount ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = isset( $res['response_code'] ) ? (string) $res['response_code'] : '';
		// type: REVERSED (reverso total) | NULLIFIED (anulación). response_code 0 = OK.
		if ( ! isset( $res['type'] ) || ( '' !== $code && 0 !== (int) $code ) ) {
			return new \WP_Error( 'bkp_webpay_refund', __( 'Webpay no aceptó el reembolso.', 'booking-pro' ), array( 'raw' => $res ) );
		}
		return array(
			'authorization_code' => isset( $res['authorization_code'] ) ? (string) $res['authorization_code'] : '',
			'response_code'      => $code,
			'raw'                => $res,
		);
	}

	/**
	 * Traduce la respuesta de Transbank al formato normalizado del contrato.
	 *
	 * Éxito = status AUTHORIZED con response_code 0. Cualquier otra cosa es rechazo.
	 *
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	public function normalize( array $r ): array {
		$status = isset( $r['status'] ) ? strtoupper( (string) $r['status'] ) : '';
		$code   = isset( $r['response_code'] ) ? (string) $r['response_code'] : '';
		$ok     = 'AUTHORIZED' === $status && '' !== $code && 0 === (int) $code;

		if ( $ok ) {
			$state  = 'paid';
			$reason = '';
		} elseif ( 'INITIALIZED' === $status ) {
			$state  = 'pending';
			$reason = '';
		} else {
			$state  = 'failed';
			$reason = $this->failure_reason( $status, $code );
		}

		$card = '';
		if ( isset( $r['card_detail']['card_number'] ) ) {
			$digits = preg_replace( '/\D/', '', (string) $r['card_detail']['card_number'] ) ?? '';
			$card   = substr( $digits, -4 );
		}
		$paid_at = null;
		if ( ! empty( $r['transaction_date'] ) ) {
			$t       = strtotime( (string) $r['transaction_date'] );
			$paid_at = $t ? Tz::to_mysql( $t ) : null;
		}

		// No se guarda el número de tarjeta ni nada innecesario en el registro crudo.
		$raw = $r;
		unset( $raw['card_detail'] );

		return array(
			'status'             => $state,
			'amount'             => isset( $r['amount'] ) ? (float) $r['amount'] : 0.0,
			'buy_order'          => isset( $r['buy_order'] ) ? (string) $r['buy_order'] : '',
			'session_id'         => isset( $r['session_id'] ) ? (string) $r['session_id'] : '',
			'authorization_code' => isset( $r['authorization_code'] ) ? (string) $r['authorization_code'] : '',
			'card_last4'         => $card,
			'payment_type'       => isset( $r['payment_type_code'] ) ? (string) $r['payment_type_code'] : '',
			'installments'       => isset( $r['installments_number'] ) ? (int) $r['installments_number'] : 0,
			'response_code'      => $code,
			'paid_at'            => $paid_at,
			'failure_reason'     => $reason,
			'raw'                => $raw,
		);
	}

	/** Mensajes para los códigos de respuesta documentados de Webpay Plus. */
	private function failure_reason( string $status, string $code ): string {
		$map = array(
			'-1' => __( 'Transacción rechazada (reintentable).', 'booking-pro' ),
			'-2' => __( 'Transacción rechazada.', 'booking-pro' ),
			'-3' => __( 'Error en la transacción.', 'booking-pro' ),
			'-4' => __( 'Rechazada por el emisor.', 'booking-pro' ),
			'-5' => __( 'Transacción con riesgo de fraude.', 'booking-pro' ),
		);
		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}
		return sprintf(
			/* translators: 1: status, 2: response code */
			__( 'Webpay no autorizó el pago (estado %1$s, código %2$s).', 'booking-pro' ),
			'' !== $status ? $status : '—',
			'' !== $code ? $code : '—'
		);
	}
}
