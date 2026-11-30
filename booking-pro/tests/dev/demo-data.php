<?php
/**
 * SOLO DESARROLLO — Datos de demostración para ver el panel con contenido real.
 *
 *   wp eval-file wp-content/plugins/booking-pro/tests/dev/demo-data.php
 *
 * Inserta sucursales, servicios, profesionales, clientes y ~60 días de reservas y pagos
 * (historial + próximas). NO simula integraciones: las pasarelas y Google no se tocan.
 * ⚠ Vacía las tablas bkp_* antes de insertar.
 */

use BookingPro\Core\Settings;
use BookingPro\Database\Schema;
use BookingPro\Plugin;
use BookingPro\Support\Rut;
use BookingPro\Support\Tz;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
global $wpdb;
$P = Plugin::instance();
mt_srand( 42 );

foreach ( Schema::names() as $n ) {
	$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( $n ) ); // phpcs:ignore
}
delete_option( Settings::OPTION );
delete_option( 'bkp_templates' );

Settings::patch(
	array(
		'business.name'            => 'Clínica Dental Sonríe',
		'business.legal_name'      => 'Servicios Dentales Sonríe SpA',
		'business.tax_id'          => '76.123.456-7',
		'business.phone'           => '+56 2 2345 6789',
		'business.email'           => 'contacto@clinicasonrie.test',
		'business.address'         => 'Av. Providencia 1234, Santiago',
		'payments.mode'            => 'optional',
		'payments.deposit_type'    => 'percent',
		'payments.deposit_value'   => 30,
		'policy.text'              => 'Puedes cancelar o reprogramar gratis hasta 24 horas antes de tu cita.',
		'notifications.reminders'  => array( 24, 2 ),
		'general.booking_page_id'  => 0,
	)
);

$mk = static function ( string $repo, array $row ) use ( $P ): int {
	return $P->repo( $repo )->insert( $row );
};

$b1 = $mk( 'branches', array( 'name' => 'Providencia', 'slug' => 'providencia', 'address' => 'Av. Providencia 1234', 'city' => 'Santiago', 'region' => 'Región Metropolitana', 'country' => 'CL', 'lat' => -33.4263, 'lng' => -70.6166, 'phone' => '+56 2 2345 6789', 'email' => 'providencia@clinicasonrie.test', 'timezone' => 'America/Santiago', 'status' => 'active', 'sort_order' => 1 ) );
$b2 = $mk( 'branches', array( 'name' => 'Las Condes', 'slug' => 'las-condes', 'address' => 'Av. Apoquindo 4500', 'city' => 'Las Condes', 'region' => 'Región Metropolitana', 'country' => 'CL', 'lat' => -33.4132, 'lng' => -70.5780, 'phone' => '+56 2 2987 6543', 'email' => 'lascondes@clinicasonrie.test', 'timezone' => 'America/Santiago', 'status' => 'active', 'sort_order' => 2 ) );

$c1 = $mk( 'categories', array( 'name' => 'Odontología general', 'slug' => 'general', 'sort_order' => 1 ) );
$c2 = $mk( 'categories', array( 'name' => 'Estética dental', 'slug' => 'estetica', 'sort_order' => 2 ) );

$svc = array();
$defs = array(
	array( 'Limpieza dental', 45, 35000, $c1, '#14B8A6', 1, 0, 'Higiene profesional con ultrasonido y pulido.' ),
	array( 'Blanqueamiento dental', 90, 120000, $c2, '#6366F1', 1, 0, 'Blanqueamiento en consulta con luz LED.' ),
	array( 'Evaluación inicial', 30, 15000, $c1, '#0EA5E9', 1, 0, 'Diagnóstico completo y plan de tratamiento.' ),
	array( 'Control de ortodoncia', 30, 40000, $c1, '#F59E0B', 1, 0, 'Ajuste y control de brackets.' ),
	array( 'Consulta online', 30, 20000, $c1, '#EC4899', 1, 1, 'Orientación por videollamada con Google Meet.' ),
	array( 'Taller de higiene infantil', 60, 8000, $c1, '#84CC16', 6, 0, 'Taller grupal para niños de 5 a 10 años.' ),
);
foreach ( $defs as $i => $d ) {
	$id = $mk( 'services', array( 'name' => $d[0], 'slug' => sanitize_title( $d[0] ), 'description' => $d[7], 'category_id' => $d[3], 'duration_min' => $d[1], 'buffer_after_min' => 10, 'price' => $d[2], 'currency' => 'CLP', 'capacity' => $d[5], 'is_online' => $d[6], 'payment_mode' => 'inherit', 'deposit_type' => 'inherit', 'color' => $d[4], 'status' => 'active', 'sort_order' => $i ) );
	$P->services()->set_branches( $id, 4 === $i ? array( $b1, $b2 ) : ( 5 === $i ? array( $b1 ) : array( $b1, $b2 ) ) );
	$svc[ $i ] = array( 'id' => $id, 'dur' => $d[1], 'price' => $d[2], 'color' => $d[4], 'cap' => $d[5] );
}

