<?php
/**
 * Notificaciones automáticas: confirmación, recordatorios, cambios, cancelaciones, pagos.
 *
 * Diseño:
 *  - Los eventos del dominio (bkp_booking_*, bkp_payment_*) ENCOLAN filas en bkp_notifications.
 *  - La cola es idempotente por (reserva, evento, canal, destinatario): un reintento o doble
 *    disparo nunca duplica un correo.
 *  - El envío ocurre al cerrar la petición (shutdown) y por cron cada 5 min, con reintentos y
 *    backoff exponencial. Un fallo SMTP jamás rompe una reserva.
 *  - El contenido se renderiza al ENVIAR (así los recordatorios usan datos actuales).
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications;

use BookingPro\Booking\Statuses;
use BookingPro\Core\Cron;
use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Notifications\Channels\EmailChannel;
use BookingPro\Notifications\Channels\WhatsAppChannel;
use BookingPro\Plugin;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class NotificationService {

	private const MAX_ATTEMPTS = 5;

	private Plugin $plugin;
	private bool $dirty = false;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public static function register(): void {
		$n = static fn() => Plugin::instance()->notifier();

		add_action( 'bkp_booking_created', static fn( array $b ) => $n()->on_created( $b ) );
		add_action( 'bkp_booking_confirmed', static fn( array $b, string $why = '' ) => $n()->on_confirmed( $b, $why ), 10, 2 );
		add_action( 'bkp_booking_rescheduled', static fn( array $new, array $old, string $actor = '' ) => $n()->on_rescheduled( $new, $old, $actor ), 10, 3 );
		add_action( 'bkp_booking_cancelled', static fn( array $b, string $actor = '', string $reason = '', string $refund = '', string $previous = '' ) => $n()->on_cancelled( $b, $actor, $previous ), 10, 5 );
		add_action( 'bkp_payment_paid', static fn( array $p, ?array $b ) => $n()->on_payment_paid( $p, $b ), 10, 2 );
		add_action( 'bkp_payment_refunded', static fn( array $r, ?array $b ) => $n()->on_refunded( $r, $b ), 10, 2 );
		add_action( Cron::TICK, static fn() => $n()->process_queue( 40 ) );
		add_action( 'shutdown', static fn() => $n()->flush_on_shutdown(), 5 );
	}

	/* ---------------------------------------------------------------------------------------
	 * Eventos → cola
	 * ------------------------------------------------------------------------------------ */

	/** @param array<string,mixed> $b */
	public function on_created( array $b ): void {
		// Solicitudes que esperan aprobación: aviso al cliente y al personal.
		if ( Statuses::PENDING === $b['status'] ) {
			$this->queue( 'booking_pending', $b, 'pending' );
			$this->queue_staff( 'staff_new_booking', $b, 'new' );
		}
	}

	/** @param array<string,mixed> $b */
	public function on_confirmed( array $b, string $why = '' ): void {
		$this->queue( 'booking_confirmed', $b, 'confirmed' );
		$this->queue_staff( 'staff_new_booking', $b, 'new' );
		$this->schedule_reminders( $b );
	}

	/**
	 * @param array<string,mixed> $new
	 * @param array<string,mixed> $old
	 */
	public function on_rescheduled( array $new, array $old, string $actor = '' ): void {
		$key = 'rescheduled_' . $new['start_ts'];
		$this->queue( 'booking_rescheduled', $new, $key );
		$this->queue_staff( 'staff_rescheduled', $new, $key );
		$this->plugin->repo( 'notifications' )->cancel_pending( (int) $new['id'], 'reminder' );
		if ( Statuses::CONFIRMED === $new['status'] ) {
			$this->schedule_reminders( $new );
		}
	}

	/** @param array<string,mixed> $b */
	public function on_cancelled( array $b, string $actor = '', string $previous = '' ): void {
		// Una reserva que nunca llegó a confirmarse (retención de pago abandonada) no genera avisos.
		if ( Statuses::PENDING_PAYMENT === $previous ) {
			return;
		}
		$this->queue( 'booking_cancelled', $b, 'cancelled' );
		$this->queue_staff( 'staff_cancelled', $b, 'cancelled' );
	}

	/**
	 * @param array<string,mixed>      $payment
	 * @param array<string,mixed>|null $b
	 */
	public function on_payment_paid( array $payment, ?array $b ): void {
		if ( ! $b || 'charge' !== $payment['kind'] ) {
			return;
		}
		$this->queue( 'payment_received', $b, 'payment_' . $payment['id'] );
	}

	/**
	 * @param array<string,mixed>      $refund
	 * @param array<string,mixed>|null $b
	 */
	public function on_refunded( array $refund, ?array $b ): void {
		if ( $b ) {
			$this->queue( 'payment_refunded', $b, 'refund_' . $refund['id'] );
		}
	}

	/** Agenda los recordatorios configurados (horas antes de la cita). */
	public function schedule_reminders( array $b ): void {
		$now = time();
		foreach ( (array) Settings::get( 'notifications.reminders', array() ) as $hours ) {
			$when = (int) $b['start_ts'] - (int) $hours * HOUR_IN_SECONDS;
			if ( $when <= $now ) {
				continue; // La ventana ya pasó: no se envía un "recordatorio de 24 h" a una cita de mañana a primera hora.
			}
			$this->queue( 'booking_reminder', $b, 'reminder_' . (int) $hours . 'h_' . $b['start_ts'], $when );
		}
	}

	/* ---------------------------------------------------------------------------------------
	 * Construcción de filas
	 * ------------------------------------------------------------------------------------ */

	/** @param array<string,mixed> $b */
	private function queue( string $template, array $b, string $event_key, ?int $when = null ): void {
		$tpl = Templates::get( $template );
		if ( ! $tpl || ! $tpl['enabled'] ) {
			return;
		}
		$customer = $this->plugin->customers()->find( (int) $b['customer_id'] );
		if ( ! $customer || ! empty( $customer['anonymized'] ) ) {
			return;
		}
		$repo = $this->plugin->repo( 'notifications' );
		$base = array(
			'booking_id'   => (int) $b['id'],
			'event_key'    => $event_key,
			'template'     => $template,
			'audience'     => 'customer',
			'scheduled_at' => Tz::to_mysql( $when ?? time() ),
		);
		$is_reminder = 'booking_reminder' === $template;

		if ( is_email( $customer['email'] ) && ( ! $is_reminder || ! empty( $customer['comm_email'] ) ) ) {
			if ( $repo->enqueue( array_merge( $base, array( 'channel' => 'email', 'recipient' => $customer['email'] ) ) ) ) {
				$this->dirty = true;
			}
		}
		// WhatsApp exige consentimiento explícito (opt-in) y plantilla aprobada por Meta.
		$wa_tpl = Settings::str( $is_reminder ? 'whatsapp.template_reminder' : 'whatsapp.template_confirmation' );
		if ( in_array( $template, array( 'booking_confirmed', 'booking_reminder' ), true ) && '' !== $wa_tpl && WhatsAppChannel::is_configured() && ! empty( $customer['comm_whatsapp'] ) && '' !== $customer['phone'] ) {
			if ( $repo->enqueue( array_merge( $base, array( 'channel' => 'whatsapp', 'recipient' => $customer['phone'] ) ) ) ) {
				$this->dirty = true;
			}
		}
	}

	/** @param array<string,mixed> $b */
	private function queue_staff( string $template, array $b, string $event_key ): void {
		$tpl = Templates::get( $template );
		if ( ! $tpl || ! $tpl['enabled'] ) {
			return;
		}
		$repo = $this->plugin->repo( 'notifications' );
		$base = array(
			'booking_id'   => (int) $b['id'],
			'event_key'    => $event_key,
			'template'     => $template,
			'channel'      => 'email',
			'scheduled_at' => Tz::to_mysql( time() ),
		);
		$sent = array();
		if ( Settings::bool( 'notifications.notify_admin' ) ) {
			$to = Settings::str( 'notifications.admin_email' );
			if ( is_email( $to ) && $repo->enqueue( array_merge( $base, array( 'audience' => 'admin', 'recipient' => $to ) ) ) ) {
				$this->dirty = true;
				$sent[]      = strtolower( $to );
			}
		}
		if ( Settings::bool( 'notifications.notify_professional' ) ) {
			$pro = $this->plugin->professionals()->find( (int) $b['professional_id'] );
			if ( $pro && is_email( $pro['email'] ) && ! in_array( strtolower( $pro['email'] ), $sent, true ) ) {
				if ( $repo->enqueue( array_merge( $base, array( 'audience' => 'professional', 'recipient' => $pro['email'] ) ) ) ) {
					$this->dirty = true;
				}
			}
		}
	}

	/* ---------------------------------------------------------------------------------------
	 * Envío
	 * ------------------------------------------------------------------------------------ */

	public function flush_on_shutdown(): void {
		if ( ! $this->dirty ) {
			return;
		}
		$this->dirty = false;
		// Libera al visitante antes de enviar (PHP-FPM) para no demorar la respuesta.
		if ( function_exists( 'fastcgi_finish_request' ) && ! defined( 'WP_CLI' ) ) {
			fastcgi_finish_request();
		}
		$this->process_queue( 20 );
	}

	/** Envía las notificaciones vencidas. Devuelve cuántas se enviaron. */
	public function process_queue( int $limit = 25 ): int {
		$repo = $this->plugin->repo( 'notifications' );
		$repo->rescue_stuck();
		$sent = 0;
		foreach ( $repo->due( $limit ) as $row ) {
			if ( ! $repo->claim( (int) $row['id'] ) ) {
				continue;
			}
			$sent += $this->deliver( $row ) ? 1 : 0;
		}
		return $sent;
	}

	/** @param array<string,mixed> $row */
	private function deliver( array $row ): bool {
		$repo = $this->plugin->repo( 'notifications' );
		$id   = (int) $row['id'];
		$now  = gmdate( 'Y-m-d H:i:s' );

		$booking = $this->plugin->booking_service()->get( (int) $row['booking_id'] );
		$tpl     = Templates::get( (string) $row['template'] );
		if ( ! $booking || ! $tpl || ! $tpl['enabled'] ) {
			$repo->update( $id, array( 'status' => 'cancelled', 'last_error' => 'Reserva o plantilla no disponible.' ) );
			return false;
		}
		// Un recordatorio de una cita ya cancelada o pasada no tiene sentido.
		if ( 'booking_reminder' === $row['template'] && ( Statuses::CONFIRMED !== $booking['status'] || $booking['start_ts'] <= time() ) ) {
			$repo->update( $id, array( 'status' => 'cancelled', 'last_error' => 'Recordatorio obsoleto.' ) );
			return false;
		}

		$vars = TemplateRenderer::variables( $booking );
		$res  = null;

		if ( 'whatsapp' === $row['channel'] ) {
			$is_reminder = 'booking_reminder' === $row['template'];
			$name        = Settings::str( $is_reminder ? 'whatsapp.template_reminder' : 'whatsapp.template_confirmation' );
			$params      = array( $vars['customer_first_name'], $vars['service_name'], $vars['date'], $vars['time'] );
			$res         = WhatsAppChannel::send_template( (string) $row['recipient'], $name, Settings::str( 'whatsapp.template_lang' ), $params );
			$subject     = 'WhatsApp · ' . $name;
			$body        = implode( ' | ', $params );
		} else {
			$subject = TemplateRenderer::render( (string) $tpl['subject'], $vars, false );
			$inner   = TemplateRenderer::render( (string) $tpl['body'], $vars, true );
			$html    = EmailLayout::wrap( $inner, $subject );
			$text    = trim( wp_strip_all_tags( str_replace( array( '</p>', '<br>', '<br/>', '</tr>', '</h2>' ), "\n", $inner ) ) );
			$res     = EmailChannel::send( (string) $row['recipient'], $subject, $html, $text );
			$body    = $inner;
		}

		if ( true === $res || ( is_array( $res ) ) ) {
			$repo->update( $id, array( 'status' => 'sent', 'sent_at' => $now, 'subject' => mb_substr( $subject, 0, 250 ), 'body' => $body, 'last_error' => '' ) );
			return true;
		}

		$attempts = (int) $row['attempts'] + 1; // claim() ya incrementó en BD; $row trae el valor previo.
		$error    = mb_substr( $res->get_error_message(), 0, 450 );
		Logger::warning( 'notifications', 'Falló el envío', array( 'id' => $id, 'channel' => $row['channel'], 'attempt' => $attempts, 'error' => $error ) );
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$repo->update( $id, array( 'status' => 'failed', 'last_error' => $error ) );
		} else {
			$delay = (int) pow( 2, $attempts ) * 60; // 2, 4, 8, 16 min.
			$repo->update( $id, array( 'status' => 'pending', 'last_error' => $error, 'scheduled_at' => Tz::to_mysql( time() + $delay ) ) );
		}
		return false;
	}

	/**
	 * Envía un correo de prueba con datos de ejemplo (para el editor de plantillas).
	 *
	 * @return true|\WP_Error
	 */
	public function send_test( string $template, string $to ) {
		$tpl = Templates::get( $template );
		if ( ! $tpl ) {
			return new \WP_Error( 'bkp_template', __( 'Plantilla desconocida.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		$vars = $this->sample_vars();
		$subj = '[Prueba] ' . TemplateRenderer::render( (string) $tpl['subject'], $vars, false );
		$html = EmailLayout::wrap( TemplateRenderer::render( (string) $tpl['body'], $vars, true ), $subj );
		return EmailChannel::send( $to, $subj, $html, trim( wp_strip_all_tags( $html ) ) );
	}

	/** @return array<string,string> */
	public function sample_vars(): array {
		$vars = array();
		foreach ( array_keys( Templates::variables() ) as $k ) {
			$vars[ $k ] = '{' . $k . '}';
		}
		return array_merge(
			$vars,
			array(
				'business_name'       => Settings::str( 'business.name' ),
				'customer_name'       => 'Camila Rojas',
				'customer_first_name' => 'Camila',
				'service_name'        => 'Limpieza dental',
				'professional_name'   => 'Dra. Fernanda Soto',
				'branch_name'         => 'Sucursal Centro',
				'date'                => 'martes 3 de diciembre de 2030',
				'time'                => '10:30',
				'end_time'            => '11:15',
				'booking_code'        => 'AB12CD34EF',
				'price_total'         => '$35.000',
				'price_paid'          => '$10.000',
				'price_pending'       => '$25.000',
				'manage_url'          => home_url( '/' ),
				'ics_url'             => home_url( '/' ),
				'receipt_url'         => home_url( '/' ),
				'meeting_block'       => '',
				'location_block'      => '<p style="margin:14px 0;">📍 <strong>Sucursal Centro</strong><br>Av. Providencia 1234, Santiago</p>',
			)
		);
	}
}
