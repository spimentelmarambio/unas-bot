<?php
use BookingPro\Support\Csv;
use BookingPro\Support\Money;
use BookingPro\Support\Rut;

return array(
	'RUT: válidos conocidos' => function () {
		T::true( Rut::is_valid( '12.345.678-5' ) );
		T::true( Rut::is_valid( '11.111.111-1' ) );
		T::true( Rut::is_valid( '76.086.428-5' ) );
		T::true( Rut::is_valid( '10.000.013-K' ), 'dígito K' );
		T::true( Rut::is_valid( '10000013k' ), 'k minúscula y sin separadores' );
		T::true( Rut::is_valid( '10.000.004-0' ), 'dígito 0' );
		T::true( Rut::is_valid( '7775801-1' ) );
	},

	'RUT: dígito verificador incorrecto' => function () {
		T::false( Rut::is_valid( '12.345.678-9' ) );
		T::false( Rut::is_valid( '11.111.111-2' ) );
	},

	'RUT: basura y casos borde' => function () {
		T::false( Rut::is_valid( '' ) );
		T::false( Rut::is_valid( 'abc' ) );
		T::false( Rut::is_valid( '0-0' ) );
		T::false( Rut::is_valid( '1' ) );
		T::false( Rut::is_valid( '1234567890123' ) );
	},

	'RUT: normaliza y formatea' => function () {
		T::eq( '12345678-5', Rut::normalize( ' 12.345.678-5 ' ) );
		T::eq( '12.345.678-5', Rut::format( '123456785' ) );
		T::eq( '10000013-K', Rut::normalize( '10.000.013-k' ) );
	},

	'Dinero: formato CLP y USD' => function () {
		T::eq( '$12.990', Money::format( 12990, 'CLP' ) );
		T::eq( '$1.250.000', Money::format( 1250000, 'CLP' ) );
		T::eq( 'US$ 12,50', Money::format( 12.5, 'USD' ) );
	},

	'Dinero: descuento porcentual, fijo y tope' => function () {
		T::eq( 2000.0, Money::discount( 10000, 'percent', 20 ) );
		T::eq( 3000.0, Money::discount( 10000, 'fixed', 3000 ) );
		T::eq( 1500.0, Money::discount( 10000, 'percent', 50, 1500 ) );
		T::eq( 10000.0, Money::discount( 10000, 'fixed', 99999 ), 'no descuenta más que el total' );
		T::eq( 10000.0, Money::discount( 10000, 'percent', 500 ), 'porcentaje se acota a 100' );
	},

	'CSV: neutraliza inyección de fórmulas' => function () {
		T::eq( "'=cmd|' /C calc'!A0", Csv::cell( "=cmd|' /C calc'!A0" ) );
		T::eq( "'@SUM(1)", Csv::cell( '@SUM(1)' ) );
		T::eq( "'+1+cmd|' /C calc'!A0", Csv::cell( "+1+cmd|' /C calc'!A0" ) );
		T::eq( "'-2+3", Csv::cell( '-2+3' ), 'una suma no es un número' );
		T::eq( '+56912345678', Csv::cell( '+56912345678' ), 'un número puro no puede ser fórmula' );
		T::eq( '-5', Csv::cell( '-5' ), 'números negativos legítimos se conservan' );
		T::eq( 'Juan Pérez', Csv::cell( 'Juan Pérez' ) );
	},

	'CSV: BOM, delimitador y comillas' => function () {
		$csv = Csv::write( array( 'Nombre', 'Nota' ), array( array( 'Ana', 'dijo "hola"; adiós' ) ), ';' );
		T::true( 0 === strpos( $csv, "\xEF\xBB\xBF" ), 'lleva BOM UTF-8' );
		T::contains( '"dijo ""hola""; adiós"', $csv );
	},
);
