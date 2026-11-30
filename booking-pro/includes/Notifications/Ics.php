<?php
/**
 * Generación de archivos .ics (iCalendar, RFC 5545) para "Agregar al calendario".
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications;

use BookingPro\Core\Settings;
use BookingPro\Plugin;

defined( 'ABSPATH' ) || exit;

final class Ics {

	/** @param array<string,mixed> $booking */
	public static function generate( array $booking ): string {
		$plugin  = Plugin::instance();
		$service = $plugin->services()->find( (int) $booking['service_id'] ) ?? array();
		$branch  = $plugin->branches()->find( (int) $booking['branch_id'] ) ?? array();
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$location = ! empty( $service['is_online'] ) && '' !== (string) $booking['meeting_url']
			? (string) $booking['meeting_url']
			: trim( implode( ', ', array_filter( array( $branch['name'] ?? '', $branch['address'] ?? '', $branch['city'] ?? '' ) ) ) );
		$desc = sprintf(
			/* translators: %s: booking code */
			__( 'Código de reserva: %s', 'booking-pro' ),
			$booking['code']
		);

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Booking Pro//ES',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . $booking['code'] . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . gmdate( 'Ymd\THis\Z', (int) $booking['start_ts'] ),
			'DTEND:' . gmdate( 'Ymd\THis\Z', (int) $booking['end_ts'] ),
			'SUMMARY:' . self::escape( ( $service['name'] ?? __( 'Reserva', 'booking-pro' ) ) . ' – ' . Settings::str( 'business.name' ) ),
			'DESCRIPTION:' . self::escape( $desc ),
			'LOCATION:' . self::escape( $location ),
			'STATUS:' . ( in_array( $booking['status'], array( 'cancelled', 'expired' ), true ) ? 'CANCELLED' : 'CONFIRMED' ),
			'BEGIN:VALARM',
			'ACTION:DISPLAY',
			'DESCRIPTION:' . self::escape( __( 'Recordatorio de tu cita', 'booking-pro' ) ),
			'TRIGGER:-PT1H',
			'END:VALARM',
			'END:VEVENT',
			'END:VCALENDAR',
		);
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}

	private static function escape( string $s ): string {
		$s = str_replace( array( '\\', ';', ',' ), array( '\\\\', '\;', '\,' ), $s );
		return str_replace( array( "\r\n", "\n", "\r" ), '\n', $s );
	}

	/** Pliega líneas a 75 octetos sin partir caracteres multibyte. */
	private static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out = '';
		$cur = '';
		foreach ( preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $ch ) {
			if ( strlen( $cur ) + strlen( $ch ) > 74 ) {
				$out .= $cur . "\r\n ";
				$cur  = '';
			}
			$cur .= $ch;
		}
		return $out . $cur;
	}
}
