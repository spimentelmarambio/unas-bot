<?php
/**
 * Clientes: validación, alta/actualización segura y anonimización.
 *
 * @package BookingPro
 */

namespace BookingPro\Customers;

use BookingPro\Core\Settings;
use BookingPro\Plugin;
use BookingPro\Support\Rut;

defined( 'ABSPATH' ) || exit;

final class CustomerService {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/** Normaliza teléfonos chilenos y deja el resto con solo dígitos y "+" inicial. */
	public static function normalize_phone( string $phone ): string {
		$phone = trim( $phone );
		$plus  = 0 === strpos( $phone, '+' );
		$n     = preg_replace( '/\D+/', '', $phone ) ?? '';
		if ( '' === $n ) {
			return '';
		}
		if ( ! $plus && preg_match( '/^9\d{8}$/', $n ) ) {
			return '+56' . $n;
		}
		if ( preg_match( '/^569\d{8}$/', $n ) ) {
			return '+' . $n;
		}
		return ( $plus ? '+' : '' ) . $n;
	}

	/**
	 * Valida y limpia los datos de un cliente.
	 *
	 * @param array<string,mixed> $in
	 * @param string              $source 'public' aplica las reglas del formulario; 'admin' es permisivo.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function clean( array $in, string $source ) {
		$public = 'public' === $source;
		$first  = sanitize_text_field( (string) ( $in['first_name'] ?? '' ) );
		$last   = sanitize_text_field( (string) ( $in['last_name'] ?? '' ) );
		$email  = strtolower( sanitize_email( (string) ( $in['email'] ?? '' ) ) );
		$phone  = self::normalize_phone( sanitize_text_field( (string) ( $in['phone'] ?? '' ) ) );
		$rut_in = trim( (string) ( $in['rut'] ?? '' ) );

		$err = static fn( string $code, string $msg ) => new \WP_Error( $code, $msg, array( 'status' => 400 ) );

		if ( '' === $first ) {
			return $err( 'bkp_customer_name', __( 'Ingresa el nombre.', 'booking-pro' ) );
		}
		if ( ( $public || '' !== $email ) && ! is_email( $email ) ) {
			return $err( 'bkp_customer_email', __( 'Ingresa un correo electrónico válido.', 'booking-pro' ) );
		}
		if ( '' === $email && '' === $phone ) {
			return $err( 'bkp_customer_contact', __( 'Ingresa al menos un correo o un teléfono.', 'booking-pro' ) );
		}
		if ( $public && Settings::bool( 'form.require_phone' ) && '' === $phone ) {
			return $err( 'bkp_customer_phone', __( 'Ingresa un teléfono de contacto.', 'booking-pro' ) );
		}
		if ( '' !== $phone && ( strlen( preg_replace( '/\D/', '', $phone ) ?? '' ) < 8 || strlen( $phone ) > 20 ) ) {
			return $err( 'bkp_customer_phone', __( 'El teléfono no es válido.', 'booking-pro' ) );
		}

		$rut = '';
		if ( '' !== $rut_in ) {
			if ( ! Rut::is_valid( $rut_in ) ) {
				return $err( 'bkp_customer_rut', __( 'El RUT no es válido. Revisa el dígito verificador.', 'booking-pro' ) );
			}
			$rut = Rut::normalize( $rut_in );
		} elseif ( $public && Settings::bool( 'form.ask_rut' ) && Settings::bool( 'form.require_rut' ) ) {
			return $err( 'bkp_customer_rut', __( 'Ingresa tu RUT.', 'booking-pro' ) );
		}

		return array(
			'first_name'        => $first,
			'last_name'         => $last,
			'email'             => $email,
			'phone'             => $phone,
			'rut'               => $rut,
			'notes'             => isset( $in['notes'] ) ? sanitize_textarea_field( (string) $in['notes'] ) : null,
			'tags'              => isset( $in['tags'] ) ? $this->clean_tags( $in['tags'] ) : null,
			'comm_email'        => isset( $in['comm_email'] ) ? (int) filter_var( $in['comm_email'], FILTER_VALIDATE_BOOLEAN ) : null,
			'comm_whatsapp'     => isset( $in['comm_whatsapp'] ) ? (int) filter_var( $in['comm_whatsapp'], FILTER_VALIDATE_BOOLEAN ) : null,
			'marketing_consent' => isset( $in['marketing_consent'] ) ? (int) filter_var( $in['marketing_consent'], FILTER_VALIDATE_BOOLEAN ) : null,
		);
	}

	/**
	 * @param mixed $tags
	 * @return string[]
	 */
	public function clean_tags( $tags ): array {
		$list = is_array( $tags ) ? $tags : explode( ',', (string) $tags );
		$out  = array();
		foreach ( $list as $t ) {
			$t = sanitize_text_field( (string) $t );
			if ( '' !== $t && mb_strlen( $t ) <= 40 ) {
				$out[ mb_strtolower( $t ) ] = $t;
			}
		}
		return array_slice( array_values( $out ), 0, 20 );
	}

