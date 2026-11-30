<?php
/**
 * Pagos: historial, detalle, reembolsos y exportación.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Audit;
use BookingPro\Database\Schema;
use BookingPro\Rest\BaseController;
use BookingPro\Support\Csv;

defined( 'ABSPATH' ) || exit;

final class PaymentsController extends BaseController {

	public function register_routes(): void {
		$cap = 'bkp_view_payments';
		register_rest_route( self::NS, '/payments', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'index' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/payments/summary', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'summary' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/payments/export', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'export' ), 'permission_callback' => $this->can( 'bkp_export_data' ) ),
		) );
		register_rest_route( self::NS, '/payments/(?P<id>\d+)', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'show' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/payments/(?P<id>\d+)/refund', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'refund' ), 'permission_callback' => $this->can( 'bkp_refund_payments' ) ),
		) );
	}

	/** @return array<string,mixed> */
	private function filters( \WP_REST_Request $req ): array {
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'from' ), (string) $req->get_param( 'to' ) );
		return array(
			'status'  => sanitize_key( (string) $req->get_param( 'status' ) ),
			'gateway' => sanitize_key( (string) $req->get_param( 'gateway' ) ),
			'kind'    => sanitize_key( (string) $req->get_param( 'kind' ) ),
			'from'    => $from,
			'to'      => $to,
			'search'  => sanitize_text_field( (string) $req->get_param( 'search' ) ),
		);
	}

	public function index( \WP_REST_Request $req ) {
		$pg  = $this->pagination( $req );
		$res = $this->plugin()->payments_repo()->list_detailed( array_merge( $this->filters( $req ), $pg ) );
		$svc = $this->plugin()->payment_service();
		foreach ( $res['items'] as &$p ) {
			$p['refundable_amount'] = $svc->refundable_amount( $p );
			$p['receipt_url']       = ( 'charge' === $p['kind'] && 'paid' === $p['status'] ) ? $svc->receipt_url( $p ) : '';
		}
		unset( $p );
		return $this->paged( $this->ok( $res['items'] ), $res['total'], $pg['per_page'] );
	}

	public function show( \WP_REST_Request $req ) {
		$p = $this->plugin()->payments_repo()->find( (int) $req['id'] );
		if ( ! $p ) {
			return $this->not_found();
		}
		$svc = $this->plugin()->payment_service();
		unset( $p['token'] );
		// El payload crudo del proveedor se muestra solo a quien puede reembolsar (auditoría técnica).
		if ( ! current_user_can( 'bkp_refund_payments' ) ) {
			unset( $p['raw'] );
		}
		$p['refundable_amount'] = $svc->refundable_amount( $p );
		$p['receipt_url']       = ( 'charge' === $p['kind'] && 'paid' === $p['status'] ) ? $svc->receipt_url( $p ) : '';
		$p['booking']           = $this->plugin()->bookings()->find( (int) $p['booking_id'] );
		$p['refunds']           = $this->plugin()->payments_repo()->query( array( 'where' => array( 'parent_id' => (int) $p['id'] ), 'per_page' => 0 ) )['items'];
		foreach ( $p['refunds'] as &$r ) {
			unset( $r['raw'], $r['token'] );
		}
		return $this->ok( $p );
	}

	public function refund( \WP_REST_Request $req ) {
		$body   = $this->body( $req );
		$amount = isset( $body['amount'] ) && '' !== $body['amount'] ? (float) $body['amount'] : null;
		$res    = $this->plugin()->payment_service()->refund( (int) $req['id'], $amount, sanitize_text_field( (string) ( $body['reason'] ?? '' ) ), 'admin' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		unset( $res['raw'], $res['token'] );
		return $this->ok( $res, 201 );
	}

	/** KPIs de la pantalla de pagos para el rango dado. */
	public function summary( \WP_REST_Request $req ) {
		global $wpdb;
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'from' ), (string) $req->get_param( 'to' ) );
		$t     = Schema::table( 'payments' );
		$where = array( '1=1' );
		$args  = array();
		if ( $from ) {
			$where[] = 'created_at >= %s';
			$args[]  = $from;
		}
		if ( $to ) {
			$where[] = 'created_at < %s';
			$args[]  = $to;
		}
		$sql  = "SELECT kind, status, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total FROM {$t} WHERE " . implode( ' AND ', $where ) . ' GROUP BY kind, status'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array( 'collected' => 0.0, 'refunded' => 0.0, 'pending' => 0, 'failed' => 0, 'paid_count' => 0 );
		foreach ( (array) $rows as $r ) {
			if ( 'charge' === $r['kind'] && 'paid' === $r['status'] ) {
				$out['collected']  += (float) $r['total'];
				$out['paid_count'] += (int) $r['n'];
			} elseif ( 'refund' === $r['kind'] && 'paid' === $r['status'] ) {
				$out['refunded'] += (float) $r['total'];
			} elseif ( 'charge' === $r['kind'] && in_array( $r['status'], array( 'pending', 'initiated' ), true ) ) {
				$out['pending'] += (int) $r['n'];
			} elseif ( 'charge' === $r['kind'] && in_array( $r['status'], array( 'failed', 'cancelled' ), true ) ) {
				$out['failed'] += (int) $r['n'];
			}
		}
		$out['net'] = $out['collected'] - $out['refunded'];
		return $this->ok( $out );
	}

	public function export( \WP_REST_Request $req ) {
		$res  = $this->plugin()->payments_repo()->list_detailed( array_merge( $this->filters( $req ), array( 'per_page' => 5000 ) ) );
		$rows = array();
		foreach ( $res['items'] as $p ) {
			$rows[] = array( $p['id'], $p['created_at'], $p['paid_at'], $p['kind'], $p['status'], $p['gateway'], $p['environment'], $p['amount'], $p['currency'], $p['booking_code'], $p['customer_name'], $p['service_name'], $p['buy_order'], $p['authorization_code'], $p['card_last4'], $p['payment_type'], $p['installments'], $p['response_code'], $p['failure_reason'] );
		}
		Audit::record( 'export.payments', 'payment', 0, null, array( 'rows' => count( $rows ) ) );
		Csv::download(
			'pagos-' . gmdate( 'Ymd-His' ) . '.csv',
			array( 'ID', 'Creado (UTC)', 'Pagado (UTC)', 'Tipo', 'Estado', 'Pasarela', 'Ambiente', 'Monto', 'Moneda', 'Reserva', 'Cliente', 'Servicio', 'Orden de compra', 'Código de autorización', 'Tarjeta (últimos 4)', 'Tipo de pago', 'Cuotas', 'Código de respuesta', 'Motivo / nota' ),
			$rows,
			'comma' === $req->get_param( 'delimiter' ) ? ',' : ';'
		);
		return $this->ok( array() );
	}
}
