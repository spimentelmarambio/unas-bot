<?php
/**
 * Dashboard, calendario y reportes.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Booking\Statuses;
use BookingPro\Core\Audit;
use BookingPro\Core\Capabilities;
use BookingPro\Reports\DashboardService;
use BookingPro\Reports\ReportService;
use BookingPro\Rest\BaseController;
use BookingPro\Support\Csv;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class AnalyticsController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NS, '/dashboard', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'dashboard' ), 'permission_callback' => $this->can( 'bkp_view_dashboard' ) ),
		) );
		register_rest_route( self::NS, '/calendar', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'calendar' ), 'permission_callback' => $this->can( array( 'bkp_manage_bookings', 'bkp_view_all_bookings' ) ) ),
		) );
		register_rest_route( self::NS, '/reports', array(
			array( 'methods' => 'GET', 'callback' => fn() => $this->ok( ReportService::types() ), 'permission_callback' => $this->can( 'bkp_view_reports' ) ),
		) );
		register_rest_route( self::NS, '/reports/(?P<type>[a-z_]+)', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'report' ), 'permission_callback' => $this->can( 'bkp_view_reports' ) ),
		) );
		register_rest_route( self::NS, '/reports/(?P<type>[a-z_]+)/export', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'export' ), 'permission_callback' => $this->can( array( 'bkp_export_data', 'bkp_view_reports' ) ) ),
		) );
	}

	public function dashboard( \WP_REST_Request $req ) {
		$service = new DashboardService( $this->plugin() );
		$data    = $service->metrics(
			array(
				'from'               => (string) $req->get_param( 'from' ),
				'to'                 => (string) $req->get_param( 'to' ),
				'branch_id'          => (int) $req->get_param( 'branch_id' ),
				'professional_id'    => (int) $req->get_param( 'professional_id' ),
				'service_id'         => (int) $req->get_param( 'service_id' ),
				'status'             => array_filter( array_map( 'sanitize_key', explode( ',', (string) $req->get_param( 'status' ) ) ) ),
				'group'              => sanitize_key( (string) $req->get_param( 'group' ) ),
				'scope_professional' => Capabilities::professional_scope(),
			)
		);
		// Quien no administra el negocio no ve alertas de integraciones/pagos.
		if ( ! current_user_can( 'bkp_manage_settings' ) && ! current_user_can( 'bkp_manage_integrations' ) ) {
			$data['alerts'] = array_values( array_filter( $data['alerts'], static fn( $a ) => 'info' === $a['level'] && 'setup' !== $a['route'] ) );
		}
		return $this->ok( $data );
	}

	/** Eventos del calendario en un rango (fechas locales del sitio). */
	public function calendar( \WP_REST_Request $req ) {
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'start' ), (string) $req->get_param( 'end' ) );
		if ( ! $from || ! $to ) {
			return $this->invalid( array( 'start' => __( 'Indica el rango de fechas.', 'booking-pro' ) ) );
		}
		$show_cancelled = (bool) $req->get_param( 'show_cancelled' );
		$statuses       = $show_cancelled ? Statuses::all() : array( 'pending', 'pending_payment', 'confirmed', 'completed', 'no_show' );
		$res            = $this->plugin()->bookings()->list_detailed(
			array(
				'from'               => $from,
				'to'                 => $to,
				'status'             => $statuses,
				'branch_id'          => (int) $req->get_param( 'branch_id' ),
				'professional_id'    => (int) $req->get_param( 'professional_id' ),
				'service_id'         => (int) $req->get_param( 'service_id' ),
				'scope_professional' => Capabilities::professional_scope(),
				'order_by'           => 'start_at',
				'order'              => 'ASC',
				'per_page'           => 1000,
			)
		);
		$events = array_map(
			static fn( $b ) => array(
				'id'                => (int) $b['id'],
				'code'              => $b['code'],
				'status'            => $b['status'],
				'start_ts'          => (int) $b['start_ts'],
				'end_ts'            => (int) $b['end_ts'],
				'timezone'          => $b['timezone'],
				'customer_name'     => $b['customer_name'],
				'service_name'      => $b['service_name'],
				'service_color'     => $b['service_color'],
				'professional_id'   => (int) $b['professional_id'],
				'professional_name' => $b['professional_name'],
				'professional_color' => $b['professional_color'],
				'branch_name'       => $b['branch_name'],
				'participants'      => (int) $b['participants'],
				'payment_status'    => $b['payment_status'],
			),
			$res['items']
		);

		$off    = $this->plugin()->repo( 'time_off' )->query( array( 'where' => array( array( 'end_at', '>', $from ), array( 'start_at', '<', $to ) ), 'per_page' => 500 ) )['items'];
		$blocks = array();
		$pro_f  = (int) $req->get_param( 'professional_id' );
		$br_f   = (int) $req->get_param( 'branch_id' );
		foreach ( $off as $o ) {
			if ( $pro_f && $o['professional_id'] && (int) $o['professional_id'] !== $pro_f ) {
				continue;
			}
			if ( $br_f && $o['branch_id'] && (int) $o['branch_id'] !== $br_f ) {
				continue;
			}
			$blocks[] = array(
				'id'              => (int) $o['id'],
				'kind'            => $o['kind'],
				'reason'          => $o['reason'],
				'start_ts'        => Tz::from_mysql( $o['start_at'] ),
				'end_ts'          => Tz::from_mysql( $o['end_at'] ),
				'professional_id' => (int) $o['professional_id'],
				'branch_id'       => (int) $o['branch_id'],
			);
		}
		return $this->ok( array( 'timezone' => wp_timezone_string(), 'events' => $events, 'blocks' => $blocks ) );
	}

	/** @return array<string,mixed> */
	private function report_filters( \WP_REST_Request $req ): array {
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'from' ), (string) $req->get_param( 'to' ) );
		return array(
			'from'               => $from,
			'to'                 => $to,
			'branch_id'          => (int) $req->get_param( 'branch_id' ),
			'professional_id'    => (int) $req->get_param( 'professional_id' ),
			'service_id'         => (int) $req->get_param( 'service_id' ),
			'scope_professional' => Capabilities::professional_scope(),
		);
	}

	public function report( \WP_REST_Request $req ) {
		$res = ( new ReportService( $this->plugin() ) )->run( (string) $req['type'], $this->report_filters( $req ) );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	public function export( \WP_REST_Request $req ) {
		$res = ( new ReportService( $this->plugin() ) )->run( (string) $req['type'], $this->report_filters( $req ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		Audit::record( 'export.report', 'report', 0, null, array( 'type' => (string) $req['type'], 'rows' => count( $res['rows'] ) ) );
		Csv::download(
			sanitize_file_name( 'reporte-' . $req['type'] . '-' . gmdate( 'Ymd-His' ) . '.csv' ),
			array_map( static fn( $c ) => $c['label'], $res['columns'] ),
			$res['rows'],
			'comma' === $req->get_param( 'delimiter' ) ? ',' : ';'
		);
		return $this->ok( array() );
	}
}