$pros = array();
$pdefs = array(
	array( 'Dra. Fernanda Soto', 'Odontóloga general', '#0B2A5B', array( $b1 ), 'fernanda@clinicasonrie.test' ),
	array( 'Dr. Matías Rojas', 'Ortodoncista', '#14B8A6', array( $b1, $b2 ), 'matias@clinicasonrie.test' ),
	array( 'Dra. Camila Vera', 'Estética dental', '#6366F1', array( $b2 ), 'camila@clinicasonrie.test' ),
);
foreach ( $pdefs as $i => $d ) {
	$id = $mk( 'professionals', array( 'name' => $d[0], 'title' => $d[1], 'email' => $d[4], 'phone' => '+569 8' . mt_rand( 1000000, 9999999 ), 'bio' => 'Más de 10 años de experiencia.', 'color' => $d[2], 'status' => 'active', 'sort_order' => $i ) );
	$P->professionals()->set_branches( $id, $d[3] );
	$P->professionals()->set_services( $id, array_map( static fn( $s ) => array( 'service_id' => $s['id'] ), $svc ) );
	$rows = array();
	foreach ( $d[3] as $bid ) {
		foreach ( array( 1, 2, 3, 4, 5 ) as $wd ) {
			if ( $bid === $b2 && $i === 1 && $wd < 3 ) {
				continue;
			}
			if ( $bid === $b1 && $i === 1 && $wd >= 3 ) {
				continue;
			}
			$rows[] = array( 'branch_id' => $bid, 'weekday' => $wd, 'start_time' => '09:00', 'end_time' => '13:00' );
			$rows[] = array( 'branch_id' => $bid, 'weekday' => $wd, 'start_time' => '14:00', 'end_time' => '18:00' );
		}
	}
	$P->repo( 'schedules' )->replace( $id, $rows );
	$pros[ $i ] = array( 'id' => $id, 'branches' => $d[3], 'rows' => $rows );
}

// Clientes con RUT válido.
$first = array( 'Camila', 'Sofía', 'Valentina', 'Catalina', 'Javiera', 'Constanza', 'Francisca', 'Antonia', 'Martina', 'Isidora', 'Matías', 'Benjamín', 'Vicente', 'Joaquín', 'Tomás', 'Sebastián', 'Cristóbal', 'Nicolás', 'Felipe', 'Diego', 'Ignacio', 'Agustín', 'Maximiliano', 'Gabriela', 'Daniela' );
$last  = array( 'González', 'Muñoz', 'Rojas', 'Díaz', 'Pérez', 'Soto', 'Contreras', 'Silva', 'Martínez', 'Sepúlveda', 'Morales', 'Rodríguez', 'López', 'Fuentes', 'Hernández', 'Torres', 'Araya', 'Flores', 'Espinoza', 'Valenzuela' );
$custs = array();
for ( $i = 0; $i < 48; $i++ ) {
	$fn   = $first[ $i % count( $first ) ];
	$ln   = $last[ ( $i * 7 ) % count( $last ) ];
	$body = (string) mt_rand( 7000000, 24999999 );
	$id   = $mk(
		'customers',
		array(
			'first_name'        => $fn,
			'last_name'         => $ln,
			'rut'               => $body . '-' . Rut::check_digit( $body ),
			'email'             => strtolower( remove_accents( $fn . '.' . $ln . $i ) ) . '@example.test',
			'phone'             => '+569' . mt_rand( 40000000, 99999999 ),
			'tags'              => 0 === $i % 9 ? array( 'VIP' ) : ( 0 === $i % 7 ? array( 'Ortodoncia' ) : array() ),
			'comm_email'        => 1,
			'comm_whatsapp'     => mt_rand( 0, 1 ),
			'marketing_consent' => mt_rand( 0, 1 ),
			'consent_at'        => gmdate( 'Y-m-d H:i:s', time() - mt_rand( 1, 90 ) * 86400 ),
			'consent_version'   => '1',
		)
	);
	$custs[] = $id;
}

