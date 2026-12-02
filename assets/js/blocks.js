( function () {
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var wcSettings = window.wc && window.wc.wcSettings;
	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities.decodeEntities;

	if ( ! registry || ! wcSettings ) {
		return;
	}

	var settings = wcSettings.getSetting( 'intasend_data', {} );
	var title = decode( settings.title || 'Pay with IntaSend' );

	var Content = function () {
		return el(
			'div',
			null,
			settings.banner
				? el( 'img', {
						src: settings.banner,
						alt: 'IntaSend payment',
						style: { maxHeight: '217px', marginBottom: '10px' },
				  } )
				: null,
			// Description is sanitised server-side with wp_kses_post.
			el( 'div', { dangerouslySetInnerHTML: { __html: settings.description || '' } } )
		);
	};

	var Label = function () {
		return el(
			'span',
			{ style: { display: 'flex', alignItems: 'center', gap: '8px' } },
			title,
			settings.icon
				? el( 'img', { src: settings.icon, alt: '', style: { maxHeight: '24px' } } )
				: null
		);
	};

	registry.registerPaymentMethod( {
		name: 'intasend',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
