<?php
/**
 * PSR-4 autoloader (sin dependencia de Composer en producción).
 *
 * @package BookingPro
 */

namespace BookingPro;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	private const PREFIX = 'BookingPro\\';

	public static function register( string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class ) use ( $base_dir ): void {
				if ( 0 !== strpos( $class, self::PREFIX ) ) {
					return;
				}
				$relative = substr( $class, strlen( self::PREFIX ) );
				$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}
}