	/**
	 * Crea o reutiliza un cliente.
	 *
	 * Seguridad: si la reserva viene del formulario público y el correo/RUT ya existe, SOLO se
	 * completan campos vacíos. Nunca se sobrescriben datos de un cliente existente con lo que
	 * escriba un tercero, y nunca se revela si el correo ya estaba registrado.
	 *
	 * @param array<string,mixed> $in
	 * @return int|\WP_Error ID del cliente.
	 */
	public function upsert( array $in, string $source, bool $consent = false ) {
		$data = $this->clean( $in, $source );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$repo     = $this->plugin->customers();
		$existing = '' !== $data['email'] ? $repo->find_by_email( $data['email'] ) : null;
		// El RUT solo sirve de respaldo para el personal (admin). En el formulario público el correo es la identidad:
		// vincular por RUT enviaría avisos al correo de otra persona si alguien escribe un RUT ajeno, y un cliente
		// que cambió de correo no recibiría los de su nueva reserva.
		if ( ! $existing && 'admin' === $source && '' !== $data['rut'] ) {
			$existing = $repo->find_by_rut( $data['rut'] );
		}

		$consent_cols = array();
		if ( $consent ) {
			$consent_cols = array(
				'consent_at'      => gmdate( 'Y-m-d H:i:s' ),
				'consent_version' => Settings::str( 'privacy.consent_version' ),
			);
		}

		if ( ! $existing ) {
			$row = array_filter( $data, static fn( $v ) => null !== $v );
			$row = array_merge(
				array(
					'tags'          => array(),
					'comm_email'    => 1,
					'comm_whatsapp' => '' !== $data['phone'] ? 1 : 0,
				),
				$row,
				$consent_cols
			);
			$id = $repo->insert( $row );
			return $id ? $id : new \WP_Error( 'bkp_db', __( 'No se pudo guardar al cliente.', 'booking-pro' ), array( 'status' => 500 ) );
		}

		$update = $consent_cols;
		foreach ( array( 'first_name', 'last_name', 'phone', 'rut', 'email' ) as $col ) {
			if ( '' === $data[ $col ] ) {
				continue;
			}
			if ( 'admin' === $source || '' === (string) $existing[ $col ] ) {
				$update[ $col ] = $data[ $col ];
			}
		}
		if ( 'admin' === $source ) {
			foreach ( array( 'notes', 'tags', 'comm_email', 'comm_whatsapp', 'marketing_consent' ) as $col ) {
				if ( null !== $data[ $col ] ) {
					$update[ $col ] = $data[ $col ];
				}
			}
		} elseif ( ! empty( $in['marketing_consent'] ) ) {
			$update['marketing_consent'] = 1;
		}
		if ( $update ) {
			$repo->update( (int) $existing['id'], $update );
		}
		return (int) $existing['id'];
	}

	/**
	 * Anonimiza a un cliente (derecho de supresión). Se conservan las reservas y pagos
	 * (obligaciones tributarias/contables), pero sin datos que identifiquen a la persona.
	 */
	public function anonymize( int $customer_id ): bool {
		$customer = $this->plugin->customers()->find( $customer_id );
		if ( ! $customer ) {
			return false;
		}
		$ok = $this->plugin->customers()->update(
			$customer_id,
			array(
				'first_name'        => __( 'Cliente', 'booking-pro' ),
				'last_name'         => __( 'eliminado', 'booking-pro' ),
				'rut'               => '',
				'email'             => '',
				'phone'             => '',
				'notes'             => null,
				'tags'              => array(),
				'comm_email'        => 0,
				'comm_whatsapp'     => 0,
				'marketing_consent' => 0,
				'anonymized'        => 1,
			)
		);
		if ( $ok ) {
			global $wpdb;
			$b = \BookingPro\Database\Schema::table( 'bookings' );
			$wpdb->query( $wpdb->prepare( "UPDATE {$b} SET notes = NULL, internal_notes = NULL, ga_client_id = '' WHERE customer_id = %d", $customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			do_action( 'bkp_customer_anonymized', $customer_id );
		}
		return $ok;
	}

	public function full_name( array $customer ): string {
		return trim( ( $customer['first_name'] ?? '' ) . ' ' . ( $customer['last_name'] ?? '' ) );
	}
}
