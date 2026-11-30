<?php
/**
 * Métricas del dashboard: KPIs, ocupación real, series, comparativa con el período anterior,
 * rendimiento por profesional/servicio, canales de adquisición y alertas operativas.
 *
 * Criterio de ingresos: base devengada — suma de (pagado − reembolsado) de las reservas cuyo
 * servicio cae en el período. El flujo de caja se ve en la pantalla de Pagos.
 *
 * @package BookingPro
 */

namespace BookingPro\Reports;

use BookingPro\Booking\ShiftExpander;
use BookingPro\Booking\Statuses;
use BookingPro\Core\Cron;
use BookingPro\Core\Settings;
use BookingPro\Database\Schema;
use BookingPro\Integrations\Google\OAuth;
use BookingPro\Plugin;
use BookingPro\Support\IntervalSet;
use BookingPro\Support\Tz;

defined( 'ABSPATH' ) || exit;

final class DashboardService {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * @param array<string,mixed> $f from, to ('Y-m-d' zona del sitio), branch_id, professional_id, service_id, group, scope_professional
	 * @return array<string,mixed>
	 */
	public function metrics( array $f ): array {
		$tz   = wp_timezone_string();
		$from = Tz::is_date( (string) $f['from'] ) ? (string) $f['from'] : gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS );
		$to   = Tz::is_date( (string) $f['to'] ) ? (string) $f['to'] : gmdate( 'Y-m-d' );
		if ( $to < $from ) {
			[ $from, $to ] = array( $to, $from );
		}
		$days = max( 1, count( Tz::dates_between( $from, $to ) ) );
		if ( $days > 800 ) {
			$from = gmdate( 'Y-m-d', strtotime( $to . ' -799 days' ) );
			$days = 800;
		}
		$start = Tz::local_to_ts( $from, '00:00', $tz );
		$end   = Tz::local_to_ts( gmdate( 'Y-m-d', strtotime( $to . ' +1 day' ) ), '00:00', $tz );

		$prev_to_date   = gmdate( 'Y-m-d', strtotime( $from . ' -1 day' ) );
		$prev_from_date = gmdate( 'Y-m-d', strtotime( $from . ' -' . $days . ' days' ) );
		$prev_start     = Tz::local_to_ts( $prev_from_date, '00:00', $tz );
		$prev_end       = $start;

		$group = (string) ( $f['group'] ?? 'auto' );
		if ( ! in_array( $group, array( 'day', 'week', 'month' ), true ) ) {
			$group = $days <= 45 ? 'day' : ( $days <= 200 ? 'week' : 'month' );
		}

		$rows      = $this->fetch( $start, $end, $f );
		$prev_rows = $this->fetch( $prev_start, $prev_end, $f );

		$cur  = $this->kpis( $rows );
		$prev = $this->kpis( $prev_rows );

		$occupancy = $this->occupancy( $rows, $start, $end, $from, $to, $f );
		$series    = $this->series( $rows, $prev_rows, $from, $to, $prev_from_date, $group, $tz );

