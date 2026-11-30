<?php
/**
 * Pruebas de integración: corren DENTRO de WordPress real contra MySQL/MariaDB.
 *
 *   wp eval-file wp-content/plugins/booking-pro/tests/integration/run.php [filtro]
 *
 * ⚠ Vacía las tablas bkp_* del sitio donde se ejecuta. Úsalo solo en un sitio de pruebas.
 * Las llamadas a Transbank se simulan con respuestas en el formato documentado de Webpay Plus
 * (v1.2) interceptando `pre_http_request`; así se prueba la lógica sin red ni dinero.
 */

use BookingPro\Booking\Statuses;
use BookingPro\Core\Crypto;
use BookingPro\Core\Settings;
use BookingPro\Core\Tokens;
use BookingPro\Database\Schema;
use BookingPro\Plugin;
use BookingPro\Support\Tz;

if ( ! defined( 'ABSPATH' ) ) {
	exit( "Ejecutar con wp eval-file\n" );
}
if ( 'wp_test' !== DB_NAME && ! getenv( 'BKP_ALLOW_WIPE' ) ) {
	exit( "Este test borra datos. Define BKP_ALLOW_WIPE=1 para continuar.\n" );
}

global $wpdb;
$P = Plugin::instance();

$GLOBALS['t_pass']  = 0;
$GLOBALS['t_fail']  = 0;
$GLOBALS['t_log']   = array();
$GLOBALS['t_mail']  = array();
$GLOBALS['t_http']  = array();
$GLOBALS['tbk']     = array( 'tx' => array(), 'mode' => 'ok' );
$GLOBALS['t_filter'] = $args[0] ?? '';

function section( string $name ): void {
	echo "\n▸ {$name}\n";
}
function check( $cond, string $msg ): void {
	if ( $cond ) {
		++$GLOBALS['t_pass'];
		echo "  ✓ {$msg}\n";
	} else {
		++$GLOBALS['t_fail'];
		echo "  ✗ {$msg}\n";
	}
}
function eq( $expected, $actual, string $msg ): void {
	if ( $expected === $actual ) {
		check( true, $msg );
	} else {
		check( false, $msg . ' — esperado ' . var_export( $expected, true ) . ', obtenido ' . var_export( $actual, true ) );
	}
}

/** Llamada REST interna. @return array{0:int,1:mixed} */
function api( string $method, string $path, array $body = array(), array $params = array() ): array {
	$req = new WP_REST_Request( $method, '/bkp/v1' . $path );
	foreach ( $params as $k => $v ) {
		$req->set_param( $k, $v );
	}
	if ( $body ) {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	$response = rest_do_request( $req );
	$status   = $response->get_status();
	$data     = rest_get_server()->response_to_data( $response, false );
	// Normaliza objetos (stdClass) a arrays asociativos, como los vería un cliente JSON.
	$data = json_decode( (string) wp_json_encode( $data ), true );
	return array( $status, $data );
}

function as_user( int $id ): void {
	wp_set_current_user( $id );
}

/* ----------------------------------------------------------------------------------------
 * Simulación de Transbank (formato documentado de Webpay Plus REST v1.2)
 * ------------------------------------------------------------------------------------- */
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( 'webpay3gint.transbank.cl' !== $host && 'webpay3g.transbank.cl' !== $host ) {
			return $pre;
		}
		$GLOBALS['t_http'][] = array( 'method' => $args['method'], 'url' => $url, 'headers' => $args['headers'], 'body' => $args['body'] ?? '' );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = '/rswebpaytransaction/api/webpay/v1.2/transactions';
		$out  = static fn( int $code, array $body ) => array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
		);
		$mode = $GLOBALS['tbk']['mode'];
		if ( 'network' === $mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timeout' );
		}
		$hdr = $args['headers'];
		if ( ( $hdr['Tbk-Api-Key-Id'] ?? '' ) === '' || ( $hdr['Tbk-Api-Key-Secret'] ?? '' ) === '' ) {
			return $out( 401, array( 'error_message' => 'Not Authorized' ) );
		}

		if ( 'POST' === $args['method'] && $path === $base ) {
			$b     = json_decode( $args['body'], true );
			$token = bin2hex( random_bytes( 32 ) );
			$GLOBALS['tbk']['tx'][ $token ] = array( 'buy_order' => $b['buy_order'], 'session_id' => $b['session_id'], 'amount' => $b['amount'], 'state' => 'INITIALIZED' );
			return $out( 200, array( 'token' => $token, 'url' => 'webpay' === ( $GLOBALS['tbk']['bad_url'] ?? '' ) ? 'https://evil.example.com/pay' : 'https://webpay3gint.transbank.cl/webpayserver/initTransaction' ) );
		}
		if ( preg_match( '#^' . preg_quote( $base, '#' ) . '/([a-f0-9]+)$#', $path, $m ) ) {
			$token = $m[1];
			$tx    = $GLOBALS['tbk']['tx'][ $token ] ?? null;
			if ( ! $tx ) {
				return $out( 422, array( 'error_message' => 'Transaction not found' ) );
			}
			if ( 'PUT' === $args['method'] ) { // commit
				if ( 'AUTHORIZED' === $tx['state'] ) {
					return $out( 422, array( 'error_message' => 'Transaction already locked by another process' ) );
				}
				$GLOBALS['tbk']['commits'][ $token ] = ( $GLOBALS['tbk']['commits'][ $token ] ?? 0 ) + 1;
				$resp = array(
					'vci'                 => 'TSY',
					'amount'              => $tx['amount'],
					'status'              => 'AUTHORIZED',
					'buy_order'           => $tx['buy_order'],
					'session_id'          => $tx['session_id'],
					'card_detail'         => array( 'card_number' => '6623' ),
					'accounting_date'     => '0522',
					'transaction_date'    => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
					'authorization_code'  => '1213',
					'payment_type_code'   => 'VN',
					'response_code'       => 0,
					'installments_number' => 0,
				);
				if ( 'declined' === $mode ) {
					$resp['status']        = 'FAILED';
					$resp['response_code'] = -1;
					unset( $resp['authorization_code'] );
				} elseif ( 'tampered_amount' === $mode ) {
					$resp['amount'] = 1;
				} elseif ( 'tampered_order' === $mode ) {
					$resp['buy_order'] = 'OTHERORDER';
				}
				if ( 'AUTHORIZED' === $resp['status'] ) {
					$GLOBALS['tbk']['tx'][ $token ]['state'] = 'AUTHORIZED';
				}
				return $out( 200, $resp );
			}
			if ( 'GET' === $args['method'] ) { // status
				return $out( 200, array( 'status' => $tx['state'], 'amount' => $tx['amount'], 'buy_order' => $tx['buy_order'], 'session_id' => $tx['session_id'], 'response_code' => 'AUTHORIZED' === $tx['state'] ? 0 : null ) );
			}
		}
		if ( preg_match( '#^' . preg_quote( $base, '#' ) . '/([a-f0-9]+)/refunds$#', $path, $m ) && 'POST' === $args['method'] ) {
			$b = json_decode( $args['body'], true );
			$GLOBALS['tbk']['refunds'][] = array( 'token' => $m[1], 'amount' => $b['amount'] );
			if ( 'refund_fail' === $mode ) {
				return $out( 422, array( 'error_message' => 'Refund not allowed' ) );
			}
			return $out( 200, array( 'type' => 'REVERSED', 'authorization_code' => '123456', 'authorization_date' => gmdate( 'c' ), 'nullified_amount' => $b['amount'], 'balance' => 0, 'response_code' => 0 ) );
		}
		return $out( 404, array( 'error_message' => 'Unknown route' ) );
	},
	10,
	3
);

// El limitador de tasa se eleva para las pruebas (se prueba aparte con $GLOBALS['t_rl_real']).
add_filter(
	'bkp_rate_limit',
	static fn( $limit ) => empty( $GLOBALS['t_rl_real'] ) ? 100000 : $limit
);

// Captura de correos (sin enviar nada).
add_filter(
	'pre_wp_mail',
	static function ( $null, $atts ) {
		$GLOBALS['t_mail'][] = $atts;
		return true;
	},
	10,
	2
);

function reset_db(): void {
	global $wpdb;
	foreach ( Schema::names() as $n ) {
		$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( $n ) ); // phpcs:ignore
	}
	delete_option( Settings::OPTION );
	delete_option( 'bkp_templates' );
	delete_option( 'bkp_google_jobs' );
	Settings::flush_cache();
	$GLOBALS['t_mail'] = array();
	$GLOBALS['t_http'] = array();
	$GLOBALS['tbk']    = array( 'tx' => array(), 'mode' => 'ok' );
	wp_cache_flush(); // Los transients (rate limits) viven también en la caché de objetos en memoria.
	// Limpia rate limits.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_bkp\_rl\_%' OR option_name LIKE '\_transient\_timeout\_bkp\_rl\_%'" ); // phpcs:ignore
}

/** Próximo lunes (≥ 10 días) en la zona de la sucursal. */
function next_monday( int $min_days = 10 ): string {
	$d = new DateTimeImmutable( '+' . $min_days . ' days', new DateTimeZone( 'America/Santiago' ) );
	while ( 1 !== (int) $d->format( 'N' ) ) {
		$d = $d->modify( '+1 day' );
	}
	return $d->format( 'Y-m-d' );
}

function ts_local( string $date, string $time ): int {
	return Tz::local_to_ts( $date, $time, 'America/Santiago' );
}

/** Crea el escenario base y devuelve ids. @return array<string,int> */
function seed(): array {
	global $P;
	$ids = array();
	as_user( 1 );
	[ $s, $b ] = api( 'POST', '/branches', array( 'name' => 'Sucursal Providencia', 'address' => 'Av. Providencia 1234', 'city' => 'Santiago', 'region' => 'RM', 'timezone' => 'America/Santiago', 'lat' => -33.4263, 'lng' => -70.6166, 'phone' => '+56222223333' ) );
	eq( 201, $s, 'crear sucursal' );
	$ids['branch'] = (int) $b['id'];

	[ $s, $c ] = api( 'POST', '/categories', array( 'name' => 'Dental' ) );
	$ids['cat'] = (int) $c['id'];

	[ $s, $svc ] = api( 'POST', '/services', array( 'name' => 'Limpieza dental', 'duration_min' => 60, 'price' => 35000, 'buffer_after_min' => 10, 'category_id' => $ids['cat'], 'branch_ids' => array( $ids['branch'] ), 'description' => 'Higiene profesional' ) );
	eq( 201, $s, 'crear servicio' );
	$ids['svc'] = (int) $svc['id'];

	[ $s, $grp ] = api( 'POST', '/services', array( 'name' => 'Taller grupal', 'duration_min' => 60, 'price' => 10000, 'capacity' => 4, 'branch_ids' => array( $ids['branch'] ) ) );
	$ids['group'] = (int) $grp['id'];

	[ $s, $on ] = api( 'POST', '/services', array( 'name' => 'Consulta online', 'duration_min' => 30, 'price' => 20000, 'is_online' => true, 'branch_ids' => array( $ids['branch'] ) ) );
	$ids['online'] = (int) $on['id'];

	$schedule = array();
	foreach ( array( 1, 2, 3, 4, 5 ) as $wd ) {
		$schedule[] = array( 'branch_id' => $ids['branch'], 'weekday' => $wd, 'start_time' => '09:00', 'end_time' => '13:00' );
		$schedule[] = array( 'branch_id' => $ids['branch'], 'weekday' => $wd, 'start_time' => '14:00', 'end_time' => '18:00' );
	}
	$links = array(
		array( 'service_id' => $ids['svc'] ),
		array( 'service_id' => $ids['group'] ),
		array( 'service_id' => $ids['online'] ),
	);
	[ $s, $pro ] = api( 'POST', '/professionals', array( 'name' => 'Dra. Fernanda Soto', 'email' => 'fernanda@example.test', 'services' => $links, 'branches' => array( $ids['branch'] ), 'schedule' => $schedule ) );
	eq( 201, $s, 'crear profesional con horario' );
	$ids['pro'] = (int) $pro['id'];

	[ $s, $pro2 ] = api( 'POST', '/professionals', array( 'name' => 'Dr. Matías Rojas', 'email' => 'matias@example.test', 'services' => array( array( 'service_id' => $ids['svc'], 'price_override' => 42000 ) ), 'branches' => array( $ids['branch'] ), 'schedule' => array( array( 'branch_id' => $ids['branch'], 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '11:00' ) ) ) );
	$ids['pro2'] = (int) $pro2['id'];
	return $ids;
}

