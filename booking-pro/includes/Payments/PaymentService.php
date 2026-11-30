<?php
/**
 * Orquestación de pagos: crear cobros, procesar el retorno de la pasarela, reconciliar,
 * reembolsar y registrar pagos manuales.
 *
 * Regla de oro: el resultado de un pago SOLO se acepta tras confirmarlo contra el proveedor
 * desde el servidor (commit/status) y verificar orden, sesión y monto contra nuestra BD.
 * Los parámetros del navegador (token_ws, TBK_*) se usan únicamente para *encontrar* el pago.
 *
 * Eventos: bkp_payment_paid($payment,$booking) · bkp_payment_failed($payment,$booking)
 *          bkp_payment_refunded($refund,$booking)
 *
 * @package BookingPro
 */

namespace BookingPro\Payments;

use BookingPro\Booking\Statuses;
use BookingPro\Core\Audit;
use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Plugin;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class PaymentService {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public static function register(): void {
		add_action(
			'bkp_booking_cancelled',
			static function ( array $booking, string $actor, string $reason, string $refund ): void {
				Plugin::instance()->payment_service()->on_booking_cancelled( $booking, $actor, $reason, $refund );
			},
			5,
			4
		);
		add_action(
			'bkp_booking_expired',
			static function ( array $booking ): void {
				Plugin::instance()->payment_service()->cancel_open_payments( (int) $booking['id'], 'expired' );
			}
		);
	}

	/* ---------------------------------------------------------------------------------------
	 * Pasarela activa
	 * ------------------------------------------------------------------------------------ */

	public function gateway(): ?GatewayInterface {
		return GatewayRegistry::get( Settings::str( 'payments.gateway' ) );
	}

	public function gateway_ready(): bool {
		$gw = $this->gateway();
		return $gw && $gw->is_configured();
	}

	/* ---------------------------------------------------------------------------------------
	 * Iniciar cobro
	 * ------------------------------------------------------------------------------------ */

	/**
	 * Crea el cobro y la transacción en la pasarela.
	 *
	 * @param array<string,mixed> $booking
	 * @return array{payment_id:int,redirect:array<string,mixed>}|\WP_Error
	 */
	public function start_checkout( array $booking, float $amount ) {
		$gw = $this->gateway();
		if ( ! $gw || ! $gw->is_configured() ) {
			return new \WP_Error( 'bkp_payment_unavailable', __( 'El pago en línea no está disponible en este momento.', 'booking-pro' ), array( 'status' => 503 ) );
		}
		if ( ! $gw->supports_currency( (string) $booking['currency'] ) ) {
			return new \WP_Error( 'bkp_payment_currency', __( 'La pasarela no admite la moneda de esta reserva.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		if ( $amount <= 0 ) {
			return new \WP_Error( 'bkp_payment_amount', __( 'El monto a pagar no es válido.', 'booking-pro' ), array( 'status' => 400 ) );
		}

		$repo       = $this->plugin->payments_repo();
		$payment_id = 0;
		$buy_order  = '';
		for ( $i = 0; $i < 5 && ! $payment_id; $i++ ) {
			// buy_order ≤ 26 caracteres (límite de Transbank).
			$buy_order  = 'B' . (int) $booking['id'] . 'P' . substr( bin2hex( random_bytes( 5 ) ), 0, 10 );
			$payment_id = $repo->insert(
				array(
					'booking_id' => (int) $booking['id'],
					'gateway'    => $gw->id(),
					'kind'       => 'charge',
					'status'     => 'initiated',
					'amount'     => $amount,
					'currency'   => (string) $booking['currency'],
					'buy_order'  => $buy_order,
					'session_id' => (string) $booking['code'],
					'environment' => 'webpay' === $gw->id() ? Settings::str( 'payments.webpay_env' ) : '',
				)
			);
		}
		if ( ! $payment_id ) {
			return new \WP_Error( 'bkp_db', __( 'No pudimos iniciar el pago.', 'booking-pro' ), array( 'status' => 500 ) );
		}
		$payment = $repo->find( $payment_id );

		$tx = $gw->create_transaction( $payment, $booking );
		if ( is_wp_error( $tx ) ) {
			$repo->update( $payment_id, array( 'status' => 'failed', 'failure_reason' => mb_substr( $tx->get_error_message(), 0, 250 ) ) );
			Logger::error( 'payments', 'No se pudo crear la transacción', array( 'booking_id' => $booking['id'], 'error' => $tx->get_error_message() ) );
			return new \WP_Error( 'bkp_payment_create', __( 'No pudimos iniciar el pago con la pasarela. Inténtalo nuevamente.', 'booking-pro' ), array( 'status' => 502 ) );
		}
		$repo->update( $payment_id, array( 'token' => $tx['token'], 'status' => 'pending' ) );
		$this->plugin->booking_service()->extend_hold( (int) $booking['id'] );

		return array(
			'payment_id' => $payment_id,
			'redirect'   => $tx['redirect'],
		);
	}

	/** Reintenta el pago de una reserva con cupo aún retenido. */
	public function retry( int $booking_id ) {
		$b = $this->plugin->booking_service()->get( $booking_id );
		if ( ! $b || Statuses::PENDING_PAYMENT !== $b['status'] ) {
			return new \WP_Error( 'bkp_retry', __( 'Esta reserva ya no admite pago. Realiza una nueva reserva.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		$this->cancel_open_payments( $booking_id, 'replaced' );
		return $this->start_checkout( $b, (float) $b['deposit_due'] );
	}

	/* ---------------------------------------------------------------------------------------
	 * Retorno desde la pasarela
	 * ------------------------------------------------------------------------------------ */

	/**
	 * Procesa el regreso del cliente desde la pasarela.
	 *
	 * @param array<string,mixed> $request Parámetros GET/POST sin slashes.
	 * @return array{result:string,booking:?array<string,mixed>,payment:?array<string,mixed>,message:string}
	 *         result: paid | failed | aborted | timeout | conflict | error
	 */
	public function handle_return( string $gateway_id, array $request ): array {
		$gw = GatewayRegistry::get( $gateway_id );
		if ( ! $gw ) {
			return $this->out( 'error', null, null, __( 'Pasarela desconocida.', 'booking-pro' ) );
		}
		$ret  = $gw->parse_return( $request );
		$repo = $this->plugin->payments_repo();

		if ( 'commit' === $ret['flow'] ) {
			$payment = $repo->find_by( 'token', $ret['token'] );
			if ( ! $payment || $payment['gateway'] !== $gateway_id || 'charge' !== $payment['kind'] ) {
				Logger::warning( 'payments', 'Retorno con token desconocido', array( 'gateway' => $gateway_id ) );
				return $this->out( 'error', null, null, __( 'No encontramos la transacción.', 'booking-pro' ) );
			}
			return $this->settle( $gw, $payment );
		}

		// Cliente abandonó el formulario, expiró el tiempo o hubo un error en el formulario.
		$payment = '' !== $ret['buy_order'] ? $repo->find_by( 'buy_order', $ret['buy_order'] ) : ( '' !== $ret['token'] ? $repo->find_by( 'token', $ret['token'] ) : null );
		if ( ! $payment || $payment['gateway'] !== $gateway_id || ( '' !== $ret['session_id'] && $payment['session_id'] !== $ret['session_id'] ) ) {
			return $this->out( 'error', null, null, __( 'No encontramos la transacción.', 'booking-pro' ) );
		}
		$booking = $this->plugin->booking_service()->get( (int) $payment['booking_id'] );
		if ( in_array( $payment['status'], array( 'initiated', 'pending' ), true ) ) {
			$reason = 'timeout' === $ret['flow'] ? __( 'Se agotó el tiempo para pagar.', 'booking-pro' ) : __( 'El pago fue cancelado.', 'booking-pro' );
			$repo->update( (int) $payment['id'], array( 'status' => 'cancelled', 'failure_reason' => $reason ) );
			$payment = $repo->find( (int) $payment['id'] );
		}
		return $this->out( 'timeout' === $ret['flow'] ? 'timeout' : 'aborted', $booking, $payment, __( 'El pago no se completó.', 'booking-pro' ) );
	}

	/**
	 * Confirma contra el proveedor de forma idempotente y atómica (bloqueo de fila).
	 *
	 * @param array<string,mixed> $payment
	 * @return array{result:string,booking:?array<string,mixed>,payment:?array<string,mixed>,message:string}
	 */
	private function settle( GatewayInterface $gw, array $payment ): array {
		global $wpdb;
		$repo = $this->plugin->payments_repo();

		$wpdb->query( 'START TRANSACTION' );
		$locked = $repo->lock( (int) $payment['id'] );
		if ( ! $locked ) {
			$wpdb->query( 'ROLLBACK' );
			return $this->out( 'error', null, null, __( 'No encontramos la transacción.', 'booking-pro' ) );
		}

		// Idempotencia: si ya está resuelto no se vuelve a confirmar (recarga/doble clic del cliente).
		if ( ! in_array( $locked['status'], array( 'initiated', 'pending' ), true ) ) {
			$wpdb->query( 'COMMIT' );
			$booking = $this->plugin->booking_service()->get( (int) $locked['booking_id'] );
			return $this->out( 'paid' === $locked['status'] ? 'paid' : 'failed', $booking, $locked, '' );
		}

		$res = $gw->confirm( $locked );
		if ( is_wp_error( $res ) ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'payments', 'Fallo al confirmar el pago', array( 'payment_id' => $locked['id'], 'error' => $res->get_error_message() ) );
			// Queda "pending": el reconciliador consultará el estado real más tarde.
			$booking = $this->plugin->booking_service()->get( (int) $locked['booking_id'] );
			return $this->out( 'error', $booking, $locked, __( 'No pudimos confirmar tu pago todavía. Si te cobraron, tu reserva se confirmará automáticamente en unos minutos.', 'booking-pro' ) );
		}
		$final = $this->apply_result( $locked, $res );
		$wpdb->query( 'COMMIT' );

		return $this->after_result( $final );
	}

	/**
	 * Valida el resultado del proveedor contra nuestros datos y lo persiste (llamar con la fila bloqueada).
	 *
	 * @param array<string,mixed> $locked
	 * @param array<string,mixed> $res    Resultado normalizado de la pasarela.
	 * @return array<string,mixed> Fila de pago actualizada.
	 */
	private function apply_result( array $locked, array $res ): array {
		$repo     = $this->plugin->payments_repo();
		$state    = (string) $res['status'];
		$mismatch = false;

		if ( 'paid' === $state ) {
			$mismatch = ( '' !== $res['buy_order'] && $res['buy_order'] !== $locked['buy_order'] )
				|| ( '' !== $res['session_id'] && $res['session_id'] !== $locked['session_id'] )
				|| (int) round( (float) $res['amount'] ) !== (int) round( (float) $locked['amount'] );
			if ( $mismatch ) {
				Logger::error(
					'payments',
					'Inconsistencia entre el pago autorizado y el registro local',
					array(
						'payment_id'      => $locked['id'],
						'expected_amount' => $locked['amount'],
						'received_amount' => $res['amount'],
					)
				);
			}
		}

		$update = array(
			'authorization_code' => $res['authorization_code'],
			'card_last4'         => $res['card_last4'],
			'payment_type'       => $res['payment_type'],
			'installments'       => $res['installments'],
			'response_code'      => $res['response_code'],
			'raw'                => $res['raw'],
		);
		if ( 'pending' === $state ) {
			$repo->update( (int) $locked['id'], $update );
		} elseif ( 'paid' === $state && ! $mismatch ) {
			$update['status']         = 'paid';
			$update['paid_at']        = $res['paid_at'] ?: gmdate( 'Y-m-d H:i:s' );
			$update['failure_reason'] = '';
			$repo->update( (int) $locked['id'], $update );
		} else {
			$update['status']         = 'failed';
			$update['failure_reason'] = mb_substr( $mismatch ? __( 'Los datos de la transacción no coinciden con la reserva.', 'booking-pro' ) : (string) $res['failure_reason'], 0, 250 );
			$repo->update( (int) $locked['id'], $update );
		}
		$row = $repo->find( (int) $locked['id'] );
		if ( $mismatch ) {
			$row['_mismatch'] = true;
		}
		return $row;
	}

	/**
	 * Acciones posteriores a persistir el resultado (fuera de la transacción).
	 *
	 * @param array<string,mixed> $payment
	 * @return array{result:string,booking:?array<string,mixed>,payment:?array<string,mixed>,message:string}
	 */
	private function after_result( array $payment ): array {
		$bookings = $this->plugin->booking_service();
		$mismatch = ! empty( $payment['_mismatch'] );
		unset( $payment['_mismatch'] );
		$booking = $bookings->get( (int) $payment['booking_id'] );

		if ( 'paid' === $payment['status'] ) {
			$outcome = $bookings->confirm_after_payment( (int) $payment['booking_id'] );
			$booking = $bookings->get( (int) $payment['booking_id'] );
			if ( in_array( $outcome, array( 'conflict', 'cancelled' ), true ) ) {
				// Se cobró pero el horario ya no existe: devolver el dinero automáticamente.
				$refund = $this->refund( (int) $payment['id'], null, __( 'Horario ya no disponible al confirmar el pago.', 'booking-pro' ), 'system' );
				if ( is_wp_error( $refund ) ) {
					Logger::error( 'payments', 'Reembolso automático falló: requiere revisión manual', array( 'payment_id' => $payment['id'] ) );
				}
				$booking = $bookings->get( (int) $payment['booking_id'] );
				return $this->out( 'conflict', $booking, $payment, __( 'Tu pago fue recibido, pero el horario ya no estaba disponible. Te reembolsaremos el monto completo.', 'booking-pro' ) );
			}
			do_action( 'bkp_payment_paid', $payment, $booking );
			return $this->out( 'paid', $booking, $payment, '' );
		}

		if ( 'failed' === $payment['status'] ) {
			if ( $mismatch ) {
				// Autorizado por el banco pero inconsistente: anular para no cobrar a un cliente sin reserva.
				$this->try_reverse_authorized( $payment );
			}
			do_action( 'bkp_payment_failed', $payment, $booking );
			return $this->out( 'failed', $booking, $payment, (string) $payment['failure_reason'] );
		}
		return $this->out( 'error', $booking, $payment, __( 'El pago sigue en proceso.', 'booking-pro' ) );
	}

	/** @param array<string,mixed> $payment */
	private function try_reverse_authorized( array $payment ): void {
		$gw = GatewayRegistry::get( (string) $payment['gateway'] );
		if ( $gw && $gw->can_refund() && '' !== (string) $payment['token'] ) {
			$r = $gw->refund( $payment, (float) $payment['amount'] );
			Logger::warning( 'payments', 'Reverso de transacción inconsistente', array( 'payment_id' => $payment['id'], 'ok' => ! is_wp_error( $r ) ) );
		}
	}

	/**
	 * @param array<string,mixed>|null $booking
	 * @param array<string,mixed>|null $payment
	 * @return array{result:string,booking:?array<string,mixed>,payment:?array<string,mixed>,message:string}
	 */
	private function out( string $result, ?array $booking, ?array $payment, string $message ): array {
		return array(
			'result'  => $result,
			'booking' => $booking,
			'payment' => $payment,
			'message' => $message,
		);
	}

	/* ---------------------------------------------------------------------------------------
	 * Reconciliación (cron)
	 * ------------------------------------------------------------------------------------ */

	public function expire_stale_payments(): void {
		global $wpdb;
		$t    = $this->plugin->payments_repo()->table();
		$repo = $this->plugin->payments_repo();

		// Cobros que nunca llegaron a la pasarela.
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'failed', failure_reason = %s, updated_at = %s WHERE status = 'initiated' AND kind = 'charge' AND created_at < %s", __( 'No se inició el pago.', 'booking-pro' ), gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Pendientes: pasada la ventana de commit de Transbank (5 min) se consulta el estado real.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'pending' AND kind = 'charge' AND created_at < %s ORDER BY id ASC LIMIT 20", gmdate( 'Y-m-d H:i:s', time() - 6 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $id ) {
			$payment = $repo->find( (int) $id );
			if ( $payment ) {
				$this->reconcile( $payment );
			}
		}
	}

	/** @param array<string,mixed> $payment */
	public function reconcile( array $payment ): void {
		global $wpdb;
		$gw   = GatewayRegistry::get( (string) $payment['gateway'] );
		$repo = $this->plugin->payments_repo();
		if ( ! $gw || '' === (string) $payment['token'] ) {
			return;
		}
		$res = $gw->status( $payment );
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			$http = is_array( $data ) ? (int) ( $data['http'] ?? 0 ) : 0;
			if ( in_array( $http, array( 404, 422 ), true ) ) {
				// La pasarela ya no conoce el token: expiró sin pagarse.
				$repo->update( (int) $payment['id'], array( 'status' => 'cancelled', 'failure_reason' => __( 'La transacción expiró sin completarse.', 'booking-pro' ) ) );
			}
			return;
		}
		if ( 'pending' === $res['status'] ) {
			if ( Tz::from_mysql( $payment['created_at'] ) < time() - 20 * MINUTE_IN_SECONDS ) {
				$repo->update( (int) $payment['id'], array( 'status' => 'cancelled', 'failure_reason' => __( 'La transacción expiró sin completarse.', 'booking-pro' ) ) );
			}
			return;
		}
		$wpdb->query( 'START TRANSACTION' );
		$locked = $repo->lock( (int) $payment['id'] );
		if ( ! $locked || ! in_array( $locked['status'], array( 'initiated', 'pending' ), true ) ) {
			$wpdb->query( 'ROLLBACK' );
			return;
		}
		$final = $this->apply_result( $locked, $res );
		$wpdb->query( 'COMMIT' );
		$this->after_result( $final );
	}

	/* ---------------------------------------------------------------------------------------
	 * Cancelaciones y reembolsos
	 * ------------------------------------------------------------------------------------ */

	public function cancel_open_payments( int $booking_id, string $reason ): void {
		global $wpdb;
		$t = $this->plugin->payments_repo()->table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'cancelled', failure_reason = %s, updated_at = %s WHERE booking_id = %d AND kind = 'charge' AND status IN ('initiated','pending')", $reason, gmdate( 'Y-m-d H:i:s' ), $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @param array<string,mixed> $booking */
	public function on_booking_cancelled( array $booking, string $actor, string $reason, string $refund_decision ): void {
		$this->cancel_open_payments( (int) $booking['id'], 'cancelled' );
		$net = (float) $booking['paid'] - (float) $booking['refunded'];
		if ( $net <= 0 ) {
			return;
		}
		if ( 'full' === $refund_decision ) {
			$res = $this->refund_booking( (int) $booking['id'], __( 'Cancelación de la reserva', 'booking-pro' ), 'system' );
			if ( is_wp_error( $res ) ) {
				$this->plugin->bookings()->update( (int) $booking['id'], array( 'needs_review' => 1 ) );
			}
		} elseif ( 'customer' === $actor && 'manual' === $refund_decision ) {
			$this->plugin->bookings()->update( (int) $booking['id'], array( 'needs_review' => 1 ) );
		}
	}

	/** Reembolsa todo lo cobrado y no reembolsado de una reserva. */
	public function refund_booking( int $booking_id, string $reason, string $actor = 'admin' ) {
		$errors = array();
		$done   = 0;
		foreach ( $this->plugin->payments_repo()->for_booking( $booking_id ) as $p ) {
			if ( 'charge' !== $p['kind'] || 'paid' !== $p['status'] || $this->refundable_amount( $p ) <= 0 ) {
				continue;
			}
			$res = $this->refund( (int) $p['id'], null, $reason, $actor );
			if ( is_wp_error( $res ) ) {
				$errors[] = $res->get_error_message();
			} else {
				++$done;
			}
		}
		if ( $errors ) {
			return new \WP_Error( 'bkp_refund', implode( ' ', $errors ), array( 'status' => 502 ) );
		}
		return $done;
	}

	/** @param array<string,mixed> $payment */
	public function refundable_amount( array $payment ): float {
		if ( 'charge' !== $payment['kind'] || 'paid' !== $payment['status'] ) {
			return 0.0;
		}
		$refunded = 0.0;
		foreach ( $this->plugin->payments_repo()->query( array( 'where' => array( 'parent_id' => (int) $payment['id'], 'kind' => 'refund', 'status' => 'paid' ), 'per_page' => 0 ) )['items'] as $r ) {
			$refunded += (float) $r['amount'];
		}
		return max( 0.0, round( (float) $payment['amount'] - $refunded, 2 ) );
	}

	/**
	 * Reembolsa (total o parcial) un cobro pagado.
	 *
	 * @return array<string,mixed>|\WP_Error Fila del reembolso.
	 */
	public function refund( int $payment_id, ?float $amount, string $reason = '', string $actor = 'admin' ) {
		$repo = $this->plugin->payments_repo();
		$p    = $repo->find( $payment_id );
		if ( ! $p || 'charge' !== $p['kind'] || 'paid' !== $p['status'] ) {
			return new \WP_Error( 'bkp_refund', __( 'Solo se pueden reembolsar pagos aprobados.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		$refundable = $this->refundable_amount( $p );
		$amount     = null === $amount ? $refundable : round( $amount, 2 );
		if ( $amount <= 0 || $amount > $refundable + 0.001 ) {
			return new \WP_Error(
				'bkp_refund_amount',
				sprintf(
					/* translators: %s: amount */
					__( 'El monto a reembolsar debe ser mayor que 0 y como máximo %s.', 'booking-pro' ),
					\BookingPro\Support\Money::format( $refundable, (string) $p['currency'] )
				),
				array( 'status' => 400 )
			);
		}

		$result = array( 'authorization_code' => '', 'response_code' => '', 'raw' => array() );
		if ( 'manual' !== $p['gateway'] ) {
			$gw = GatewayRegistry::get( (string) $p['gateway'] );
			if ( ! $gw || ! $gw->can_refund() ) {
				return new \WP_Error( 'bkp_refund', __( 'Esta pasarela no permite reembolsos automáticos.', 'booking-pro' ), array( 'status' => 400 ) );
			}
			$result = $gw->refund( $p, $amount );
			if ( is_wp_error( $result ) ) {
				Logger::error( 'payments', 'Reembolso rechazado', array( 'payment_id' => $payment_id, 'error' => $result->get_error_message() ) );
				return new \WP_Error( 'bkp_refund', $result->get_error_message(), array( 'status' => 502 ) );
			}
		}

		$refund_id = 0;
		for ( $i = 0; $i < 5 && ! $refund_id; $i++ ) {
			$refund_id = $repo->insert(
				array(
					'booking_id'         => (int) $p['booking_id'],
					'gateway'            => $p['gateway'],
					'kind'               => 'refund',
					'status'             => 'paid',
					'amount'             => $amount,
					'currency'           => $p['currency'],
					'buy_order'          => 'R' . $payment_id . 'X' . substr( bin2hex( random_bytes( 4 ) ), 0, 8 ),
					'session_id'         => $p['session_id'],
					'authorization_code' => $result['authorization_code'],
					'response_code'      => $result['response_code'],
					'parent_id'          => $payment_id,
					'failure_reason'     => mb_substr( $reason, 0, 250 ),
					'environment'        => $p['environment'],
					'raw'                => $result['raw'],
					'paid_at'            => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}
		$booking = $this->plugin->booking_service()->sync_payments( (int) $p['booking_id'] );
		if ( 'system' !== $actor ) {
			Audit::record( 'payment.refund', 'payment', $payment_id, null, array( 'amount' => $amount, 'reason' => $reason ) );
		}
		$row = $repo->find( $refund_id );
		do_action( 'bkp_payment_refunded', $row, $booking );
		return $row;
	}

	/**
	 * Registra un pago recibido fuera de línea (efectivo, transferencia, POS).
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function record_manual( int $booking_id, float $amount, string $method, string $note = '' ) {
		$booking = $this->plugin->booking_service()->get( $booking_id );
		if ( ! $booking ) {
			return new \WP_Error( 'bkp_not_found', __( 'La reserva no existe.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		if ( $amount <= 0 ) {
			return new \WP_Error( 'bkp_payment_amount', __( 'El monto debe ser mayor que 0.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		$method = in_array( $method, array( 'cash', 'transfer', 'card_pos', 'other' ), true ) ? $method : 'other';
		$id     = $this->plugin->payments_repo()->insert(
			array(
				'booking_id'     => $booking_id,
				'gateway'        => 'manual',
				'kind'           => 'charge',
				'status'         => 'paid',
				'amount'         => $amount,
				'currency'       => $booking['currency'],
				'buy_order'      => 'M' . $booking_id . 'X' . substr( bin2hex( random_bytes( 4 ) ), 0, 8 ),
				'session_id'     => $booking['code'],
				'payment_type'   => $method,
				'failure_reason' => mb_substr( sanitize_text_field( $note ), 0, 250 ),
				'paid_at'        => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $id ) {
			return new \WP_Error( 'bkp_db', __( 'No se pudo registrar el pago.', 'booking-pro' ), array( 'status' => 500 ) );
		}
		Audit::record( 'payment.manual', 'payment', $id, null, array( 'booking_id' => $booking_id, 'amount' => $amount, 'method' => $method ) );
		if ( in_array( $booking['status'], array( Statuses::PENDING, Statuses::PENDING_PAYMENT ), true ) ) {
			$this->cancel_open_payments( $booking_id, 'manual_payment' );
			$this->plugin->booking_service()->confirm_after_payment( $booking_id );
		} else {
			$this->plugin->booking_service()->sync_payments( $booking_id );
		}
		$row = $this->plugin->payments_repo()->find( $id );
		do_action( 'bkp_payment_paid', $row, $this->plugin->booking_service()->get( $booking_id ) );
		return $row;
	}

	/* ---------------------------------------------------------------------------------------
	 * Comprobantes
	 * ------------------------------------------------------------------------------------ */

	/** @param array<string,mixed> $payment */
	public function receipt_url( array $payment ): string {
		return add_query_arg(
			array(
				'bkp_endpoint' => 'receipt',
				'bkp_p'        => (int) $payment['id'],
				'k'            => Tokens::receipt( $payment ),
			),
			home_url( '/' )
		);
	}
}
