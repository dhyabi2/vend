/**
 * Nano Payments for WooCommerce - block checkout registration.
 *
 * Plain script, no build step: it uses the globals WooCommerce Blocks and WordPress provide.
 *
 * @license GPL-2.0-or-later
 */
( function () {
	'use strict';

	const registry = window.wc && window.wc.wcBlocksRegistry;
	const settingsApi = window.wc && window.wc.wcSettings;
	const element = window.wp && window.wp.element;
	if ( ! registry || ! settingsApi || ! element ) {
		return;
	}

	const settings = settingsApi.getSetting( 'nano_data', {} );
	const decode = ( window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities ) || ( ( s ) => s );
	const title = decode( settings.title || 'Nano (XNO)' );
	const description = decode( settings.description || '' );

	const Content = () => element.createElement( 'div', null, description );
	const Label = () => element.createElement( 'span', null, title );

	registry.registerPaymentMethod( {
		name: 'nano',
		label: element.createElement( Label ),
		content: element.createElement( Content ),
		edit: element.createElement( Content ),
		canMakePayment: () => true,
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] },
	} );
}() );