function public_booking( array $ids, int $start_ts, array $over = array() ): array {
	$body = array_merge(
		array(
			'service_id'      => $ids['svc'],
			'branch_id'       => $ids['branch'],
			'professional_id' => $ids['pro'],
			'start_ts'        => $start_ts,
			'customer'        => array( 'first_name' => 'Camila', 'last_name' => 'Rojas', 'email' => 'camila@example.test', 'phone' => '912345678', 'rut' => '12.345.678-5' ),
			'consent'         => true,
		),
		$over
	);
	return api( 'POST', '/public/bookings', $body );
}

/** Ejecuta un grupo de pruebas si pasa el filtro. */
function group( string $name, callable $fn ): void {
	if ( '' !== $GLOBALS['t_filter'] && false === stripos( $name, $GLOBALS['t_filter'] ) ) {
		return;
	}
	section( $name );
	try {
		$fn();
	} catch ( Throwable $e ) {
		check( false, 'EXCEPCIÓN: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
}

/* ======================================================================================== */

group(
	'Instalación y esquema',
	function () use ( $wpdb ) {
		foreach ( Schema::names() as $n ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( $n ) ) );
			if ( ! $exists ) {
				check( false, "falta la tabla {$n}" );
			}
		}
		check( true, 'las ' . count( Schema::names() ) . ' tablas existen' );
		eq( Schema::VERSION, get_option( 'bkp_db_version' ), 'versión de esquema registrada' );
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', DB_NAME, Schema::table( 'bookings' ) ) );
		eq( 'InnoDB', $engine, 'bookings usa InnoDB (necesario para transacciones y bloqueo)' );
		check( (bool) wp_next_scheduled( 'bkp_tick' ), 'cron bkp_tick programado' );
		check( get_role( 'bkp_receptionist' ) instanceof WP_Role, 'rol Recepcionista creado' );
		check( user_can( 1, 'bkp_refund_payments' ), 'administrador recibió las capacidades' );
	}
);

group(
	'Ajustes y secretos cifrados',
	function () use ( $wpdb ) {
		reset_db();
		Settings::patch( array( 'payments.webpay_api_secret' => 'SUPER-SECRETO-1234', 'business.name' => 'Clínica <b>Demo</b>' ) );
		$raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) );
		check( false === strpos( $raw, 'SUPER-SECRETO-1234' ), 'el secreto NO aparece en texto plano en la BD' );
		check( false !== strpos( $raw, 'bkp1:' ), 'el secreto se guarda cifrado (bkp1:)' );
		eq( 'SUPER-SECRETO-1234', Settings::str( 'payments.webpay_api_secret' ), 'se descifra correctamente en el servidor' );
		as_user( 1 );
		[ $s, $d ] = api( 'GET', '/settings' );
		eq( 200, $s, 'GET /settings' );
		check( false === strpos( wp_json_encode( $d ), 'SUPER-SECRETO' ), 'la API nunca devuelve el secreto' );
		eq( true, $d['secrets']['payments.webpay_api_secret']['set'], 'la API informa que el secreto está definido' );
		eq( '••••1234', $d['secrets']['payments.webpay_api_secret']['hint'], 'pista con últimos 4 caracteres' );
		eq( 'Clínica Demo', Settings::str( 'business.name' ), 'se sanean etiquetas HTML en textos' );
		Settings::patch( array( 'payments.webpay_api_secret' => '' ) );
		eq( 'SUPER-SECRETO-1234', Settings::str( 'payments.webpay_api_secret' ), 'enviar vacío conserva el secreto' );
		Settings::patch( array( 'payments.webpay_api_secret' => '__clear__' ) );
		eq( '', Settings::str( 'payments.webpay_api_secret' ), '__clear__ borra el secreto' );
		Settings::patch( array( 'payments.mode' => 'hack', 'general.slot_interval' => 99999 ) );
		eq( 'none', Settings::str( 'payments.mode' ), 'enum inválido vuelve al valor por defecto' );
		eq( 240, Settings::int( 'general.slot_interval' ), 'enteros se acotan al máximo' );
		eq( '', Crypto::decrypt( 'bkp1:basura' ), 'descifrar basura devuelve vacío sin error' );
	}
);

group(
	'CRUD y validaciones',
	function () {
		reset_db();
		$ids = seed();
		[ $s, $r ] = api( 'POST', '/services', array( 'name' => '', 'duration_min' => 30 ) );
		eq( 422, $s, 'servicio sin nombre → 422' );
		[ $s, $r ] = api( 'POST', '/professionals', array( 'name' => 'X', 'branches' => array( $ids['branch'] ), 'schedule' => array( array( 'branch_id' => $ids['branch'], 'weekday' => 1, 'start_time' => '10:00', 'end_time' => '09:00' ) ) ) );
		eq( 422, $s, 'horario con fin < inicio → 422' );
		[ $s, $r ] = api( 'POST', '/professionals', array( 'name' => 'Y', 'branches' => array( $ids['branch'] ), 'schedule' => array( array( 'branch_id' => $ids['branch'], 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00' ), array( 'branch_id' => $ids['branch'], 'weekday' => 1, 'start_time' => '11:00', 'end_time' => '14:00' ) ) ) );
		eq( 422, $s, 'tramos solapados → 422' );
		[ $s, $r ] = api( 'POST', '/coupons', array( 'code' => 'ab', 'value' => 10 ) );
		eq( 422, $s, 'cupón con código corto → 422' );
		[ $s, $r ] = api( 'POST', '/coupons', array( 'code' => 'bienvenida10', 'type' => 'percent', 'value' => 10 ) );
		eq( 201, $s, 'crear cupón' );
		eq( 'BIENVENIDA10', $r['code'], 'el código se normaliza a mayúsculas' );
		[ $s, $r ] = api( 'POST', '/coupons', array( 'code' => 'BIENVENIDA10', 'value' => 5 ) );
		eq( 422, $s, 'cupón duplicado → 422' );
		[ $s, $r ] = api( 'POST', '/coupons', array( 'code' => 'LOCO', 'type' => 'percent', 'value' => 150 ) );
		eq( 422, $s, 'porcentaje > 100 → 422' );
		[ $s, $r ] = api( 'POST', '/time-off', array( 'professional_id' => $ids['pro'], 'start' => '2030-01-01', 'end' => '2029-12-01' ) );
		eq( 422, $s, 'bloqueo con fin anterior al inicio → 422' );
		[ $s, $r ] = api( 'DELETE', '/branches/' . $ids['branch'] );
		eq( 200, $s, 'eliminar sucursal sin reservas' );
	}
);

group(
	'Disponibilidad con datos reales',
	function () {
		reset_db();
		$ids  = seed();
		$mon  = next_monday();
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'from' => $mon, 'to' => $mon ) );
		eq( 200, $s, 'GET /public/availability' );
		$times = array_map( static fn( $x ) => $x['time'], (array) $d['days'][ $mon ] );
		eq( '09:00', $times[0], 'primer horario 09:00 (hora local de Santiago)' );
		check( in_array( '12:00', $times, true ), '12:00-13:00 cabe en el primer turno' );
		check( ! in_array( '12:30', $times, true ), '12:30 se sale del turno de la mañana' );
		check( ! in_array( '13:00', $times, true ), 'no hay horarios en la colación (13:00-14:00)' );
		check( in_array( '14:00', $times, true ), 'turno de la tarde disponible' );

		// Cualquiera: ambos profesionales a las 09:00.
		[ $s, $d2 ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'from' => $mon, 'to' => $mon ) );
		$slot0 = $d2['days'][ $mon ][0];
		eq( 2, count( $slot0['professional_ids'] ), 'asignación automática: 2 profesionales a las 09:00' );

		// Bloqueo manual 09:00-10:30 del profesional 1.
		as_user( 1 );
		[ $s, $r ] = api( 'POST', '/time-off', array( 'professional_id' => $ids['pro'], 'branch_id' => $ids['branch'], 'start' => $mon . 'T09:00', 'end' => $mon . 'T10:30', 'reason' => 'Reunión' ) );
		eq( 201, $s, 'crear bloqueo manual' );
		as_user( 0 );
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'from' => $mon, 'to' => $mon ) );
		$times = array_map( static fn( $x ) => $x['time'], (array) $d['days'][ $mon ] );
		check( ! in_array( '09:00', $times, true ) && ! in_array( '10:00', $times, true ), 'el bloqueo quita 09:00 y 10:00' );
		check( in_array( '10:30', $times, true ), '10:30 vuelve a estar libre' );

		// Feriado global anual.
		as_user( 1 );
		$tue = gmdate( 'Y-m-d', strtotime( $mon . ' +1 day' ) );
		api( 'POST', '/time-off', array( 'kind' => 'holiday', 'reason' => 'Feriado', 'start' => $tue, 'end' => $tue ) );
		as_user( 0 );
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'from' => $tue, 'to' => $tue ) );
		eq( 0, count( (array) $d['days'] ), 'un feriado global deja el día sin horarios' );

		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => 9999, 'branch_id' => $ids['branch'], 'from' => $mon, 'to' => $mon ) );
		eq( 404, $s, 'servicio inexistente → 404' );
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'from' => '2030-01-01', 'to' => '2031-12-31' ) );
		eq( 400, $s, 'rango demasiado grande → 400' );
	}
);

