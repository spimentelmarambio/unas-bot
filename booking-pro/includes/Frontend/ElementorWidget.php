<?php
/**
 * Widget nativo de Elementor: inserta el formulario de reservas.
 * Se carga solo si Elementor está activo (ver Frontend::register_elementor_widget).
 *
 * @package BookingPro
 */

namespace BookingPro\Frontend;

defined( 'ABSPATH' ) || exit;

final class ElementorWidget extends \Elementor\Widget_Base {

	public function get_name(): string {
		return 'booking_pro';
	}

	public function get_title(): string {
		return esc_html__( 'Booking Pro · Reservas', 'booking-pro' );
	}

	public function get_icon(): string {
		return 'eicon-calendar';
	}

	public function get_categories(): array {
		return array( 'general' );
	}

	public function get_keywords(): array {
		return array( 'reservas', 'citas', 'agenda', 'booking', 'calendar' );
	}

	protected function register_controls(): void {
		$this->start_controls_section( 'section_content', array( 'label' => esc_html__( 'Formulario', 'booking-pro' ) ) );
		$this->add_control( 'branch', array( 'label' => esc_html__( 'ID de sucursal (opcional)', 'booking-pro' ), 'type' => \Elementor\Controls_Manager::NUMBER ) );
		$this->add_control( 'service', array( 'label' => esc_html__( 'ID de servicio (opcional)', 'booking-pro' ), 'type' => \Elementor\Controls_Manager::NUMBER ) );
		$this->add_control( 'professional', array( 'label' => esc_html__( 'ID de profesional (opcional)', 'booking-pro' ), 'type' => \Elementor\Controls_Manager::NUMBER ) );
		$this->add_control(
			'theme',
			array(
				'label'   => esc_html__( 'Tema', 'booking-pro' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => array( '' => esc_html__( 'Según ajustes', 'booking-pro' ), 'light' => esc_html__( 'Claro', 'booking-pro' ), 'dark' => esc_html__( 'Oscuro', 'booking-pro' ), 'auto' => esc_html__( 'Automático', 'booking-pro' ) ),
			)
		);
		$this->end_controls_section();
	}

	protected function render(): void {
		$s = $this->get_settings_for_display();
		echo Frontend::shortcode_booking( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML escapado dentro del shortcode.
			array(
				'branch'       => (string) ( $s['branch'] ?? '' ),
				'service'      => (string) ( $s['service'] ?? '' ),
				'professional' => (string) ( $s['professional'] ?? '' ),
				'theme'        => (string) ( $s['theme'] ?? '' ),
			)
		);
	}
}
