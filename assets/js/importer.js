/**
 * Eventwright: import from The Events Calendar (batched admin-ajax runner) and notice dismissal.
 * Plain JavaScript, no build step.
 */
( function () {
	'use strict';

	var cfg = window.eventwrightImporter || {};
	var i18n = window.wp && window.wp.i18n;
	var __ = i18n ? i18n.__ : function ( s ) {
		return s;
	};
	var sprintf = i18n ? i18n.sprintf : function ( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return s.replace( /%(\d+\$)?[sd]/g, function () {
			return args.length ? args.shift() : '';
		} );
	};

	function request( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );
		Object.keys( data || {} ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.json().catch( function () {
				/* translators: %d: HTTP status code */
				throw new Error( sprintf( __( 'The server sent an unexpected answer (HTTP %d). Try again in a moment.', 'eventwright' ), response.status ) );
			} );
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( ( json && json.data && json.data.message ) || __( 'Something went wrong.', 'eventwright' ) );
			}
			return json.data;
		} );
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, ms );
		} );
	}

	// Dismissible notice on Dashboard / Plugins / Events.
	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( target && target.closest && target.closest( '.evw-tec-notice .notice-dismiss' ) ) {
			request( 'evwr_tec_dismiss' ).catch( function () {} );
		}
	} );

	var startButton = document.getElementById( 'evw-import-start' );
	if ( ! startButton ) {
		return;
	}
	var undoButton = document.getElementById( 'evw-import-undo' );
	var retryButton = document.getElementById( 'evw-import-retry' );
	var progress = document.getElementById( 'evw-import-progress' );
	var bar = progress.querySelector( '.evw-importer__bar' );
	var fill = progress.querySelector( '.evw-importer__bar span' );
	var statusText = progress.querySelector( '.evw-importer__status' );
	var errorBox = document.getElementById( 'evw-import-error' );
	var errorText = errorBox.querySelector( '.evw-importer__error-text' );
	var running = false;
	var resumeTask = null;

	function busy( on ) {
		running = on;
		startButton.disabled = on;
		if ( undoButton ) {
			undoButton.disabled = on;
		}
	}

	function show( percent, message ) {
		progress.hidden = false;
		fill.style.width = percent + '%';
		bar.setAttribute( 'aria-valuenow', String( percent ) );
		statusText.textContent = message;
	}

	function fail( error, task ) {
		busy( false );
		resumeTask = task;
		errorText.textContent = error && error.message ? error.message : String( error );
		errorBox.hidden = false;
	}

	function go( url ) {
		running = false;
		window.location.href = url;
	}

	// Import: start, then one batch per request until done. Network hiccups are retried a few times.
	function importLoop( task, retries ) {
		return request( 'evwr_tec_import', { task: task } ).then( function ( data ) {
			if ( data.busy ) {
				return wait( 2000 ).then( function () {
					return importLoop( 'step', 0 );
				} );
			}
			show( data.percent, data.message );
			if ( 'done' === data.status ) {
				show( 100, __( 'Finished. Loading the report…', 'eventwright' ) );
				return go( cfg.pageUrl + '&evwr_done=1' );
			}
			return importLoop( 'step', 0 );
		}, function ( error ) {
			if ( retries < 3 && 'start' !== task ) {
				return wait( 3000 ).then( function () {
					return importLoop( task, retries + 1 );
				} );
			}
			fail( error, 'step' );
		} );
	}

	function undoLoop( retries ) {
		return request( 'evwr_tec_import', { task: 'undo' } ).then( function ( data ) {
			if ( data.busy ) {
				return wait( 2000 ).then( function () {
					return undoLoop( 0 );
				} );
			}
			/* translators: %d: number of items left */
			show( data.done ? 100 : 50, data.done ? __( 'Done.', 'eventwright' ) : sprintf( __( 'Removing imported items: %d left…', 'eventwright' ), data.remaining ) );
			if ( data.done ) {
				return go( cfg.pageUrl + '&evwr_undone=1' );
			}
			return undoLoop( 0 );
		}, function ( error ) {
			if ( retries < 3 ) {
				return wait( 3000 ).then( function () {
					return undoLoop( retries + 1 );
				} );
			}
			fail( error, 'undo' );
		} );
	}

	startButton.addEventListener( 'click', function () {
		if ( running ) {
			return;
		}
		errorBox.hidden = true;
		busy( true );
		show( 0, __( 'Starting…', 'eventwright' ) );
		importLoop( 'start', 0 );
	} );

	if ( retryButton ) {
		retryButton.addEventListener( 'click', function () {
			if ( running || ! resumeTask ) {
				return;
			}
			errorBox.hidden = true;
			busy( true );
			if ( 'undo' === resumeTask ) {
				undoLoop( 0 );
			} else {
				importLoop( 'step', 0 );
			}
		} );
	}

	if ( undoButton ) {
		undoButton.addEventListener( 'click', function () {
			if ( running ) {
				return;
			}
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Undo the import? Everything it created in Eventwright is deleted for good. The Events Calendar is not touched.', 'eventwright' ) ) ) {
				return;
			}
			errorBox.hidden = true;
			busy( true );
			show( 0, __( 'Removing imported items…', 'eventwright' ) );
			undoLoop( 0 );
		} );
	}

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( running ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
}() );
