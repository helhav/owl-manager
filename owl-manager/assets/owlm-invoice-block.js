( function () {
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! settings || ! window.wp || ! window.wp.element ) {
		return;
	}
	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( s ) { return s; };
	// Owl Managers egna betalsätt: Faktura (Stripe eller plusgiro) och Swish.
	[ [ 'owlm_invoice', 'Faktura' ], [ 'owlm_plusgiro', 'Faktura' ], [ 'owlm_swish', 'Swish' ] ].forEach( function ( m ) {
		var data = settings.getSetting( m[ 0 ] + '_data', null );
		if ( ! data ) {
			return;
		}
		var title = decode( data.title || m[ 1 ] );
		var Content = function () {
			return el( 'div', null, decode( data.description || '' ) );
		};
		registry.registerPaymentMethod( {
			name: m[ 0 ],
			label: el( 'span', null, title ),
			ariaLabel: title,
			content: el( Content ),
			edit: el( Content ),
			canMakePayment: function () { return true; },
			supports: { features: [ 'products' ] }
		} );
	} );
} )();
