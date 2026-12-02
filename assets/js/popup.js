/* global intasendWC */
( function () {
	function init() {
		var cfg = window.intasendWC;
		if ( ! cfg || typeof window.IntaSend !== 'function' ) {
			return;
		}

		// Some themes render the receipt hook twice: keep only the first button.
		var buttons = document.querySelectorAll( '.intaSendPayButton' );
		for ( var i = 1; i < buttons.length; i++ ) {
			buttons[ i ].remove();
		}
		var button = buttons[ 0 ];
		if ( ! button ) {
			return;
		}
		var status = document.querySelector( '.intasend-pay-status' );
		var setStatus = function ( text ) {
			if ( status ) {
				status.textContent = text;
			}
		};

		new window.IntaSend( {
			publicAPIKey: cfg.publicAPIKey,
			live: !! cfg.live,
		} )
			.on( 'COMPLETE', function ( results ) {
				// The return URL verifies the payment with IntaSend before marking the order paid.
				var tracking = results && ( results.tracking_id || results.invoice_id );
				var url = cfg.returnUrl;
				if ( tracking ) {
					url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'tracking_id=' + encodeURIComponent( tracking );
				}
				window.location.href = url;
			} )
			.on( 'FAILED', function () {
				setStatus( cfg.failed );
			} )
			.on( 'IN-PROGRESS', function () {
				setStatus( cfg.processing );
			} );

		button.click();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