group(
	'Reserva sin pago y anti doble reserva',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$ts  = ts_local( $mon, '10:00' );
		as_user( 0 );
		[ $s, $r ] = public_booking( $ids, $ts );
		eq( 201, $s, 'crear reserva pública' );
		eq( 'confirmed', $r['booking']['status'], 'queda confirmada (auto-confirmación)' );
		eq( 10, strlen( $r['booking']['code'] ), 'código de 10 caracteres' );
		check( ! isset( $r['booking']['customer_email'] ) && false === strpos( wp_json_encode( $r ), 'camila@example.test' ), 'la vista pública NO expone el correo del cliente' );
		check( false === strpos( wp_json_encode( $r ), '12345678' ), 'la vista pública NO expone el RUT' );
		$code = $r['booking']['code'];

		[ $s, $r2 ] = public_booking( $ids, $ts, array( 'customer' => array( 'first_name' => 'Otra', 'email' => 'otra@example.test', 'phone' => '987654321' ) ) );
		eq( 409, $s, 'mismo profesional y horario → 409 (no hay doble reserva)' );

		// Buffer after 10 min: 11:00 está bloqueado por la reserva 10:00-11:00 + 10 min; 11:00 NO es libre.
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'from' => $mon, 'to' => $mon ) );
		$times = array_map( static fn( $x ) => $x['time'], (array) $d['days'][ $mon ] );
		check( ! in_array( '10:00', $times, true ) && ! in_array( '10:30', $times, true ), '10:00 y 10:30 ocupados' );
		check( ! in_array( '11:00', $times, true ), '11:00 queda bloqueado por el buffer posterior (+10 min)' );
		check( in_array( '11:15', $times, true ) || in_array( '11:30', $times, true ), 'más tarde vuelve a haber horarios' );

		// Auto-asignación: ocupa al profesional 2 a la misma hora.
		[ $s, $r3 ] = public_booking( $ids, $ts, array( 'professional_id' => 0, 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		eq( 201, $s, 'asignación automática usa al otro profesional' );
		check( (int) $r3['booking']['professional']['id'] === $ids['pro2'], 'se asignó al profesional libre' );
		// Y ahora ya no hay nadie.
		[ $s, $r4 ] = public_booking( $ids, $ts, array( 'professional_id' => 0, 'customer' => array( 'first_name' => 'Ana', 'email' => 'ana@example.test', 'phone' => '911113333' ) ) );
		eq( 409, $s, 'sin profesionales libres → 409' );

		// Cliente reutilizado por correo (no duplica).
		$cust = $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'customers' ) . " WHERE email = 'camila@example.test'" );
		eq( '1', $cust, 'un solo cliente por correo' );

		// Validaciones de datos.
		$mon2 = ts_local( $mon, '15:00' );
		[ $s, $r ] = public_booking( $ids, $mon2, array( 'customer' => array( 'first_name' => 'X', 'email' => 'malcorreo', 'phone' => '912345678' ) ) );
		eq( 400, $s, 'correo inválido → 400' );
		[ $s, $r ] = public_booking( $ids, $mon2, array( 'customer' => array( 'first_name' => 'X', 'email' => 'x@example.test', 'phone' => '912345678', 'rut' => '12.345.678-9' ) ) );
		eq( 400, $s, 'RUT con dígito verificador incorrecto → 400' );
		[ $s, $r ] = public_booking( $ids, $mon2, array( 'consent' => false ) );
		eq( 400, $s, 'sin consentimiento → 400' );
		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '12:30' ) );
		eq( 409, $s, 'horario fuera de turno (12:30 + 60 > 13:00) → 409' );
		[ $s, $r ] = public_booking( $ids, time() + 600 );
		eq( 409, $s, 'horario dentro de la anticipación mínima → 409' );

		// Gestión con token.
		[ $s, $v ] = api( 'GET', '/public/bookings/' . $code, array(), array( 'k' => 'incorrecto' ) );
		eq( 404, $s, 'token incorrecto → 404' );
		$b   = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . Schema::table( 'bookings' ) . ' WHERE code = %s', $code ), ARRAY_A );
		$key = Tokens::booking( $b );
		[ $s, $v ] = api( 'GET', '/public/bookings/' . $code, array(), array( 'k' => $key ) );
		eq( 200, $s, 'token correcto → 200' );
		eq( 'Camila', $v['customer_first_name'], 'la vista trae solo el nombre de pila' );

		// Registro de correos encolados: cliente + admin + profesional.
		$rows = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) . " WHERE booking_id = {$b['id']}" );
		check( $rows >= 3, "se encolaron correos para cliente, admin y profesional ({$rows})" );
	}
);

group(
	'Concurrencia real (procesos paralelos)',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$ts  = ts_local( $mon, '11:00' );
		$n   = 8;
		$wp  = getenv( 'BKP_WPX' ) ?: '';
		if ( '' === $wp ) {
			check( true, 'omitido (define BKP_WPX con la ruta del wrapper de wp-cli)' );
			return;
		}
		$script = sys_get_temp_dir() . '/bkp_race_' . getmypid() . '.php';
		file_put_contents(
			$script,
			'<?php $go = (float) getenv("BKP_GO"); while (microtime(true) < $go) { usleep(200); }
$r = BookingPro\Plugin::instance()->booking_service()->create(array("service_id"=>' . $ids['svc'] . ',"branch_id"=>' . $ids['branch'] . ',"professional_id"=>' . $ids['pro'] . ',"start_ts"=>' . $ts . ',"customer"=>array("first_name"=>"Racer","email"=>"racer".getmypid()."@example.test","phone"=>"912345678"),"consent"=>true,"source"=>"web"));
echo is_wp_error($r) ? "FAIL:".$r->get_error_code() : "OK:".$r["booking"]["code"]; echo "\n";'
		);
		$go    = microtime( true ) + 6.0;
		$procs = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$desc = array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
			$p    = proc_open( 'BKP_GO=' . $go . ' ' . escapeshellarg( $wp ) . ' eval-file ' . escapeshellarg( $script ), $desc, $pipes );
			$procs[] = array( $p, $pipes );
		}
		$ok   = 0;
		$fail = 0;
		foreach ( $procs as [ $p, $pipes ] ) {
			$out = trim( (string) stream_get_contents( $pipes[1] ) );
			stream_get_contents( $pipes[2] );
			proc_close( $p );
			if ( 0 === strpos( $out, 'OK:' ) ) {
				++$ok;
			} elseif ( false !== strpos( $out, 'FAIL:bkp_unavailable' ) ) {
				++$fail;
			} else {
				echo "    salida inesperada: {$out}\n";
			}
		}
		@unlink( $script ); // phpcs:ignore
		eq( 1, $ok, "{$n} procesos simultáneos sobre el mismo horario: exactamente 1 reserva gana" );
		eq( $n - 1, $fail, 'el resto recibe "no disponible"' );
		$count = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'bookings' ) . " WHERE professional_id = {$ids['pro']} AND start_at = '" . Tz::to_mysql( $ts ) . "'" );
		eq( 1, $count, 'la BD contiene una sola reserva en ese horario' );
	}
);

group(
	'Cupones, grupales y abonos',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		as_user( 1 );
		api( 'POST', '/coupons', array( 'code' => 'PROMO20', 'type' => 'percent', 'value' => 20, 'usage_limit' => 1 ) );
		api( 'POST', '/coupons', array( 'code' => 'SOLOOTRO', 'type' => 'fixed', 'value' => 5000, 'service_ids' => array( $ids['group'] ) ) );
		as_user( 0 );

		[ $s, $q ] = api( 'POST', '/public/quote', array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'coupon_code' => 'promo20' ) );
		eq( 200, $s, 'cotizar con cupón' );
		eq( 7000.0, (float) $q['discount'], '20% de 35.000 = 7.000' );
		eq( 28000.0, (float) $q['total'], 'total 28.000' );
		[ $s, $q2 ] = api( 'POST', '/public/quote', array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'coupon_code' => 'SOLOOTRO' ) );
		check( '' !== $q2['coupon_message'] && 0.0 === (float) $q2['discount'], 'cupón restringido a otro servicio se rechaza' );
		[ $s, $q3 ] = api( 'POST', '/public/quote', array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro2'], 'coupon_code' => '' ) );
		eq( 42000.0, (float) $q3['total'], 'precio específico del profesional (override) 42.000' );

		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'coupon_code' => 'PROMO20' ) );
		eq( 201, $s, 'reserva con cupón' );
		eq( 28000.0, (float) $r['booking']['total'], 'el total se calcula en el servidor' );
		[ $s, $r2 ] = public_booking( $ids, ts_local( $mon, '15:00' ), array( 'coupon_code' => 'PROMO20', 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		eq( 400, $s, 'cupón con límite de 1 uso no se puede reutilizar' );

		// Manipulación: el cliente intenta mandar su propio precio.
		[ $s, $r3 ] = public_booking( $ids, ts_local( $mon, '16:00' ), array( 'price' => 1, 'total' => 1, 'discount' => 99999, 'customer' => array( 'first_name' => 'Hack', 'email' => 'hack@example.test', 'phone' => '911112222' ) ) );
		eq( 35000.0, (float) $r3['booking']['total'], 'campos price/total/discount enviados por el cliente se ignoran' );

		// Grupal: capacidad 4.
		$gts = ts_local( $mon, '12:00' );
		$okc = 0;
		foreach ( array( 2, 2, 1 ) as $i => $people ) {
			[ $s, $g ] = public_booking( $ids, $gts, array( 'service_id' => $ids['group'], 'participants' => $people, 'customer' => array( 'first_name' => 'G' . $i, 'email' => "g{$i}@example.test", 'phone' => '91111000' . $i ) ) );
			if ( 201 === $s ) {
				++$okc;
			}
		}
		eq( 2, $okc, 'grupal: 2+2 personas llenan el cupo de 4; la tercera reserva se rechaza' );
		[ $s, $r ] = public_booking( $ids, $gts, array( 'service_id' => $ids['group'], 'participants' => 9 ) );
		eq( 400, $s, 'más personas que la capacidad → 400' );

		// Abono 30% obligatorio.
		Settings::patch( array( 'payments.mode' => 'required', 'payments.deposit_type' => 'percent', 'payments.deposit_value' => 30, 'payments.allow_full' => true ) );
		[ $s, $q4 ] = api( 'POST', '/public/quote', array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'] ) );
		eq( 10500.0, (float) $q4['terms']['deposit'], 'abono 30% de 35.000 = 10.500' );
		eq( 'required', $q4['terms']['mode'], 'modo obligatorio' );
	}
);

group(
	'Webpay Plus: flujo de pago completo',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		Settings::patch( array( 'payments.mode' => 'required', 'payments.deposit_type' => 'percent', 'payments.deposit_value' => 30, 'general.hold_minutes' => 15 ) );
		as_user( 0 );

		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '10:00' ), array( 'pay_option' => 'deposit' ) );
		eq( 201, $s, 'crear reserva con pago requerido' );
		eq( 'pending_payment', $r['booking']['status'], 'queda "esperando pago" (cupo retenido)' );
		eq( 10500.0, (float) $r['amount_due'], 'se cobra el abono calculado en servidor' );
		check( ! empty( $r['checkout']['redirect']['url'] ), 'devuelve URL de Webpay' );
		eq( 'webpay3gint.transbank.cl', wp_parse_url( $r['checkout']['redirect']['url'], PHP_URL_HOST ), 'URL del ambiente de integración' );
		eq( 'POST', $r['checkout']['redirect']['method'], 'redirección por POST con token_ws' );
		$token = $r['checkout']['redirect']['fields']['token_ws'];
		$code  = $r['booking']['code'];

		// Qué se envió a Transbank.
		$call = $GLOBALS['t_http'][0];
		eq( 'POST', $call['method'], 'create: POST' );
		eq( '597055555532', $call['headers']['Tbk-Api-Key-Id'], 'cabecera Tbk-Api-Key-Id (código de comercio de integración)' );
		eq( 64, strlen( $call['headers']['Tbk-Api-Key-Secret'] ), 'cabecera Tbk-Api-Key-Secret presente' );
		$sent = json_decode( $call['body'], true );
		eq( 10500, $sent['amount'], 'monto entero en CLP' );
		check( strlen( $sent['buy_order'] ) <= 26, 'buy_order ≤ 26 caracteres (' . $sent['buy_order'] . ')' );
		eq( $code, $sent['session_id'], 'session_id = código de la reserva' );
		check( false !== strpos( $sent['return_url'], 'bkp_endpoint=webpay_return' ), 'return_url apunta al endpoint del plugin' );

		// El horario retenido no se puede tomar.
		[ $s, $x ] = public_booking( $ids, ts_local( $mon, '10:00' ), array( 'pay_option' => 'deposit', 'customer' => array( 'first_name' => 'Otro', 'email' => 'otro@example.test', 'phone' => '911112222' ) ) );
		eq( 409, $s, 'mientras está en retención nadie más puede tomar el horario' );

		// Retorno con token → commit servidor a servidor.
		$res = $P = Plugin::instance();
		$out = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $token ) );
		eq( 'paid', $out['result'], 'commit AUTHORIZED → pagado' );
		$b = $P->booking_service()->get( (int) $out['booking']['id'] );
		eq( 'confirmed', $b['status'], 'la reserva pasa a confirmada' );
		eq( 10500.0, (float) $b['paid'], 'pagado = 10.500' );
		eq( 'partial', $b['payment_status'], 'estado de pago: abono (partial)' );
		$pay = $P->payments_repo()->for_booking( (int) $b['id'] )[0];
		eq( '1213', $pay['authorization_code'], 'se registra el código de autorización' );
		eq( '6623', $pay['card_last4'], 'solo los últimos 4 dígitos de la tarjeta' );
		eq( 'VN', $pay['payment_type'], 'tipo de pago' );
		check( ! isset( $pay['raw']['card_detail'] ), 'el número de tarjeta no queda en el JSON crudo' );

		// Idempotencia: recargar el retorno no vuelve a llamar al commit.
		$commits_before = (int) ( $GLOBALS['tbk']['commits'][ $token ] ?? 0 );
		$again          = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $token ) );
		eq( 'paid', $again['result'], 'retorno repetido → mismo resultado' );
		eq( $commits_before, (int) $GLOBALS['tbk']['commits'][ $token ], 'NO se vuelve a ejecutar el commit (idempotente)' );
		$paid_rows = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'payments' ) . " WHERE booking_id = {$b['id']} AND status = 'paid' AND kind = 'charge'" );
		eq( 1, $paid_rows, 'un solo pago registrado' );

		// Correos: confirmación + pago recibido.
		$P->notifier()->process_queue( 50 );
		$subjects = implode( ' | ', array_map( static fn( $m ) => (string) $m['subject'], $GLOBALS['t_mail'] ) );
		check( false !== strpos( $subjects, 'Reserva confirmada' ), 'correo de confirmación enviado' );
		check( false !== strpos( $subjects, 'Pago recibido' ), 'correo de pago recibido enviado' );

		// Comprobante accesible solo con token.
		$receipt = $P->payment_service()->receipt_url( $pay );
		check( false !== strpos( $receipt, 'bkp_endpoint=receipt' ), 'URL de comprobante generada' );
		check( \BookingPro\Core\Tokens::receipt_ok( $pay, \BookingPro\Core\Tokens::receipt( $pay ) ), 'token de comprobante válido' );
		check( ! \BookingPro\Core\Tokens::receipt_ok( $pay, 'x' ), 'token de comprobante inválido rechazado' );
	}
);

