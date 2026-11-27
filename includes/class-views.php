<?php
/**
 * Calendar views: month grid, list, upcoming list.
 *
 * @package Eventwright
 */

namespace Eventwright;

defined( 'ABSPATH' ) || exit;

/**
 * Renders calendar HTML.
 */
class Views {

	/**
	 * Query args the views read from the URL.
	 *
	 * @var string[]
	 */
	const STATE_KEYS = array( 'evwr_view', 'evwr_month', 'evwr_week', 'evwr_day', 'evwr_cat', 'evwr_page' );

	/**
	 * Read view state from the request (query vars first, then $_GET).
	 *
	 * @return array
	 */
	public static function request_state() {
		$state = array();
		foreach ( self::STATE_KEYS as $key ) {
			$val = get_query_var( $key );
			if ( '' === $val || null === $val ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
				$val = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			}
			$state[ $key ] = is_string( $val ) ? $val : '';
		}
		return self::clean_state( $state );
	}

	/**
	 * Validate view state.
	 *
	 * @param array $state Raw.
	 * @return array
	 */
	public static function clean_state( array $state ) {
		$out  = array(
			'view'  => '',
			'month' => '',
			'week'  => '',
			'day'   => '',
			'cat'   => '',
			'page'  => 1,
		);
		$view = isset( $state['evwr_view'] ) ? sanitize_key( $state['evwr_view'] ) : '';
		if ( $view ) {
			if ( isset( Compat_TEC::VIEWS[ $view ] ) ) {
				$view = Compat_TEC::VIEWS[ $view ];
			}
			$out['view'] = in_array( $view, array( 'month', 'week', 'list', 'past' ), true ) ? $view : '';
		}
		if ( ! empty( $state['evwr_month'] ) && preg_match( '/^(\d{4})-(\d{2})$/', $state['evwr_month'], $m ) && (int) $m[2] >= 1 && (int) $m[2] <= 12 && (int) $m[1] > 1900 && (int) $m[1] < 2200 ) {
			$out['month'] = $state['evwr_month'];
		}
		if ( ! empty( $state['evwr_day'] ) ) {
			$d          = eventwright_sanitize_local_datetime( $state['evwr_day'] );
			$out['day'] = $d ? substr( $d, 0, 10 ) : '';
		}
		if ( ! empty( $state['evwr_week'] ) ) {
			$d           = eventwright_sanitize_local_datetime( $state['evwr_week'] );
			$out['week'] = $d ? substr( $d, 0, 10 ) : '';
		}
		if ( ! empty( $state['evwr_cat'] ) ) {
			$parts      = explode( '/', trim( (string) $state['evwr_cat'], '/' ) );
			$out['cat'] = sanitize_title( end( $parts ) );
		}
		if ( ! empty( $state['evwr_page'] ) ) {
			$out['page'] = max( 1, min( 1000, absint( $state['evwr_page'] ) ) );
		}
		return $out;
	}

	/**
	 * Normalise calendar attributes from blocks and shortcodes.
	 *
	 * @param array $atts Raw.
	 * @return array
	 */
	public static function calendar_atts( $atts ) {
		$atts = wp_parse_args(
			is_array( $atts ) ? $atts : array(),
			array(
				'view'         => Settings::get( 'default_view' ),
				'categories'   => array(),
				'show_filters' => true,
				'show_subscribe' => true,
				'per_page'     => Settings::get( 'list_per_page' ),
				'show_images'  => true,
				'base_url'     => '',
			)
		);
		return array(
			'view'           => in_array( $atts['view'], array( 'month', 'week', 'list' ), true ) ? $atts['view'] : 'month',
			'categories'     => self::term_ids( $atts['categories'] ),
			'show_filters'   => self::to_bool( $atts['show_filters'] ),
			'show_subscribe' => self::to_bool( $atts['show_subscribe'] ),
			'per_page'       => max( 1, min( 100, absint( $atts['per_page'] ) ) ),
			'show_images'    => self::to_bool( $atts['show_images'] ),
			'base_url'       => $atts['base_url'] ? esc_url_raw( $atts['base_url'] ) : '',
		);
	}

