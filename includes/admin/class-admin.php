<?php
/**
 * Admin lists, notices and links.
 *
 * @package Eventwright
 */

namespace Eventwright\Admin;

use Eventwright\Post_Types;
use Eventwright\Occurrences;
use Eventwright\Recurrence;
use Eventwright\RSVP;
use Eventwright\Compat_TEC;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
class Admin {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_filter( 'manage_' . Post_Types::EVENT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . Post_Types::EVENT . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'manage_edit-' . Post_Types::EVENT . '_sortable_columns', array( __CLASS__, 'sortable' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'admin_order' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'when_filter' ) );
		add_filter( 'manage_' . Post_Types::VENUE . '_posts_columns', array( __CLASS__, 'venue_columns' ) );
		add_action( 'manage_' . Post_Types::VENUE . '_posts_custom_column', array( __CLASS__, 'venue_column' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( EVWR_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'tec_active_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu_order' ), 99 );
	}

	/**
	 * Admin CSS on our screens.
	 *
	 * @param string $hook Hook.
	 */
	public static function assets( $hook ) {
		$screen = get_current_screen();
		if ( $screen && ( in_array( $screen->post_type, array( Post_Types::EVENT, Post_Types::VENUE, Post_Types::ORGANIZER, Post_Types::ATTENDEE ), true ) || false !== strpos( $hook, 'eventwright' ) ) ) {
			wp_enqueue_style( 'eventwright-admin', EVWR_URL . 'assets/css/admin.css', array(), EVWR_VERSION );
		}
	}

	/**
	 * Event list columns.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function columns( $cols ) {
		$out = array();
		foreach ( $cols as $key => $label ) {
			if ( 'date' === $key ) {
				continue;
			}
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['evwr_when']  = __( 'When', 'eventwright' );
				$out['evwr_venue'] = __( 'Venue', 'eventwright' );
				$out['evwr_rsvp']  = __( 'RSVPs', 'eventwright' );
			}
		}
		$out['date'] = __( 'Published', 'eventwright' );
		return $out;
	}

	/**
	 * Column content.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Post.
	 */
	public static function column( $col, $post_id ) {
		switch ( $col ) {
			case 'evwr_when':
				$occ = Occurrences::pick( $post_id );
				if ( ! $occ ) {
					echo '<span class="evw-muted">' . esc_html__( 'No date set', 'eventwright' ) . '</span>';
					break;
				}
				echo esc_html( eventwright_format_when( $occ['start_local'], $occ['end_local'], (bool) $occ['all_day'], eventwright_event_timezone( $post_id ) ) );
				if ( Recurrence::is_recurring( $post_id ) ) {
					$rule = Recurrence::get_rule( $post_id );
					$text = Recurrence::describe( $rule, get_post_meta( $post_id, '_evwr_start', true ) );
					echo '<br><span class="evw-muted">&#8635; ' . esc_html( $text ) . '</span>';
				}
				$status = get_post_meta( $post_id, '_evwr_status', true );
				if ( $status && 'scheduled' !== $status ) {
					echo '<br><strong>' . esc_html( eventwright_status_label( $status ) ) . '</strong>';
				}
				break;
			case 'evwr_venue':
				$venue = eventwright_get_venue( (int) get_post_meta( $post_id, '_evwr_venue_id', true ) );
				echo $venue ? esc_html( $venue['name'] ) : '&mdash;';
				break;
			case 'evwr_rsvp':
				if ( ! RSVP::enabled( $post_id ) ) {
					echo '&mdash;';
					break;
				}
				$going = RSVP::going_count( $post_id, RSVP::occurrence_key( $post_id, Occurrences::pick( $post_id ) ) );
				$cap   = (int) get_post_meta( $post_id, '_evwr_rsvp_capacity', true );
				$url   = admin_url( 'edit.php?post_type=' . Post_Types::ATTENDEE . '&evwr_event=' . $post_id );
				echo '<a href="' . esc_url( $url ) . '">' . esc_html( $cap ? $going . ' / ' . $cap : (string) $going ) . '</a>';
				$waiting = RSVP::count_status( $post_id, RSVP::occurrence_key( $post_id, Occurrences::pick( $post_id ) ), 'waitlist' );
				if ( $waiting ) {
					/* translators: %d: people on the waitlist */
					echo '<br><span class="evw-muted">' . esc_html( sprintf( __( '+%d waiting', 'eventwright' ), $waiting ) ) . '</span>';
				}
				break;
		}
	}

