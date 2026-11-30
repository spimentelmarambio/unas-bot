<?php
/**
 * Migraciones de base de datos con control de versión y bloqueo anti-concurrencia.
 *
 * Para añadir una migración: sube Schema::VERSION y registra un paso en steps().
 * dbDelta ya agrega columnas/índices nuevos; los pasos son para migrar *datos*.
 *
 * @package BookingPro
 */

namespace BookingPro\Database;

use BookingPro\Core\Logger;

defined( 'ABSPATH' ) || exit;

final class Migrator {

	private const OPTION = 'bkp_db_version';
	private const LOCK   = 'bkp_migrating';

	/** Ejecuta migraciones pendientes. */
	public static function run( bool $force = false ): void {
		$current = (string) get_option( self::OPTION, '0' );
		if ( ! $force && version_compare( $current, Schema::VERSION, '>=' ) ) {
			return;
		}
		if ( get_transient( self::LOCK ) && ! $force ) {
			return; // Otra petición está migrando.
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );

		try {
			Schema::install();
			foreach ( self::steps() as $version => $step ) {
				if ( version_compare( $current, $version, '<' ) ) {
					$step();
					Logger::info( 'migrator', 'Migración aplicada', array( 'version' => $version ) );
				}
			}
			update_option( self::OPTION, Schema::VERSION, true );
		} catch ( \Throwable $e ) {
			Logger::error( 'migrator', 'Falló la migración: ' . $e->getMessage() );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/** @return array<string,callable> versión => paso de migración de datos. */
	private static function steps(): array {
		return array(
			'1.0.0' => static function (): void {
				// Instalación inicial: no hay datos que migrar. Los pasos futuros
				// (p.ej. '1.1.0') se agregan aquí y reciben solo las versiones nuevas.
			},
		);
	}

	public static function current_version(): string {
		return (string) get_option( self::OPTION, '0' );
	}
}
