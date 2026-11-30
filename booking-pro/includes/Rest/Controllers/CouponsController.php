<?php
/**
 * Cupones y códigos promocionales.
 *
 * @package BookingPro
 */

namespace BookingPro\Rest\Controllers;

use BookingPro\Database\Repository;
use BookingPro\Rest\CrudController;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class CouponsController extends CrudController {

	protected function base(): string {
		return 'coupons';
	}

	protected function repo(): Repository {
		return $this->plugin()->repo( 'coupons' );
	}

	protected function cap(): string {
		return 'bkp_manage_coupons';
	}

	protected function object_type(): string {
		return 'coupon';
	}

	protected function search_cols(): array {
		return array( 'code', 'description' );
	}

	protected function default_order(): array {
		return array( 'id', 'DESC' );
	}

	protected function rules(): array {
		return array(
			'code'               => array( 'type' => 'str', 'max' => 60, 'required' => true, 'label' => __( 'El código', 'booking-pro' ) ),
			'description'        => array( 'type' => 'str', 'max' => 255, 'default' => '' ),
			'type'               => array( 'type' => 'enum', 'values' => array( 'percent', 'fixed' ), 'default' => 'percent' ),
			'value'              => array( 'type' => 'float', 'min' => 0, 'required' => true, 'label' => __( 'El valor del descuento', 'booking-pro' ) ),
			'max_discount'       => array( 'type' => 'float', 'null' => true, 'min' => 0, 'default' => null ),
			'min_amount'         => array( 'type' => 'float', 'min' => 0, 'default' => 0 ),
			'usage_limit'        => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'per_customer_limit' => array( 'type' => 'int', 'min' => 0, 'default' => 0 ),
			'service_ids'        => array( 'type' => 'int_list', 'default' => array() ),
			'status'             => array( 'type' => 'enum', 'values' => array( 'active', 'inactive' ), 'default' => 'active' ),
			'starts_at'          => array( 'type' => 'date', 'default' => null ),
			'ends_at'            => array( 'type' => 'date', 'default' => null ),
		);
	}

	protected function before_save( array $data, ?array $existing, \WP_REST_Request $req ) {
		if ( isset( $data['code'] ) ) {
			$code = strtoupper( preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $data['code'] ) ?? '' );
			if ( strlen( $code ) < 3 ) {
				return $this->invalid( array( 'code' => __( 'El código debe tener al menos 3 caracteres (letras, números, - o _).', 'booking-pro' ) ) );
			}
			$dup = $this->plugin()->repo( 'coupons' )->find_by_code( $code );
			if ( $dup && ( ! $existing || (int) $dup['id'] !== (int) $existing['id'] ) ) {
				return $this->invalid( array( 'code' => __( 'Ya existe un cupón con ese código.', 'booking-pro' ) ) );
			}
			$data['code'] = $code;
		}
		$type  = $data['type'] ?? $existing['type'] ?? 'percent';
		$value = $data['value'] ?? $existing['value'] ?? 0;
		if ( 'percent' === $type && $value > 100 ) {
			return $this->invalid( array( 'value' => __( 'El descuento porcentual no puede superar 100%.', 'booking-pro' ) ) );
		}
		// Las fechas se interpretan en la zona del sitio: inicio a las 00:00 y término al final del día.
		$tz = wp_timezone_string();
		if ( array_key_exists( 'starts_at', $data ) ) {
			$data['starts_at'] = $data['starts_at'] ? Tz::to_mysql( Tz::local_to_ts( $data['starts_at'], '00:00', $tz ) ) : null;
		}
		if ( array_key_exists( 'ends_at', $data ) ) {
			$data['ends_at'] = $data['ends_at'] ? Tz::to_mysql( Tz::local_to_ts( $data['ends_at'], '23:59:59', $tz ) ) : null;
		}
		return $data;
	}

	protected function present( array $row ): array {
		$tz               = wp_timezone_string();
		$row['starts_on'] = $row['starts_at'] ? Tz::format( Tz::from_mysql( $row['starts_at'] ), $tz, 'Y-m-d' ) : '';
		$row['ends_on']   = $row['ends_at'] ? Tz::format( Tz::from_mysql( $row['ends_at'] ), $tz, 'Y-m-d' ) : '';
		return $row;
	}

	protected function before_delete( array $row ) {
		if ( (int) $row['used_count'] > 0 ) {
			return new \WP_Error( 'bkp_in_use', __( 'Este cupón ya fue utilizado. Desactívalo en lugar de eliminarlo.', 'booking-pro' ), array( 'status' => 409 ) );
		}
		return true;
	}
}
