<?php
/**
 * Canal de correo (wp_mail, con versión de texto alternativa).
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications\Channels;

use BookingPro\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class EmailChannel {

	private static string $alt_body = '';

	/** @return true|\WP_Error */
	public static function send( string $to, string $subject, string $html, string $text ) {
		if ( ! is_email( $to ) ) {
			return new \WP_Error( 'bkp_email_invalid', __( 'Correo del destinatario inválido.', 'booking-pro' ) );
		}
		$from_name  = Settings::str( 'notifications.from_name' );
		$from_email = Settings::str( 'notifications.from_email' );
		$reply_to   = Settings::str( 'notifications.reply_to' );

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( is_email( $from_email ) ) {
			// Evita inyección de cabeceras en el nombre.
			$safe_name = trim( str_replace( array( "\r", "\n", '"', '<', '>' ), '', $from_name ) );
			$headers[] = 'From: ' . ( '' !== $safe_name ? '"' . $safe_name . '" ' : '' ) . '<' . $from_email . '>';
		}
		if ( is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		$error = null;
		$catch = static function ( \WP_Error $e ) use ( &$error ): void {
			$error = $e;
		};
		self::$alt_body = $text;
		add_action( 'wp_mail_failed', $catch );
		add_action( 'phpmailer_init', array( self::class, 'set_alt_body' ) );

		$subject = trim( str_replace( array( "\r", "\n" ), ' ', $subject ) );
		$ok      = wp_mail( $to, $subject, $html, $headers );

		remove_action( 'phpmailer_init', array( self::class, 'set_alt_body' ) );
		remove_action( 'wp_mail_failed', $catch );
		self::$alt_body = '';

		if ( $ok ) {
			return true;
		}
		return $error instanceof \WP_Error ? $error : new \WP_Error( 'bkp_email_failed', __( 'No se pudo enviar el correo.', 'booking-pro' ) );
	}

	/** @param \PHPMailer\PHPMailer\PHPMailer $mailer */
	public static function set_alt_body( $mailer ): void {
		if ( '' !== self::$alt_body ) {
			$mailer->AltBody = self::$alt_body;
		}
	}
}
