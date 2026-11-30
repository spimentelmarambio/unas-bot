<?php
/**
 * Servicio de reservas: crear, reprogramar, cancelar y cambiar estado.
 *
 * Garantía anti-doble-reserva: toda escritura que ocupa agenda ocurre dentro de una
 * transacción InnoDB que bloquea (SELECT … FOR UPDATE) la fila del profesional,
 * revalida el choque con los datos reales y recién entonces escribe.
 *
 * Eventos (do_action):
 *   bkp_booking_created($booking)               · nueva reserva (cualquier estado)
 *   bkp_booking_confirmed($booking, $reason)    · pasó a confirmada (creación, pago, admin)
 *   bkp_booking_rescheduled($new, $old, $actor)
 *   bkp_booking_cancelled($booking, $actor, $reason, $refund, $previous_status)  · $refund: full|manual|none
 *   bkp_booking_expired($booking)
 *   bkp_booking_status_changed($booking, $old, $new, $actor)
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Core\Audit;
use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Database\Schema;
use BookingPro\Plugin;
use BookingPro\Support\Money;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class BookingService {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/** @return array<string,mixed>|null */
	public function get( int $id ): ?array {
		$b = $this->plugin->bookings()->find( $id );
		return $b ? $this->plugin->bookings()->with_ts( $b ) : null;
	}

	/**
	 * Crea una reserva.
	 *
	 * @param array<string,mixed> $in {
	 *   service_id, branch_id, start_ts, professional_id (0 = asignación automática), participants,
	 *   customer{first_name,last_name,email,phone,rut,marketing_consent}, customer_id, consent (bool),
	 *   notes, internal_notes, coupon_code, pay_option (deposit|full|later), source (web|admin|api),
	 *   status (admin: confirmed|pending), ignore_schedule (admin), attribution, ga_client_id
	 * }
	 * @return array{booking:array<string,mixed>,amount_due:float,payment_option:string,terms:array<string,mixed>}|\WP_Error
	 */
	public function create( array $in ) {
		global $wpdb;
		$source   = in_array( $in['source'] ?? 'web', array( 'web', 'admin', 'api' ), true ) ? (string) ( $in['source'] ?? 'web' ) : 'web';
		$is_admin = 'admin' === $source;

		$service_id   = (int) ( $in['service_id'] ?? 0 );
		$branch_id    = (int) ( $in['branch_id'] ?? 0 );
		$start_ts     = (int) ( $in['start_ts'] ?? 0 );
		$participants = max( 1, (int) ( $in['participants'] ?? 1 ) );
		$pro_req      = (int) ( $in['professional_id'] ?? 0 );
		if ( $start_ts <= 0 ) {
			return new \WP_Error( 'bkp_invalid', __( 'Elige un horario.', 'booking-pro' ), array( 'status' => 400 ) );
		}

		$ctx = $this->plugin->availability()->context( $service_id, $branch_id );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$service  = $ctx['service'];
		$branch   = $ctx['branch'];
		$tz       = $ctx['tz'];
		$capacity = max( 1, (int) $service['capacity'] );
		if ( $participants > $capacity ) {
			return new \WP_Error( 'bkp_participants', __( 'La cantidad de personas excede el cupo del servicio.', 'booking-pro' ), array( 'status' => 400 ) );
		}

		// Cliente: validar antes de tocar disponibilidad.
		$customer_id = (int) ( $in['customer_id'] ?? 0 );
		$cust        = array();
		if ( $customer_id ) {
			$existing = $this->plugin->customers()->find( $customer_id );
			$cust     = $existing ? array( 'email' => (string) $existing['email'] ) : array();
		}
		if ( ! $customer_id ) {
			$cust = $this->plugin->customer_service()->clean( (array) ( $in['customer'] ?? array() ), $is_admin ? 'admin' : 'public' );
			if ( is_wp_error( $cust ) ) {
				return $cust;
			}
			if ( ! $is_admin && empty( $in['consent'] ) ) {
				return new \WP_Error( 'bkp_consent', __( 'Debes aceptar el tratamiento de datos personales para continuar.', 'booking-pro' ), array( 'status' => 400 ) );
			}
		}

		// Disponibilidad real.
		$ignore_schedule = $is_admin && ! empty( $in['ignore_schedule'] );
		if ( $ignore_schedule ) {
			$pro = $pro_req ? $this->plugin->professionals()->find( $pro_req ) : null;
			if ( ! $pro ) {
				return new \WP_Error( 'bkp_professional', __( 'Elige un profesional.', 'booking-pro' ), array( 'status' => 400 ) );
			}
			$options = array(
				array(
					'professional_id' => $pro_req,
					'end'             => $start_ts + (int) $service['duration_min'] * 60,
					'spots'           => $capacity,
				),
			);
		} else {
			$options = $this->plugin->availability()->options_at( $service_id, $branch_id, $start_ts, $pro_req, $participants, 0, $is_admin );
			if ( is_wp_error( $options ) ) {
				return $options;
			}
			if ( ! $options ) {
				return new \WP_Error( 'bkp_unavailable', __( 'Lo sentimos, ese horario ya no está disponible. Elige otro, por favor.', 'booking-pro' ), array( 'status' => 409 ) );
			}
		}
		$pro_id = $pro_req > 0 ? $pro_req : $this->plugin->availability()->pick( $options, $service_id, $start_ts, $tz );
		$end_ts = 0;
		foreach ( $options as $o ) {
			if ( (int) $o['professional_id'] === $pro_id ) {
				$end_ts = (int) $o['end'];
			}
		}
		if ( $end_ts <= $start_ts ) {
			return new \WP_Error( 'bkp_unavailable', __( 'Ese profesional no está disponible en el horario elegido.', 'booking-pro' ), array( 'status' => 409 ) );
		}

		// Precio, cupón y condiciones de pago (todo en servidor).
		$override = null;
		foreach ( $this->plugin->professionals()->candidates( $service_id, $branch_id ) as $cand ) {
			if ( (int) $cand['id'] === $pro_id ) {
				$override = $cand['price_override'];
			}
		}
		$currency = (string) ( $service['currency'] ?: Settings::str( 'general.currency' ) );
		$subtotal = Money::round( Pricing::unit_price( $service, $override ) * $participants, $currency );
		$discount = 0.0;
		$coupon   = null;
		$code     = trim( (string) ( $in['coupon_code'] ?? '' ) );
		if ( '' !== $code ) {
			$email = (string) ( $cust['email'] ?? '' );
			$res   = $this->plugin->coupon_service()->validate( $code, $service, $subtotal, $email );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$coupon   = $res['coupon'];
			$discount = $res['discount'];
		}
		$total = max( 0.0, Money::round( $subtotal - $discount, $currency ) );
		$terms = Pricing::terms( $service, $total );

		$amount_due = 0.0;
		$option     = 'later';
		if ( ! $is_admin ) {
			$due = Pricing::amount_due_now( $terms, (string) ( $in['pay_option'] ?? '' ) );
			if ( is_wp_error( $due ) ) {
				return $due;
			}
			$amount_due = (float) $due['amount'];
			$option     = (string) $due['option'];
			if ( $amount_due > 0 && ! $this->plugin->payment_service()->gateway_ready() ) {
				return new \WP_Error( 'bkp_payment_unavailable', __( 'El pago en línea no está disponible en este momento. Intenta más tarde o contáctanos.', 'booking-pro' ), array( 'status' => 503 ) );
			}
		}

		// Estado inicial.
		if ( $amount_due > 0 ) {
			$status = Statuses::PENDING_PAYMENT;
		} elseif ( $is_admin ) {
			$status = ( 'pending' === ( $in['status'] ?? '' ) ) ? Statuses::PENDING : Statuses::CONFIRMED;
		} else {
			$status = Settings::bool( 'general.auto_confirm' ) ? Statuses::CONFIRMED : Statuses::PENDING;
		}

		// Cliente.
		if ( ! $customer_id ) {
			$cust_in                      = (array) ( $in['customer'] ?? array() );
			$cust_in['marketing_consent'] = ! empty( $cust_in['marketing_consent'] );
			$customer_id                  = $this->plugin->customer_service()->upsert( $cust_in, $is_admin ? 'admin' : 'public', ! $is_admin );
			if ( is_wp_error( $customer_id ) ) {
				return $customer_id;
			}
		} elseif ( ! $this->plugin->customers()->find( $customer_id ) ) {
			return new \WP_Error( 'bkp_customer', __( 'El cliente no existe.', 'booking-pro' ), array( 'status' => 404 ) );
		}

		$bb = max( 0, (int) $service['buffer_before_min'] ) * 60;
		$ba = max( 0, (int) $service['buffer_after_min'] ) * 60;
		$row = array(
			'customer_id'       => $customer_id,
			'service_id'        => $service_id,
			'professional_id'   => $pro_id,
			'branch_id'         => $branch_id,
			'start_at'          => Tz::to_mysql( $start_ts ),
			'end_at'            => Tz::to_mysql( $end_ts ),
			'blocked_start_at'  => Tz::to_mysql( $start_ts - $bb ),
			'blocked_end_at'    => Tz::to_mysql( $end_ts + $ba ),
			'timezone'          => $tz,
			'status'            => $status,
			'participants'      => $participants,
			'price'             => $subtotal,
			'discount'          => $discount,
			'total'             => $total,
			'deposit_due'       => $amount_due,
			'paid'              => 0,
			'refunded'          => 0,
			'currency'          => $currency,
			'payment_status'    => $total > 0 ? 'unpaid' : 'not_required',
			'coupon_id'         => $coupon ? (int) $coupon['id'] : 0,
			'coupon_code'       => $coupon ? (string) $coupon['code'] : '',
			'source'            => $source,
			'notes'             => isset( $in['notes'] ) ? sanitize_textarea_field( (string) $in['notes'] ) : null,
			'internal_notes'    => $is_admin && isset( $in['internal_notes'] ) ? sanitize_textarea_field( (string) $in['internal_notes'] ) : null,
			'meeting_url'       => '',
			'attribution'       => $this->clean_attribution( (array) ( $in['attribution'] ?? array() ) ),
			'ga_client_id'      => substr( preg_replace( '/[^0-9A-Za-z._-]/', '', (string) ( $in['ga_client_id'] ?? '' ) ) ?? '', 0, 60 ),
			'hold_expires_at'   => Statuses::PENDING_PAYMENT === $status ? Tz::to_mysql( time() + Settings::int( 'general.hold_minutes' ) * 60 ) : null,
		);

		// --- Sección crítica ---------------------------------------------------------------
		$wpdb->query( 'START TRANSACTION' );
		$guard = $this->guard_slot( $pro_id, $service, $start_ts, $end_ts, $start_ts - $bb, $end_ts + $ba, $participants, $capacity, 0 );
		if ( is_wp_error( $guard ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $guard;
		}
		if ( $coupon && ! $this->plugin->repo( 'coupons' )->take_use( (int) $coupon['id'] ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'bkp_coupon', __( 'El cupón ya alcanzó su límite de usos.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		$booking_id = 0;
		for ( $attempt = 0; $attempt < 5 && ! $booking_id; $attempt++ ) {
			$row['code'] = Tokens::booking_code();
			$booking_id  = $this->plugin->bookings()->insert( $row );
		}
		if ( ! $booking_id ) {
			$wpdb->query( 'ROLLBACK' );
			Logger::error( 'booking', 'No se pudo insertar la reserva', array( 'error' => $this->plugin->bookings()->last_error ) );
			return new \WP_Error( 'bkp_db', __( 'No pudimos guardar la reserva. Inténtalo nuevamente.', 'booking-pro' ), array( 'status' => 500 ) );
		}
		if ( $coupon ) {
			$this->plugin->repo( 'coupons' )->add_redemption( (int) $coupon['id'], $booking_id, $customer_id, $discount );
		}
		$wpdb->query( 'COMMIT' );
		// -----------------------------------------------------------------------------------

		$this->plugin->customers()->refresh_stats( $customer_id );
		$booking = $this->get( $booking_id );

		if ( $is_admin ) {
			Audit::record( 'booking.create', 'booking', $booking_id, null, array( 'code' => $booking['code'], 'start_at' => $booking['start_at'] ) );
		}
		do_action( 'bkp_booking_created', $booking );
		if ( Statuses::CONFIRMED === $status ) {
			do_action( 'bkp_booking_confirmed', $booking, 'created' );
		}

		return array(
			'booking'        => $booking,
			'amount_due'     => $amount_due,
			'payment_option' => $option,
			'terms'          => $terms,
		);
	}

	/**
	 * Debe llamarse DENTRO de una transacción. Bloquea al profesional y revalida choques.
	 *
	 * @param array<string,mixed> $service
	 * @return true|\WP_Error
	 */
	private function guard_slot( int $pro_id, array $service, int $start, int $end, int $blocked_start, int $blocked_end, int $participants, int $capacity, int $exclude_id ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'professionals' ) . ' WHERE id = %d FOR UPDATE', $pro_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$conflicts = $this->plugin->bookings()->conflicts( $pro_id, $start, $end, $blocked_start, $blocked_end, $exclude_id );
		$taken     = 0;
		foreach ( $conflicts as $c ) {
			if ( $capacity > 1 && (int) $c['service_id'] === (int) $service['id'] && $c['start_ts'] === $start ) {
				$taken += max( 1, (int) $c['participants'] );
				continue;
			}
			return new \WP_Error( 'bkp_unavailable', __( 'Lo sentimos, ese horario acaba de ser reservado. Elige otro, por favor.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		if ( $taken + $participants > $capacity ) {
			return new \WP_Error( 'bkp_unavailable', __( 'Ya no quedan cupos para ese horario.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		return true;
	}

	/**
	 * Reprograma una reserva.
	 *
	 * @param array<string,mixed> $opts professional_id (0 = mantener), ignore_schedule (admin)
	 * @return array<string,mixed>|\WP_Error Reserva actualizada.
	 */
	public function reschedule( int $id, int $new_start_ts, string $actor = 'admin', array $opts = array() ) {
		global $wpdb;
		$old = $this->get( $id );
		if ( ! $old ) {
			return new \WP_Error( 'bkp_not_found', __( 'La reserva no existe.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		$policy = Policy::reschedule( $old, $actor );
		if ( ! $policy['allowed'] ) {
			return new \WP_Error( 'bkp_policy', $policy['reason'], array( 'status' => 403 ) );
		}
		$ctx = $this->plugin->availability()->context( (int) $old['service_id'], (int) $old['branch_id'] );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$service      = $ctx['service'];
		$tz           = $ctx['tz'];
		$is_admin     = 'customer' !== $actor;
		$participants = (int) $old['participants'];
		$capacity     = max( 1, (int) $service['capacity'] );
		$wanted_pro   = (int) ( $opts['professional_id'] ?? 0 );
		$pro_id       = $wanted_pro > 0 ? $wanted_pro : (int) $old['professional_id'];

		if ( $is_admin && ! empty( $opts['ignore_schedule'] ) ) {
			$options = array( array( 'professional_id' => $pro_id, 'end' => $new_start_ts + (int) $service['duration_min'] * 60, 'spots' => $capacity ) );
		} else {
			$options = $this->plugin->availability()->options_at( (int) $old['service_id'], (int) $old['branch_id'], $new_start_ts, $pro_id, $participants, $id, $is_admin );
			if ( is_wp_error( $options ) ) {
				return $options;
			}
			// El cliente puede cambiar a otro profesional si el original no tiene ese horario.
			if ( ! $options && ! $is_admin && Settings::bool( 'form.allow_any_professional' ) ) {
				$options = $this->plugin->availability()->options_at( (int) $old['service_id'], (int) $old['branch_id'], $new_start_ts, 0, $participants, $id, false );
				if ( is_array( $options ) && $options ) {
					$pro_id = $this->plugin->availability()->pick( $options, (int) $old['service_id'], $new_start_ts, $tz );
				}
			}
			if ( is_wp_error( $options ) || ! $options ) {
				return new \WP_Error( 'bkp_unavailable', __( 'Ese horario no está disponible. Elige otro, por favor.', 'booking-pro' ), array( 'status' => 409 ) );
			}
		}
		$end_ts = 0;
		foreach ( $options as $o ) {
			if ( (int) $o['professional_id'] === $pro_id ) {
				$end_ts = (int) $o['end'];
			}
		}
		if ( $end_ts <= $new_start_ts ) {
			return new \WP_Error( 'bkp_unavailable', __( 'Ese horario no está disponible. Elige otro, por favor.', 'booking-pro' ), array( 'status' => 409 ) );
		}

		$bb = max( 0, (int) $service['buffer_before_min'] ) * 60;
		$ba = max( 0, (int) $service['buffer_after_min'] ) * 60;

		$wpdb->query( 'START TRANSACTION' );
		$guard = $this->guard_slot( $pro_id, $service, $new_start_ts, $end_ts, $new_start_ts - $bb, $end_ts + $ba, $participants, $capacity, $id );
		if ( is_wp_error( $guard ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $guard;
		}
		$data = array(
			'professional_id'  => $pro_id,
			'start_at'         => Tz::to_mysql( $new_start_ts ),
			'end_at'           => Tz::to_mysql( $end_ts ),
			'blocked_start_at' => Tz::to_mysql( $new_start_ts - $bb ),
			'blocked_end_at'   => Tz::to_mysql( $end_ts + $ba ),
		);
		if ( Statuses::PENDING_PAYMENT === $old['status'] ) {
			$data['hold_expires_at'] = Tz::to_mysql( time() + Settings::int( 'general.hold_minutes' ) * 60 );
		}
		$ok = $this->plugin->bookings()->update( $id, $data );
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'bkp_db', __( 'No pudimos reprogramar la reserva.', 'booking-pro' ), array( 'status' => 500 ) );
		}
		$wpdb->query( 'COMMIT' );

		$new = $this->get( $id );
		if ( $is_admin ) {
			Audit::record( 'booking.reschedule', 'booking', $id, array( 'start_at' => $old['start_at'], 'professional_id' => $old['professional_id'] ), array( 'start_at' => $new['start_at'], 'professional_id' => $new['professional_id'] ) );
		}
		$this->plugin->customers()->refresh_stats( (int) $new['customer_id'] );
		do_action( 'bkp_booking_rescheduled', $new, $old, $actor );
		return $new;
	}

	/**
	 * Cancela una reserva respetando la política cuando actúa el cliente.
	 *
	 * @return array{booking:array<string,mixed>,refund:string}|\WP_Error
	 */
	public function cancel( int $id, string $actor = 'admin', string $reason = '' ) {
		$b = $this->get( $id );
		if ( ! $b ) {
			return new \WP_Error( 'bkp_not_found', __( 'La reserva no existe.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		$policy = Policy::cancel( $b, $actor );
		if ( ! $policy['allowed'] ) {
			return new \WP_Error( 'bkp_policy', $policy['reason'], array( 'status' => 403 ) );
		}
		$ok = $this->plugin->bookings()->update(
			$id,
			array(
				'status'          => Statuses::CANCELLED,
				'cancel_reason'   => mb_substr( sanitize_text_field( $reason ), 0, 250 ),
				'cancelled_by'    => $actor,
				'cancelled_at'    => gmdate( 'Y-m-d H:i:s' ),
				'hold_expires_at' => null,
			)
		);
		if ( ! $ok ) {
			return new \WP_Error( 'bkp_db', __( 'No pudimos cancelar la reserva.', 'booking-pro' ), array( 'status' => 500 ) );
		}
		$this->release_resources( $id );
		$new = $this->get( $id );
		$this->plugin->customers()->refresh_stats( (int) $new['customer_id'] );
		if ( 'customer' !== $actor ) {
			Audit::record( 'booking.cancel', 'booking', $id, array( 'status' => $b['status'] ), array( 'status' => 'cancelled', 'reason' => $reason ) );
		}
		do_action( 'bkp_booking_status_changed', $new, $b['status'], Statuses::CANCELLED, $actor );
		do_action( 'bkp_booking_cancelled', $new, $actor, $reason, $policy['refund'], $b['status'] );
		// El reembolso automático se procesa dentro del hook: devolver el estado ya actualizado (pagado/reembolsado).
		return array( 'booking' => $this->get( $id ) ?? $new, 'refund' => $policy['refund'] );
	}

	/**
	 * Cambio de estado manual (admin) o por sistema.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function set_status( int $id, string $status, string $actor = 'admin', string $reason = '' ) {
		global $wpdb;
		$b = $this->get( $id );
		if ( ! $b ) {
			return new \WP_Error( 'bkp_not_found', __( 'La reserva no existe.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		if ( $b['status'] === $status ) {
			return $b;
		}
		if ( ! in_array( $status, Statuses::all(), true ) || ! Statuses::can_transition( $b['status'], $status ) ) {
			return new \WP_Error( 'bkp_transition', __( 'Ese cambio de estado no es válido.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		if ( Statuses::CANCELLED === $status ) {
			$res = $this->cancel( $id, $actor, $reason );
			return is_wp_error( $res ) ? $res : $res['booking'];
		}

		// Reactivar una reserva que ya no ocupaba agenda exige revalidar el horario.
		$reactivating = Statuses::needs_slot( $status ) && ! Statuses::needs_slot( $b['status'] ) ;
		if ( $reactivating ) {
			$service = $this->plugin->services()->find( (int) $b['service_id'] );
			$wpdb->query( 'START TRANSACTION' );
			$guard = $this->guard_slot(
				(int) $b['professional_id'],
				$service ?? array( 'id' => (int) $b['service_id'] ),
				$b['start_ts'],
				$b['end_ts'],
				Tz::from_mysql( $b['blocked_start_at'] ),
				Tz::from_mysql( $b['blocked_end_at'] ),
				(int) $b['participants'],
				max( 1, (int) ( $service['capacity'] ?? 1 ) ),
				$id
			);
			if ( is_wp_error( $guard ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new \WP_Error( 'bkp_unavailable', __( 'No se puede reactivar: el horario ya fue ocupado por otra reserva.', 'booking-pro' ), array( 'status' => 409 ) );
			}
		}
		$update = array( 'status' => $status );
		if ( Statuses::PENDING_PAYMENT !== $status ) {
			$update['hold_expires_at'] = null;
		}
		if ( $reactivating ) {
			$update['cancelled_at']  = null;
			$update['cancel_reason'] = '';
			$update['cancelled_by']  = '';
		}
		$this->plugin->bookings()->update( $id, $update );
		if ( $reactivating ) {
			$wpdb->query( 'COMMIT' );
		}
		$new = $this->get( $id );
		$this->plugin->customers()->refresh_stats( (int) $new['customer_id'] );
		if ( 'system' !== $actor ) {
			Audit::record( 'booking.status', 'booking', $id, array( 'status' => $b['status'] ), array( 'status' => $status ) );
		}
		do_action( 'bkp_booking_status_changed', $new, $b['status'], $status, $actor );
		if ( Statuses::CONFIRMED === $status && in_array( $b['status'], array( Statuses::PENDING, Statuses::PENDING_PAYMENT, Statuses::CANCELLED, Statuses::EXPIRED ), true ) ) {
			do_action( 'bkp_booking_confirmed', $new, $actor );
		}
		return $new;
	}

	/**
	 * Edición de datos no estructurales de una reserva (notas, enlace de reunión).
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>|\WP_Error
	 */
	public function update_details( int $id, array $data ) {
		$b = $this->get( $id );
		if ( ! $b ) {
			return new \WP_Error( 'bkp_not_found', __( 'La reserva no existe.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		$upd = array();
		if ( array_key_exists( 'notes', $data ) ) {
			$upd['notes'] = sanitize_textarea_field( (string) $data['notes'] );
		}
		if ( array_key_exists( 'internal_notes', $data ) ) {
			$upd['internal_notes'] = sanitize_textarea_field( (string) $data['internal_notes'] );
		}
		if ( array_key_exists( 'meeting_url', $data ) ) {
			$upd['meeting_url'] = esc_url_raw( (string) $data['meeting_url'] );
		}
		if ( $upd ) {
			$this->plugin->bookings()->update( $id, $upd );
			Audit::record( 'booking.update', 'booking', $id, array_intersect_key( $b, $upd ), $upd );
		}
		return $this->get( $id );
	}

	/** Libera cupón, pagos sin completar y recordatorios de una reserva que ya no ocupa agenda. */
	private function release_resources( int $booking_id ): void {
		$this->plugin->repo( 'coupons' )->release_redemption( $booking_id );
		$this->plugin->repo( 'notifications' )->cancel_pending( $booking_id, 'reminder' );
	}

	/** Expira retenciones de pago vencidas. Lo invoca el cron cada pocos minutos. */
	public function expire_holds( int $limit = 50 ): int {
		global $wpdb;
		$t    = Schema::table( 'bookings' );
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'pending_payment' AND hold_expires_at IS NOT NULL AND hold_expires_at < %s ORDER BY id ASC LIMIT %d", gmdate( 'Y-m-d H:i:s' ), $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n    = 0;
		foreach ( (array) $ids as $id ) {
			$id = (int) $id;
			// Condición en el UPDATE: si el pago se confirmó justo ahora, no se pisa.
			$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'expired', hold_expires_at = NULL, updated_at = %s WHERE id = %d AND status = 'pending_payment'", gmdate( 'Y-m-d H:i:s' ), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 1 !== (int) $rows ) {
				continue;
			}
			++$n;
			$this->release_resources( $id );
			$b = $this->get( $id );
			do_action( 'bkp_booking_status_changed', $b, Statuses::PENDING_PAYMENT, Statuses::EXPIRED, 'system' );
			do_action( 'bkp_booking_expired', $b );
		}
		return $n;
	}

	/** Extiende la retención de un pago (p.ej. al reintentar). */
	public function extend_hold( int $id ): void {
		$b = $this->plugin->bookings()->find( $id );
		if ( $b && Statuses::PENDING_PAYMENT === $b['status'] ) {
			$this->plugin->bookings()->update( $id, array( 'hold_expires_at' => Tz::to_mysql( time() + Settings::int( 'general.hold_minutes' ) * 60 ) ) );
		}
	}

	/**
	 * Recalcula montos pagados/reembolsados desde los pagos y actualiza payment_status.
	 *
	 * @return array<string,mixed>|null Reserva actualizada.
	 */
	public function sync_payments( int $id ): ?array {
		$b = $this->get( $id );
		if ( ! $b ) {
			return null;
		}
		$paid     = 0.0;
		$refunded = 0.0;
		foreach ( $this->plugin->payments_repo()->for_booking( $id ) as $p ) {
			if ( 'paid' !== $p['status'] ) {
				continue;
			}
			if ( 'refund' === $p['kind'] ) {
				$refunded += (float) $p['amount'];
			} else {
				$paid += (float) $p['amount'];
			}
		}
		$total = (float) $b['total'];
		if ( $total <= 0 && $paid <= 0 ) {
			$state = 'not_required';
		} elseif ( $refunded > 0 && $paid - $refunded < 0.5 ) {
			$state = 'refunded';
		} elseif ( $refunded > 0 ) {
			$state = 'partially_refunded';
		} elseif ( $paid >= $total - 0.5 ) {
			$state = 'paid';
		} elseif ( $paid > 0 ) {
			$state = 'partial';
		} else {
			$state = 'unpaid';
		}
		$this->plugin->bookings()->update( $id, array( 'paid' => $paid, 'refunded' => $refunded, 'payment_status' => $state ) );
		$this->plugin->customers()->refresh_stats( (int) $b['customer_id'] );
		return $this->get( $id );
	}

	/**
	 * Confirma una reserva tras un cobro exitoso.
	 *
	 * @return string confirmed | already | conflict (el horario se perdió: hay que reembolsar) | cancelled
	 */
	public function confirm_after_payment( int $id ): string {
		global $wpdb;
		$b = $this->sync_payments( $id );
		if ( ! $b ) {
			return 'cancelled';
		}
		if ( in_array( $b['status'], array( Statuses::CONFIRMED, Statuses::COMPLETED ), true ) ) {
			return 'already';
		}
		if ( Statuses::CANCELLED === $b['status'] ) {
			$this->plugin->bookings()->update( $id, array( 'needs_review' => 1 ) );
			return 'cancelled';
		}
		if ( Statuses::EXPIRED === $b['status'] ) {
			// La retención venció antes del retorno del pago: revivir solo si el horario sigue libre.
			$service = $this->plugin->services()->find( (int) $b['service_id'] );
			$wpdb->query( 'START TRANSACTION' );
			$guard = $this->guard_slot(
				(int) $b['professional_id'],
				$service ?? array( 'id' => (int) $b['service_id'] ),
				$b['start_ts'],
				$b['end_ts'],
				Tz::from_mysql( $b['blocked_start_at'] ),
				Tz::from_mysql( $b['blocked_end_at'] ),
				(int) $b['participants'],
				max( 1, (int) ( $service['capacity'] ?? 1 ) ),
				$id
			);
			if ( is_wp_error( $guard ) ) {
				$wpdb->query( 'ROLLBACK' );
				$this->plugin->bookings()->update( $id, array( 'needs_review' => 1 ) );
				Logger::warning( 'booking', 'Pago recibido sobre horario ya ocupado; se reembolsará', array( 'booking_id' => $id ) );
				return 'conflict';
			}
			$this->plugin->bookings()->update( $id, array( 'status' => Statuses::CONFIRMED, 'hold_expires_at' => null ) );
			$wpdb->query( 'COMMIT' );
		} else {
			$this->plugin->bookings()->update( $id, array( 'status' => Statuses::CONFIRMED, 'hold_expires_at' => null ) );
		}
		$new = $this->get( $id );
		do_action( 'bkp_booking_status_changed', $new, $b['status'], Statuses::CONFIRMED, 'payment' );
		do_action( 'bkp_booking_confirmed', $new, 'payment' );
		return 'confirmed';
	}

	/**
	 * @param array<string,mixed> $a
	 * @return array<string,string>
	 */
	private function clean_attribution( array $a ): array {
		$out = array();
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'referrer', 'landing' ) as $k ) {
			if ( ! empty( $a[ $k ] ) && is_scalar( $a[ $k ] ) ) {
				$out[ $k ] = mb_substr( sanitize_text_field( (string) $a[ $k ] ), 0, 190 );
			}
		}
		return $out;
	}
}