	/**
	 * Sortable columns.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function sortable( $cols ) {
		$cols['evwr_when'] = 'evwr_start';
		return $cols;
	}

	/**
	 * Sort and filter the admin event list.
	 *
	 * @param \WP_Query $q Query.
	 */
	public static function admin_order( $q ) {
		if ( ! is_admin() || ! $q->is_main_query() || Post_Types::EVENT !== $q->get( 'post_type' ) ) {
			return;
		}
		if ( 'evwr_start' === $q->get( 'orderby' ) ) {
			$q->set( 'meta_key', '_evwr_start' );
			$q->set( 'orderby', 'meta_value' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- List filter.
		$when = isset( $_GET['evwr_when'] ) ? sanitize_key( wp_unslash( $_GET['evwr_when'] ) ) : '';
		if ( in_array( $when, array( 'upcoming', 'past' ), true ) ) {
			global $wpdb;
			$table = Occurrences::table();
			$now   = eventwright_now_utc();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.
			$upcoming = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT event_id FROM %i WHERE end_utc >= %s', $table, $now ) );
			$upcoming = array_map( 'intval', $upcoming );
			if ( 'upcoming' === $when ) {
				$q->set( 'post__in', $upcoming ? $upcoming : array( 0 ) );
				if ( ! $q->get( 'orderby' ) ) {
					$q->set( 'meta_key', '_evwr_start' );
					$q->set( 'orderby', 'meta_value' );
					$q->set( 'order', 'ASC' );
				}
			} else {
				$q->set( 'post__not_in', $upcoming );
			}
		}
	}

	/**
	 * Upcoming / past filter above the event list.
	 *
	 * @param string $post_type Post type.
	 */
	public static function when_filter( $post_type ) {
		if ( Post_Types::EVENT !== $post_type ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- List filter.
		$when = isset( $_GET['evwr_when'] ) ? sanitize_key( wp_unslash( $_GET['evwr_when'] ) ) : '';
		echo '<label class="screen-reader-text" for="evw-when">' . esc_html__( 'Filter by date', 'eventwright' ) . '</label>';
		echo '<select name="evwr_when" id="evw-when">';
		echo '<option value="">' . esc_html__( 'All dates', 'eventwright' ) . '</option>';
		echo '<option value="upcoming"' . selected( $when, 'upcoming', false ) . '>' . esc_html__( 'Upcoming', 'eventwright' ) . '</option>';
		echo '<option value="past"' . selected( $when, 'past', false ) . '>' . esc_html__( 'Past', 'eventwright' ) . '</option>';
		echo '</select>';
	}

	/**
	 * Venue list columns.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function venue_columns( $cols ) {
		$date = isset( $cols['date'] ) ? $cols['date'] : null;
		unset( $cols['date'] );
		$cols['evwr_address'] = __( 'Address', 'eventwright' );
		if ( $date ) {
			$cols['date'] = $date;
		}
		return $cols;
	}

	/**
	 * Venue column content.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Post.
	 */
	public static function venue_column( $col, $post_id ) {
		if ( 'evwr_address' === $col ) {
			$v = eventwright_get_venue( $post_id );
			echo $v && $v['full_address'] ? esc_html( $v['full_address'] ) : '&mdash;';
		}
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'edit.php?post_type=' . Post_Types::EVENT . '&page=eventwright-settings' ) ) . '">' . esc_html__( 'Settings', 'eventwright' ) . '</a>' );
		return $links;
	}

	/**
	 * Mark the events page in the Pages list.
	 *
	 * @param array    $states States.
	 * @param \WP_Post $post   Post.
	 * @return array
	 */
	public static function post_states( $states, $post ) {
		if ( (int) \Eventwright\Settings::get( 'events_page_id' ) === (int) $post->ID ) {
			$states['eventwright'] = __( 'Events Page', 'eventwright' );
		}
		return $states;
	}

	/**
	 * Notice while TEC is still active.
	 */
	public static function tec_active_notice() {
		if ( ! Compat_TEC::tec_active() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, array( Post_Types::EVENT, Post_Types::VENUE, Post_Types::ORGANIZER ), true ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>';
		echo esc_html__( 'The Events Calendar is still active, so it keeps your /events/ and /event/ links for now. Import your events, check them, then deactivate The Events Calendar: Eventwright will take over the same links automatically.', 'eventwright' );
		echo '</p></div>';
	}

	/**
	 * Order the Events submenu sensibly.
	 */
	public static function menu_order() {
		global $submenu;
		$parent = 'edit.php?post_type=' . Post_Types::EVENT;
		if ( empty( $submenu[ $parent ] ) ) {
			return;
		}
		$order = array(
			$parent                                           => 1,
			'post-new.php?post_type=' . Post_Types::EVENT     => 2,
			'edit.php?post_type=' . Post_Types::ATTENDEE      => 3,
			'edit.php?post_type=' . Post_Types::VENUE         => 4,
			'edit.php?post_type=' . Post_Types::ORGANIZER     => 5,
			'edit-tags.php?taxonomy=' . Post_Types::CATEGORY . '&amp;post_type=' . Post_Types::EVENT => 6,
			'edit-tags.php?taxonomy=post_tag&amp;post_type=' . Post_Types::EVENT => 7,
			'eventwright-import'                              => 8,
			'eventwright-settings'                            => 9,
		);
		usort(
			$submenu[ $parent ],
			function ( $a, $b ) use ( $order ) {
				$oa = isset( $order[ $a[2] ] ) ? $order[ $a[2] ] : 50;
				$ob = isset( $order[ $b[2] ] ) ? $order[ $b[2] ] : 50;
				return $oa - $ob;
			}
		);
	}
}
