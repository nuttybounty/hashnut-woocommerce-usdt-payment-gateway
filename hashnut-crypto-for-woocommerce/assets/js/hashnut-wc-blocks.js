/**
 * HashNut payment method for the WooCommerce Cart/Checkout blocks.
 * Plain JS (no build step): uses the globals WooCommerce and WordPress provide.
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! settings || ! window.wp || ! window.wp.element ) {
		return;
	}
	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( s ) { return s; };
	var __ = window.wp.i18n ? window.wp.i18n.__ : function ( s ) { return s; };
	var sprintf = window.wp.i18n ? window.wp.i18n.sprintf : function ( s ) { return s; };

	var data = settings.getSetting( 'hashnut_crypto_data', {} );
	var title = decode( data.title || __( 'Pay with crypto (stablecoins)', 'hashnut-crypto-for-woocommerce' ) );

	// Same rounding as PHP HashNut_WC_Rates::to_usd(): up to the cent, at least 0.01.
	function toUsd( total, rate ) {
		if ( ! ( rate > 0 ) ) {
			return 0;
		}
		var cents = Math.ceil( Number( ( ( total / rate ) * 100 ).toFixed( 6 ) ) );
		return Math.max( 1, cents ) / 100;
	}

	function Content( props ) {
		var children = [];
		if ( data.description ) {
			children.push( el( 'p', { key: 'd' }, decode( data.description ) ) );
		}
		var billing = props && props.billing;
		if ( billing && billing.cartTotal && data.rate > 0 ) {
			var minor = billing.currency && typeof billing.currency.minorUnit === 'number' ? billing.currency.minorUnit : 2;
			var total = Number( billing.cartTotal.value ) / Math.pow( 10, minor );
			// Shown in USD: the buyer picks the stablecoin (USDT, USDC…) on the HashNut page; both count 1:1.
			var usd = toUsd( total, data.rate );
			var parts = [ el( 'strong', { key: 'a' }, '≈ ' + usd.toFixed( 2 ) + ' USD' ) ];
			if ( data.rateLabel ) {
				/* translators: %s: rate, e.g. "1 USD = 1,620 NGN". */
				parts.push( ' ' + sprintf( __( 'at %s', 'hashnut-crypto-for-woocommerce' ), data.rateLabel ) );
			}
			children.push( el( 'p', { key: 'e', className: 'hashnut-wc-usdt-estimate hashnut-wc-estimate' }, parts ) );
		}
		return el( 'div', { className: 'hashnut-wc-payment-method' }, children );
	}

	function Label( props ) {
		var PaymentMethodLabel = props && props.components && props.components.PaymentMethodLabel;
		var text = PaymentMethodLabel ? el( PaymentMethodLabel, { text: title } ) : el( 'span', null, title );
		if ( ! data.icon ) {
			return text;
		}
		return el(
			'span',
			{ className: 'hashnut-wc-label', style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
			el( 'img', { src: data.icon, alt: '', width: 24, height: 24, style: { width: '24px', height: '24px' } } ),
			text
		);
	}

	registry.registerPaymentMethod( {
		name: 'hashnut_crypto',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return data.rate > 0;
		},
		ariaLabel: title,
		supports: { features: data.supports || [ 'products' ] },
	} );
} )();
