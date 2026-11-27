<?php
/**
 * Attendee list, edit box and CSV export.
 *
 * @package Eventwright
 */

namespace Eventwright\Admin;

use Eventwright\Post_Types;

defined( 'ABSPATH' ) || exit;

/**
 * Attendees admin.
 */
class Attendees_Admin {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_filter( 'manage_' . Post_Types::ATTENDEE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . Post_Types::ATTENDEE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filters' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_query' ) );
		add_action( 'admin_post_evwr_export_attendees', array( __CLASS__, 'export' ) );
		add_action( 'add_meta_boxes_' . Post_Types::ATTENDEE, array( __CLASS__, 'boxes' ) );
		add_action( 'save_post_' . Post_Types::ATTENDEE, array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'manage_posts_extra_tablenav', array( __CLASS__, 'export_button' ) );
		add_filter( 'bulk_actions-edit-' . Post_Types::ATTENDEE, array( __CLASS__, 'bulk_actions' ) );
	}

	/**
	 * Export URL.
	 *
	 * @param int $event_id Event (0 = all attendees the user may see).
	 * @return string
	 */
	public static function export_url( $event_id = 0 ) {
		$args = array( 'action' => 'evwr_export_attendees' );
		if ( $event_id ) {
			$args['evwr_event'] = (int) $event_id;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'evwr_export_attendees' );
	}

	/**
	 * Columns.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function columns( $cols ) {
		return array(
			'cb'         => isset( $cols['cb'] ) ? $cols['cb'] : '',
			'title'      => __( 'Name', 'eventwright' ),
			'evwr_email'  => __( 'Email', 'eventwright' ),
			'evwr_event'  => __( 'Event', 'eventwright' ),
			'evwr_guests' => __( 'People', 'eventwright' ),
			'evwr_status' => __( 'Status', 'eventwright' ),
			'date'       => __( 'Signed up', 'eventwright' ),
		);
	}

	/**
	 * Status labels.
	 *
	 * @return array
	 */
	public static function statuses() {
		return \Eventwright\RSVP::statuses();
	}

	/**
	 * Column content.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Post.
	 */
	public static function column( $col, $post_id ) {
		switch ( $col ) {
			case 'evwr_email':
				$email = get_post_meta( $post_id, '_evwr_email', true );
				echo $email ? '<a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>' : '&mdash;';
				$phone = get_post_meta( $post_id, '_evwr_phone', true );
				if ( $phone ) {
					echo '<br>' . esc_html( $phone );
				}
				break;
			case 'evwr_event':
				$event_id = (int) get_post_meta( $post_id, '_evwr_event_id', true );
				if ( $event_id && get_post( $event_id ) ) {
					echo '<a href="' . esc_url( add_query_arg( 'evwr_event', $event_id ) ) . '">' . esc_html( get_the_title( $event_id ) ) . '</a>';
				} else {
					echo '&mdash;';
				}
				$occ = get_post_meta( $post_id, '_evwr_occurrence', true );
				if ( $occ ) {
					echo '<br><span class="evw-muted">' . esc_html( eventwright_format_local( eventwright_date_format(), $occ ) ) . '</span>';
				}
				break;
			case 'evwr_guests':
				echo esc_html( (string) max( 1, (int) get_post_meta( $post_id, '_evwr_guests', true ) ) );
				break;
			case 'evwr_status':
				$s      = get_post_meta( $post_id, '_evwr_status', true );
				$labels = self::statuses();
				echo '<span class="evw-att-status evw-att-' . esc_attr( $s ) . '">' . esc_html( isset( $labels[ $s ] ) ? $labels[ $s ] : $s ) . '</span>';
				break;
		}
	}

	/**
	 * Event and status filters.
	 *
	 * @param string $post_type Post type.
	 */
	public static function filters( $post_type ) {
		if ( Post_Types::ATTENDEE !== $post_type ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- List filters.
		$event  = isset( $_GET['evwr_event'] ) ? absint( $_GET['evwr_event'] ) : 0;
		$status = isset( $_GET['evwr_status'] ) ? sanitize_key( wp_unslash( $_GET['evwr_status'] ) ) : '';
		// phpcs:enable
		$events = get_posts(
			array(
				'post_type'      => Post_Types::EVENT,
				'post_status'    => array( 'publish', 'future', 'private' ),
				'posts_per_page' => 300,
				'meta_key'       => '_evwr_rsvp_enabled', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		echo '<label class="screen-reader-text" for="evw-filter-event">' . esc_html__( 'Filter by event', 'eventwright' ) . '</label>';
		echo '<select name="evwr_event" id="evw-filter-event"><option value="0">' . esc_html__( 'All events', 'eventwright' ) . '</option>';
		foreach ( $events as $e ) {
			echo '<option value="' . esc_attr( (string) $e->ID ) . '"' . selected( $event, $e->ID, false ) . '>' . esc_html( get_the_title( $e ) ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="evw-filter-status">' . esc_html__( 'Filter by status', 'eventwright' ) . '</label>';
		echo '<select name="evwr_status" id="evw-filter-status"><option value="">' . esc_html__( 'Any status', 'eventwright' ) . '</option>';
		foreach ( self::statuses() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $status, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Apply the filters; search also matches email.
	 *
	 * @param \WP_Query $q Query.
	 */
	public static function filter_query( $q ) {
		if ( ! is_admin() || ! $q->is_main_query() || Post_Types::ATTENDEE !== $q->get( 'post_type' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- List filters.
		$meta = array();
		if ( ! empty( $_GET['evwr_event'] ) ) {
			$meta[] = array(
				'key'   => '_evwr_event_id',
				'value' => (string) absint( $_GET['evwr_event'] ),
			);
		}
		if ( ! empty( $_GET['evwr_status'] ) ) {
			$meta[] = array(
				'key'   => '_evwr_status',
				'value' => sanitize_key( wp_unslash( $_GET['evwr_status'] ) ),
			);
		}
		// phpcs:enable
		if ( $meta ) {
			$q->set( 'meta_query', $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}
	}

	/**
	 * Export button above the list.
	 *
	 * @param string $which Top or bottom.
	 */
	public static function export_button( $which ) {
		$screen = get_current_screen();
		if ( 'top' !== $which || ! $screen || 'edit-' . Post_Types::ATTENDEE !== $screen->id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- List filter.
		$event = isset( $_GET['evwr_event'] ) ? absint( $_GET['evwr_event'] ) : 0;
		echo '<div class="alignleft actions"><a class="button" href="' . esc_url( self::export_url( $event ) ) . '">' . esc_html__( 'Export CSV', 'eventwright' ) . '</a></div>';
	}

	/**
	 * No "Edit" bulk action (nothing useful to bulk edit).
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		unset( $actions['edit'] );
		return $actions;
	}

	/**
	 * No quick edit for attendees.
	 *
	 * @param array    $actions Actions.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( Post_Types::ATTENDEE === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'], $actions['view'] );
		}
		return $actions;
	}

	/**
	 * Edit box.
	 */
	public static function boxes() {
		add_meta_box( 'evw-attendee', __( 'RSVP details', 'eventwright' ), array( __CLASS__, 'box' ), Post_Types::ATTENDEE, 'normal', 'high' );
	}

	/**
	 * Render edit box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function box( $post ) {
		wp_nonce_field( 'evwr_save_attendee', '_evwr_attendee_nonce' );
		$event_id = (int) get_post_meta( $post->ID, '_evwr_event_id', true );
		echo '<p><strong>' . esc_html__( 'Event:', 'eventwright' ) . '</strong> ';
		echo $event_id ? '<a href="' . esc_url( get_edit_post_link( $event_id ) ) . '">' . esc_html( get_the_title( $event_id ) ) . '</a>' : '&mdash;';
		$occ = get_post_meta( $post->ID, '_evwr_occurrence', true );
		if ( $occ ) {
			echo ' (' . esc_html( eventwright_format_local( eventwright_date_format(), $occ ) ) . ')';
		}
		echo '</p>';
		echo '<p><label>' . esc_html__( 'Email', 'eventwright' ) . '<br><input class="regular-text" type="email" name="evwr_att[email]" value="' . esc_attr( get_post_meta( $post->ID, '_evwr_email', true ) ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'Phone', 'eventwright' ) . '<br><input class="regular-text" type="text" name="evwr_att[phone]" value="' . esc_attr( get_post_meta( $post->ID, '_evwr_phone', true ) ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'People', 'eventwright' ) . '<br><input class="small-text" type="number" min="1" name="evwr_att[guests]" value="' . esc_attr( (string) max( 1, (int) get_post_meta( $post->ID, '_evwr_guests', true ) ) ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'Status', 'eventwright' ) . '<br><select name="evwr_att[status]">';
		$current = get_post_meta( $post->ID, '_evwr_status', true );
		foreach ( self::statuses() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $current, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p>';
	}

	/**
	 * Save edit box.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['_evwr_attendee_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_evwr_attendee_nonce'] ) ), 'evwr_save_attendee' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in = isset( $_POST['evwr_att'] ) && is_array( $_POST['evwr_att'] ) ? wp_unslash( $_POST['evwr_att'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised per key.
		update_post_meta( $post_id, '_evwr_email', isset( $in['email'] ) ? sanitize_email( $in['email'] ) : '' );
		update_post_meta( $post_id, '_evwr_phone', isset( $in['phone'] ) ? sanitize_text_field( $in['phone'] ) : '' );
		update_post_meta( $post_id, '_evwr_guests', isset( $in['guests'] ) ? max( 1, absint( $in['guests'] ) ) : 1 );
		$status = isset( $in['status'] ) ? sanitize_key( $in['status'] ) : 'going';
		update_post_meta( $post_id, '_evwr_status', array_key_exists( $status, self::statuses() ) ? $status : 'going' );
		// Fewer people going frees places for the waitlist.
		$event_id = (int) get_post_meta( $post_id, '_evwr_event_id', true );
		if ( $event_id ) {
			\Eventwright\RSVP::promote_waitlist( $event_id, (string) get_post_meta( $post_id, '_evwr_occurrence', true ) );
		}
	}

	/**
	 * Make a CSV cell safe from spreadsheet formula injection.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * CSV rows (header first), already made safe against formula injection.
	 *
	 * @param int $event_id Event (0 = all).
	 * @return array[]
	 */
	public static function csv_rows( $event_id = 0 ) {
		$args = array(
			'post_type'      => Post_Types::ATTENDEE,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'date',
			'order'          => 'ASC',
		);
		if ( $event_id ) {
			$args['meta_key']   = '_evwr_event_id'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['meta_value'] = (string) $event_id; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}
		$rows     = array( array( 'Name', 'Email', 'Phone', 'People', 'Status', 'Event', 'Date', 'Signed up' ) );
		$statuses = self::statuses();
		foreach ( get_posts( $args ) as $p ) {
			$eid = (int) get_post_meta( $p->ID, '_evwr_event_id', true );
			$s   = get_post_meta( $p->ID, '_evwr_status', true );
			$occ = get_post_meta( $p->ID, '_evwr_occurrence', true );
			if ( ! $occ && $eid ) {
				$occ = get_post_meta( $eid, '_evwr_start', true );
			}
			$rows[] = array_map(
				array( __CLASS__, 'csv_safe' ),
				array(
					html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
					get_post_meta( $p->ID, '_evwr_email', true ),
					get_post_meta( $p->ID, '_evwr_phone', true ),
					max( 1, (int) get_post_meta( $p->ID, '_evwr_guests', true ) ),
					isset( $statuses[ $s ] ) ? $statuses[ $s ] : $s,
					html_entity_decode( get_the_title( $eid ), ENT_QUOTES, 'UTF-8' ),
					$occ ? substr( $occ, 0, 16 ) : '',
					$p->post_date,
				)
			);
		}
		return $rows;
	}

	/**
	 * Download attendees as CSV.
	 */
	public static function export() {
		check_admin_referer( 'evwr_export_attendees' );
		$event_id = isset( $_GET['evwr_event'] ) ? absint( $_GET['evwr_event'] ) : 0;
		if ( $event_id ? ! current_user_can( 'edit_post', $event_id ) : ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to export these attendees.', 'eventwright' ), 403 );
		}
		$filename = 'attendees' . ( $event_id ? '-' . sanitize_title( get_the_title( $event_id ) ) : '' ) . '-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming download.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so spreadsheets read accents.
		foreach ( self::csv_rows( $event_id ) as $row ) {
			fputcsv( $out, $row );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
