/**
 * Eventwright: "Find coordinates from the address" on the venue editor. Plain JavaScript, no build step.
 */
( function () {
	'use strict';

	var cfg = window.eventwrightVenue || {};
	var i18n = window.wp && window.wp.i18n;
	var __ = i18n ? i18n.__ : function ( s ) {
		return s;
	};
	var button = document.getElementById( 'evw-geocode' );
	var status = document.getElementById( 'evw-geocode-status' );
	if ( ! button || ! cfg.ajaxUrl ) {
		return;
	}

	function value( id ) {
		var el = document.getElementById( id );
		return el ? el.value.trim() : '';
	}

	button.addEventListener( 'click', function () {
		var parts = [ 'evw-address', 'evw-city', 'evw-state', 'evw-zip', 'evw-country' ]
			.map( value )
			.filter( Boolean );
		if ( ! parts.length ) {
			status.textContent = __( 'Enter an address first.', 'eventwright' );
			return;
		}
		var body = new FormData();
		body.append( 'action', cfg.action );
		body.append( 'nonce', cfg.nonce );
		body.append( 'q', parts.join( ', ' ) );
		button.disabled = true;
		status.textContent = __( 'Looking up…', 'eventwright' );
		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || __( 'Something went wrong.', 'eventwright' ) );
				}
				document.getElementById( 'evw-lat' ).value = json.data.lat;
				document.getElementById( 'evw-lng' ).value = json.data.lng;
				status.textContent = __( 'Found. Save the venue to keep the coordinates.', 'eventwright' );
			} )
			.catch( function ( err ) {
				status.textContent = err.message;
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );
} )();
