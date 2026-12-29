( function () {
	'use strict';

	if ( ! window.wc || ! window.wc.wcBlocksRegistry || ! window.wc.wcSettings || ! window.wp || ! window.wp.element ) {
		return;
	}

	const settings = window.wc.wcSettings.getSetting( 'bachs_data', {} );
	const el = window.wp.element.createElement;
	const decode = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : String;
	const title = decode( settings.title || 'Bachs' );

	function Label() {
		return el(
			'span',
			{ className: 'bachs-wc-label' },
			title,
			settings.testMode ? el( 'span', { className: 'bachs-wc-test-badge' }, settings.testLabel ) : null
		);
	}

	function Content() {
		return el(
			'div',
			{ className: 'bachs-wc-content' },
			settings.description ? el( 'p', null, decode( settings.description ) ) : null,
			settings.consent ? el( 'p', null, decode( settings.consent ) ) : null,
			settings.testMode ? el( 'p', { className: 'bachs-wc-test-note' }, settings.testNote ) : null
		);
	}

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'bachs',
		label: el( Label ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Content ),
		placeOrderButtonLabel: settings.buttonLabel,
		canMakePayment: function () {
			return true;
		},
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )();
