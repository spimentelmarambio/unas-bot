<?php
/**
 * Módulo público: shortcodes, bloque de Gutenberg, endpoints de navegador (retorno de pago,
 * comprobante, .ics) y assets del widget.
 *
 * @package BookingPro
 */

namespace BookingPro\Frontend;

use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Integrations\Google\Analytics;
use BookingPro\Notifications\Ics;
use BookingPro\Payments\Receipt;
use BookingPro\Plugin;
use BookingPro\Rest\Controllers\PublicController;

defined( 'ABSPATH' ) || exit;

final class Frontend {

	private static bool $has_widget = false;

	public static function register(): void {
		add_shortcode( 'booking_pro', array( self::class, 'shortcode_booking' ) );
		add_shortcode( 'booking_pro_manage', array( self::class, 'shortcode_manage' ) );
		add_action( 'init', array( self::class, 'register_block' ) );
		add_filter( 'query_vars', static fn( array $v ): array => array_merge( $v, array( 'bkp_endpoint' ) ) );
		add_action( 'template_redirect', array( self::class, 'handle_endpoint' ), 0 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_assets' ) );
		add_action( 'wp_head', array( self::class, 'print_head' ), 1 );
		add_action( 'wp_body_open', array( self::class, 'print_body_open' ) );
		add_action( 'elementor/widgets/register', array( self::class, 'register_elementor_widget' ) );
		foreach ( array( 'save_post', 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, static function (): void { delete_transient( 'bkp_detected_page' ); } );
		}
	}

	/* ---------------------------------------------------------------------------------------
	 * URLs
	 * ------------------------------------------------------------------------------------ */

	/** Página donde vive el widget (para volver tras el pago). */
	public static function booking_page_url(): string {
		$id = self::booking_page_id();
		return $id ? (string) get_permalink( $id ) : home_url( '/' );
	}

	/**
	 * ID de la página con el formulario de reservas: la elegida en Ajustes o, si falta o está despublicada,
	 * la primera página publicada que contenga el shortcode/bloque. Devuelve 0 si no existe ninguna
	 * (el cliente que paga no puede volver a un sitio sin formulario: el dashboard lo avisa).
	 */
	public static function booking_page_id(): int {
		$id = (int) Settings::get( 'general.booking_page_id', 0 );
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return $id;
		}
		$cached = get_transient( 'bkp_detected_page' );
		if ( false !== $cached ) {
			$cached = (int) $cached;
			if ( 0 === $cached || 'publish' === get_post_status( $cached ) ) {
				return $cached;
			}
		}
		global $wpdb;
		$like_sc    = '%' . $wpdb->esc_like( '[booking_pro' ) . '%';
		$like_block = '%' . $wpdb->esc_like( 'wp:booking-pro/booking-form' ) . '%';
		$rows       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page','post') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY (post_type = 'page') DESC, ID ASC LIMIT 20",
				$like_sc,
				$like_block
			),
			ARRAY_A
		);
		$found = 0;
		foreach ( (array) $rows as $row ) {
			$content = (string) $row['post_content'];
			// Cuenta el formulario de reservas, no la página de gestión ([booking_pro_manage] o mode="manage").
			$is_form = has_block( 'booking-pro/booking-form', $content ) || ( has_shortcode( $content, 'booking_pro' ) && false === stripos( $content, 'mode="manage"' ) && false === stripos( $content, "mode='manage'" ) );
			if ( $is_form ) {
				$found = (int) $row['ID'];
				break;
			}
		}
		set_transient( 'bkp_detected_page', $found, HOUR_IN_SECONDS );
		return $found;
	}

	/** URL de confirmación/estado de una reserva (la muestra el propio widget). */
	public static function confirmation_url( array $booking, array $extra = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'bkp_booking' => $booking['code'],
					'bkp_k'       => Tokens::booking( $booking ),
				),
				$extra
			),
			self::booking_page_url()
		);
	}

	/* ---------------------------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------------------------ */

	public static function register_assets(): void {
		$ver = BKP_VERSION . '.' . ( file_exists( BKP_DIR . 'assets/build/public.js' ) ? filemtime( BKP_DIR . 'assets/build/public.js' ) : '0' );
		wp_register_script( 'bkp-public', BKP_URL . 'assets/build/public.js', array(), $ver, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_register_style( 'bkp-public', BKP_URL . 'assets/build/public.css', array(), $ver );
	}

	/** Encola el widget con su configuración inline. */
	private static function enqueue( string $mode ): void {
		self::$has_widget = true;
		wp_enqueue_script( 'bkp-public' );
		wp_enqueue_style( 'bkp-public' );
	}

	public static function print_head(): void {
		// Solo páginas con el widget (o todo el sitio si se configuró así); nunca en el admin.
		$force = self::page_has_widget();
		echo Analytics::head_snippet( $force ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- snippet construido con IDs validados por regex y esc_js/esc_attr.
	}

	public static function print_body_open(): void {
		echo Analytics::body_snippet( self::page_has_widget() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ID validado por regex y escapado.
	}

	private static function page_has_widget(): bool {
		if ( self::$has_widget ) {
			return true;
		}
		$post = get_post();
		return $post instanceof \WP_Post && ( has_shortcode( $post->post_content, 'booking_pro' ) || has_shortcode( $post->post_content, 'booking_pro_manage' ) || has_block( 'booking-pro/booking-form', $post ) );
	}

	/* ---------------------------------------------------------------------------------------
	 * Shortcodes / bloque
	 * ------------------------------------------------------------------------------------ */

	/**
	 * [booking_pro branch="1" service="2" professional="3" theme="light|dark|auto" primary="#0B2A5B"]
	 *
	 * @param array<string,string>|string $atts
	 */
	public static function shortcode_booking( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'branch'       => '',
				'service'      => '',
				'professional' => '',
				'category'     => '',
				'theme'        => '',
				'primary'      => '',
			),
			(array) $atts,
			'booking_pro'
		);
		return self::render( 'booking', $atts );
	}

	/** [booking_pro_manage]: portal para ver, reprogramar o cancelar una reserva. */
	public static function shortcode_manage( $atts = array() ): string {
		return self::render( 'manage', array() );
	}

	/** @param array<string,string> $atts */
	private static function render( string $mode, array $atts ): string {
		self::enqueue( $mode );
		$config = PublicController::config_data();
		$config = array_merge(
			$config,
			array(
				'mode'     => $mode,
				'preset'   => array(
					'branch'       => (int) ( $atts['branch'] ?? 0 ),
					'service'      => (int) ( $atts['service'] ?? 0 ),
					'professional' => (int) ( $atts['professional'] ?? 0 ),
					'category'     => (int) ( $atts['category'] ?? 0 ),
				),
				'api'      => esc_url_raw( rest_url( 'bkp/v1/public' ) ),
				'page_url' => self::booking_page_url(),
				'manage_url' => ( (int) Settings::get( 'general.manage_page_id', 0 ) && 'publish' === get_post_status( (int) Settings::get( 'general.manage_page_id', 0 ) ) ) ? (string) get_permalink( (int) Settings::get( 'general.manage_page_id', 0 ) ) : self::booking_page_url(),
				'analytics' => array(
					'ga4' => Analytics::valid_ga4( strtoupper( Settings::str( 'google.ga4_measurement_id' ) ) ),
					'gtm' => Analytics::valid_gtm( strtoupper( Settings::str( 'google.gtm_container_id' ) ) ),
				),
				'i18n'     => self::strings(),
			)
		);
		if ( ! empty( $atts['theme'] ) && in_array( $atts['theme'], array( 'light', 'dark', 'auto' ), true ) ) {
			$config['settings']['form.theme'] = $atts['theme'];
		}
		if ( ! empty( $atts['primary'] ) && sanitize_hex_color( $atts['primary'] ) ) {
			$config['settings']['form.primary_color'] = sanitize_hex_color( $atts['primary'] );
		}
		// JSON embebido de forma segura (sin permitir cerrar la etiqueta <script>).
		$json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
		return sprintf(
			'<div class="bkp-root" data-bkp-mode="%1$s"><noscript>%2$s</noscript><script type="application/json" class="bkp-config">%3$s</script></div>',
			esc_attr( $mode ),
			esc_html__( 'Activa JavaScript para reservar en línea.', 'booking-pro' ),
			$json // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON con flags HEX_*.
		);
	}

	/** Textos de la interfaz pública (traducibles). @return array<string,string> */
	private static function strings(): array {
		return array(
			'next'            => __( 'Continuar', 'booking-pro' ),
			'back'            => __( 'Volver', 'booking-pro' ),
			'step_branch'     => __( 'Sucursal', 'booking-pro' ),
			'step_service'    => __( 'Servicio', 'booking-pro' ),
			'step_pro'        => __( 'Profesional', 'booking-pro' ),
			'step_date'       => __( 'Fecha y hora', 'booking-pro' ),
			'step_details'    => __( 'Tus datos', 'booking-pro' ),
			'step_pay'        => __( 'Confirmación', 'booking-pro' ),
			'any_pro'         => __( 'Cualquier profesional', 'booking-pro' ),
			'any_pro_desc'    => __( 'Te asignamos a quien tenga disponibilidad.', 'booking-pro' ),
			'minutes'         => __( 'min', 'booking-pro' ),
			'free'            => __( 'Gratis', 'booking-pro' ),
			'online'          => __( 'Online', 'booking-pro' ),
			'no_slots'        => __( 'No hay horarios disponibles este día.', 'booking-pro' ),
			'loading'         => __( 'Cargando…', 'booking-pro' ),
			'morning'         => __( 'Mañana', 'booking-pro' ),
			'afternoon'       => __( 'Tarde', 'booking-pro' ),
			'evening'         => __( 'Noche', 'booking-pro' ),
			'spots_left'      => __( 'cupos', 'booking-pro' ),
			'first_name'      => __( 'Nombre', 'booking-pro' ),
			'last_name'       => __( 'Apellido', 'booking-pro' ),
			'email'           => __( 'Correo electrónico', 'booking-pro' ),
			'phone'           => __( 'Teléfono', 'booking-pro' ),
			'rut'             => __( 'RUT', 'booking-pro' ),
			'notes'           => __( 'Comentarios (opcional)', 'booking-pro' ),
			'coupon'          => __( 'Cupón de descuento', 'booking-pro' ),
			'apply'           => __( 'Aplicar', 'booking-pro' ),
			'confirm'         => __( 'Confirmar reserva', 'booking-pro' ),
			'pay_and_confirm' => __( 'Pagar y confirmar', 'booking-pro' ),
			'summary'         => __( 'Resumen', 'booking-pro' ),
			'total'           => __( 'Total', 'booking-pro' ),
			'discount'        => __( 'Descuento', 'booking-pro' ),
			'pay_now'         => __( 'Pagar ahora', 'booking-pro' ),
			'pay_deposit'     => __( 'Pagar abono', 'booking-pro' ),
			'pay_full'        => __( 'Pagar el total', 'booking-pro' ),
			'pay_later'       => __( 'Pagar en el local', 'booking-pro' ),
			'balance'         => __( 'Saldo en el local', 'booking-pro' ),
			'people'          => __( 'Personas', 'booking-pro' ),
			'waitlist'        => __( 'Avísame si se libera un horario', 'booking-pro' ),
			'waitlist_ok'     => __( '¡Listo! Te avisaremos por correo si se libera un horario.', 'booking-pro' ),
			'directions'      => __( 'Cómo llegar', 'booking-pro' ),
			'add_calendar'    => __( 'Agregar al calendario', 'booking-pro' ),
			'receipt'         => __( 'Ver comprobante', 'booking-pro' ),
			'manage'          => __( 'Gestionar reserva', 'booking-pro' ),
			'cancel_booking'  => __( 'Cancelar reserva', 'booking-pro' ),
			'reschedule'      => __( 'Cambiar fecha u hora', 'booking-pro' ),
			'retry_pay'       => __( 'Reintentar pago', 'booking-pro' ),
			'join_meet'       => __( 'Unirme a la videollamada', 'booking-pro' ),
			'lookup_title'    => __( 'Encuentra tu reserva', 'booking-pro' ),
			'booking_code'    => __( 'Código de reserva', 'booking-pro' ),
			'find'            => __( 'Buscar', 'booking-pro' ),
			'test_mode'       => __( 'Modo de pruebas: no se cobrará dinero real.', 'booking-pro' ),
			'privacy'         => __( 'política de privacidad', 'booking-pro' ),
			'terms'           => __( 'términos y condiciones', 'booking-pro' ),
			'marketing'       => __( 'Quiero recibir novedades y promociones (opcional).', 'booking-pro' ),
		);
	}

	public static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'bkp-block-editor',
			BKP_URL . 'blocks/booking-form/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
			BKP_VERSION,
			true
		);
		register_block_type(
			BKP_DIR . 'blocks/booking-form',
			array(
				'render_callback' => static function ( array $attrs ): string {
					return self::render(
						'booking',
						array(
							'branch'       => (string) ( $attrs['branchId'] ?? '' ),
							'service'      => (string) ( $attrs['serviceId'] ?? '' ),
							'professional' => (string) ( $attrs['professionalId'] ?? '' ),
							'theme'        => (string) ( $attrs['theme'] ?? '' ),
						)
					);
				},
			)
		);
	}

	public static function register_elementor_widget( $widgets_manager ): void {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		require_once BKP_DIR . 'includes/Frontend/ElementorWidget.php';
		$widgets_manager->register( new ElementorWidget() );
	}

	/* ---------------------------------------------------------------------------------------
	 * Endpoints de navegador
	 * ------------------------------------------------------------------------------------ */

	public static function handle_endpoint(): void {
		$endpoint = sanitize_key( (string) get_query_var( 'bkp_endpoint' ) );
		if ( '' === $endpoint ) {
			return;
		}
		nocache_headers();
		status_header( 200 ); // WP puede haber marcado 404 al no encontrar una entrada; cada endpoint fija luego su propio estado.
		switch ( $endpoint ) {
			case 'webpay_return':
				self::endpoint_payment_return( 'webpay' );
				break;
			case 'receipt':
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- acceso por token HMAC del comprobante.
				$id  = isset( $_GET['bkp_p'] ) ? absint( $_GET['bkp_p'] ) : 0;
				$key = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';
				// phpcs:enable
				if ( ! Receipt::output( $id, $key ) ) {
					self::die_page( __( 'El comprobante no existe o el enlace no es válido.', 'booking-pro' ), 404 );
				}
				break;
			case 'ics':
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- acceso por token HMAC de la reserva.
				$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
				$key  = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';
				// phpcs:enable
				$b = Plugin::instance()->bookings()->find_by_code( $code );
				if ( ! $b || ! Tokens::booking_ok( $b, $key ) ) {
					self::die_page( __( 'La reserva no existe o el enlace no es válido.', 'booking-pro' ), 404 );
				}
				header( 'Content-Type: text/calendar; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="reserva-' . preg_replace( '/[^A-Za-z0-9]/', '', (string) $b['code'] ) . '.ics"' );
				echo Ics::generate( Plugin::instance()->bookings()->with_ts( $b ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- iCalendar con escape propio, no HTML.
				exit;
			default:
				self::die_page( __( 'Página no encontrada.', 'booking-pro' ), 404 );
		}
	}

	/** Retorno del cliente desde la pasarela: confirma en servidor y redirige a la página de estado. */
	private static function endpoint_payment_return( string $gateway ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- el origen es la pasarela; la seguridad la da la confirmación servidor-a-servidor.
		$request = array();
		foreach ( array_merge( $_GET, $_POST ) as $k => $v ) {
			if ( is_string( $k ) && is_scalar( $v ) ) {
				$request[ $k ] = sanitize_text_field( wp_unslash( (string) $v ) );
			}
		}
		// phpcs:enable
		$result = Plugin::instance()->payment_service()->handle_return( $gateway, $request );
		$booking = $result['booking'];
		if ( ! $booking ) {
			self::die_page( $result['message'] ?: __( 'No pudimos procesar el retorno del pago.', 'booking-pro' ), 400 );
		}
		wp_safe_redirect( self::confirmation_url( $booking, array( 'bkp_pay' => $result['result'] ) ) );
		exit;
	}

	private static function die_page( string $message, int $status ): void {
		status_header( $status );
		wp_die( esc_html( $message ), esc_html( get_bloginfo( 'name' ) ), array( 'response' => $status, 'back_link' => true ) );
	}
}
