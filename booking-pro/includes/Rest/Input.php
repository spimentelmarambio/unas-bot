<?php
/**
 * Saneamiento y validación declarativa de entradas de la API.
 *
 * Reglas: campo => ['type' => str|text|int|float|bool|enum|color|email|tz|date|json_ids, 'required' => bool,
 *                   'max' => int, 'min' => num, 'values' => [...], 'default' => mixed, 'label' => string]
 *
 * @package BookingPro
 */

namespace BookingPro\Rest;

use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class Input {

	/**
	 * @param array<string,array<string,mixed>> $rules
	 * @param array<string,mixed>               $body
	 * @param bool                              $creating En creación se aplican defaults y obligatorios.
	 * @return array{0:array<string,mixed>,1:array<string,string>} [datos limpios, errores por campo]
	 */
	public static function clean( array $rules, array $body, bool $creating ): array {
		$out    = array();
		$errors = array();
		foreach ( $rules as $field => $rule ) {
			$label = (string) ( $rule['label'] ?? $field );
			if ( ! array_key_exists( $field, $body ) ) {
				if ( $creating ) {
					if ( ! empty( $rule['required'] ) ) {
						/* translators: %s: field label */
						$errors[ $field ] = sprintf( __( '%s es obligatorio.', 'booking-pro' ), $label );
					} elseif ( array_key_exists( 'default', $rule ) ) {
						$out[ $field ] = $rule['default'];
					}
				}
				continue;
			}
			$value = $body[ $field ];
			$clean = self::value( $rule, $value );
			if ( is_wp_error( $clean ) ) {
				$errors[ $field ] = $clean->get_error_message();
				continue;
			}
			if ( ! empty( $rule['required'] ) && ( '' === $clean || null === $clean ) ) {
				/* translators: %s: field label */
				$errors[ $field ] = sprintf( __( '%s es obligatorio.', 'booking-pro' ), $label );
				continue;
			}
			$out[ $field ] = $clean;
		}
		return array( $out, $errors );
	}

	/**
	 * @param array<string,mixed> $rule
	 * @param mixed               $v
	 * @return mixed|\WP_Error
	 */
	private static function value( array $rule, $v ) {
		$label = (string) ( $rule['label'] ?? '' );
		switch ( $rule['type'] ) {
			case 'str':
				$s = sanitize_text_field( is_scalar( $v ) ? (string) $v : '' );
				return mb_substr( $s, 0, (int) ( $rule['max'] ?? 190 ) );
			case 'text':
				return mb_substr( sanitize_textarea_field( is_scalar( $v ) ? (string) $v : '' ), 0, (int) ( $rule['max'] ?? 5000 ) );
			case 'int':
				if ( null === $v || '' === $v ) {
					return array_key_exists( 'null', $rule ) ? null : 0;
				}
				if ( ! is_numeric( $v ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'bkp_num', sprintf( __( '%s debe ser un número.', 'booking-pro' ), $label ) );
				}
				return (int) max( $rule['min'] ?? PHP_INT_MIN, min( $rule['max'] ?? PHP_INT_MAX, (int) $v ) );
			case 'float':
				if ( null === $v || '' === $v ) {
					return array_key_exists( 'null', $rule ) ? null : 0.0;
				}
				if ( ! is_numeric( $v ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'bkp_num', sprintf( __( '%s debe ser un número.', 'booking-pro' ), $label ) );
				}
				return (float) max( $rule['min'] ?? -INF, min( $rule['max'] ?? INF, (float) $v ) );
			case 'bool':
				return filter_var( $v, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0;
			case 'enum':
				return in_array( $v, $rule['values'], true ) ? $v : ( $rule['default'] ?? $rule['values'][0] );
			case 'color':
				$c = sanitize_hex_color( is_scalar( $v ) ? (string) $v : '' );
				return $c ? strtoupper( $c ) : ( $rule['default'] ?? '#14B8A6' );
			case 'email':
				$e = sanitize_email( is_scalar( $v ) ? (string) $v : '' );
				if ( '' !== $e && ! is_email( $e ) ) {
					return new \WP_Error( 'bkp_email', __( 'El correo no es válido.', 'booking-pro' ) );
				}
				return $e;
			case 'tz':
				$t = is_scalar( $v ) ? (string) $v : '';
				if ( '' !== $t && ! Tz::is_valid( $t ) ) {
					return new \WP_Error( 'bkp_tz', __( 'La zona horaria no es válida.', 'booking-pro' ) );
				}
				return $t;
			case 'date': // 'Y-m-d' o '' (vacío = null).
				$d = is_scalar( $v ) ? (string) $v : '';
				if ( '' === $d ) {
					return null;
				}
				return Tz::is_date( $d ) ? $d : new \WP_Error( 'bkp_date', __( 'La fecha no es válida.', 'booking-pro' ) );
			case 'int_list':
				return array_values( array_unique( array_filter( array_map( 'intval', (array) $v ) ) ) );
			case 'str_list':
				return array_values( array_unique( array_filter( array_map( static fn( $x ) => sanitize_text_field( (string) $x ), (array) $v ) ) ) );
		}
		return null;
	}

	/** Slug único-ish a partir de un nombre. */
	public static function slug( string $name ): string {
		return sanitize_title( remove_accents( $name ) );
	}
}
