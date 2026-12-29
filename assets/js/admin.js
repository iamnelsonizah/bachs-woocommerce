( function () {
	'use strict';

	const text = window.BachsAdmin || {};

	// Copy buttons.
	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-bachs-copy]' );
		if ( ! button ) {
			return;
		}
		const source = document.getElementById( button.dataset.bachsCopy );
		const label = button.dataset.label || button.textContent;
		button.dataset.label = label;

		function select() {
			// Clipboard access needs HTTPS, so select the text for a manual copy.
			window.getSelection().selectAllChildren( source );
		}
		if ( ! navigator.clipboard ) {
			select();
			return;
		}
		navigator.clipboard.writeText( source.textContent.trim() ).then( function () {
			button.textContent = text.copied;
			window.setTimeout( function () {
				button.textContent = label;
			}, 2000 );
		}, select );
	} );

	// Ask before sending a refund, and never send it twice.
	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-bachs-confirm]' );
		if ( button && ! window.confirm( button.dataset.bachsConfirm ) ) {
			event.preventDefault();
		}
	} );
	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		if ( 'bachs-refund-form' !== form.id && ! form.closest( '.bachs-tools' ) ) {
			return;
		}
		if ( form.dataset.sent ) {
			event.preventDefault();
			return;
		}
		form.dataset.sent = '1';
	} );
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			document.querySelectorAll( 'form[data-sent]' ).forEach( function ( form ) {
				delete form.dataset.sent;
			} );
		}
	} );

	// Show only the rows that apply to the chosen option.
	function bind( select, update ) {
		if ( select ) {
			select.addEventListener( 'change', update );
			update();
		}
	}

	const interval = document.getElementById( 'bachs-schedule-interval' );
	bind( interval, function () {
		document.querySelectorAll( '[data-bachs-intervals]' ).forEach( function ( row ) {
			row.hidden = ! row.dataset.bachsIntervals.split( ' ' ).includes( interval.value );
		} );
	} );

	const environment = document.getElementById( 'woocommerce_bachs_environment' );
	bind( environment, function () {
		[ 'sandbox', 'live' ].forEach( function ( name ) {
			const heading = document.getElementById( 'woocommerce_bachs_' + name + '_section' );
			let element = heading;
			// WooCommerce prints a heading, its description, then the field table.
			while ( element ) {
				// WooCommerce styles override the hidden attribute on headings.
				element.style.display = environment.value === name ? '' : 'none';
				element = 'TABLE' === element.tagName ? null : element.nextElementSibling;
			}
		} );
	} );
} )();
