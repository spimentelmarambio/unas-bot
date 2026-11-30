<?php
/**
 * Precios, descuentos y condiciones de pago de una reserva. Todo se calcula en el servidor.
 *
 * @package BookingPro
 */

namespace BookingPro\Booking;

use BookingPro\Core\Settings;
use BookingPro\Support\Money;

defined( 'ABSPATH' ) || exit;

final class Pricing {

	/** Precio unitario efectivo (override del profesional > precio del servicio). */
	public static function unit_price( array $service, ?float $pro_override ): float {
		return null !== $pro_override ? $pro_override : (float) $service['price'];
	}

	/**
	 * Condiciones de pago para un total dado.
	 *
	 * @return array{mode:string,total:float,deposit:float,can_deposit:bool,allow_full:bool,currency:string}
	 */
	public static function terms( array $service, float $total ): array {
		$currency = (string) ( $service['currency'] ?: Settings::str( 'general.currency' ) );
		$mode     = 'inherit' === $service['payment_mode'] ? Settings::str( 'payments.mode' ) : (string) $service['payment_mode'];
		if ( ! in_array( $mode, array( 'none', 'optional', 'required' ), true ) || $total <= 0 ) {
			$mode = 'none';
		}

		if ( 'inherit' === $service['deposit_type'] ) {
			$type  = Settings::str( 'payments.deposit_type' );
			$value = (float) Settings::get( 'payments.deposit_value', 0 );
		} else {
			$type  = (string) $service['deposit_type'];
			$value = (float) $service['deposit_value'];
		}

		$deposit = 0.0;
		if ( 'percent' === $type && $value > 0 ) {
			$deposit = Money::round( $total * min( 100.0, $value ) / 100, $currency );
		} elseif ( 'fixed' === $type && $value > 0 ) {
			$deposit = Money::round( min( $value, $total ), $currency );
		}
		$can_deposit = $deposit > 0 && $deposit < $total;

		return array(
			'mode'        => $mode,
			'total'       => $total,
			'deposit'     => $can_deposit ? $deposit : 0.0,
			'can_deposit' => $can_deposit,
			'allow_full'  => ! $can_deposit || Settings::bool( 'payments.allow_full' ),
			'currency'    => $currency,
		);
	}

	/**
	 * Resuelve cuánto se cobra ahora según la opción elegida por el cliente.
	 *
	 * @return array{amount:float,option:string}|\WP_Error Monto 0 = no se cobra en línea.
	 */
	public static function amount_due_now( array $terms, string $option ) {
		if ( 'none' === $terms['mode'] ) {
			return array( 'amount' => 0.0, 'option' => 'later' );
		}
		if ( 'optional' === $terms['mode'] && ( '' === $option || 'later' === $option ) ) {
			return array( 'amount' => 0.0, 'option' => 'later' );
		}
		if ( 'required' === $terms['mode'] && 'later' === $option ) {
			return new \WP_Error( 'bkp_payment_required', __( 'Este servicio requiere pago en línea para confirmar la reserva.', 'booking-pro' ), array( 'status' => 400 ) );
		}
		if ( '' === $option ) {
			$option = $terms['can_deposit'] ? 'deposit' : 'full';
		}
		if ( 'deposit' === $option ) {
			if ( ! $terms['can_deposit'] ) {
				$option = 'full';
			} else {
				return array( 'amount' => (float) $terms['deposit'], 'option' => 'deposit' );
			}
		}
		if ( 'full' === $option ) {
			if ( ! $terms['allow_full'] ) {
				return array( 'amount' => (float) $terms['deposit'], 'option' => 'deposit' );
			}
			return array( 'amount' => (float) $terms['total'], 'option' => 'full' );
		}
		return new \WP_Error( 'bkp_payment_option', __( 'Opción de pago inválida.', 'booking-pro' ), array( 'status' => 400 ) );
	}
}