group(
	'Webpay Plus: rechazos, abandono y manipulación',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$P   = Plugin::instance();
		Settings::patch( array( 'payments.mode' => 'required' ) );
		as_user( 0 );
		$day = static fn( int $i ) => next_monday( 10 + 7 * $i ); // Un lunes distinto por escenario: los buffers no se pisan.

		// 1) Pago rechazado.
		$GLOBALS['tbk']['mode'] = 'declined';
		[ $s, $r ] = public_booking( $ids, ts_local( $day( 0 ), '10:00' ) );
		$token = $r['checkout']['redirect']['fields']['token_ws'];
		$out   = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $token ) );
		eq( 'failed', $out['result'], 'rechazo → failed' );
		$b = $P->booking_service()->get( (int) $out['booking']['id'] );
		eq( 'pending_payment', $b['status'], 'la reserva sigue esperando pago (no se confirma)' );
		eq( 0.0, (float) $b['paid'], 'no se registra dinero' );
		$pay = $P->payments_repo()->for_booking( (int) $b['id'] )[0];
		eq( 'failed', $pay['status'], 'pago marcado como fallido' );
		check( '' !== $pay['failure_reason'], 'se guarda el motivo del rechazo' );
		$GLOBALS['tbk']['mode'] = 'ok';

		// Reintento de pago sobre la misma reserva.
		$key = Tokens::booking( $b );
		[ $s, $retry ] = api( 'POST', '/public/bookings/' . $b['code'] . '/pay', array( 'k' => $key ) );
		eq( 200, $s, 'reintentar pago' );
		$token2 = $retry['checkout']['redirect']['fields']['token_ws'];
		$out2   = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $token2 ) );
		eq( 'paid', $out2['result'], 'el segundo intento paga' );
		eq( 'confirmed', $P->booking_service()->get( (int) $b['id'] )['status'], 'reserva confirmada tras reintento' );

		// 2) Usuario aborta en Webpay (TBK_TOKEN + TBK_ORDEN_COMPRA).
		[ $s, $r2 ] = public_booking( $ids, ts_local( $day( 1 ), '11:30' ), array( 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		$tok  = $r2['checkout']['redirect']['fields']['token_ws'];
		$p2   = $P->payments_repo()->for_booking( (int) $P->bookings()->find_by_code( $r2['booking']['code'] )['id'] )[0];
		$out3 = $P->payment_service()->handle_return( 'webpay', array( 'TBK_TOKEN' => $tok, 'TBK_ORDEN_COMPRA' => $p2['buy_order'], 'TBK_ID_SESION' => $r2['booking']['code'] ) );
		eq( 'aborted', $out3['result'], 'abandono → aborted' );
		eq( 'cancelled', $P->payments_repo()->find( (int) $p2['id'] )['status'], 'pago cancelado' );
		eq( 'pending_payment', $P->booking_service()->get( (int) $p2['booking_id'] )['status'], 'la reserva conserva el cupo hasta que expire' );

		// 3) Timeout del formulario (solo TBK_ORDEN_COMPRA y TBK_ID_SESION).
		[ $s, $r3 ] = public_booking( $ids, ts_local( $day( 2 ), '14:00' ), array( 'customer' => array( 'first_name' => 'Ana', 'email' => 'ana@example.test', 'phone' => '911113333' ) ) );
		$p3   = $P->payments_repo()->for_booking( (int) $P->bookings()->find_by_code( $r3['booking']['code'] )['id'] )[0];
		$out4 = $P->payment_service()->handle_return( 'webpay', array( 'TBK_ORDEN_COMPRA' => $p3['buy_order'], 'TBK_ID_SESION' => $r3['booking']['code'] ) );
		eq( 'timeout', $out4['result'], 'timeout → timeout' );

		// 4) Token inventado en el navegador.
		$out5 = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => str_repeat( 'a', 64 ) ) );
		eq( 'error', $out5['result'], 'token desconocido → error (nunca confirma)' );
		check( null === $out5['booking'], 'no revela ninguna reserva' );

		// 5) Parámetros maliciosos.
		$out6 = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => "' OR 1=1 --" ) );
		eq( 'error', $out6['result'], 'token con inyección SQL se descarta por formato' );

		// 6) Transbank devuelve un monto distinto al de nuestra BD.
		$GLOBALS['tbk']['mode'] = 'tampered_amount';
		[ $s, $r4 ] = public_booking( $ids, ts_local( $day( 3 ), '15:00' ), array( 'customer' => array( 'first_name' => 'Eva', 'email' => 'eva@example.test', 'phone' => '911114444' ) ) );
		$out7 = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $r4['checkout']['redirect']['fields']['token_ws'] ) );
		eq( 'failed', $out7['result'], 'monto distinto al esperado → se rechaza' );
		eq( 'pending_payment', $P->booking_service()->get( (int) $out7['booking']['id'] )['status'], 'la reserva NO se confirma con monto inconsistente' );
		check( ! empty( $GLOBALS['tbk']['refunds'] ), 'se intenta revertir la transacción inconsistente en Transbank' );

		// 7) buy_order distinto.
		$GLOBALS['tbk']['mode'] = 'tampered_order';
		[ $s, $r5 ] = public_booking( $ids, ts_local( $day( 4 ), '16:30' ), array( 'customer' => array( 'first_name' => 'Pía', 'email' => 'pia@example.test', 'phone' => '911115555' ) ) );
		$out8 = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $r5['checkout']['redirect']['fields']['token_ws'] ) );
		eq( 'failed', $out8['result'], 'orden de compra distinta → se rechaza' );
		$GLOBALS['tbk']['mode'] = 'ok';

		// 8) URL de pago fuera de transbank.cl.
		$GLOBALS['tbk']['bad_url'] = 'webpay';
		[ $s, $r6 ] = public_booking( $ids, ts_local( $day( 5 ), '17:00' ), array( 'customer' => array( 'first_name' => 'Zoe', 'email' => 'zoe@example.test', 'phone' => '911116666' ) ) );
		eq( 502, $s, 'URL de pago ajena a Transbank → error, nunca se redirige' );
		$GLOBALS['tbk']['bad_url'] = '';
		eq( 'cancelled', $P->bookings()->find( (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(id) FROM ' . Schema::table( 'bookings' ) ) )['status'], 'la reserva retenida se libera si no se pudo iniciar el pago' );

		// 9) Falla de red con Transbank.
		$GLOBALS['tbk']['mode'] = 'network';
		[ $s, $r7 ] = public_booking( $ids, ts_local( $day( 6 ), '17:00' ), array( 'customer' => array( 'first_name' => 'Zoe', 'email' => 'zoe@example.test', 'phone' => '911116666' ) ) );
		eq( 502, $s, 'caída de red → 502 con mensaje amable' );
		$GLOBALS['tbk']['mode'] = 'ok';
	}
);

group(
	'Expiración de retención y reconciliación',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$P   = Plugin::instance();
		Settings::patch( array( 'payments.mode' => 'required' ) );
		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '10:00' ) );
		$b  = $P->bookings()->find_by_code( $r['booking']['code'] );
		$GLOBALS['wpdb']->update( Schema::table( 'bookings' ), array( 'hold_expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $b['id'] ) );

		// Vencida pero aún sin procesar: el horario ya queda libre para otros.
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'from' => $mon, 'to' => $mon ) );
		check( in_array( '10:00', array_map( static fn( $x ) => $x['time'], (array) $d['days'][ $mon ] ), true ), 'una retención vencida libera el horario de inmediato' );

		$n = $P->booking_service()->expire_holds();
		eq( 1, $n, 'el cron expira 1 retención' );
		eq( 'expired', $P->bookings()->find( (int) $b['id'] )['status'], 'estado "expirada"' );
		eq( 'cancelled', $P->payments_repo()->for_booking( (int) $b['id'] )[0]['status'], 'el cobro pendiente se cancela' );

		// Pago que llega TARDE (retención expirada) con el horario aún libre → se revive.
		$token = array_key_last( $GLOBALS['tbk']['tx'] );
		$GLOBALS['wpdb']->update( Schema::table( 'payments' ), array( 'status' => 'pending' ), array( 'booking_id' => $b['id'] ) );
		$out = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $token ) );
		eq( 'paid', $out['result'], 'pago tardío con horario libre → pagado' );
		eq( 'confirmed', $P->bookings()->find( (int) $b['id'] )['status'], 'la reserva expirada se reactiva' );

		// Pago tardío pero el horario fue tomado por otra persona → conflicto + reembolso automático.
		[ $s, $r2 ] = public_booking( $ids, ts_local( $mon, '15:00' ), array( 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		$b2 = $P->bookings()->find_by_code( $r2['booking']['code'] );
		$t2 = array_key_last( $GLOBALS['tbk']['tx'] );
		$GLOBALS['wpdb']->update( Schema::table( 'bookings' ), array( 'hold_expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $b2['id'] ) );
		$P->booking_service()->expire_holds();
		Settings::patch( array( 'payments.mode' => 'none' ) );
		[ $s, $thief ] = public_booking( $ids, ts_local( $mon, '15:00' ), array( 'customer' => array( 'first_name' => 'Ladrón', 'email' => 'ladron@example.test', 'phone' => '911119999' ) ) );
		eq( 201, $s, 'otra persona toma el horario liberado' );
		$GLOBALS['wpdb']->update( Schema::table( 'payments' ), array( 'status' => 'pending' ), array( 'booking_id' => $b2['id'] ) );
		$GLOBALS['tbk']['refunds'] = array();
		$out2 = $P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $t2 ) );
		eq( 'conflict', $out2['result'], 'cobro sobre horario perdido → conflicto' );
		check( ! empty( $GLOBALS['tbk']['refunds'] ), 'se reembolsa automáticamente en Transbank' );
		eq( 'refunded', $P->bookings()->find( (int) $b2['id'] )['payment_status'], 'estado de pago: reembolsado' );
		eq( 'expired', $P->bookings()->find( (int) $b2['id'] )['status'], 'la reserva perdedora no se confirma' );

		// Reconciliación: pago "pending" viejo con transacción ya autorizada en Transbank (se perdió la respuesta).
		Settings::patch( array( 'payments.mode' => 'required' ) );
		[ $s, $r3 ] = public_booking( $ids, ts_local( $mon, '16:30' ), array( 'customer' => array( 'first_name' => 'Eva', 'email' => 'eva@example.test', 'phone' => '911114444' ) ) );
		$b3 = $P->bookings()->find_by_code( $r3['booking']['code'] );
		$t3 = array_key_last( $GLOBALS['tbk']['tx'] );
		$GLOBALS['tbk']['tx'][ $t3 ]['state'] = 'AUTHORIZED';
		$GLOBALS['wpdb']->update( Schema::table( 'payments' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 900 ) ), array( 'booking_id' => $b3['id'] ) );
		$P->payment_service()->expire_stale_payments();
		eq( 'confirmed', $P->bookings()->find( (int) $b3['id'] )['status'], 'el reconciliador confirma una reserva cuyo retorno se perdió' );
	}
);