		return array(
			'range'        => array( 'from' => $from, 'to' => $to, 'days' => $days, 'group' => $group, 'timezone' => $tz ),
			'kpis'         => array(
				'total'     => array( 'value' => $cur['total'], 'prev' => $prev['total'] ),
				'confirmed' => array( 'value' => $cur['confirmed'], 'prev' => $prev['confirmed'] ),
				'pending'   => array( 'value' => $cur['pending'], 'prev' => $prev['pending'] ),
				'cancelled' => array( 'value' => $cur['cancelled'], 'prev' => $prev['cancelled'] ),
				'revenue'   => array( 'value' => $cur['revenue'], 'prev' => $prev['revenue'] ),
				'projected' => array( 'value' => $cur['projected'], 'prev' => $prev['projected'] ),
				'occupancy' => array( 'value' => $occupancy['rate'], 'prev' => null ),
			),
			'statuses'     => $cur['by_status'],
			'series'       => $series,
			'upcoming'     => $this->upcoming( $f ),
			'professionals' => $this->by_professional( $rows, $occupancy['by_professional'] ),
			'services'     => $this->by_service( $rows ),
			'channels'     => $this->channels( $rows ),
			'activity'     => $this->activity( $rows, $to, $tz ),
			'currency'     => Settings::str( 'general.currency' ),
			'alerts'       => $this->alerts(),
		);
	}

	/**
	 * @param array<string,mixed> $f
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch( int $start, int $end, array $f ): array {
		global $wpdb;
		$t     = Schema::table( 'bookings' );
		$where = array( 'start_at >= %s', 'start_at < %s' );
		$args  = array( Tz::to_mysql( $start ), Tz::to_mysql( $end ) );
		foreach ( array( 'branch_id', 'professional_id', 'service_id' ) as $col ) {
			if ( ! empty( $f[ $col ] ) ) {
				$where[] = "{$col} = %d";
				$args[]  = (int) $f[ $col ];
			}
		}
		if ( isset( $f['scope_professional'] ) && null !== $f['scope_professional'] ) {
			$where[] = 'professional_id = %d';
			$args[]  = (int) $f['scope_professional'];
		}
		if ( ! empty( $f['status'] ) ) {
			$st      = array_values( array_intersect( (array) $f['status'], Statuses::all() ) );
			$where[] = $st ? 'status IN (' . implode( ',', array_fill( 0, count( $st ), '%s' ) ) . ')' : '1=0';
			array_push( $args, ...$st );
		}
		$sql = "SELECT id, start_at, end_at, status, total, paid, refunded, professional_id, service_id, branch_id, participants, source, attribution
			FROM {$t} WHERE " . implode( ' AND ', $where ) . ' ORDER BY start_at ASC LIMIT 60000'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = (array) $rows;
		foreach ( $rows as &$r ) {
			$r['start_ts'] = Tz::from_mysql( $r['start_at'] );
			$r['end_ts']   = Tz::from_mysql( $r['end_at'] );
			$r['net_paid'] = (float) $r['paid'] - (float) $r['refunded'];
		}
		unset( $r );
		return $rows;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<string,mixed>
	 */
	private function kpis( array $rows ): array {
		$by = array_fill_keys( Statuses::all(), 0 );
		$revenue   = 0.0;
		$projected = 0.0;
		foreach ( $rows as $r ) {
			++$by[ $r['status'] ];
			if ( in_array( $r['status'], array( 'confirmed', 'completed' ), true ) ) {
				$revenue   += (float) $r['net_paid'];
				$projected += (float) $r['total'];
			} elseif ( in_array( $r['status'], array( 'cancelled', 'no_show' ), true ) ) {
				$revenue += max( 0.0, (float) $r['net_paid'] ); // Lo retenido de una cancelación tardía sigue siendo ingreso.
			}
		}
		return array(
			'total'     => array_sum( $by ) - $by['expired'] - $by['pending_payment'],
			'confirmed' => $by['confirmed'] + $by['completed'],
			'pending'   => $by['pending'] + $by['pending_payment'],
			'cancelled' => $by['cancelled'] + $by['no_show'],
			'revenue'   => $revenue,
			'projected' => $projected,
			'by_status' => $by,
		);
	}

	/**
	 * Ocupación = minutos reservados (unión por profesional) / minutos disponibles según horarios, menos bloqueos.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<string,mixed>            $f
	 * @return array{rate:float,by_professional:array<int,array{available:int,booked:int}>}
	 */
	private function occupancy( array $rows, int $start, int $end, string $from, string $to, array $f ): array {
		$pros = $this->plugin->professionals()->query( array( 'where' => array( 'status' => 'active' ), 'per_page' => 0 ) )['items'];
		if ( ! empty( $f['professional_id'] ) ) {
			$pros = array_filter( $pros, static fn( $p ) => (int) $p['id'] === (int) $f['professional_id'] );
		}
		if ( isset( $f['scope_professional'] ) && null !== $f['scope_professional'] ) {
			$pros = array_filter( $pros, static fn( $p ) => (int) $p['id'] === (int) $f['scope_professional'] );
		}
		$booked_by = array();
		foreach ( $rows as $r ) {
			if ( in_array( $r['status'], array( 'pending', 'confirmed', 'completed' ), true ) ) {
				$booked_by[ (int) $r['professional_id'] ][] = array( $r['start_ts'], $r['end_ts'] );
			}
		}
		$total_avail  = 0;
		$total_booked = 0;
		$out          = array();
		foreach ( $pros as $p ) {
			$pid       = (int) $p['id'];
			$available = array();
			foreach ( $this->plugin->professionals()->branch_ids( $pid ) as $bid ) {
				if ( ! empty( $f['branch_id'] ) && (int) $f['branch_id'] !== $bid ) {
					continue;
				}
				$branch = $this->plugin->branches()->find( $bid );
				if ( ! $branch || 'active' !== $branch['status'] ) {
					continue;
				}
				$btz      = $this->plugin->branches()->timezone_of( $branch );
				$shifts   = ShiftExpander::expand( $this->plugin->repo( 'schedules' )->for_professional( $pid, $bid ), $btz, $from, $to );
				$off      = $this->plugin->repo( 'time_off' )->intervals_for( $pid, $bid, $start, $end );
				$available = array_merge( $available, IntervalSet::subtract( $shifts, $off ) );
			}
			$avail_s  = IntervalSet::total( $available );
			$booked_s = IntervalSet::total( $booked_by[ $pid ] ?? array() );
			$booked_s = min( $booked_s, $avail_s > 0 ? max( $avail_s, $booked_s ) : $booked_s );
			$total_avail  += $avail_s;
			$total_booked += $booked_s;
			$out[ $pid ]   = array( 'available' => (int) round( $avail_s / 60 ), 'booked' => (int) round( $booked_s / 60 ) );
		}
		$rate = $total_avail > 0 ? min( 100.0, round( $total_booked / $total_avail * 100, 1 ) ) : 0.0;
		return array( 'rate' => $rate, 'by_professional' => $out );
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<int,array<string,mixed>> $prev_rows
	 * @return array<int,array<string,mixed>>
	 */
	private function series( array $rows, array $prev_rows, string $from, string $to, string $prev_from, string $group, string $tz ): array {
		$bucket = fn( string $date ): string => $this->bucket_key( $date, $group );

		// Esqueleto de buckets en orden.
		$keys = array();
		foreach ( Tz::dates_between( $from, $to ) as $d ) {
			$keys[ $bucket( $d ) ] = true;
		}
		$series = array();
		foreach ( array_keys( $keys ) as $k ) {
			$series[ $k ] = array( 'key' => $k, 'label' => $this->bucket_label( $k, $group ), 'bookings' => 0, 'cancelled' => 0, 'revenue' => 0.0, 'prev_revenue' => 0.0, 'prev_bookings' => 0 );
		}
		foreach ( $rows as $r ) {
			$k = $bucket( Tz::format( $r['start_ts'], $tz, 'Y-m-d' ) );
			if ( ! isset( $series[ $k ] ) ) {
				continue;
			}
			if ( in_array( $r['status'], array( 'pending', 'confirmed', 'completed' ), true ) ) {
				++$series[ $k ]['bookings'];
				$series[ $k ]['revenue'] += (float) $r['net_paid'];
			} elseif ( in_array( $r['status'], array( 'cancelled', 'no_show' ), true ) ) {
				++$series[ $k ]['cancelled'];
			}
		}
		// Período anterior alineado por posición (bucket i del actual ↔ bucket i del anterior).
		$prev_idx = array();
		$offset   = (int) round( ( strtotime( $from ) - strtotime( $prev_from ) ) / DAY_IN_SECONDS );
		foreach ( $prev_rows as $r ) {
			$shifted = gmdate( 'Y-m-d', strtotime( Tz::format( $r['start_ts'], $tz, 'Y-m-d' ) . ' +' . $offset . ' days' ) );
			$k       = $bucket( $shifted );
			if ( ! isset( $series[ $k ] ) ) {
				continue;
			}
			if ( in_array( $r['status'], array( 'pending', 'confirmed', 'completed' ), true ) ) {
				$series[ $k ]['prev_revenue'] += (float) $r['net_paid'];
				++$series[ $k ]['prev_bookings'];
			}
		}
		return array_values( $series );
	}

	private function bucket_key( string $date, string $group ): string {
		if ( 'month' === $group ) {
			return substr( $date, 0, 7 );
		}
		if ( 'week' === $group ) {
			$ts  = strtotime( $date . ' UTC' );
			$dow = (int) gmdate( 'N', $ts );
			return gmdate( 'Y-m-d', $ts - ( $dow - 1 ) * DAY_IN_SECONDS );
		}
		return $date;
	}

	private function bucket_label( string $key, string $group ): string {
		if ( 'month' === $group ) {
			return $key;
		}
		return $key; // La UI da formato local a la fecha.
	}

	/** @return array<int,array<string,mixed>> */
	private function upcoming( array $f ): array {
		$list = $this->plugin->bookings()->list_detailed(
			array(
				'from'               => gmdate( 'Y-m-d H:i:s' ),
				'status'             => array( 'pending', 'confirmed' ),
				'branch_id'          => $f['branch_id'] ?? 0,
				'professional_id'    => $f['professional_id'] ?? 0,
				'service_id'         => $f['service_id'] ?? 0,
				'scope_professional' => $f['scope_professional'] ?? null,
				'order_by'           => 'start_at',
				'order'              => 'ASC',
				'per_page'           => 8,
			)
		)['items'];
		return array_map(
			static fn( $b ) => array(
				'id'                 => (int) $b['id'],
				'code'               => $b['code'],
				'status'             => $b['status'],
				'start_ts'           => (int) $b['start_ts'],
				'timezone'           => $b['timezone'],
				'customer_name'      => $b['customer_name'],
				'service_name'       => $b['service_name'],
				'service_color'      => $b['service_color'],
				'professional_name'  => $b['professional_name'],
				'branch_name'        => $b['branch_name'],
				'payment_status'     => $b['payment_status'],
				'total'              => (float) $b['total'],
			),
			$list
		);
	}

	/**
	 * @param array<int,array<string,mixed>>                       $rows
	 * @param array<int,array{available:int,booked:int}> $occ
	 * @return array<int,array<string,mixed>>
	 */
	private function by_professional( array $rows, array $occ ): array {
		$stats = array();
		foreach ( $rows as $r ) {
			$pid = (int) $r['professional_id'];
			$stats[ $pid ] = $stats[ $pid ] ?? array( 'bookings' => 0, 'revenue' => 0.0, 'cancelled' => 0 );
			if ( in_array( $r['status'], array( 'confirmed', 'completed' ), true ) ) {
				++$stats[ $pid ]['bookings'];
				$stats[ $pid ]['revenue'] += (float) $r['net_paid'];
			} elseif ( in_array( $r['status'], array( 'cancelled', 'no_show' ), true ) ) {
				++$stats[ $pid ]['cancelled'];
			}
		}
		$pros = $this->plugin->professionals()->find_many( array_unique( array_merge( array_keys( $stats ), array_keys( $occ ) ) ) );
		$out  = array();
		foreach ( $pros as $pid => $p ) {
			$o     = $occ[ $pid ] ?? array( 'available' => 0, 'booked' => 0 );
			$s     = $stats[ $pid ] ?? array( 'bookings' => 0, 'revenue' => 0.0, 'cancelled' => 0 );
			$out[] = array(
				'id'        => $pid,
				'name'      => $p['name'],
				'color'     => $p['color'],
				'photo_url' => $p['photo_id'] ? (string) wp_get_attachment_image_url( (int) $p['photo_id'], 'thumbnail' ) : '',
				'bookings'  => $s['bookings'],
				'cancelled' => $s['cancelled'],
				'revenue'   => $s['revenue'],
				'occupancy' => $o['available'] > 0 ? min( 100.0, round( $o['booked'] / $o['available'] * 100, 1 ) ) : 0.0,
			);
		}
		usort( $out, static fn( $a, $b ) => $b['bookings'] <=> $a['bookings'] ?: strcmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function by_service( array $rows ): array {
		$stats = array();
		foreach ( $rows as $r ) {
			if ( ! in_array( $r['status'], array( 'confirmed', 'completed', 'pending' ), true ) ) {
				continue;
			}
			$sid           = (int) $r['service_id'];
			$stats[ $sid ] = $stats[ $sid ] ?? array( 'bookings' => 0, 'revenue' => 0.0 );
			++$stats[ $sid ]['bookings'];
			$stats[ $sid ]['revenue'] += (float) $r['net_paid'];
		}
		$svcs = $this->plugin->services()->find_many( array_keys( $stats ) );
		$out  = array();
		foreach ( $stats as $sid => $s ) {
			$out[] = array( 'id' => $sid, 'name' => $svcs[ $sid ]['name'] ?? '—', 'color' => $svcs[ $sid ]['color'] ?? '#14B8A6', 'bookings' => $s['bookings'], 'revenue' => $s['revenue'] );
		}
		usort( $out, static fn( $a, $b ) => $b['bookings'] <=> $a['bookings'] );
		return array_slice( $out, 0, 8 );
	}

	/**
	 * Canal de adquisición a partir de la atribución guardada en cada reserva.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function channels( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			if ( ! in_array( $r['status'], array( 'confirmed', 'completed', 'pending' ), true ) ) {
				continue;
			}
			$name = self::channel_of( $r );
			$out[ $name ] = $out[ $name ] ?? array( 'name' => $name, 'bookings' => 0, 'revenue' => 0.0 );
			++$out[ $name ]['bookings'];
			$out[ $name ]['revenue'] += (float) $r['net_paid'];
		}
		usort( $out, static fn( $a, $b ) => $b['bookings'] <=> $a['bookings'] );
		return array_values( $out );
	}

	/** @param array<string,mixed> $r */
	public static function channel_of( array $r ): string {
		if ( 'admin' === $r['source'] ) {
			return __( 'Manual (administración)', 'booking-pro' );
		}
		$attr = json_decode( (string) ( $r['attribution'] ?? '' ), true );
		$attr = is_array( $attr ) ? $attr : array();
		if ( ! empty( $attr['utm_source'] ) ) {
			return (string) $attr['utm_source'] . ( ! empty( $attr['utm_medium'] ) ? ' / ' . $attr['utm_medium'] : '' );
		}
		if ( ! empty( $attr['gclid'] ) ) {
			return 'google / cpc';
		}
		if ( ! empty( $attr['fbclid'] ) ) {
			return 'facebook / social';
		}
		if ( ! empty( $attr['referrer'] ) ) {
			$host = wp_parse_url( (string) $attr['referrer'], PHP_URL_HOST );
			if ( $host ) {
				return preg_replace( '/^www\./', '', (string) $host ) . ' / referral';
			}
		}
		return __( 'Directo', 'booking-pro' );
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<string,int> fecha => reservas
	 */
	private function activity( array $rows, string $to, string $tz ): array {
		$min = gmdate( 'Y-m-d', strtotime( $to . ' -119 days' ) );
		$out = array();
		foreach ( $rows as $r ) {
			if ( ! in_array( $r['status'], array( 'pending', 'confirmed', 'completed' ), true ) ) {
				continue;
			}
			$d = Tz::format( $r['start_ts'], $tz, 'Y-m-d' );
			if ( $d >= $min ) {
				$out[ $d ] = ( $out[ $d ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * Alertas operativas (no dependen del rango).
	 *
	 * @return array<int,array<string,string>>
	 */
	public function alerts(): array {
		global $wpdb;
		$alerts = array();
		$add    = static function ( string $level, string $title, string $text, string $route = '' ) use ( &$alerts ): void {
			$alerts[] = compact( 'level', 'title', 'text', 'route' );
		};
		$b = Schema::table( 'bookings' );

		$review = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$b} WHERE needs_review = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $review > 0 ) {
			$add( 'danger', __( 'Reservas que requieren tu revisión', 'booking-pro' ), sprintf( /* translators: %d: count */ _n( '%d reserva necesita atención (reembolso pendiente o conflicto de sincronización).', '%d reservas necesitan atención (reembolsos pendientes o conflictos de sincronización).', $review, 'booking-pro' ), $review ), 'bookings?needs_review=1' );
		}
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$b} WHERE status = 'pending' AND start_at > UTC_TIMESTAMP()" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $pending > 0 ) {
			$add( 'warning', __( 'Reservas por aprobar', 'booking-pro' ), sprintf( /* translators: %d: count */ _n( '%d reserva espera tu confirmación.', '%d reservas esperan tu confirmación.', $pending, 'booking-pro' ), $pending ), 'bookings?status=pending' );
		}

		$gw = $this->plugin->payment_service()->gateway();
		if ( 'none' !== Settings::str( 'payments.mode' ) && ( ! $gw || ! $gw->is_configured() ) ) {
			$add( 'danger', __( 'Webpay sin configurar', 'booking-pro' ), __( 'Los pagos en línea están activados pero faltan las credenciales de producción.', 'booking-pro' ), 'integrations' );
		} elseif ( 'integration' === Settings::str( 'payments.webpay_env' ) && 'none' !== Settings::str( 'payments.mode' ) ) {
			$add( 'warning', __( 'Webpay en modo de pruebas', 'booking-pro' ), __( 'Los pagos usan el ambiente de integración de Transbank: no se cobra dinero real.', 'booking-pro' ), 'integrations' );
		}
		if ( 'none' !== Settings::str( 'payments.mode' ) && 0 === \BookingPro\Frontend\Frontend::booking_page_id() ) {
			$add( 'danger', __( 'No hay una página con el formulario de reservas', 'booking-pro' ), __( 'Tras pagar, el cliente vuelve a esa página para ver su confirmación. Crea una página con el shortcode [booking_pro] o elígela en Ajustes.', 'booking-pro' ), 'settings' );
		}
		if ( 'production' === Settings::str( 'payments.webpay_env' ) && ! is_ssl() ) {
			$add( 'danger', __( 'Tu sitio no usa HTTPS', 'booking-pro' ), __( 'Webpay en producción requiere HTTPS en la URL de retorno.', 'booking-pro' ), 'settings' );
		}

		foreach ( $this->plugin->repo( 'google_accounts' )->query( array( 'per_page' => 0 ) )['items'] as $acc ) {
			if ( 'active' !== $acc['status'] ) {
				$add( 'danger', __( 'Google Calendar desconectado', 'booking-pro' ), sprintf( /* translators: %s: email */ __( 'La cuenta %s necesita volver a conectarse.', 'booking-pro' ), $acc['email'] ?: '#' . $acc['id'] ), 'integrations' );
			}
		}

		$beat = Cron::seconds_since_heartbeat();
		if ( null === $beat || $beat > 20 * MINUTE_IN_SECONDS ) {
			$add( 'warning', __( 'Las tareas programadas no están corriendo', 'booking-pro' ), __( 'Los recordatorios y la liberación de cupos dependen de WP-Cron. Configura un cron del servidor que llame a wp-cron.php cada 5 minutos.', 'booking-pro' ), 'settings' );
		}

		$n    = Schema::table( 'notifications' );
		$fail = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$n} WHERE status = 'failed' AND updated_at > %s", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $fail > 0 ) {
			$add( 'warning', __( 'Correos que no se pudieron enviar', 'booking-pro' ), sprintf( /* translators: %d: count */ _n( '%d notificación falló en los últimos 7 días.', '%d notificaciones fallaron en los últimos 7 días.', $fail, 'booking-pro' ), $fail ), 'automations' );
		}

		if ( ! Settings::bool( 'setup.completed' ) && ! Settings::bool( 'setup.dismissed' ) ) {
			$add( 'info', __( 'Termina la configuración inicial', 'booking-pro' ), __( 'Completa el asistente para empezar a recibir reservas.', 'booking-pro' ), 'setup' );
		}
		if ( OAuth::is_configured() === false && '' !== Settings::str( 'google.client_id' ) ) {
			$add( 'info', __( 'Google incompleto', 'booking-pro' ), __( 'Falta el secreto de cliente de Google para conectar calendarios.', 'booking-pro' ), 'integrations' );
		}
		return $alerts;
	}
}
