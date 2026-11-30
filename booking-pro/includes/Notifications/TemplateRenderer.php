<?php
/**
 * Renderizado de plantillas con variables {{nombre}} y construcción de las variables de una reserva.
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications;

use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Integrations\Google\Maps;
use BookingPro\Plugin;
use BookingPro\Support\Dates;
use BookingPro\Support\Money;

defined( 'ABSPATH' ) || exit;

final class TemplateRenderer {

	/**
	 * Sustituye {{variables}}. En modo HTML se escapa cada valor (excepto las variables "raw"
	 * que ya vienen escapadas del plugin); en modo texto se devuelven sin etiquetas.
	 *
	 * @param array<string,string> $vars
	 */
	public static function render( string $text, array $vars, bool $html ): string {
		$raw = Templates::raw_variables();
		return (string) preg_replace_callback(
			'/\{\{\s*([a-z_]+)\s*\}\}/',
			static function ( array $m ) use ( $vars, $html, $raw ): string {
				$key = $m[1];
				$val = $vars[ $key ] ?? '';
				if ( $html ) {
					return in_array( $key, $raw, true ) ? $val : esc_html( $val );
				}
				return trim( wp_strip_all_tags( $val ) );
			},
			$text
		);
	}

	/**
	 * Variables disponibles para una reserva.
	 *
	 * @param array<string,mixed> $booking
	 * @return array<string,string>
	 */
	public static function variables( array $booking ): array {
		$plugin   = Plugin::instance();
		$customer = $plugin->customers()->find( (int) $booking['customer_id'] ) ?? array();
		$service  = $plugin->services()->find( (int) $booking['service_id'] ) ?? array();
		$pro      = $plugin->professionals()->find( (int) $booking['professional_id'] ) ?? array();
		$branch   = $plugin->branches()->find( (int) $booking['branch_id'] ) ?? array();
		$tz       = (string) $booking['timezone'];
		$cur      = (string) $booking['currency'];
		$start    = (int) $booking['start_ts'];
		$end      = (int) $booking['end_ts'];

		$address = trim( implode( ', ', array_filter( array( $branch['address'] ?? '', $branch['city'] ?? '' ) ) ) );
		$map_url = $branch ? Maps::directions_url( $branch ) : '';
		$is_online = ! empty( $service['is_online'] );
		$meeting   = (string) $booking['meeting_url'];

		$meeting_block = '';
		if ( $is_online && '' !== $meeting ) {
			$meeting_block = sprintf(
				'<p style="margin:14px 0;"><a href="%1$s" style="display:inline-block;background:#0B2A5B;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:600;">%2$s</a></p><p style="margin:0;font-size:13px;color:#5B6B8C;">%3$s</p>',
				esc_url( $meeting ),
				esc_html__( 'Unirme a la videollamada', 'booking-pro' ),
				esc_html( $meeting )
			);
		}
		$location_block = '';
		if ( ! $is_online && $address ) {
			$location_block = sprintf(
				'<p style="margin:14px 0 4px;font-size:15px;">📍 <strong>%1$s</strong><br>%2$s</p>%3$s',
				esc_html( (string) ( $branch['name'] ?? '' ) ),
				esc_html( $address ),
				$map_url ? '<p style="margin:6px 0;"><a href="' . esc_url( $map_url ) . '">' . esc_html__( 'Cómo llegar (Google Maps)', 'booking-pro' ) . '</a></p>' . Maps::static_map_html( $branch ) : ''
			);
		}

		$paid    = (float) $booking['paid'] - (float) $booking['refunded'];
		$pending = max( 0.0, (float) $booking['total'] - $paid );
		$status_labels = array(
			'not_required'       => __( 'No requiere pago', 'booking-pro' ),
			'unpaid'             => __( 'Pendiente de pago', 'booking-pro' ),
			'partial'            => __( 'Abono recibido', 'booking-pro' ),
			'paid'               => __( 'Pagado', 'booking-pro' ),
			'refunded'           => __( 'Reembolsado', 'booking-pro' ),
			'partially_refunded' => __( 'Reembolso parcial', 'booking-pro' ),
		);

		$receipt = '';
		foreach ( array_reverse( $plugin->payments_repo()->for_booking( (int) $booking['id'] ) ) as $p ) {
			if ( 'charge' === $p['kind'] && 'paid' === $p['status'] ) {
				$receipt = $plugin->payment_service()->receipt_url( $p );
				break;
			}
		}

		$vars = array(
			'business_name'       => Settings::str( 'business.name' ),
			'business_phone'      => Settings::str( 'business.phone' ),
			'business_email'      => Settings::str( 'business.email' ),
			'customer_name'       => trim( ( $customer['first_name'] ?? '' ) . ' ' . ( $customer['last_name'] ?? '' ) ),
			'customer_first_name' => (string) ( $customer['first_name'] ?? '' ),
			'customer_email'      => (string) ( $customer['email'] ?? '' ),
			'customer_phone'      => (string) ( $customer['phone'] ?? '' ),
			'booking_code'        => (string) $booking['code'],
			'service_name'        => (string) ( $service['name'] ?? '' ),
			'professional_name'   => (string) ( $pro['name'] ?? '' ),
			'branch_name'         => (string) ( $branch['name'] ?? '' ),
			'branch_address'      => $address,
			'date'                => Dates::long( $start, $tz ),
			'time'                => Dates::time( $start, $tz ),
			'end_time'            => Dates::time( $end, $tz ),
			'duration'            => (string) max( 1, (int) round( ( $end - $start ) / 60 ) ),
			'participants'        => (string) $booking['participants'],
			'price_total'         => Money::format( (float) $booking['total'], $cur ),
			'price_paid'          => Money::format( $paid, $cur ),
			'price_pending'       => Money::format( $pending, $cur ),
			'payment_status'      => $status_labels[ $booking['payment_status'] ] ?? (string) $booking['payment_status'],
			'manage_url'          => self::manage_url( $booking ),
			'ics_url'             => self::ics_url( $booking ),
			'receipt_url'         => $receipt,
			'map_url'             => $map_url,
			'meeting_url'         => $meeting,
			'meeting_block'       => $meeting_block,
			'location_block'      => $location_block,
			'cancel_reason'       => '' !== (string) $booking['cancel_reason'] ? sprintf( /* translators: %s: reason */ __( 'Motivo: %s', 'booking-pro' ), $booking['cancel_reason'] ) : '',
			'policy_text'         => Settings::str( 'policy.text' ),
			'notes'               => (string) ( $booking['notes'] ?? '' ),
		);
		/**
		 * Permite añadir/modificar variables disponibles en las plantillas.
		 *
		 * @param array<string,string> $vars
		 * @param array<string,mixed>  $booking
		 */
		return (array) apply_filters( 'bkp_template_variables', $vars, $booking );
	}

	/** Enlace público para gestionar (reprogramar/cancelar) una reserva. */
	public static function manage_url( array $booking ): string {
		$page = (int) Settings::get( 'general.manage_page_id', 0 );
		$base = $page && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : home_url( '/' );
		return add_query_arg(
			array(
				'bkp_booking' => $booking['code'],
				'bkp_k'       => Tokens::booking( $booking ),
			),
			$base
		);
	}

	public static function ics_url( array $booking ): string {
		return add_query_arg(
			array(
				'bkp_endpoint' => 'ics',
				'code'         => $booking['code'],
				'k'            => Tokens::booking( $booking ),
			),
			home_url( '/' )
		);
	}
}
