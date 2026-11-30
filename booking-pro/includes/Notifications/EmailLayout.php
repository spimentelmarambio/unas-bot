<?php
/**
 * Plantilla HTML de correos (compatible con clientes de correo: tablas y estilos en línea).
 *
 * @package BookingPro
 */

namespace BookingPro\Notifications;

use BookingPro\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class EmailLayout {

	public static function wrap( string $inner_html, string $preheader = '' ): string {
		$brand   = Settings::str( 'form.primary_color' );
		$accent  = Settings::str( 'form.accent_color' );
		$name    = Settings::str( 'business.name' );
		$logo_id = Settings::int( 'business.logo_id' );
		$logo    = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$footer  = Settings::str( 'notifications.footer' );
		$contact = array_filter( array( Settings::str( 'business.phone' ), Settings::str( 'business.email' ), Settings::str( 'business.address' ) ) );

		$header = $logo
			? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $name ) . '" height="40" style="display:block;height:40px;max-width:200px;border:0;">'
			: '<span style="font-size:20px;font-weight:700;color:#ffffff;letter-spacing:-.01em;">' . esc_html( $name ) . '</span>';

		ob_start();
		?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo esc_html( $name ); ?></title>
</head>
<body style="margin:0;padding:0;background:#F6F8FB;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<span style="display:none!important;visibility:hidden;opacity:0;color:transparent;height:0;width:0;overflow:hidden;"><?php echo esc_html( $preheader ); ?></span>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6F8FB;padding:24px 12px;">
<tr><td align="center">
	<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #E6EAF1;">
		<tr><td style="background:<?php echo esc_attr( $brand ); ?>;padding:22px 28px;border-bottom:3px solid <?php echo esc_attr( $accent ); ?>;"><?php echo $header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- construido con esc_* arriba. ?></td></tr>
		<tr><td style="padding:28px;font-size:16px;line-height:1.6;color:#0B1B3A;"><?php echo $inner_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ya renderizado y escapado por TemplateRenderer. ?></td></tr>
		<tr><td style="padding:18px 28px;background:#F6F8FB;font-size:12px;line-height:1.6;color:#5B6B8C;border-top:1px solid #E6EAF1;">
			<strong><?php echo esc_html( $name ); ?></strong><?php echo $contact ? '<br>' . esc_html( implode( ' · ', $contact ) ) : ''; ?>
			<?php echo '' !== $footer ? '<br>' . nl2br( esc_html( $footer ) ) : ''; ?>
		</td></tr>
	</table>
</td></tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
