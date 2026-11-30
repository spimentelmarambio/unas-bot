<?php
/**
 * Clientes (CRM): búsqueda avanzada, ficha con historial, etiquetas, exportación y anonimización.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Core\Audit;
use BookingPro\Rest\BaseController;
use BookingPro\Support\Csv;
use BookingPro\Support\Rut;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class CustomersController extends BaseController {

	public function register_routes(): void {
		$cap = 'bkp_manage_customers';
		register_rest_route( self::NS, '/customers', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'index' ), 'permission_callback' => $this->can( array( $cap, 'bkp_manage_bookings' ) ) ),
			array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => $this->can( array( $cap, 'bkp_manage_bookings' ) ) ),
		) );
		register_rest_route( self::NS, '/customers/tags', array(
			array( 'methods' => 'GET', 'callback' => fn() => $this->ok( $this->plugin()->customers()->all_tags() ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/customers/export', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'export' ), 'permission_callback' => $this->can( 'bkp_export_data' ) ),
		) );
		register_rest_route( self::NS, '/customers/(?P<id>\d+)', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'show' ), 'permission_callback' => $this->can( $cap ) ),
			array( 'methods' => 'PUT,PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => $this->can( $cap ) ),
			array( 'methods' => 'DELETE', 'callback' => array( $this, 'destroy' ), 'permission_callback' => $this->can( $cap ) ),
		) );
	}

	/** @param array<string,mixed> $c */
	private function present( array $c ): array {
		$c['rut_formatted'] = '' !== $c['rut'] ? Rut::format( (string) $c['rut'] ) : '';
		$c['name']          = trim( $c['first_name'] . ' ' . $c['last_name'] );
		return $c;
	}

	/** @return array<string,mixed> */
	private function filters( \WP_REST_Request $req ): array {
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'last_from' ), (string) $req->get_param( 'last_to' ) );
		return array(
			'search'     => sanitize_text_field( (string) $req->get_param( 'search' ) ),
			'tag'        => sanitize_text_field( (string) $req->get_param( 'tag' ) ),
			'min_visits' => (int) $req->get_param( 'min_visits' ),
			'last_from'  => $from,
			'last_to'    => $to,
			'marketing'  => (bool) $req->get_param( 'marketing' ),
			'order_by'   => sanitize_key( (string) $req->get_param( 'order_by' ) ),
			'order'      => sanitize_key( (string) $req->get_param( 'order' ) ),
		);
	}

	public function index( \WP_REST_Request $req ) {
		$pg  = $this->pagination( $req );
		$res = $this->plugin()->customers()->search( array_merge( $this->filters( $req ), $pg ) );
		return $this->paged( $this->ok( array_map( array( $this, 'present' ), $res['items'] ) ), $res['total'], $pg['per_page'] );
	}

	public function create( \WP_REST_Request $req ) {
		$body = $this->body( $req );
		$id   = $this->plugin()->customer_service()->upsert( $body, 'admin', ! empty( $body['consent'] ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		Audit::record( 'customer.create', 'customer', $id );
		return $this->ok( $this->present( (array) $this->plugin()->customers()->find( $id ) ), 201 );
	}

	public function show( \WP_REST_Request $req ) {
		$c = $this->plugin()->customers()->find( (int) $req['id'] );
		if ( ! $c ) {
			return $this->not_found();
		}
		$bookings = $this->plugin()->bookings()->list_detailed( array( 'customer_id' => (int) $c['id'], 'per_page' => 100 ) )['items'];
		$mine     = $this->plugin()->payments_repo()->list_detailed( array( 'customer_id' => (int) $c['id'], 'per_page' => 200 ) )['items'];
		return $this->ok(
			array(
				'customer' => $this->present( $c ),
				'bookings' => array_map(
					static fn( $b ) => array_merge( $b, array( 'start_local' => Tz::format( (int) $b['start_ts'], (string) $b['timezone'], 'Y-m-d\TH:i' ) ) ),
					$bookings
				),
				'payments' => $mine,
			)
		);
	}

	public function update( \WP_REST_Request $req ) {
		$c = $this->plugin()->customers()->find( (int) $req['id'] );
		if ( ! $c || ! empty( $c['anonymized'] ) ) {
			return $this->not_found();
		}
		$body   = $this->body( $req );
		$merged = array_merge(
			array(
				'first_name' => $c['first_name'],
				'last_name'  => $c['last_name'],
				'email'      => $c['email'],
				'phone'      => $c['phone'],
				'rut'        => $c['rut'],
			),
			$body
		);
		$clean = $this->plugin()->customer_service()->clean( $merged, 'admin' );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$data = array_filter( $clean, static fn( $v ) => null !== $v );
		if ( isset( $body['comm_email'] ) || isset( $body['comm_whatsapp'] ) || isset( $body['marketing_consent'] ) ) {
			foreach ( array( 'comm_email', 'comm_whatsapp', 'marketing_consent' ) as $k ) {
				if ( isset( $body[ $k ] ) ) {
					$data[ $k ] = (int) filter_var( $body[ $k ], FILTER_VALIDATE_BOOLEAN );
				}
			}
		}
		$this->plugin()->customers()->update( (int) $c['id'], $data );
		Audit::record( 'customer.update', 'customer', (int) $c['id'], array_intersect_key( $c, $data ), $data );
		return $this->ok( $this->present( (array) $this->plugin()->customers()->find( (int) $c['id'] ) ) );
	}

	/** Anonimiza (derecho de supresión); conserva reservas y pagos sin datos personales. */
	public function destroy( \WP_REST_Request $req ) {
		$c = $this->plugin()->customers()->find( (int) $req['id'] );
		if ( ! $c ) {
			return $this->not_found();
		}
		$this->plugin()->customer_service()->anonymize( (int) $c['id'] );
		Audit::record( 'customer.anonymize', 'customer', (int) $c['id'] );
		return $this->ok( array( 'anonymized' => true ) );
	}

	public function export( \WP_REST_Request $req ) {
		$res  = $this->plugin()->customers()->search( array_merge( $this->filters( $req ), array( 'per_page' => 5000 ) ) );
		$rows = array();
		foreach ( $res['items'] as $c ) {
			$rows[] = array(
				$c['first_name'],
				$c['last_name'],
				Rut::format( (string) $c['rut'] ),
				$c['email'],
				$c['phone'],
				implode( ', ', (array) $c['tags'] ),
				$c['visits'],
				$c['total_spent'],
				$c['last_booking_at'],
				$c['comm_email'] ? 'Sí' : 'No',
				$c['comm_whatsapp'] ? 'Sí' : 'No',
				$c['marketing_consent'] ? 'Sí' : 'No',
				$c['consent_at'],
				$c['notes'],
				$c['created_at'],
			);
		}
		Audit::record( 'export.customers', 'customer', 0, null, array( 'rows' => count( $rows ) ) );
		Csv::download(
			'clientes-' . gmdate( 'Ymd-His' ) . '.csv',
			array( 'Nombre', 'Apellido', 'RUT', 'Correo', 'Teléfono', 'Etiquetas', 'Visitas', 'Gasto total', 'Última reserva (UTC)', 'Acepta correo', 'Acepta WhatsApp', 'Acepta marketing', 'Consentimiento (UTC)', 'Notas', 'Creado (UTC)' ),
			$rows,
			'comma' === $req->get_param( 'delimiter' ) ? ',' : ';'
		);
		return $this->ok( array() );
	}
}
