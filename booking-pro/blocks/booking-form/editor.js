( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var SelectControl = wp.components.SelectControl;

	wp.blocks.registerBlockType( 'booking-pro/booking-form', {
		edit: function ( props ) {
			var a = props.attributes;
			var blockProps = useBlockProps( {
				style: {
					border: '1px dashed #14B8A6',
					borderRadius: '12px',
					padding: '24px',
					background: '#F6F8FB',
					textAlign: 'center',
					color: '#0B2A5B',
				},
			} );
			function num( key ) {
				return function ( v ) {
					var o = {};
					o[ key ] = parseInt( v, 10 ) || 0;
					props.setAttributes( o );
				};
			}
			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Preselección (opcional)', 'booking-pro' ), initialOpen: true },
						el( TextControl, { label: __( 'ID de sucursal', 'booking-pro' ), type: 'number', value: a.branchId || '', onChange: num( 'branchId' ) } ),
						el( TextControl, { label: __( 'ID de servicio', 'booking-pro' ), type: 'number', value: a.serviceId || '', onChange: num( 'serviceId' ) } ),
						el( TextControl, { label: __( 'ID de profesional', 'booking-pro' ), type: 'number', value: a.professionalId || '', onChange: num( 'professionalId' ) } ),
						el( SelectControl, {
							label: __( 'Tema', 'booking-pro' ),
							value: a.theme,
							options: [
								{ label: __( 'Según ajustes', 'booking-pro' ), value: '' },
								{ label: __( 'Claro', 'booking-pro' ), value: 'light' },
								{ label: __( 'Oscuro', 'booking-pro' ), value: 'dark' },
								{ label: __( 'Automático', 'booking-pro' ), value: 'auto' },
							],
							onChange: function ( v ) {
								props.setAttributes( { theme: v } );
							},
						} )
					)
				),
				el( 'strong', null, '📅 Booking Pro · ' + __( 'Formulario de reservas', 'booking-pro' ) ),
				el( 'p', { style: { margin: '6px 0 0', opacity: 0.8 } }, __( 'Aquí aparecerá el formulario de reservas en tu sitio.', 'booking-pro' ) )
			);
		},
		save: function () {
			return null; // Render dinámico en PHP.
		},
	} );
} )( window.wp );