group(
	'Reprogramar, cancelar y reembolsar',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$P   = Plugin::instance();
		Settings::patch( array( 'payments.mode' => 'required', 'policy.cancel_hours' => 24, 'policy.refund_mode' => 'auto' ) );
		as_user( 0 );
		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '10:00' ), array( 'pay_option' => 'full' ) );
		$P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $r['checkout']['redirect']['fields']['token_ws'] ) );
		$b   = $P->bookings()->find_by_code( $r['booking']['code'] );
		$key = Tokens::booking( $b );
		eq( 'paid', $P->bookings()->find( (int) $b['id'] )['payment_status'], 'pagada completa' );

		// Reprogramar por el cliente.
		[ $s, $v ] = api( 'POST', '/public/bookings/' . $b['code'] . '/reschedule', array( 'k' => $key, 'start_ts' => ts_local( $mon, '11:30' ) ) );
		eq( 200, $s, 'cliente reprograma' );
		eq( Tz::to_mysql( ts_local( $mon, '11:30' ) ), $P->bookings()->find( (int) $b['id'] )['start_at'], 'nueva hora guardada' );
		[ $s, $v ] = api( 'POST', '/public/bookings/' . $b['code'] . '/reschedule', array( 'k' => $key, 'start_ts' => ts_local( $mon, '13:00' ) ) );
		eq( 409, $s, 'reprogramar a un horario no disponible → 409' );

		// Otro cliente ocupa 10:00; el primero puede volver a pedirlo si está libre y no choca consigo mismo.
		[ $s, $v ] = api( 'POST', '/public/bookings/' . $b['code'] . '/reschedule', array( 'k' => $key, 'start_ts' => ts_local( $mon, '11:45' ) ) );
		eq( 200, $s, 'reprogramar solapando con su propio horario actual es válido' );

		// Dentro de la ventana de no-cancelación.
		$GLOBALS['wpdb']->update( Schema::table( 'bookings' ), array( 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 3 * 3600 ), 'end_at' => gmdate( 'Y-m-d H:i:s', time() + 4 * 3600 ), 'blocked_start_at' => gmdate( 'Y-m-d H:i:s', time() + 3 * 3600 ), 'blocked_end_at' => gmdate( 'Y-m-d H:i:s', time() + 4 * 3600 ) ), array( 'id' => $b['id'] ) );
		[ $s, $v ] = api( 'POST', '/public/bookings/' . $b['code'] . '/cancel', array( 'k' => $key ) );
		eq( 403, $s, 'cancelar a menos de 24 h → 403 (política)' );
		[ $s, $v ] = api( 'POST', '/public/bookings/' . $b['code'] . '/reschedule', array( 'k' => $key, 'start_ts' => ts_local( $mon, '16:00' ) ) );
		eq( 403, $s, 'reprogramar a menos de 24 h → 403 (política)' );

		// Admin sí puede, y reembolsa.
		as_user( 1 );
		[ $s, $c ] = api( 'POST', '/bookings/' . $b['id'] . '/cancel', array( 'reason' => 'Paciente enfermo', 'refund' => true ) );
		eq( 200, $s, 'admin cancela' );
		$fresh = $P->bookings()->find( (int) $b['id'] );
		eq( 'cancelled', $fresh['status'], 'estado cancelada' );
		eq( 'refunded', $fresh['payment_status'], 'reembolso total aplicado' );
		eq( 35000.0, (float) $fresh['refunded'], 'reembolsado 35.000' );
		eq( 35000, (int) end( $GLOBALS['tbk']['refunds'] )['amount'], 'Transbank recibió la anulación por 35.000' );

		// Reembolso parcial manual sobre otro pago.
		[ $s, $r2 ] = public_booking( $ids, ts_local( $mon, '15:00' ), array( 'pay_option' => 'full', 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		as_user( 0 );
		$P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $r2['checkout']['redirect']['fields']['token_ws'] ) );
		as_user( 1 );
		$b2  = $P->bookings()->find_by_code( $r2['booking']['code'] );
		$pay = $P->payments_repo()->for_booking( (int) $b2['id'] )[0];
		[ $s, $rf ] = api( 'POST', '/payments/' . $pay['id'] . '/refund', array( 'amount' => 5000, 'reason' => 'Descuento por demora' ) );
		eq( 201, $s, 'reembolso parcial' );
		eq( 'partially_refunded', $P->bookings()->find( (int) $b2['id'] )['payment_status'], 'estado: reembolso parcial' );
		[ $s, $rf ] = api( 'POST', '/payments/' . $pay['id'] . '/refund', array( 'amount' => 99999 ) );
		eq( 400, $s, 'no se puede reembolsar más de lo pagado' );
		[ $s, $rf ] = api( 'POST', '/payments/' . $pay['id'] . '/refund', array( 'amount' => 30000 ) );
		eq( 201, $s, 'reembolsar el saldo restante' );
		[ $s, $rf ] = api( 'POST', '/payments/' . $pay['id'] . '/refund', array( 'amount' => 1 ) );
		eq( 400, $s, 'ya no queda nada por reembolsar' );

		// El cliente cancela a tiempo: el reembolso automático ya figura en la respuesta que pinta la página pública.
		as_user( 0 );
		[ $s, $r4 ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'pay_option' => 'full', 'customer' => array( 'first_name' => 'Rosa', 'email' => 'rosa@example.test', 'phone' => '911114444' ) ) );
		eq( 201, $s, 'reserva de apoyo con pago' . ( 201 !== $s ? ' → ' . wp_json_encode( $r4 ) : '' ) );
		$P->payment_service()->handle_return( 'webpay', array( 'token_ws' => $r4['checkout']['redirect']['fields']['token_ws'] ) );
		$b4 = $P->bookings()->find_by_code( $r4['booking']['code'] );
		[ $s, $cv ] = api( 'POST', '/public/bookings/' . $b4['code'] . '/cancel', array( 'k' => Tokens::booking( $b4 ) ) );
		eq( 200, $s, 'el cliente cancela con reembolso automático' );
		eq( 'cancelled', $cv['booking']['status'], 'la respuesta trae la reserva cancelada' );
		eq( (float) $b4['total'], (float) $cv['booking']['refunded'], 'y ya refleja el reembolso (no el estado previo)' );
		as_user( 1 );

		// Pago manual (efectivo) confirma una reserva pendiente.
		Settings::patch( array( 'general.auto_confirm' => false, 'payments.mode' => 'none' ) );
		[ $s, $r3 ] = public_booking( $ids, ts_local( $mon, '16:30' ), array( 'customer' => array( 'first_name' => 'Ana', 'email' => 'ana@example.test', 'phone' => '911113333' ) ) );
		eq( 'pending', $r3['booking']['status'], 'sin auto-confirmación queda pendiente' );
		as_user( 1 );
		$b3 = $P->bookings()->find_by_code( $r3['booking']['code'] );
		[ $s, $m ] = api( 'POST', '/bookings/' . $b3['id'] . '/payments', array( 'amount' => 35000, 'method' => 'cash' ) );
		eq( 201, $s, 'registrar pago en efectivo' );
		eq( 'confirmed', $P->bookings()->find( (int) $b3['id'] )['status'], 'el pago manual confirma la reserva' );
		eq( 'paid', $P->bookings()->find( (int) $b3['id'] )['payment_status'], 'pagada' );
	}
);