$P->repo( 'coupons' )->insert( array( 'code' => 'BIENVENIDA10', 'description' => '10% para nuevos pacientes', 'type' => 'percent', 'value' => 10, 'usage_limit' => 100, 'per_customer_limit' => 1, 'status' => 'active', 'used_count' => 7, 'service_ids' => array() ) );
$P->repo( 'coupons' )->insert( array( 'code' => 'VERANO5000', 'description' => '$5.000 de descuento en blanqueamiento', 'type' => 'fixed', 'value' => 5000, 'min_amount' => 50000, 'status' => 'active', 'used_count' => 3, 'service_ids' => array( $svc[1]['id'] ) ) );

$tz        = 'America/Santiago';
$sources   = array( array( 'utm_source' => 'google', 'utm_medium' => 'cpc', 'gclid' => 'x' ), array( 'utm_source' => 'instagram', 'utm_medium' => 'social' ), array(), array(), array(), array( 'referrer' => 'https://www.doctoralia.cl/' ), array( 'utm_source' => 'google', 'utm_medium' => 'organic' ) );
$now       = time();
$today     = ( new DateTimeImmutable( 'today', new DateTimeZone( $tz ) ) )->format( 'Y-m-d' );
$count     = 0;
$busy      = array(); // [pro][ts]

