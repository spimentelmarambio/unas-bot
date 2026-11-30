<?php
/**
 * Reservas (administración): listado, alta manual/recurrente, edición, estados, pagos manuales.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Booking\Statuses;
use BookingPro\Core\Audit;
use BookingPro\Core\Capabilities;
use BookingPro\Rest\BaseController;
use BookingPro\Support\Csv;
use BookingPro\Support\Dates;
use BookingPro\Support\Rut;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class BookingsController extends BaseController {

	public function register_routes(): void {
		$cap = 'bkp_manage_bookings';
		$any = array( 'bkp_manage_bookings', 'bkp_view_all_bookings' );

		register_rest_route( self::NS, '/bookings', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'index' ), 'permission_callback' => $this->can( $any ) ),
			array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/bookings/export', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'export' ), 'permission_callback' => $this->can( 'bkp_export_data' ) ),
		) );
		register_rest_route( self::NS, '/bookings/(?P<id>\d+)', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'show' ), 'permission_callback' => $this->can( $any ) ),
			array( 'methods' => 'PUT,PATCH', 'callback' => array( $this, 'update' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/bookings/(?P<id>\d+)/status', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'status' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/bookings/(?P<id>\d+)/reschedule', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'reschedule' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/bookings/(?P<id>\d+)/cancel', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'cancel' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/bookings/(?P<id>\d+)/payments', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'manual_payment' ), 'permission_callback' => $this->can( array( 'bkp_manage_bookings', 'bkp_view_payments' ) ) ),
		) );
		register_rest_route( self::NS, '/bookings/(?P<id>\d+)/resolve', array(
			array( 'methods' => 'POST', 'callback' => array( $this, 'resolve_review' ), 'permission_callback' => $this->can( $cap ) ),
		) );
		register_rest_route( self::NS, '/availability', array(
			array( 'methods' => 'GET', 'callback' => array( $this, 'availability' ), 'permission_callback' => $this->can( $cap ) ),
		) );
	}

	/** El personal sin permiso global solo accede a las reservas de su propia ficha. */
	private function can_access( array $booking ): bool {
		$scope = Capabilities::professional_scope();
		return null === $scope || (int) $booking['professional_id'] === $scope;
	}

	/** @return array<string,mixed> */
	private function filters( \WP_REST_Request $req ): array {
		[ $from, $to ] = $this->range_utc( (string) $req->get_param( 'from' ), (string) $req->get_param( 'to' ) );
		$status        = array_filter( array_map( 'sanitize_key', explode( ',', (string) $req->get_param( 'status' ) ) ) );
		$f             = array(
			'from'               => $from,
			'to'                 => $to,
			'status'             => $status,
			'branch_id'          => (int) $req->get_param( 'branch_id' ),
			'professional_id'    => (int) $req->get_param( 'professional_id' ),
			'service_id'         => (int) $req->get_param( 'service_id' ),
			'customer_id'        => (int) $req->get_param( 'customer_id' ),
			'payment_status'     => sanitize_key( (string) $req->get_param( 'payment_status' ) ),
			'source'             => sanitize_key( (string) $req->get_param( 'source' ) ),
			'search'             => sanitize_text_field( (string) $req->get_param( 'search' ) ),
			'needs_review'       => (bool) $req->get_param( 'needs_review' ),
			'order_by'           => sanitize_key( (string) $req->get_param( 'order_by' ) ),
			'order'              => sanitize_key( (string) $req->get_param( 'order' ) ),
			'scope_professional' => Capabilities::professional_scope(),
		);
		return $f;
	}

	/** @param array<string,mixed> $b */
	private function present( array $b ): array {
		$tz                 = (string) $b['timezone'];
		$b['start_local']   = Tz::format( (int) $b['start_ts'], $tz, 'Y-m-d\TH:i' );
		$b['end_local']     = Tz::format( (int) $b['end_ts'], $tz, 'Y-m-d\TH:i' );
		$b['date_label']    = Dates::long( (int) $b['start_ts'], $tz );
		$b['customer_rut_formatted'] = isset( $b['customer_rut'] ) && $b['customer_rut'] ? Rut::format( (string) $b['customer_rut'] ) : '';
		return $b;
	}

	public function index( \WP_REST_Request $req ) {
		$pg  = $this->pagination( $req );
		$res = $this->plugin()->bookings()->list_detailed( array_merge( $this->filters( $req ), $pg ) );
		return $this->paged( $this->ok( array_map( array( $this, 'present' ), $res['items'] ) ), $res['total'], $pg['per_page'] );
	}

	public function show( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$list = $this->plugin()->bookings()->list_detailed( array( 'customer_id' => 0, 'per_page' => 1, 'search' => $b['code'] ) );
		$row  = $list['items'] ? $list['items'][0] : $this->plugin()->bookings()->with_ts( $b );
		$row  = $this->present( $row );

		$payments = array();
		foreach ( $this->plugin()->payments_repo()->for_booking( (int) $b['id'] ) as $p ) {
			unset( $p['raw'], $p['token'] );
			$p['receipt_url']       = ( 'charge' === $p['kind'] && 'paid' === $p['status'] ) ? $this->plugin()->payment_service()->receipt_url( $p ) : '';
			$p['refundable_amount'] = $this->plugin()->payment_service()->refundable_amount( $p );
			$payments[]             = $p;
		}
		$notifications = $this->plugin()->repo( 'notifications' )->query( array( 'where' => array( 'booking_id' => (int) $b['id'] ), 'order_by' => 'id', 'order' => 'DESC', 'per_page' => 30 ) )['items'];
		foreach ( $notifications as &$n ) {
			unset( $n['body'], $n['rcpt_hash'] );
		}
		unset( $n );

		$policy_cancel = \BookingPro\Booking\Policy::cancel( $row, 'admin' );
		return $this->ok(
			array(
				'booking'       => $row,
				'customer'      => $this->plugin()->customers()->find( (int) $b['customer_id'] ),
				'payments'      => $payments,
				'notifications' => $notifications,
				'meet_possible' => (bool) ( $this->plugin()->services()->find( (int) $b['service_id'] )['is_online'] ?? false ),
				'can_cancel'    => $policy_cancel['allowed'],
				'transitions'   => Statuses::transitions()[ $b['status'] ] ?? array(),
			)
		);
	}

	/** Fecha/hora local del cuerpo → timestamp UTC, según la zona de la sucursal. */
	private function start_ts( array $body, int $branch_id ): int {
		if ( ! empty( $body['start_ts'] ) ) {
			return (int) $body['start_ts'];
		}
		$branch = $this->plugin()->branches()->find( $branch_id );
		$tz     = $branch ? $this->plugin()->branches()->timezone_of( $branch ) : wp_timezone_string();
		$raw    = str_replace( 'T', ' ', (string) ( $body['start'] ?? '' ) );
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})/', $raw, $m ) && Tz::is_date( $m[1] ) ) {
			return Tz::local_to_ts( $m[1], $m[2], $tz );
		}
		return 0;
	}

	public function create( \WP_REST_Request $req ) {
		$body      = $this->body( $req );
		$branch_id = (int) ( $body['branch_id'] ?? 0 );
		$start     = $this->start_ts( $body, $branch_id );
		if ( ! $start ) {
			return $this->invalid( array( 'start' => __( 'Elige fecha y hora.', 'booking-pro' ) ) );
		}
		$base = array(
			'service_id'      => (int) ( $body['service_id'] ?? 0 ),
			'branch_id'       => $branch_id,
			'professional_id' => (int) ( $body['professional_id'] ?? 0 ),
			'participants'    => max( 1, (int) ( $body['participants'] ?? 1 ) ),
			'customer_id'     => (int) ( $body['customer_id'] ?? 0 ),
			'customer'        => (array) ( $body['customer'] ?? array() ),
			'notes'           => (string) ( $body['notes'] ?? '' ),
			'internal_notes'  => (string) ( $body['internal_notes'] ?? '' ),
			'coupon_code'     => (string) ( $body['coupon_code'] ?? '' ),
			'status'          => in_array( ( $body['status'] ?? '' ), array( 'pending', 'confirmed' ), true ) ? $body['status'] : 'confirmed',
			'ignore_schedule' => ! empty( $body['ignore_schedule'] ),
			'source'          => 'admin',
		);

		// Reserva recurrente semanal (mismo horario local, cada N semanas).
		$repeat = (int) ( $body['repeat_count'] ?? 0 );
		if ( $repeat > 1 ) {
			return $this->create_series( $base, $start, min( 52, $repeat ), max( 1, min( 8, (int) ( $body['repeat_every_weeks'] ?? 1 ) ) ) );
		}
		$res = $this->plugin()->booking_service()->create( array_merge( $base, array( 'start_ts' => $start ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->ok( array( 'booking' => $this->present( $res['booking'] ) ), 201 );
	}

	/**
	 * @param array<string,mixed> $base
	 */
	private function create_series( array $base, int $first_ts, int $count, int $every_weeks ) {
		$branch = $this->plugin()->branches()->find( (int) $base['branch_id'] );
		$tz     = $branch ? $this->plugin()->branches()->timezone_of( $branch ) : wp_timezone_string();
		$date   = Tz::format( $first_ts, $tz, 'Y-m-d' );
		$time   = Tz::format( $first_ts, $tz, 'H:i' );
		$series = strtoupper( substr( bin2hex( random_bytes( 5 ) ), 0, 10 ) );
		$made   = array();
		$skipped = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$d  = ( new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) ) )->modify( '+' . ( $i * $every_weeks * 7 ) . ' days' )->format( 'Y-m-d' );
			$ts = Tz::local_to_ts( $d, $time, $tz );
			$r  = $this->plugin()->booking_service()->create( array_merge( $base, array( 'start_ts' => $ts ) ) );
			if ( is_wp_error( $r ) ) {
				$skipped[] = array( 'date' => $d, 'reason' => $r->get_error_message() );
				continue;
			}
			$this->plugin()->bookings()->update( (int) $r['booking']['id'], array( 'series_id' => $series ) );
			$made[] = $this->present( $this->plugin()->booking_service()->get( (int) $r['booking']['id'] ) );
		}
		if ( ! $made ) {
			return new \WP_Error( 'bkp_series', __( 'No se pudo crear ninguna reserva de la serie.', 'booking-pro' ) . ' ' . ( $skipped[0]['reason'] ?? '' ), array( 'status' => 409, 'skipped' => $skipped ) );
		}
		return $this->ok( array( 'booking' => $made[0], 'created' => $made, 'skipped' => $skipped, 'series_id' => $series ), 201 );
	}

	public function update( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$res = $this->plugin()->booking_service()->update_details( (int) $b['id'], $this->body( $req ) );
		return is_wp_error( $res ) ? $res : $this->ok( $this->present( $res ) );
	}

	public function status( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$body = $this->body( $req );
		$new  = sanitize_key( (string) ( $body['status'] ?? '' ) );
		if ( Statuses::CANCELLED === $new ) {
			return $this->cancel( $req );
		}
		$res = $this->plugin()->booking_service()->set_status( (int) $b['id'], $new, 'admin' );
		return is_wp_error( $res ) ? $res : $this->ok( $this->present( $res ) );
	}

	public function cancel( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$body = $this->body( $req );
		$res  = $this->plugin()->booking_service()->cancel( (int) $b['id'], 'admin', (string) ( $body['reason'] ?? '' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$refund_error = '';
		if ( ! empty( $body['refund'] ) ) {
			$r = $this->plugin()->payment_service()->refund_booking( (int) $b['id'], __( 'Cancelación de la reserva', 'booking-pro' ), 'admin' );
			if ( is_wp_error( $r ) ) {
				$refund_error = $r->get_error_message();
			}
		}
		$fresh = $this->plugin()->booking_service()->get( (int) $b['id'] );
		return $this->ok( array_merge( $this->present( $fresh ), array( 'refund_error' => $refund_error ) ) );
	}

	public function reschedule( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$body  = $this->body( $req );
		$start = $this->start_ts( $body, (int) $b['branch_id'] );
		if ( ! $start ) {
			return $this->invalid( array( 'start' => __( 'Elige fecha y hora.', 'booking-pro' ) ) );
		}
		$res = $this->plugin()->booking_service()->reschedule(
			(int) $b['id'],
			$start,
			'admin',
			array(
				'professional_id' => (int) ( $body['professional_id'] ?? 0 ),
				'ignore_schedule' => ! empty( $body['ignore_schedule'] ),
			)
		);
		return is_wp_error( $res ) ? $res : $this->ok( $this->present( $res ) );
	}

	public function manual_payment( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$body = $this->body( $req );
		$res  = $this->plugin()->payment_service()->record_manual( (int) $b['id'], (float) ( $body['amount'] ?? 0 ), sanitize_key( (string) ( $body['method'] ?? 'other' ) ), (string) ( $body['note'] ?? '' ) );
		return is_wp_error( $res ) ? $res : $this->ok( $res, 201 );
	}

	/** Marca como revisada una reserva señalada (needs_review). */
	public function resolve_review( \WP_REST_Request $req ) {
		$b = $this->plugin()->bookings()->find( (int) $req['id'] );
		if ( ! $b || ! $this->can_access( $b ) ) {
			return $this->not_found();
		}
		$this->plugin()->bookings()->update( (int) $b['id'], array( 'needs_review' => 0 ) );
		Audit::record( 'booking.review_resolved', 'booking', (int) $b['id'] );
		return $this->ok( array( 'resolved' => true ) );
	}

	/** Disponibilidad para el formulario de reserva manual (ignora anticipación mínima). */
	public function availability( \WP_REST_Request $req ) {
		$res = $this->plugin()->availability()->days(
			array(
				'service_id'      => (int) $req->get_param( 'service_id' ),
				'branch_id'       => (int) $req->get_param( 'branch_id' ),
				'professional_id' => (int) $req->get_param( 'professional_id' ),
				'from'            => (string) $req->get_param( 'from' ),
				'to'              => (string) $req->get_param( 'to' ),
				'participants'    => max( 1, (int) $req->get_param( 'participants' ) ),
				'exclude_booking_id' => (int) $req->get_param( 'exclude_booking_id' ),
				'ignore_notice'   => true,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		foreach ( $res['days'] as &$slots ) {
			foreach ( $slots as &$s ) {
				unset( $s['options'] );
			}
		}
		unset( $slots, $s );
		return $this->ok( $res );
	}

	public function export( \WP_REST_Request $req ) {
		$f = $this->filters( $req );
		$f['per_page'] = 20000;
		$res = $this->plugin()->bookings()->list_detailed( $f );
		$rows = array();
		foreach ( $res['items'] as $b ) {
			$tz     = (string) $b['timezone'];
			$rows[] = array(
				$b['code'],
				$b['status'],
				Tz::format( $b['start_ts'], $tz, 'Y-m-d' ),
				Tz::format( $b['start_ts'], $tz, 'H:i' ),
				$b['service_name'],
				$b['professional_name'],
				$b['branch_name'],
				$b['customer_name'],
				$b['customer_rut'],
				$b['customer_email'],
				$b['customer_phone'],
				$b['participants'],
				$b['total'],
				$b['discount'],
				$b['paid'],
				$b['payment_status'],
				$b['coupon_code'],
				$b['source'],
				$b['created_at'],
			);
		}
		Audit::record( 'export.bookings', 'booking', 0, null, array( 'rows' => count( $rows ) ) );
		Csv::download(
			'reservas-' . gmdate( 'Ymd-His' ) . '.csv',
			array( 'Código', 'Estado', 'Fecha', 'Hora', 'Servicio', 'Profesional', 'Sucursal', 'Cliente', 'RUT', 'Correo', 'Teléfono', 'Personas', 'Total', 'Descuento', 'Pagado', 'Estado de pago', 'Cupón', 'Origen', 'Creada (UTC)' ),
			$rows,
			'comma' === $req->get_param( 'delimiter' ) ? ',' : ';'
		);
		return $this->ok( array() );
	}
}
