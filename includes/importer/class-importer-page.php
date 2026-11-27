<?php
/**
 * Admin screen for the import from The Events Calendar, the admin notice and the WP-CLI command.
 *
 * @package Eventwright
 */

namespace Eventwright\Importer;

use Eventwright\Post_Types;

defined( 'ABSPATH' ) || exit;

/**
 * Events → Import screen.
 */
class Page {

	const SLUG         = 'eventwright-import';
	const NONCE        = 'evwr_tec_import';
	const DISMISS_META = 'evwr_tec_notice_dismissed';
	const HANDLE       = 'eventwright-importer';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Whether init() ran.
	 *
	 * @var bool
	 */
	private static $started = false;

	/**
	 * Cached "show the notice" answer for this request.
	 *
	 * @var bool|null
	 */
	private static $show_notice = null;

	/**
	 * Hook up (admin only).
	 */
	public static function init() {
		if ( self::$started ) {
			return;
		}
		self::$started = true;
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'wp_ajax_evwr_tec_import', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_evwr_tec_dismiss', array( __CLASS__, 'ajax_dismiss' ) );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => Post_Types::EVENT,
					'page'      => self::SLUG,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Submenu under Events.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . Post_Types::EVENT,
			__( 'Import from The Events Calendar', 'eventwright' ),
			__( 'Import', 'eventwright' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Script and styles on the screen (and where the notice shows).
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public static function assets( $hook_suffix ) {
		$on_page = self::$hook && $hook_suffix === self::$hook;
		if ( ! $on_page && ! self::should_show_notice() ) {
			return;
		}
		$version = defined( 'EVWR_VERSION' ) ? EVWR_VERSION : '1.0.0';
		wp_enqueue_style( self::HANDLE, EVWR_URL . 'assets/css/importer.css', array(), $version );
		wp_enqueue_script( self::HANDLE, EVWR_URL . 'assets/js/importer.js', array( 'wp-i18n' ), $version, true );
		wp_set_script_translations( self::HANDLE, 'eventwright', EVWR_DIR . 'languages' );
		wp_localize_script(
			self::HANDLE,
			'eventwrightImporter',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'pageUrl' => self::url(),
			)
		);
	}

	/**
	 * Whether to show the "Found N events" notice on this screen.
	 *
	 * @return bool
	 */
	public static function should_show_notice() {
		if ( null !== self::$show_notice ) {
			return self::$show_notice;
		}
		self::$show_notice = false;
		if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}
		$is_events = Post_Types::EVENT === $screen->post_type && ( ! self::$hook || $screen->id !== self::$hook );
		// Only on Eventwright's own Events screens: never on the Dashboard, the Plugins list or other pages.
		if ( ! $is_events ) {
			return false;
		}
		if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) || TEC::get_report() || TEC::count_imported() ) {
			return false;
		}
		$found             = TEC::detect();
		self::$show_notice = ! empty( $found['events'] );
		return self::$show_notice;
	}

	/**
	 * Dismissible notice on the Events screens.
	 */
	public static function notice() {
		if ( ! self::should_show_notice() ) {
			return;
		}
		$found = TEC::detect();
		$count = (int) $found['events'];
		printf(
			'<div class="notice notice-info is-dismissible evw-tec-notice"><p><strong>%1$s</strong></p><p><a class="button button-primary" href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of events */
					_n( 'Found %s event from The Events Calendar. Import it in one click.', 'Found %s events from The Events Calendar. Import them in one click.', $count, 'eventwright' ),
					number_format_i18n( $count )
				)
			),
			esc_url( self::url() ),
			esc_html__( 'Import now', 'eventwright' )
		);
	}

	/**
	 * Batch endpoint: start, step, undo.
	 */
	public static function ajax() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page and try again.', 'eventwright' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do this.', 'eventwright' ) ), 403 );
		}
		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		if ( ! in_array( $task, array( 'start', 'step', 'undo' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown request.', 'eventwright' ) ), 400 );
		}
		$data  = null;
		$error = '';
		try {
			if ( 'start' === $task ) {
				$data = TEC::start();
			} elseif ( 'step' === $task ) {
				$data = TEC::run_batch();
			} else {
				$data = TEC::undo();
			}
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
		}
		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ), 500 );
		}
		wp_send_json_success( $data );
	}

	/**
	 * Remember that the notice was dismissed.
	 */
	public static function ajax_dismiss() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_send_json_success();
	}

	/**
	 * The screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'eventwright' ) );
		}
		$found    = TEC::detect( true );
		$report   = TEC::get_report();
		$state    = TEC::get_state();
		$imported = TEC::count_imported();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display flags after a redirect, no action taken.
		$just_done   = isset( $_GET['evwr_done'] );
		$just_undone = isset( $_GET['evwr_undone'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap evw-importer">
			<h1><?php esc_html_e( 'Import events', 'eventwright' ); ?></h1>

			<?php if ( $just_undone && ! $imported ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'The import was undone. Everything it created has been removed. The data of The Events Calendar was never changed.', 'eventwright' ); ?></p></div>
			<?php endif; ?>

			<?php
			if ( $report ) {
				self::render_report( $report, $just_done );
			}
			?>

			<?php if ( $state && 'running' === $state['status'] ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'An import did not finish. Click "Import everything" to run it again. Nothing will be duplicated.', 'eventwright' ); ?></p></div>
			<?php endif; ?>

			<div class="evw-importer__card">
				<h2><?php esc_html_e( 'Import from The Events Calendar', 'eventwright' ); ?></h2>
				<h3><?php esc_html_e( 'What we found', 'eventwright' ); ?></h3>
				<?php self::render_summary( $found ); ?>

				<p class="evw-importer__actions">
					<button type="button" class="button button-primary button-hero" id="evw-import-start" <?php disabled( empty( $found['found'] ) ); ?>>
						<?php echo $report ? esc_html__( 'Import everything again', 'eventwright' ) : esc_html__( 'Import everything', 'eventwright' ); ?>
					</button>
				</p>
				<p class="description"><?php esc_html_e( 'Safe to run more than once: items you already imported are updated, never duplicated. The data of The Events Calendar is only read, never changed or deleted.', 'eventwright' ); ?></p>

				<div id="evw-import-progress" class="evw-importer__progress" hidden>
					<div class="evw-importer__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
					<p class="evw-importer__status" aria-live="polite"></p>
				</div>
				<div id="evw-import-error" class="notice notice-error inline" hidden>
					<p class="evw-importer__error-text"></p>
					<p><button type="button" class="button" id="evw-import-retry"><?php esc_html_e( 'Try again', 'eventwright' ); ?></button></p>
				</div>
			</div>

			<?php if ( $imported ) : ?>
				<div class="evw-importer__card evw-importer__undo">
					<h2><?php esc_html_e( 'Undo the import', 'eventwright' ); ?></h2>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of items */
								_n( 'Deletes the %s item this import created in Eventwright (events, venues, organizers and RSVPs), and the imported categories. Changes you made to them since are lost. The Events Calendar is not touched.', 'Deletes the %s items this import created in Eventwright (events, venues, organizers and RSVPs), and the imported categories. Changes you made to them since are lost. The Events Calendar is not touched.', $imported, 'eventwright' ),
								number_format_i18n( $imported )
							)
						);
						?>
					</p>
					<p><button type="button" class="button button-secondary evw-importer__undo-button" id="evw-import-undo"><?php esc_html_e( 'Undo import', 'eventwright' ); ?></button></p>
				</div>
			<?php endif; ?>

			<?php
			if ( class_exists( __NAMESPACE__ . '\ICS_Page' ) ) {
				ICS_Page::render_card();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Plain-words list of what was found.
	 *
	 * @param array $f Detection result.
	 */
	private static function render_summary( array $f ) {
		if ( empty( $f['found'] ) ) {
			echo '<p>' . esc_html__( 'We did not find any events, venues, organizers or categories from The Events Calendar on this site.', 'eventwright' ) . '</p>';
			return;
		}
		$items = array();
		if ( $f['events'] ) {
			/* translators: %s: number */
			$text = sprintf( _n( '%s event', '%s events', $f['events'], 'eventwright' ), number_format_i18n( $f['events'] ) );
			if ( $f['recurring'] ) {
				/* translators: 1: "12 events", 2: number of repeating events */
				$text = sprintf( _n( '%1$s, including %2$s that repeats', '%1$s, including %2$s that repeat', $f['recurring'], 'eventwright' ), $text, number_format_i18n( $f['recurring'] ) );
			}
			$items[] = $text;
		}
		if ( $f['venues'] ) {
			/* translators: %s: number */
			$items[] = sprintf( _n( '%s venue', '%s venues', $f['venues'], 'eventwright' ), number_format_i18n( $f['venues'] ) );
		}
		if ( $f['organizers'] ) {
			/* translators: %s: number */
			$items[] = sprintf( _n( '%s organizer', '%s organizers', $f['organizers'], 'eventwright' ), number_format_i18n( $f['organizers'] ) );
		}
		if ( $f['categories'] ) {
			/* translators: %s: number */
			$items[] = sprintf( _n( '%s category', '%s categories', $f['categories'], 'eventwright' ), number_format_i18n( $f['categories'] ) );
		}
		if ( $f['tags'] ) {
			/* translators: %s: number */
			$items[] = sprintf( _n( '%s tag (tags are shared with posts and stay as they are)', '%s tags (tags are shared with posts and stay as they are)', $f['tags'], 'eventwright' ), number_format_i18n( $f['tags'] ) );
		}
		if ( $f['rsvp_attendees'] ) {
			/* translators: %s: number */
			$items[] = sprintf( _n( '%s RSVP seat from Event Tickets, with names and emails', '%s RSVP seats from Event Tickets, with names and emails', $f['rsvp_attendees'], 'eventwright' ), number_format_i18n( $f['rsvp_attendees'] ) );
		}
		echo '<p>' . esc_html__( 'Eventwright will copy:', 'eventwright' ) . '</p><ul class="evw-importer__list">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';

		$notes = array();
		if ( $f['paid_attendees'] ) {
			/* translators: %s: number */
			$notes[] = sprintf( _n( '%s paid-ticket attendee was found. Paid tickets are not moved in this version; the orders stay in Event Tickets.', '%s paid-ticket attendees were found. Paid tickets are not moved in this version; the orders stay in Event Tickets.', $f['paid_attendees'], 'eventwright' ), number_format_i18n( $f['paid_attendees'] ) );
		}
		if ( $f['events_trash'] ) {
			/* translators: %s: number */
			$notes[] = sprintf( _n( '%s event in the trash will be skipped.', '%s events in the trash will be skipped.', $f['events_trash'], 'eventwright' ), number_format_i18n( $f['events_trash'] ) );
		}
		$notes[] = $f['tec_active']
			? __( 'The Events Calendar is active. That is fine: the import only reads its data. Deactivate it after checking the result.', 'eventwright' )
			: __( 'The Events Calendar is deactivated. That is fine: its data is still in your database and can be imported.', 'eventwright' );
		echo '<ul class="evw-importer__notes">';
		foreach ( $notes as $note ) {
			echo '<li>' . esc_html( $note ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Final report and "What next".
	 *
	 * @param array $r         Report.
	 * @param bool  $just_done Shown right after the import.
	 */
	private static function render_report( array $r, $just_done ) {
		$c        = $r['counts'];
		$settings = isset( $r['settings'] ) ? $r['settings'] : array();
		$moved    = array();
		$map      = array(
			/* translators: %s: number */
			'events'     => _n_noop( '%s event', '%s events', 'eventwright' ),
			/* translators: %s: number */
			'venues'     => _n_noop( '%s venue', '%s venues', 'eventwright' ),
			/* translators: %s: number */
			'organizers' => _n_noop( '%s organizer', '%s organizers', 'eventwright' ),
			/* translators: %s: number */
			'categories' => _n_noop( '%s category', '%s categories', 'eventwright' ),
			/* translators: %s: number */
			'attendees'  => _n_noop( '%s RSVP', '%s RSVPs', 'eventwright' ),
		);
		foreach ( $map as $key => $noop ) {
			$n = (int) $c[ $key ]['created'] + (int) $c[ $key ]['updated'];
			if ( $n ) {
				$moved[] = sprintf( translate_nooped_plural( $noop, $n, 'eventwright' ), number_format_i18n( $n ) );
			}
		}
		$when = $r['finished'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r['finished'] ) : '';
		?>
		<div class="evw-importer__card evw-importer__report<?php echo $just_done ? ' is-fresh' : ''; ?>">
			<h2><?php echo $just_done ? esc_html__( 'Import finished', 'eventwright' ) : esc_html__( 'Last import', 'eventwright' ); ?></h2>
			<?php if ( $when ) : ?>
				<p class="description"><?php echo esc_html( $when ); ?></p>
			<?php endif; ?>
			<p>
				<?php
				echo esc_html(
					$moved
						/* translators: %s: list like "12 events, 3 venues and 2 organizers" */
						? sprintf( __( 'Copied %s.', 'eventwright' ), wp_sprintf_l( '%l', $moved ) )
						: __( 'Nothing needed copying.', 'eventwright' )
				);
				?>
			</p>
			<ul class="evw-importer__list">
				<?php
				$new     = 0;
				$updated = 0;
				foreach ( $c as $pair ) {
					$new     += (int) $pair['created'];
					$updated += (int) $pair['updated'];
				}
				/* translators: 1: number of new items, 2: number of updated items */
				echo '<li>' . esc_html( sprintf( __( '%1$s new, %2$s updated from an earlier import.', 'eventwright' ), number_format_i18n( $new ), number_format_i18n( $updated ) ) ) . '</li>';
				$rec = $r['recurring'];
				if ( $rec['rule'] ) {
					/* translators: %s: number */
					echo '<li>' . esc_html( sprintf( _n( '%s repeating event keeps its repeat rule.', '%s repeating events keep their repeat rule.', $rec['rule'], 'eventwright' ), number_format_i18n( $rec['rule'] ) ) ) . '</li>';
				}
				if ( $rec['dates'] + $rec['legacy'] ) {
					$n = $rec['dates'] + $rec['legacy'];
					/* translators: %s: number */
					echo '<li>' . esc_html( sprintf( _n( '%s repeating event was copied as its list of dates (its rule could not be copied exactly). Add a repeat rule if it should go on.', '%s repeating events were copied as their list of dates (their rules could not be copied exactly). Add a repeat rule if they should go on.', $n, 'eventwright' ), number_format_i18n( $n ) ) ) . '</li>';
				}
				if ( $r['rsvp_events'] ) {
					/* translators: 1: number of events, 2: number of seats */
					echo '<li>' . esc_html( sprintf( _n( 'RSVP is switched on for %1$s event; %2$s RSVP seats were copied.', 'RSVP is switched on for %1$s events; %2$s RSVP seats were copied.', $r['rsvp_events'], 'eventwright' ), number_format_i18n( $r['rsvp_events'] ), number_format_i18n( $r['attendee_tickets'] ) ) ) . '</li>';
				}
				?>
			</ul>

			<?php if ( ! empty( $r['skipped'] ) ) : ?>
				<h3><?php esc_html_e( 'Not imported', 'eventwright' ); ?></h3>
				<ul class="evw-importer__list">
					<?php
					foreach ( $r['skipped'] as $reason => $n ) {
						echo '<li>' . esc_html( self::skip_text( $reason, (int) $n ) ) . '</li>';
					}
					?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $r['warnings'] ) ) : ?>
				<h3><?php esc_html_e( 'Worth a look', 'eventwright' ); ?></h3>
				<ul class="evw-importer__list evw-importer__warnings">
					<?php
					foreach ( $r['warnings'] as $warning ) {
						echo '<li>' . esc_html( $warning ) . '</li>';
					}
					if ( ! empty( $r['warnings_more'] ) ) {
						/* translators: %s: number */
						echo '<li>' . esc_html( sprintf( __( '…and %s more.', 'eventwright' ), number_format_i18n( $r['warnings_more'] ) ) ) . '</li>';
					}
					?>
				</ul>
			<?php endif; ?>

			<h3><?php esc_html_e( 'What next', 'eventwright' ); ?></h3>
			<?php
			$events_slug = isset( $settings['events_slug'] ) ? $settings['events_slug'] : 'events';
			$event_slug  = isset( $settings['event_slug'] ) ? $settings['event_slug'] : 'event';
			$page_id     = isset( $settings['events_page_id'] ) ? (int) $settings['events_page_id'] : 0;
			?>
			<ol class="evw-importer__next">
				<li>
					<?php
					printf(
						/* translators: %s: link to the events list */
						esc_html__( 'Check a few events: open %s and compare two or three with the originals (dates, venue, RSVPs).', 'eventwright' ),
						'<a href="' . esc_url( admin_url( 'edit.php?post_type=' . Post_Types::EVENT ) ) . '">' . esc_html__( 'your events', 'eventwright' ) . '</a>'
					);
					?>
				</li>
				<li>
					<?php
					printf(
						/* translators: %s: link to the Plugins screen */
						esc_html__( 'Deactivate The Events Calendar (and Event Tickets, if you only used it for RSVPs) on the %s screen. Its data stays in the database, so you can switch back at any time.', 'eventwright' ),
						'<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Plugins', 'eventwright' ) . '</a>'
					);
					?>
				</li>
				<li>
					<?php
					printf(
						/* translators: 1: events address like /events/, 2: single event address like /event/<name>/ */
						esc_html__( 'Your old links (%1$s, %2$s) now open in Eventwright.', 'eventwright' ),
						'<code>/' . esc_html( $events_slug ) . '/</code>',
						'<code>/' . esc_html( $event_slug ) . '/&lt;name&gt;/</code>'
					);
					if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
						echo ' <a href="' . esc_url( get_permalink( $page_id ) ) . '">' . esc_html__( 'Open the calendar', 'eventwright' ) . '</a>';
					}
					?>
				</li>
			</ol>
		</div>
		<?php
	}

	/**
	 * Text for a "not imported" reason.
	 *
	 * @param string $reason Key.
	 * @param int    $n      Count.
	 * @return string
	 */
	private static function skip_text( $reason, $n ) {
		$num = number_format_i18n( $n );
		switch ( $reason ) {
			case 'events_trash':
				/* translators: %s: number */
				return sprintf( _n( '%s event in the trash.', '%s events in the trash.', $n, 'eventwright' ), $num );
			case 'paid_attendees':
				/* translators: %s: number */
				return sprintf( _n( '%s paid-ticket attendee. Paid tickets are not part of this version; the orders stay in Event Tickets.', '%s paid-ticket attendees. Paid tickets are not part of this version; the orders stay in Event Tickets.', $n, 'eventwright' ), $num );
			case 'attendees_no_event':
				/* translators: %s: number */
				return sprintf( _n( '%s RSVP seat for a page or post that is not an imported event.', '%s RSVP seats for pages or posts that are not imported events.', $n, 'eventwright' ), $num );
			case 'series_posts':
				/* translators: %s: number */
				return sprintf( _n( '%s series page (the events in it were imported).', '%s series pages (the events in them were imported).', $n, 'eventwright' ), $num );
			case 'comments':
				/* translators: %s: number */
				return sprintf( _n( '%s comment on events (it stays on the old event).', '%s comments on events (they stay on the old events).', $n, 'eventwright' ), $num );
			case 'trashed_in_eventwright':
				/* translators: %s: number */
				return sprintf( _n( '%s item you moved to the trash in Eventwright after an earlier import (left there).', '%s items you moved to the trash in Eventwright after an earlier import (left there).', $n, 'eventwright' ), $num );
		}
		/* translators: 1: reason key, 2: number */
		return sprintf( __( '%1$s: %2$s', 'eventwright' ), $reason, $num );
	}
}

