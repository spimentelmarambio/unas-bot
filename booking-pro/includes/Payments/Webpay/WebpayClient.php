<?php
/**
 * Cliente de la API REST de Webpay Plus (Transbank), versión 1.2.
 *
 * Endpoints:
 *   POST   /transactions                 crear      → {token, url}
 *   PUT    /transactions/{token}         confirmar  (commit)
 *   GET    /transactions/{token}         estado
 *   POST   /transactions/{token}/refunds reembolsar / anular
 * Cabeceras: Tbk-Api-Key-Id (código de comercio) y Tbk-Api-Key-Secret.
 *
 * @package BookingPro
 */

namespace BookingPro\Payments\Webpay;

use BookingPro\Core\Logger;
use BookingPro\Support\Http;

defined( 'ABSPATH' ) || exit;

final class WebpayClient {

	public const HOSTS = array(
		'integration' => 'https://webpay3gint.transbank.cl',
		'production'  => 'https://webpay3g.transbank.cl',
	);

	private const PATH = '/rswebpaytransaction/api/webpay/v1.2/transactions';

	/**
	 * Credenciales PÚBLICAS de integración de Webpay Plus publicadas por Transbank en su
	 * documentación para pruebas. No son secretos y solo funcionan en el ambiente de integración.
	 */
	public const INTEGRATION_COMMERCE_CODE = '597055555532';
	public const INTEGRATION_API_SECRET    = '579B532A7440BB0C9079DED94D31EA1615BACEB56610332264630D42D0A36B1C';

	private string $env;
	private string $commerce_code;
	private string $api_secret;

	public function __construct( string $env, string $commerce_code, string $api_secret ) {
		$this->env           = 'production' === $env ? 'production' : 'integration';
		$this->commerce_code = $commerce_code;
		$this->api_secret    = $api_secret;
	}

	public function environment(): string {
		return $this->env;
	}

	public function host(): string {
		return self::HOSTS[ $this->env ];
	}

	/**
	 * @return array{token:string,url:string}|\WP_Error
	 */
	public function create( string $buy_order, string $session_id, int $amount, string $return_url ) {
		$res = $this->call(
			'POST',
			'',
			array(
				'buy_order'  => $buy_order,
				'session_id' => $session_id,
				'amount'     => $amount,
				'return_url' => $return_url,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['token'] ) || empty( $res['url'] ) || ! is_string( $res['token'] ) || ! is_string( $res['url'] ) ) {
			return new \WP_Error( 'bkp_webpay_response', __( 'Respuesta inesperada de Webpay al crear la transacción.', 'booking-pro' ) );
		}
		// La URL de pago debe pertenecer a Transbank: defensa ante respuestas manipuladas.
		$host = wp_parse_url( $res['url'], PHP_URL_HOST );
		if ( ! is_string( $host ) || ! preg_match( '/(^|\.)transbank\.cl$/i', $host ) || 'https' !== wp_parse_url( $res['url'], PHP_URL_SCHEME ) ) {
			Logger::error( 'webpay', 'URL de pago fuera de transbank.cl rechazada', array( 'host' => $host ) );
			return new \WP_Error( 'bkp_webpay_url', __( 'Webpay devolvió una URL de pago no válida.', 'booking-pro' ) );
		}
		return array(
			'token' => $res['token'],
			'url'   => $res['url'],
		);
	}

	/** @return array<string,mixed>|\WP_Error */
	public function commit( string $token ) {
		return $this->call( 'PUT', '/' . rawurlencode( $token ) );
	}

	/** @return array<string,mixed>|\WP_Error */
	public function status( string $token ) {
		return $this->call( 'GET', '/' . rawurlencode( $token ) );
	}

	/** @return array<string,mixed>|\WP_Error */
	public function refund( string $token, int $amount ) {
		return $this->call( 'POST', '/' . rawurlencode( $token ) . '/refunds', array( 'amount' => $amount ) );
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array<string,mixed>|\WP_Error
	 */
	private function call( string $method, string $suffix, ?array $body = null ) {
		$url = $this->host() . self::PATH . $suffix;
		$res = Http::request(
			$method,
			$url,
			array(
				'Tbk-Api-Key-Id'     => $this->commerce_code,
				'Tbk-Api-Key-Secret' => $this->api_secret,
			),
			$body
		);
		if ( is_wp_error( $res ) ) {
			Logger::error( 'webpay', 'Fallo de red hacia Transbank', array( 'error' => $res->get_error_message(), 'method' => $method ) );
			return new \WP_Error( 'bkp_webpay_network', __( 'No pudimos comunicarnos con Webpay. Inténtalo nuevamente en unos minutos.', 'booking-pro' ) );
		}
		$status = $res['status'];
		$data   = is_array( $res['body'] ) ? $res['body'] : array();

		if ( $status >= 200 && $status < 300 ) {
			return $data;
		}

		$detail = isset( $data['error_message'] ) ? (string) $data['error_message'] : '';
		Logger::warning(
			'webpay',
			'Transbank respondió con error',
			array(
				'http'   => $status,
				'method' => $method,
				'detail' => $detail,
			)
		);
		if ( 401 === $status || 403 === $status ) {
			return new \WP_Error( 'bkp_webpay_auth', __( 'Webpay rechazó las credenciales. Revisa el código de comercio y la llave secreta.', 'booking-pro' ), array( 'http' => $status, 'detail' => $detail ) );
		}
		return new \WP_Error(
			'bkp_webpay_http_' . $status,
			'' !== $detail ? $detail : __( 'Webpay respondió con un error.', 'booking-pro' ),
			array(
				'http'   => $status,
				'detail' => $detail,
			)
		);
	}
}
