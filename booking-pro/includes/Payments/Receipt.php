<?php
/**
 * Comprobante de pago imprimible (HTML). NO es un documento tributario (boleta/factura).
 *
 * @package BookingPro
 */

namespace BookingPro\Payments;

use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Plugin;
use BookingPro\Support\Dates;
use BookingPro\Support\Money;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class Receipt {

	/** @return array<string,string> código Transbank => descripción */
	public static function payment_types(): array {
		return array(
			'VD' => __( 'Débito (Redcompra)', 'booking-pro' ),
			'VN' => __( 'Crédito (venta normal)', 'booking-pro' ),
			'VC' => __( 'Crédito en cuotas', 'booking-pro' ),
			'SI' => __( 'Crédito 3 cuotas sin interés', 'booking-pro' ),
			'S2' => __( 'Crédito 2 cuotas sin interés', 'booking-pro' ),
			'NC' => __( 'Crédito en cuotas sin interés', 'booking-pro' ),
			'VP' => __( 'Prepago', 'booking-pro' ),
			'cash'     => __( 'Efectivo', 'booking-pro' ),
			'transfer' => __( 'Transferencia', 'booking-pro' ),
			'card_pos' => __( 'Tarjeta (POS)', 'booking-pro' ),
			'other'    => __( 'Otro', 'booking-pro' ),
		);
	}

	/** Renderiza y termina la ejecución. Devuelve false si el acceso es inválido. */
	public static function output( int $payment_id, string $key ): bool {
		$plugin  = Plugin::instance();
		$payment = $plugin->payments_repo()->find( $payment_id );
		if ( ! $payment || 'charge' !== $payment['kind'] || 'paid' !== $payment['status'] || ! Tokens::receipt_ok( $payment, $key ) ) {
			return false;
		}
		$booking  = $plugin->booking_service()->get( (int) $payment['booking_id'] );
		if ( ! $booking ) {
			return false;
		}
		$customer = $plugin->customers()->find( (int) $booking['customer_id'] ) ?? array();
		$service  = $plugin->services()->find( (int) $booking['service_id'] ) ?? array();
		$types    = self::payment_types();
		$tz       = (string) $booking['timezone'];
		$paid_ts  = Tz::from_mysql( $payment['paid_at'] ?? $payment['created_at'] );
		$method   = $types[ $payment['payment_type'] ] ?? ( 'webpay' === $payment['gateway'] ? 'Webpay Plus' : $payment['payment_type'] );
		$rows     = array(
			__( 'Comprobante N°', 'booking-pro' )   => '#' . $payment['id'],
			__( 'Fecha de pago', 'booking-pro' )    => Dates::short( $paid_ts, $tz ) . ' ' . Dates::time( $paid_ts, $tz ),
			__( 'Cliente', 'booking-pro' )          => trim( ( $customer['first_name'] ?? '' ) . ' ' . ( $customer['last_name'] ?? '' ) ),
			__( 'Servicio', 'booking-pro' )         => (string) ( $service['name'] ?? '' ),
			__( 'Fecha de la cita', 'booking-pro' ) => Dates::long( (int) $booking['start_ts'], $tz ) . ' · ' . Dates::time( (int) $booking['start_ts'], $tz ),
			__( 'Código de reserva', 'booking-pro' ) => (string) $booking['code'],
			__( 'Medio de pago', 'booking-pro' )    => (string) $method,
		);
		if ( '' !== $payment['card_last4'] ) {
			$rows[ __( 'Tarjeta', 'booking-pro' ) ] = '•••• ' . $payment['card_last4'];
		}
		if ( (int) $payment['installments'] > 0 ) {
			$rows[ __( 'Cuotas', 'booking-pro' ) ] = (string) $payment['installments'];
		}
		if ( '' !== $payment['authorization_code'] ) {
			$rows[ __( 'Código de autorización', 'booking-pro' ) ] = (string) $payment['authorization_code'];
		}
		if ( 'webpay' === $payment['gateway'] ) {
			$rows[ __( 'Orden de compra', 'booking-pro' ) ] = (string) $payment['buy_order'];
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		$nonce = rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; script-src 'nonce-" . $nonce . "'" );
		$brand = Settings::str( 'form.primary_color' );
		?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?php echo esc_html__( 'Comprobante de pago', 'booking-pro' ); ?></title>
<style>
body{margin:0;background:#F6F8FB;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#0B1B3A}
.wrap{max-width:560px;margin:32px auto;background:#fff;border:1px solid #E6EAF1;border-radius:16px;overflow:hidden}
.head{background:<?php echo esc_attr( $brand ); ?>;color:#fff;padding:24px 28px}.head h1{margin:0;font-size:20px}.head p{margin:4px 0 0;opacity:.8;font-size:14px}
.amount{padding:24px 28px;border-bottom:1px solid #E6EAF1}.amount small{color:#5B6B8C;display:block;font-size:13px}.amount strong{font-size:34px;letter-spacing:-.02em}
table{width:100%;border-collapse:collapse;margin:8px 0}td{padding:10px 28px;font-size:14px;border-bottom:1px solid #F0F3F8}td:first-child{color:#5B6B8C;width:42%}td:last-child{font-weight:600;text-align:right}
.note{padding:16px 28px 24px;color:#5B6B8C;font-size:12px;line-height:1.5}.btn{display:block;margin:0 28px 24px;text-align:center;padding:12px;border-radius:10px;background:<?php echo esc_attr( $brand ); ?>;color:#fff;text-decoration:none;font-weight:600;font-size:14px;cursor:pointer;border:0;width:calc(100% - 56px)}
@media print{body{background:#fff}.wrap{border:0;margin:0}.btn{display:none}}
</style></head><body>
<div class="wrap">
	<div class="head"><h1><?php echo esc_html( Settings::str( 'business.legal_name' ) ?: Settings::str( 'business.name' ) ); ?></h1>
	<p><?php echo esc_html( implode( ' · ', array_filter( array( Settings::str( 'business.tax_id' ), Settings::str( 'business.address' ), Settings::str( 'business.phone' ) ) ) ) ); ?></p></div>
	<div class="amount"><small><?php echo esc_html__( 'Monto pagado', 'booking-pro' ); ?></small><strong><?php echo esc_html( Money::format( (float) $payment['amount'], (string) $payment['currency'] ) ); ?></strong></div>
	<table><?php foreach ( $rows as $label => $value ) : ?>
		<tr><td><?php echo esc_html( (string) $label ); ?></td><td><?php echo esc_html( $value ); ?></td></tr>
	<?php endforeach; ?></table>
	<p class="note"><?php echo esc_html__( 'Este documento es un comprobante de pago de tu reserva y no reemplaza una boleta o factura tributaria.', 'booking-pro' ); ?></p>
	<button class="btn" id="bkp-print"><?php echo esc_html__( 'Imprimir o guardar como PDF', 'booking-pro' ); ?></button>
	<script nonce="<?php echo esc_attr( $nonce ); ?>">document.getElementById('bkp-print').addEventListener('click',function(){window.print();});</script>
</div></body></html>
		<?php
		exit;
	}
}
