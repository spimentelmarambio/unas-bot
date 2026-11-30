<?php
/**
 * Ajustes del plugin: esquema tipado, saneamiento, secretos cifrados.
 *
 * Almacenamiento plano en una sola opción (`bkp_settings`), claves con puntos
 * ("payments.mode"). Los campos marcados `secret` se guardan cifrados y nunca
 * se devuelven a la UI; cualquier clave puede fijarse por constante en
 * wp-config.php (BKP_PAYMENTS_MODE, BKP_PAYMENTS_WEBPAY_API_SECRET…), que
 * tiene prioridad y bloquea la edición desde el panel.
 *
 * @package BookingPro
 */

namespace BookingPro\Core;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'bkp_settings';

	/** @var array<string,mixed>|null */
	private static ?array $cache = null;

	/**
	 * Esquema: clave => [type, default, ...restricciones].
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema(): array {
		static $schema = null;
		if ( null !== $schema ) {
			return $schema;
		}
		$schema = array(
			// Negocio.
			'business.name'        => array( 'type' => 'string', 'default' => '' ),
			'business.legal_name'  => array( 'type' => 'string', 'default' => '' ),
			'business.tax_id'      => array( 'type' => 'string', 'default' => '' ),
			'business.email'       => array( 'type' => 'email', 'default' => '' ),
			'business.phone'       => array( 'type' => 'string', 'default' => '' ),
			'business.address'     => array( 'type' => 'string', 'default' => '' ),
			'business.logo_id'     => array( 'type' => 'int', 'default' => 0, 'min' => 0 ),
			'business.industry'    => array( 'type' => 'string', 'default' => '' ),

			// General.
			'general.currency'            => array( 'type' => 'enum', 'default' => 'CLP', 'enum' => array( 'CLP', 'USD', 'EUR' ) ),
			'general.slot_interval'       => array( 'type' => 'int', 'default' => 15, 'min' => 5, 'max' => 240 ),
			'general.min_notice_hours'    => array( 'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 24 * 60 ),
			'general.max_advance_days'    => array( 'type' => 'int', 'default' => 90, 'min' => 1, 'max' => 730 ),
			'general.hold_minutes'        => array( 'type' => 'int', 'default' => 15, 'min' => 5, 'max' => 120 ),
			'general.auto_confirm'        => array( 'type' => 'bool', 'default' => true ),
			'general.assignment'          => array( 'type' => 'enum', 'default' => 'least_busy', 'enum' => array( 'least_busy', 'round_robin', 'first' ) ),
			'general.booking_page_id'     => array( 'type' => 'int', 'default' => 0, 'min' => 0 ),
			'general.manage_page_id'      => array( 'type' => 'int', 'default' => 0, 'min' => 0 ),

			// Política de cancelación.
			'policy.allow_cancel'         => array( 'type' => 'bool', 'default' => true ),
			'policy.allow_reschedule'     => array( 'type' => 'bool', 'default' => true ),
			'policy.cancel_hours'         => array( 'type' => 'int', 'default' => 24, 'min' => 0, 'max' => 24 * 30 ),
			'policy.reschedule_hours'     => array( 'type' => 'int', 'default' => 24, 'min' => 0, 'max' => 24 * 30 ),
			'policy.refund_mode'          => array( 'type' => 'enum', 'default' => 'manual', 'enum' => array( 'auto', 'manual', 'none' ) ),
			'policy.text'                 => array( 'type' => 'text', 'default' => '' ),

			// Pagos.
			'payments.mode'               => array( 'type' => 'enum', 'default' => 'none', 'enum' => array( 'none', 'optional', 'required' ) ),
			'payments.deposit_type'       => array( 'type' => 'enum', 'default' => 'none', 'enum' => array( 'none', 'percent', 'fixed' ) ),
			'payments.deposit_value'      => array( 'type' => 'float', 'default' => 0.0, 'min' => 0 ),
			'payments.allow_full'         => array( 'type' => 'bool', 'default' => true ),
			'payments.gateway'            => array( 'type' => 'enum', 'default' => 'webpay', 'enum' => array( 'webpay' ) ),
			'payments.webpay_env'         => array( 'type' => 'enum', 'default' => 'integration', 'enum' => array( 'integration', 'production' ) ),
			'payments.webpay_commerce_code' => array( 'type' => 'string', 'default' => '' ),
			'payments.webpay_api_secret'  => array( 'type' => 'string', 'default' => '', 'secret' => true ),

			// Formulario público.
			'form.ask_rut'                => array( 'type' => 'bool', 'default' => true ),
			'form.require_rut'            => array( 'type' => 'bool', 'default' => false ),
			'form.require_phone'          => array( 'type' => 'bool', 'default' => true ),
			'form.show_notes'             => array( 'type' => 'bool', 'default' => true ),
			'form.show_prices'            => array( 'type' => 'bool', 'default' => true ),
			'form.show_photos'            => array( 'type' => 'bool', 'default' => true ),
			'form.show_professional_step' => array( 'type' => 'bool', 'default' => true ),
			'form.allow_any_professional' => array( 'type' => 'bool', 'default' => true ),
			'form.primary_color'          => array( 'type' => 'color', 'default' => '#0B2A5B' ),
			'form.accent_color'           => array( 'type' => 'color', 'default' => '#14B8A6' ),
			'form.radius'                 => array( 'type' => 'int', 'default' => 14, 'min' => 0, 'max' => 28 ),
			'form.theme'                  => array( 'type' => 'enum', 'default' => 'light', 'enum' => array( 'light', 'dark', 'auto' ) ),
			'form.title'                  => array( 'type' => 'string', 'default' => 'Reserva tu hora' ),
			'form.subtitle'               => array( 'type' => 'string', 'default' => 'Elige servicio, profesional y horario en menos de un minuto.' ),
			'form.success_message'        => array( 'type' => 'text', 'default' => '' ),
			'form.consent_text'           => array( 'type' => 'text', 'default' => 'Acepto el tratamiento de mis datos personales para gestionar mi reserva.' ),
			'form.privacy_url'            => array( 'type' => 'url', 'default' => '' ),
			'form.terms_url'              => array( 'type' => 'url', 'default' => '' ),

			// Notificaciones.
			'notifications.from_name'     => array( 'type' => 'string', 'default' => '' ),
			'notifications.from_email'    => array( 'type' => 'email', 'default' => '' ),
			'notifications.reply_to'      => array( 'type' => 'email', 'default' => '' ),
			'notifications.admin_email'   => array( 'type' => 'email', 'default' => '' ),
			'notifications.notify_admin'  => array( 'type' => 'bool', 'default' => true ),
			'notifications.notify_professional' => array( 'type' => 'bool', 'default' => true ),
			'notifications.reminders'     => array( 'type' => 'int_list', 'default' => array( 24 ), 'min' => 1, 'max' => 24 * 14 ),
			'notifications.footer'        => array( 'type' => 'text', 'default' => '' ),

			// WhatsApp Cloud API.
			'whatsapp.enabled'            => array( 'type' => 'bool', 'default' => false ),
			'whatsapp.phone_number_id'    => array( 'type' => 'string', 'default' => '' ),
			'whatsapp.access_token'       => array( 'type' => 'string', 'default' => '', 'secret' => true ),
			'whatsapp.app_secret'         => array( 'type' => 'string', 'default' => '', 'secret' => true ),
			'whatsapp.verify_token'       => array( 'type' => 'string', 'default' => '', 'secret' => true ),
			'whatsapp.template_confirmation' => array( 'type' => 'string', 'default' => '' ),
			'whatsapp.template_reminder'  => array( 'type' => 'string', 'default' => '' ),
			'whatsapp.template_lang'      => array( 'type' => 'string', 'default' => 'es_CL' ),

			// Google.
			'google.client_id'            => array( 'type' => 'string', 'default' => '' ),
			'google.client_secret'        => array( 'type' => 'string', 'default' => '', 'secret' => true ),
			'google.maps_api_key'         => array( 'type' => 'string', 'default' => '' ),
			'google.ga4_measurement_id'   => array( 'type' => 'string', 'default' => '' ),
			'google.ga4_api_secret'       => array( 'type' => 'string', 'default' => '', 'secret' => true ),
			'google.gtm_container_id'     => array( 'type' => 'string', 'default' => '' ),
			'google.analytics_mode'       => array( 'type' => 'enum', 'default' => 'booking_pages', 'enum' => array( 'off', 'booking_pages', 'sitewide' ) ),
			'google.meet_enabled'         => array( 'type' => 'bool', 'default' => true ),
			'google.busy_check'           => array( 'type' => 'bool', 'default' => true ),
			'google.pull_sync'            => array( 'type' => 'bool', 'default' => true ),
			'google.pull_on_delete'       => array( 'type' => 'enum', 'default' => 'alert', 'enum' => array( 'ignore', 'alert', 'cancel' ) ),
			'google.place_id'             => array( 'type' => 'string', 'default' => '' ),
			'google.review_url'           => array( 'type' => 'url', 'default' => '' ),

			// Privacidad.
			'privacy.consent_version'     => array( 'type' => 'string', 'default' => '1' ),
			'privacy.keep_data_on_uninstall' => array( 'type' => 'bool', 'default' => true ),

			// Estado del asistente.
			'setup.completed'             => array( 'type' => 'bool', 'default' => false ),
			'setup.dismissed'             => array( 'type' => 'bool', 'default' => false ),
			'setup.steps_done'            => array( 'type' => 'string_list', 'default' => array() ),
		);
		return $schema;
	}

	/** Nombre de la constante que puede fijar una clave. */
	public static function constant_name( string $key ): string {
		return 'BKP_' . strtoupper( str_replace( '.', '_', $key ) );
	}

	public static function is_locked( string $key ): bool {
		return defined( self::constant_name( $key ) );
	}

	/** @return array<string,mixed> Valores crudos (secretos aún cifrados). */
	private static function stored(): array {
		if ( null === self::$cache ) {
			$opt         = get_option( self::OPTION, array() );
			self::$cache = is_array( $opt ) ? $opt : array();
		}
		return self::$cache;
	}

	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Valor de un ajuste. Los secretos se devuelven descifrados (solo uso en servidor).
	 *
	 * @param mixed $fallback Valor si la clave no existe en el esquema.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$schema = self::schema();
		if ( ! isset( $schema[ $key ] ) ) {
			return $fallback;
		}
		$def = $schema[ $key ];

		if ( self::is_locked( $key ) ) {
			return self::coerce( $def, constant( self::constant_name( $key ) ) );
		}

		$stored = self::stored();
		if ( array_key_exists( $key, $stored ) ) {
			$value = $stored[ $key ];
			if ( ! empty( $def['secret'] ) ) {
				return is_string( $value ) ? Crypto::decrypt( $value ) : '';
			}
			return self::coerce( $def, $value );
		}

		return self::default_for( $key );
	}

	/** Default dinámico para algunos campos que dependen del sitio. */
	private static function default_for( string $key ) {
		$def = self::schema()[ $key ]['default'];
		if ( '' !== $def && ! is_null( $def ) ) {
			return $def;
		}
		switch ( $key ) {
			case 'business.name':
				return get_bloginfo( 'name' );
			case 'business.email':
			case 'notifications.admin_email':
			case 'notifications.from_email':
				return get_option( 'admin_email' );
			case 'notifications.from_name':
				return self::get( 'business.name' );
		}
		return $def;
	}

	public static function bool( string $key ): bool {
		return (bool) self::get( $key, false );
	}

	public static function int( string $key ): int {
		return (int) self::get( $key, 0 );
	}

	public static function str( string $key ): string {
		return (string) self::get( $key, '' );
	}

	/**
	 * Todos los ajustes aptos para la UI (sin secretos).
	 *
	 * @return array{values:array<string,mixed>,secrets:array<string,array{set:bool,hint:string}>,locked:string[]}
	 */
	public static function for_admin(): array {
		$values  = array();
		$secrets = array();
		$locked  = array();
		foreach ( self::schema() as $key => $def ) {
			if ( self::is_locked( $key ) ) {
				$locked[] = $key;
			}
			$val = self::get( $key );
			if ( ! empty( $def['secret'] ) ) {
				$secrets[ $key ] = array(
					'set'  => '' !== (string) $val,
					'hint' => Crypto::hint( (string) $val ),
				);
				$values[ $key ]  = '';
				continue;
			}
			$values[ $key ] = $val;
		}
		return array(
			'values'  => $values,
			'secrets' => $secrets,
			'locked'  => $locked,
		);
	}

	/**
	 * Valores seguros para el frontend público (colores, textos, flags). Sin secretos.
	 *
	 * @return array<string,mixed>
	 */
	public static function for_public(): array {
		$keys = array(
			'business.name', 'business.phone', 'business.email', 'business.address', 'general.currency',
			'form.ask_rut', 'form.require_rut', 'form.require_phone', 'form.show_notes', 'form.show_prices', 'form.show_photos',
			'form.show_professional_step', 'form.allow_any_professional', 'form.primary_color', 'form.accent_color', 'form.radius',
			'form.theme', 'form.title', 'form.subtitle', 'form.success_message', 'form.consent_text', 'form.privacy_url', 'form.terms_url',
			'policy.allow_cancel', 'policy.allow_reschedule', 'policy.cancel_hours', 'policy.reschedule_hours', 'policy.text',
			'payments.mode', 'payments.deposit_type', 'payments.deposit_value', 'payments.allow_full',
		);
		$out  = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = self::get( $key );
		}
		return $out;
	}

	/**
	 * Aplica un parche de ajustes. Ignora claves desconocidas o bloqueadas.
	 *
	 * Secretos: valor no vacío = reemplazar; '' o null = conservar; "__clear__" = borrar.
	 *
	 * @param array<string,mixed> $patch
	 * @return string[] Claves modificadas.
	 */
	public static function patch( array $patch ): array {
		$schema  = self::schema();
		$stored  = self::stored();
		$changed = array();

		foreach ( $patch as $key => $value ) {
			if ( ! isset( $schema[ $key ] ) || self::is_locked( $key ) ) {
				continue;
			}
			$def = $schema[ $key ];

			if ( ! empty( $def['secret'] ) ) {
				if ( '__clear__' === $value ) {
					unset( $stored[ $key ] );
					$changed[] = $key;
				} elseif ( is_string( $value ) && '' !== trim( $value ) ) {
					$stored[ $key ] = Crypto::encrypt( trim( $value ) );
					$changed[]      = $key;
				}
				continue;
			}

			$clean = self::coerce( $def, $value );
			if ( ! array_key_exists( $key, $stored ) || $stored[ $key ] !== $clean ) {
				$stored[ $key ] = $clean;
				$changed[]      = $key;
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $stored, true );
			self::$cache = $stored;
			do_action( 'bkp_settings_updated', $changed );
		}
		return $changed;
	}

	/**
	 * Sanea/convierte un valor según su definición.
	 *
	 * @param array<string,mixed> $def
	 * @param mixed               $value
	 * @return mixed
	 */
	private static function coerce( array $def, $value ) {
		switch ( $def['type'] ) {
			case 'bool':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			case 'int':
				$n = (int) $value;
				if ( isset( $def['min'] ) ) {
					$n = max( (int) $def['min'], $n );
				}
				if ( isset( $def['max'] ) ) {
					$n = min( (int) $def['max'], $n );
				}
				return $n;
			case 'float':
				$n = (float) $value;
				if ( isset( $def['min'] ) ) {
					$n = max( (float) $def['min'], $n );
				}
				if ( isset( $def['max'] ) ) {
					$n = min( (float) $def['max'], $n );
				}
				return $n;
			case 'enum':
				return in_array( $value, $def['enum'], true ) ? $value : $def['default'];
			case 'email':
				$e = sanitize_email( (string) $value );
				return is_email( $e ) ? $e : '';
			case 'url':
				return esc_url_raw( (string) $value );
			case 'color':
				$c = sanitize_hex_color( (string) $value );
				return $c ? strtoupper( $c ) : $def['default'];
			case 'text':
				return sanitize_textarea_field( (string) $value );
			case 'int_list':
				$list = is_array( $value ) ? $value : preg_split( '/[\s,;]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
				$out  = array();
				foreach ( (array) $list as $n ) {
					$n = (int) $n;
					if ( $n >= ( $def['min'] ?? 0 ) && $n <= ( $def['max'] ?? PHP_INT_MAX ) ) {
						$out[] = $n;
					}
				}
				$out = array_values( array_unique( $out ) );
				rsort( $out );
				return $out;
			case 'string_list':
				return array_values( array_unique( array_map( 'sanitize_key', array_filter( (array) $value, 'is_string' ) ) ) );
			case 'string':
			default:
				return sanitize_text_field( (string) $value );
		}
	}
}
