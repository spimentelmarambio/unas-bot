<?php
/**
 * Reportes descargables. Cada reporte devuelve columnas tipadas y filas; la UI los muestra
 * y el endpoint de exportación los entrega como CSV.
 *
 * @package BookingPro
 */

namespace BookingPro\Reports;

use BookingPro\Database\Schema;
use BookingPro\Plugin;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class ReportService {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/** @return array<string,string> */
	public static function types(): array {
		return array(
			'revenue_by_service'       => __( 'Ingresos por servicio', 'booking-pro' ),
			'professional_performance' => __( 'Rendimiento por profesional', 'booking-pro' ),
			'daily'                    => __( 'Reservas e ingresos por día', 'booking-pro' ),
			'channels'                 => __( 'Canales de adquisición', 'booking-pro' ),
			'cancellations'            => __( 'Cancelaciones', 'booking-pro' ),
			'coupons'                  => __( 'Uso de cupones', 'booking-pro' ),
			'top_customers'            => __( 'Mejores clientes', 'booking-pro' ),
		);
	}

	/**
	 * @param array<string,mixed> $f from, to (UTC 'Y-m-d H:i:s'), branch_id, professional_id, service_id, scope_professional
	 * @return array{title:string,columns:array<int,array<string,string>>,rows:array<int,array<int,mixed>>}|\WP_Error
	 */
	public function run( string $type, array $f ) {
		if ( ! isset( self::types()[ $type ] ) ) {
			return new \WP_Error( 'bkp_report', __( 'Reporte desconocido.', 'booking-pro' ), array( 'status' => 404 ) );
		}
		$out = $this->{'report_' . $type}( $f );
		$out['title'] = self::types()[ $type ];
		return $out;
	}

	/** @return array{0:string,1:array<int,mixed>} */
	private function where( array $f, string $alias = 'b' ): array {
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $f['from'] ) ) {
			$where[] = "{$alias}.start_at >= %s";
			$args[]  = $f['from'];
		}
		if ( ! empty( $f['to'] ) ) {
			$where[] = "{$alias}.start_at < %s";
			$args[]  = $f['to'];
		}
		foreach ( array( 'branch_id', 'professional_id', 'service_id' ) as $col ) {
			if ( ! empty( $f[ $col ] ) ) {
				$where[] = "{$alias}.{$col} = %d";
				$args[]  = (int) $f[ $col ];
			}
		}
		if ( isset( $f['scope_professional'] ) && null !== $f['scope_professional'] ) {
			$where[] = "{$alias}.professional_id = %d";
			$args[]  = (int) $f['scope_professional'];
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/** @return array<int,array<string,mixed>> */
	private function rows( string $sql, array $args ): array {
		global $wpdb;
		return (array) ( $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private function col( string $key, string $label, string $type = 'text' ): array {
		return array( 'key' => $key, 'label' => $label, 'type' => $type );
	}

	/** @return array<string,mixed> */
	private function report_revenue_by_service( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$s         = Schema::table( 'services' );
		$rows      = $this->rows( "SELECT s.name, COUNT(*) n, SUM(b.participants) p, SUM(b.price) price, SUM(b.discount) disc, SUM(b.total) total, SUM(b.paid) paid, SUM(b.refunded) ref FROM {$b} b LEFT JOIN {$s} s ON s.id = b.service_id WHERE {$w} AND b.status IN ('pending','confirmed','completed') GROUP BY b.service_id, s.name ORDER BY total DESC", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'columns' => array( $this->col( 'service', __( 'Servicio', 'booking-pro' ) ), $this->col( 'n', __( 'Reservas', 'booking-pro' ), 'int' ), $this->col( 'p', __( 'Personas', 'booking-pro' ), 'int' ), $this->col( 'price', __( 'Precio lista', 'booking-pro' ), 'money' ), $this->col( 'disc', __( 'Descuentos', 'booking-pro' ), 'money' ), $this->col( 'total', __( 'Total', 'booking-pro' ), 'money' ), $this->col( 'paid', __( 'Cobrado', 'booking-pro' ), 'money' ), $this->col( 'ref', __( 'Reembolsado', 'booking-pro' ), 'money' ), $this->col( 'net', __( 'Neto', 'booking-pro' ), 'money' ) ),
			'rows'    => array_map( static fn( $r ) => array( $r['name'] ?? '—', (int) $r['n'], (int) $r['p'], (float) $r['price'], (float) $r['disc'], (float) $r['total'], (float) $r['paid'], (float) $r['ref'], (float) $r['paid'] - (float) $r['ref'] ), $rows ),
		);
	}

	/** @return array<string,mixed> */
	private function report_professional_performance( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$p         = Schema::table( 'professionals' );
		$rows      = $this->rows( "SELECT p.name, COUNT(*) n, SUM(b.status = 'completed') done, SUM(b.status = 'confirmed') conf, SUM(b.status = 'cancelled') canc, SUM(b.status = 'no_show') noshow, SUM(CASE WHEN b.status IN ('confirmed','completed') THEN b.paid - b.refunded ELSE 0 END) rev FROM {$b} b LEFT JOIN {$p} p ON p.id = b.professional_id WHERE {$w} AND b.status NOT IN ('expired','pending_payment') GROUP BY b.professional_id, p.name ORDER BY n DESC", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'columns' => array( $this->col( 'pro', __( 'Profesional', 'booking-pro' ) ), $this->col( 'n', __( 'Reservas', 'booking-pro' ), 'int' ), $this->col( 'done', __( 'Completadas', 'booking-pro' ), 'int' ), $this->col( 'conf', __( 'Confirmadas', 'booking-pro' ), 'int' ), $this->col( 'canc', __( 'Canceladas', 'booking-pro' ), 'int' ), $this->col( 'noshow', __( 'No asistió', 'booking-pro' ), 'int' ), $this->col( 'rate', __( '% cancelación', 'booking-pro' ), 'percent' ), $this->col( 'rev', __( 'Ingresos', 'booking-pro' ), 'money' ) ),
			'rows'    => array_map( static fn( $r ) => array( $r['name'] ?? '—', (int) $r['n'], (int) $r['done'], (int) $r['conf'], (int) $r['canc'], (int) $r['noshow'], (int) $r['n'] > 0 ? round( (int) $r['canc'] / (int) $r['n'] * 100, 1 ) : 0.0, (float) $r['rev'] ), $rows ),
		);
	}

	/** @return array<string,mixed> */
	private function report_daily( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$rows      = $this->rows( "SELECT b.start_at, b.status, b.paid, b.refunded FROM {$b} b WHERE {$w} AND b.status IN ('pending','confirmed','completed','cancelled','no_show') ORDER BY b.start_at ASC LIMIT 60000", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tz        = wp_timezone_string();
		$days      = array();
		foreach ( $rows as $r ) {
			$d            = Tz::format( Tz::from_mysql( $r['start_at'] ), $tz, 'Y-m-d' );
			$days[ $d ]   = $days[ $d ] ?? array( 0, 0, 0.0 );
			if ( in_array( $r['status'], array( 'cancelled', 'no_show' ), true ) ) {
				++$days[ $d ][1];
			} else {
				++$days[ $d ][0];
				$days[ $d ][2] += (float) $r['paid'] - (float) $r['refunded'];
			}
		}
		$out = array();
		foreach ( $days as $d => $v ) {
			$out[] = array( $d, $v[0], $v[1], $v[2] );
		}
		return array(
			'columns' => array( $this->col( 'day', __( 'Fecha', 'booking-pro' ) ), $this->col( 'n', __( 'Reservas', 'booking-pro' ), 'int' ), $this->col( 'c', __( 'Canceladas', 'booking-pro' ), 'int' ), $this->col( 'rev', __( 'Ingresos', 'booking-pro' ), 'money' ) ),
			'rows'    => $out,
		);
	}

	/** @return array<string,mixed> */
	private function report_channels( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$rows      = $this->rows( "SELECT b.source, b.attribution, b.status, b.paid, b.refunded FROM {$b} b WHERE {$w} AND b.status IN ('pending','confirmed','completed') LIMIT 60000", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by        = array();
		foreach ( $rows as $r ) {
			$k        = DashboardService::channel_of( $r );
			$by[ $k ] = $by[ $k ] ?? array( 0, 0.0 );
			++$by[ $k ][0];
			$by[ $k ][1] += (float) $r['paid'] - (float) $r['refunded'];
		}
		uasort( $by, static fn( $x, $y ) => $y[0] <=> $x[0] );
		$out = array();
		foreach ( $by as $k => $v ) {
			$out[] = array( $k, $v[0], $v[1] );
		}
		return array(
			'columns' => array( $this->col( 'channel', __( 'Canal (fuente / medio)', 'booking-pro' ) ), $this->col( 'n', __( 'Reservas', 'booking-pro' ), 'int' ), $this->col( 'rev', __( 'Ingresos', 'booking-pro' ), 'money' ) ),
			'rows'    => $out,
		);
	}

	/** @return array<string,mixed> */
	private function report_cancellations( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$rows      = $this->rows( "SELECT b.cancelled_by, b.cancel_reason, COUNT(*) n, SUM(b.paid - b.refunded) kept FROM {$b} b WHERE {$w} AND b.status = 'cancelled' GROUP BY b.cancelled_by, b.cancel_reason ORDER BY n DESC", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$who       = array( 'customer' => __( 'Cliente', 'booking-pro' ), 'admin' => __( 'Administración', 'booking-pro' ), 'system' => __( 'Sistema', 'booking-pro' ), 'google' => 'Google Calendar', '' => '—' );
		return array(
			'columns' => array( $this->col( 'by', __( 'Cancelada por', 'booking-pro' ) ), $this->col( 'reason', __( 'Motivo', 'booking-pro' ) ), $this->col( 'n', __( 'Reservas', 'booking-pro' ), 'int' ), $this->col( 'kept', __( 'Monto retenido', 'booking-pro' ), 'money' ) ),
			'rows'    => array_map( static fn( $r ) => array( $who[ $r['cancelled_by'] ] ?? $r['cancelled_by'], '' !== $r['cancel_reason'] ? $r['cancel_reason'] : '—', (int) $r['n'], (float) $r['kept'] ), $rows ),
		);
	}

	/** @return array<string,mixed> */
	private function report_coupons( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$rows      = $this->rows( "SELECT b.coupon_code, COUNT(*) n, SUM(b.discount) disc, SUM(b.total) total FROM {$b} b WHERE {$w} AND b.coupon_code <> '' AND b.status IN ('pending','confirmed','completed') GROUP BY b.coupon_code ORDER BY n DESC", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'columns' => array( $this->col( 'code', __( 'Cupón', 'booking-pro' ) ), $this->col( 'n', __( 'Usos', 'booking-pro' ), 'int' ), $this->col( 'disc', __( 'Descuento otorgado', 'booking-pro' ), 'money' ), $this->col( 'total', __( 'Ventas con cupón', 'booking-pro' ), 'money' ) ),
			'rows'    => array_map( static fn( $r ) => array( $r['coupon_code'], (int) $r['n'], (float) $r['disc'], (float) $r['total'] ), $rows ),
		);
	}

	/** @return array<string,mixed> */
	private function report_top_customers( array $f ): array {
		[ $w, $a ] = $this->where( $f );
		$b         = Schema::table( 'bookings' );
		$c         = Schema::table( 'customers' );
		$rows      = $this->rows( "SELECT CONCAT(c.first_name, ' ', c.last_name) name, c.email, COUNT(*) n, SUM(b.paid - b.refunded) spent, MAX(b.start_at) last_at FROM {$b} b INNER JOIN {$c} c ON c.id = b.customer_id WHERE {$w} AND c.anonymized = 0 AND b.status IN ('confirmed','completed') GROUP BY b.customer_id, c.first_name, c.last_name, c.email ORDER BY spent DESC, n DESC LIMIT 100", $a ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'columns' => array( $this->col( 'name', __( 'Cliente', 'booking-pro' ) ), $this->col( 'email', __( 'Correo', 'booking-pro' ) ), $this->col( 'n', __( 'Reservas', 'booking-pro' ), 'int' ), $this->col( 'spent', __( 'Gasto neto', 'booking-pro' ), 'money' ), $this->col( 'last', __( 'Última reserva (UTC)', 'booking-pro' ) ) ),
			'rows'    => array_map( static fn( $r ) => array( trim( $r['name'] ), $r['email'], (int) $r['n'], (float) $r['spent'], $r['last_at'] ), $rows ),
		);
	}
}