group(
	'Notificaciones: plantillas, XSS, recordatorios',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$P   = Plugin::instance();
		as_user( 1 );
		Settings::patch( array( 'notifications.reminders' => array( 24, 2 ), 'business.name' => 'Clínica Demo' ) );
		[ $s, $t ] = api( 'PUT', '/templates/booking_confirmed', array( 'subject' => 'Hola {{customer_first_name}}, tu cita {{booking_code}}', 'body' => '<p>{{customer_name}} · {{service_name}} · {{date}} {{time}}</p><p><a href="{{manage_url}}">gestionar</a></p><script>alert(1)</script><a href="javascript:alert(2)">x</a>', 'enabled' => true ) );
		eq( 200, $s, 'guardar plantilla personalizada' );
		$saved = \BookingPro\Notifications\Templates::get( 'booking_confirmed' );
		check( false === strpos( $saved['body'], '<script' ), 'kses elimina <script> de las plantillas' );
		check( false === strpos( $saved['body'], 'javascript:' ), 'kses elimina enlaces javascript:' );

		as_user( 0 );
		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '10:00' ), array( 'customer' => array( 'first_name' => '<img src=x onerror=alert(1)>Juan', 'last_name' => 'O\'Brien "<b>', 'email' => 'juan@example.test', 'phone' => '912345678' ) ) );
		eq( 201, $s, 'reserva con nombre con HTML' );
		$P->notifier()->process_queue( 50 );
		$to_customer = null;
		foreach ( $GLOBALS['t_mail'] as $m ) {
			if ( 'juan@example.test' === $m['to'] ) {
				$to_customer = $m;
			}
		}
		check( null !== $to_customer, 'el cliente recibió correo' );
		check( false !== strpos( (string) $to_customer['subject'], 'Hola' ) && false !== strpos( (string) $to_customer['subject'], $r['booking']['code'] ), 'asunto con variables resueltas' );
		check( false === strpos( (string) $to_customer['message'], '<img src=x' ), 'el HTML del nombre se escapa en el cuerpo (sin XSS)' );
		check( false !== strpos( (string) $to_customer['message'], 'Juan' ), 'el nombre llega saneado (sin etiquetas)' );
		check( false !== strpos( (string) $to_customer['message'], 'bkp_k=' ), 'el correo incluye el enlace de gestión firmado' );

		// Idempotencia de la cola: re-disparar el evento no duplica.
		$b = $P->booking_service()->get( (int) $P->bookings()->find_by_code( $r['booking']['code'] )['id'] );
		$before = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) );
		do_action( 'bkp_booking_confirmed', $b, 'created' );
		do_action( 'bkp_booking_confirmed', $b, 'created' );
		eq( $before, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) ), 'disparar dos veces el mismo evento NO duplica correos' );

		// Recordatorios programados.
		$rem = $GLOBALS['wpdb']->get_results( 'SELECT * FROM ' . Schema::table( 'notifications' ) . " WHERE template = 'booking_reminder' ORDER BY scheduled_at ASC", ARRAY_A );
		eq( 2, count( $rem ), 'dos recordatorios (24 h y 2 h antes)' );
		$start = ts_local( $mon, '10:00' );
		eq( Tz::to_mysql( $start - 24 * 3600 ), $rem[0]['scheduled_at'], 'recordatorio a 24 h exactas' );
		eq( 'pending', $rem[0]['status'], 'queda pendiente hasta su hora' );

		// Reprogramar mueve los recordatorios.
		$P->booking_service()->reschedule( (int) $b['id'], ts_local( $mon, '12:00' ), 'admin' );
		$active = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) . " WHERE template = 'booking_reminder' AND status = 'pending'" );
		eq( 2, $active, 'tras reprogramar quedan 2 recordatorios pendientes (nuevos)' );
		$cancelled = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) . " WHERE template = 'booking_reminder' AND status = 'cancelled'" );
		eq( 2, $cancelled, 'los recordatorios viejos se cancelan' );

		// Recordatorio vencido se envía.
		$GLOBALS['wpdb']->query( 'UPDATE ' . Schema::table( 'notifications' ) . " SET scheduled_at = '" . gmdate( 'Y-m-d H:i:s', time() - 5 ) . "' WHERE template = 'booking_reminder' AND status = 'pending'" );
		$GLOBALS['t_mail'] = array();
		$sent = $P->notifier()->process_queue( 50 );
		check( $sent >= 1, 'el recordatorio vencido se envía' );

		// Cancelar elimina recordatorios y avisa.
		$GLOBALS['t_mail'] = array();
		$P->booking_service()->cancel( (int) $b['id'], 'admin', 'Prueba' );
		$P->notifier()->process_queue( 50 );
		$subj = implode( '|', array_map( static fn( $m ) => (string) $m['subject'], $GLOBALS['t_mail'] ) );
		check( false !== strpos( $subj, 'Reserva cancelada' ), 'correo de cancelación enviado' );
		eq( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) . " WHERE template = 'booking_reminder' AND status = 'pending'" ), 'sin recordatorios pendientes tras cancelar' );

		// Fallo SMTP: reintento con backoff y sin romper la reserva.
		add_filter( 'pre_wp_mail', static function () {
			return false;
		}, 99 );
		[ $s, $r2 ] = public_booking( $ids, ts_local( $mon, '15:00' ), array( 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		eq( 201, $s, 'la reserva se crea aunque el correo vaya a fallar' );
		$P->notifier()->process_queue( 50 );
		$row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . Schema::table( 'notifications' ) . " WHERE recipient = 'luis@example.test' AND template = 'booking_confirmed' ORDER BY id DESC", ARRAY_A );
		eq( 'pending', $row['status'], 'tras un fallo vuelve a pendiente para reintentar' );
		eq( '1', $row['attempts'], 'cuenta un intento' );
		check( $row['scheduled_at'] > gmdate( 'Y-m-d H:i:s' ), 'reintento reprogramado a futuro (backoff)' );
	}
);

