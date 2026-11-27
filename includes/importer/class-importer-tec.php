<?php
/**
 * Importer for The Events Calendar (TEC) and Event Tickets RSVPs.
 *
 * Reads TEC's data straight from the database with $wpdb, so it works whether TEC is active or
 * deactivated, and never writes to TEC's posts, meta, terms or tables.
 *
 * Data format notes (with source references): research/tec-data-format.md in the build folder.
 *
 * @package Eventwright
 */

namespace Eventwright\Importer;

use Eventwright\Occurrences;
use Eventwright\Post_Types;
use Eventwright\Recurrence;
use Eventwright\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The importer reads another plugin's raw data; nothing here is cacheable.

/**
 * Batched, idempotent, undoable import from The Events Calendar.
 */
class TEC {

	const STATE_OPTION     = 'evwr_tec_import_state';
	const REPORT_OPTION    = 'evwr_tec_import_report';
	const BACKUP_OPTION    = 'evwr_tec_import_settings_backup';
	const LOCK_OPTION      = 'evwr_tec_import_lock';
	const DETECT_TRANSIENT = 'evwr_tec_detect';
	const SOURCE_KEY       = '_evwr_tec_id';
	const TERM_KEY         = '_evwr_tec_term_id';
	const ADOPTED_KEY      = '_evwr_tec_adopted';

	const SRC_EVENT        = 'tribe_events';
	const SRC_VENUE        = 'tribe_venue';
	const SRC_ORGANIZER    = 'tribe_organizer';
	const SRC_CATEGORY     = 'tribe_events_cat';
	const SRC_SERIES       = 'tribe_event_series';
	const RSVP_V1_TICKET   = 'tribe_rsvp_tickets';
	const RSVP_V1_ATTENDEE = 'tribe_rsvp_attendees';
	const TC_TICKET        = 'tec_tc_ticket';
	const TC_ATTENDEE      = 'tec_tc_attendee';
	const TC_RSVP_TYPE     = 'tc-rsvp';

	const EVENT_BATCH      = 25;
	const LINKED_BATCH     = 50;
	const ATTENDEE_BATCH   = 100;
	const CATEGORY_BATCH   = 200;
	const UNDO_BATCH       = 100;
	const MAX_WARNINGS     = 200;
	const TIME_BUDGET      = 20;
	const PROVISIONAL_BASE = 10000000;

	const STEPS = array( 'categories', 'venues', 'organizers', 'events', 'rsvp_v1', 'rsvp_v2', 'finalize' );

	/**
	 * State of the running import (only set during a batch).
	 *
	 * @var array
	 */
	private static $state = array();

	/**
	 * Per-request cache of table checks.
	 *
	 * @var array
	 */
	private static $schema = array();

	/**
	 * TEC options (per request).
	 *
	 * @var array|null
	 */
	private static $tec_options = null;

	/**
	 * Whether kses filters were on before the batch.
	 *
	 * @var bool
	 */
	private static $kses_was_on = false;

	/**
	 * Batch deadline (microtime).
	 *
	 * @var float
	 */
	private static $deadline = 0.0;

	/**
	 * Whether the CLI command was registered.
	 *
	 * @var bool
	 */
	private static $cli_registered = false;

	/* ---------------------------------------------------------------------
	 * Detection
	 * ------------------------------------------------------------------- */

	/**
	 * Post statuses that are imported.
	 *
	 * @return string[]
	 */
	public static function import_statuses() {
		return array( 'publish', 'future', 'draft', 'pending', 'private' );
	}

