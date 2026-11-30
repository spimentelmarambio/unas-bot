<?php
/**
 * Runner mínimo de tests unitarios (sin dependencias).
 *
 *   php tests/unit/run.php [filtro]
 *
 * Cada archivo *Test.php devuelve un array [nombre => callable].
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
require_once dirname( __DIR__, 2 ) . '/includes/Autoloader.php';
BookingPro\Autoloader::register( dirname( __DIR__, 2 ) . '/includes/' );

final class T {
	public static int $assertions = 0;

	public static function eq( $expected, $actual, string $msg = '' ): void {
		++self::$assertions;
		if ( $expected !== $actual ) {
			throw new RuntimeException( sprintf( "%s\n  esperado: %s\n  obtenido: %s", $msg, var_export( $expected, true ), var_export( $actual, true ) ) );
		}
	}

	public static function true( $cond, string $msg = '' ): void {
		++self::$assertions;
		if ( true !== $cond ) {
			throw new RuntimeException( 'Se esperaba true. ' . $msg );
		}
	}

	public static function false( $cond, string $msg = '' ): void {
		++self::$assertions;
		if ( false !== $cond ) {
			throw new RuntimeException( 'Se esperaba false. ' . $msg );
		}
	}

	public static function contains( string $needle, string $haystack, string $msg = '' ): void {
		++self::$assertions;
		if ( false === strpos( $haystack, $needle ) ) {
			throw new RuntimeException( sprintf( "%s\n  no se encontró '%s' en '%s'", $msg, $needle, substr( $haystack, 0, 300 ) ) );
		}
	}
}

$filter = $argv[1] ?? '';
$passed = 0;
$failed = 0;
foreach ( glob( __DIR__ . '/*Test.php' ) as $file ) {
	$tests = require $file;
	foreach ( $tests as $name => $fn ) {
		if ( '' !== $filter && false === stripos( basename( $file ) . $name, $filter ) ) {
			continue;
		}
		try {
			$fn();
			++$passed;
			echo "  ✓ " . basename( $file, '.php' ) . ' · ' . $name . "\n";
		} catch ( Throwable $e ) {
			++$failed;
			echo "  ✗ " . basename( $file, '.php' ) . ' · ' . $name . "\n    " . str_replace( "\n", "\n    ", $e->getMessage() ) . "\n";
		}
	}
}
echo sprintf( "\n%d pasaron, %d fallaron (%d aserciones)\n", $passed, $failed, T::$assertions );
exit( $failed ? 1 : 0 );
