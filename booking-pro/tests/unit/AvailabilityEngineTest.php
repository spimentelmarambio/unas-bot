<?php
use BookingPro\Booking\AvailabilityEngine;
use BookingPro\Booking\ShiftExpander;
use BookingPro\Support\IntervalSet;
use BookingPro\Support\Tz;

/** Helper: timestamp UTC de una hora del día base (2030-06-03, lunes). */
function ts( string $hm, string $date = '2030-06-03' ): int {
	return strtotime( $date . ' ' . $hm . ':00 UTC' );
}

function base_input( array $over = array() ): array {
	$in = array(
		'now'          => ts( '00:00', '2030-06-01' ),
		'range_from'   => ts( '00:00' ),
		'range_to'     => ts( '23:59' ),
		'step'         => 30,
		'participants' => 1,
		'service'      => array(
			'id'               => 1,
			'duration'         => 60,
			'buffer_before'    => 0,
			'buffer_after'     => 0,
			'capacity'         => 1,
			'min_notice_min'   => 0,
			'max_advance_days' => 365,
		),
		'professionals' => array(
			array(
				'id'       => 10,
				'duration' => null,
				'shifts'   => array( array( ts( '09:00' ), ts( '13:00' ) ) ),
				'busy'     => array(),
			),
		),
	);
	return array_replace_recursive( $in, $over );
}

function starts( array $slots ): array {
	return array_map( static fn( $s ) => gmdate( 'H:i', $s['start'] ), $slots );
}

function booking( int $start, int $end, array $o = array() ): array {
	return array_merge(
		array(
			'type'          => 'booking',
			'service_id'    => 1,
			'start'         => $start,
			'end'           => $end,
			'blocked_start' => $start,
			'blocked_end'   => $end,
			'participants'  => 1,
		),
		$o
	);
}

