<?php
/**
 * Lista de espera: cuando se libera un horario (cancelación, expiración o reprogramación),
 * avisa por correo a quienes esperaban ese servicio/sucursal/día.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Core\Logger;
use BookingPro\Core\Settings;
use BookingPro\Frontend\Frontend;
use BookingPro\Notifications\Channels\EmailChannel;
use BookingPro\Notifications\EmailLayout;
use BookingPro\Plugin;
use BookingPro\Support\Dates;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class Waitlist {

	public static function register(): void {
		add_action( 'bkp_booking_cancelled', static fn( array $b ) => self::slot_freed( $b ) );
		add_action( 'bkp_booking_expired', static fn( array $b ) => self::slot_freed( $b ) );
		add_action( 'bkp_booking_rescheduled', static fn( array $new, array $old ) => self::slot_freed( $old ), 10, 2 );
	}

	/** @param array<string,mixed> $booking Reserva que liberó el horario. */
	public static function slot_freed( array $booking ): void {
		$plugin = Plugin::instance();
		$tz     = (string) $booking['timezone'];
		$date   = Tz::format( (int) $booking['start_ts'], $tz, 'Y-m-d' );
		if ( (int) $booking['start_ts'] < time() ) {
			return;
		}
		$repo    = $plugin->repo( 'waitlist' );
		$waiting = $repo->waiting_for( (int) $booking['service_id'], (int) $booking['branch_id'], $date );
		if ( ! $waiting ) {
			return;
		}
		$service = $plugin->services()->find( (int) $booking['service_id'] ) ?? array();
		$url     = Frontend::booking_page_url();
		$count   = 0;
		foreach ( $waiting as $w ) {
			if ( $count >= 5 ) {
				break; // Se avisa a los primeros de la fila; el resto espera el próximo cupo.
			}
			$subject = sprintf( /* translators: %s: service name */ __( 'Se liberó un horario para %s', 'booking-pro' ), (string) ( $service['name'] ?? '' ) );
			$inner   = sprintf(
				'<h2 style="margin:0 0 8px;">%1$s</h2><p>%2$s</p><p><a href="%3$s" style="display:inline-block;background:#0B2A5B;color:#fff;text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:600;">%4$s</a></p><p style="font-size:13px;color:#5B6B8C;">%5$s</p>',
				esc_html__( '¡Se liberó un horario!', 'booking-pro' ),
				esc_html(
					sprintf(
						/* translators: 1: name 2: service 3: date */
						__( 'Hola %1$s, se liberó un horario para %2$s el %3$s. Reserva rápido, los cupos se llenan pronto.', 'booking-pro' ),
						$w['name'],
						(string) ( $service['name'] ?? '' ),
						Dates::long( (int) $booking['start_ts'], $tz )
					)
				),
				esc_url( $url ),
				esc_html__( 'Reservar ahora', 'booking-pro' ),
				esc_html__( 'Recibes este correo porque te anotaste en la lista de espera.', 'booking-pro' )
			);
			$res = EmailChannel::send( (string) $w['email'], $subject, EmailLayout::wrap( $inner, $subject ), wp_strip_all_tags( $inner ) );
			if ( true === $res ) {
				$repo->update( (int) $w['id'], array( 'status' => 'notified', 'notified_at' => gmdate( 'Y-m-d H:i:s' ) ) );
				++$count;
			} else {
				Logger::warning( 'waitlist', 'No se pudo avisar a la lista de espera', array( 'id' => $w['id'] ) );
			}
		}
	}
}
