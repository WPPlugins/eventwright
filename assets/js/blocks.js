/* Eventwright blocks (editor side). Plain JS, no build step. Front end is rendered by PHP. */
( function ( wp ) {
	'use strict';
	if ( ! wp || ! wp.blocks ) {
		return;
	}
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var C = wp.components;
	var be = wp.blockEditor;
	var SSR = wp.serverSideRender;
	var useSelect = wp.data.useSelect;
	var __ = wp.i18n.__;

	function useCategories() {
		return useSelect( function ( s ) {
			return s( 'core' ).getEntityRecords( 'taxonomy', 'evwr_event_cat', { per_page: 100, hide_empty: false } ) || [];
		}, [] );
	}

	function CategoryPicker( props ) {
		var cats = useCategories();
		var byId = {};
		var byName = {};
		cats.forEach( function ( c ) {
			var name = c.name.replace( /&amp;/g, '&' );
			byId[ c.id ] = name;
			byName[ name.toLowerCase() ] = c.id;
		} );
		return el( C.FormTokenField, {
			label: __( 'Only these categories', 'eventwright' ),
			value: ( props.value || [] ).map( function ( id ) {
				return byId[ id ] || '#' + id;
			} ),
			suggestions: cats.map( function ( c ) {
				return c.name.replace( /&amp;/g, '&' );
			} ),
			__experimentalExpandOnFocus: true,
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			onChange: function ( list ) {
				var ids = [];
				list.forEach( function ( t ) {
					var name = ( typeof t === 'string' ? t : t.value ).toLowerCase();
					var hash = /^#(\d+)$/.exec( name );
					if ( hash ) {
						ids.push( +hash[ 1 ] );
					} else if ( byName[ name ] ) {
						ids.push( byName[ name ] );
					}
				} );
				props.onChange( ids );
			},
		} );
	}

	function preview( name, attributes, postId ) {
		return el(
			C.Disabled,
			null,
			el( SSR, {
				block: name,
				attributes: attributes,
				urlQueryArgs: postId ? { post_id: postId } : {},
				EmptyResponsePlaceholder: function () {
					return el( C.Placeholder, { icon: 'calendar-alt', label: __( 'Nothing to show yet', 'eventwright' ) }, __( 'Add an event with a date, or pick another event.', 'eventwright' ) );
				},
			} )
		);
	}

	function usePostId() {
		return useSelect( function ( s ) {
			var ed = s( 'core/editor' );
			return ed && ed.getCurrentPostId ? ed.getCurrentPostId() : 0;
		}, [] );
	}

	wp.blocks.registerBlockType( 'eventwright/calendar', {
		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			return el(
				'div',
				be.useBlockProps(),
				el(
					be.InspectorControls,
					null,
					el(
						C.PanelBody,
						{ title: __( 'Calendar settings', 'eventwright' ) },
						el( C.SelectControl, {
							label: __( 'Start with', 'eventwright' ),
							value: a.view,
							options: [
								{ value: 'month', label: __( 'Month', 'eventwright' ) },
								{ value: 'week', label: __( 'Week', 'eventwright' ) },
								{ value: 'list', label: __( 'List', 'eventwright' ) },
							],
							onChange: function ( v ) {
								set( { view: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( CategoryPicker, {
							value: a.categories,
							onChange: function ( v ) {
								set( { categories: v } );
							},
						} ),
						el( C.ToggleControl, {
							label: __( 'Show category filter', 'eventwright' ),
							checked: a.showFilters,
							onChange: function ( v ) {
								set( { showFilters: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( C.ToggleControl, {
							label: __( 'Show subscribe links', 'eventwright' ),
							checked: a.showSubscribe,
							onChange: function ( v ) {
								set( { showSubscribe: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( C.ToggleControl, {
							label: __( 'Show images in the list', 'eventwright' ),
							checked: a.showImages,
							onChange: function ( v ) {
								set( { showImages: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( C.RangeControl, {
							label: __( 'Events per list page', 'eventwright' ),
							value: a.perPage,
							min: 1,
							max: 50,
							onChange: function ( v ) {
								set( { perPage: v } );
							},
							__nextHasNoMarginBottom: true,
						} )
					)
				),
				preview( 'eventwright/calendar', a )
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'eventwright/upcoming', {
		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			return el(
				'div',
				be.useBlockProps(),
				el(
					be.InspectorControls,
					null,
					el(
						C.PanelBody,
						{ title: __( 'List settings', 'eventwright' ) },
						el( C.RangeControl, {
							label: __( 'Number of events', 'eventwright' ),
							value: a.limit,
							min: 1,
							max: 20,
							onChange: function ( v ) {
								set( { limit: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( C.SelectControl, {
							label: __( 'Layout', 'eventwright' ),
							value: a.layout,
							options: [
								{ value: 'list', label: __( 'List', 'eventwright' ) },
								{ value: 'grid', label: __( 'Cards', 'eventwright' ) },
							],
							onChange: function ( v ) {
								set( { layout: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( CategoryPicker, {
							value: a.categories,
							onChange: function ( v ) {
								set( { categories: v } );
							},
						} ),
						el( C.ToggleControl, {
							label: __( 'Show images', 'eventwright' ),
							checked: a.showImages,
							onChange: function ( v ) {
								set( { showImages: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( C.ToggleControl, {
							label: __( 'Show venue', 'eventwright' ),
							checked: a.showVenue,
							onChange: function ( v ) {
								set( { showVenue: v } );
							},
							__nextHasNoMarginBottom: true,
						} ),
						el( C.ToggleControl, {
							label: __( 'Show "View all events" link', 'eventwright' ),
							checked: a.showAllLink,
							onChange: function ( v ) {
								set( { showAllLink: v } );
							},
							__nextHasNoMarginBottom: true,
						} )
					)
				),
				preview( 'eventwright/upcoming', a )
			);
		},
		save: function () {
			return null;
		},
	} );

	function singleEventBlock( name, emptyText ) {
		wp.blocks.registerBlockType( name, {
			edit: function ( props ) {
				var postId = usePostId();
				var postType = useSelect( function ( s ) {
					var ed = s( 'core/editor' );
					return ed && ed.getCurrentPostType ? ed.getCurrentPostType() : '';
				}, [] );
				var a = props.attributes;
				var onEvent = postType === 'evwr_event';
				return el(
					'div',
					be.useBlockProps(),
					el(
						be.InspectorControls,
						null,
						el(
							C.PanelBody,
							{ title: __( 'Event', 'eventwright' ) },
							el( C.TextControl, {
								label: __( 'Event ID (leave empty on event pages)', 'eventwright' ),
								type: 'number',
								value: a.eventId ? String( a.eventId ) : '',
								onChange: function ( v ) {
									props.setAttributes( { eventId: parseInt( v, 10 ) || 0 } );
								},
								__nextHasNoMarginBottom: true,
							} )
						)
					),
					onEvent || a.eventId
						? preview( name, a, onEvent ? postId : 0 )
						: el( C.Placeholder, { icon: 'calendar-alt', label: wp.blocks.getBlockType( name ).title }, emptyText )
				);
			},
			save: function () {
				return null;
			},
		} );
	}

	singleEventBlock( 'eventwright/event-details', __( 'Shows the details of the event. Use it on event pages, or enter an event ID in the block settings.', 'eventwright' ) );
	singleEventBlock( 'eventwright/rsvp', __( 'Shows the RSVP form. Use it on event pages, or enter an event ID in the block settings.', 'eventwright' ) );
} )( window.wp );
