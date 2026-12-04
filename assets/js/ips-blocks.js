/**
 * IPS QR payment in the WooCommerce block checkout. Title and description come from the gateway
 * settings (already translated in PHP), so this file has no strings of its own.
 *
 * @package SolveRsFiskalizacija
 */
( function () {
	'use strict';
	var wc = window.wc || {};
	var wp = window.wp || {};
	var registry = wc.wcBlocksRegistry;
	var settings = wc.wcSettings;
	var element = wp.element;
	if ( ! registry || ! settings || ! element ) {
		return;
	}
	var data = settings.getSetting( 'solve_rs_ips_data', {} );
	var decode = wp.htmlEntities && wp.htmlEntities.decodeEntities ? wp.htmlEntities.decodeEntities : function ( text ) {
		return text;
	};
	var title = decode( data.title || '' );
	var Content = function () {
		return element.createElement( 'p', null, decode( data.description || '' ) );
	};
	registry.registerPaymentMethod( {
		name: 'solve_rs_ips',
		label: element.createElement( 'span', null, title ),
		content: element.createElement( Content, null ),
		edit: element.createElement( Content, null ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: { features: data.supports || [ 'products' ] }
	} );
}() );
