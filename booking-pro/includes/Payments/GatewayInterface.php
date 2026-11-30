<?php
/**
 * Contrato de una pasarela de pago.
 *
 * Para añadir Mercado Pago, Flow o Stripe: implementa esta interfaz y regístrala con
 * el filtro `bkp_payment_gateways`. PaymentService orquesta; la pasarela solo traduce
 * hacia/desde la API del proveedor. Los resultados se normalizan (ver confirm()).
 *
 * @package BookingPro
 */

namespace BookingPro\Payments;

defined( 'ABSPATH' ) || exit;

interface GatewayInterface {

	public function id(): string;

	public function label(): string;

	public function supports_currency( string $currency ): bool;

	/** ¿Tiene credenciales y ajustes mínimos para operar? */
	public function is_configured(): bool;

	public function can_refund(): bool;

	/**
	 * Crea la transacción en el proveedor.
	 *
	 * @param array<string,mixed> $payment Fila de pago (ya con buy_order/session_id).
	 * @param array<string,mixed> $booking
	 * @return array{token:string,redirect:array{url:string,method:string,fields:array<string,string>},raw?:array<string,mixed>}|\WP_Error
	 */
	public function create_transaction( array $payment, array $booking );

	/**
	 * Interpreta los parámetros con los que el proveedor devuelve al cliente al sitio.
	 *
	 * @param array<string,mixed> $request Parámetros GET/POST ya sin slashes.
	 * @return array{flow:string,token:string,buy_order:string,session_id:string} flow: commit|abort|timeout|error
	 */
	public function parse_return( array $request ): array;

	/**
	 * Confirma la transacción CONTRA EL PROVEEDOR (servidor a servidor) y normaliza el resultado.
	 * Nunca debe fiarse de datos del navegador.
	 *
	 * @param array<string,mixed> $payment
	 * @return array{
	 *   status:string, amount:float, buy_order:string, session_id:string, authorization_code:string,
	 *   card_last4:string, payment_type:string, installments:int, response_code:string,
	 *   paid_at:?string, failure_reason:string, raw:array<string,mixed>
	 * }|\WP_Error status: paid|failed|pending
	 */
	public function confirm( array $payment );

	/**
	 * Consulta (solo lectura) el estado actual en el proveedor. Mismo formato que confirm().
	 *
	 * @param array<string,mixed> $payment
	 * @return array<string,mixed>|\WP_Error
	 */
	public function status( array $payment );

	/**
	 * @param array<string,mixed> $payment Pago original (cobro).
	 * @return array{authorization_code:string,response_code:string,raw:array<string,mixed>}|\WP_Error
	 */
	public function refund( array $payment, float $amount );
}