	/**
	 * Counts of what can be imported. Works with TEC active or not (direct SQL only).
	 *
	 * @param bool $force Skip the one-hour cache.
	 * @return array
	 */
	public static function detect( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::DETECT_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		global $wpdb;
		self::reset_cache();

		// Statuses in SQL below are import_statuses(), written out so the queries stay fully prepared.
		$events       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent AND pp.post_type = %s
				WHERE p.post_type = %s AND pp.ID IS NULL AND p.post_status IN ('publish','future','draft','pending','private')",
				self::SRC_EVENT,
				self::SRC_EVENT
			)
		);
		$events_trash = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent AND pp.post_type = %s
				WHERE p.post_type = %s AND pp.ID IS NULL AND p.post_status = 'trash'",
				self::SRC_EVENT,
				self::SRC_EVENT
			)
		);
		$categories = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", self::SRC_CATEGORY ) );
		$tags       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT tt.term_id) FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.taxonomy = 'post_tag' AND p.post_type = %s",
				self::SRC_EVENT
			)
		);
		$comments = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
				WHERE p.post_type = %s AND c.comment_approved IN ('0','1')",
				self::SRC_EVENT
			)
		);

		$rsvp_v2_tickets = self::tc_rsvp_ticket_ids();
		$rsvp_v2         = self::count_tc_attendees( $rsvp_v2_tickets );
		$tc_all          = self::count_posts_any( self::TC_ATTENDEE );
		$paid            = max( 0, $tc_all - $rsvp_v2 )
			+ self::count_posts_any( 'tribe_tpp_attendees' )
			+ self::count_posts_any( 'tribe_wooticket' )
			+ self::count_posts_any( 'tribe_eddticket' );

		$result = array(
			'events'         => $events,
			'events_trash'   => $events_trash,
			'venues'         => self::count_posts( self::SRC_VENUE ),
			'organizers'     => self::count_posts( self::SRC_ORGANIZER ),
			'categories'     => $categories,
			'tags'           => $tags,
			'recurring'      => count( self::recurring_ids() ),
			'rsvp_attendees' => self::count_posts_any( self::RSVP_V1_ATTENDEE ) + $rsvp_v2,
			'rsvp_tickets'   => self::count_posts_any( self::RSVP_V1_TICKET, true ) + count( self::tc_rsvp_ticket_ids( true ) ),
			'paid_attendees' => $paid,
			'series_posts'   => self::count_posts_any( self::SRC_SERIES ),
			'comments'       => $comments,
			'custom_tables'  => self::has_custom_tables(),
			'tec_active'     => class_exists( 'Tribe__Events__Main' ),
		);

		$result['found'] = ( $result['events'] + $result['venues'] + $result['organizers'] + $result['categories'] ) > 0;
		// Sites that never used TEC are checked once a day; the import screen always re-checks.
		set_transient( self::DETECT_TRANSIENT, $result, $result['found'] ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * Count posts of a type in importable statuses.
	 *
	 * @param string $type Post type.
	 * @return int
	 */
	private static function count_posts( $type ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','future','draft','pending','private')",
				$type
			)
		);
	}

	/**
	 * Count posts of a type that are not trashed.
	 *
	 * @param string $type      Post type.
	 * @param bool   $live_only Only live tickets (not drafts either).
	 * @return int
	 */
	private static function count_posts_any( $type, $live_only = false ) {
		global $wpdb;
		if ( $live_only ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','private','future')", $type )
			);
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft')", $type )
		);
	}

	/**
	 * Tickets Commerce tickets that are RSVPs (Event Tickets 5.30+ "RSVP v2").
	 *
	 * @param bool $live_only Leave out trashed tickets.
	 * @return int[]
	 */
	private static function tc_rsvp_ticket_ids( $live_only = false ) {
		global $wpdb;
		if ( $live_only ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_type'
					WHERE p.post_type = %s AND m.meta_value = %s AND p.post_status NOT IN ('trash','auto-draft')",
					self::TC_TICKET,
					self::TC_RSVP_TYPE
				)
			);
		} else {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_type'
					WHERE p.post_type = %s AND m.meta_value = %s",
					self::TC_TICKET,
					self::TC_RSVP_TYPE
				)
			);
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Count Tickets Commerce attendees of some tickets.
	 *
	 * @param int[] $ticket_ids Tickets.
	 * @return int
	 */
	private static function count_tc_attendees( array $ticket_ids ) {
		global $wpdb;
		if ( ! $ticket_ids ) {
			return 0;
		}
		$ticket_ids = array_map( 'absint', $ticket_ids );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One %d placeholder per ID; all IDs are passed to prepare().
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} a INNER JOIN {$wpdb->postmeta} m ON m.post_id = a.ID AND m.meta_key = '_tec_tickets_commerce_ticket'
				WHERE a.post_type = %s AND a.post_status NOT IN ('trash','auto-draft') AND m.meta_value IN (" . implode( ',', array_fill( 0, count( $ticket_ids ), '%d' ) ) . ')',
				array_merge( array( self::TC_ATTENDEE ), $ticket_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $count;
	}

	/**
	 * IDs of importable events that have more than one date.
	 *
	 * @return int[]
	 */
	private static function recurring_ids() {
		global $wpdb;
		// Legacy (pre-6) Pro: other dates are child posts.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT c.post_parent FROM {$wpdb->posts} c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_parent
				WHERE c.post_type = %s AND p.post_type = %s AND p.post_parent = 0
				AND c.post_status IN ('publish','future','draft','pending','private') AND p.post_status IN ('publish','future','draft','pending','private')",
				self::SRC_EVENT,
				self::SRC_EVENT
			)
		);
		if ( self::has_custom_tables() ) {
			$more = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT o.post_id FROM %i o INNER JOIN {$wpdb->posts} p ON p.ID = o.post_id
					WHERE p.post_type = %s AND p.post_parent = 0 AND p.post_status IN ('publish','future','draft','pending','private')
					GROUP BY o.post_id HAVING COUNT(*) > 1",
					self::occurrences_table(),
					self::SRC_EVENT
				)
			);
			$ids  = array_merge( $ids, $more );
			if ( self::has_rset() ) {
				$more = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT e.post_id FROM %i e INNER JOIN {$wpdb->posts} p ON p.ID = e.post_id
						WHERE p.post_type = %s AND p.post_parent = 0 AND p.post_status IN ('publish','future','draft','pending','private')
						AND e.rset IS NOT NULL AND e.rset <> ''",
						self::events_table(),
						self::SRC_EVENT
					)
				);
				$ids  = array_merge( $ids, $more );
			}
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Schema helpers (TEC 6 custom tables)
	 * ------------------------------------------------------------------- */

	/**
	 * Forget cached schema checks.
	 */
	public static function reset_cache() {
		self::$schema      = array();
		self::$tec_options = null;
	}

	/**
	 * `{prefix}tec_events`.
	 *
	 * @return string
	 */
	public static function events_table() {
		global $wpdb;
		return $wpdb->prefix . 'tec_events';
	}

	/**
	 * `{prefix}tec_occurrences`.
	 *
	 * @return string
	 */
	public static function occurrences_table() {
		global $wpdb;
		return $wpdb->prefix . 'tec_occurrences';
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		global $wpdb;
		$key = 't:' . $table;
		if ( ! isset( self::$schema[ $key ] ) ) {
			self::$schema[ $key ] = ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) );
		}
		return self::$schema[ $key ];
	}

	/**
	 * Whether a column exists (tries a SELECT, which works on MySQL, MariaDB and SQLite).
	 *
	 * @param string $table  Table.
	 * @param string $column Column (hard-coded names only).
	 * @return bool
	 */
	private static function column_exists( $table, $column ) {
		global $wpdb;
		$key = 'c:' . $table . '.' . $column;
		if ( ! isset( self::$schema[ $key ] ) ) {
			$column     = preg_replace( '/[^a-z0-9_]/', '', $column );
			$suppressed = $wpdb->suppress_errors( true );
			$wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i LIMIT 1', $column, $table ) );
			self::$schema[ $key ] = ( '' === (string) $wpdb->last_error );
			$wpdb->suppress_errors( $suppressed );
		}
		return self::$schema[ $key ];
	}

	/**
	 * Whether TEC 6's tables exist.
	 *
	 * @return bool
	 */
	public static function has_custom_tables() {
		return self::table_exists( self::events_table() ) && self::table_exists( self::occurrences_table() );
	}

	/**
	 * Whether `tec_events.rset` (added by Events Calendar Pro) exists.
	 *
	 * @return bool
	 */
	public static function has_rset() {
		return self::table_exists( self::events_table() ) && self::column_exists( self::events_table(), 'rset' );
	}

	/**
	 * TEC's settings array.
	 *
	 * @return array
	 */
	private static function tec_options() {
		if ( null === self::$tec_options ) {
			$opts              = get_option( 'tribe_events_calendar_options', array() );
			self::$tec_options = is_array( $opts ) ? $opts : array();
		}
		return self::$tec_options;
	}

	/* ---------------------------------------------------------------------
	 * Running the import
	 * ------------------------------------------------------------------- */

	/**
	 * Start (or restart) an import. Safe to call again: items are matched by their TEC ID.
	 *
	 * @return array Progress.
	 */
	public static function start() {
		self::reset_cache();
		$state = array(
			'status'    => 'running',
			'step'      => self::STEPS[0],
			'cursor'    => 0,
			'processed' => 0,
			'step_done' => 0,
			'rsvp_seen' => 0,
			'started'   => time(),
			'totals'    => self::detect( true ),
			'report'    => self::empty_report(),
		);
		update_option( self::STATE_OPTION, $state, false );
		delete_option( self::LOCK_OPTION );
		return self::progress( $state );
	}

	/**
	 * Run one batch of the current step.
	 *
	 * @return array Progress (with 'busy' => true when another request holds the lock).
	 * @throws \RuntimeException When no import was started.
	 */
	public static function run_batch() {
		$state = get_option( self::STATE_OPTION );
		if ( ! is_array( $state ) || empty( $state['step'] ) ) {
			throw new \RuntimeException( esc_html__( 'No import is running. Start it again.', 'eventwright' ) );
		}
		if ( 'done' === $state['status'] ) {
			return self::progress( $state );
		}
		if ( ! self::lock() ) {
			$progress         = self::progress( $state );
			$progress['busy'] = true;
			return $progress;
		}
		self::$state = $state;
		self::begin();
		try {
			switch ( self::$state['step'] ) {
				case 'categories':
					$done = self::step_categories();
					break;
				case 'venues':
					$done = self::step_linked( self::SRC_VENUE, Post_Types::VENUE );
					break;
				case 'organizers':
					$done = self::step_linked( self::SRC_ORGANIZER, Post_Types::ORGANIZER );
					break;
				case 'events':
					$done = self::step_events();
					break;
				case 'rsvp_v1':
					$done = self::step_rsvp( 1 );
					break;
				case 'rsvp_v2':
					$done = self::step_rsvp( 2 );
					break;
				case 'finalize':
					$done = self::step_finalize();
					break;
				default:
					$done = true;
			}
			if ( $done ) {
				self::advance();
			}
		} finally {
			self::end();
			update_option( self::STATE_OPTION, self::$state, false );
			self::unlock();
		}
		$progress    = self::progress( self::$state );
		self::$state = array();
		return $progress;
	}

	/**
	 * Run the whole import in this request (WP-CLI and tests). Frees memory between batches.
	 *
	 * @param callable|null $on_progress Called with the progress array after each batch.
	 * @return array Report.
	 * @throws \RuntimeException When another import holds the lock.
	 */
	public static function run_all( $on_progress = null ) {
		$progress = self::start();
		$guard    = 0;
		while ( 'done' !== $progress['status'] && $guard++ < 1000000 ) {
			$progress = self::run_batch();
			if ( ! empty( $progress['busy'] ) ) {
				throw new \RuntimeException( esc_html__( 'Another import is running.', 'eventwright' ) );
			}
			if ( is_callable( $on_progress ) ) {
				call_user_func( $on_progress, $progress );
			}
			self::free_memory();
		}
		return self::get_report();
	}

	/**
	 * Last finished import report (or array()).
	 *
	 * @return array
	 */
	public static function get_report() {
		$report = get_option( self::REPORT_OPTION );
		return is_array( $report ) ? $report : array();
	}

	/**
	 * Current import state (or array()).
	 *
	 * @return array
	 */
	public static function get_state() {
		$state = get_option( self::STATE_OPTION );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Progress for the UI.
	 *
	 * @param array $state State.
	 * @return array
	 */
	public static function progress( array $state ) {
		$t       = isset( $state['totals'] ) ? $state['totals'] : array();
		$total   = 1;
		$by_step = self::step_totals( $t );
		foreach ( $by_step as $n ) {
			$total += $n;
		}
		$done    = 'done' === $state['status'];
		$percent = $done ? 100 : min( 99, (int) floor( ( (int) $state['processed'] * 100 ) / max( 1, $total ) ) );
		return array(
			'status'  => $done ? 'done' : 'running',
			'step'    => $state['step'],
			'percent' => $percent,
			'message' => $done ? __( 'Finished.', 'eventwright' ) : self::step_message( $state, $by_step ),
		);
	}

	/**
	 * Expected items per step.
	 *
	 * @param array $t Detection totals.
	 * @return array
	 */
	private static function step_totals( array $t ) {
		$get = function ( $k ) use ( $t ) {
			return isset( $t[ $k ] ) ? (int) $t[ $k ] : 0;
		};
		return array(
			'categories' => $get( 'categories' ),
			'venues'     => $get( 'venues' ),
			'organizers' => $get( 'organizers' ),
			'events'     => $get( 'events' ),
			'rsvp_v1'    => $get( 'rsvp_attendees' ),
			'rsvp_v2'    => 0,
		);
	}

	/**
	 * Human progress text.
	 *
	 * @param array $state   State.
	 * @param array $by_step Totals per step.
	 * @return string
	 */
	private static function step_message( array $state, array $by_step ) {
		$labels = array(
			/* translators: 1: number done, 2: total */
			'categories' => __( 'Copying categories: %1$s of %2$s', 'eventwright' ),
			/* translators: 1: number done, 2: total */
			'venues'     => __( 'Copying venues: %1$s of %2$s', 'eventwright' ),
			/* translators: 1: number done, 2: total */
			'organizers' => __( 'Copying organizers: %1$s of %2$s', 'eventwright' ),
			/* translators: 1: number done, 2: total */
			'events'     => __( 'Copying events: %1$s of %2$s', 'eventwright' ),
			/* translators: 1: number done, 2: total */
			'rsvp_v1'    => __( 'Copying RSVPs: %1$s of %2$s', 'eventwright' ),
			/* translators: 1: number done, 2: total */
			'rsvp_v2'    => __( 'Copying RSVPs: %1$s of %2$s', 'eventwright' ),
		);
		$step = $state['step'];
		if ( 'finalize' === $step ) {
			return __( 'Setting up your calendar page and links…', 'eventwright' );
		}
		if ( ! isset( $labels[ $step ] ) ) {
			return '';
		}
		if ( 'rsvp_v1' === $step || 'rsvp_v2' === $step ) {
			$total = isset( $state['totals']['rsvp_attendees'] ) ? (int) $state['totals']['rsvp_attendees'] : 0;
			$done  = isset( $state['rsvp_seen'] ) ? (int) $state['rsvp_seen'] : 0;
		} else {
			$total = isset( $by_step[ $step ] ) ? (int) $by_step[ $step ] : 0;
			$done  = (int) $state['step_done'];
		}
		return sprintf( $labels[ $step ], number_format_i18n( $done ), number_format_i18n( max( $total, $done ) ) );
	}

	/**
	 * Move to the next step (or finish).
	 */
	private static function advance() {
		$i = array_search( self::$state['step'], self::STEPS, true );
		if ( false === $i || $i >= count( self::STEPS ) - 1 ) {
			self::$state['status']             = 'done';
			self::$state['report']['finished'] = time();
			update_option( self::REPORT_OPTION, self::$state['report'], false );
			delete_transient( self::DETECT_TRANSIENT );
			return;
		}
		self::$state['step']      = self::STEPS[ $i + 1 ];
		self::$state['cursor']    = 0;
		self::$state['step_done'] = 0;
	}

	/**
	 * Take the import lock.
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK_OPTION );
		if ( $since && time() - $since < 120 ) {
			return false;
		}
		update_option( self::LOCK_OPTION, time(), false );
		return true;
	}

	/**
	 * Release the import lock.
	 */
	private static function unlock() {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Prepare WordPress for a batch of writes.
	 */
	private static function begin() {
		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core constant that tells other plugins an import is running.
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		wp_defer_term_counting( true );
		add_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		// Copy content exactly as TEC stored it (it already passed WordPress's filters when it was saved).
		self::$kses_was_on = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( self::$kses_was_on ) {
			kses_remove_filters();
		}
		self::$deadline = microtime( true ) + self::TIME_BUDGET;
	}

	/**
	 * Undo begin().
	 */
	private static function end() {
		wp_defer_term_counting( false );
		remove_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		if ( self::$kses_was_on ) {
			kses_init_filters();
		}
	}

	/**
	 * Whether the batch should stop and continue in the next request.
	 *
	 * @return bool
	 */
	private static function out_of_time() {
		return microtime( true ) > self::$deadline;
	}

	/**
	 * Free memory between batches in long runs.
	 */
	public static function free_memory() {
		global $wpdb;
		$wpdb->queries = array();
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		} elseif ( ! wp_using_ext_object_cache() ) {
			wp_cache_flush();
		}
		Settings::flush();
	}

	/* ---------------------------------------------------------------------
	 * Report helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Blank report.
	 *
	 * @return array
	 */
	private static function empty_report() {
		$pair = array(
			'created' => 0,
			'updated' => 0,
		);
		return array(
			'started'          => time(),
			'finished'         => 0,
			'counts'           => array(
				'categories' => $pair,
				'venues'     => $pair,
				'organizers' => $pair,
				'events'     => $pair,
				'attendees'  => $pair,
			),
			'recurring'        => array(
				'rule'   => 0,
				'dates'  => 0,
				'legacy' => 0,
			),
			'rsvp_events'      => 0,
			'attendee_tickets' => 0,
			'skipped'          => array(),
			'warnings'         => array(),
			'warnings_more'    => 0,
			'errors'           => 0,
			'settings'         => array(),
		);
	}

	/**
	 * Add to a created/updated counter.
	 *
	 * @param string $type   Counter group.
	 * @param string $action created|updated.
	 */
	private static function tally( $type, $action ) {
		if ( isset( self::$state['report']['counts'][ $type ][ $action ] ) ) {
			++self::$state['report']['counts'][ $type ][ $action ];
		}
	}

	/**
	 * Record a warning.
	 *
	 * @param string $message Plain text.
	 */
	private static function warn( $message ) {
		if ( count( self::$state['report']['warnings'] ) < self::MAX_WARNINGS ) {
			self::$state['report']['warnings'][] = wp_strip_all_tags( (string) $message );
		} else {
			++self::$state['report']['warnings_more'];
		}
	}

	/**
	 * Count something that was not imported.
	 *
	 * @param string $reason Key.
	 * @param int    $n      How many.
	 */
	private static function skip( $reason, $n = 1 ) {
		if ( $n <= 0 ) {
			return;
		}
		if ( ! isset( self::$state['report']['skipped'][ $reason ] ) ) {
			self::$state['report']['skipped'][ $reason ] = 0;
		}
		self::$state['report']['skipped'][ $reason ] += (int) $n;
	}

	/**
	 * Record a failed item.
	 *
	 * @param string     $kind   Item kind label.
	 * @param int        $src_id TEC ID.
	 * @param \Throwable $e      Error.
	 */
	private static function item_error( $kind, $src_id, $e ) {
		++self::$state['report']['errors'];
		/* translators: 1: kind of item (event, venue…), 2: ID in The Events Calendar, 3: error message */
		self::warn( sprintf( __( 'Could not import %1$s #%2$d: %3$s', 'eventwright' ), $kind, $src_id, $e->getMessage() ) );
	}

	/**
	 * "Event "Title" (#12)" label for warnings.
	 *
	 * @param \WP_Post $src Source post.
	 * @return string
	 */
	private static function label( $src ) {
		$title = '' !== trim( $src->post_title ) ? $src->post_title : __( '(no title)', 'eventwright' );
		/* translators: 1: title, 2: ID */
		return sprintf( __( '"%1$s" (#%2$d)', 'eventwright' ), $title, $src->ID );
	}

	/* ---------------------------------------------------------------------
	 * Step 1: categories
	 * ------------------------------------------------------------------- */

	/**
	 * Copy event categories, parents first.
	 *
	 * @return bool Step finished.
	 */
	private static function step_categories() {
		global $wpdb;
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.description, tt.parent FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s ORDER BY t.term_id ASC",
				self::SRC_CATEGORY
			)
		);
		$rows   = self::sort_terms( $rows ? $rows : array() );
		$offset = (int) self::$state['cursor'];
		$slice  = array_slice( $rows, $offset, self::CATEGORY_BATCH );
		$map    = self::term_map();
		foreach ( $slice as $row ) {
			try {
				$map[ (int) $row->term_id ] = self::import_category( $row, $map );
			} catch ( \Throwable $e ) {
				self::item_error( __( 'category', 'eventwright' ), (int) $row->term_id, $e );
			}
			++self::$state['cursor'];
			++self::$state['processed'];
			++self::$state['step_done'];
		}
		clean_term_cache( array(), Post_Types::CATEGORY );
		return self::$state['cursor'] >= count( $rows );
	}

	/**
	 * Order terms so parents come before children.
	 *
	 * @param array $rows Term rows.
	 * @return array
	 */
	private static function sort_terms( array $rows ) {
		$ids = array();
		foreach ( $rows as $r ) {
			$ids[ (int) $r->term_id ] = true;
		}
		$by_parent = array();
		foreach ( $rows as $r ) {
			$p                 = isset( $ids[ (int) $r->parent ] ) ? (int) $r->parent : 0;
			$by_parent[ $p ][] = $r;
		}
		$out   = array();
		$seen  = array();
		$queue = array( 0 );
		while ( $queue ) {
			$p = array_shift( $queue );
			if ( empty( $by_parent[ $p ] ) ) {
				continue;
			}
			foreach ( $by_parent[ $p ] as $r ) {
				$id = (int) $r->term_id;
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$out[]       = $r;
				$queue[]     = $id;
			}
		}
		foreach ( $rows as $r ) {
			if ( ! isset( $seen[ (int) $r->term_id ] ) ) {
				$out[] = $r; // Broken parent loops: import flat.
			}
		}
		return $out;
	}

	/**
	 * Map of TEC term ID => Eventwright term ID.
	 *
	 * @return int[]
	 */
	private static function term_map() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tm.meta_value AS src, tm.term_id FROM {$wpdb->termmeta} tm
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = %s WHERE tm.meta_key = %s",
				Post_Types::CATEGORY,
				self::TERM_KEY
			)
		);
		$map  = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->src ] = (int) $row->term_id;
		}
		return $map;
	}

	/**
	 * Create or update one category.
	 *
	 * @param object $row Source row.
	 * @param array  $map Current map.
	 * @return int Eventwright term ID.
	 * @throws \RuntimeException On failure.
	 */
	private static function import_category( $row, array $map ) {
		$src_id   = (int) $row->term_id;
		$parent   = ( (int) $row->parent && isset( $map[ (int) $row->parent ] ) ) ? (int) $map[ (int) $row->parent ] : 0;
		$args     = array(
			'slug'        => $row->slug,
			'description' => wp_slash( (string) $row->description ),
			'parent'      => $parent,
		);
		$existing = isset( $map[ $src_id ] ) ? (int) $map[ $src_id ] : 0;

		if ( $existing && term_exists( $existing, Post_Types::CATEGORY ) ) {
			$args['name'] = wp_slash( $row->name );
			$res          = wp_update_term( $existing, Post_Types::CATEGORY, $args );
			if ( is_wp_error( $res ) ) {
				throw new \RuntimeException( esc_html( $res->get_error_message() ) );
			}
			$term_id = $existing;
			self::tally( 'categories', 'updated' );
		} else {
			$res = wp_insert_term( wp_slash( $row->name ), Post_Types::CATEGORY, $args );
			if ( is_wp_error( $res ) ) {
				if ( 'term_exists' !== $res->get_error_code() || ! $res->get_error_data() ) {
					throw new \RuntimeException( esc_html( $res->get_error_message() ) );
				}
				// The site already has this category in Eventwright: use it, and never delete it on undo.
				$term_id = (int) $res->get_error_data();
				update_term_meta( $term_id, self::ADOPTED_KEY, 1 );
			} else {
				$term_id = (int) $res['term_id'];
			}
			update_term_meta( $term_id, self::TERM_KEY, (string) $src_id );
			self::tally( 'categories', 'created' );
		}

		$term = get_term( $term_id, Post_Types::CATEGORY );
		if ( $term && ! is_wp_error( $term ) && $term->slug !== $row->slug ) {
			self::warn(
				/* translators: 1: category name, 2: new slug, 3: old slug */
				sprintf( __( 'Category "%1$s" got the address name "%2$s" instead of "%3$s", which was already taken.', 'eventwright' ), $row->name, $term->slug, $row->slug )
			);
		}
		return $term_id;
	}

	/* ---------------------------------------------------------------------
	 * Steps 2 and 3: venues and organizers
	 * ------------------------------------------------------------------- */

	/**
	 * Copy venues or organizers.
	 *
	 * @param string $src_type  TEC post type.
	 * @param string $dest_type Eventwright post type.
	 * @return bool Step finished.
	 */
	private static function step_linked( $src_type, $dest_type ) {
		$ids = self::source_ids( $src_type, (int) self::$state['cursor'], self::LINKED_BATCH, false );
		if ( ! $ids ) {
			return true;
		}
		$is_venue = self::SRC_VENUE === $src_type;
		$kind     = $is_venue ? 'venues' : 'organizers';
		$label    = $is_venue ? __( 'venue', 'eventwright' ) : __( 'organizer', 'eventwright' );
		$map      = self::post_map( $dest_type, $ids );
		self::prime( $ids );

		foreach ( $ids as $src_id ) {
			try {
				$src      = get_post( $src_id );
				$existing = isset( $map[ $src_id ] ) ? (int) $map[ $src_id ] : 0;
				if ( $src && $existing && 'trash' === get_post_status( $existing ) ) {
					self::skip( 'trashed_in_eventwright' );
				} elseif ( $src ) {
					if ( $is_venue ) {
						self::import_venue( $src, $existing );
					} else {
						self::import_organizer( $src, $existing );
					}
					self::tally( $kind, $existing ? 'updated' : 'created' );
				}
			} catch ( \Throwable $e ) {
				self::item_error( $label, $src_id, $e );
			}
			self::$state['cursor'] = $src_id;
			++self::$state['processed'];
			++self::$state['step_done'];
			if ( self::out_of_time() ) {
				return false;
			}
		}
		return count( $ids ) < self::LINKED_BATCH;
	}

	/**
	 * Copy one venue.
	 *
	 * @param \WP_Post $src      Source.
	 * @param int      $existing Existing Eventwright ID (0 = new).
	 * @return int
	 */
	private static function import_venue( $src, $existing ) {
		$id    = self::upsert_post( $src, Post_Types::VENUE, $existing, self::clean_content( $src->post_content ) );
		$state = '';
		foreach ( array( '_VenueStateProvince', '_VenueState', '_VenueProvince' ) as $key ) {
			$state = self::meta_string( $src->ID, $key );
			if ( '' !== $state ) {
				break;
			}
		}
		self::put_meta( $id, '_evwr_address', self::meta_string( $src->ID, '_VenueAddress' ) );
		self::put_meta( $id, '_evwr_city', self::meta_string( $src->ID, '_VenueCity' ) );
		self::put_meta( $id, '_evwr_state', $state );
		self::put_meta( $id, '_evwr_zip', self::meta_string( $src->ID, '_VenueZip' ) );
		self::put_meta( $id, '_evwr_country', self::meta_string( $src->ID, '_VenueCountry' ) );
		self::put_meta( $id, '_evwr_phone', self::meta_string( $src->ID, '_VenuePhone' ) );
		self::put_meta( $id, '_evwr_website', self::meta_string( $src->ID, '_VenueURL' ) );
		$lat = self::meta_string( $src->ID, '_VenueLat' );
		$lng = self::meta_string( $src->ID, '_VenueLng' );
		if ( is_numeric( $lat ) && is_numeric( $lng ) && ( (float) $lat || (float) $lng ) ) {
			update_post_meta( $id, '_evwr_lat', (float) $lat );
			update_post_meta( $id, '_evwr_lng', (float) $lng );
		} else {
			delete_post_meta( $id, '_evwr_lat' );
			delete_post_meta( $id, '_evwr_lng' );
		}
		return $id;
	}

	/**
	 * Copy one organizer.
	 *
	 * @param \WP_Post $src      Source.
	 * @param int      $existing Existing Eventwright ID (0 = new).
	 * @return int
	 */
	private static function import_organizer( $src, $existing ) {
		$id = self::upsert_post( $src, Post_Types::ORGANIZER, $existing, self::clean_content( $src->post_content ) );
		self::put_meta( $id, '_evwr_phone', self::meta_string( $src->ID, '_OrganizerPhone' ) );
		self::put_meta( $id, '_evwr_website', self::meta_string( $src->ID, '_OrganizerWebsite' ) );
		self::put_meta( $id, '_evwr_email', self::meta_string( $src->ID, '_OrganizerEmail' ) );
		return $id;
	}

	/* ---------------------------------------------------------------------
	 * Step 4: events
	 * ------------------------------------------------------------------- */

	/**
	 * Copy a batch of events.
	 *
	 * @return bool Step finished.
	 */
	private static function step_events() {
		$ids = self::source_ids( self::SRC_EVENT, (int) self::$state['cursor'], self::EVENT_BATCH, true );
		if ( ! $ids ) {
			return true;
		}
		$ctx = self::event_context( $ids );
		foreach ( $ids as $src_id ) {
			try {
				self::import_event( $src_id, $ctx );
			} catch ( \Throwable $e ) {
				self::item_error( __( 'event', 'eventwright' ), $src_id, $e );
			}
			self::$state['cursor'] = $src_id;
			++self::$state['processed'];
			++self::$state['step_done'];
			if ( self::out_of_time() ) {
				return false;
			}
		}
		return count( $ids ) < self::EVENT_BATCH;
	}

	/**
	 * Everything a batch of events needs, fetched with a handful of queries.
	 *
	 * @param int[] $ids Source event IDs.
	 * @return array
	 */
	private static function event_context( array $ids ) {
		self::prime( $ids );
		$venues = array();
		$orgs   = array();
		foreach ( $ids as $id ) {
			foreach ( self::meta_ids( $id, '_EventVenueID' ) as $v ) {
				$venues[] = $v;
			}
			foreach ( self::meta_ids( $id, '_EventOrganizerID' ) as $o ) {
				$orgs[] = $o;
			}
		}
		return array(
			'existing'   => self::post_map( Post_Types::EVENT, $ids ),
			'venues'     => self::post_map( Post_Types::VENUE, array_unique( $venues ) ),
			'organizers' => self::post_map( Post_Types::ORGANIZER, array_unique( $orgs ) ),
			'terms'      => self::source_terms( $ids ),
			'term_map'   => self::term_map(),
			'children'   => self::legacy_children( $ids ),
			'ct1'        => self::ct1_rows( $ids ),
			'occ'        => self::ct1_occurrences( $ids ),
			'rsvp'       => self::rsvp_settings( $ids ),
		);
	}

	/**
	 * Copy one event.
	 *
	 * @param int   $src_id Source ID.
	 * @param array $ctx    Batch context.
	 */
	private static function import_event( $src_id, array $ctx ) {
		$src = get_post( $src_id );
		if ( ! $src ) {
			return;
		}
		$existing = isset( $ctx['existing'][ $src_id ] ) ? (int) $ctx['existing'][ $src_id ] : 0;
		if ( $existing && 'trash' === get_post_status( $existing ) ) {
			self::skip( 'trashed_in_eventwright' );
			return;
		}

		$id = self::upsert_post( $src, Post_Types::EVENT, $existing, self::clean_content( $src->post_content ) );
		self::tally( 'events', $existing ? 'updated' : 'created' );

		// Dates: local wall-clock time in the event's timezone, exactly as TEC stores them.
		$tz      = self::normalize_timezone( self::meta_string( $src_id, '_EventTimezone' ) );
		$all_day = self::truthy( self::meta_string( $src_id, '_EventAllDay' ) );
		$start   = eventwright_sanitize_local_datetime( self::meta_string( $src_id, '_EventStartDate' ) );
		$end     = eventwright_sanitize_local_datetime( self::meta_string( $src_id, '_EventEndDate' ) );
		$ct1     = isset( $ctx['ct1'][ $src_id ] ) ? $ctx['ct1'][ $src_id ] : null;
		if ( ! $start && $ct1 ) {
			$start = eventwright_sanitize_local_datetime( $ct1['start_date'] );
			$end   = eventwright_sanitize_local_datetime( $ct1['end_date'] );
			if ( '' === $tz && ! empty( $ct1['timezone'] ) ) {
				$tz = self::normalize_timezone( $ct1['timezone'] );
			}
		}
		if ( ! $start ) {
			/* translators: %s: event title and ID */
			self::warn( sprintf( __( 'Event %s has no start date. It was imported without a date; add one in Eventwright.', 'eventwright' ), self::label( $src ) ) );
		}
		if ( $start && ( ! $end || $end < $start ) ) {
			$end = $start;
		}
		if ( $all_day && $start ) {
			list( $start, $end ) = self::all_day_range( $start, $end );
		}

		$rec = self::recurrence_for( $src, $start, $end, $all_day, $tz, $ctx );
		if ( $rec['start'] ) {
			$start = $rec['start'];
			$end   = $rec['end'];
		}
		if ( 'single' !== $rec['kind'] ) {
			++self::$state['report']['recurring'][ $rec['kind'] ];
		}

		// Venue (Eventwright keeps one).
		$venue_srcs = self::meta_ids( $src_id, '_EventVenueID' );
		$venue_id   = 0;
		foreach ( $venue_srcs as $v ) {
			if ( isset( $ctx['venues'][ $v ] ) ) {
				$venue_id = (int) $ctx['venues'][ $v ];
				break;
			}
		}
		if ( count( $venue_srcs ) > 1 ) {
			/* translators: %s: event title and ID */
			self::warn( sprintf( __( 'Event %s had more than one venue. Only the first one was kept.', 'eventwright' ), self::label( $src ) ) );
		}
		if ( $venue_srcs && ! $venue_id ) {
			/* translators: %s: event title and ID */
			self::warn( sprintf( __( 'The venue of event %s was not found (it may be in the trash), so the event has no venue.', 'eventwright' ), self::label( $src ) ) );
		}

		// Organizers, in TEC's order.
		$org_ids = array();
		$missing = 0;
		foreach ( self::meta_ids( $src_id, '_EventOrganizerID' ) as $o ) {
			if ( isset( $ctx['organizers'][ $o ] ) ) {
				$org_ids[] = (int) $ctx['organizers'][ $o ];
			} else {
				++$missing;
			}
		}
		if ( $missing ) {
			/* translators: 1: number, 2: event title and ID */
			self::warn( sprintf( _n( '%1$d organizer of event %2$s was not found and was left out.', '%1$d organizers of event %2$s were not found and were left out.', $missing, 'eventwright' ), $missing, self::label( $src ) ) );
		}

		$status_raw = strtolower( self::meta_string( $src_id, '_tribe_events_status' ) );
		$status_map = array(
			'canceled'     => 'cancelled',
			'cancelled'    => 'cancelled',
			'postponed'    => 'postponed',
			'moved-online' => 'moved_online',
			'moved_online' => 'moved_online',
		);
		$status     = isset( $status_map[ $status_raw ] ) ? $status_map[ $status_raw ] : 'scheduled';
		$hidden_raw = get_post_meta( $src_id, '_EventHideFromUpcoming', true );
		$hidden     = metadata_exists( 'post', $src_id, '_EventHideFromUpcoming' ) && ! in_array( strtolower( (string) $hidden_raw ), array( '', '0', 'no', 'false' ), true );

		self::put_meta( $id, '_evwr_start', $start );
		self::put_meta( $id, '_evwr_end', $start ? $end : '' );
		self::put_meta( $id, '_evwr_all_day', $all_day );
		self::put_meta( $id, '_evwr_timezone', $tz );
		self::put_meta( $id, '_evwr_venue_id', $venue_id );
		self::put_meta( $id, '_evwr_organizer_ids', array_values( array_unique( $org_ids ) ) );
		self::put_meta( $id, '_evwr_cost', self::event_cost( $src_id ) );
		self::put_meta( $id, '_evwr_website', self::meta_string( $src_id, '_EventURL' ) );
		self::put_meta( $id, '_evwr_online_url', self::meta_string( $src_id, '_tribe_events_virtual_url' ) );
		update_post_meta( $id, '_evwr_status', $status );
		self::put_meta( $id, '_evwr_recurrence', $rec['json'] );
		self::put_meta( $id, '_evwr_hide_from_lists', $hidden );

		// RSVP: switch on (never off) when TEC had an RSVP ticket.
		if ( isset( $ctx['rsvp'][ $src_id ] ) ) {
			$rsvp = $ctx['rsvp'][ $src_id ];
			update_post_meta( $id, '_evwr_rsvp_enabled', true );
			update_post_meta( $id, '_evwr_rsvp_capacity', (int) $rsvp['capacity'] );
			self::put_meta( $id, '_evwr_rsvp_closes', $rsvp['closes'] );
			if ( $rsvp['zero'] ) {
				/* translators: %s: event title and ID */
				self::warn( sprintf( __( 'The RSVP of event %s had a capacity of 0. Eventwright treats 0 as "no limit"; set a limit if you need one.', 'eventwright' ), self::label( $src ) ) );
			}
			++self::$state['report']['rsvp_events'];
		}

		// Categories and tags.
		$terms = isset( $ctx['terms'][ $src_id ] ) ? $ctx['terms'][ $src_id ] : array();
		$cats  = array();
		foreach ( isset( $terms[ self::SRC_CATEGORY ] ) ? $terms[ self::SRC_CATEGORY ] : array() as $t ) {
			if ( isset( $ctx['term_map'][ $t ] ) ) {
				$cats[] = (int) $ctx['term_map'][ $t ];
			}
		}
		wp_set_object_terms( $id, $cats, Post_Types::CATEGORY, false );
		$tags = isset( $terms['post_tag'] ) ? array_map( 'intval', $terms['post_tag'] ) : array();
		wp_set_object_terms( $id, $tags, 'post_tag', false );

		Occurrences::sync( $id );
	}

	/**
	 * Cost text. Numbers stay numbers; a per-event currency different from the site's is written into the text.
	 *
	 * @param int $src_id Source event.
	 * @return string
	 */
	private static function event_cost( $src_id ) {
		$cost = trim( self::meta_string( $src_id, '_EventCost' ) );
		if ( '' === $cost ) {
			return '';
		}
		$symbol  = trim( self::meta_string( $src_id, '_EventCurrencySymbol' ) );
		$opts    = self::tec_options();
		$default = isset( $opts['defaultCurrencySymbol'] ) && '' !== trim( (string) $opts['defaultCurrencySymbol'] ) ? trim( (string) $opts['defaultCurrencySymbol'] ) : (string) Settings::get( 'currency_symbol' );
		if ( '' === $symbol || $symbol === $default || ! preg_match( '/\d/', $cost ) ) {
			return $cost;
		}
		$suffix = 'suffix' === self::meta_string( $src_id, '_EventCurrencyPosition' );
		return $suffix ? $cost . ' ' . $symbol : $symbol . $cost;
	}

	/**
	 * Start/end of an all-day event as 00:00:00 / 23:59:59, undoing TEC's day cutoff ("multiDayCutoff").
	 *
	 * @param string $start Local start.
	 * @param string $end   Local end.
	 * @return string[]
	 */
	public static function all_day_range( $start, $end ) {
		$sd = substr( $start, 0, 10 );
		$st = substr( $start, 11 );
		$ed = $end ? substr( $end, 0, 10 ) : $sd;
		$et = $end ? substr( $end, 11 ) : '23:59:59';
		if ( $ed > $sd && ( ( '00:00:00' !== $st && $et < $st ) || '00:00:00' === $et ) ) {
			$ed = gmdate( 'Y-m-d', strtotime( $ed . ' 12:00:00 UTC' ) - DAY_IN_SECONDS );
		}
		if ( $ed < $sd ) {
			$ed = $sd;
		}
		return array( $sd . ' 00:00:00', $ed . ' 23:59:59' );
	}

	/**
	 * TEC timezone to Eventwright timezone ('UTC+5.5' becomes '+05:30').
	 *
	 * @param string $tz Raw.
	 * @return string
	 */
	public static function normalize_timezone( $tz ) {
		$tz = trim( (string) $tz );
		if ( '' === $tz ) {
			return '';
		}
		if ( preg_match( '/^UTC([+-])(\d{1,2})(?:\.(\d+))?$/', $tz, $m ) ) {
			$minutes = isset( $m[3] ) ? (int) round( (float) ( '0.' . $m[3] ) * 60 ) : 0;
			$tz      = sprintf( '%s%02d:%02d', $m[1], (int) $m[2], $minutes );
		}
		return eventwright_sanitize_timezone( $tz );
	}

	/**
	 * Remove TEC/Event Tickets blocks (`<!-- wp:tribe/... -->`), self-closing and paired, from post content.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function clean_content( $content ) {
		$content = (string) $content;
		if ( false === strpos( $content, 'wp:tribe/' ) ) {
			return $content;
		}
		$attrs = '(?:\s+\{(?:(?!-->).)*?\})?';
		// Self-closing first, so they cannot be mistaken for openers.
		$content = preg_replace( '#<!--\s+wp:tribe/[a-z0-9_-]+' . $attrs . '\s*/-->#s', '', $content );
		$guard   = 0;
		do {
			$before  = $content;
			$content = preg_replace( '#<!--\s+wp:(tribe/[a-z0-9_-]+)' . $attrs . '\s+-->.*?<!--\s+/wp:\1\s+-->#s', '', $content );
		} while ( null !== $content && $before !== $content && ++$guard < 20 );
		if ( null === $content ) {
			return (string) $before;
		}
		$content = preg_replace( "/\n{3,}/", "\n\n", $content );
		return trim( $content );
	}

	/* ---------------------------------------------------------------------
	 * Recurrence
	 * ------------------------------------------------------------------- */

	/**
	 * Recurrence of a TEC event in Eventwright's format.
	 *
	 * Prefers a real rule: TEC Pro's RRULE is parsed, expanded over the same window and compared to
	 * TEC's actual occurrence list. Only an exact match is stored as a rule; anything else becomes
	 * explicit dates (rdates). Legacy (pre-6) child posts become dates of the parent.
	 *
	 * @param \WP_Post $src     Source event.
	 * @param string   $start   Local start.
	 * @param string   $end     Local end.
	 * @param bool     $all_day All day.
	 * @param string   $tz      Event timezone ('' = site).
	 * @param array    $ctx     Batch context.
	 * @return array { json, kind (single|rule|dates|legacy), start, end } start/end set only when they change.
	 */
	private static function recurrence_for( $src, $start, $end, $all_day, $tz, array $ctx ) {
		$out = array(
			'json'  => '',
			'kind'  => 'single',
			'start' => '',
			'end'   => '',
		);
		if ( ! $start ) {
			return $out;
		}
		$id       = $src->ID;
		$occ      = isset( $ctx['occ'][ $id ] ) ? $ctx['occ'][ $id ] : array();
		$rset     = isset( $ctx['ct1'][ $id ]['rset'] ) ? trim( (string) $ctx['ct1'][ $id ]['rset'] ) : '';
		$children = isset( $ctx['children'][ $id ] ) ? $ctx['children'][ $id ] : array();

		if ( count( $occ ) > 1 || '' !== $rset ) {
			$dates = $occ;
			$kind  = 'dates';
		} elseif ( $children ) {
			$dates = array_merge(
				array(
					array(
						'start' => $start,
						'end'   => $end,
					),
				),
				$children
			);
			$kind  = 'legacy';
		} else {
			$legacy_rule = get_post_meta( $id, '_EventRecurrence', true );
			if ( is_array( $legacy_rule ) && ! empty( $legacy_rule['rules'] ) ) {
				/* translators: %s: event title and ID */
				self::warn( sprintf( __( 'Event %s was a repeating event, but its other dates were not found. Only its first date was imported.', 'eventwright' ), self::label( $src ) ) );
			}
			return $out;
		}

		// Normalise TEC's dates.
		$norm = array();
		foreach ( $dates as $d ) {
			$s = eventwright_sanitize_local_datetime( $d['start'] );
			if ( ! $s ) {
				continue;
			}
			$e = eventwright_sanitize_local_datetime( $d['end'] );
			if ( ! $e || $e < $s ) {
				$e = $s;
			}
			if ( $all_day ) {
				list( $s, $e ) = self::all_day_range( $s, $e );
			}
			$norm[ $s ] = array(
				'start' => $s,
				'end'   => $e,
			);
		}
		ksort( $norm );
		$norm = array_values( $norm );
		if ( count( $norm ) < 2 && '' === $rset ) {
			return $out;
		}

		$parsed = null;
		if ( '' !== $rset ) {
			$parsed = self::parse_rset( $rset, $tz ? $tz : eventwright_site_timezone_string() );
			if ( $norm && 1 === count( $parsed['rrules'] ) && ! $parsed['exrules'] && ! $parsed['unparsed'] ) {
				$duration   = max( 0, strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) );
				$candidates = array_values( array_unique( array_filter( array( $start, $parsed['dtstart'] ) ) ) );
				$last       = end( $norm );
				$window     = substr( $last['start'], 0, 10 );
				foreach ( $candidates as $cand ) {
					if ( $all_day ) {
						$cand = substr( $cand, 0, 10 ) . ' 00:00:00';
					}
					$cand_end = gmdate( 'Y-m-d H:i:s', strtotime( $cand . ' UTC' ) + $duration );
					$rule     = Recurrence::parse_rrule( $parsed['rrules'][0], $cand );
					if ( ! $rule ) {
						break;
					}
					$rule['exdates'] = $parsed['exdates'];
					$rule['rdates']  = array();
					foreach ( $parsed['rdates'] as $rd ) {
						$rule['rdates'][] = array(
							'start' => $rd,
							'end'   => gmdate( 'Y-m-d H:i:s', strtotime( $rd . ' UTC' ) + $duration ),
						);
					}
					$rule     = Recurrence::normalize( $rule );
					$expanded = Recurrence::expand( $cand, $cand_end, $rule, $window );
					if ( self::same_dates( $expanded, $norm, $all_day ) ) {
						return array(
							'json'  => Recurrence::sanitize_json( $rule ),
							'kind'  => 'rule',
							'start' => $cand === $start ? '' : $cand,
							'end'   => $cand === $start ? '' : $cand_end,
						);
					}
				}
			}
		}

		if ( ! $norm ) {
			return $out;
		}

		// Explicit dates. The event keeps its own start when it is one of the dates.
		$first = $norm[0];
		foreach ( $norm as $d ) {
			if ( $d['start'] === $start ) {
				$first = $d;
				break;
			}
		}
		$rdates = array();
		$days   = array( substr( $first['start'], 0, 10 ) => true );
		foreach ( $norm as $d ) {
			if ( $d['start'] === $first['start'] ) {
				continue;
			}
			$rdates[]                            = $d;
			$days[ substr( $d['start'], 0, 10 ) ] = true;
		}
		$exdates = array();
		if ( $parsed ) {
			foreach ( $parsed['exdates'] as $x ) {
				if ( ! isset( $days[ $x ] ) ) {
					$exdates[] = $x;
				}
			}
		}
		if ( count( $rdates ) >= Recurrence::MAX_ROWS ) {
			/* translators: 1: event title and ID, 2: maximum number of dates */
			self::warn( sprintf( __( 'Event %1$s has more dates than Eventwright keeps per event (%2$d). Later dates were left out.', 'eventwright' ), self::label( $src ), Recurrence::MAX_ROWS ) );
		}
		$rule            = Recurrence::empty_rule();
		$rule['rdates']  = $rdates;
		$rule['exdates'] = $exdates;
		$changed         = $first['start'] !== $start;
		return array(
			'json'  => Recurrence::sanitize_json( $rule ),
			'kind'  => $kind,
			'start' => $changed ? $first['start'] : '',
			'end'   => $changed ? $first['end'] : '',
		);
	}

	/**
	 * Whether two occurrence lists are identical (dates only for all-day events).
	 *
	 * @param array $a       List of [start, end].
	 * @param array $b       List of [start, end].
	 * @param bool  $all_day All day.
	 * @return bool
	 */
	private static function same_dates( array $a, array $b, $all_day ) {
		$a = array_values( $a );
		$b = array_values( $b );
		if ( count( $a ) !== count( $b ) ) {
			return false;
		}
		foreach ( $a as $i => $x ) {
			$y = $b[ $i ];
			if ( $all_day ) {
				if ( substr( $x['start'], 0, 10 ) !== substr( $y['start'], 0, 10 ) || substr( $x['end'], 0, 10 ) !== substr( $y['end'], 0, 10 ) ) {
					return false;
				}
			} elseif ( $x['start'] !== $y['start'] || $x['end'] !== $y['end'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Parse TEC Pro's recurrence set text (RFC 5545 lines: DTSTART, RRULE, EXRULE, RDATE, EXDATE).
	 *
	 * @param string $rset     Text.
	 * @param string $event_tz Event timezone (dates are returned as local times in it).
	 * @return array
	 */
	public static function parse_rset( $rset, $event_tz ) {
		$out  = array(
			'dtstart'  => '',
			'rrules'   => array(),
			'exrules'  => 0,
			'rdates'   => array(),
			'exdates'  => array(),
			'unparsed' => 0,
		);
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $rset );
		$text = preg_replace( "/\n[ \t]/", '', $text );
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z-]+)((?:;[^:]*)?):(.+)$/', $line, $m ) ) {
				if ( false !== stripos( $line, 'FREQ=' ) ) {
					$out['rrules'][] = $line;
				} else {
					++$out['unparsed'];
				}
				continue;
			}
			$name    = strtoupper( $m[1] );
			$line_tz = preg_match( '/TZID=([^;]+)/i', $m[2], $t ) ? trim( $t[1], '"' ) : '';
			$values  = explode( ',', $m[3] );
			switch ( $name ) {
				case 'DTSTART':
					$out['dtstart'] = self::ical_to_local( $values[0], $line_tz, $event_tz );
					break;
				case 'RRULE':
					$out['rrules'][] = $m[3];
					break;
				case 'EXRULE':
					++$out['exrules'];
					break;
				case 'RDATE':
				case 'EXDATE':
					foreach ( $values as $v ) {
						$d = self::ical_to_local( $v, $line_tz, $event_tz );
						if ( ! $d ) {
							++$out['unparsed'];
						} elseif ( 'RDATE' === $name ) {
							$out['rdates'][] = $d;
						} else {
							$out['exdates'][] = substr( $d, 0, 10 );
						}
					}
					break;
				case 'DTEND':
				case 'DURATION':
					break;
				default:
					++$out['unparsed'];
			}
		}
		$out['exdates'] = array_values( array_unique( $out['exdates'] ) );
		return $out;
	}

	/**
	 * iCalendar date or date-time to local 'Y-m-d H:i:s' in the event timezone.
	 *
	 * @param string $value    20260105, 20260105T190000 or 20260105T180000Z.
	 * @param string $line_tz  TZID of the line ('' = floating).
	 * @param string $event_tz Event timezone.
	 * @return string '' when not parseable.
	 */
	private static function ical_to_local( $value, $line_tz, $event_tz ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) ) {
			return eventwright_sanitize_local_datetime( $m[1] . '-' . $m[2] . '-' . $m[3] );
		}
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/i', $value, $m ) ) {
			return '';
		}
		$local = eventwright_sanitize_local_datetime( sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ) );
		$from  = '' !== $m[7] ? 'UTC' : $line_tz;
		if ( ! $local || '' === $from || $from === $event_tz ) {
			return $local;
		}
		try {
			$dt = new \DateTime( $local, new \DateTimeZone( $from ) );
			$dt->setTimezone( new \DateTimeZone( $event_tz ) );
			return $dt->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			return $local;
		}
	}

	/* ---------------------------------------------------------------------
	 * Batch data loaders
	 * ------------------------------------------------------------------- */

	/**
	 * Next IDs of a TEC post type in importable statuses.
	 *
	 * @param string $type      Post type.
	 * @param int    $after     Last processed ID.
	 * @param int    $limit     Batch size.
	 * @param bool   $top_level Leave out legacy recurrence children.
	 * @return int[]
	 */
	private static function source_ids( $type, $after, $limit, $top_level ) {
		global $wpdb;
		if ( $top_level ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent AND pp.post_type = %s
					WHERE p.post_type = %s AND pp.ID IS NULL AND p.post_status IN ('publish','future','draft','pending','private')
					AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
					$type,
					$type,
					$after,
					$limit
				)
			);
		} else {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','future','draft','pending','private')
					AND ID > %d ORDER BY ID ASC LIMIT %d",
					$type,
					$after,
					$limit
				)
			);
		}
		return array_map( 'intval', $ids );
	}

	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The loaders below build IN() lists with one placeholder per (absint) ID and pass every value to prepare().

	/**
	 * Map TEC IDs to the Eventwright posts imported from them.
	 *
	 * @param string $dest_type Eventwright post type.
	 * @param int[]  $src_ids   TEC IDs.
	 * @return int[] TEC ID => Eventwright ID.
	 */
	private static function post_map( $dest_type, array $src_ids ) {
		global $wpdb;
		$src_ids = array_values( array_filter( array_map( 'intval', $src_ids ) ) );
		if ( ! $src_ids ) {
			return array();
		}
		$map = array();
		foreach ( array_chunk( $src_ids, 500 ) as $chunk ) {
			$vals = array_map( 'strval', array_map( 'absint', $chunk ) );
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.meta_value AS src, MIN(pm.post_id) AS post_id FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE pm.meta_key = %s AND p.post_type = %s AND pm.meta_value IN (" . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')
					GROUP BY pm.meta_value',
					array_merge( array( self::SOURCE_KEY, $dest_type ), $vals )
				)
			);
			foreach ( (array) $rows as $row ) {
				$map[ (int) $row->src ] = (int) $row->post_id;
			}
		}
		return $map;
	}

	/**
	 * Categories and tags of source events (direct SQL: the TEC taxonomy may not be registered).
	 *
	 * @param int[] $ids Events.
	 * @return array ID => [taxonomy => term IDs].
	 */
	private static function source_terms( array $ids ) {
		global $wpdb;
		$ids  = array_map( 'absint', $ids );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, tt.term_id, tt.taxonomy FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND tt.taxonomy IN (%s, %s)
				ORDER BY tr.object_id ASC, tr.term_order ASC, tt.term_id ASC',
				array_merge( $ids, array( self::SRC_CATEGORY, 'post_tag' ) )
			)
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->object_id ][ $row->taxonomy ][] = (int) $row->term_id;
		}
		return $out;
	}

	/**
	 * Legacy (pre-6 Pro) recurrence children: other dates of a series stored as child posts.
	 *
	 * @param int[] $ids Parent events.
	 * @return array Parent ID => list of [id, start, end].
	 */
	private static function legacy_children( array $ids ) {
		global $wpdb;
		$ids  = array_map( 'absint', $ids );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_type = %s AND post_parent IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")
				AND post_status IN ('publish','future','draft','pending','private') ORDER BY ID ASC",
				array_merge( array( self::SRC_EVENT ), $ids )
			)
		);
		if ( ! $rows ) {
			return array();
		}
		$parent_of = array();
		foreach ( $rows as $row ) {
			$parent_of[ (int) $row->ID ] = (int) $row->post_parent;
		}
		$dates = array();
		foreach ( array_chunk( array_keys( $parent_of ), 1000 ) as $chunk ) {
			$meta = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')
					AND meta_key IN (%s, %s)',
					array_merge( $chunk, array( '_EventStartDate', '_EventEndDate' ) )
				)
			);
			foreach ( (array) $meta as $m ) {
				$dates[ (int) $m->post_id ][ '_EventStartDate' === $m->meta_key ? 'start' : 'end' ] = $m->meta_value;
			}
		}
		$out = array();
		foreach ( $parent_of as $child => $parent ) {
			if ( empty( $dates[ $child ]['start'] ) ) {
				continue;
			}
			$out[ $parent ][] = array(
				'id'    => $child,
				'start' => $dates[ $child ]['start'],
				'end'   => isset( $dates[ $child ]['end'] ) ? $dates[ $child ]['end'] : $dates[ $child ]['start'],
			);
		}
		return $out;
	}

	/**
	 * Rows of `tec_events` for some events.
	 *
	 * @param int[] $ids Events.
	 * @return array post_id => row.
	 */
	private static function ct1_rows( array $ids ) {
		global $wpdb;
		if ( ! self::table_exists( self::events_table() ) ) {
			return array();
		}
		$ids  = array_map( 'absint', $ids );
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::events_table() ), $ids ) ),
			ARRAY_A
		);
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Occurrences from `tec_occurrences` for some events.
	 *
	 * @param int[] $ids Events.
	 * @return array post_id => list of [start, end].
	 */
	private static function ct1_occurrences( array $ids ) {
		global $wpdb;
		if ( ! self::has_custom_tables() ) {
			return array();
		}
		$ids  = array_map( 'absint', $ids );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, start_date, end_date FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY post_id ASC, start_date ASC',
				array_merge( array( self::occurrences_table() ), $ids )
			)
		);
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->post_id ][] = array(
				'start' => (string) $row->start_date,
				'end'   => (string) $row->end_date,
			);
		}
		return $out;
	}

	/**
	 * RSVP settings of events from their Event Tickets RSVP tickets (v1 and v2).
	 *
	 * @param int[] $ids Events.
	 * @return array event ID => [capacity (0 = unlimited), closes, zero].
	 */
	private static function rsvp_settings( array $ids ) {
		global $wpdb;
		$vals    = array_map( 'strval', array_map( 'absint', $ids ) );
		$tickets = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, m.meta_value AS event_id FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_tribe_rsvp_for_event'
				WHERE p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_value IN (" . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')',
				array_merge( array( self::RSVP_V1_TICKET ), $vals )
			)
		);
		$v2      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, m.meta_value AS event_id FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_tec_tickets_commerce_event'
				INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_type'
				WHERE p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft') AND t.meta_value = %s
				AND m.meta_value IN (" . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')',
				array_merge( array( self::TC_TICKET, self::TC_RSVP_TYPE ), $vals )
			)
		);
		$tickets = array_merge( (array) $tickets, (array) $v2 );
		$out     = array();
		foreach ( $tickets as $t ) {
			$event = (int) $t->event_id;
			$tid   = (int) $t->ID;
			$cap   = get_post_meta( $tid, '_tribe_ticket_capacity', true );
			$unl   = ( '' === (string) $cap || (int) $cap < 0 || 'no' === get_post_meta( $tid, '_manage_stock', true ) );
			$date  = (string) get_post_meta( $tid, '_ticket_end_date', true );
			$time  = (string) get_post_meta( $tid, '_ticket_end_time', true );
			$close = '';
			if ( '' !== $date ) {
				$close = strlen( $date ) > 10 ? eventwright_sanitize_local_datetime( $date ) : eventwright_sanitize_local_datetime( $date . ' ' . ( '' !== $time ? $time : '23:59:59' ) );
			}
			if ( ! isset( $out[ $event ] ) ) {
				$out[ $event ] = array(
					'capacity'  => 0,
					'unlimited' => false,
					'closes'    => '',
					'zero'      => false,
				);
			}
			if ( $unl ) {
				$out[ $event ]['unlimited'] = true;
			} else {
				$out[ $event ]['capacity'] += (int) $cap;
			}
			if ( $close > $out[ $event ]['closes'] ) {
				$out[ $event ]['closes'] = $close;
			}
		}
		foreach ( $out as $event => $r ) {
			$out[ $event ]['zero'] = ! $r['unlimited'] && 0 === $r['capacity'];
			if ( $r['unlimited'] ) {
				$out[ $event ]['capacity'] = 0;
			}
		}
		return $out;
	}

	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

	/* ---------------------------------------------------------------------
	 * Steps 5 and 6: RSVP attendees (Event Tickets v1 and v2)
	 * ------------------------------------------------------------------- */

	/**
	 * Copy a batch of RSVP attendees. Seats of one RSVP (same order) become one attendee with guests.
	 *
	 * @param int $version 1 = classic RSVP posts, 2 = Tickets Commerce RSVP.
	 * @return bool Step finished.
	 */
	private static function step_rsvp( $version ) {
		global $wpdb;
		$after = (int) self::$state['cursor'];
		if ( 1 === $version ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') AND ID > %d ORDER BY ID ASC LIMIT %d",
					self::RSVP_V1_ATTENDEE,
					$after,
					self::ATTENDEE_BATCH
				)
			);
		} else {
			$tickets = self::tc_rsvp_ticket_ids();
			if ( ! $tickets ) {
				return true;
			}
			$vals = array_map( 'strval', $tickets );
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One %s placeholder per ticket ID; all values are passed to prepare().
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT a.ID FROM {$wpdb->posts} a INNER JOIN {$wpdb->postmeta} m ON m.post_id = a.ID AND m.meta_key = '_tec_tickets_commerce_ticket'
					WHERE a.post_type = %s AND a.post_status NOT IN ('trash','auto-draft') AND m.meta_value IN (" . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')
					AND a.ID > %d ORDER BY a.ID ASC LIMIT %d',
					array_merge( array( self::TC_ATTENDEE ), $vals, array( $after, self::ATTENDEE_BATCH ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return true;
		}
		self::prime( $ids );

		// Everyone in the same orders, so seats split across batches stay together.
		$orders = array();
		foreach ( $ids as $id ) {
			$o = self::attendee_order( $id, $version );
			if ( '' !== $o ) {
				$orders[ $o ] = true;
			}
		}
		$members = self::order_members( array_map( 'strval', array_keys( $orders ) ), $version, isset( $tickets ) ? $tickets : array() );
		$all     = array_values( array_unique( array_merge( $ids, $members ) ) );
		self::prime( array_diff( $all, $ids ) );

		$groups = array();
		foreach ( $all as $aid ) {
			$groups[ self::attendee_group_key( $aid, $version ) ][] = $aid;
		}
		$in_batch = array_flip( $ids );
		foreach ( $groups as $gids ) {
			sort( $gids );
			if ( ! isset( $in_batch[ $gids[0] ] ) ) {
				continue; // Imported with an earlier batch.
			}
			try {
				self::import_attendee_group( $gids, $version );
			} catch ( \Throwable $e ) {
				self::item_error( __( 'RSVP', 'eventwright' ), $gids[0], $e );
			}
		}
		$count                     = count( $ids );
		self::$state['cursor']     = max( $ids );
		self::$state['processed'] += $count;
		self::$state['step_done'] += $count;
		self::$state['rsvp_seen']  = ( isset( self::$state['rsvp_seen'] ) ? (int) self::$state['rsvp_seen'] : 0 ) + $count;
		return $count < self::ATTENDEE_BATCH;
	}

	/**
	 * Order key of an attendee ('' = none).
	 *
	 * @param int $aid     Attendee.
	 * @param int $version RSVP version.
	 * @return string
	 */
	private static function attendee_order( $aid, $version ) {
		if ( 1 === $version ) {
			return self::meta_string( $aid, '_tribe_rsvp_order' );
		}
		$parent = (int) get_post_field( 'post_parent', $aid );
		return $parent ? (string) $parent : '';
	}

	/**
	 * All attendees belonging to some orders.
	 *
	 * @param string[] $orders  Order keys.
	 * @param int      $version RSVP version.
	 * @param int[]    $tickets RSVP ticket IDs (v2).
	 * @return int[]
	 */
	private static function order_members( array $orders, $version, array $tickets ) {
		global $wpdb;
		if ( ! $orders || ( 2 === $version && ! $tickets ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_chunk( $orders, 200 ) as $chunk ) {
			if ( 1 === $version ) {
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One %s placeholder per order key, all passed to prepare().
				$found = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_tribe_rsvp_order'
						WHERE p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_value IN (" . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')',
						array_merge( array( self::RSVP_V1_ATTENDEE ), $chunk )
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			} else {
				$parents = array_map( 'absint', $chunk );
				$vals    = array_map( 'strval', array_map( 'absint', $tickets ) );
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One placeholder per ID; all values are passed to prepare().
				$found = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT a.ID FROM {$wpdb->posts} a INNER JOIN {$wpdb->postmeta} m ON m.post_id = a.ID AND m.meta_key = '_tec_tickets_commerce_ticket'
						WHERE a.post_type = %s AND a.post_status NOT IN ('trash','auto-draft') AND a.post_parent IN (" . implode( ',', array_fill( 0, count( $parents ), '%d' ) ) . ')
						AND m.meta_value IN (' . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')',
						array_merge( array( self::TC_ATTENDEE ), $parents, $vals )
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
			$ids = array_merge( $ids, array_map( 'intval', $found ) );
		}
		return $ids;
	}

	/**
	 * Grouping key: same order, same event, same answer.
	 *
	 * @param int $aid     Attendee.
	 * @param int $version RSVP version.
	 * @return string
	 */
	private static function attendee_group_key( $aid, $version ) {
		$order = self::attendee_order( $aid, $version );
		if ( '' === $order ) {
			return 'single|' . $aid;
		}
		$data = self::attendee_data( $aid, $version );
		return $order . '|' . $data['event'] . '|' . $data['status'];
	}

	/**
	 * Attendee fields from either RSVP format.
	 *
	 * @param int $aid     Attendee.
	 * @param int $version RSVP version.
	 * @return array
	 */
	private static function attendee_data( $aid, $version ) {
		$first = function ( array $keys, $post_id ) {
			foreach ( $keys as $key ) {
				$v = trim( self::meta_string( $post_id, $key ) );
				if ( '' !== $v ) {
					return $v;
				}
			}
			return '';
		};
		$order = 2 === $version ? (int) get_post_field( 'post_parent', $aid ) : 0;
		if ( 1 === $version ) {
			$event  = (int) self::meta_string( $aid, '_tribe_rsvp_event' );
			$status = self::meta_string( $aid, '_tribe_rsvp_status' );
			$name   = $first( array( '_tribe_rsvp_full_name', '_tribe_tickets_full_name' ), $aid );
			$email  = $first( array( '_tribe_rsvp_email', '_tribe_tickets_email' ), $aid );
		} else {
			$event  = (int) self::meta_string( $aid, '_tec_tickets_commerce_event' );
			$status = self::meta_string( $aid, '_tec_tickets_commerce_rsvp_status' );
			$name   = $first( array( '_tec_tickets_commerce_full_name', '_tribe_rsvp_full_name', '_tribe_tickets_full_name' ), $aid );
			$email  = $first( array( '_tec_tickets_commerce_email', '_tribe_rsvp_email', '_tribe_tickets_email' ), $aid );
			if ( $order && '' === $name ) {
				$name = $first( array( '_tec_tc_order_purchaser_full_name' ), $order );
			}
			if ( $order && '' === $email ) {
				$email = $first( array( '_tec_tc_order_purchaser_email' ), $order );
			}
		}
		if ( '' === $name ) {
			$name = trim( (string) get_post_field( 'post_title', $aid ) );
		}
		return array(
			'event'  => $event,
			'status' => 'no' === strtolower( $status ) ? 'not_going' : 'going',
			'name'   => $name,
			'email'  => sanitize_email( $email ),
			'user'   => (int) self::meta_string( $aid, '_tribe_tickets_attendee_user_id' ),
		);
	}

	/**
	 * Create or update the Eventwright attendee for a group of TEC attendee posts.
	 *
	 * @param int[] $gids    Attendee posts (sorted, first = lead).
	 * @param int   $version RSVP version.
	 * @throws \RuntimeException On failure.
	 */
	private static function import_attendee_group( array $gids, $version ) {
		$lead   = (int) $gids[0];
		$data   = self::attendee_data( $lead, $version );
		$target = self::map_attendee_event( $data['event'] );
		if ( ! $target ) {
			self::skip( 'attendees_no_event', count( $gids ) );
			return;
		}
		$map      = self::post_map( Post_Types::ATTENDEE, array( $lead ) );
		$existing = isset( $map[ $lead ] ) ? (int) $map[ $lead ] : 0;
		$src      = get_post( $lead );
		$postarr  = array(
			'post_type'      => Post_Types::ATTENDEE,
			'post_title'     => '' !== $data['name'] ? $data['name'] : $data['email'],
			'post_status'    => 'publish',
			'post_author'    => $data['user'],
			'post_date'      => $src->post_date,
			'post_date_gmt'  => $src->post_date_gmt,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		);
		if ( $existing ) {
			$postarr['ID']        = $existing;
			$postarr['edit_date'] = true;
			$id                   = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$id = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			throw new \RuntimeException( is_wp_error( $id ) ? esc_html( $id->get_error_message() ) : 'insert failed' );
		}
		$id = (int) $id;
		if ( ! $existing ) {
			update_post_meta( $id, self::SOURCE_KEY, (string) $lead );
		}
		update_post_meta( $id, '_evwr_event_id', (int) $target['event_id'] );
		self::put_meta( $id, '_evwr_occurrence', $target['occurrence'] );
		self::put_meta( $id, '_evwr_email', $data['email'] );
		update_post_meta( $id, '_evwr_guests', max( 1, count( $gids ) ) );
		update_post_meta( $id, '_evwr_status', $data['status'] );
		update_post_meta( $id, '_evwr_source', 'tec_import' );
		if ( ! get_post_meta( $id, '_evwr_token', true ) ) {
			update_post_meta( $id, '_evwr_token', wp_generate_password( 32, false, false ) );
		}
		self::tally( 'attendees', $existing ? 'updated' : 'created' );
		self::$state['report']['attendee_tickets'] += count( $gids );
	}

	/**
	 * Eventwright event (and occurrence) for a TEC attendee's event ID.
	 *
	 * @param int $src_event TEC post ID (may be a legacy child or a Pro provisional occurrence ID).
	 * @return array|null [event_id, occurrence].
	 */
	private static function map_attendee_event( $src_event ) {
		global $wpdb;
		$src_event  = (int) $src_event;
		$occurrence = '';
		if ( ! $src_event ) {
			return null;
		}
		$post = get_post( $src_event );
		if ( ! $post ) {
			$base = (int) apply_filters( 'eventwright_tec_provisional_base', self::PROVISIONAL_BASE );
			if ( $src_event <= $base || ! self::has_custom_tables() ) {
				return null;
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_id, start_date FROM %i WHERE occurrence_id = %d', self::occurrences_table(), $src_event - $base ) );
			if ( ! $row ) {
				return null;
			}
			$src_event  = (int) $row->post_id;
			$occurrence = (string) $row->start_date;
			$post       = get_post( $src_event );
		}
		if ( ! $post || self::SRC_EVENT !== $post->post_type ) {
			return null;
		}
		if ( $post->post_parent && self::SRC_EVENT === get_post_type( $post->post_parent ) ) {
			// Legacy child: its date belongs to the parent series.
			$occurrence = self::meta_string( $post->ID, '_EventStartDate' );
			$src_event  = (int) $post->post_parent;
		}
		$map = self::post_map( Post_Types::EVENT, array( $src_event ) );
		if ( empty( $map[ $src_event ] ) ) {
			return null;
		}
		$event_id   = (int) $map[ $src_event ];
		$occurrence = eventwright_sanitize_local_datetime( $occurrence );
		if ( $occurrence && get_post_meta( $event_id, '_evwr_all_day', true ) ) {
			$occurrence = substr( $occurrence, 0, 10 ) . ' 00:00:00';
		}
		return array(
			'event_id'   => $event_id,
			'occurrence' => $occurrence,
		);
	}

	/* ---------------------------------------------------------------------
	 * Step 7: settings, events page, report
	 * ------------------------------------------------------------------- */

	/**
	 * Copy TEC's URL settings, make sure the events page exists, and file the report.
	 *
	 * @return bool
	 */
	private static function step_finalize() {
		$opts        = self::tec_options();
		$events_slug = isset( $opts['eventsSlug'] ) ? sanitize_title( $opts['eventsSlug'] ) : '';
		$events_slug = '' !== $events_slug ? $events_slug : 'events';
		$single_slug = isset( $opts['singleEventSlug'] ) ? sanitize_title( $opts['singleEventSlug'] ) : '';
		$single_slug = '' !== $single_slug ? $single_slug : 'event';

		$keys = array( 'event_slug', 'category_base', 'tag_base', 'currency', 'currency_symbol' );
		if ( false === get_option( self::BACKUP_OPTION ) ) {
			add_option( self::BACKUP_OPTION, array_intersect_key( Settings::all(), array_flip( $keys ) ), '', false );
		}
		$update = array(
			'event_slug'    => $single_slug,
			'category_base' => $events_slug . '/category',
			'tag_base'      => $events_slug . '/tag',
		);
		if ( ! empty( $opts['defaultCurrencySymbol'] ) ) {
			$update['currency_symbol'] = mb_substr( sanitize_text_field( (string) $opts['defaultCurrencySymbol'] ), 0, 5 );
		}
		if ( ! empty( $opts['defaultCurrencyCode'] ) ) {
			$code = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $opts['defaultCurrencyCode'] ) );
			if ( 3 === strlen( $code ) ) {
				$update['currency'] = $code;
			}
		}
		Settings::update( $update );
		$page_id = self::ensure_events_page( $events_slug );
		update_option( 'evwr_flush_rewrites', 1 );

		$t = self::$state['totals'];
		self::skip( 'events_trash', isset( $t['events_trash'] ) ? (int) $t['events_trash'] : 0 );
		self::skip( 'paid_attendees', isset( $t['paid_attendees'] ) ? (int) $t['paid_attendees'] : 0 );
		self::skip( 'series_posts', isset( $t['series_posts'] ) ? (int) $t['series_posts'] : 0 );
		self::skip( 'comments', isset( $t['comments'] ) ? (int) $t['comments'] : 0 );
		self::$state['report']['settings'] = array(
			'events_slug'    => $events_slug,
			'event_slug'     => $single_slug,
			'events_page_id' => $page_id,
		);
		++self::$state['processed'];
		return true;
	}

	/**
	 * Make sure the Events page exists at /<eventsSlug>/ and shows the calendar.
	 *
	 * @param string $slug Wanted slug.
	 * @return int Page ID.
	 */
	private static function ensure_events_page( $slug ) {
		$page_id = (int) Settings::get( 'events_page_id' );
		$page    = $page_id ? get_post( $page_id ) : null;
		if ( $page && ( 'page' !== $page->post_type || 'trash' === $page->post_status ) ) {
			$page = null;
		}
		// A page that already owns the old address and shows a calendar wins.
		$other_id = self::page_by_slug( $slug );
		$other    = $other_id ? get_post( $other_id ) : null;
		if ( $other && ( ! $page || (int) $other->ID !== (int) $page->ID ) && self::page_has_calendar( $other ) ) {
			$page = $other;
			Settings::update( array( 'events_page_id' => (int) $page->ID ) );
		}
		if ( ! $page ) {
			$new = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_title'   => __( 'Events', 'eventwright' ),
						'post_name'    => $slug,
						'post_content' => self::calendar_shortcode(),
					)
				),
				true
			);
			if ( is_wp_error( $new ) || ! $new ) {
				self::warn( __( 'The calendar page could not be created. Create a page with the [eventwright_calendar] shortcode and choose it in Eventwright settings.', 'eventwright' ) );
				return 0;
			}
			update_post_meta( (int) $new, '_evwr_created_by_import', 1 );
			$page = get_post( $new );
			Settings::update( array( 'events_page_id' => (int) $page->ID ) );
		}
		if ( ! self::page_has_calendar( $page ) ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $page->ID,
						'post_content' => rtrim( $page->post_content ) . "\n\n" . self::calendar_shortcode(),
					)
				)
			);
		}
		$page = get_post( $page->ID );
		if ( $page->post_name !== $slug ) {
			$other_id = self::page_by_slug( $slug );
			if ( $other_id && (int) $other_id !== (int) $page->ID ) {
				self::warn(
					sprintf(
						/* translators: 1: other page title, 2: slug, 3: calendar page URL */
						__( 'The page "%1$s" already uses the address /%2$s/, so the calendar page is at %3$s. Rename or delete that page so old links reach the calendar.', 'eventwright' ),
						get_the_title( $other_id ),
						$slug,
						get_permalink( $page )
					)
				);
			} elseif ( $page->post_parent ) {
				/* translators: 1: slug, 2: calendar page URL */
				self::warn( sprintf( __( 'The calendar page sits under another page (%2$s), so /%1$s/ does not reach it. Move it to the top level.', 'eventwright' ), $slug, get_permalink( $page ) ) );
			} else {
				wp_update_post(
					array(
						'ID'        => $page->ID,
						'post_name' => $slug,
					)
				);
				if ( get_post_field( 'post_name', $page->ID ) !== $slug ) {
					/* translators: %s: slug */
					self::warn( sprintf( __( 'The calendar page could not take the address /%s/. Another item already uses it.', 'eventwright' ), $slug ) );
				}
			}
		}
		if ( 'publish' !== get_post_status( $page->ID ) ) {
			self::warn( __( 'The calendar page is not published yet. Publish it so visitors can see your events.', 'eventwright' ) );
		}
		return (int) $page->ID;
	}

	/**
	 * Top-level page with a slug.
	 *
	 * @param string $slug Slug.
	 * @return int
	 */
	private static function page_by_slug( $slug ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_name = %s AND post_parent = 0
				AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY ID ASC LIMIT 1",
				$slug
			)
		);
	}

	/**
	 * Whether a page already shows a calendar (ours, or TEC's shortcode that Eventwright understands).
	 *
	 * @param \WP_Post $page Page.
	 * @return bool
	 */
	private static function page_has_calendar( $page ) {
		$c = (string) $page->post_content;
		return false !== strpos( $c, 'eventwright_calendar' ) || false !== strpos( $c, 'wp:eventwright/calendar' ) || (bool) preg_match( '/\[tribe_events[\s\]]/', $c );
	}

	/**
	 * Shortcode block for the calendar.
	 *
	 * @return string
	 */
	private static function calendar_shortcode() {
		return "<!-- wp:shortcode -->\n[eventwright_calendar]\n<!-- /wp:shortcode -->";
	}

	/* ---------------------------------------------------------------------
	 * Undo
	 * ------------------------------------------------------------------- */

	/**
	 * Number of posts created by imports that still exist.
	 *
	 * @return int
	 */
	public static function count_imported() {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				WHERE p.post_type IN (%s, %s, %s, %s)",
				self::SOURCE_KEY,
				Post_Types::ATTENDEE,
				Post_Types::EVENT,
				Post_Types::VENUE,
				Post_Types::ORGANIZER
			)
		);
	}

	/**
	 * Delete (force) one batch of imported items. Only posts and terms carrying the import keys are touched.
	 *
	 * @param int $limit Posts per batch.
	 * @return array { deleted, remaining, done, busy? }
	 */
	public static function undo( $limit = self::UNDO_BATCH ) {
		global $wpdb;
		if ( ! self::lock() ) {
			return array(
				'busy'      => true,
				'deleted'   => 0,
				'remaining' => self::count_imported(),
				'done'      => false,
			);
		}
		delete_option( self::STATE_OPTION ); // Cancels an unfinished import.
		$deleted = 0;
		wp_defer_term_counting( true );
		try {
			foreach ( array( Post_Types::ATTENDEE, Post_Types::EVENT, Post_Types::VENUE, Post_Types::ORGANIZER ) as $type ) {
				$left = (int) $limit - $deleted;
				if ( $left <= 0 ) {
					break;
				}
				$ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
						WHERE p.post_type = %s ORDER BY p.ID ASC LIMIT %d",
						self::SOURCE_KEY,
						$type,
						$left
					)
				);
				foreach ( $ids as $id ) {
					$id = (int) $id;
					if ( Post_Types::EVENT === $type ) {
						$wpdb->delete( Occurrences::table(), array( 'event_id' => $id ), array( '%d' ) );
					}
					wp_delete_post( $id, true );
					++$deleted;
				}
			}
			$remaining = self::count_imported();
			if ( 0 === $remaining ) {
				self::undo_terms();
				self::undo_finish();
			}
		} finally {
			wp_defer_term_counting( false );
			self::unlock();
		}
		wp_cache_set( 'last_changed', microtime(), 'eventwright' );
		return array(
			'deleted'   => $deleted,
			'remaining' => $remaining,
			'done'      => 0 === $remaining,
		);
	}

	/**
	 * Run undo until everything is gone (WP-CLI and tests).
	 *
	 * @return int Posts deleted.
	 */
	public static function undo_all() {
		$total = 0;
		$guard = 0;
		do {
			$r      = self::undo();
			$total += $r['deleted'];
			self::free_memory();
		} while ( empty( $r['done'] ) && empty( $r['busy'] ) && $guard++ < 100000 );
		return $total;
	}

	/**
	 * Delete imported categories (adopted ones only lose the import marker).
	 */
	private static function undo_terms() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tm.term_id, a.meta_value AS adopted FROM {$wpdb->termmeta} tm
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = %s
				LEFT JOIN {$wpdb->termmeta} a ON a.term_id = tm.term_id AND a.meta_key = %s
				WHERE tm.meta_key = %s",
				Post_Types::CATEGORY,
				self::ADOPTED_KEY,
				self::TERM_KEY
			)
		);
		foreach ( (array) $rows as $row ) {
			if ( $row->adopted ) {
				delete_term_meta( (int) $row->term_id, self::TERM_KEY );
				delete_term_meta( (int) $row->term_id, self::ADOPTED_KEY );
			} else {
				wp_delete_term( (int) $row->term_id, Post_Types::CATEGORY );
			}
		}
	}

	/**
	 * Restore the settings the import changed and forget the import.
	 */
	private static function undo_finish() {
		$backup = get_option( self::BACKUP_OPTION );
		if ( is_array( $backup ) && $backup ) {
			Settings::update( $backup );
		}
		delete_option( self::BACKUP_OPTION );
		delete_option( self::REPORT_OPTION );
		delete_option( self::STATE_OPTION );
		delete_transient( self::DETECT_TRANSIENT );
		update_option( 'evwr_flush_rewrites', 1 );
	}

	/* ---------------------------------------------------------------------
	 * Small helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Create or update the Eventwright copy of a TEC post.
	 *
	 * @param \WP_Post $src       Source.
	 * @param string   $dest_type Eventwright post type.
	 * @param int      $existing  Existing copy (0 = new).
	 * @param string   $content   Post content to store.
	 * @return int
	 * @throws \RuntimeException On failure.
	 */
	private static function upsert_post( $src, $dest_type, $existing, $content ) {
		$postarr = array(
			'post_type'      => $dest_type,
			'post_title'     => $src->post_title,
			'post_content'   => $content,
			'post_excerpt'   => $src->post_excerpt,
			'post_status'    => $src->post_status,
			'post_author'    => (int) $src->post_author,
			'post_date'      => $src->post_date,
			'post_date_gmt'  => $src->post_date_gmt,
			'post_name'      => $src->post_name,
			'post_password'  => $src->post_password,
			'comment_status' => $src->comment_status,
			'ping_status'    => $src->ping_status,
			'menu_order'     => (int) $src->menu_order,
			'post_parent'    => 0,
		);
		if ( $existing ) {
			$postarr['ID']        = (int) $existing;
			$postarr['edit_date'] = true;
			$id                   = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$id = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( esc_html( $id->get_error_message() ) );
		}
		$id = (int) $id;
		if ( ! $id ) {
			throw new \RuntimeException( 'insert failed' );
		}
		if ( ! $existing ) {
			update_post_meta( $id, self::SOURCE_KEY, (string) $src->ID );
		}
		self::ensure_slug( $id, $src, $dest_type );

		$thumb = (int) get_post_meta( $src->ID, '_thumbnail_id', true );
		if ( $thumb ) {
			update_post_meta( $id, '_thumbnail_id', $thumb );
		} else {
			delete_post_meta( $id, '_thumbnail_id' );
		}
		// Old slugs keep redirecting.
		$have = get_post_meta( $id, '_wp_old_slug' );
		foreach ( get_post_meta( $src->ID, '_wp_old_slug' ) as $old ) {
			if ( ! in_array( $old, $have, true ) ) {
				add_post_meta( $id, '_wp_old_slug', wp_slash( $old ) );
			}
		}
		return $id;
	}

	/**
	 * Keep `post_name` identical to TEC's, so /event/<name>/ keeps working.
	 *
	 * @param int      $id        New post.
	 * @param \WP_Post $src       Source.
	 * @param string   $dest_type Post type.
	 */
	private static function ensure_slug( $id, $src, $dest_type ) {
		global $wpdb;
		$want = (string) $src->post_name;
		if ( '' === $want || get_post_field( 'post_name', $id ) === $want ) {
			return;
		}
		$taken = $wpdb->get_var(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND ID <> %d LIMIT 1", $want, $dest_type, $id )
		);
		if ( $taken ) {
			self::warn(
				/* translators: 1: item title and ID, 2: slug */
				sprintf( __( '%1$s could not keep its address name "%2$s" because another Eventwright item already uses it.', 'eventwright' ), self::label( $src ), $want )
			);
			return;
		}
		$wpdb->update( $wpdb->posts, array( 'post_name' => $want ), array( 'ID' => $id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $id );
	}

	/**
	 * Write meta, or delete it when the value is empty.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Key.
	 * @param mixed  $value   Value.
	 */
	private static function put_meta( $post_id, $key, $value ) {
		if ( null === $value || '' === $value || false === $value || 0 === $value || array() === $value ) {
			delete_post_meta( $post_id, $key );
			return;
		}
		update_post_meta( $post_id, $key, wp_slash( $value ) );
	}

	/**
	 * Single meta value as a string (arrays from very old TEC data are flattened).
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Key.
	 * @return string
	 */
	private static function meta_string( $post_id, $key ) {
		$v = get_post_meta( $post_id, $key, true );
		if ( is_array( $v ) ) {
			$v = end( $v );
		}
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * All IDs stored in a multi-row meta key, in order.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Key.
	 * @return int[]
	 */
	private static function meta_ids( $post_id, $key ) {
		$out = array();
		foreach ( (array) get_post_meta( $post_id, $key ) as $v ) {
			foreach ( (array) $v as $one ) {
				$one = absint( $one );
				if ( $one && ! in_array( $one, $out, true ) ) {
					$out[] = $one;
				}
			}
		}
		return $out;
	}

	/**
	 * TEC truthy values ('yes', '1', 'true').
	 *
	 * @param string $v Value.
	 * @return bool
	 */
	private static function truthy( $v ) {
		return in_array( strtolower( trim( (string) $v ) ), array( 'yes', '1', 'true', 'on' ), true );
	}

	/**
	 * Load posts and their meta for a list of IDs in two queries.
	 *
	 * @param int[] $ids Posts.
	 */
	private static function prime( array $ids ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return;
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		} else {
			update_meta_cache( 'post', $ids );
		}
	}

	/**
	 * Register `wp eventwright import-tec` (only under WP-CLI).
	 */
	public static function register_cli() {
		if ( self::$cli_registered || ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) || ! class_exists( __NAMESPACE__ . '\\CLI_Command' ) ) {
			return;
		}
		self::$cli_registered = true;
		\WP_CLI::add_command( 'eventwright import-tec', __NAMESPACE__ . '\\CLI_Command' );
	}
}
