<?php
/**
 * Meta boxes: event fields for the classic editor, venue and organizer fields, attendee summary.
 *
 * @package Eventwright
 */

namespace Eventwright\Admin;

use Eventwright\Post_Types;
use Eventwright\Recurrence;
use Eventwright\RSVP;
use Eventwright\Occurrences;

defined( 'ABSPATH' ) || exit;

/**
 * Meta boxes.
 */
class Meta_Boxes {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
		add_action( 'save_post_' . Post_Types::EVENT, array( __CLASS__, 'save_event' ), 10, 2 );
		add_action( 'save_post_' . Post_Types::VENUE, array( __CLASS__, 'save_venue' ), 10, 2 );
		add_action( 'save_post_' . Post_Types::ORGANIZER, array( __CLASS__, 'save_organizer' ), 10, 2 );
	}

	/**
	 * Register boxes.
	 */
	public static function add() {
		global $post;
		add_meta_box(
			'evw-event',
			__( 'Event details', 'eventwright' ),
			array( __CLASS__, 'event_box' ),
			Post_Types::EVENT,
			'normal',
			'high',
			array( '__back_compat_meta_box' => true )
		);
		if ( $post && 'auto-draft' !== $post->post_status && RSVP::enabled( $post->ID ) ) {
			add_meta_box( 'evw-attendees', __( 'RSVPs', 'eventwright' ), array( __CLASS__, 'attendees_box' ), Post_Types::EVENT, 'side', 'default' );
		}
		add_meta_box( 'evw-venue', __( 'Venue details', 'eventwright' ), array( __CLASS__, 'venue_box' ), Post_Types::VENUE, 'normal', 'high' );
		add_meta_box( 'evw-organizer', __( 'Organizer details', 'eventwright' ), array( __CLASS__, 'organizer_box' ), Post_Types::ORGANIZER, 'normal', 'high' );
	}

	/**
	 * Text input row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $type  Input type.
	 * @param string $extra Extra attributes (already escaped).
	 */
	private static function input_row( $name, $label, $value, $type = 'text', $extra = '' ) {
		$id = 'evw-' . str_replace( '_', '-', $name );
		echo '<p class="evw-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br>';
		echo '<input class="widefat" type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="evw[' . esc_attr( $name ) . ']" value="' . esc_attr( $value ) . '" ' . $extra . '></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is a fixed string from this class.
	}

	/**
	 * Event box (classic editor only; the block editor uses the sidebar panel).
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function event_box( $post ) {
		wp_nonce_field( 'evwr_save_event', '_evwr_event_nonce' );
		$m       = function ( $k ) use ( $post ) {
			return get_post_meta( $post->ID, $k, true );
		};
		$start   = (string) $m( '_evwr_start' );
		$end     = (string) $m( '_evwr_end' );
		$all_day = (bool) $m( '_evwr_all_day' );
		$tz      = (string) $m( '_evwr_timezone' );
		$rule    = Recurrence::get_rule( $post->ID );
		$venues  = get_posts(
			array(
				'post_type'      => Post_Types::VENUE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$orgs    = get_posts(
			array(
				'post_type'      => Post_Types::ORGANIZER,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$org_ids = array_map( 'intval', (array) $m( '_evwr_organizer_ids' ) );
		?>
		<div class="evw-box">
			<fieldset class="evw-fieldset">
				<legend><?php esc_html_e( 'Date and time', 'eventwright' ); ?></legend>
				<p>
					<label><input type="checkbox" name="evw[all_day]" value="1" <?php checked( $all_day ); ?>> <?php esc_html_e( 'All day', 'eventwright' ); ?></label>
				</p>
				<div class="evw-row">
					<p><label for="evw-start-date"><?php esc_html_e( 'Starts', 'eventwright' ); ?></label><br>
						<input type="date" id="evw-start-date" name="evw[start_date]" value="<?php echo esc_attr( substr( $start, 0, 10 ) ); ?>" required>
						<input type="time" name="evw[start_time]" value="<?php echo esc_attr( $start ? substr( $start, 11, 5 ) : '18:00' ); ?>" aria-label="<?php esc_attr_e( 'Start time', 'eventwright' ); ?>">
					</p>
					<p><label for="evw-end-date"><?php esc_html_e( 'Ends', 'eventwright' ); ?></label><br>
						<input type="date" id="evw-end-date" name="evw[end_date]" value="<?php echo esc_attr( substr( $end, 0, 10 ) ); ?>">
						<input type="time" name="evw[end_time]" value="<?php echo esc_attr( $end ? substr( $end, 11, 5 ) : '20:00' ); ?>" aria-label="<?php esc_attr_e( 'End time', 'eventwright' ); ?>">
					</p>
					<p><label for="evw-timezone"><?php esc_html_e( 'Timezone', 'eventwright' ); ?></label><br>
						<select id="evw-timezone" name="evw[timezone]">
							<option value=""><?php echo esc_html( sprintf( /* translators: %s: timezone */ __( 'Site timezone (%s)', 'eventwright' ), eventwright_site_timezone_string() ) ); ?></option>
							<?php foreach ( timezone_identifiers_list() as $zone ) : ?>
								<option value="<?php echo esc_attr( $zone ); ?>" <?php selected( $tz, $zone ); ?>><?php echo esc_html( $zone ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
				</div>
			</fieldset>

			<fieldset class="evw-fieldset">
				<legend><?php esc_html_e( 'Repeats', 'eventwright' ); ?></legend>
				<div class="evw-row">
					<p><select name="evw[freq]" aria-label="<?php esc_attr_e( 'Repeats', 'eventwright' ); ?>">
						<?php
						$freqs = array(
							'none'    => __( 'Does not repeat', 'eventwright' ),
							'daily'   => __( 'Daily', 'eventwright' ),
							'weekly'  => __( 'Weekly', 'eventwright' ),
							'monthly' => __( 'Monthly', 'eventwright' ),
							'yearly'  => __( 'Yearly', 'eventwright' ),
						);
						foreach ( $freqs as $k => $label ) {
							echo '<option value="' . esc_attr( $k ) . '"' . selected( $rule['freq'], $k, false ) . '>' . esc_html( $label ) . '</option>';
						}
						?>
					</select></p>
					<p><label><?php esc_html_e( 'Every', 'eventwright' ); ?> <input type="number" min="1" max="99" name="evw[interval]" value="<?php echo esc_attr( (string) $rule['interval'] ); ?>" class="small-text"></label></p>
				</div>
				<p class="evw-days"><?php esc_html_e( 'Weekly on:', 'eventwright' ); ?>
					<?php foreach ( Recurrence::DAYS as $code ) : ?>
						<label><input type="checkbox" name="evw[byday][]" value="<?php echo esc_attr( $code ); ?>" <?php checked( in_array( $code, $rule['byday'], true ) ); ?>> <?php echo esc_html( Recurrence::day_name( $code ) ); ?></label>
					<?php endforeach; ?>
				</p>
				<p><?php esc_html_e( 'Monthly:', 'eventwright' ); ?>
					<label><input type="radio" name="evw[monthly]" value="day" <?php checked( 'day', $rule['monthly'] ); ?>> <?php esc_html_e( 'same date each month', 'eventwright' ); ?></label>
					<label><input type="radio" name="evw[monthly]" value="nth" <?php checked( 'nth', $rule['monthly'] ); ?>> <?php esc_html_e( 'on the', 'eventwright' ); ?></label>
					<select name="evw[nth]" aria-label="<?php esc_attr_e( 'Which week', 'eventwright' ); ?>">
						<?php
						$nths = array(
							1  => __( 'first', 'eventwright' ),
							2  => __( 'second', 'eventwright' ),
							3  => __( 'third', 'eventwright' ),
							4  => __( 'fourth', 'eventwright' ),
							-1 => __( 'last', 'eventwright' ),
						);
						foreach ( $nths as $k => $label ) {
							echo '<option value="' . esc_attr( (string) $k ) . '"' . selected( $rule['nth'], $k, false ) . '>' . esc_html( $label ) . '</option>';
						}
						?>
					</select>
					<select name="evw[nth_day]" aria-label="<?php esc_attr_e( 'Weekday', 'eventwright' ); ?>">
						<?php foreach ( Recurrence::DAYS as $code ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $rule['nth_day'], $code ); ?>><?php echo esc_html( Recurrence::day_name( $code ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p><?php esc_html_e( 'Ends:', 'eventwright' ); ?>
					<label><input type="radio" name="evw[end]" value="never" <?php checked( 'never', $rule['end'] ); ?>> <?php esc_html_e( 'never', 'eventwright' ); ?></label>
					<label><input type="radio" name="evw[end]" value="until" <?php checked( 'until', $rule['end'] ); ?>> <?php esc_html_e( 'on', 'eventwright' ); ?></label>
					<input type="date" name="evw[until]" value="<?php echo esc_attr( $rule['until'] ); ?>" aria-label="<?php esc_attr_e( 'End date', 'eventwright' ); ?>">
					<label><input type="radio" name="evw[end]" value="count" <?php checked( 'count', $rule['end'] ); ?>> <?php esc_html_e( 'after', 'eventwright' ); ?></label>
					<input type="number" min="1" max="1000" class="small-text" name="evw[count]" value="<?php echo esc_attr( $rule['count'] ? (string) $rule['count'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Number of times', 'eventwright' ); ?>"> <?php esc_html_e( 'times', 'eventwright' ); ?>
				</p>
				<div class="evw-row">
					<p><label for="evw-rdates"><?php esc_html_e( 'Extra dates (one per line, like 2026-12-24 18:00)', 'eventwright' ); ?></label><br>
						<textarea id="evw-rdates" name="evw[rdates]" rows="3" class="widefat"><?php echo esc_textarea( implode( "\n", array_map( function ( $r ) { return substr( $r['start'], 0, 16 ); }, $rule['rdates'] ) ) ); ?></textarea></p>
					<p><label for="evw-exdates"><?php esc_html_e( 'Skip these dates (one per line, like 2026-12-31)', 'eventwright' ); ?></label><br>
						<textarea id="evw-exdates" name="evw[exdates]" rows="3" class="widefat"><?php echo esc_textarea( implode( "\n", $rule['exdates'] ) ); ?></textarea></p>
				</div>
			</fieldset>

			<fieldset class="evw-fieldset">
				<legend><?php esc_html_e( 'Place and people', 'eventwright' ); ?></legend>
				<div class="evw-row">
					<p><label for="evw-venue"><?php esc_html_e( 'Venue', 'eventwright' ); ?></label><br>
						<select id="evw-venue" name="evw[venue_id]">
							<option value="0"><?php esc_html_e( 'No venue', 'eventwright' ); ?></option>
							<?php foreach ( $venues as $v ) : ?>
								<option value="<?php echo esc_attr( (string) $v->ID ); ?>" <?php selected( (int) $m( '_evwr_venue_id' ), $v->ID ); ?>><?php echo esc_html( get_the_title( $v ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<input type="text" name="evw[new_venue]" value="" placeholder="<?php esc_attr_e( 'or type a new venue name', 'eventwright' ); ?>">
					</p>
					<div class="evw-field"><span class="evw-label"><?php esc_html_e( 'Organizers', 'eventwright' ); ?></span>
						<div class="evw-checklist">
							<?php foreach ( $orgs as $o ) : ?>
								<label><input type="checkbox" name="evw[organizer_ids][]" value="<?php echo esc_attr( (string) $o->ID ); ?>" <?php checked( in_array( $o->ID, $org_ids, true ) ); ?>> <?php echo esc_html( get_the_title( $o ) ); ?></label><br>
							<?php endforeach; ?>
						</div>
						<input type="text" name="evw[new_organizer]" value="" placeholder="<?php esc_attr_e( 'or type a new organizer name', 'eventwright' ); ?>">
					</div>
				</div>
				<div class="evw-row">
					<?php
					self::input_row( 'cost', __( 'Cost (a number, "Free", or text like "$10–$20")', 'eventwright' ), (string) $m( '_evwr_cost' ) );
					self::input_row( 'website', __( 'Event website or tickets link', 'eventwright' ), (string) $m( '_evwr_website' ), 'url' );
					self::input_row( 'online_url', __( 'Online event link', 'eventwright' ), (string) $m( '_evwr_online_url' ), 'url' );
					?>
				</div>
				<p><label for="evw-status"><?php esc_html_e( 'Status', 'eventwright' ); ?></label>
					<select id="evw-status" name="evw[status]">
						<?php
						$statuses = array(
							'scheduled'    => __( 'Scheduled', 'eventwright' ),
							'cancelled'    => __( 'Cancelled', 'eventwright' ),
							'postponed'    => __( 'Postponed', 'eventwright' ),
							'moved_online' => __( 'Moved online', 'eventwright' ),
						);
						foreach ( $statuses as $k => $label ) {
							echo '<option value="' . esc_attr( $k ) . '"' . selected( $m( '_evwr_status' ) ? $m( '_evwr_status' ) : 'scheduled', $k, false ) . '>' . esc_html( $label ) . '</option>';
						}
						?>
					</select>
					<label><input type="checkbox" name="evw[hide_from_lists]" value="1" <?php checked( (bool) $m( '_evwr_hide_from_lists' ) ); ?>> <?php esc_html_e( 'Hide from calendar and lists', 'eventwright' ); ?></label>
				</p>
			</fieldset>

			<fieldset class="evw-fieldset">
				<legend><?php esc_html_e( 'RSVP', 'eventwright' ); ?></legend>
				<p><label><input type="checkbox" name="evw[rsvp_enabled]" value="1" <?php checked( (bool) $m( '_evwr_rsvp_enabled' ) ); ?>> <?php esc_html_e( 'Let people RSVP on the event page', 'eventwright' ); ?></label></p>
				<div class="evw-row">
					<?php
					self::input_row( 'rsvp_capacity', __( 'Places (0 = no limit)', 'eventwright' ), (string) (int) $m( '_evwr_rsvp_capacity' ), 'number', 'min="0"' );
					self::input_row( 'rsvp_max_per', __( 'Most people per RSVP', 'eventwright' ), (string) ( $m( '_evwr_rsvp_max_per' ) ? (int) $m( '_evwr_rsvp_max_per' ) : 10 ), 'number', 'min="1" max="100"' );
					self::input_row( 'rsvp_closes', __( 'RSVPs close (optional)', 'eventwright' ), $m( '_evwr_rsvp_closes' ) ? str_replace( ' ', 'T', substr( (string) $m( '_evwr_rsvp_closes' ), 0, 16 ) ) : '', 'datetime-local' );
					?>
				</div>
				<p><label><input type="checkbox" name="evw[rsvp_waitlist]" value="1" <?php checked( (bool) $m( '_evwr_rsvp_waitlist' ) ); ?>> <?php esc_html_e( 'Waitlist when full (guests are promoted in order when a place opens)', 'eventwright' ); ?></label></p>
			</fieldset>
		</div>
		<?php
	}

	/**
	 * Save the classic event box.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public static function save_event( $post_id, $post ) {
		if ( ! isset( $_POST['_evwr_event_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_evwr_event_nonce'] ) ), 'evwr_save_event' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Fields are sanitised one by one below and again by the registered meta sanitizers.
		$in = isset( $_POST['evw'] ) && is_array( $_POST['evw'] ) ? wp_unslash( $_POST['evw'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$g  = function ( $k, $default = '' ) use ( $in ) {
			return isset( $in[ $k ] ) ? ( is_array( $in[ $k ] ) ? array_map( 'sanitize_text_field', $in[ $k ] ) : sanitize_text_field( $in[ $k ] ) ) : $default;
		};

		$all_day    = (bool) $g( 'all_day' );
		$start_date = $g( 'start_date' );
		$end_date   = $g( 'end_date' ) ? $g( 'end_date' ) : $start_date;
		$start_time = $all_day ? '00:00' : ( $g( 'start_time' ) ? $g( 'start_time' ) : '00:00' );
		$end_time   = $all_day ? '23:59' : ( $g( 'end_time' ) ? $g( 'end_time' ) : $start_time );
		$start      = eventwright_sanitize_local_datetime( $start_date . ' ' . $start_time );
		$end        = eventwright_sanitize_local_datetime( $end_date . ' ' . $end_time );
		if ( $start && ( ! $end || $end < $start ) ) {
			$end = $start;
		}
		update_post_meta( $post_id, '_evwr_start', $start );
		update_post_meta( $post_id, '_evwr_end', $end );
		update_post_meta( $post_id, '_evwr_all_day', $all_day );
		update_post_meta( $post_id, '_evwr_timezone', $g( 'timezone' ) );

		$venue_id  = absint( $g( 'venue_id', 0 ) );
		$new_venue = trim( $g( 'new_venue' ) );
		if ( $new_venue && current_user_can( 'edit_posts' ) ) {
			$venue_id = self::find_or_create( Post_Types::VENUE, $new_venue );
		}
		update_post_meta( $post_id, '_evwr_venue_id', $venue_id );

		$org_ids = array_map( 'absint', (array) $g( 'organizer_ids', array() ) );
		$new_org = trim( $g( 'new_organizer' ) );
		if ( $new_org && current_user_can( 'edit_posts' ) ) {
			$org_ids[] = self::find_or_create( Post_Types::ORGANIZER, $new_org );
		}
		update_post_meta( $post_id, '_evwr_organizer_ids', array_values( array_filter( $org_ids ) ) );

		update_post_meta( $post_id, '_evwr_cost', $g( 'cost' ) );
		update_post_meta( $post_id, '_evwr_website', isset( $in['website'] ) ? esc_url_raw( $in['website'] ) : '' );
		update_post_meta( $post_id, '_evwr_online_url', isset( $in['online_url'] ) ? esc_url_raw( $in['online_url'] ) : '' );
		update_post_meta( $post_id, '_evwr_status', $g( 'status', 'scheduled' ) );
		update_post_meta( $post_id, '_evwr_hide_from_lists', (bool) $g( 'hide_from_lists' ) );

		$rdates = array();
		$tf     = (int) ( strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) );
		foreach ( preg_split( '/[\r\n]+/', isset( $in['rdates'] ) ? (string) $in['rdates'] : '' ) as $line ) {
			$s = eventwright_sanitize_local_datetime( trim( $line ) );
			if ( $s ) {
				if ( strlen( trim( $line ) ) <= 10 ) {
					$s = substr( $s, 0, 10 ) . ' ' . substr( $start, 11 );
				}
				$rdates[] = array(
					'start' => $s,
					'end'   => gmdate( 'Y-m-d H:i:s', strtotime( $s . ' UTC' ) + max( 0, $tf ) ),
				);
			}
		}
		$exdates = array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', isset( $in['exdates'] ) ? (string) $in['exdates'] : '' ) ) );
		$rule    = array(
			'freq'     => $g( 'freq', 'none' ),
			'interval' => $g( 'interval', 1 ),
			'byday'    => (array) $g( 'byday', array() ),
			'monthly'  => $g( 'monthly', 'day' ),
			'nth'      => $g( 'nth', 1 ),
			'nth_day'  => $g( 'nth_day', 'MO' ),
			'end'      => $g( 'end', 'never' ),
			'until'    => $g( 'until' ),
			'count'    => $g( 'count', 0 ),
			'rdates'   => $rdates,
			'exdates'  => $exdates,
		);
		update_post_meta( $post_id, '_evwr_recurrence', Recurrence::sanitize_json( $rule ) );

		update_post_meta( $post_id, '_evwr_rsvp_enabled', (bool) $g( 'rsvp_enabled' ) );
		update_post_meta( $post_id, '_evwr_rsvp_waitlist', (bool) $g( 'rsvp_waitlist' ) );
		update_post_meta( $post_id, '_evwr_rsvp_capacity', absint( $g( 'rsvp_capacity', 0 ) ) );
		update_post_meta( $post_id, '_evwr_rsvp_max_per', absint( $g( 'rsvp_max_per', 10 ) ) );
		update_post_meta( $post_id, '_evwr_rsvp_closes', $g( 'rsvp_closes' ) );

		Occurrences::sync( $post_id );
	}

	/**
	 * Find a venue/organizer by exact title or create it.
	 *
	 * @param string $type  Post type.
	 * @param string $title Title.
	 * @return int
	 */
	public static function find_or_create( $type, $title ) {
		$found = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'title'          => $title,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( $found ) {
			return (int) $found[0];
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => $type,
					'post_status' => 'publish',
					'post_title'  => $title,
				)
			)
		);
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	/**
	 * RSVP summary box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function attendees_box( $post ) {
		if ( ! RSVP::enabled( $post->ID ) ) {
			echo '<p>' . esc_html__( 'RSVP is off for this event. Turn it on in the event settings.', 'eventwright' ) . '</p>';
			return;
		}
		$occ   = Occurrences::pick( $post->ID );
		$going = RSVP::going_count( $post->ID, RSVP::occurrence_key( $post->ID, $occ ) );
		$cap   = (int) get_post_meta( $post->ID, '_evwr_rsvp_capacity', true );
		echo '<p><strong>' . esc_html(
			$cap
				/* translators: 1: people going, 2: capacity */
				? sprintf( __( '%1$d of %2$d places taken', 'eventwright' ), $going, $cap )
				/* translators: %d: people going */
				: sprintf( _n( '%d person going', '%d people going', $going, 'eventwright' ), $going )
		) . '</strong>';
		if ( $occ && Recurrence::is_recurring( $post->ID ) ) {
			echo '<br><span class="evw-muted">' . esc_html(
				/* translators: %s: date */
				sprintf( __( 'For %s', 'eventwright' ), eventwright_format_local( eventwright_date_format(), $occ['start_local'] ) )
			) . '</span>';
		}
		echo '</p><p><a class="button" href="' . esc_url( admin_url( 'edit.php?post_type=' . Post_Types::ATTENDEE . '&evwr_event=' . $post->ID ) ) . '">' . esc_html__( 'See attendees', 'eventwright' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( Attendees_Admin::export_url( $post->ID ) ) . '">' . esc_html__( 'Export CSV', 'eventwright' ) . '</a></p>';
	}

	/**
	 * Venue box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function venue_box( $post ) {
		wp_nonce_field( 'evwr_save_venue', '_evwr_venue_nonce' );
		$fields = array(
			'address' => __( 'Street address', 'eventwright' ),
			'city'    => __( 'City', 'eventwright' ),
			'state'   => __( 'State / province', 'eventwright' ),
			'zip'     => __( 'Postal code', 'eventwright' ),
			'country' => __( 'Country', 'eventwright' ),
			'phone'   => __( 'Phone', 'eventwright' ),
			'website' => __( 'Website', 'eventwright' ),
			'lat'     => __( 'Latitude (optional, for exact map pins)', 'eventwright' ),
			'lng'     => __( 'Longitude (optional)', 'eventwright' ),
		);
		echo '<div class="evw-box evw-grid">';
		foreach ( $fields as $key => $label ) {
			$val = get_post_meta( $post->ID, '_evwr_' . $key, true );
			if ( in_array( $key, array( 'lat', 'lng' ), true ) && ! (float) $val ) {
				$val = '';
			}
			self::input_row( $key, $label, (string) $val, 'website' === $key ? 'url' : 'text' );
		}
		echo '</div>';
		echo '<p class="evw-geocode"><button type="button" class="button" id="evw-geocode">' . esc_html__( 'Find coordinates from the address', 'eventwright' ) . '</button> <span id="evw-geocode-status" class="evw-muted" role="status" aria-live="polite"></span></p>';
		echo '<p class="description">' . esc_html__( 'When you click the button, the address is sent to OpenStreetMap\'s Nominatim service to look up its coordinates. Nothing is sent otherwise.', 'eventwright' ) . '</p>';
	}

	/**
	 * Save the venue box.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public static function save_venue( $post_id, $post ) {
		if ( ! isset( $_POST['_evwr_venue_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_evwr_venue_nonce'] ) ), 'evwr_save_venue' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in = isset( $_POST['evw'] ) && is_array( $_POST['evw'] ) ? wp_unslash( $_POST['evw'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised per key.
		foreach ( array( 'address', 'city', 'state', 'zip', 'country', 'phone', 'website', 'lat', 'lng' ) as $key ) {
			$val = isset( $in[ $key ] ) ? ( 'website' === $key ? esc_url_raw( $in[ $key ] ) : sanitize_text_field( $in[ $key ] ) ) : '';
			update_post_meta( $post_id, '_evwr_' . $key, $val );
		}
	}

	/**
	 * Organizer box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function organizer_box( $post ) {
		wp_nonce_field( 'evwr_save_organizer', '_evwr_organizer_nonce' );
		echo '<div class="evw-box evw-grid">';
		self::input_row( 'phone', __( 'Phone', 'eventwright' ), (string) get_post_meta( $post->ID, '_evwr_phone', true ) );
		self::input_row( 'email', __( 'Email (also used as reply-to for RSVP emails)', 'eventwright' ), (string) get_post_meta( $post->ID, '_evwr_email', true ), 'email' );
		self::input_row( 'website', __( 'Website', 'eventwright' ), (string) get_post_meta( $post->ID, '_evwr_website', true ), 'url' );
		echo '</div>';
	}

	/**
	 * Save the organizer box.
	 *
	 * @param int      $post_id Post.
	 * @param \WP_Post $post    Post.
	 */
	public static function save_organizer( $post_id, $post ) {
		if ( ! isset( $_POST['_evwr_organizer_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_evwr_organizer_nonce'] ) ), 'evwr_save_organizer' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in = isset( $_POST['evw'] ) && is_array( $_POST['evw'] ) ? wp_unslash( $_POST['evw'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised per key.
		update_post_meta( $post_id, '_evwr_phone', isset( $in['phone'] ) ? sanitize_text_field( $in['phone'] ) : '' );
		update_post_meta( $post_id, '_evwr_email', isset( $in['email'] ) ? sanitize_email( $in['email'] ) : '' );
		update_post_meta( $post_id, '_evwr_website', isset( $in['website'] ) ? esc_url_raw( $in['website'] ) : '' );
	}
}