	/**
	 * Truthy check for shortcode values like "yes", "false", "0".
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	public static function to_bool( $v ) {
		if ( is_string( $v ) ) {
			return ! in_array( strtolower( $v ), array( '', '0', 'false', 'no', 'off' ), true );
		}
		return (bool) $v;
	}

	/**
	 * Category ids from ids, slugs, comma lists or arrays.
	 *
	 * @param mixed $cats Input.
	 * @return int[]
	 */
	public static function term_ids( $cats ) {
		if ( is_string( $cats ) ) {
			$cats = '' === trim( $cats ) ? array() : explode( ',', $cats );
		}
		$ids = array();
		foreach ( (array) $cats as $c ) {
			$c = trim( (string) $c );
			if ( '' === $c ) {
				continue;
			}
			if ( ctype_digit( $c ) ) {
				$ids[] = (int) $c;
				continue;
			}
			$term = get_term_by( 'slug', sanitize_title( $c ), Post_Types::CATEGORY );
			if ( $term ) {
				$ids[] = (int) $term->term_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Base URL for view links (current page without our state args).
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function base_url( array $atts ) {
		if ( ! empty( $atts['base_url'] ) ) {
			$url = wp_validate_redirect( $atts['base_url'], home_url( '/' ) );
		} else {
			global $wp;
			$path = isset( $wp->request ) ? $wp->request : '';
			$url  = home_url( $path ? user_trailingslashit( $path ) : '/' );
			// Keep foreign query args (for example ?page_id= on sites without pretty links).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only.
			foreach ( $_GET as $k => $v ) {
				$k = sanitize_key( $k );
				if ( ! in_array( $k, self::STATE_KEYS, true ) && is_scalar( $v ) && in_array( $k, array( 'page_id', 'p', 'post_type', 'lang' ), true ) ) {
					$url = add_query_arg( $k, rawurlencode( sanitize_text_field( wp_unslash( $v ) ) ), $url );
				}
			}
		}
		return remove_query_arg( self::STATE_KEYS, $url );
	}

	/**
	 * Full calendar (month or list) with toolbar.
	 *
	 * @param array      $atts  Attributes.
	 * @param array|null $state View state (null = read from the request).
	 * @return string
	 */
	public static function calendar( $atts = array(), $state = null ) {
		$atts  = self::calendar_atts( $atts );
		$state = null === $state ? self::request_state() : self::clean_state( $state );
		Frontend::enqueue_assets();

		$view = $state['view'] ? $state['view'] : $atts['view'];
		if ( $state['day'] && ! $state['view'] ) {
			$view = 'list';
		}
		$cats       = $atts['categories'];
		$cat_term   = null;
		if ( $state['cat'] ) {
			$cat_term = get_term_by( 'slug', $state['cat'], Post_Types::CATEGORY );
			if ( $cat_term ) {
				$cats = array( (int) $cat_term->term_id );
			}
		}
		$base = self::base_url( $atts );
		if ( $state['cat'] && $cat_term ) {
			$base = add_query_arg( 'evwr_cat', $cat_term->slug, $base );
		}

		$month = $state['month'] ? $state['month'] : ( $state['day'] ? substr( $state['day'], 0, 7 ) : substr( eventwright_today_local(), 0, 7 ) );

		$data = array(
			'categories'     => $atts['categories'],
			'show_filters'   => $atts['show_filters'],
			'show_subscribe' => $atts['show_subscribe'],
			'per_page'       => $atts['per_page'],
			'show_images'    => $atts['show_images'],
			'view'           => $atts['view'],
		);

		$html  = '<div class="evw-calendar evw-view-' . esc_attr( $view ) . '" data-evw-calendar data-evw-atts="' . esc_attr( wp_json_encode( $data ) ) . '">';
		$html .= self::toolbar( $view, $month, $base, $atts, $state, $cat_term );
		if ( $cat_term ) {
			$html .= '<p class="evw-filter-note">' . sprintf(
				/* translators: %s: category name */
				esc_html__( 'Showing: %s', 'eventwright' ),
				'<strong>' . esc_html( $cat_term->name ) . '</strong>'
			) . ' <a href="' . esc_url( remove_query_arg( 'evwr_cat', $base ) ) . '">' . esc_html__( 'Show all events', 'eventwright' ) . '</a></p>';
		}
		if ( 'month' === $view ) {
			$html .= self::month_grid( $month, $cats, $base );
		} elseif ( 'week' === $view ) {
			$html .= self::week_grid( self::week_start( $state ), $cats, $base );
		} else {
			$html .= self::list_view( 'past' === $view, $state['day'], $state['page'], $cats, $atts, $base );
		}
		if ( $atts['show_subscribe'] ) {
			$html .= self::subscribe_links( $cats );
		}
		$html .= '</div>';
		return apply_filters( 'eventwright_calendar_html', $html, $atts, $state );
	}

	/**
	 * Toolbar with navigation, view switch and filter.
	 *
	 * @param string        $view     View.
	 * @param string        $month    Y-m.
	 * @param string        $base     Base URL.
	 * @param array         $atts     Attributes.
	 * @param array         $state    State.
	 * @param \WP_Term|null $cat_term Category filter.
	 * @return string
	 */
	private static function toolbar( $view, $month, $base, $atts, $state, $cat_term ) {
		$html = '<div class="evw-toolbar">';
		$html .= '<div class="evw-nav">';
		if ( 'month' === $view ) {
			$ts    = strtotime( $month . '-01 00:00:00 UTC' );
			$prev  = gmdate( 'Y-m', strtotime( '-1 month', $ts ) );
			$next  = gmdate( 'Y-m', strtotime( '+1 month', $ts ) );
			$today = substr( eventwright_today_local(), 0, 7 );
			$html .= '<a class="evw-btn evw-prev" rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_month', $prev, $base ) ) . '"><span aria-hidden="true">&lsaquo;</span><span class="evw-sr">' . esc_html__( 'Previous month', 'eventwright' ) . '</span></a>';
			$html .= '<a class="evw-btn evw-next" rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_month', $next, $base ) ) . '"><span aria-hidden="true">&rsaquo;</span><span class="evw-sr">' . esc_html__( 'Next month', 'eventwright' ) . '</span></a>';
			if ( $month !== $today ) {
				$html .= '<a class="evw-btn evw-today" rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_month', $today, $base ) ) . '">' . esc_html__( 'Today', 'eventwright' ) . '</a>';
			}
			$html .= '<h2 class="evw-title" aria-live="polite">' . esc_html( eventwright_format_local( 'F Y', $month . '-01 00:00:00' ) ) . '</h2>';
		} elseif ( 'week' === $view ) {
			$ws    = self::week_start( $state );
			$prev  = self::add_days( $ws, -7 );
			$next  = self::add_days( $ws, 7 );
			$today = self::week_start( array() );
			$html .= '<a class="evw-btn evw-prev" rel="nofollow" href="' . esc_url( add_query_arg( array( 'evwr_view' => 'week', 'evwr_week' => $prev ), $base ) ) . '"><span aria-hidden="true">&lsaquo;</span><span class="evw-sr">' . esc_html__( 'Previous week', 'eventwright' ) . '</span></a>';
			$html .= '<a class="evw-btn evw-next" rel="nofollow" href="' . esc_url( add_query_arg( array( 'evwr_view' => 'week', 'evwr_week' => $next ), $base ) ) . '"><span aria-hidden="true">&rsaquo;</span><span class="evw-sr">' . esc_html__( 'Next week', 'eventwright' ) . '</span></a>';
			if ( $ws !== $today ) {
				$html .= '<a class="evw-btn evw-today" rel="nofollow" href="' . esc_url( add_query_arg( array( 'evwr_view' => 'week', 'evwr_week' => $today ), $base ) ) . '">' . esc_html__( 'Today', 'eventwright' ) . '</a>';
			}
			$html .= '<h2 class="evw-title" aria-live="polite">' . esc_html( self::week_title( $ws ) ) . '</h2>';
		} else {
			$title = 'past' === $view ? __( 'Past events', 'eventwright' ) : __( 'Upcoming events', 'eventwright' );
			if ( 'past' !== $view && $state['day'] ) {
				/* translators: %s: date */
				$title = sprintf( __( 'Events from %s', 'eventwright' ), eventwright_format_local( eventwright_date_format(), $state['day'] . ' 00:00:00' ) );
			}
			$html .= '<h2 class="evw-title" aria-live="polite">' . esc_html( $title ) . '</h2>';
		}
		$html .= '</div>';

		$html .= '<div class="evw-controls">';
		if ( $atts['show_filters'] ) {
			$terms = get_terms(
				array(
					'taxonomy'   => Post_Types::CATEGORY,
					'hide_empty' => true,
				)
			);
			if ( $terms && ! is_wp_error( $terms ) && count( $terms ) > 1 ) {
				$form_base = remove_query_arg( 'evwr_cat', $base );
				$html     .= '<form class="evw-filter" method="get" action="' . esc_url( $form_base ) . '">';
				$parsed    = wp_parse_url( $form_base );
				if ( ! empty( $parsed['query'] ) ) {
					wp_parse_str( $parsed['query'], $q );
					foreach ( $q as $k => $v ) {
						if ( is_scalar( $v ) ) {
							$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
						}
					}
				}
				if ( 'week' === $view ) {
					$html .= '<input type="hidden" name="evwr_view" value="week"><input type="hidden" name="evwr_week" value="' . esc_attr( self::week_start( $state ) ) . '">';
				} elseif ( 'month' !== $view ) {
					$html .= '<input type="hidden" name="evwr_view" value="' . esc_attr( $view ) . '">';
				} else {
					$html .= '<input type="hidden" name="evwr_month" value="' . esc_attr( $month ) . '">';
				}
				$select_id = 'evw-cat-' . wp_unique_id();
				$html     .= '<label class="evw-sr" for="' . esc_attr( $select_id ) . '">' . esc_html__( 'Category', 'eventwright' ) . '</label>';
				$html     .= '<select name="evwr_cat" id="' . esc_attr( $select_id ) . '" class="evw-select" data-evw-autosubmit>';
				$html     .= '<option value="">' . esc_html__( 'All categories', 'eventwright' ) . '</option>';
				foreach ( $terms as $term ) {
					$html .= '<option value="' . esc_attr( $term->slug ) . '"' . selected( $cat_term && $cat_term->term_id === $term->term_id, true, false ) . '>' . esc_html( $term->name ) . '</option>';
				}
				$html .= '</select>';
				$html .= '<button type="submit" class="evw-btn evw-filter-go">' . esc_html__( 'Filter', 'eventwright' ) . '</button>';
				$html .= '</form>';
			}
		}
		$html .= '<nav class="evw-views" aria-label="' . esc_attr__( 'Calendar view', 'eventwright' ) . '">';
		$month_args = 'week' === $view ? array( 'evwr_view' => 'month', 'evwr_month' => substr( self::week_start( $state ), 0, 7 ) ) : array( 'evwr_view' => 'month' );
		$html .= '<a class="evw-btn" rel="nofollow" href="' . esc_url( add_query_arg( $month_args, $base ) ) . '"' . ( 'month' === $view ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Month', 'eventwright' ) . '</a>';
		$html .= '<a class="evw-btn evw-view-week-link" rel="nofollow" href="' . esc_url( add_query_arg( array( 'evwr_view' => 'week', 'evwr_week' => 'month' === $view ? self::week_start( array( 'month' => $month ) ) : self::week_start( $state ) ), $base ) ) . '"' . ( 'week' === $view ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Week', 'eventwright' ) . '</a>';
		$html .= '<a class="evw-btn" rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_view', 'list', $base ) ) . '"' . ( 'list' === $view ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'List', 'eventwright' ) . '</a>';
		$html .= '</nav>';
		$html .= '</div></div>';
		return $html;
	}

	/**
	 * Add days to a Y-m-d date.
	 *
	 * @param string $date Date.
	 * @param int    $days Days (may be negative).
	 * @return string
	 */
	private static function add_days( $date, $days ) {
		return gmdate( 'Y-m-d', strtotime( $date . ' 00:00:00 UTC' ) + $days * DAY_IN_SECONDS );
	}

	/**
	 * First day (Y-m-d) of the week shown, honouring the site's "week starts on" setting.
	 *
	 * @param array $state View state (uses week, day or month; empty = this week).
	 * @return string
	 */
	public static function week_start( array $state ) {
		if ( ! empty( $state['week'] ) ) {
			$anchor = $state['week'];
		} elseif ( ! empty( $state['day'] ) ) {
			$anchor = $state['day'];
		} elseif ( ! empty( $state['month'] ) && substr( eventwright_today_local(), 0, 7 ) !== $state['month'] ) {
			$anchor = $state['month'] . '-01';
		} else {
			$anchor = substr( eventwright_today_local(), 0, 10 );
		}
		$week_start = (int) get_option( 'start_of_week', 1 );
		$dow        = (int) gmdate( 'w', strtotime( $anchor . ' 00:00:00 UTC' ) );
		return self::add_days( $anchor, -( ( $dow - $week_start + 7 ) % 7 ) );
	}

	/**
	 * Title of a week, like "Nov 22 - 28, 2026".
	 *
	 * @param string $start First day.
	 * @return string
	 */
	private static function week_title( $start ) {
		$end = self::add_days( $start, 6 );
		$a   = $start . ' 00:00:00';
		$b   = $end . ' 00:00:00';
		if ( substr( $start, 0, 4 ) !== substr( $end, 0, 4 ) ) {
			return eventwright_format_local( 'M j, Y', $a ) . ' – ' . eventwright_format_local( 'M j, Y', $b );
		}
		if ( substr( $start, 0, 7 ) !== substr( $end, 0, 7 ) ) {
			return eventwright_format_local( 'M j', $a ) . ' – ' . eventwright_format_local( 'M j, Y', $b );
		}
		return eventwright_format_local( 'M j', $a ) . ' – ' . eventwright_format_local( 'j, Y', $b );
	}

	/**
	 * Week view: seven day columns on wide screens, a plain day-by-day list on phones.
	 *
	 * @param string $start First day of the week (Y-m-d).
	 * @param int[]  $cats  Category ids.
	 * @param string $base  Base URL.
	 * @return string
	 */
	public static function week_grid( $start, array $cats, $base ) {
		$end   = self::add_days( $start, 6 );
		$today = eventwright_today_local();
		$rows  = Occurrences::query(
			array(
				'from'        => $start . ' 00:00:00',
				'to'          => $end . ' 23:59:59',
				'categories'  => $cats,
				'hide_hidden' => true,
			)
		);
		self::prime( $rows );
		$by_day = array();
		foreach ( $rows as $row ) {
			$d    = max( substr( $row['start_local'], 0, 10 ), $start );
			$last = min( self::effective_end_date( $row ), $end );
			$n    = 0;
			while ( $d <= $last && $n++ < 8 ) {
				$by_day[ $d ][] = $row;
				$d              = self::add_days( $d, 1 );
			}
		}
		$html = '<div class="evw-week">';
		for ( $i = 0; $i < 7; $i++ ) {
			$date    = self::add_days( $start, $i );
			$classes = array( 'evw-week-day' );
			if ( $date === $today ) {
				$classes[] = 'evw-is-today';
			}
			if ( $date < $today ) {
				$classes[] = 'evw-is-past';
			}
			$classes[] = empty( $by_day[ $date ] ) ? 'evw-week-empty' : 'evw-has-events';
			$html     .= '<section class="' . esc_attr( implode( ' ', $classes ) ) . '">';
			$html     .= '<h3 class="evw-week-day-title"><time datetime="' . esc_attr( $date ) . '"><span class="evw-week-dow">' . esc_html( eventwright_format_local( 'D', $date . ' 00:00:00' ) ) . '</span> <span class="evw-week-date">' . esc_html( eventwright_format_local( self::short_date_format(), $date . ' 00:00:00' ) ) . '</span></time></h3>';
			if ( ! empty( $by_day[ $date ] ) ) {
				$html .= '<ul class="evw-agenda-list">';
				foreach ( $by_day[ $date ] as $row ) {
					$html .= self::agenda_item( $row );
				}
				$html .= '</ul>';
			}
			$html .= '</section>';
		}
		$html .= '</div>';
		if ( ! $by_day ) {
			$html .= '<p class="evw-empty">' . esc_html__( 'No events this week.', 'eventwright' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Month grid plus a phone-friendly agenda of the same month.
	 *
	 * @param string $month Y-m.
	 * @param int[]  $cats  Category ids.
	 * @param string $base  Base URL.
	 * @return string
	 */
	public static function month_grid( $month, array $cats, $base ) {
		$first      = $month . '-01';
		$first_ts   = strtotime( $first . ' 00:00:00 UTC' );
		$days_in    = (int) gmdate( 't', $first_ts );
		$week_start = (int) get_option( 'start_of_week', 1 );
		$first_dow  = (int) gmdate( 'w', $first_ts );
		$lead       = ( $first_dow - $week_start + 7 ) % 7;
		$grid_start = gmdate( 'Y-m-d', $first_ts - $lead * DAY_IN_SECONDS );
		$cells      = (int) ( ceil( ( $lead + $days_in ) / 7 ) * 7 );
		$grid_end   = gmdate( 'Y-m-d', strtotime( $grid_start . ' 00:00:00 UTC' ) + ( $cells - 1 ) * DAY_IN_SECONDS );
		$today      = eventwright_today_local();

		$rows = Occurrences::query(
			array(
				'from'        => $grid_start . ' 00:00:00',
				'to'          => $grid_end . ' 23:59:59',
				'categories'  => $cats,
				'hide_hidden' => true,
			)
		);
		self::prime( $rows );

		$by_day = array();
		foreach ( $rows as $row ) {
			$s_date = substr( $row['start_local'], 0, 10 );
			$e_date = self::effective_end_date( $row );
			$d      = max( $s_date, $grid_start );
			$last   = min( $e_date, $grid_end );
			$guard  = 0;
			while ( $d <= $last && $guard++ < 62 ) {
				$by_day[ $d ][] = $row;
				$d              = gmdate( 'Y-m-d', strtotime( $d . ' 00:00:00 UTC' ) + DAY_IN_SECONDS );
			}
		}

		global $wp_locale;
		$html  = '<table class="evw-month">';
		$html .= '<caption class="evw-sr">' . esc_html( eventwright_format_local( 'F Y', $first . ' 00:00:00' ) ) . '</caption>';
		$html .= '<thead><tr>';
		for ( $i = 0; $i < 7; $i++ ) {
			$dow   = ( $week_start + $i ) % 7;
			$name  = $wp_locale->get_weekday( $dow );
			$html .= '<th scope="col"><abbr title="' . esc_attr( $name ) . '">' . esc_html( $wp_locale->get_weekday_abbrev( $name ) ) . '</abbr></th>';
		}
		$html .= '</tr></thead><tbody>';

		$per_cell = (int) apply_filters( 'eventwright_month_events_per_day', 3 );
		for ( $i = 0; $i < $cells; $i++ ) {
			$date = gmdate( 'Y-m-d', strtotime( $grid_start . ' 00:00:00 UTC' ) + $i * DAY_IN_SECONDS );
			if ( 0 === $i % 7 ) {
				$html .= '<tr>';
			}
			$classes = array( 'evw-day' );
			if ( substr( $date, 0, 7 ) !== $month ) {
				$classes[] = 'evw-other-month';
			}
			if ( $date === $today ) {
				$classes[] = 'evw-is-today';
			}
			if ( $date < $today ) {
				$classes[] = 'evw-is-past';
			}
			$events = isset( $by_day[ $date ] ) ? $by_day[ $date ] : array();
			if ( $events ) {
				$classes[] = 'evw-has-events';
			}
			$html .= '<td class="' . esc_attr( implode( ' ', $classes ) ) . '">';
			$html .= '<div class="evw-day-num"><time datetime="' . esc_attr( $date ) . '"' . ( $date === $today ? ' aria-current="date"' : '' ) . '>' . esc_html( (string) (int) substr( $date, 8, 2 ) ) . '</time></div>';
			if ( $events ) {
				$html .= '<ul class="evw-day-events">';
				foreach ( array_slice( $events, 0, $per_cell ) as $row ) {
					$html .= self::month_event_item( $row, $date );
				}
				$html .= '</ul>';
				$more = count( $events ) - $per_cell;
				if ( $more > 0 ) {
					$html .= '<a class="evw-more" rel="nofollow" href="' . esc_url( add_query_arg( array( 'evwr_view' => 'list', 'evwr_day' => $date ), $base ) ) . '">' . esc_html(
						/* translators: %d: number of more events */
						sprintf( _n( '+%d more', '+%d more', $more, 'eventwright' ), $more )
					) . '</a>';
				}
			}
			$html .= '</td>';
			if ( 6 === $i % 7 ) {
				$html .= '</tr>';
			}
		}
		$html .= '</tbody></table>';

		// Agenda for small screens (and screen readers that prefer lists).
		$html .= '<div class="evw-agenda">';
		$any   = false;
		for ( $d = 1; $d <= $days_in; $d++ ) {
			$date = sprintf( '%s-%02d', $month, $d );
			if ( empty( $by_day[ $date ] ) ) {
				continue;
			}
			$any   = true;
			$html .= '<h3 class="evw-agenda-day' . ( $date === $today ? ' evw-is-today' : '' ) . '">' . esc_html( eventwright_format_local( 'l, ' . self::short_date_format(), $date . ' 00:00:00' ) ) . '</h3><ul class="evw-agenda-list">';
			foreach ( $by_day[ $date ] as $row ) {
				$html .= self::agenda_item( $row );
			}
			$html .= '</ul>';
		}
		$html .= '</div>';

		if ( ! $any ) {
			$html .= self::empty_month_note( $month, $cats, $base );
		}
		return $html;
	}

	/**
	 * End date for placing an occurrence on the grid (an event ending at midnight does not spill into the next day).
	 *
	 * @param array $row Occurrence row.
	 * @return string Y-m-d
	 */
	private static function effective_end_date( $row ) {
		$e_date = substr( $row['end_local'], 0, 10 );
		if ( '00:00:00' === substr( $row['end_local'], 11 ) && $row['end_local'] > $row['start_local'] ) {
			$e_date = gmdate( 'Y-m-d', strtotime( $e_date . ' 00:00:00 UTC' ) - DAY_IN_SECONDS );
		}
		return max( $e_date, substr( $row['start_local'], 0, 10 ) );
	}

	/**
	 * Short date format without year.
	 *
	 * @return string
	 */
	private static function short_date_format() {
		return apply_filters( 'eventwright_short_date_format', 'F j' );
	}

	/**
	 * One event inside a month cell.
	 *
	 * @param array  $row  Occurrence.
	 * @param string $date Cell date.
	 * @return string
	 */
	private static function month_event_item( $row, $date ) {
		$id      = (int) $row['event_id'];
		$status  = get_post_meta( $id, '_evwr_status', true );
		$classes = array( 'evw-ev' );
		$time    = '';
		if ( $row['all_day'] ) {
			$classes[] = 'evw-all-day';
		} elseif ( substr( $row['start_local'], 0, 10 ) === $date ) {
			$time = eventwright_format_local( eventwright_time_format(), $row['start_local'] );
		} else {
			$classes[] = 'evw-continues';
		}
		if ( $status && 'scheduled' !== $status ) {
			$classes[] = 'evw-status-' . $status;
		}
		$label = get_the_title( $id );
		$html  = '<li class="' . esc_attr( implode( ' ', $classes ) ) . '"><a href="' . esc_url( eventwright_occurrence_url( $id, $row['start_local'] ) ) . '">';
		if ( $time ) {
			$html .= '<span class="evw-ev-time">' . esc_html( $time ) . '</span> ';
		}
		$html .= '<span class="evw-ev-title">' . esc_html( $label ) . '</span>';
		if ( $status && 'scheduled' !== $status ) {
			$html .= ' <span class="evw-badge">' . esc_html( eventwright_status_label( $status ) ) . '</span>';
		}
		$html .= '</a></li>';
		return $html;
	}

	/**
	 * One row of the small-screen agenda.
	 *
	 * @param array $row Occurrence.
	 * @return string
	 */
	private static function agenda_item( $row ) {
		$id     = (int) $row['event_id'];
		$status = get_post_meta( $id, '_evwr_status', true );
		$venue  = eventwright_get_venue( (int) get_post_meta( $id, '_evwr_venue_id', true ) );
		$when   = $row['all_day'] ? __( 'All day', 'eventwright' ) : eventwright_format_local( eventwright_time_format(), $row['start_local'] );
		$html   = '<li class="evw-agenda-item"><span class="evw-agenda-time">' . esc_html( $when ) . '</span> ';
		$html  .= '<a class="evw-agenda-title" href="' . esc_url( eventwright_occurrence_url( $id, $row['start_local'] ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a>';
		if ( $status && 'scheduled' !== $status ) {
			$html .= ' <span class="evw-badge">' . esc_html( eventwright_status_label( $status ) ) . '</span>';
		}
		if ( $venue ) {
			$html .= '<span class="evw-agenda-venue">' . esc_html( $venue['name'] ) . '</span>';
		}
		$html .= '</li>';
		return $html;
	}

	/**
	 * "No events this month" with a link to the next month that has events.
	 *
	 * @param string $month Y-m.
	 * @param int[]  $cats  Categories.
	 * @param string $base  Base URL.
	 * @return string
	 */
	private static function empty_month_note( $month, $cats, $base ) {
		$month_end = gmdate( 'Y-m-t', strtotime( $month . '-01 00:00:00 UTC' ) ) . ' 23:59:59';
		$next      = Occurrences::query(
			array(
				'from'        => $month_end,
				'categories'  => $cats,
				'hide_hidden' => true,
				'limit'       => 1,
			)
		);
		$html = '<p class="evw-empty">' . esc_html(
			/* translators: %s: month and year */
			sprintf( __( 'No events in %s.', 'eventwright' ), eventwright_format_local( 'F Y', $month . '-01 00:00:00' ) )
		);
		if ( $next ) {
			$next_month = substr( $next[0]['start_local'], 0, 7 );
			$html      .= ' <a rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_month', $next_month, $base ) ) . '">' . esc_html(
				/* translators: %s: month and year */
				sprintf( __( 'Next events: %s', 'eventwright' ), eventwright_format_local( 'F Y', $next_month . '-01 00:00:00' ) )
			) . ' &rarr;</a>';
		}
		$html .= '</p>';
		return $html;
	}

	/**
	 * List view (upcoming or past) with paging.
	 *
	 * @param bool   $past Past events.
	 * @param string $day  Start day for upcoming ('' = now).
	 * @param int    $page Page.
	 * @param int[]  $cats Categories.
	 * @param array  $atts Attributes.
	 * @param string $base Base URL.
	 * @return string
	 */
	public static function list_view( $past, $day, $page, array $cats, array $atts, $base ) {
		$per  = $atts['per_page'];
		$args = array(
			'categories'  => $cats,
			'hide_hidden' => true,
			'limit'       => $per,
			'offset'      => ( $page - 1 ) * $per,
		);
		if ( $past ) {
			$args['past']  = true;
			$args['order'] = 'DESC';
		} elseif ( $day ) {
			$args['from'] = $day . ' 00:00:00';
		} else {
			$args['upcoming'] = true;
		}
		$rows  = Occurrences::query( $args );
		$total = Occurrences::query( array_merge( $args, array( 'count' => true, 'limit' => 0, 'offset' => 0 ) ) );
		self::prime( $rows );

		$html = '<div class="evw-list">';
		if ( ! $rows ) {
			$html .= '<p class="evw-empty">' . esc_html( $past ? __( 'No past events.', 'eventwright' ) : __( 'No upcoming events.', 'eventwright' ) ) . '</p>';
		}
		$current_month = '';
		foreach ( $rows as $row ) {
			$m = substr( $row['start_local'], 0, 7 );
			if ( $m !== $current_month ) {
				$current_month = $m;
				$html         .= '<h3 class="evw-list-month">' . esc_html( eventwright_format_local( 'F Y', $m . '-01 00:00:00' ) ) . '</h3>';
			}
			$html .= self::list_item( $row, $atts['show_images'] );
		}
		$html .= '</div>';

		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 || ! $past ) {
			$html .= '<nav class="evw-pager" aria-label="' . esc_attr__( 'More events', 'eventwright' ) . '">';
			$view  = $past ? 'past' : 'list';
			$keep  = array( 'evwr_view' => $view );
			if ( $day && ! $past ) {
				$keep['evwr_day'] = $day;
			}
			if ( $page > 1 ) {
				$html .= '<a class="evw-btn evw-pager-prev" rel="nofollow" href="' . esc_url( add_query_arg( array_merge( $keep, array( 'evwr_page' => $page - 1 ) ), $base ) ) . '">' . esc_html( $past ? __( 'Newer events', 'eventwright' ) : __( 'Earlier', 'eventwright' ) ) . '</a>';
			} elseif ( ! $past ) {
				$html .= '<a class="evw-btn evw-pager-past" rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_view', 'past', $base ) ) . '">' . esc_html__( 'Past events', 'eventwright' ) . '</a>';
			} else {
				$html .= '<a class="evw-btn" rel="nofollow" href="' . esc_url( add_query_arg( 'evwr_view', 'list', $base ) ) . '">' . esc_html__( 'Upcoming events', 'eventwright' ) . '</a>';
			}
			if ( $page < $pages ) {
				$html .= '<a class="evw-btn evw-pager-next" rel="nofollow" href="' . esc_url( add_query_arg( array_merge( $keep, array( 'evwr_page' => $page + 1 ) ), $base ) ) . '">' . esc_html( $past ? __( 'Older events', 'eventwright' ) : __( 'More events', 'eventwright' ) ) . '</a>';
			}
			$html .= '</nav>';
		}
		return $html;
	}

	/**
	 * One list item.
	 *
	 * @param array $row         Occurrence.
	 * @param bool  $show_images Show the featured image.
	 * @return string
	 */
	public static function list_item( $row, $show_images = true ) {
		$id     = (int) $row['event_id'];
		$post   = get_post( $id );
		$url    = eventwright_occurrence_url( $id, $row['start_local'] );
		$status = get_post_meta( $id, '_evwr_status', true );
		$venue  = eventwright_get_venue( (int) get_post_meta( $id, '_evwr_venue_id', true ) );
		$cost   = eventwright_format_cost( get_post_meta( $id, '_evwr_cost', true ) );
		$when   = eventwright_format_when( $row['start_local'], $row['end_local'], (bool) $row['all_day'], eventwright_event_timezone( $id ) );

		$html  = '<article class="evw-list-item' . ( $status && 'scheduled' !== $status ? ' evw-status-' . esc_attr( $status ) : '' ) . '">';
		$html .= '<div class="evw-date-badge" aria-hidden="true"><span class="evw-badge-month">' . esc_html( eventwright_format_local( 'M', $row['start_local'] ) ) . '</span><span class="evw-badge-day">' . esc_html( eventwright_format_local( 'j', $row['start_local'] ) ) . '</span></div>';
		$html .= '<div class="evw-list-body">';
		$html .= '<h4 class="evw-list-title"><a href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $id ) ) . '</a>';
		if ( $status && 'scheduled' !== $status ) {
			$html .= ' <span class="evw-badge">' . esc_html( eventwright_status_label( $status ) ) . '</span>';
		}
		$html .= '</h4>';
		$meta  = array( '<time datetime="' . esc_attr( eventwright_iso8601( $row['start_local'], eventwright_event_timezone( $id ), (bool) $row['all_day'] ) ) . '">' . esc_html( $when ) . '</time>' );
		if ( $venue ) {
			$meta[] = '<span class="evw-list-venue">' . esc_html( $venue['name'] ) . '</span>';
		}
		if ( $cost ) {
			$meta[] = '<span class="evw-list-cost">' . esc_html( $cost ) . '</span>';
		}
		$html   .= '<p class="evw-list-meta">' . implode( ' <span aria-hidden="true">&middot;</span> ', $meta ) . '</p>';
		$excerpt = self::excerpt( $post );
		if ( $excerpt ) {
			$html .= '<p class="evw-list-excerpt">' . esc_html( $excerpt ) . '</p>';
		}
		$html .= '</div>';
		if ( $show_images && has_post_thumbnail( $id ) ) {
			$html .= '<a class="evw-list-image" href="' . esc_url( $url ) . '" tabindex="-1" aria-hidden="true">' . get_the_post_thumbnail(
				$id,
				'medium',
				array(
					'loading' => 'lazy',
					'alt'     => '',
				)
			) . '</a>';
		}
		$html .= '</article>';
		return $html;
	}

	/**
	 * Short plain-text excerpt without running the_content filters.
	 *
	 * @param \WP_Post|null $post Post.
	 * @param int           $words Words.
	 * @return string
	 */
	public static function excerpt( $post, $words = 28 ) {
		if ( ! $post ) {
			return '';
		}
		if ( post_password_required( $post ) ) {
			return '';
		}
		$text = $post->post_excerpt ? $post->post_excerpt : $post->post_content;
		$text = excerpt_remove_blocks( $text );
		$text = strip_shortcodes( $text );
		$text = preg_replace( '#<(/p|/div|/h[1-6]|/li|br\s*/?)>#i', '$0 ', $text );
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
		if ( '' === $text ) {
			return '';
		}
		return html_entity_decode( wp_trim_words( $text, $words, '&hellip;' ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Compact list of upcoming events (for sidebars, home pages).
	 *
	 * @param array $atts {limit, categories, show_images, show_venue, show_all_link}.
	 * @return string
	 */
	public static function upcoming_list( $atts = array() ) {
		Frontend::enqueue_assets();
		$atts = wp_parse_args(
			is_array( $atts ) ? $atts : array(),
			array(
				'limit'         => 5,
				'categories'    => array(),
				'show_images'   => false,
				'show_venue'    => true,
				'show_all_link' => true,
				'layout'        => 'list',
			)
		);
		$rows = Occurrences::query(
			array(
				'upcoming'    => true,
				'categories'  => self::term_ids( $atts['categories'] ),
				'hide_hidden' => true,
				'limit'       => max( 1, min( 50, absint( $atts['limit'] ) ) ),
			)
		);
		self::prime( $rows );
		$layout = 'grid' === $atts['layout'] ? 'grid' : 'list';
		$html   = '<div class="evw-upcoming evw-upcoming-' . esc_attr( $layout ) . '">';
		if ( ! $rows ) {
			$html .= '<p class="evw-empty">' . esc_html__( 'No upcoming events.', 'eventwright' ) . '</p>';
		} else {
			$html .= '<ul class="evw-upcoming-list">';
			foreach ( $rows as $row ) {
				$id    = (int) $row['event_id'];
				$url   = eventwright_occurrence_url( $id, $row['start_local'] );
				$html .= '<li class="evw-upcoming-item">';
				if ( self::to_bool( $atts['show_images'] ) && has_post_thumbnail( $id ) ) {
					$html .= '<a class="evw-upcoming-image" href="' . esc_url( $url ) . '" tabindex="-1" aria-hidden="true">' . get_the_post_thumbnail(
						$id,
						'medium',
						array(
							'loading' => 'lazy',
							'alt'     => '',
						)
					) . '</a>';
				}
				$html .= '<div class="evw-date-badge" aria-hidden="true"><span class="evw-badge-month">' . esc_html( eventwright_format_local( 'M', $row['start_local'] ) ) . '</span><span class="evw-badge-day">' . esc_html( eventwright_format_local( 'j', $row['start_local'] ) ) . '</span></div>';
				$html .= '<div class="evw-upcoming-body"><a class="evw-upcoming-title" href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $id ) ) . '</a>';
				$html .= '<span class="evw-upcoming-when">' . esc_html( eventwright_format_when( $row['start_local'], $row['end_local'], (bool) $row['all_day'], eventwright_event_timezone( $id ) ) ) . '</span>';
				if ( self::to_bool( $atts['show_venue'] ) ) {
					$venue = eventwright_get_venue( (int) get_post_meta( $id, '_evwr_venue_id', true ) );
					if ( $venue ) {
						$html .= '<span class="evw-upcoming-venue">' . esc_html( $venue['name'] ) . '</span>';
					}
				}
				$html .= '</div></li>';
			}
			$html .= '</ul>';
		}
		if ( self::to_bool( $atts['show_all_link'] ) && (int) Settings::get( 'events_page_id' ) ) {
			$html .= '<p class="evw-upcoming-all"><a href="' . esc_url( eventwright_events_page_url() ) . '">' . esc_html__( 'View all events', 'eventwright' ) . ' &rarr;</a></p>';
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * Subscribe / export links under the calendar.
	 *
	 * @param int[] $cats Categories.
	 * @return string
	 */
	private static function subscribe_links( array $cats ) {
		$feed = ICal::feed_url( $cats );
		$html = '<div class="evw-subscribe"><span class="evw-subscribe-label">' . esc_html__( 'Subscribe:', 'eventwright' ) . '</span> ';
		$html .= '<a href="' . esc_url( ICal::google_subscribe_url( $feed ) ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Google Calendar', 'eventwright' ) . '</a>';
		$html .= ' <span aria-hidden="true">&middot;</span> <a href="' . esc_url( ICal::webcal_url( $feed ), array( 'webcal', 'http', 'https' ) ) . '" rel="nofollow">' . esc_html__( 'Apple / Outlook', 'eventwright' ) . '</a>';
		$html .= ' <span aria-hidden="true">&middot;</span> <a href="' . esc_url( $feed ) . '" rel="nofollow" download>' . esc_html__( 'Download .ics', 'eventwright' ) . '</a>';
		$html .= '</div>';
		return $html;
	}

	/**
	 * Load posts and meta in bulk.
	 *
	 * @param array $rows Occurrence rows.
	 */
	public static function prime( array $rows ) {
		$ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $rows, 'event_id' ) ) ) );
		if ( ! $ids ) {
			return;
		}
		_prime_post_caches( $ids, false, true );
		$venues = array();
		foreach ( $ids as $id ) {
			$v = (int) get_post_meta( $id, '_evwr_venue_id', true );
			if ( $v ) {
				$venues[] = $v;
			}
		}
		if ( $venues ) {
			_prime_post_caches( array_unique( $venues ), false, true );
		}
	}
}
