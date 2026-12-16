( function ( wp ) {
	var el = wp.element.createElement;
	wp.blocks.registerBlockType( 'asr-suscripcion/formulario', {
		edit: function () {
			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el( wp.serverSideRender, { block: 'asr-suscripcion/formulario' } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
