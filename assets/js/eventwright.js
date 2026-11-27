/* Eventwright front end: in-page calendar navigation (works without JS too). */
( function () {
	'use strict';

	var data = window.eventwrightData || {};
	var STATE_KEYS = [ 'evwr_view', 'evwr_month', 'evwr_day', 'evwr_cat', 'evwr_page' ];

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

	function boot() {
		document.querySelectorAll( '[data-evw-calendar]' ).forEach( init );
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
