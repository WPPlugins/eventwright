<?php
/**
 * Admin screen section for the calendar file (.ics) import: upload or link, preview, import, undo.
 *
 * Plain forms that post to admin-post.php, each with a nonce and a capability check. No script needed.
 *
 * @package Eventwright
 */

namespace Eventwright\Importer;

use Eventwright\Post_Types;

defined( 'ABSPATH' ) || exit;

/**
 * .ics import screen.
 */
class ICS_Page {

	const NONCE_PREVIEW = 'evwr_ics_preview';
	const NONCE_IMPORT  = 'evwr_ics_import';
	const NONCE_UNDO    = 'evwr_ics_undo_';
	const TRANSIENT     = 'evwr_ics_';

	/**
	 * Hook up (admin only).
	 */
	public static function init() {
		add_action( 'admin_post_evwr_ics_preview', array( __CLASS__, 'handle_preview' ) );
		add_action( 'admin_post_evwr_ics_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_evwr_ics_undo', array( __CLASS__, 'handle_undo' ) );
	}

	/**
	 * Screen URL with extra args.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return Page::url( $args );
	}

	/**
	 * Stop unless the person may import.
	 */
	private static function require_cap() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'eventwright' ), 403 );
		}
	}

	/**
	 * Redirect back to the screen.
	 *
	 * @param array $args Query args.
	 */
	private static function back( array $args = array() ) {
		wp_safe_redirect( self::url( $args ) . '#evw-ics' );
		exit;
	}

	/**
	 * Step 1: read the file or the link and show a preview.
	 */
	public static function handle_preview() {
		self::require_cap();
		check_admin_referer( self::NONCE_PREVIEW );
		$text   = '';
		$source = '';
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		$has_file = isset( $_FILES['evwr_ics_file']['error'] ) && is_int( $_FILES['evwr_ics_file']['error'] ) && UPLOAD_ERR_NO_FILE !== $_FILES['evwr_ics_file']['error'];
		$url      = isset( $_POST['evwr_ics_url'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['evwr_ics_url'] ) ) ) : '';
		if ( $has_file ) {
			$file = $_FILES['evwr_ics_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked field by field below.
			if ( UPLOAD_ERR_OK !== $file['error'] || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
				self::back( array( 'evwr_ics_error' => 'upload' ) );
			}
			if ( (int) $file['size'] > ICS::MAX_BYTES ) {
				self::back( array( 'evwr_ics_error' => 'size' ) );
			}
			$text   = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the uploaded temporary file.
			$source = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		} elseif ( '' !== $url ) {
			$text = ICS::fetch( $url );
			if ( is_wp_error( $text ) ) {
				self::back( array( 'evwr_ics_error' => $text->get_error_code() ) );
			}
			$source = esc_url_raw( $url );
		} else {
			self::back( array( 'evwr_ics_error' => 'none' ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$parsed = ICS::parse( $text );
		if ( is_wp_error( $parsed ) ) {
			self::back( array( 'evwr_ics_error' => 'invalid' ) );
		}
		if ( ! $parsed['events'] && ! $parsed['skipped'] ) {
			self::back( array( 'evwr_ics_error' => 'empty' ) );
		}
		$token = wp_generate_password( 20, false );
		set_transient(
			self::TRANSIENT . $token,
			array(
				'user'   => get_current_user_id(),
				'source' => $source,
				'parsed' => $parsed,
			),
			HOUR_IN_SECONDS
		);
		self::back( array( 'evwr_ics' => $token ) );
	}

	/**
	 * Step 2: import what the preview showed.
	 */
	public static function handle_import() {
		self::require_cap();
		check_admin_referer( self::NONCE_IMPORT );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		$token = isset( $_POST['evwr_ics'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['evwr_ics'] ) ) ) : '';
		$data  = '' !== $token ? get_transient( self::TRANSIENT . $token ) : false;
		if ( ! is_array( $data ) || (int) $data['user'] !== get_current_user_id() ) {
			self::back( array( 'evwr_ics_error' => 'expired' ) );
		}
		delete_transient( self::TRANSIENT . $token );
		$run = ICS::import( $data['parsed'], $data['source'] );
		self::back( array( 'evwr_ics_run' => $run['id'] ) );
	}

	/**
	 * Undo one import.
	 */
	public static function handle_undo() {
		self::require_cap();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() just below (the nonce name contains the run).
		$run_id = isset( $_POST['evwr_ics_run'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['evwr_ics_run'] ) ) ) : '';
		check_admin_referer( self::NONCE_UNDO . $run_id );
		$result = ICS::undo( $run_id );
		if ( is_wp_error( $result ) ) {
			self::back( array( 'evwr_ics_error' => $result->get_error_code() ) );
		}
		self::back( array( 'evwr_ics_undone' => $result['trashed'] ) );
	}

	/**
	 * Error text.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private static function error_text( $code ) {
		$map = array(
			'none'           => __( 'Choose a .ics file or enter a link first.', 'eventwright' ),
			'upload'         => __( 'The file could not be uploaded. Try again.', 'eventwright' ),
			'size'           => __( 'The calendar is larger than 5 MB. Export a shorter period and try again.', 'eventwright' ),
			'invalid'        => __( 'This does not look like a calendar file (.ics).', 'eventwright' ),
			'empty'          => __( 'No events were found in that calendar.', 'eventwright' ),
			'expired'        => __( 'The preview expired. Please choose the file again.', 'eventwright' ),
			'evwr_ics_url'   => __( 'Enter a link that starts with https://', 'eventwright' ),
			'evwr_ics_http'  => __( 'The calendar link could not be read. Check the address and that the calendar is public, or download the file and upload it instead.', 'eventwright' ),
			'evwr_ics_size'  => __( 'The calendar is larger than 5 MB. Export a shorter period and try again.', 'eventwright' ),
			'evwr_ics_run'   => __( 'That import is no longer known.', 'eventwright' ),
			'evwr_ics_undone' => __( 'That import was already undone.', 'eventwright' ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : __( 'Something went wrong. Please try again.', 'eventwright' );
	}

	/**
	 * Date for lists.
	 *
	 * @param string $local Local date-time.
	 * @param bool   $all   All-day.
	 * @return string
	 */
	private static function when( $local, $all ) {
		return eventwright_format_local( $all ? eventwright_date_format() : eventwright_date_format() . ' ' . eventwright_time_format(), $local );
	}

	/**
	 * The section on the Import screen.
	 */
	public static function render_card() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display flags after a redirect; no action is taken here.
		$token   = isset( $_GET['evwr_ics'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['evwr_ics'] ) ) ) : '';
		$run_id  = isset( $_GET['evwr_ics_run'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['evwr_ics_run'] ) ) ) : '';
		$error   = isset( $_GET['evwr_ics_error'] ) ? sanitize_text_field( wp_unslash( $_GET['evwr_ics_error'] ) ) : '';
		$undone  = isset( $_GET['evwr_ics_undone'] ) ? absint( $_GET['evwr_ics_undone'] ) : -1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<div class="evw-importer__card" id="evw-ics">
			<h2><?php esc_html_e( 'Import from a calendar file or link (.ics)', 'eventwright' ); ?></h2>
			<p><?php esc_html_e( 'Works with Google Calendar, Outlook, Apple Calendar and any other calendar that can export an .ics file or share a calendar link. You will see a preview before anything is saved.', 'eventwright' ); ?></p>

			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( self::error_text( $error ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $undone >= 0 ) : ?>
				<div class="notice notice-success inline"><p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of events */
							_n( 'The import was undone: %s event moved to the trash.', 'The import was undone: %s events moved to the trash.', $undone, 'eventwright' ),
							number_format_i18n( $undone )
						)
					);
					?>
				</p></div>
			<?php endif; ?>

			<?php
			$data = '' !== $token ? get_transient( self::TRANSIENT . $token ) : false;
			if ( '' !== $token && is_array( $data ) && (int) $data['user'] === get_current_user_id() ) {
				self::render_preview( $token, $data );
			} elseif ( '' !== $run_id && ICS::get_run( $run_id ) ) {
				self::render_report( ICS::get_run( $run_id ) );
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="evw-ics-form">
				<input type="hidden" name="action" value="evwr_ics_preview">
				<?php wp_nonce_field( self::NONCE_PREVIEW ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="evw-ics-file"><?php esc_html_e( 'Calendar file', 'eventwright' ); ?></label></th>
						<td><input type="file" id="evw-ics-file" name="evwr_ics_file" accept=".ics,.ical,.ifb,text/calendar"></td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-ics-url"><?php esc_html_e( 'or calendar link', 'eventwright' ); ?></label></th>
						<td>
							<input type="url" id="evw-ics-url" name="evwr_ics_url" class="regular-text" placeholder="https://" autocomplete="off">
							<p class="description"><?php esc_html_e( 'A public https:// link to an .ics feed (up to 5 MB). Eventwright downloads it once, now; it does not stay subscribed.', 'eventwright' ); ?></p>
						</td>
					</tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Show preview', 'eventwright' ); ?></button></p>
			</form>

			<?php self::render_recent( $run_id ); ?>
		</div>
		<?php
	}

	/**
	 * Preview with counts.
	 *
	 * @param string $token Token.
	 * @param array  $data  Stored data.
	 */
	private static function render_preview( $token, array $data ) {
		$s = ICS::summarize( $data['parsed'] );
		?>
		<div class="notice notice-info inline evw-ics-preview">
			<h3><?php esc_html_e( 'Preview', 'eventwright' ); ?></h3>
			<?php if ( ! empty( $data['parsed']['calendar'] ) ) : ?>
				<p><strong><?php echo esc_html( $data['parsed']['calendar'] ); ?></strong></p>
			<?php endif; ?>
			<ul class="evw-ics-counts">
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of events */
							_n( '%s event found.', '%s events found.', $s['total'], 'eventwright' ),
							number_format_i18n( $s['total'] )
						)
					);
					?>
				</li>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: new events, 2: events that already exist and will be updated */
							__( '%1$s will be added, %2$s already imported before will be updated.', 'eventwright' ),
							number_format_i18n( $s['new'] ),
							number_format_i18n( $s['update'] )
						)
					);
					?>
				</li>
				<?php if ( $s['rules'] || $s['expanded'] ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: repeating events kept as a rule, 2: repeating events turned into a list of dates */
								__( 'Repeating events: %1$s kept as a repeat rule, %2$s turned into a list of dates (their rule is too special for a simple repeat).', 'eventwright' ),
								number_format_i18n( $s['rules'] ),
								number_format_i18n( $s['expanded'] )
							)
						);
						?>
					</li>
				<?php endif; ?>
				<?php if ( $s['all_day'] ) : ?>
					<li>
						<?php
						/* translators: %s: number of all-day events */
						echo esc_html( sprintf( _n( '%s all-day event.', '%s all-day events.', $s['all_day'], 'eventwright' ), number_format_i18n( $s['all_day'] ) ) );
						?>
					</li>
				<?php endif; ?>
				<?php if ( $s['venues_new'] || $s['cats_new'] ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: new venues, 2: new categories */
								__( 'New venues to create: %1$s. New categories to create: %2$s.', 'eventwright' ),
								number_format_i18n( $s['venues_new'] ),
								number_format_i18n( $s['cats_new'] )
							)
						);
						?>
					</li>
				<?php endif; ?>
				<?php if ( $s['cancelled'] ) : ?>
					<li>
						<?php
						/* translators: %s: number of cancelled events */
						echo esc_html( sprintf( _n( '%s cancelled event will be skipped.', '%s cancelled events will be skipped.', $s['cancelled'], 'eventwright' ), number_format_i18n( $s['cancelled'] ) ) );
						?>
					</li>
				<?php endif; ?>
				<?php if ( $s['nodate'] ) : ?>
					<li>
						<?php
						/* translators: %s: number of events without a usable date */
						echo esc_html( sprintf( _n( '%s event without a readable date will be skipped.', '%s events without a readable date will be skipped.', $s['nodate'], 'eventwright' ), number_format_i18n( $s['nodate'] ) ) );
						?>
					</li>
				<?php endif; ?>
			</ul>
			<?php foreach ( $data['parsed']['warnings'] as $w ) : ?>
				<p><em><?php echo esc_html( $w ); ?></em></p>
			<?php endforeach; ?>
			<?php if ( $s['sample'] ) : ?>
				<table class="widefat striped evw-ics-sample">
					<thead><tr><th><?php esc_html_e( 'Event', 'eventwright' ); ?></th><th><?php esc_html_e( 'Starts', 'eventwright' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $s['sample'] as $row ) : ?>
						<tr><td><?php echo esc_html( $row['title'] ); ?></td><td><?php echo esc_html( self::when( $row['start'], $row['all'] ) ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $s['total'] > count( $s['sample'] ) ) : ?>
					<p class="description"><?php esc_html_e( 'The first events are shown.', 'eventwright' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="evwr_ics_import">
				<input type="hidden" name="evwr_ics" value="<?php echo esc_attr( $token ); ?>">
				<?php wp_nonce_field( self::NONCE_IMPORT ); ?>
				<p>
					<button type="submit" class="button button-primary" <?php disabled( 0 === $s['total'] ); ?>>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of events */
								_n( 'Import %s event', 'Import %s events', $s['total'], 'eventwright' ),
								number_format_i18n( $s['total'] )
							)
						);
						?>
					</button>
					<a class="button" href="<?php echo esc_url( self::url() . '#evw-ics' ); ?>"><?php esc_html_e( 'Cancel', 'eventwright' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Report after an import.
	 *
	 * @param array $run Run.
	 */
	private static function render_report( array $run ) {
		?>
		<div class="notice notice-success inline evw-ics-report">
			<h3><?php esc_html_e( 'Import finished', 'eventwright' ); ?></h3>
			<ul class="evw-ics-counts">
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: events added, 2: events updated */
							__( '%1$s added, %2$s updated.', 'eventwright' ),
							number_format_i18n( count( $run['created'] ) ),
							number_format_i18n( count( $run['updated'] ) )
						)
					);
					?>
				</li>
				<?php if ( $run['rules'] ) : ?>
					<li>
						<?php
						/* translators: %s: number of repeating events */
						echo esc_html( sprintf( _n( '%s repeating event kept as a repeat rule.', '%s repeating events kept as repeat rules.', $run['rules'], 'eventwright' ), number_format_i18n( $run['rules'] ) ) );
						?>
					</li>
				<?php endif; ?>
				<?php if ( $run['expanded'] ) : ?>
					<li>
						<?php esc_html_e( 'These repeating events have a rule that Eventwright cannot store as a simple repeat, so they were expanded into a list of dates:', 'eventwright' ); ?>
						<ul>
							<?php foreach ( array_slice( $run['expanded'], 0, 20 ) as $row ) : ?>
								<?php /* translators: 1: event title, 2: number of dates */ ?>
								<li><?php echo esc_html( sprintf( __( '%1$s (%2$d dates)', 'eventwright' ), $row[0], $row[1] ) ); ?></li>
							<?php endforeach; ?>
						</ul>
					</li>
				<?php endif; ?>
				<?php if ( $run['open_end'] ) : ?>
					<li><?php esc_html_e( 'Some of those repeat without an end. Their dates were listed for the next two years only:', 'eventwright' ); ?> <?php echo esc_html( implode( ', ', array_slice( $run['open_end'], 0, 10 ) ) ); ?></li>
				<?php endif; ?>
				<?php if ( $run['too_often'] ) : ?>
					<li><?php esc_html_e( 'Repeating more than once a day is not supported. Only the first date was imported for:', 'eventwright' ); ?> <?php echo esc_html( implode( ', ', array_slice( $run['too_often'], 0, 10 ) ) ); ?></li>
				<?php endif; ?>
				<?php if ( $run['unreadable'] ) : ?>
					<li><?php esc_html_e( 'The repeat rule could not be read, so only the first date was imported for:', 'eventwright' ); ?> <?php echo esc_html( implode( ', ', array_slice( $run['unreadable'], 0, 10 ) ) ); ?></li>
				<?php endif; ?>
				<?php if ( $run['cancelled'] ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of cancelled events */
								_n( '%s cancelled event was skipped:', '%s cancelled events were skipped:', count( $run['cancelled'] ), 'eventwright' ),
								number_format_i18n( count( $run['cancelled'] ) )
							)
						);
						?>
						<?php echo esc_html( implode( ', ', array_slice( $run['cancelled'], 0, 10 ) ) ); ?>
					</li>
				<?php endif; ?>
				<?php if ( $run['nodate'] ) : ?>
					<li>
						<?php
						/* translators: %s: number of events without a usable date */
						echo esc_html( sprintf( _n( '%s event without a readable date was skipped.', '%s events without a readable date were skipped.', $run['nodate'], 'eventwright' ), number_format_i18n( $run['nodate'] ) ) );
						?>
					</li>
				<?php endif; ?>
				<?php if ( $run['venues'] ) : ?>
					<li>
						<?php
						/* translators: %s: number of venues */
						echo esc_html( sprintf( _n( '%s venue created from the event locations.', '%s venues created from the event locations.', count( $run['venues'] ), 'eventwright' ), number_format_i18n( count( $run['venues'] ) ) ) );
						?>
					</li>
				<?php endif; ?>
			</ul>
			<?php foreach ( $run['warnings'] as $w ) : ?>
				<p><em><?php echo esc_html( $w ); ?></em></p>
			<?php endforeach; ?>
			<?php self::undo_form( $run ); ?>
		</div>
		<?php
	}

	/**
	 * Undo button.
	 *
	 * @param array $run Run.
	 */
	private static function undo_form( array $run ) {
		if ( ! empty( $run['undone'] ) || ! $run['created'] ) {
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="evw-ics-undo">
			<input type="hidden" name="action" value="evwr_ics_undo">
			<input type="hidden" name="evwr_ics_run" value="<?php echo esc_attr( $run['id'] ); ?>">
			<?php wp_nonce_field( self::NONCE_UNDO . $run['id'] ); ?>
			<p>
				<button type="submit" class="button"><?php esc_html_e( 'Undo this import', 'eventwright' ); ?></button>
				<span class="description"><?php esc_html_e( 'Moves the events this import added to the trash. Events it only updated stay as they are.', 'eventwright' ); ?></span>
			</p>
		</form>
		<?php
	}

	/**
	 * Earlier imports, so they can still be undone.
	 *
	 * @param string $shown Run already shown above.
	 */
	private static function render_recent( $shown ) {
		$runs = get_option( ICS::RUNS, array() );
		if ( ! is_array( $runs ) || ! $runs ) {
			return;
		}
		$runs = array_reverse( $runs );
		?>
		<h3><?php esc_html_e( 'Recent calendar imports', 'eventwright' ); ?></h3>
		<table class="widefat striped evw-ics-runs">
			<thead><tr><th><?php esc_html_e( 'When', 'eventwright' ); ?></th><th><?php esc_html_e( 'Source', 'eventwright' ); ?></th><th><?php esc_html_e( 'Result', 'eventwright' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $runs as $run ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $run['time'] ) ); ?></td>
					<td><?php echo esc_html( $run['source'] ); ?></td>
					<td>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: events added, 2: events updated */
								__( '%1$s added, %2$s updated', 'eventwright' ),
								number_format_i18n( count( $run['created'] ) ),
								number_format_i18n( count( $run['updated'] ) )
							)
						);
						echo ! empty( $run['undone'] ) ? ' &middot; ' . esc_html__( 'undone', 'eventwright' ) : '';
						?>
					</td>
					<td><?php self::undo_form( $run ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
