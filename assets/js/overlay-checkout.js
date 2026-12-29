( function () {
	'use strict';

	const config = window.BachsWooCheckout;
	const panel = document.getElementById( 'bachs-wc-overlay' );
	const button = document.getElementById( 'bachs-wc-overlay-open' );
	const status = document.getElementById( 'bachs-wc-overlay-status' );
	const hostedLink = document.getElementById( 'bachs-wc-overlay-hosted' );
	const retryLink = document.getElementById( 'bachs-wc-overlay-retry' );

	if ( ! config || ! panel || ! button || ! status ) {
		return;
	}

	const messages = config.messages;
	// Completed and expired are final: later events, such as the overlay closing
	// itself after payment, must not invite the customer to pay again.
	let finished = false;

	function show( message, state ) {
		status.textContent = message;
		panel.dataset.state = state;
		button.disabled = 'busy' === state;
	}

	function finish( message, state ) {
		finished = true;
		show( message, state );
		button.hidden = true;
		hostedLink.hidden = true;
	}

	function handleEvent( event ) {
		if ( finished || ! event || ! event.type ) {
			return;
		}
		switch ( event.type ) {
			case 'checkout.ready':
				show( messages.opened, 'busy' );
				break;
			case 'checkout.completed':
				finish( messages.completed, 'success' );
				window.setTimeout( function () {
					window.location.assign( config.returnUrl );
				}, 1200 );
				break;
			case 'checkout.failed':
				show( messages.failed, 'error' );
				break;
			case 'checkout.expired':
				finish( messages.expired, 'error' );
				retryLink.hidden = false;
				break;
			case 'checkout.closed':
				show( messages.closed, 'idle' );
				break;
			case 'checkout.error':
				show( messages.error, 'error' );
				break;
		}
	}

	function open() {
		show( messages.loading, 'busy' );
		window.Bachs.Checkout.open( { checkoutUrl: config.checkoutUrl } ).catch( function () {
			handleEvent( { type: 'checkout.error' } );
		} );
	}

	if ( ! window.Bachs || ! window.Bachs.Checkout ) {
		show( messages.not_loaded, 'error' );
		button.hidden = true;
		return;
	}

	window.Bachs.Initialize( {
		// The SDK only accepts URLs on this origin, and it defaults to Live.
		baseUrl: new URL( config.checkoutUrl ).origin,
		onEvent: handleEvent,
	} );
	button.addEventListener( 'click', open );
	open();
} )();
