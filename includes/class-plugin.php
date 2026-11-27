<?php
/**
 * Bootstrap.
 *
 * @package Eventwright
 */

namespace Eventwright;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 */
final class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook everything up.
	 */
	private function __construct() {
		Post_Types::init();
		Occurrences::init();
		Frontend::init();
		Blocks::init();
		ICal::init();
		Maps::init();
		RSVP::init();
		Compat_TEC::init();
		Privacy::init();
		Rest::init();

		if ( is_admin() ) {
			Admin\Admin::init();
			Admin\Editor::init();
			Admin\Meta_Boxes::init();
			Admin\Settings_Page::init();
			Admin\Attendees_Admin::init();
			if ( class_exists( __NAMESPACE__ . '\\Importer\\Page' ) ) {
				Importer\Page::init();
			}
			if ( class_exists( __NAMESPACE__ . '\\Importer\\ICS_Page' ) ) {
				Importer\ICS_Page::init();
			}
		}

		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 1 );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrites' ), 99 );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( __NAMESPACE__ . '\\Importer\\TEC' ) && method_exists( __NAMESPACE__ . '\\Importer\\TEC', 'register_cli' ) ) {
			Importer\TEC::register_cli();
		}
	}

	/**
	 * Create or update the database table after an update.
	 */
	public static function maybe_upgrade() {
		$installed = (string) get_option( 'evwr_db_version' );
		if ( EVWR_DB_VERSION !== $installed ) {
			Occurrences::install();
			// 2 (plugin 1.1.0): the week view added the /events/week/YYYY-MM-DD/ link, so rewrite rules need a refresh.
			if ( '' !== $installed && (int) $installed < 2 ) {
				update_option( 'evwr_flush_rewrites', 1 );
			}
			update_option( 'evwr_db_version', EVWR_DB_VERSION );
		}
		if ( ! wp_next_scheduled( 'evwr_extend_recurrences' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'evwr_extend_recurrences' );
		}
	}

	/**
	 * Flush rewrite rules once when something asked for it.
	 */
	public static function maybe_flush_rewrites() {
		if ( get_option( 'evwr_flush_rewrites' ) ) {
			delete_option( 'evwr_flush_rewrites' );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Activation.
	 */
	public static function activate() {
		Occurrences::install();
		update_option( 'evwr_db_version', EVWR_DB_VERSION );
		Post_Types::register();
		self::ensure_events_page();
		if ( ! wp_next_scheduled( 'evwr_extend_recurrences' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'evwr_extend_recurrences' );
		}
		update_option( 'evwr_flush_rewrites', 1 );
		if ( ! get_option( 'evwr_activated_at' ) ) {
			update_option( 'evwr_activated_at', time(), false );
		}
	}

	/**
	 * Deactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'evwr_extend_recurrences' );
		flush_rewrite_rules( false );
	}

	/**
	 * Make sure a published page shows the calendar, and remember it.
	 *
	 * @param string $slug Wanted slug for a new page.
	 * @return int Page id.
	 */
	public static function ensure_events_page( $slug = 'events' ) {
		$page_id = (int) Settings::get( 'events_page_id' );
		if ( $page_id && get_post( $page_id ) && 'trash' !== get_post_status( $page_id ) ) {
			return $page_id;
		}
		// Reuse a page that already holds the calendar.
		$existing = get_page_by_path( $slug );
		if ( $existing && ( has_block( 'eventwright/calendar', $existing ) || has_shortcode( $existing->post_content, 'eventwright_calendar' ) ) ) {
			Settings::update( array( 'events_page_id' => $existing->ID ) );
			return (int) $existing->ID;
		}
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Events', 'eventwright' ),
				'post_name'    => $slug,
				'post_content' => '<!-- wp:eventwright/calendar {"align":"wide"} /-->',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			Settings::update( array( 'events_page_id' => (int) $page_id ) );
			return (int) $page_id;
		}
		return 0;
	}
}