return array(
	'genera horarios cada 30 min dentro del turno' => function () {
		$slots = ( new AvailabilityEngine() )->slots( base_input() );
		T::eq( array( '09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00' ), starts( $slots ) );
	},

	'no ofrece horarios que se salen del turno' => function () {
		$in    = base_input();
		$in['service']['duration'] = 90;
		$slots = ( new AvailabilityEngine() )->slots( $in );
		$st    = starts( $slots );
		T::eq( '11:30', end( $st ) ); // 11:30 + 90 = 13:00 justo.
		T::false( in_array( '12:00', $st, true ) );
	},

	'una reserva existente bloquea su franja' => function () {
		$in                              = base_input();
		$in['professionals'][0]['busy'][] = booking( ts( '10:00' ), ts( '11:00' ) );
		$st                              = starts( ( new AvailabilityEngine() )->slots( $in ) );
		T::eq( array( '09:00', '11:00', '11:30', '12:00' ), $st );
	},

	'buffers: hueco requerido es el máximo, no la suma' => function () {
		// Reserva A 09:00-10:00 con 15 min after. Servicio nuevo con 15 min before.
		$in                              = base_input();
		$in['service']['buffer_before']  = 15;
		$in['service']['buffer_after']   = 15;
		$in['professionals'][0]['busy'][] = booking( ts( '09:00' ), ts( '10:00' ), array( 'blocked_start' => ts( '08:45' ), 'blocked_end' => ts( '10:15' ) ) );
		$st                              = starts( ( new AvailabilityEngine() )->slots( $in ) );
		// Grilla de 30': 10:00 choca (before 15 pisa el after de A), 10:30 sí cabe.
		T::false( in_array( '10:00', $st, true ), '10:00 debe chocar' );
		T::true( in_array( '10:30', $st, true ), '10:30 debe estar libre' );
	},

	'buffer que pisa una reserva posterior la bloquea' => function () {
		$in                              = base_input();
		$in['service']['buffer_after']   = 30;
		$in['professionals'][0]['busy'][] = booking( ts( '11:00' ), ts( '12:00' ) );
		$st                              = starts( ( new AvailabilityEngine() )->slots( $in ) );
		T::false( in_array( '10:00', $st, true ), '10:00-11:00 + 30 de buffer pisa las 11:00' );
		T::true( in_array( '09:30', $st, true ), '09:30-10:30 + buffer 11:00 justo' );
	},

	'bloqueos (feriado / Google ocupado) quitan horarios' => function () {
		$in                              = base_input();
		$in['professionals'][0]['busy'][] = array( 'type' => 'block', 'start' => ts( '09:30' ), 'end' => ts( '10:30' ) );
		$st                              = starts( ( new AvailabilityEngine() )->slots( $in ) );
		T::eq( array( '10:30', '11:00', '11:30', '12:00' ), $st );
	},

	'anticipación mínima descarta horarios cercanos' => function () {
		$in                            = base_input( array( 'now' => ts( '09:00' ) ) );
		$in['service']['min_notice_min'] = 120;
		$st                            = starts( ( new AvailabilityEngine() )->slots( $in ) );
		T::eq( '11:00', $st[0] );
	},

	'anticipación máxima descarta fechas lejanas' => function () {
		$in                              = base_input();
		$in['service']['max_advance_days'] = 1;
		$in['now']                       = ts( '00:00', '2030-05-01' );
		T::eq( array(), ( new AvailabilityEngine() )->slots( $in ) );
	},

	'asignación automática: ofrece a todos los profesionales libres' => function () {
		$in = base_input();
		$in['professionals'][] = array(
			'id'       => 11,
			'duration' => null,
			'shifts'   => array( array( ts( '09:00' ), ts( '10:00' ) ) ),
			'busy'     => array(),
		);
		$slots = ( new AvailabilityEngine() )->slots( $in );
		T::eq( 2, count( $slots[0]['options'] ), 'a las 09:00 hay dos profesionales' );
		T::eq( 1, count( $slots[1]['options'] ), 'a las 09:30 solo uno (el otro termina a las 10:00)' );
	},

	'duración específica por profesional' => function () {
		$in                                   = base_input();
		$in['professionals'][0]['duration']   = 30;
		$slots                                = ( new AvailabilityEngine() )->slots( $in );
		T::eq( ts( '09:30' ), $slots[0]['options'][0]['end'] );
	},

	'grupal: reservas del mismo inicio comparten cupo' => function () {
		$in                              = base_input();
		$in['service']['capacity']       = 4;
		$in['participants']              = 2;
		$in['professionals'][0]['busy'][] = booking( ts( '10:00' ), ts( '11:00' ), array( 'participants' => 2 ) );
		$slots                           = ( new AvailabilityEngine() )->slots( $in );
		$by                              = array();
		foreach ( $slots as $s ) {
			$by[ gmdate( 'H:i', $s['start'] ) ] = $s['options'][0]['spots'];
		}
		T::eq( 2, $by['10:00'], 'quedan 2 cupos a las 10:00' );
		T::false( isset( $by['10:30'] ), '10:30 solapa con la clase de las 10:00' );
		T::eq( 4, $by['09:00'] );
	},

	'grupal: sin cupo suficiente no se ofrece' => function () {
		$in                              = base_input();
		$in['service']['capacity']       = 3;
		$in['participants']              = 2;
		$in['professionals'][0]['busy'][] = booking( ts( '10:00' ), ts( '11:00' ), array( 'participants' => 2 ) );
		$st                              = starts( ( new AvailabilityEngine() )->slots( $in ) );
		T::false( in_array( '10:00', $st, true ) );
	},

	'más participantes que la capacidad: nada' => function () {
		$in                  = base_input();
		$in['participants']  = 3;
		T::eq( array(), ( new AvailabilityEngine() )->slots( $in ) );
	},

	'turnos partidos (colación) no generan horarios en el descanso' => function () {
		$in                                  = base_input();
		$in['professionals'][0]['shifts']    = array( array( ts( '09:00' ), ts( '11:00' ) ), array( ts( '12:00' ), ts( '14:00' ) ) );
		$st                                  = starts( ( new AvailabilityEngine() )->slots( $in ) );
		T::eq( array( '09:00', '09:30', '10:00', '12:00', '12:30', '13:00' ), $st );
	},

	'IntervalSet: merge y subtract' => function () {
		T::eq( array( array( 1, 10 ) ), IntervalSet::merge( array( array( 5, 10 ), array( 1, 6 ) ) ) );
		T::eq( array( array( 1, 3 ), array( 6, 10 ) ), IntervalSet::subtract( array( array( 1, 10 ) ), array( array( 3, 6 ) ) ) );
		T::eq( array(), IntervalSet::subtract( array( array( 2, 4 ) ), array( array( 1, 5 ) ) ) );
		T::eq( array( array( 1, 2 ) ), IntervalSet::subtract( array( array( 1, 4 ) ), array( array( 2, 9 ) ) ) );
	},

	'ShiftExpander respeta la zona horaria (Chile, verano)' => function () {
		// 2030-01-07 es lunes. Santiago en enero = UTC-3 → 09:00 local = 12:00 UTC.
		$rows = array( array( 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '13:00' ) );
		$iv   = ShiftExpander::expand( $rows, 'America/Santiago', '2030-01-07', '2030-01-07' );
		T::eq( array( array( strtotime( '2030-01-07 12:00:00 UTC' ), strtotime( '2030-01-07 16:00:00 UTC' ) ) ), $iv );
		// 2030-07-01 es lunes. Invierno = UTC-4 → 09:00 local = 13:00 UTC.
		$iv2 = ShiftExpander::expand( $rows, 'America/Santiago', '2030-07-01', '2030-07-01' );
		T::eq( strtotime( '2030-07-01 13:00:00 UTC' ), $iv2[0][0] );
	},

	'ShiftExpander: varios días y días sin turno' => function () {
		$rows = array(
			array( 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '10:00' ),
			array( 'weekday' => 3, 'start_time' => '09:00', 'end_time' => '10:00' ),
		);
		$iv = ShiftExpander::expand( $rows, 'UTC', '2030-06-03', '2030-06-09' ); // lun..dom
		T::eq( 2, count( $iv ) );
	},

	'Tz: conversión local↔UTC ida y vuelta' => function () {
		$ts = Tz::local_to_ts( '2030-07-01', '09:00', 'America/Santiago' );
		T::eq( '2030-07-01 09:00', Tz::format( $ts, 'America/Santiago' ) );
		T::eq( '2030-07-01 13:00', gmdate( 'Y-m-d H:i', $ts ) );
	},
);
