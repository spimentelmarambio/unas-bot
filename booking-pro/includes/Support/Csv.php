<?php
/**
 * Exportación CSV segura (UTF-8 con BOM para Excel, anti inyección de fórmulas).
 *
 * @package BookingPro
 */

namespace BookingPro\Support;

defined( 'ABSPATH' ) || exit;

final class Csv {

	/**
	 * Neutraliza celdas que Excel/Sheets interpretarían como fórmula (CSV injection).
	 *
	 * @param mixed $value
	 */
	public static function cell( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		$s = (string) $value;
		if ( '' !== $s && in_array( $s[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			// Números negativos legítimos no se alteran.
			if ( ! is_numeric( $s ) ) {
				$s = "'" . $s;
			}
		}
		return $s;
	}

	/**
	 * Genera el CSV completo en memoria (útil para tests) o a un recurso.
	 *
	 * @param string[]                    $headers
	 * @param iterable<array<int,mixed>>  $rows
	 * @param resource|null               $out
	 */
	public static function write( array $headers, iterable $rows, string $delimiter = ';', $out = null ): string {
		$buffer = null === $out;
		$fh     = $out ?? fopen( 'php://temp', 'r+' );
		fwrite( $fh, "\xEF\xBB\xBF" );
		fputcsv( $fh, array_map( array( self::class, 'cell' ), $headers ), $delimiter, '"', '\\' );
		foreach ( $rows as $row ) {
			fputcsv( $fh, array_map( array( self::class, 'cell' ), $row ), $delimiter, '"', '\\' );
		}
		if ( $buffer ) {
			rewind( $fh );
			$data = (string) stream_get_contents( $fh );
			fclose( $fh );
			return $data;
		}
		return '';
	}

	/**
	 * Envía el CSV al navegador y termina la ejecución.
	 *
	 * @param string[]                   $headers
	 * @param iterable<array<int,mixed>> $rows
	 */
	public static function download( string $filename, array $headers, iterable $rows, string $delimiter = ';' ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		self::write( $headers, $rows, $delimiter, $out );
		fclose( $out );
		exit;
	}
}
