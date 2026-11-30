<?php
/**
 * Registro de pasarelas disponibles.
 *
 * @package BookingPro
 */

namespace BookingPro\Payments;

use BookingPro\Payments\Webpay\WebpayGateway;

defined( 'ABSPATH' ) || exit;

final class GatewayRegistry {

	/** @var array<string,GatewayInterface>|null */
	private static ?array $gateways = null;

	/** @return array<string,GatewayInterface> */
	public static function all(): array {
		if ( null === self::$gateways ) {
			$list = array( new WebpayGateway() );
			/**
			 * Permite registrar pasarelas adicionales (Mercado Pago, Flow, Stripe…).
			 *
			 * @param GatewayInterface[] $list
			 */
			$list = (array) apply_filters( 'bkp_payment_gateways', $list );
			$out  = array();
			foreach ( $list as $gw ) {
				if ( $gw instanceof GatewayInterface ) {
					$out[ $gw->id() ] = $gw;
				}
			}
			self::$gateways = $out;
		}
		return self::$gateways;
	}

	public static function get( string $id ): ?GatewayInterface {
		return self::all()[ $id ] ?? null;
	}

	public static function reset(): void {
		self::$gateways = null;
	}
}