/**
 * Moves events, venues, organizers, categories and RSVPs from The Events Calendar into Eventwright.
 */
class CLI_Command {

	/**
	 * Import everything from The Events Calendar (safe to re-run; never duplicates; never changes TEC data).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only show what would be imported.
	 *
	 * [--undo]
	 * : Delete everything earlier imports created.
	 *
	 * [--yes]
	 * : Do not ask before --undo.
	 *
	 * ## EXAMPLES
	 *
	 *     wp eventwright import-tec --dry-run
	 *     wp eventwright import-tec
	 *     wp eventwright import-tec --undo --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function __invoke( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['undo'] ) ) {
			\WP_CLI::confirm( 'Delete everything the import created in Eventwright?', $assoc_args );
			$n = TEC::undo_all();
			\WP_CLI::success( sprintf( 'Removed %d imported items.', $n ) );
			return;
		}
		$found = TEC::detect( true );
		$rows  = array();
		foreach ( array( 'events', 'recurring', 'venues', 'organizers', 'categories', 'tags', 'rsvp_attendees', 'paid_attendees', 'events_trash', 'series_posts' ) as $key ) {
			$rows[] = array(
				'item'  => $key,
				'count' => (int) $found[ $key ],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'item', 'count' ) );
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			\WP_CLI::log( 'Dry run: nothing was written.' );
			return;
		}
		if ( empty( $found['found'] ) ) {
			\WP_CLI::warning( 'No data from The Events Calendar was found.' );
			return;
		}
		$last   = '';
		$report = TEC::run_all(
			function ( $p ) use ( &$last ) {
				if ( $p['message'] !== $last ) {
					\WP_CLI::log( sprintf( '[%3d%%] %s', $p['percent'], $p['message'] ) );
					$last = $p['message'];
				}
			}
		);
		foreach ( $report['counts'] as $type => $pair ) {
			\WP_CLI::log( sprintf( '%-11s created %d, updated %d', $type, $pair['created'], $pair['updated'] ) );
		}
		foreach ( $report['skipped'] as $reason => $n ) {
			\WP_CLI::log( sprintf( 'Not imported: %s = %d', $reason, $n ) );
		}
		foreach ( $report['warnings'] as $w ) {
			\WP_CLI::warning( $w );
		}
		\WP_CLI::success( 'Import finished.' );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	TEC::register_cli();
}