group(
	'Seguridad: permisos, nonce y roles',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$P   = Plugin::instance();
		as_user( 0 );
		foreach ( array( '/bookings', '/customers', '/payments', '/dashboard', '/settings', '/services', '/roles', '/audit', '/integrations/status' ) as $path ) {
			[ $s ] = api( 'GET', $path );
			check( in_array( $s, array( 401, 403 ), true ), "anónimo no puede leer {$path} ({$s})" );
		}
		[ $s ] = api( 'POST', '/services', array( 'name' => 'Hack', 'duration_min' => 30 ) );
		check( in_array( $s, array( 401, 403 ), true ), 'anónimo no puede crear servicios' );
		[ $s ] = api( 'POST', '/payments/1/refund', array( 'amount' => 1 ) );
		check( in_array( $s, array( 401, 403 ), true ), 'anónimo no puede reembolsar' );

		// Usuario con rol "suscriptor": sin acceso.
		$sub = wp_insert_user( array( 'user_login' => 'sub_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'sub' . wp_rand() . '@example.test', 'role' => 'subscriber' ) );
		as_user( (int) $sub );
		[ $s ] = api( 'GET', '/bookings' );
		eq( 403, $s, 'suscriptor → 403 en /bookings' );

		// Recepcionista: ve reservas pero no reembolsa ni configura.
		$rec = wp_insert_user( array( 'user_login' => 'rec_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'rec' . wp_rand() . '@example.test', 'role' => 'bkp_receptionist' ) );
		as_user( (int) $rec );
		[ $s ] = api( 'GET', '/bookings' );
		eq( 200, $s, 'recepcionista ve reservas' );
		[ $s ] = api( 'POST', '/payments/1/refund', array( 'amount' => 1 ) );
		eq( 403, $s, 'recepcionista NO puede reembolsar' );
		[ $s ] = api( 'PUT', '/settings', array( 'values' => array( 'business.name' => 'X' ) ) );
		eq( 403, $s, 'recepcionista NO puede cambiar la configuración' );
		[ $s ] = api( 'GET', '/audit' );
		eq( 403, $s, 'recepcionista NO ve la auditoría' );
		[ $s ] = api( 'GET', '/bookings/export' );
		eq( 403, $s, 'recepcionista NO exporta datos' );

		// Profesional: solo sus reservas.
		as_user( 1 );
		[ $s, $r1 ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'professional_id' => $ids['pro'] ) );
		[ $s, $r2 ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'professional_id' => $ids['pro2'], 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		$u = wp_insert_user( array( 'user_login' => 'pro_' . wp_generate_password( 5, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'pro' . wp_rand() . '@example.test', 'role' => 'bkp_professional' ) );
		$P->professionals()->update( $ids['pro'], array( 'wp_user_id' => (int) $u ) );
		as_user( (int) $u );
		[ $s, $list ] = api( 'GET', '/bookings' );
		eq( 200, $s, 'profesional lista reservas' );
		eq( 1, count( $list ), 'el profesional ve SOLO sus reservas' );
		$other = $P->bookings()->find_by_code( $r2['booking']['code'] );
		[ $s ] = api( 'GET', '/bookings/' . $other['id'] );
		eq( 404, $s, 'no puede ver la reserva de otro profesional' );
		[ $s ] = api( 'POST', '/bookings/' . $other['id'] . '/cancel', array( 'reason' => 'x' ) );
		eq( 404, $s, 'no puede cancelar la reserva de otro profesional' );

		// SQL injection en filtros.
		as_user( 1 );
		[ $s, $d ] = api( 'GET', '/bookings', array(), array( 'search' => "x' OR '1'='1", 'status' => "confirmed' OR 1=1 --", 'order_by' => 'id; DROP TABLE wp_users', 'professional_id' => '1 OR 1=1' ) );
		eq( 200, $s, 'filtros con inyección SQL no rompen la consulta' );
		check( 0 === count( $d ), 'y no devuelven filas de más' );
		check( (bool) $GLOBALS['wpdb']->get_var( "SHOW TABLES LIKE '" . $GLOBALS['wpdb']->users . "'" ), 'la tabla de usuarios sigue existiendo' );

		// Cliente anonimizado y exportación CSV sin inyección de fórmulas.
		as_user( 1 );
		$cust = $P->customers()->find_by_email( 'camila@example.test' );
		$P->customers()->update( (int) $cust['id'], array( 'notes' => '=HYPERLINK("http://evil","x")' ) );
		$csv = \BookingPro\Support\Csv::write( array( 'n' ), array( array( '=HYPERLINK("http://evil","x")' ) ) );
		check( false !== strpos( $csv, "'=HYPERLINK" ), 'CSV neutraliza fórmulas' );

		// Webhook de WhatsApp: firma inválida.
		Settings::patch( array( 'whatsapp.app_secret' => 'appsecret', 'whatsapp.verify_token' => 'tok123' ) );
		as_user( 0 );
		$req = new WP_REST_Request( 'POST', '/bkp/v1/webhooks/whatsapp' );
		$req->set_body( '{"entry":[]}' );
		$req->set_header( 'x-hub-signature-256', 'sha256=deadbeef' );
		eq( 403, rest_do_request( $req )->get_status(), 'webhook con firma inválida → 403' );
		$req = new WP_REST_Request( 'POST', '/bkp/v1/webhooks/whatsapp' );
		$body = '{"entry":[]}';
		$req->set_body( $body );
		$req->set_header( 'x-hub-signature-256', 'sha256=' . hash_hmac( 'sha256', $body, 'appsecret' ) );
		eq( 200, rest_do_request( $req )->get_status(), 'webhook con firma válida → 200' );

		// Honeypot y rate limit.
		reset_db();
		$ids = seed();
		as_user( 0 );
		$GLOBALS['t_rl_real'] = true;
		[ $s ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'website' => 'http://spam.example' ) );
		eq( 400, $s, 'honeypot rechaza bots' );
		$limited = false;
		for ( $i = 0; $i < 12; $i++ ) {
			[ $s ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'consent' => false ) );
			if ( 429 === $s ) {
				$limited = true;
				break;
			}
		}
		check( $limited, 'límite de tasa devuelve 429 tras varios intentos' );
		$GLOBALS['t_rl_real'] = false;
		reset_db();
		[ $s ] = api( 'POST', '/public/lookup', array( 'email' => 'nadie@example.test', 'code' => 'AAAAAAAAAA' ) );
		eq( 404, $s, 'lookup con datos erróneos → 404 genérico' );
	}
);

group(
	'Página de retorno del formulario',
	function () {
		reset_db();
		global $wpdb;
		// Aislamiento: despublica (y luego restaura) las páginas del sitio que ya tengan el formulario.
		$existing = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page','post') AND (post_content LIKE '%[booking_pro%' OR post_content LIKE '%wp:booking-pro/booking-form%')" );
		foreach ( $existing as $pid ) {
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => (int) $pid ) );
			clean_post_cache( (int) $pid );
		}
		Settings::patch( array( 'general.booking_page_id' => 0 ) );
		delete_transient( 'bkp_detected_page' );
		$home = home_url( '/' );
		eq( 0, \BookingPro\Frontend\Frontend::booking_page_id(), 'sin ninguna página con el formulario → 0' );
		eq( $home, \BookingPro\Frontend\Frontend::booking_page_url(), 'y la URL cae a la portada' );
		Settings::patch( array( 'payments.mode' => 'optional' ) );
		$alerts = array_column( ( new \BookingPro\Reports\DashboardService( Plugin::instance() ) )->alerts(), 'title' );
		check( in_array( 'No hay una página con el formulario de reservas', $alerts, true ), 'con pagos activos, el dashboard avisa que falta la página' );
		$manage = wp_insert_post( array( 'post_title' => 'Gestionar', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[booking_pro mode="manage"]' ) );
		$form   = wp_insert_post( array( 'post_title' => 'Reservar', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '<!-- wp:shortcode -->[booking_pro]<!-- /wp:shortcode -->' ) );
		eq( (int) $form, \BookingPro\Frontend\Frontend::booking_page_id(), 'detecta la página con [booking_pro] (ignora la de gestión)' );
		eq( get_permalink( $form ), \BookingPro\Frontend\Frontend::booking_page_url(), 'la URL de retorno apunta a esa página' );
		$other = wp_insert_post( array( 'post_title' => 'Otra', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[booking_pro]' ) );
		Settings::patch( array( 'general.booking_page_id' => (int) $other ) );
		eq( (int) $other, \BookingPro\Frontend\Frontend::booking_page_id(), 'la página elegida en Ajustes tiene prioridad' );
		wp_update_post( array( 'ID' => $other, 'post_status' => 'draft' ) );
		eq( (int) $form, \BookingPro\Frontend\Frontend::booking_page_id(), 'si la elegida se despublica, vuelve a la detectada' );
		wp_delete_post( $form, true );
		wp_delete_post( $manage, true );
		wp_delete_post( $other, true );
		foreach ( $existing as $pid ) {
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => (int) $pid ) );
			clean_post_cache( (int) $pid );
		}
		delete_transient( 'bkp_detected_page' );
		Settings::patch( array( 'general.booking_page_id' => 0, 'payments.mode' => 'none' ) );
	}
);

group(
	'Identidad del cliente en el formulario público',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday( 2 );
		$P   = Plugin::instance();
		Settings::patch( array( 'payments.mode' => 'none' ) );
		as_user( 0 );
		$cust = static fn( string $email, string $name ) => array( 'first_name' => $name, 'last_name' => 'Soto', 'email' => $email, 'phone' => '912345678', 'rut' => '12.345.678-5' );
		[ $s, $a ] = public_booking( $ids, ts_local( $mon, '09:00' ), array( 'customer' => $cust( 'dueno@example.test', 'Dueño' ) ) );
		eq( 201, $s, 'reserva del titular del RUT' );
		[ $s, $b ] = public_booking( $ids, ts_local( $mon, '10:30' ), array( 'customer' => $cust( 'otro@example.test', 'Otro' ) ) );
		eq( 201, $s, 'reserva con el mismo RUT y otro correo' );
		$ba = $P->bookings()->find_by_code( $a['booking']['code'] );
		$bb = $P->bookings()->find_by_code( $b['booking']['code'] );
		check( (int) $ba['customer_id'] !== (int) $bb['customer_id'], 'el RUT no vincula con el cliente de otro correo' );
		$cb = $P->customers()->find( (int) $bb['customer_id'] );
		eq( 'otro@example.test', $cb['email'], 'los avisos de la reserva van al correo indicado, no al de otra persona' );
		$ca = $P->customers()->find( (int) $ba['customer_id'] );
		eq( 'Dueño', $ca['first_name'], 'el cliente original no se modifica' );
		[ $s, $c ] = public_booking( $ids, ts_local( $mon, '12:00' ), array( 'customer' => $cust( 'DUENO@Example.test', 'Dueño' ) ) );
		eq( 201, $s, 'segunda reserva del mismo correo' );
		$bc = $P->bookings()->find_by_code( $c['booking']['code'] );
		eq( (int) $ba['customer_id'], (int) $bc['customer_id'], 'mismo correo (sin importar mayúsculas) → mismo cliente' );
		// El personal sí puede identificar por RUT.
		as_user( 1 );
		$id = $P->customer_service()->upsert( array( 'first_name' => 'Dueño', 'rut' => '12.345.678-5', 'phone' => '912345678' ), 'admin' );
		check( ! is_wp_error( $id ) && in_array( (int) $id, array( (int) $ba['customer_id'], (int) $bb['customer_id'] ), true ), 'el admin puede localizar un cliente por RUT' );
	}
);

group(
	'Dashboard, reportes y CRM',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday( 2 );
		$P   = Plugin::instance();
		Settings::patch( array( 'payments.mode' => 'none' ) );
		as_user( 0 );
		$mk = static fn( string $time, string $name, string $email, array $o = array() ) => public_booking( $ids, ts_local( $mon, $time ), array_merge( array( 'customer' => array( 'first_name' => $name, 'email' => $email, 'phone' => '91111' . wp_rand( 1000, 9999 ), 'rut' => '' ) ), $o ) );
		$mk( '09:00', 'Ana', 'ana@example.test' );
		$mk( '10:30', 'Luis', 'luis@example.test' );
		$mk( '09:30', 'Eva', 'eva@example.test', array( 'professional_id' => $ids['pro2'], 'attribution' => array( 'utm_source' => 'google', 'utm_medium' => 'cpc', 'gclid' => 'abc' ) ) );
		[ $s, $cx ] = $mk( '16:00', 'Pía', 'pia@example.test' );
		as_user( 1 );
		$bid = $P->bookings()->find_by_code( $cx['booking']['code'] );
		api( 'POST', '/bookings/' . $bid['id'] . '/cancel', array( 'reason' => 'Cambio de planes' ) );

		[ $s, $d ] = api( 'GET', '/dashboard', array(), array( 'from' => gmdate( 'Y-m-d' ), 'to' => gmdate( 'Y-m-d', strtotime( '+30 days' ) ) ) );
		eq( 200, $s, 'GET /dashboard' );
		eq( 4, $d['kpis']['total']['value'], 'total de reservas = 4' );
		eq( 3, $d['kpis']['confirmed']['value'], '3 confirmadas' );
		eq( 1, $d['kpis']['cancelled']['value'], '1 cancelada' );
		check( $d['kpis']['occupancy']['value'] > 0 && $d['kpis']['occupancy']['value'] <= 100, 'ocupación calculada (' . $d['kpis']['occupancy']['value'] . '%)' );
		check( count( $d['upcoming'] ) >= 3, 'próximas reservas listadas' );
		check( count( $d['professionals'] ) === 2, 'rendimiento por profesional' );
		check( count( $d['series'] ) >= 30, 'serie diaria con relleno de días sin reservas' );
		$channels = array_column( $d['channels'], 'name' );
		check( in_array( 'google / cpc', $channels, true ), 'canal de adquisición UTM detectado (google / cpc)' );
		check( is_array( $d['alerts'] ), 'alertas presentes' );

		[ $s, $rep ] = api( 'GET', '/reports/revenue_by_service', array(), array( 'from' => gmdate( 'Y-m-d' ), 'to' => gmdate( 'Y-m-d', strtotime( '+30 days' ) ) ) );
		eq( 200, $s, 'reporte por servicio' );
		eq( 3, (int) $rep['rows'][0][1], 'reporte: 3 reservas activas del servicio' );
		[ $s, $rep ] = api( 'GET', '/reports/cancellations', array(), array( 'from' => gmdate( 'Y-m-d' ), 'to' => gmdate( 'Y-m-d', strtotime( '+30 days' ) ) ) );
		eq( 1, (int) $rep['rows'][0][2], 'reporte de cancelaciones' );

		// CRM.
		[ $s, $cs ] = api( 'GET', '/customers', array(), array( 'search' => 'ana' ) );
		eq( 1, count( $cs ), 'búsqueda de clientes por nombre' );
		[ $s, $det ] = api( 'GET', '/customers/' . $cs[0]['id'] );
		eq( 1, count( $det['bookings'] ), 'ficha con historial de reservas' );
		[ $s, $up ] = api( 'PUT', '/customers/' . $cs[0]['id'], array( 'tags' => array( 'VIP', 'Embarazada' ), 'notes' => 'Alergia al látex', 'rut' => '12.345.678-5' ) );
		eq( 200, $s, 'editar cliente' );
		eq( '12345678-5', $up['rut'], 'RUT normalizado' );
		[ $s, $cs2 ] = api( 'GET', '/customers', array(), array( 'tag' => 'VIP' ) );
		eq( 1, count( $cs2 ), 'filtro por etiqueta' );
		[ $s, $e ] = api( 'PUT', '/customers/' . $cs[0]['id'], array( 'rut' => '12.345.678-9' ) );
		eq( 400, $s, 'RUT inválido → 400' );

		// Privacidad: anonimizar.
		[ $s ] = api( 'DELETE', '/customers/' . $cs[0]['id'] );
		eq( 200, $s, 'anonimizar cliente' );
		$c = $P->customers()->find( (int) $cs[0]['id'] );
		eq( '', $c['email'], 'se borra el correo' );
		eq( '', $c['rut'], 'se borra el RUT' );
		eq( 1, (int) $c['anonymized'], 'marcado como anonimizado' );
		check( 1 <= (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'bookings' ) . ' WHERE customer_id = ' . (int) $c['id'] ), 'las reservas se conservan (obligación contable)' );
		$exp = \BookingPro\Customers\Privacy::export( 'luis@example.test' );
		check( count( $exp['data'] ) >= 2, 'exportador de datos personales de WordPress funciona' );
		$era = \BookingPro\Customers\Privacy::erase( 'luis@example.test' );
		eq( true, $era['items_removed'], 'borrador de datos personales de WordPress funciona' );

		// Auditoría.
		[ $s, $au ] = api( 'GET', '/audit' );
		eq( 200, $s, 'GET /audit' );
		check( count( $au ) >= 3, 'acciones administrativas registradas (' . count( $au ) . ')' );
	}
);

