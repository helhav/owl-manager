( function () {
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! settings || ! window.wp || ! window.wp.element ) {
		return;
	}
	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( s ) { return s; };
	var data = settings.getSetting( 'owlm_invoice_data', {} );
	var title = decode( data.title || 'Faktura' );
	var Content = function () {
		return el( 'div', null, decode( data.description || '' ) );
	};
	registry.registerPaymentMethod( {
		name: 'owlm_invoice',
		label: el( 'span', null, title ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () { return true; },
		supports: { features: [ 'products' ] }
	} );
} )();
