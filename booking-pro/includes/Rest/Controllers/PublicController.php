<?php
/**
 * API pública del formulario de reservas (anónima).
 *
 * Seguridad: validación estricta, honeypot + tiempo mínimo de llenado, límite de tasa por IP,
 * y acceso a reservas existentes solo con el token HMAC de la reserva. Los datos personales
 * nunca se exponen: la vista pública omite correo, teléfono y RUT.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Booking\Policy;
use BookingPro\Booking\Pricing;
use BookingPro\Booking\Statuses;
use BookingPro\Core\Logger;
use BookingPro\Core\RateLimiter;
use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Frontend\Frontend;
use BookingPro\Integrations\Google\Maps;
use BookingPro\Notifications\TemplateRenderer;
use BookingPro\Rest\BaseController;
use BookingPro\Support\Money;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class PublicController extends BaseController {

	public function register_routes(): void {
		$open = '__return_true';
		$ns   = self::NS;
		register_rest_route( $ns, '/public/config', array( array( 'methods' => 'GET', 'callback' => fn() => $this->ok( self::config_data() ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/availability', array( array( 'methods' => 'GET', 'callback' => array( $this, 'availability' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/quote', array( array( 'methods' => 'POST', 'callback' => array( $this, 'quote' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/bookings', array( array( 'methods' => 'POST', 'callback' => array( $this, 'create' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/lookup', array( array( 'methods' => 'POST', 'callback' => array( $this, 'lookup' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/waitlist', array( array( 'methods' => 'POST', 'callback' => array( $this, 'waitlist' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/bookings/(?P<code>[A-Za-z0-9]{6,12})', array( array( 'methods' => 'GET', 'callback' => array( $this, 'show' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/bookings/(?P<code>[A-Za-z0-9]{6,12})/cancel', array( array( 'methods' => 'POST', 'callback' => array( $this, 'cancel' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/bookings/(?P<code>[A-Za-z0-9]{6,12})/reschedule', array( array( 'methods' => 'POST', 'callback' => array( $this, 'reschedule' ), 'permission_callback' => $open ) ) );
		register_rest_route( $ns, '/public/bookings/(?P<code>[A-Za-z0-9]{6,12})/pay', array( array( 'methods' => 'POST', 'callback' => array( $this, 'pay' ), 'permission_callback' => $open ) ) );
	}

	/* ---------------------------------------------------------------------------------------
	 * Catálogo
	 * ------------------------------------------------------------------------------------ */

	/** @return array<string,mixed> */
	public static function config_data(): array {
		$plugin   = \BookingPro\Plugin::instance();
		$branches = array();
		foreach ( $plugin->branches()->active() as $b ) {
			$branches[] = array(
				'id'             => (int) $b['id'],
				'name'           => $b['name'],
				'description'    => (string) $b['description'],
				'address'        => $b['address'],
				'city'           => $b['city'],
				'region'         => $b['region'],
				'phone'          => $b['phone'],
				'lat'            => $b['lat'],
				'lng'            => $b['lng'],
				'timezone'       => $plugin->branches()->timezone_of( $b ),
				'directions_url' => Maps::directions_url( $b ),
				'embed_url'      => Maps::embed_url( $b ),
			);
		}

		$pros     = array();
		$svc_pros = array();
		foreach ( $plugin->professionals()->query( array( 'where' => array( 'status' => 'active' ), 'order_by' => 'sort_order', 'order' => 'ASC', 'per_page' => 0 ) )['items'] as $p ) {
			$links = $plugin->professionals()->service_links( (int) $p['id'] );
			$bids  = $plugin->professionals()->branch_ids( (int) $p['id'] );
			if ( ! $links || ! $bids ) {
				continue;
			}
			$map = array();
			foreach ( $links as $l ) {
				$map[ (string) $l['service_id'] ] = array( 'price' => $l['price_override'], 'duration' => $l['duration_override_min'] );
				$svc_pros[ $l['service_id'] ][]   = (int) $p['id'];
			}
			$pros[] = array(
				'id'         => (int) $p['id'],
				'name'       => $p['name'],
				'title'      => $p['title'],
				'bio'        => (string) $p['bio'],
				'color'      => $p['color'],
				'photo_url'  => $p['photo_id'] ? (string) wp_get_attachment_image_url( (int) $p['photo_id'], 'medium' ) : '',
				'branch_ids' => $bids,
				'links'      => $map,
			);
		}

		$services = array();
		$sbranch  = $plugin->services()->branch_map( array_map( static fn( $s ) => (int) $s['id'], $plugin->services()->query( array( 'per_page' => 0 ) )['items'] ) );
		foreach ( $plugin->services()->query( array( 'where' => array( 'status' => 'active' ), 'order_by' => 'sort_order', 'order' => 'ASC', 'per_page' => 0 ) )['items'] as $s ) {
			if ( empty( $svc_pros[ (int) $s['id'] ] ) || empty( $sbranch[ (int) $s['id'] ] ) ) {
				continue; // Sin profesionales o sin sucursal: no se puede reservar.
			}
			$terms      = Pricing::terms( $s, (float) $s['price'] );
			$services[] = array(
				'id'           => (int) $s['id'],
				'name'         => $s['name'],
				'description'  => (string) $s['description'],
				'category_id'  => (int) $s['category_id'],
				'duration'     => (int) $s['duration_min'],
				'price'        => (float) $s['price'],
				'currency'     => $s['currency'],
				'capacity'     => (int) $s['capacity'],
				'is_online'    => (bool) $s['is_online'],
				'color'        => $s['color'],
				'image_url'    => $s['image_id'] ? (string) wp_get_attachment_image_url( (int) $s['image_id'], 'medium' ) : '',
				'branch_ids'   => $sbranch[ (int) $s['id'] ],
				'payment_mode' => $terms['mode'],
				'deposit'      => $terms['deposit'],
			);
		}
		$used_cats  = array_unique( array_map( static fn( $s ) => $s['category_id'], $services ) );
		$categories = array();
		foreach ( $plugin->repo( 'categories' )->query( array( 'order_by' => 'sort_order', 'order' => 'ASC', 'per_page' => 0 ) )['items'] as $c ) {
			if ( in_array( (int) $c['id'], $used_cats, true ) ) {
				$categories[] = array( 'id' => (int) $c['id'], 'name' => $c['name'] );
			}
		}

		$gw = $plugin->payment_service()->gateway();
		return array(
			'branches'     => $branches,
			'categories'   => $categories,
			'services'     => $services,
			'professionals' => $pros,
			'settings'     => Settings::for_public(),
			'payments'     => array(
				'available' => (bool) ( $gw && $gw->is_configured() ),
				'gateway'   => $gw ? $gw->label() : '',
				'test_mode' => 'integration' === Settings::str( 'payments.webpay_env' ),
			),
			'now'          => time(),
		);
	}

	/* ---------------------------------------------------------------------------------------
	 * Disponibilidad y cotización
	 * ------------------------------------------------------------------------------------ */

	public function availability( \WP_REST_Request $req ) {
		if ( ! RateLimiter::allow( 'availability', 240, MINUTE_IN_SECONDS ) ) {
			return $this->too_many();
		}
		$res = $this->plugin()->availability()->days(
			array(
				'service_id'      => (int) $req->get_param( 'service_id' ),
				'branch_id'       => (int) $req->get_param( 'branch_id' ),
				'professional_id' => (int) $req->get_param( 'professional_id' ),
				'from'            => (string) $req->get_param( 'from' ),
				'to'              => (string) $req->get_param( 'to' ),
				'participants'    => max( 1, (int) $req->get_param( 'participants' ) ),
				'exclude_booking_id' => $this->exclude_for( $req ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$days = array();
		foreach ( $res['days'] as $date => $slots ) {
			$days[ $date ] = array_map(
				static fn( $s ) => array( 'ts' => $s['ts'], 'time' => $s['time'], 'spots' => $s['spots'], 'professional_ids' => $s['professional_ids'] ),
				$slots
			);
		}
		$res = $this->ok( array( 'timezone' => $res['timezone'], 'days' => (object) $days, 'service' => $res['service'] ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/** Al reprogramar, el horario actual de la reserva no cuenta como ocupado. */
	private function exclude_for( \WP_REST_Request $req ): int {
		$code = sanitize_text_field( (string) $req->get_param( 'booking' ) );
		$key  = sanitize_text_field( (string) $req->get_param( 'k' ) );
		if ( '' === $code || '' === $key ) {
			return 0;
		}
		$b = $this->plugin()->bookings()->find_by_code( $code );
		return ( $b && Tokens::booking_ok( $b, $key ) ) ? (int) $b['id'] : 0;
	}

	/** Cotiza precio, cupón y condiciones de pago (todo calculado en servidor). */
	public function quote( \WP_REST_Request $req ) {
		if ( ! RateLimiter::allow( 'quote', 60, MINUTE_IN_SECONDS ) ) {
			return $this->too_many();
		}
		$b   = $this->body( $req );
		$ctx = $this->plugin()->availability()->context( (int) ( $b['service_id'] ?? 0 ), (int) ( $b['branch_id'] ?? 0 ) );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$service      = $ctx['service'];
		$participants = max( 1, min( (int) $service['capacity'], (int) ( $b['participants'] ?? 1 ) ) );
		$override     = null;
		$pro_id       = (int) ( $b['professional_id'] ?? 0 );
		foreach ( $this->plugin()->professionals()->candidates( (int) $service['id'], (int) $b['branch_id'] ) as $c ) {
			if ( (int) $c['id'] === $pro_id ) {
				$override = $c['price_override'];
			}
		}
		$currency = (string) ( $service['currency'] ?: Settings::str( 'general.currency' ) );
		$subtotal = Money::round( Pricing::unit_price( $service, $override ) * $participants, $currency );
		$discount = 0.0;
		$coupon   = null;
		$message  = '';
		$code     = trim( (string) ( $b['coupon_code'] ?? '' ) );
		if ( '' !== $code ) {
			$res = $this->plugin()->coupon_service()->validate( $code, $service, $subtotal, sanitize_email( (string) ( $b['email'] ?? '' ) ) );
			if ( is_wp_error( $res ) ) {
				$message = $res->get_error_message();
			} else {
				$discount = $res['discount'];
				$coupon   = array( 'code' => $res['coupon']['code'], 'type' => $res['coupon']['type'], 'value' => (float) $res['coupon']['value'] );
			}
		}
		$total = max( 0.0, Money::round( $subtotal - $discount, $currency ) );
		$terms = Pricing::terms( $service, $total );
		return $this->ok(
			array(
				'subtotal'       => $subtotal,
				'discount'       => $discount,
				'total'          => $total,
				'currency'       => $currency,
				'coupon'         => $coupon,
				'coupon_message' => $message,
				'terms'          => $terms,
				'payment_ready'  => $this->plugin()->payment_service()->gateway_ready(),
			)
		);
	}

	/* ---------------------------------------------------------------------------------------
	 * Crear reserva
	 * ------------------------------------------------------------------------------------ */

	public function create( \WP_REST_Request $req ) {
		if ( ! RateLimiter::allow( 'create_booking', 8, 10 * MINUTE_IN_SECONDS ) ) {
			return $this->too_many();
		}
		$b = $this->body( $req );

		// Anti-bot: campo trampa y tiempo mínimo de llenado (el widget envía la hora de apertura).
		if ( ! empty( $b['website'] ) ) {
			Logger::info( 'public', 'Honeypot activado' );
			return new \WP_Error( 'bkp_spam', __( 'No pudimos procesar tu solicitud.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		$opened = (int) ( $b['opened_at'] ?? 0 );
		if ( $opened > 0 && time() - $opened < 3 ) {
			return new \WP_Error( 'bkp_spam', __( 'Por favor revisa tus datos e inténtalo nuevamente.', 'booking-pro' ), array( 'status' => 400 ) );
		}

		$input = array(
			'service_id'      => (int) ( $b['service_id'] ?? 0 ),
			'branch_id'       => (int) ( $b['branch_id'] ?? 0 ),
			'professional_id' => (int) ( $b['professional_id'] ?? 0 ),
			'start_ts'        => (int) ( $b['start_ts'] ?? 0 ),
			'participants'    => max( 1, (int) ( $b['participants'] ?? 1 ) ),
			'customer'        => (array) ( $b['customer'] ?? array() ),
			'consent'         => ! empty( $b['consent'] ),
			'notes'           => Settings::bool( 'form.show_notes' ) ? (string) ( $b['notes'] ?? '' ) : '',
			'coupon_code'     => (string) ( $b['coupon_code'] ?? '' ),
			'pay_option'      => sanitize_key( (string) ( $b['pay_option'] ?? '' ) ),
			'attribution'     => (array) ( $b['attribution'] ?? array() ),
			'ga_client_id'    => (string) ( $b['ga_client_id'] ?? '' ),
			'source'          => 'web',
		);
		$res = $this->plugin()->booking_service()->create( $input );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$booking = $res['booking'];
		$checkout = null;

		if ( $res['amount_due'] > 0 ) {
			$pay = $this->plugin()->payment_service()->start_checkout( $booking, (float) $res['amount_due'] );
			if ( is_wp_error( $pay ) ) {
				// No dejar el cupo retenido si no se pudo iniciar el pago.
				$this->plugin()->booking_service()->cancel( (int) $booking['id'], 'system', 'Error al iniciar el pago' );
				return $pay;
			}
			$checkout = $pay;
		}

		return $this->ok(
			array(
				'booking'          => $this->view( $this->plugin()->booking_service()->get( (int) $booking['id'] ) ),
				'access_key'       => Tokens::booking( $booking ),
				'confirmation_url' => Frontend::confirmation_url( $booking ),
				'checkout'         => $checkout ? array( 'redirect' => $checkout['redirect'] ) : null,
				'amount_due'       => $res['amount_due'],
			),
			201
		);
	}

	/* ---------------------------------------------------------------------------------------
	 * Gestión de una reserva existente
	 * ------------------------------------------------------------------------------------ */

	/** @return array<string,mixed>|\WP_Error Reserva autorizada por token. */
	private function authorize( \WP_REST_Request $req ) {
		$key  = sanitize_text_field( (string) ( $req->get_param( 'k' ) ?? ( $this->body( $req )['k'] ?? '' ) ) );
		$code = sanitize_text_field( (string) $req['code'] );
		if ( ! RateLimiter::allow( 'booking_access', 60, MINUTE_IN_SECONDS ) ) {
			return $this->too_many();
		}
		$b = $this->plugin()->bookings()->find_by_code( $code );
		if ( ! $b || ! Tokens::booking_ok( $b, $key ) ) {
			return new \WP_Error( 'bkp_not_found', __( 'No encontramos la reserva o el enlace no es válido.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		return $this->plugin()->bookings()->with_ts( $b );
	}

	public function show( \WP_REST_Request $req ) {
		$b = $this->authorize( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$res = $this->ok( $this->view( $b ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public function cancel( \WP_REST_Request $req ) {
		$b = $this->authorize( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$res = $this->plugin()->booking_service()->cancel( (int) $b['id'], 'customer', (string) ( $this->body( $req )['reason'] ?? '' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->ok( array( 'booking' => $this->view( $res['booking'] ), 'refund' => $res['refund'] ) );
	}

	public function reschedule( \WP_REST_Request $req ) {
		$b = $this->authorize( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$res = $this->plugin()->booking_service()->reschedule( (int) $b['id'], (int) ( $this->body( $req )['start_ts'] ?? 0 ), 'customer' );
		return is_wp_error( $res ) ? $res : $this->ok( $this->view( $res ) );
	}

	/** Reintenta el pago de una reserva con cupo aún retenido. */
	public function pay( \WP_REST_Request $req ) {
		$b = $this->authorize( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$res = $this->plugin()->payment_service()->retry( (int) $b['id'] );
		return is_wp_error( $res ) ? $res : $this->ok( array( 'checkout' => array( 'redirect' => $res['redirect'] ) ) );
	}

	/** Recupera el acceso a una reserva con correo + código (sin revelar si el correo existe). */
	public function lookup( \WP_REST_Request $req ) {
		if ( ! RateLimiter::allow( 'lookup', 8, 10 * MINUTE_IN_SECONDS ) ) {
			return $this->too_many();
		}
		$body  = $this->body( $req );
		$email = strtolower( sanitize_email( (string) ( $body['email'] ?? '' ) ) );
		$code  = sanitize_text_field( (string) ( $body['code'] ?? '' ) );
		$fail  = new \WP_Error( 'bkp_not_found', __( 'No encontramos una reserva con esos datos.', 'booking-pro' ), array( 'status' => 404 ) );
		if ( ! is_email( $email ) || '' === $code ) {
			return $fail;
		}
		$b = $this->plugin()->bookings()->find_by_code( $code );
		$c = $b ? $this->plugin()->customers()->find( (int) $b['customer_id'] ) : null;
		if ( ! $b || ! $c || strtolower( (string) $c['email'] ) !== $email ) {
			return $fail;
		}
		return $this->ok( array( 'code' => $b['code'], 'k' => Tokens::booking( $b ) ) );
	}

	public function waitlist( \WP_REST_Request $req ) {
		if ( ! RateLimiter::allow( 'waitlist', 5, 10 * MINUTE_IN_SECONDS ) ) {
			return $this->too_many();
		}
		$b = $this->body( $req );
		if ( ! empty( $b['website'] ) ) {
			return $this->ok( array( 'joined' => true ) );
		}
		$ctx = $this->plugin()->availability()->context( (int) ( $b['service_id'] ?? 0 ), (int) ( $b['branch_id'] ?? 0 ) );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$email = strtolower( sanitize_email( (string) ( $b['email'] ?? '' ) ) );
		$date  = (string) ( $b['date'] ?? '' );
		$name  = sanitize_text_field( (string) ( $b['name'] ?? '' ) );
		if ( ! is_email( $email ) || ! Tz::is_date( $date ) || '' === $name || empty( $b['consent'] ) ) {
			return $this->invalid( array( 'email' => __( 'Completa tu nombre, un correo válido, la fecha y acepta el tratamiento de datos.', 'booking-pro' ) ) );
		}
		$repo = $this->plugin()->repo( 'waitlist' );
		foreach ( $repo->waiting_for( (int) $b['service_id'], (int) $b['branch_id'], $date ) as $w ) {
			if ( strtolower( $w['email'] ) === $email ) {
				return $this->ok( array( 'joined' => true ) ); // Ya estaba anotado/a.
			}
		}
		$repo->insert(
			array(
				'service_id'      => (int) $b['service_id'],
				'professional_id' => (int) ( $b['professional_id'] ?? 0 ),
				'branch_id'       => (int) $b['branch_id'],
				'desired_date'    => $date,
				'name'            => $name,
				'email'           => $email,
				'phone'           => \BookingPro\Customers\CustomerService::normalize_phone( sanitize_text_field( (string) ( $b['phone'] ?? '' ) ) ),
				'status'          => 'waiting',
			)
		);
		return $this->ok( array( 'joined' => true ), 201 );
	}

	/* ---------------------------------------------------------------------------------------
	 * Vista pública de una reserva (sin datos personales)
	 * ------------------------------------------------------------------------------------ */

	/** @param array<string,mixed> $b @return array<string,mixed> */
	private function view( array $b ): array {
		$plugin  = $this->plugin();
		$service = $plugin->services()->find( (int) $b['service_id'] ) ?? array();
		$pro     = $plugin->professionals()->find( (int) $b['professional_id'] ) ?? array();
		$branch  = $plugin->branches()->find( (int) $b['branch_id'] ) ?? array();
		$cust    = $plugin->customers()->find( (int) $b['customer_id'] ) ?? array();
		$cancel  = Policy::cancel( $b, 'customer' );
		$resch   = Policy::reschedule( $b, 'customer' );

		$receipt = '';
		foreach ( array_reverse( $plugin->payments_repo()->for_booking( (int) $b['id'] ) ) as $p ) {
			if ( 'charge' === $p['kind'] && 'paid' === $p['status'] ) {
				$receipt = $plugin->payment_service()->receipt_url( $p );
				break;
			}
		}
		$confirmed = in_array( $b['status'], array( Statuses::CONFIRMED, Statuses::COMPLETED ), true );

		return array(
			'code'                 => $b['code'],
			'status'               => $b['status'],
			'start_ts'             => (int) $b['start_ts'],
			'end_ts'               => (int) $b['end_ts'],
			'timezone'             => $b['timezone'],
			'participants'         => (int) $b['participants'],
			'service'              => array(
				'id'        => (int) $b['service_id'],
				'name'      => $service['name'] ?? '',
				'duration'  => (int) ( $service['duration_min'] ?? 0 ),
				'is_online' => (bool) ( $service['is_online'] ?? false ),
			),
			'professional'         => array(
				'id'        => (int) $b['professional_id'],
				'name'      => $pro['name'] ?? '',
				'title'     => $pro['title'] ?? '',
				'photo_url' => ! empty( $pro['photo_id'] ) ? (string) wp_get_attachment_image_url( (int) $pro['photo_id'], 'thumbnail' ) : '',
			),
			'branch'               => array(
				'id'             => (int) $b['branch_id'],
				'name'           => $branch['name'] ?? '',
				'address'        => $branch['address'] ?? '',
				'city'           => $branch['city'] ?? '',
				'phone'          => $branch['phone'] ?? '',
				'directions_url' => $branch ? Maps::directions_url( $branch ) : '',
				'embed_url'      => $branch ? Maps::embed_url( $branch ) : '',
			),
			'customer_first_name'  => $cust['first_name'] ?? '',
			'total'                => (float) $b['total'],
			'discount'             => (float) $b['discount'],
			'paid'                 => (float) $b['paid'],
			'refunded'             => (float) $b['refunded'],
			'deposit_due'          => (float) $b['deposit_due'],
			'currency'             => $b['currency'],
			'payment_status'       => $b['payment_status'],
			'coupon_code'          => $b['coupon_code'],
			'meeting_url'          => $confirmed ? $b['meeting_url'] : '',
			'hold_expires_ts'      => Statuses::PENDING_PAYMENT === $b['status'] ? Tz::from_mysql( $b['hold_expires_at'] ) : 0,
			'can_cancel'           => $cancel['allowed'],
			'cancel_message'       => $cancel['reason'],
			'can_reschedule'       => $resch['allowed'],
			'reschedule_message'   => $resch['reason'],
			'can_pay'              => Statuses::PENDING_PAYMENT === $b['status'] && (float) $b['deposit_due'] > 0,
			'manage_url'           => TemplateRenderer::manage_url( $b ),
			'ics_url'              => TemplateRenderer::ics_url( $b ),
			'receipt_url'          => $receipt,
			'policy_text'          => Settings::str( 'policy.text' ),
			'success_message'      => Settings::str( 'form.success_message' ),
			'access_key'           => Tokens::booking( $b ),
		);
	}

	private function too_many(): \WP_Error {
		return new \WP_Error( 'bkp_rate_limited', __( 'Demasiadas solicitudes. Espera unos minutos e inténtalo de nuevo.', 'booking-pro' ), array( 'status' => 429 ) );
	}
}
