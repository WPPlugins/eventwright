/* Eventwright: event settings in the block editor sidebar. Plain JS, no build step. */
( function ( wp ) {
	'use strict';
	if ( ! wp || ! wp.plugins || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var registerPlugin = wp.plugins.registerPlugin;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	var C = wp.components;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var useEntityProp = wp.coreData.useEntityProp;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var cfg = window.eventwrightEditor || {};
	var DAYS = [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ];
	var DAY_NAMES = {
		MO: __( 'Mon', 'eventwright' ),
		TU: __( 'Tue', 'eventwright' ),
		WE: __( 'Wed', 'eventwright' ),
		TH: __( 'Thu', 'eventwright' ),
		FR: __( 'Fri', 'eventwright' ),
		SA: __( 'Sat', 'eventwright' ),
		SU: __( 'Sun', 'eventwright' ),
	};
	var DAY_FULL = {
		MO: __( 'Monday', 'eventwright' ),
		TU: __( 'Tuesday', 'eventwright' ),
		WE: __( 'Wednesday', 'eventwright' ),
		TH: __( 'Thursday', 'eventwright' ),
		FR: __( 'Friday', 'eventwright' ),
		SA: __( 'Saturday', 'eventwright' ),
		SU: __( 'Sunday', 'eventwright' ),
	};

	if ( ! Panel ) {
		return;
	}

	/* ---------- helpers ---------- */

	function toInput( v, dateOnly ) {
		if ( ! v ) {
			return '';
		}
		v = String( v ).replace( ' ', 'T' );
		return dateOnly ? v.slice( 0, 10 ) : v.slice( 0, 16 );
	}

	function fromInput( v, dateOnly ) {
		if ( ! v ) {
			return '';
		}
		if ( dateOnly ) {
			return v.slice( 0, 10 ) + ' 00:00:00';
		}
		v = v.replace( 'T', ' ' );
		return v.length === 16 ? v + ':00' : v;
	}

	function parseLocal( s ) {
		var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec( s || '' );
		return m ? Date.UTC( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ], +m[ 4 ], +m[ 5 ] ) : null;
	}

	function formatLocal( ms ) {
		var d = new Date( ms );
		function p( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		}
		return d.getUTCFullYear() + '-' + p( d.getUTCMonth() + 1 ) + '-' + p( d.getUTCDate() ) + ' ' + p( d.getUTCHours() ) + ':' + p( d.getUTCMinutes() ) + ':00';
	}

	function readRule( json ) {
		var base = { freq: 'none', interval: 1, byday: [], monthly: 'day', nth: 1, nth_day: 'MO', end: 'never', until: '', count: 0, rdates: [], exdates: [] };
		if ( ! json ) {
			return base;
		}
		try {
			var r = JSON.parse( json );
			return Object.assign( base, r || {} );
		} catch ( e ) {
			return base;
		}
	}

	function postTitle( rec ) {
		if ( ! rec ) {
			return '';
		}
		var t = rec.title && ( rec.title.raw !== undefined ? rec.title.raw : rec.title.rendered );
		var tmp = document.createElement( 'textarea' );
		tmp.innerHTML = t || '';
		return tmp.value || sprintf( __( '(no title) #%d', 'eventwright' ), rec.id );
	}

	/* ---------- hook: meta of the current event ---------- */

	function useEventMeta() {
		var postType = useSelect( function ( s ) {
			return s( 'core/editor' ).getCurrentPostType();
		}, [] );
		var postId = useSelect( function ( s ) {
			return s( 'core/editor' ).getCurrentPostId();
		}, [] );
		var pair = useEntityProp( 'postType', postType, 'meta' );
		var meta = pair[ 0 ] || {};
		var setMeta = pair[ 1 ];
		return {
			ok: postType === 'evwr_event',
			postId: postId,
			meta: meta,
			set: function ( changes ) {
				setMeta( Object.assign( {}, meta, changes ) );
			},
		};
	}

	/* ---------- Date & time ---------- */

	function DatePanel() {
		var m = useEventMeta();
		if ( ! m.ok ) {
			return null;
		}
		var meta = m.meta;
		var allDay = !! meta._evwr_all_day;
		var start = meta._evwr_start || '';
		var end = meta._evwr_end || '';

		function onStart( v ) {
			var newStart = fromInput( v, allDay );
			var changes = { _evwr_start: newStart };
			var s0 = parseLocal( start );
			var e0 = parseLocal( end );
			var s1 = parseLocal( newStart );
			if ( s1 !== null ) {
				var dur = s0 !== null && e0 !== null && e0 >= s0 ? e0 - s0 : ( allDay ? 0 : 2 * 3600 * 1000 );
				changes._evwr_end = formatLocal( s1 + dur );
			}
			m.set( changes );
		}

		function onEnd( v ) {
			m.set( { _evwr_end: fromInput( v, allDay ) } );
		}

		var tzOptions = [ { value: '', label: sprintf( __( 'Site timezone (%s)', 'eventwright' ), cfg.siteTimezone || 'UTC' ) } ].concat(
			( cfg.timezones || [] ).map( function ( z ) {
				return { value: z, label: z };
			} )
		);
		var endBeforeStart = start && end && parseLocal( end ) !== null && parseLocal( end ) < parseLocal( start );

		return el(
			Panel,
			{ name: 'evw-date', title: __( 'Date and time', 'eventwright' ), className: 'evw-panel', initialOpen: true },
			! start && el( C.Notice, { status: 'warning', isDismissible: false }, __( 'Set a start date so the event shows in the calendar.', 'eventwright' ) ),
			el( C.ToggleControl, {
				label: __( 'All day', 'eventwright' ),
				checked: allDay,
				onChange: function ( v ) {
					m.set( { _evwr_all_day: v } );
				},
				__nextHasNoMarginBottom: true,
			} ),
			el( C.TextControl, {
				label: __( 'Starts', 'eventwright' ),
				type: allDay ? 'date' : 'datetime-local',
				value: toInput( start, allDay ),
				onChange: onStart,
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			el( C.TextControl, {
				label: __( 'Ends', 'eventwright' ),
				type: allDay ? 'date' : 'datetime-local',
				value: toInput( end, allDay ),
				onChange: onEnd,
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			endBeforeStart && el( C.Notice, { status: 'error', isDismissible: false }, __( 'The end is before the start.', 'eventwright' ) ),
			el( C.SelectControl, {
				label: __( 'Timezone', 'eventwright' ),
				value: meta._evwr_timezone || '',
				options: tzOptions,
				onChange: function ( v ) {
					m.set( { _evwr_timezone: v } );
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} )
		);
	}

	/* ---------- Repeats ---------- */

	function linesToDates( text, withTime, start, end ) {
		var out = [];
		var dur = parseLocal( end ) !== null && parseLocal( start ) !== null ? parseLocal( end ) - parseLocal( start ) : 0;
		String( text || '' ).split( /\n+/ ).forEach( function ( line ) {
			line = line.trim();
			if ( ! line ) {
				return;
			}
			if ( ! withTime ) {
				if ( /^\d{4}-\d{2}-\d{2}$/.test( line ) ) {
					out.push( line );
				}
				return;
			}
			var m = /^(\d{4}-\d{2}-\d{2})(?:[ T](\d{1,2}:\d{2}))?$/.exec( line );
			if ( ! m ) {
				return;
			}
			var time = m[ 2 ] ? ( m[ 2 ].length === 4 ? '0' + m[ 2 ] : m[ 2 ] ) : ( start ? start.slice( 11, 16 ) : '00:00' );
			var s = m[ 1 ] + ' ' + time + ':00';
			var sm = parseLocal( s );
			out.push( { start: s, end: sm !== null ? formatLocal( sm + Math.max( 0, dur ) ) : s } );
		} );
		return out;
	}

	function RepeatPanel() {
		var m = useEventMeta();
		var rdState = useState( null );
		var exState = useState( null );
		if ( ! m.ok ) {
			return null;
		}
		var rule = readRule( m.meta._evwr_recurrence );
		function update( changes ) {
			var r = Object.assign( {}, rule, changes );
			var empty = r.freq === 'none' && ( ! r.rdates || ! r.rdates.length ) && ( ! r.exdates || ! r.exdates.length );
			m.set( { _evwr_recurrence: empty ? '' : JSON.stringify( r ) } );
		}
		var startDay = m.meta._evwr_start ? DAYS[ ( new Date( parseLocal( m.meta._evwr_start ) ).getUTCDay() + 6 ) % 7 ] : null;
		var byday = rule.byday && rule.byday.length ? rule.byday : ( startDay ? [ startDay ] : [] );
		var rdText = rdState[ 0 ] !== null ? rdState[ 0 ] : ( rule.rdates || [] ).map( function ( r ) {
			return String( r.start ).slice( 0, 16 );
		} ).join( '\n' );
		var exText = exState[ 0 ] !== null ? exState[ 0 ] : ( rule.exdates || [] ).join( '\n' );

		var everyLabel = {
			daily: __( 'Repeat every … days', 'eventwright' ),
			weekly: __( 'Repeat every … weeks', 'eventwright' ),
			monthly: __( 'Repeat every … months', 'eventwright' ),
			yearly: __( 'Repeat every … years', 'eventwright' ),
		};

		return el(
			Panel,
			{ name: 'evw-repeat', title: __( 'Repeats', 'eventwright' ), className: 'evw-panel', initialOpen: rule.freq !== 'none' },
			el( C.SelectControl, {
				label: __( 'Repeats', 'eventwright' ),
				value: rule.freq,
				options: [
					{ value: 'none', label: __( 'Does not repeat', 'eventwright' ) },
					{ value: 'daily', label: __( 'Daily', 'eventwright' ) },
					{ value: 'weekly', label: __( 'Weekly', 'eventwright' ) },
					{ value: 'monthly', label: __( 'Monthly', 'eventwright' ) },
					{ value: 'yearly', label: __( 'Yearly', 'eventwright' ) },
				],
				onChange: function ( v ) {
					update( { freq: v } );
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			rule.freq !== 'none' &&
				el(
					Fragment,
					null,
					el( C.TextControl, {
						label: everyLabel[ rule.freq ],
						type: 'number',
						min: 1,
						max: 99,
						value: String( rule.interval || 1 ),
						onChange: function ( v ) {
							update( { interval: Math.max( 1, parseInt( v, 10 ) || 1 ) } );
						},
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					rule.freq === 'weekly' &&
						el(
							'fieldset',
							{ className: 'evw-days-picker' },
							el( 'legend', null, __( 'On', 'eventwright' ) ),
							DAYS.map( function ( d ) {
								var on = byday.indexOf( d ) !== -1;
								return el(
									C.Button,
									{
										key: d,
										variant: on ? 'primary' : 'secondary',
										isPressed: on,
										'aria-label': DAY_FULL[ d ],
										size: 'compact',
										onClick: function () {
											var next = on ? byday.filter( function ( x ) {
												return x !== d;
											} ) : byday.concat( [ d ] );
											update( { byday: next.length ? next : byday } );
										},
									},
									DAY_NAMES[ d ]
								);
							} )
						),
					rule.freq === 'monthly' &&
						el(
							Fragment,
							null,
							el( C.RadioControl, {
								label: __( 'Monthly on', 'eventwright' ),
								selected: rule.monthly,
								options: [
									{ value: 'day', label: m.meta._evwr_start ? sprintf( __( 'Day %d of the month', 'eventwright' ), parseInt( m.meta._evwr_start.slice( 8, 10 ), 10 ) ) : __( 'Same date each month', 'eventwright' ) },
									{ value: 'nth', label: __( 'A weekday, like "second Tuesday"', 'eventwright' ) },
								],
								onChange: function ( v ) {
									var changes = { monthly: v };
									if ( v === 'nth' && m.meta._evwr_start ) {
										var day = parseInt( m.meta._evwr_start.slice( 8, 10 ), 10 );
										changes.nth = Math.min( 4, Math.ceil( day / 7 ) );
										changes.nth_day = startDay || 'MO';
									}
									update( changes );
								},
							} ),
							rule.monthly === 'nth' &&
								el(
									'div',
									{ className: 'evw-inline' },
									el( C.SelectControl, {
										label: __( 'Which', 'eventwright' ),
										value: String( rule.nth ),
										options: [
											{ value: '1', label: __( 'First', 'eventwright' ) },
											{ value: '2', label: __( 'Second', 'eventwright' ) },
											{ value: '3', label: __( 'Third', 'eventwright' ) },
											{ value: '4', label: __( 'Fourth', 'eventwright' ) },
											{ value: '-1', label: __( 'Last', 'eventwright' ) },
										],
										onChange: function ( v ) {
											update( { nth: parseInt( v, 10 ) } );
										},
										__nextHasNoMarginBottom: true,
									} ),
									el( C.SelectControl, {
										label: __( 'Day', 'eventwright' ),
										value: rule.nth_day,
										options: DAYS.map( function ( d ) {
											return { value: d, label: DAY_FULL[ d ] };
										} ),
										onChange: function ( v ) {
											update( { nth_day: v } );
										},
										__nextHasNoMarginBottom: true,
									} )
								)
						),
					el( C.RadioControl, {
						label: __( 'Ends', 'eventwright' ),
						selected: rule.end,
						options: [
							{ value: 'never', label: __( 'Never', 'eventwright' ) },
							{ value: 'until', label: __( 'On a date', 'eventwright' ) },
							{ value: 'count', label: __( 'After a number of times', 'eventwright' ) },
						],
						onChange: function ( v ) {
							update( { end: v } );
						},
					} ),
					rule.end === 'until' &&
						el( C.TextControl, {
							label: __( 'Last date', 'eventwright' ),
							type: 'date',
							value: rule.until || '',
							onChange: function ( v ) {
								update( { until: v } );
							},
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
						} ),
					rule.end === 'count' &&
						el( C.TextControl, {
							label: __( 'Number of times', 'eventwright' ),
							type: 'number',
							min: 1,
							value: rule.count ? String( rule.count ) : '',
							onChange: function ( v ) {
								update( { count: Math.max( 0, parseInt( v, 10 ) || 0 ) } );
							},
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
						} )
				),
			el( C.TextareaControl, {
				label: __( 'Extra dates', 'eventwright' ),
				help: __( 'One per line, like 2026-12-24 18:00. Uses the same length as the main date.', 'eventwright' ),
				value: rdText,
				rows: 3,
				onChange: function ( v ) {
					rdState[ 1 ]( v );
				},
				onBlur: function () {
					update( { rdates: linesToDates( rdText, true, m.meta._evwr_start, m.meta._evwr_end ) } );
					rdState[ 1 ]( null );
				},
				__nextHasNoMarginBottom: true,
			} ),
			el( C.TextareaControl, {
				label: __( 'Skip these dates', 'eventwright' ),
				help: __( 'One per line, like 2026-12-31.', 'eventwright' ),
				value: exText,
				rows: 2,
				onChange: function ( v ) {
					exState[ 1 ]( v );
				},
				onBlur: function () {
					update( { exdates: linesToDates( exText, false ) } );
					exState[ 1 ]( null );
				},
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	/* ---------- Venue & organizers ---------- */

	function PlacePanel() {
		var m = useEventMeta();
		var venueSearch = useState( '' );
		var newVenue = useState( '' );
		var busy = useState( false );
		var core = useDispatch( 'core' );
		var data = useSelect(
			function ( s ) {
				var q = { per_page: 100, orderby: 'title', order: 'asc', status: 'publish,draft,private', context: 'edit' };
				if ( venueSearch[ 0 ] ) {
					q.search = venueSearch[ 0 ];
				}
				return {
					venues: s( 'core' ).getEntityRecords( 'postType', 'evwr_venue', q ) || [],
					orgs: s( 'core' ).getEntityRecords( 'postType', 'evwr_organizer', { per_page: 100, orderby: 'title', order: 'asc', status: 'publish,draft,private', context: 'edit' } ) || [],
					current: m.meta._evwr_venue_id ? s( 'core' ).getEntityRecord( 'postType', 'evwr_venue', m.meta._evwr_venue_id ) : null,
				};
			},
			[ venueSearch[ 0 ], m.meta._evwr_venue_id ]
		);
		if ( ! m.ok ) {
			return null;
		}

		var venueOptions = data.venues.map( function ( v ) {
			return { value: String( v.id ), label: postTitle( v ) };
		} );
		if ( data.current && ! venueOptions.some( function ( o ) {
			return o.value === String( data.current.id );
		} ) ) {
			venueOptions.unshift( { value: String( data.current.id ), label: postTitle( data.current ) } );
		}

		var orgIds = ( m.meta._evwr_organizer_ids || [] ).map( Number );
		var byId = {};
		var byTitle = {};
		data.orgs.forEach( function ( o ) {
			byId[ o.id ] = postTitle( o );
			byTitle[ postTitle( o ).toLowerCase() ] = o.id;
		} );
		var tokens = orgIds.map( function ( id ) {
			return byId[ id ] || '#' + id;
		} );

		function create( type, title ) {
			busy[ 1 ]( true );
			return core.saveEntityRecord( 'postType', type, { title: title, status: 'publish' } ).finally( function () {
				busy[ 1 ]( false );
			} );
		}

		return el(
			Panel,
			{ name: 'evw-place', title: __( 'Venue and organizers', 'eventwright' ), className: 'evw-panel', initialOpen: true },
			el( C.ComboboxControl, {
				label: __( 'Venue', 'eventwright' ),
				value: m.meta._evwr_venue_id ? String( m.meta._evwr_venue_id ) : null,
				options: venueOptions,
				onChange: function ( v ) {
					m.set( { _evwr_venue_id: v ? parseInt( v, 10 ) : 0 } );
				},
				onFilterValueChange: function ( v ) {
					venueSearch[ 1 ]( v );
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			el(
				'div',
				{ className: 'evw-inline evw-new' },
				el( C.TextControl, {
					label: __( 'New venue', 'eventwright' ),
					hideLabelFromVision: true,
					placeholder: __( 'New venue name', 'eventwright' ),
					value: newVenue[ 0 ],
					onChange: newVenue[ 1 ],
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				el(
					C.Button,
					{
						variant: 'secondary',
						disabled: ! newVenue[ 0 ].trim() || busy[ 0 ],
						onClick: function () {
							create( 'evwr_venue', newVenue[ 0 ].trim() ).then( function ( rec ) {
								if ( rec && rec.id ) {
									m.set( { _evwr_venue_id: rec.id } );
									newVenue[ 1 ]( '' );
								}
							} );
						},
					},
					__( 'Add', 'eventwright' )
				)
			),
			m.meta._evwr_venue_id
				? el( 'p', { className: 'evw-help' }, el( 'a', { href: 'post.php?post=' + m.meta._evwr_venue_id + '&action=edit', target: '_blank', rel: 'noopener' }, __( 'Edit venue address', 'eventwright' ) ) )
				: null,
			el( C.FormTokenField, {
				label: __( 'Organizers', 'eventwright' ),
				value: tokens,
				suggestions: Object.keys( byTitle ).length ? data.orgs.map( postTitle ) : [],
				__experimentalExpandOnFocus: true,
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
				onChange: function ( list ) {
					var ids = [];
					var pending = [];
					list.forEach( function ( t ) {
						var title = typeof t === 'string' ? t : t.value;
						var hash = /^#(\d+)$/.exec( title );
						if ( hash ) {
							ids.push( +hash[ 1 ] );
						} else if ( byTitle[ title.toLowerCase() ] ) {
							ids.push( byTitle[ title.toLowerCase() ] );
						} else if ( title.trim() ) {
							pending.push( title.trim() );
						}
					} );
					m.set( { _evwr_organizer_ids: ids } );
					pending.forEach( function ( title ) {
						create( 'evwr_organizer', title ).then( function ( rec ) {
							if ( rec && rec.id ) {
								ids = ids.concat( [ rec.id ] );
								m.set( { _evwr_organizer_ids: ids } );
							}
						} );
					} );
				},
			} ),
			el( 'p', { className: 'evw-help' }, __( 'Type a new name and press Enter to add an organizer.', 'eventwright' ) )
		);
	}

	/* ---------- Details ---------- */

	function DetailsPanel() {
		var m = useEventMeta();
		if ( ! m.ok ) {
			return null;
		}
		var meta = m.meta;
		function text( key, label, type, help ) {
			return el( C.TextControl, {
				label: label,
				help: help,
				type: type || 'text',
				value: meta[ key ] || '',
				onChange: function ( v ) {
					var c = {};
					c[ key ] = v;
					m.set( c );
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} );
		}
		return el(
			Panel,
			{ name: 'evw-details', title: __( 'Cost, links and status', 'eventwright' ), className: 'evw-panel', initialOpen: false },
			text( '_evwr_cost', __( 'Cost', 'eventwright' ), 'text', sprintf( __( 'A number (shown as %s10), "Free", or any text.', 'eventwright' ), cfg.currency || '$' ) ),
			text( '_evwr_website', __( 'Event website or tickets link', 'eventwright' ), 'url' ),
			text( '_evwr_online_url', __( 'Online event link', 'eventwright' ), 'url' ),
			el( C.SelectControl, {
				label: __( 'Status', 'eventwright' ),
				value: meta._evwr_status || 'scheduled',
				options: [
					{ value: 'scheduled', label: __( 'Scheduled', 'eventwright' ) },
					{ value: 'cancelled', label: __( 'Cancelled', 'eventwright' ) },
					{ value: 'postponed', label: __( 'Postponed', 'eventwright' ) },
					{ value: 'moved_online', label: __( 'Moved online', 'eventwright' ) },
				],
				onChange: function ( v ) {
					m.set( { _evwr_status: v } );
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			el( C.ToggleControl, {
				label: __( 'Hide from calendar and lists', 'eventwright' ),
				checked: !! meta._evwr_hide_from_lists,
				onChange: function ( v ) {
					m.set( { _evwr_hide_from_lists: v } );
				},
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	/* ---------- RSVP ---------- */

	function RsvpPanel() {
		var m = useEventMeta();
		if ( ! m.ok ) {
			return null;
		}
		var meta = m.meta;
		var on = !! meta._evwr_rsvp_enabled;
		return el(
			Panel,
			{ name: 'evw-rsvp', title: __( 'RSVP', 'eventwright' ), className: 'evw-panel', initialOpen: on },
			el( C.ToggleControl, {
				label: __( 'Let people RSVP on the event page', 'eventwright' ),
				checked: on,
				onChange: function ( v ) {
					m.set( { _evwr_rsvp_enabled: v } );
				},
				__nextHasNoMarginBottom: true,
			} ),
			on &&
				el(
					Fragment,
					null,
					el( C.TextControl, {
						label: __( 'Places', 'eventwright' ),
						help: __( '0 means no limit.', 'eventwright' ),
						type: 'number',
						min: 0,
						value: String( meta._evwr_rsvp_capacity || 0 ),
						onChange: function ( v ) {
							m.set( { _evwr_rsvp_capacity: Math.max( 0, parseInt( v, 10 ) || 0 ) } );
						},
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					el( C.ToggleControl, {
						label: __( 'Waitlist when full', 'eventwright' ),
						help: __( 'Guests join a waitlist and are promoted in order when a place opens.', 'eventwright' ),
						checked: !! meta._evwr_rsvp_waitlist,
						onChange: function ( v ) {
							m.set( { _evwr_rsvp_waitlist: v } );
						},
						__nextHasNoMarginBottom: true,
					} ),
					el( C.TextControl, {
						label: __( 'Most people per RSVP', 'eventwright' ),
						type: 'number',
						min: 1,
						max: 100,
						value: String( meta._evwr_rsvp_max_per || 10 ),
						onChange: function ( v ) {
							m.set( { _evwr_rsvp_max_per: Math.min( 100, Math.max( 1, parseInt( v, 10 ) || 1 ) ) } );
						},
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					el( C.TextControl, {
						label: __( 'RSVPs close (optional)', 'eventwright' ),
						help: __( 'Empty means they close when the event starts.', 'eventwright' ),
						type: 'datetime-local',
						value: toInput( meta._evwr_rsvp_closes, false ),
						onChange: function ( v ) {
							m.set( { _evwr_rsvp_closes: fromInput( v, false ) } );
						},
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					m.postId && cfg.attendeesUrl
						? el( 'p', null, el( 'a', { href: cfg.attendeesUrl + m.postId }, __( 'See attendees', 'eventwright' ) ) )
						: null
				)
		);
	}

	/* New events: open the date and venue panels so the important fields are visible. */
	function OpenDefaults() {
		var m = useEventMeta();
		var hasStart = !! m.meta._evwr_start;
		wp.element.useEffect( function () {
			var ed = wp.data.select( 'core/editor' );
			if ( ! m.ok || hasStart || ! ed.isEditorPanelOpened ) {
				return;
			}
			[ 'eventwright-event/evw-date', 'eventwright-event/evw-place' ].forEach( function ( name ) {
				if ( ! ed.isEditorPanelOpened( name ) ) {
					wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( name );
				}
			} );
			// Only on first render of a new event.
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [] );
		return null;
	}

	registerPlugin( 'eventwright-event', {
		render: function () {
			return el( Fragment, null, el( OpenDefaults ), el( DatePanel ), el( RepeatPanel ), el( PlacePanel ), el( DetailsPanel ), el( RsvpPanel ) );
		},
		icon: 'calendar-alt',
	} );
} )( window.wp );
