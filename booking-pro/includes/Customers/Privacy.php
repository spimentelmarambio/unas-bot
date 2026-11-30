<?php
/**
 * Privacidad: integración con las herramientas de exportación/borrado de datos personales
 * de WordPress (Herramientas → Exportar/Borrar datos personales) y texto sugerido de política.
 *
 * Pensado para cumplir derechos de acceso y supresión (Ley 19.628 y Ley 21.719). Las reservas
 * y pagos se conservan anonimizados por obligaciones contables/tributarias. Este código no
 * reemplaza la asesoría legal.
 *
 * @package BookingPro
 */

namespace BookingPro\Customers;

use BookingPro\Plugin;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy_text' ) );
	}

	/** @param array<string,mixed> $list */
	public static function exporters( array $list ): array {
		$list['booking-pro'] = array(
			'exporter_friendly_name' => __( 'Booking Pro: clientes y reservas', 'booking-pro' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $list;
	}

	/** @param array<string,mixed> $list */
	public static function erasers( array $list ): array {
		$list['booking-pro'] = array(
			'eraser_friendly_name' => __( 'Booking Pro: clientes y reservas', 'booking-pro' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $list;
	}

	/** @return array{data:array<int,array<string,mixed>>,done:bool} */
	public static function export( string $email, int $page = 1 ): array {
		$plugin   = Plugin::instance();
		$customer = $plugin->customers()->find_by_email( $email );
		$data     = array();
		if ( ! $customer ) {
			return array( 'data' => array(), 'done' => true );
		}
		$data[] = array(
			'group_id'    => 'bkp_customer',
			'group_label' => __( 'Cliente (Booking Pro)', 'booking-pro' ),
			'item_id'     => 'bkp-customer-' . $customer['id'],
			'data'        => array(
				array( 'name' => __( 'Nombre', 'booking-pro' ), 'value' => trim( $customer['first_name'] . ' ' . $customer['last_name'] ) ),
				array( 'name' => __( 'RUT', 'booking-pro' ), 'value' => $customer['rut'] ),
				array( 'name' => __( 'Correo', 'booking-pro' ), 'value' => $customer['email'] ),
				array( 'name' => __( 'Teléfono', 'booking-pro' ), 'value' => $customer['phone'] ),
				array( 'name' => __( 'Notas', 'booking-pro' ), 'value' => (string) $customer['notes'] ),
				array( 'name' => __( 'Consentimiento otorgado', 'booking-pro' ), 'value' => (string) $customer['consent_at'] ),
			),
		);
		$bookings = $plugin->bookings()->list_detailed( array( 'customer_id' => (int) $customer['id'], 'per_page' => 500 ) );
		foreach ( $bookings['items'] as $b ) {
			$data[] = array(
				'group_id'    => 'bkp_bookings',
				'group_label' => __( 'Reservas (Booking Pro)', 'booking-pro' ),
				'item_id'     => 'bkp-booking-' . $b['id'],
				'data'        => array(
					array( 'name' => __( 'Código', 'booking-pro' ), 'value' => $b['code'] ),
					array( 'name' => __( 'Servicio', 'booking-pro' ), 'value' => $b['service_name'] ),
					array( 'name' => __( 'Fecha (UTC)', 'booking-pro' ), 'value' => $b['start_at'] ),
					array( 'name' => __( 'Estado', 'booking-pro' ), 'value' => $b['status'] ),
					array( 'name' => __( 'Total', 'booking-pro' ), 'value' => (string) $b['total'] ),
					array( 'name' => __( 'Notas', 'booking-pro' ), 'value' => (string) $b['notes'] ),
				),
			);
		}
		return array( 'data' => $data, 'done' => true );
	}

	/** @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool} */
	public static function erase( string $email, int $page = 1 ): array {
		$plugin   = Plugin::instance();
		$customer = $plugin->customers()->find_by_email( $email );
		if ( ! $customer ) {
			return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
		}
		$ok = $plugin->customer_service()->anonymize( (int) $customer['id'] );
		return array(
			'items_removed'  => $ok,
			'items_retained' => $ok,
			'messages'       => $ok ? array( __( 'Se anonimizó al cliente. Las reservas y pagos se conservan sin datos personales por obligaciones contables y tributarias.', 'booking-pro' ) ) : array(),
			'done'           => true,
		);
	}

	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<h3>' . esc_html__( 'Reservas en línea', 'booking-pro' ) . '</h3>'
			. '<p>' . esc_html__( 'Cuando reservas una hora recopilamos tu nombre, correo, teléfono y, opcionalmente, tu RUT, además del historial de tus reservas y pagos. Usamos estos datos para gestionar tu cita, enviarte confirmaciones y recordatorios, y cumplir obligaciones legales. Los pagos con tarjeta se procesan en Webpay (Transbank): no almacenamos los datos completos de tu tarjeta. Si el negocio lo habilita, tus reservas pueden sincronizarse con Google Calendar y las videollamadas realizarse con Google Meet.', 'booking-pro' ) . '</p>'
			. '<p>' . esc_html__( 'Puedes solicitar acceso, rectificación o supresión de tus datos contactando al negocio.', 'booking-pro' ) . '</p>';
		wp_add_privacy_policy_content( 'Booking Pro', wp_kses_post( wpautop( $content, false ) ) );
	}
}
