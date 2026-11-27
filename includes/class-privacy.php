<?php
/**
 * Personal data export and erase for RSVP attendees.
 *
 * @package Eventwright
 */

namespace Eventwright;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy tools.
 */
class Privacy {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * Exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['eventwright'] = array(
			'exporter_friendly_name' => __( 'Event RSVPs', 'eventwright' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['eventwright'] = array(
			'eraser_friendly_name' => __( 'Event RSVPs', 'eventwright' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Attendees with an email, paged.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return \WP_Post[]
	 */
	private static function attendees( $email, $page ) {
		return get_posts(
			array(
				'post_type'      => Post_Types::ATTENDEE,
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'paged'          => max( 1, (int) $page ),
				'meta_key'       => '_evwr_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * Export RSVPs for an email.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		$items = array();
		$posts = self::attendees( $email, $page );
		foreach ( $posts as $p ) {
			$event_id = (int) get_post_meta( $p->ID, '_evwr_event_id', true );
			$items[]  = array(
				'group_id'    => 'eventwright-rsvps',
				'group_label' => __( 'Event RSVPs', 'eventwright' ),
				'item_id'     => 'evw-attendee-' . $p->ID,
				'data'        => array(
					array(
						'name'  => __( 'Event', 'eventwright' ),
						'value' => get_the_title( $event_id ),
					),
					array(
						'name'  => __( 'Date', 'eventwright' ),
						'value' => (string) get_post_meta( $p->ID, '_evwr_occurrence', true ),
					),
					array(
						'name'  => __( 'Name', 'eventwright' ),
						'value' => get_the_title( $p ),
					),
					array(
						'name'  => __( 'Email', 'eventwright' ),
						'value' => (string) get_post_meta( $p->ID, '_evwr_email', true ),
					),
					array(
						'name'  => __( 'Phone', 'eventwright' ),
						'value' => (string) get_post_meta( $p->ID, '_evwr_phone', true ),
					),
					array(
						'name'  => __( 'People', 'eventwright' ),
						'value' => (string) get_post_meta( $p->ID, '_evwr_guests', true ),
					),
					array(
						'name'  => __( 'Status', 'eventwright' ),
						'value' => (string) get_post_meta( $p->ID, '_evwr_status', true ),
					),
					array(
						'name'  => __( 'Signed up', 'eventwright' ),
						'value' => $p->post_date,
					),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => count( $posts ) < 50,
		);
	}

	/**
	 * Delete RSVPs for an email.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page (always 1: deleted rows leave the result set).
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$posts   = self::attendees( $email, 1 );
		$removed = 0;
		foreach ( $posts as $p ) {
			if ( wp_delete_post( $p->ID, true ) ) {
				++$removed;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $posts ) < 50,
		);
	}

	/**
	 * Suggested privacy policy text.
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . __( 'When you RSVP to an event, we store the name, email address, number of people and (if asked) phone number you enter, so we can keep the guest list, send you a confirmation and let you cancel. The event organizer and site administrators can see this information. You can ask us to export or delete it.', 'eventwright' ) . '</p>';
		wp_add_privacy_policy_content( 'Eventwright', wp_kses_post( $text ) );
	}
}
