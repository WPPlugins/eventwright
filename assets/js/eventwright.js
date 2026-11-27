/* Eventwright front end: in-page calendar navigation (works without JS too). */
( function () {
	'use strict';

	var data = window.eventwrightData || {};
	var STATE_KEYS = [ 'evwr_view', 'evwr_month', 'evwr_week', 'evwr_day', 'evwr_cat', 'evwr_page' ];

	function baseUrl() {
		var url = new URL( window.location.href );
		STATE_KEYS.forEach( function ( k ) {
			url.searchParams.delete( k );
		} );
		url.hash = '';
		return url.toString();
	}

	function load( calendar, href, push ) {
		if ( ! data.rest || ! window.fetch ) {
			window.location.href = href;
			return;
		}
		var target = new URL( href, window.location.href );
		var api = new URL( data.rest, window.location.href );
		api.searchParams.set( 'atts', calendar.getAttribute( 'data-evw-atts' ) || '{}' );
		api.searchParams.set( 'base', baseUrl() );
		STATE_KEYS.forEach( function ( k ) {
			if ( target.searchParams.has( k ) ) {
				api.searchParams.set( k, target.searchParams.get( k ) );
			}
		} );
		calendar.classList.add( 'evw-loading' );
		calendar.setAttribute( 'aria-busy', 'true' );
		fetch( api.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( r.status );
				}
				return r.json();
			} )
			.then( function ( json ) {
				var wrap = document.createElement( 'div' );
				wrap.innerHTML = json.html;
				var fresh = wrap.firstElementChild;
				if ( ! fresh ) {
					throw new Error( 'empty' );
				}
				calendar.replaceWith( fresh );
				init( fresh );
				if ( push ) {
					window.history.pushState( { evw: true }, '', target.toString() );
				}
				var title = fresh.querySelector( '.evw-title' );
				if ( title ) {
					title.setAttribute( 'tabindex', '-1' );
					title.focus( { preventScroll: true } );
				}
			} )
			.catch( function () {
				window.location.href = target.toString();
			} );
	}

	function init( calendar ) {
		calendar.addEventListener( 'click', function ( e ) {
			var a = e.target.closest( 'a[href]' );
			if ( ! a || ! calendar.contains( a ) || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0 ) {
				return;
			}
			var isNav = a.closest( '.evw-nav, .evw-views, .evw-pager, .evw-filter-note' ) || a.classList.contains( 'evw-more' ) || ( a.closest( '.evw-empty' ) && a.getAttribute( 'rel' ) === 'nofollow' );
			if ( ! isNav ) {
				return;
			}
			e.preventDefault();
			load( calendar, a.href, true );
		} );
		var form = calendar.querySelector( '.evw-filter' );
		if ( form ) {
			form.setAttribute( 'data-evw-ready', '1' );
			var select = form.querySelector( '[data-evw-autosubmit]' );
			var submit = function ( e ) {
				if ( e ) {
					e.preventDefault();
				}
				var url = new URL( form.getAttribute( 'action' ) || window.location.href, window.location.href );
				new FormData( form ).forEach( function ( v, k ) {
					if ( v === '' ) {
						url.searchParams.delete( k );
					} else {
						url.searchParams.set( k, v );
					}
				} );
				load( calendar, url.toString(), true );
			};
			form.addEventListener( 'submit', submit );
			if ( select ) {
				select.addEventListener( 'change', function () {
					submit();
				} );
			}
		}
	}

	// Map: the OpenStreetMap iframe is only created when the button is clicked.
	function initMap( box ) {
		var button = box.querySelector( '.evw-map-toggle' );
		var frame = box.querySelector( '.evw-map-frame' );
		var src = box.getAttribute( 'data-evw-map' ) || '';
		if ( ! button || ! frame || src.indexOf( 'https://www.openstreetmap.org/export/embed.html?' ) !== 0 ) {
			return;
		}
		button.addEventListener( 'click', function () {
			var open = ! frame.hidden;
			if ( open ) {
				frame.hidden = true;
				button.setAttribute( 'aria-expanded', 'false' );
				button.textContent = box.getAttribute( 'data-evw-show' ) || 'Show map';
				return;
			}
			if ( ! frame.firstChild ) {
				var iframe = document.createElement( 'iframe' );
				iframe.src = src;
				iframe.title = box.getAttribute( 'data-evw-map-title' ) || 'Map';
				iframe.loading = 'lazy';
				iframe.referrerPolicy = 'no-referrer';
				iframe.setAttribute( 'sandbox', 'allow-scripts allow-same-origin' );
				frame.appendChild( iframe );
			}
			frame.hidden = false;
			button.setAttribute( 'aria-expanded', 'true' );
			button.textContent = box.getAttribute( 'data-evw-hide' ) || 'Hide map';
		} );
	}

	// Page caches (WP Rocket, LiteSpeed, host caches) can serve form HTML whose nonce has gone stale.
	// Ask the server for a fresh nonce and swap it in. Without JS the printed nonce is used as before.
	function refreshNonce( form, fieldName, params ) {
		var field = form.querySelector( 'input[name="' + fieldName + '"]' );
		if ( ! field || ! data.ajax || ! window.fetch || ! window.URLSearchParams ) {
			return;
		}
		var body = new URLSearchParams( params );
		body.set( 'action', 'evwr_rsvp_nonce' );
		fetch( data.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.ok ? r.json() : null;
			} )
			.then( function ( json ) {
				if ( json && json.success && json.data && json.data.nonce ) {
					field.value = json.data.nonce;
					form.setAttribute( 'data-evw-fresh', String( Date.now() ) );
				}
			} )
			.catch( function () {} );
	}

	function initNonce( form ) {
		var rsvp = form.classList.contains( 'evw-rsvp-form' );
		var evField = form.querySelector( 'input[name="evwr_event"]' );
		var tokField = form.querySelector( 'input[name="evwr_token"]' );
		var run = function () {
			if ( rsvp && evField ) {
				refreshNonce( form, '_evwr_nonce', { event: evField.value } );
			} else if ( tokField ) {
				refreshNonce( form, '_evwr_cancel_nonce', { token: tokField.value } );
			}
		};
		run();
		// A tab left open for hours: refresh again on focus when the token is over 30 minutes old.
		form.addEventListener( 'focusin', function () {
			var at = parseInt( form.getAttribute( 'data-evw-fresh' ) || '0', 10 );
			if ( Date.now() - at > 1800000 ) {
				form.setAttribute( 'data-evw-fresh', String( Date.now() ) );
				run();
			}
		} );
	}

	function boot() {
		document.querySelectorAll( '.evw-rsvp-form, .evw-cancel-form' ).forEach( initNonce );
		document.querySelectorAll( '[data-evw-calendar]' ).forEach( init );
		document.querySelectorAll( '[data-evw-map]' ).forEach( initMap );
	}

	window.addEventListener( 'popstate', function () {
		var cal = document.querySelector( '[data-evw-calendar]' );
		if ( cal ) {
			load( cal, window.location.href, false );
		}
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
