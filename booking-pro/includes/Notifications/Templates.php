<?php
/**
 * Plantillas de comunicación personalizables (asunto + cuerpo HTML con variables {{x}}).
 *
 * Los valores guardados por el administrador se almacenan en la opción `bkp_templates`
 * y se sanean con wp_kses_post. Lo no personalizado usa los valores por defecto.
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications;

defined( 'ABSPATH' ) || exit;

final class Templates {

	private const OPTION = 'bkp_templates';

	/** @return array<string,string> variable => descripción */
	public static function variables(): array {
		return array(
			'business_name'    => __( 'Nombre del negocio', 'booking-pro' ),
			'business_phone'   => __( 'Teléfono del negocio', 'booking-pro' ),
			'business_email'   => __( 'Correo del negocio', 'booking-pro' ),
			'customer_name'    => __( 'Nombre completo del cliente', 'booking-pro' ),
			'customer_first_name' => __( 'Nombre del cliente', 'booking-pro' ),
			'customer_email'   => __( 'Correo del cliente', 'booking-pro' ),
			'customer_phone'   => __( 'Teléfono del cliente', 'booking-pro' ),
			'booking_code'     => __( 'Código de la reserva', 'booking-pro' ),
			'service_name'     => __( 'Servicio', 'booking-pro' ),
			'professional_name' => __( 'Profesional', 'booking-pro' ),
			'branch_name'      => __( 'Sucursal', 'booking-pro' ),
			'branch_address'   => __( 'Dirección de la sucursal', 'booking-pro' ),
			'date'             => __( 'Fecha (ej. martes 3 de diciembre de 2030)', 'booking-pro' ),
			'time'             => __( 'Hora de inicio', 'booking-pro' ),
			'end_time'         => __( 'Hora de término', 'booking-pro' ),
			'duration'         => __( 'Duración en minutos', 'booking-pro' ),
			'participants'     => __( 'Cantidad de personas', 'booking-pro' ),
			'price_total'      => __( 'Total de la reserva', 'booking-pro' ),
			'price_paid'       => __( 'Monto pagado', 'booking-pro' ),
			'price_pending'    => __( 'Saldo pendiente', 'booking-pro' ),
			'payment_status'   => __( 'Estado del pago', 'booking-pro' ),
			'manage_url'       => __( 'Enlace para gestionar la reserva', 'booking-pro' ),
			'ics_url'          => __( 'Enlace para agregar al calendario', 'booking-pro' ),
			'receipt_url'      => __( 'Enlace al comprobante de pago', 'booking-pro' ),
			'map_url'          => __( 'Enlace de indicaciones (Google Maps)', 'booking-pro' ),
			'meeting_url'      => __( 'Enlace de videollamada (Google Meet)', 'booking-pro' ),
			'meeting_block'    => __( 'Bloque con el enlace de Meet (solo si es online)', 'booking-pro' ),
			'location_block'   => __( 'Bloque con dirección y mapa (solo si es presencial)', 'booking-pro' ),
			'cancel_reason'    => __( 'Motivo de cancelación', 'booking-pro' ),
			'policy_text'      => __( 'Política de cancelación', 'booking-pro' ),
			'notes'            => __( 'Notas de la reserva', 'booking-pro' ),
		);
	}

	/** Variables que contienen HTML ya escapado por el plugin (no se vuelven a escapar). */
	public static function raw_variables(): array {
		return array( 'meeting_block', 'location_block' );
	}

	/**
	 * @return array<string,array{label:string,audience:string,enabled:bool,subject:string,body:string}>
	 */
	public static function defaults(): array {
		$details = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0;border:1px solid #E6EAF1;border-radius:12px;">'
			. '<tr><td style="padding:16px 18px;font-size:15px;line-height:1.7;color:#0B1B3A;">'
			. '<strong>{{service_name}}</strong><br>'
			. '📅 {{date}}<br>🕒 {{time}} – {{end_time}}<br>'
			. '👤 {{professional_name}}<br>'
			. '🔖 Código: <strong>{{booking_code}}</strong>'
			. '</td></tr></table>{{meeting_block}}{{location_block}}';
		$manage  = '<p style="margin:18px 0 0;font-size:14px;color:#5B6B8C;">¿Necesitas hacer cambios? <a href="{{manage_url}}">Gestiona tu reserva</a> · <a href="{{ics_url}}">Agregar al calendario</a></p>';

		return array(
			'booking_confirmed'    => array(
				'label'    => __( 'Confirmación de reserva (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Reserva confirmada: {{service_name}} · {{date}}',
				'body'     => '<h2 style="margin:0 0 8px;">¡Tu reserva está confirmada!</h2><p>Hola {{customer_first_name}}, te esperamos en {{business_name}}.</p>' . $details . '<p style="font-size:14px;color:#5B6B8C;">{{policy_text}}</p>' . $manage,
			),
			'booking_pending'      => array(
				'label'    => __( 'Reserva recibida, pendiente de aprobación (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Recibimos tu solicitud: {{service_name}} · {{date}}',
				'body'     => '<h2 style="margin:0 0 8px;">Recibimos tu solicitud</h2><p>Hola {{customer_first_name}}, tu reserva está pendiente de confirmación. Te avisaremos apenas esté aprobada.</p>' . $details . $manage,
			),
			'booking_rescheduled'  => array(
				'label'    => __( 'Reserva reprogramada (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Tu reserva fue reprogramada: {{date}} {{time}}',
				'body'     => '<h2 style="margin:0 0 8px;">Tu reserva fue reprogramada</h2><p>Hola {{customer_first_name}}, estos son los nuevos datos de tu cita:</p>' . $details . $manage,
			),
			'booking_cancelled'    => array(
				'label'    => __( 'Reserva cancelada (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Reserva cancelada: {{service_name}} · {{date}}',
				'body'     => '<h2 style="margin:0 0 8px;">Tu reserva fue cancelada</h2><p>Hola {{customer_first_name}}, la siguiente reserva fue cancelada.</p>' . $details . '<p style="font-size:14px;color:#5B6B8C;">{{cancel_reason}}</p><p>Si pagaste en línea, el reembolso se procesa según nuestra política: {{policy_text}}</p>',
			),
			'booking_reminder'     => array(
				'label'    => __( 'Recordatorio de reserva (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Recordatorio: {{service_name}} · {{date}} {{time}}',
				'body'     => '<h2 style="margin:0 0 8px;">Te recordamos tu cita</h2><p>Hola {{customer_first_name}}, te esperamos pronto.</p>' . $details . $manage,
			),
			'payment_received'     => array(
				'label'    => __( 'Confirmación de pago (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Pago recibido por tu reserva {{booking_code}}',
				'body'     => '<h2 style="margin:0 0 8px;">Recibimos tu pago</h2><p>Hola {{customer_first_name}}, registramos tu pago de <strong>{{price_paid}}</strong>. Saldo pendiente: {{price_pending}}.</p><p><a href="{{receipt_url}}">Ver comprobante de pago</a></p>',
			),
			'payment_refunded'     => array(
				'label'    => __( 'Reembolso procesado (cliente)', 'booking-pro' ),
				'audience' => 'customer',
				'enabled'  => true,
				'subject'  => 'Reembolso procesado: reserva {{booking_code}}',
				'body'     => '<h2 style="margin:0 0 8px;">Procesamos tu reembolso</h2><p>Hola {{customer_first_name}}, el reembolso de tu reserva {{booking_code}} fue solicitado a tu medio de pago. El abono puede tardar algunos días hábiles en reflejarse según tu banco.</p>',
			),
			'staff_new_booking'    => array(
				'label'    => __( 'Nueva reserva (administrador y profesional)', 'booking-pro' ),
				'audience' => 'staff',
				'enabled'  => true,
				'subject'  => 'Nueva reserva: {{customer_name}} · {{date}} {{time}}',
				'body'     => '<h2 style="margin:0 0 8px;">Nueva reserva</h2><p><strong>{{customer_name}}</strong> · {{customer_phone}} · {{customer_email}}</p>' . $details . '<p style="font-size:14px;color:#5B6B8C;">Total: {{price_total}} · Pagado: {{price_paid}} · Notas: {{notes}}</p>',
			),
			'staff_rescheduled'    => array(
				'label'    => __( 'Reserva reprogramada (administrador y profesional)', 'booking-pro' ),
				'audience' => 'staff',
				'enabled'  => true,
				'subject'  => 'Reserva reprogramada: {{customer_name}} · {{date}} {{time}}',
				'body'     => '<h2 style="margin:0 0 8px;">Reserva reprogramada</h2><p><strong>{{customer_name}}</strong> cambió su cita:</p>' . $details,
			),
			'staff_cancelled'      => array(
				'label'    => __( 'Reserva cancelada (administrador y profesional)', 'booking-pro' ),
				'audience' => 'staff',
				'enabled'  => true,
				'subject'  => 'Reserva cancelada: {{customer_name}} · {{date}} {{time}}',
				'body'     => '<h2 style="margin:0 0 8px;">Reserva cancelada</h2><p><strong>{{customer_name}}</strong> · {{customer_phone}}</p>' . $details . '<p style="font-size:14px;color:#5B6B8C;">{{cancel_reason}}</p>',
			),
		);
	}

	/**
	 * Plantillas efectivas (por defecto + personalizaciones).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$defaults = self::defaults();
		$custom   = get_option( self::OPTION, array() );
		$custom   = is_array( $custom ) ? $custom : array();
		foreach ( $defaults as $key => &$tpl ) {
			if ( isset( $custom[ $key ] ) && is_array( $custom[ $key ] ) ) {
				if ( isset( $custom[ $key ]['subject'] ) && '' !== trim( (string) $custom[ $key ]['subject'] ) ) {
					$tpl['subject'] = (string) $custom[ $key ]['subject'];
				}
				if ( isset( $custom[ $key ]['body'] ) && '' !== trim( (string) $custom[ $key ]['body'] ) ) {
					$tpl['body'] = (string) $custom[ $key ]['body'];
				}
				if ( isset( $custom[ $key ]['enabled'] ) ) {
					$tpl['enabled'] = (bool) $custom[ $key ]['enabled'];
				}
			}
			$tpl['customized'] = isset( $custom[ $key ] );
		}
		unset( $tpl );
		return $defaults;
	}

	/** @return array<string,mixed>|null */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Guarda una personalización. Cuerpo saneado con kses.
	 *
	 * @param array<string,mixed> $data subject, body, enabled
	 */
	public static function save( string $key, array $data ): bool {
		if ( ! isset( self::defaults()[ $key ] ) ) {
			return false;
		}
		$custom         = get_option( self::OPTION, array() );
		$custom         = is_array( $custom ) ? $custom : array();
		$custom[ $key ] = array(
			'subject' => sanitize_text_field( (string) ( $data['subject'] ?? '' ) ),
			'body'    => self::sanitize_body( (string) ( $data['body'] ?? '' ) ),
			'enabled' => ! isset( $data['enabled'] ) || filter_var( $data['enabled'], FILTER_VALIDATE_BOOLEAN ),
		);
		update_option( self::OPTION, $custom, false );
		return true;
	}

	public static function reset( string $key ): void {
		$custom = get_option( self::OPTION, array() );
		if ( is_array( $custom ) && isset( $custom[ $key ] ) ) {
			unset( $custom[ $key ] );
			update_option( self::OPTION, $custom, false );
		}
	}

	/** HTML permitido en plantillas: texto, enlaces, listas, tablas y estilos en línea básicos. */
	public static function sanitize_body( string $html ): string {
		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( array( 'table', 'tr', 'td', 'th', 'p', 'div', 'span', 'a', 'h1', 'h2', 'h3', 'strong', 'em' ) as $tag ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), array( 'style' => true, 'href' => true, 'role' => true, 'width' => true, 'cellpadding' => true, 'cellspacing' => true, 'align' => true, 'target' => true, 'rel' => true ) );
		}
		return wp_kses( $html, $allowed, array( 'http', 'https', 'mailto', 'tel' ) );
	}
}