group(
	'Google Calendar (API simulada)',
	function () {
		reset_db();
		$ids = seed();
		$mon = next_monday();
		$P   = Plugin::instance();
		Settings::patch( array( 'google.client_id' => 'cid.apps.googleusercontent.com', 'google.client_secret' => 'gsecret' ) );
		$calls = array();
		$mock  = static function ( $pre, $args, $url ) use ( &$calls ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( ! in_array( $host, array( 'oauth2.googleapis.com', 'www.googleapis.com' ), true ) ) {
				return $pre;
			}
			$calls[] = array( $args['method'], $url, $args['body'] ?? '', $args['headers'] );
			$ok      = static fn( array $b, int $code = 200 ) => array( 'headers' => array(), 'body' => wp_json_encode( $b ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array() );
			$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( 'oauth2.googleapis.com' === $host && '/token' === $path ) {
				return $ok( array( 'access_token' => 'ya29.fresh', 'expires_in' => 3599, 'refresh_token' => 'rt-1', 'scope' => 'x', 'id_token' => 'a.' . rtrim( strtr( base64_encode( wp_json_encode( array( 'email' => 'dra@gmail.test' ) ) ), '+/', '-_' ), '=' ) . '.c' ) );
			}
			if ( 'POST' === $args['method'] && preg_match( '#/calendars/[^/]+/events$#', $path ) ) {
				return $ok( array( 'id' => 'evt123', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij', 'status' => 'confirmed' ) );
			}
			if ( 'PATCH' === $args['method'] ) {
				return $ok( array( 'id' => 'evt123' ) );
			}
			if ( 'DELETE' === $args['method'] ) {
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => '' ), 'cookies' => array() );
			}
			if ( 'GET' === $args['method'] && preg_match( '#/calendars/[^/]+/events$#', $path ) ) {
				if ( false !== strpos( $url, 'syncToken' ) ) {
					return $ok( array( 'items' => $GLOBALS['g_changes'] ?? array(), 'nextSyncToken' => 'tok2' ) );
				}
				return $ok( array( 'items' => array(
					array( 'id' => 'ext1', 'status' => 'confirmed', 'start' => array( 'dateTime' => gmdate( 'c', ts_local( next_monday(), '09:00' ) ) ), 'end' => array( 'dateTime' => gmdate( 'c', ts_local( next_monday(), '11:00' ) ) ) ),
					array( 'id' => 'ext2', 'status' => 'confirmed', 'transparency' => 'transparent', 'start' => array( 'dateTime' => gmdate( 'c', ts_local( next_monday(), '15:00' ) ) ), 'end' => array( 'dateTime' => gmdate( 'c', ts_local( next_monday(), '16:00' ) ) ) ),
				), 'nextSyncToken' => 'tok1' ) );
			}
			return $ok( array(), 404 );
		};
		add_filter( 'pre_http_request', $mock, 5, 3 );

		as_user( 1 );
		[ $s, $u ] = api( 'POST', '/integrations/google/connect', array( 'professional_id' => $ids['pro'] ) );
		eq( 200, $s, 'generar URL de consentimiento' );
		parse_str( (string) wp_parse_url( $u['url'], PHP_URL_QUERY ), $q );
		eq( 'accounts.google.com', wp_parse_url( $u['url'], PHP_URL_HOST ), 'URL oficial de Google' );
		eq( 'offline', $q['access_type'], 'access_type=offline (refresh token)' );
		check( false !== strpos( $q['scope'], 'calendar.events' ), 'scope de Calendar' );
		check( false === strpos( $u['url'], 'gsecret' ), 'el secreto del cliente no viaja en la URL' );
		check( null !== \BookingPro\Integrations\Google\OAuth::read_state( $q['state'] ), 'state firmado válido para este usuario' );
		check( null === \BookingPro\Integrations\Google\OAuth::read_state( $q['state'] . 'x' ), 'state manipulado se rechaza (CSRF)' );
		as_user( 0 );
		check( null === \BookingPro\Integrations\Google\OAuth::read_state( $q['state'] ), 'state de otro usuario se rechaza' );
		as_user( 1 );

		$acc = \BookingPro\Integrations\Google\OAuth::exchange_code( 'auth-code', $ids['pro'] );
		check( ! is_wp_error( $acc ), 'canje del código por tokens' );
		eq( 'dra@gmail.test', $acc['email'], 'correo de la cuenta tomado del id_token' );
		$raw = $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . Schema::table( 'google_accounts' ), ARRAY_A );
		check( false === strpos( $raw['access_token'] . $raw['refresh_token'], 'ya29' ) && false === strpos( $raw['refresh_token'], 'rt-1' ), 'tokens guardados cifrados' );
		[ $s, $st ] = api( 'GET', '/integrations/status' );
		check( false === strpos( wp_json_encode( $st ), 'rt-1' ) && false === strpos( wp_json_encode( $st ), 'ya29' ), 'la API no expone tokens' );

		// Disponibilidad: evento ajeno 09-11 bloquea; evento "libre" (transparente) no.
		as_user( 0 );
		[ $s, $d ] = api( 'GET', '/public/availability', array(), array( 'service_id' => $ids['svc'], 'branch_id' => $ids['branch'], 'professional_id' => $ids['pro'], 'from' => $mon, 'to' => $mon ) );
		$times = array_map( static fn( $x ) => $x['time'], (array) $d['days'][ $mon ] );
		check( ! in_array( '09:00', $times, true ) && ! in_array( '10:00', $times, true ), 'un evento ocupado de Google bloquea esas horas' );
		check( in_array( '11:00', $times, true ), 'termina el evento → vuelve a haber horario' );
		check( in_array( '15:00', $times, true ), 'un evento marcado como "libre" NO bloquea' );

		// Reserva online → evento con Meet.
		$GLOBALS['t_mail'] = array();
		[ $s, $r ] = public_booking( $ids, ts_local( $mon, '12:00' ), array( 'service_id' => $ids['online'], 'professional_id' => $ids['pro'] ) );
		eq( 201, $s, 'reserva de consulta online' );
		\BookingPro\Integrations\Google\GoogleModule::sync()->run_jobs();
		$b = $P->bookings()->find_by_code( $r['booking']['code'] );
		eq( 'evt123', $b['google_event_id'], 'se guardó el id del evento de Google' );
		eq( 'https://meet.google.com/abc-defg-hij', $b['meeting_url'], 'se guardó el enlace de Google Meet' );
		$insert = null;
		foreach ( $calls as $c ) {
			if ( 'POST' === $c[0] && false !== strpos( $c[1], '/events' ) ) {
				$insert = $c;
			}
		}
		check( null !== $insert && false !== strpos( $insert[1], 'conferenceDataVersion=1' ), 'creación del evento con conferenceDataVersion=1' );
		$ev = json_decode( $insert[2], true );
		eq( 'hangoutsMeet', $ev['conferenceData']['createRequest']['conferenceSolutionKey']['type'], 'solicita Google Meet' );
		eq( $b['id'], (int) $ev['extendedProperties']['private']['bkp_booking_id'], 'el evento guarda el id de la reserva (para sincronizar de vuelta)' );
		eq( 'Bearer ya29.fresh', $insert[3]['Authorization'], 'usa el token de acceso' );
		eq( 'none', ( function ( $u ) { parse_str( (string) wp_parse_url( $u, PHP_URL_QUERY ), $x ); return $x['sendUpdates'] ?? ''; } )( $insert[1] ), 'sendUpdates=none (no duplica correos)' );

		// El correo de confirmación incluye el Meet.
		$P->notifier()->process_queue( 50 );
		$joined = implode( ' ', array_map( static fn( $m ) => (string) $m['message'], $GLOBALS['t_mail'] ) );
		check( false !== strpos( $joined, 'meet.google.com/abc-defg-hij' ), 'el correo al cliente incluye el enlace de Meet' );

		// Reprogramar → PATCH; cancelar → DELETE.
		$calls = array();
		as_user( 1 );
		$P->booking_service()->reschedule( (int) $b['id'], ts_local( $mon, '12:30' ), 'admin' );
		\BookingPro\Integrations\Google\GoogleModule::sync()->run_jobs();
		check( (bool) array_filter( $calls, static fn( $c ) => 'PATCH' === $c[0] && false !== strpos( $c[1], '/events/evt123' ) ), 'reprogramar actualiza el evento (PATCH)' );
		$calls = array();
		$P->booking_service()->cancel( (int) $b['id'], 'admin', 'x' );
		\BookingPro\Integrations\Google\GoogleModule::sync()->run_jobs();
		check( (bool) array_filter( $calls, static fn( $c ) => 'DELETE' === $c[0] && false !== strpos( $c[1], '/events/evt123' ) ), 'cancelar elimina el evento (DELETE)' );
		eq( '', $P->bookings()->find( (int) $b['id'] )['google_event_id'], 'se limpia el id del evento' );

		// Sincronización entrante: el evento se movió en Google.
		as_user( 0 );
		[ $s, $r2 ] = public_booking( $ids, ts_local( $mon, '16:00' ), array( 'customer' => array( 'first_name' => 'Luis', 'email' => 'luis@example.test', 'phone' => '911112222' ) ) );
		\BookingPro\Integrations\Google\GoogleModule::sync()->run_jobs();
		$b2   = $P->bookings()->find_by_code( $r2['booking']['code'] );
		$acct = $P->repo( 'google_accounts' )->for_professional( $ids['pro'] );
		$sync = \BookingPro\Integrations\Google\GoogleModule::sync();
		$sync->pull( $acct ); // Línea base.
		$acct = $P->repo( 'google_accounts' )->for_professional( $ids['pro'] );
		eq( 'tok1', $acct['sync_token'], 'token de sincronización inicial guardado' );
		$GLOBALS['g_changes'] = array( array( 'id' => 'evt123', 'status' => 'confirmed', 'extendedProperties' => array( 'private' => array( 'bkp_booking_id' => (string) $b2['id'] ) ), 'start' => array( 'dateTime' => gmdate( 'c', ts_local( $mon, '17:00' ) ) ), 'end' => array( 'dateTime' => gmdate( 'c', ts_local( $mon, '18:00' ) ) ) ) );
		$sync->pull( $acct );
		eq( Tz::to_mysql( ts_local( $mon, '17:00' ) ), $P->bookings()->find( (int) $b2['id'] )['start_at'], 'mover el evento en Google reprograma la reserva' );
		// Borrado en Google con política "alert".
		$acct = $P->repo( 'google_accounts' )->for_professional( $ids['pro'] );
		$GLOBALS['g_changes'] = array( array( 'id' => 'evt123', 'status' => 'cancelled', 'extendedProperties' => array( 'private' => array( 'bkp_booking_id' => (string) $b2['id'] ) ) ) );
		$sync->pull( $acct );
		eq( 'confirmed', $P->bookings()->find( (int) $b2['id'] )['status'], 'política "alert": la reserva sigue activa' );
		eq( 1, (int) $P->bookings()->find( (int) $b2['id'] )['needs_review'], 'queda marcada para revisión' );
		remove_filter( 'pre_http_request', $mock, 5 );
	}
);

group(
	'Ciclo de vida: desinstalación y migraciones',
	function () use ( $wpdb ) {
		check( version_compare( (string) get_option( 'bkp_db_version' ), '1.0.0', '>=' ), 'versión de BD registrada' );
		update_option( 'bkp_db_version', '0.9.0' );
		\BookingPro\Database\Migrator::run();
		eq( Schema::VERSION, get_option( 'bkp_db_version' ), 'el migrador actualiza desde una versión anterior' );
		check( ! get_transient( 'bkp_migrating' ), 'el bloqueo de migración se libera' );
	}
);

echo sprintf( "\n%d pasaron, %d fallaron\n", $GLOBALS['t_pass'], $GLOBALS['t_fail'] );
exit( $GLOBALS['t_fail'] ? 1 : 0 );