for ( $day = -60; $day <= 14; $day++ ) {
	$date = ( new DateTimeImmutable( $today, new DateTimeZone( 'UTC' ) ) )->modify( ( $day >= 0 ? '+' : '' ) . $day . ' days' )->format( 'Y-m-d' );
	$wd   = (int) ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->format( 'N' );
	if ( $wd > 5 ) {
		continue;
	}
	foreach ( $pros as $pi => $p ) {
		$n = mt_rand( 2, 5 ) + ( $day > -10 && $day < 8 ? 1 : 0 );
		for ( $k = 0; $k < $n; $k++ ) {
			$sv   = $svc[ mt_rand( 0, 5 ) ];
			$bid  = $p['branches'][ array_rand( $p['branches'] ) ];
			$hour = array( 9, 9.75, 10.5, 11.25, 14, 14.75, 15.5, 16.25 )[ mt_rand( 0, 7 ) ];
			$h    = (int) floor( $hour );
			$m    = (int) round( ( $hour - $h ) * 60 );
			$ts   = Tz::local_to_ts( $date, sprintf( '%02d:%02d', $h, $m ), $tz );
			$end  = $ts + $sv['dur'] * 60;
			// Evita choques por profesional.
			$clash = false;
			foreach ( $busy[ $pi ] ?? array() as $b ) {
				if ( $ts < $b[1] + 600 && $end + 600 > $b[0] ) {
					$clash = true;
				}
			}
			if ( $clash || $end > Tz::local_to_ts( $date, '18:00', $tz ) + 600 ) {
				continue;
			}
			// El servicio solo existe en ciertas sucursales/días del profesional.
			$has_shift = false;
			foreach ( $p['rows'] as $r ) {
				if ( (int) $r['branch_id'] === $bid && (int) $r['weekday'] === $wd ) {
					$has_shift = true;
				}
			}
			if ( ! $has_shift ) {
				continue;
			}
			$busy[ $pi ][] = array( $ts, $end );

			$past   = $end < $now;
			$roll   = mt_rand( 1, 100 );
			$status = $past ? ( $roll <= 78 ? 'completed' : ( $roll <= 90 ? 'cancelled' : ( $roll <= 95 ? 'no_show' : 'completed' ) ) ) : ( $roll <= 70 ? 'confirmed' : ( $roll <= 88 ? 'pending' : ( $roll <= 94 ? 'cancelled' : 'confirmed' ) ) );
			$total  = $sv['price'] * ( $sv['cap'] > 1 ? mt_rand( 1, 3 ) : 1 );
			$disc   = 0 === mt_rand( 0, 11 ) ? round( $total * 0.1 ) : 0;
			$total -= $disc;
			$paid   = 0;
			$pay_st = 'unpaid';
			$will_pay = in_array( $status, array( 'completed', 'confirmed', 'no_show' ), true ) && mt_rand( 1, 100 ) <= 62;
			if ( $will_pay ) {
				$deposit = mt_rand( 0, 1 ) && $total > 20000;
				$paid    = $deposit ? round( $total * 0.3 ) : $total;
				$pay_st  = $deposit ? 'partial' : 'paid';
			} elseif ( 'cancelled' === $status && mt_rand( 0, 2 ) === 0 ) {
				$paid   = 0;
				$pay_st = 'unpaid';
			}
			$cid  = $custs[ mt_rand( 0, count( $custs ) - 1 ) ];
			$code = BookingPro\Core\Tokens::booking_code();
			$bkid = $P->bookings()->insert(
				array(
					'code'             => $code,
					'customer_id'      => $cid,
					'service_id'       => $sv['id'],
					'professional_id'  => $p['id'],
					'branch_id'        => $bid,
					'start_at'         => Tz::to_mysql( $ts ),
					'end_at'           => Tz::to_mysql( $end ),
					'blocked_start_at' => Tz::to_mysql( $ts ),
					'blocked_end_at'   => Tz::to_mysql( $end + 600 ),
					'timezone'         => $tz,
					'status'           => $status,
					'participants'     => 1,
					'price'            => $total + $disc,
					'discount'         => $disc,
					'total'            => $total,
					'deposit_due'      => $will_pay ? $paid : 0,
					'paid'             => $paid,
					'currency'         => 'CLP',
					'payment_status'   => $pay_st,
					'coupon_code'      => $disc ? 'BIENVENIDA10' : '',
					'source'           => mt_rand( 1, 10 ) > 8 ? 'admin' : 'web',
					'attribution'      => $sources[ array_rand( $sources ) ],
					'cancelled_by'     => 'cancelled' === $status ? ( mt_rand( 0, 1 ) ? 'customer' : 'admin' ) : '',
					'cancel_reason'    => 'cancelled' === $status ? array( 'Cambio de planes', 'Problema de salud', 'No puedo asistir', '' )[ mt_rand( 0, 3 ) ] : '',
					'cancelled_at'     => 'cancelled' === $status ? Tz::to_mysql( $ts - 86400 ) : null,
					'created_at'       => Tz::to_mysql( max( $now - 86400 * 70, $ts - mt_rand( 1, 20 ) * 86400 ) ),
				)
			);
			if ( $paid > 0 ) {
				$P->payments_repo()->insert(
					array(
						'booking_id'         => $bkid,
						'gateway'            => 'webpay',
						'kind'               => 'charge',
						'status'             => 'paid',
						'amount'             => $paid,
						'currency'           => 'CLP',
						'buy_order'          => 'B' . $bkid . 'P' . substr( md5( (string) $bkid ), 0, 10 ),
						'session_id'         => $code,
						'authorization_code' => (string) mt_rand( 100000, 999999 ),
						'card_last4'         => (string) mt_rand( 1000, 9999 ),
						'payment_type'       => array( 'VN', 'VD', 'VC' )[ mt_rand( 0, 2 ) ],
						'installments'       => 0,
						'response_code'      => '0',
						'environment'        => 'integration',
						'paid_at'            => Tz::to_mysql( max( $now - 86400 * 70, $ts - 3 * 86400 ) ),
						'created_at'         => Tz::to_mysql( max( $now - 86400 * 70, $ts - 3 * 86400 ) ),
					)
				);
			}
			++$count;
		}
	}
}
foreach ( $custs as $cid ) {
	$P->customers()->refresh_stats( $cid );
}
$P->repo( 'time_off' )->insert( array( 'professional_id' => 0, 'branch_id' => 0, 'kind' => 'holiday', 'reason' => 'Feriado', 'start_at' => Tz::to_mysql( Tz::local_to_ts( gmdate( 'Y-m-d', strtotime( '+5 days' ) ), '00:00', $tz ) ), 'end_at' => Tz::to_mysql( Tz::local_to_ts( gmdate( 'Y-m-d', strtotime( '+6 days' ) ), '00:00', $tz ) ), 'yearly' => 0 ) );
update_option( 'bkp_cron_heartbeat', time() );
echo "Datos de demostración creados: {$count} reservas.\n";
