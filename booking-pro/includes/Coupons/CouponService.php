<?php
/**
 * Cupones y códigos promocionales: validación y cálculo de descuento (siempre en servidor).
 *
 * @package BookingPro
 */

namespace BookingPro\Coupons;

use BookingPro\Plugin;
use BookingPro\Support\Money;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class CouponService {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * @param array<string,mixed> $service
	 * @return array{coupon:array<string,mixed>,discount:float}|\WP_Error
	 */
	public function validate( string $code, array $service, float $subtotal, string $email = '' ) {
		$repo   = $this->plugin->repo( 'coupons' );
		$coupon = $repo->find_by_code( $code );
		$err    = static fn( string $msg ) => new \WP_Error( 'bkp_coupon', $msg, array( 'status' => 400 ) );

		// Mensaje genérico para no permitir enumerar cupones.
		if ( ! $coupon || 'active' !== $coupon['status'] ) {
			return $err( __( 'El cupón no es válido.', 'booking-pro' ) );
		}
		$now = time();
		if ( $coupon['starts_at'] && Tz::from_mysql( $coupon['starts_at'] ) > $now ) {
			return $err( __( 'El cupón aún no está vigente.', 'booking-pro' ) );
		}
		if ( $coupon['ends_at'] && Tz::from_mysql( $coupon['ends_at'] ) < $now ) {
			return $err( __( 'El cupón ya expiró.', 'booking-pro' ) );
		}
		if ( $coupon['service_ids'] && ! in_array( (int) $service['id'], array_map( 'intval', $coupon['service_ids'] ), true ) ) {
			return $err( __( 'El cupón no aplica a este servicio.', 'booking-pro' ) );
		}
		if ( $subtotal < (float) $coupon['min_amount'] ) {
			return $err(
				sprintf(
					/* translators: %s: formatted amount */
					__( 'El cupón requiere un monto mínimo de %s.', 'booking-pro' ),
					Money::format( (float) $coupon['min_amount'], (string) $service['currency'] )
				)
			);
		}
		if ( (int) $coupon['usage_limit'] > 0 && (int) $coupon['used_count'] >= (int) $coupon['usage_limit'] ) {
			return $err( __( 'El cupón ya alcanzó su límite de usos.', 'booking-pro' ) );
		}
		if ( (int) $coupon['per_customer_limit'] > 0 && '' !== $email ) {
			$customer = $this->plugin->customers()->find_by_email( $email );
			if ( $customer && $repo->customer_uses( (int) $coupon['id'], (int) $customer['id'] ) >= (int) $coupon['per_customer_limit'] ) {
				return $err( __( 'Ya usaste este cupón el máximo de veces permitido.', 'booking-pro' ) );
			}
		}

		$discount = Money::round(
			Money::discount( $subtotal, (string) $coupon['type'], (float) $coupon['value'], null !== $coupon['max_discount'] ? (float) $coupon['max_discount'] : null ),
			(string) $service['currency']
		);
		return array(
			'coupon'   => $coupon,
			'discount' => $discount,
		);
	}
}
