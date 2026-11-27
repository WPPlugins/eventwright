<?php
/**
 * RSVP section on event pages.
 *
 * Copy to yourtheme/eventwright/rsvp-form.php to change it.
 *
 * @package Eventwright
 *
 * @var array $args See Eventwright\RSVP::render().
 */

defined( 'ABSPATH' ) || exit;

$eventwright_id       = (int) $args['event_id'];
$eventwright_messages = array(
	'done'      => array( 'success', __( "You're on the list. We've sent you a confirmation email.", 'eventwright' ) ),
	'waitlisted' => array( 'success', __( "You're on the waitlist. We've emailed you, and we'll write again if a place opens up.", 'eventwright' ) ),
	'updated'   => array( 'success', __( 'Your RSVP has been updated.', 'eventwright' ) ),
	'cancelled' => array( 'success', __( 'Your RSVP has been cancelled.', 'eventwright' ) ),
	'full'      => array( 'error', __( 'Sorry, this event is full.', 'eventwright' ) ),
	'toomany'   => array( 'error', __( 'Not enough places left for that many people. Please choose fewer.', 'eventwright' ) ),
	'closed'    => array( 'error', __( 'RSVPs are closed for this event.', 'eventwright' ) ),
	'invalid'   => array( 'error', __( 'Please enter your name and a valid email address.', 'eventwright' ) ),
	'slow'      => array( 'error', __( 'Too many tries. Please wait a few minutes and try again.', 'eventwright' ) ),
	'expired'   => array( 'error', __( 'The form expired. Please try again.', 'eventwright' ) ),
	'error'     => array( 'error', __( 'Something went wrong. Please try again.', 'eventwright' ) ),
);
?>
<section class="evw-rsvp" id="evw-rsvp">
	<h2 class="evw-section-title"><?php esc_html_e( 'RSVP', 'eventwright' ); ?></h2>

	<?php if ( $args['result'] && isset( $eventwright_messages[ $args['result'] ] ) ) : ?>
		<p class="evw-notice evw-notice-<?php echo esc_attr( $eventwright_messages[ $args['result'] ][0] ); ?>" role="status"><?php echo esc_html( $eventwright_messages[ $args['result'] ][1] ); ?></p>
	<?php endif; ?>

	<?php if ( $args['cancel_attendee'] ) : ?>
		<?php if ( 'cancelled' === get_post_meta( $args['cancel_attendee']->ID, '_evwr_status', true ) ) : ?>
			<p class="evw-notice evw-notice-success"><?php esc_html_e( 'This RSVP is already cancelled.', 'eventwright' ); ?></p>
		<?php else : ?>
			<form class="evw-cancel-form" method="post" action="<?php echo esc_url( $args['action'] ); ?>">
				<p>
					<?php
					/* translators: %s: attendee name */
					echo esc_html( sprintf( __( 'Cancel the RSVP for %s?', 'eventwright' ), get_the_title( $args['cancel_attendee'] ) ) );
					?>
				</p>
				<input type="hidden" name="action" value="evwr_rsvp_cancel">
				<input type="hidden" name="evwr_token" value="<?php echo esc_attr( $args['cancel_token'] ); ?>">
				<?php wp_nonce_field( 'evwr_rsvp_cancel', '_evwr_cancel_nonce' ); ?>
				<button type="submit" class="evw-btn evw-btn-primary"><?php esc_html_e( 'Yes, cancel my RSVP', 'eventwright' ); ?></button>
			</form>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( null !== $args['remaining'] && ! $args['closed'] ) : ?>
		<p class="evw-rsvp-count">
			<?php
			if ( $args['remaining'] > 0 ) {
				/* translators: %d: places left */
				echo esc_html( sprintf( _n( '%d place left', '%d places left', $args['remaining'], 'eventwright' ), $args['remaining'] ) );
			} elseif ( ! empty( $args['waitlist'] ) ) {
				esc_html_e( 'This event is full. You can join the waitlist and we will email you if a place opens up.', 'eventwright' );
			} else {
				esc_html_e( 'This event is full.', 'eventwright' );
			}
			?>
		</p>
	<?php endif; ?>

	<?php if ( 'waitlisted' === $args['result'] ) : ?>
		<p class="evw-rsvp-again"><?php esc_html_e( 'To leave the waitlist, use the link in your email.', 'eventwright' ); ?></p>
	<?php elseif ( in_array( $args['result'], array( 'done', 'updated' ), true ) ) : ?>
		<p class="evw-rsvp-again">
			<?php esc_html_e( 'To change or cancel, use the link in your confirmation email.', 'eventwright' ); ?>
			<?php if ( ! $args['closed'] && ( null === $args['remaining'] || $args['remaining'] > 0 ) ) : ?>
				<a href="<?php echo esc_url( remove_query_arg( 'evwr_rsvp' ) . '#evw-rsvp' ); ?>"><?php esc_html_e( 'RSVP for someone else', 'eventwright' ); ?></a>
			<?php endif; ?>
		</p>
	<?php elseif ( $args['closed'] ) : ?>
		<p class="evw-rsvp-closed"><?php esc_html_e( 'RSVPs are closed for this event.', 'eventwright' ); ?></p>
	<?php elseif ( null === $args['remaining'] || $args['remaining'] > 0 || ! empty( $args['waitlist'] ) ) : ?>
		<form class="evw-rsvp-form" method="post" action="<?php echo esc_url( $args['action'] ); ?>">
			<input type="hidden" name="action" value="evwr_rsvp">
			<input type="hidden" name="evwr_event" value="<?php echo esc_attr( (string) $eventwright_id ); ?>">
			<input type="hidden" name="evwr_occurrence" value="<?php echo esc_attr( $args['occurrence_key'] ); ?>">
			<?php wp_nonce_field( 'evwr_rsvp_' . $eventwright_id, '_evwr_nonce' ); ?>
			<div class="evw-hp" aria-hidden="true">
				<label><?php esc_html_e( 'Leave this empty', 'eventwright' ); ?> <input type="text" name="evwr_website" value="" tabindex="-1" autocomplete="off"></label>
			</div>
			<p class="evw-field">
				<label for="evw-name-<?php echo esc_attr( (string) $eventwright_id ); ?>"><?php esc_html_e( 'Name', 'eventwright' ); ?></label>
				<input type="text" id="evw-name-<?php echo esc_attr( (string) $eventwright_id ); ?>" name="evwr_name" required maxlength="120" autocomplete="name">
			</p>
			<p class="evw-field">
				<label for="evw-email-<?php echo esc_attr( (string) $eventwright_id ); ?>"><?php esc_html_e( 'Email', 'eventwright' ); ?></label>
				<input type="email" id="evw-email-<?php echo esc_attr( (string) $eventwright_id ); ?>" name="evwr_email" required maxlength="190" autocomplete="email">
			</p>
			<?php if ( $args['collect_phone'] ) : ?>
				<p class="evw-field">
					<label for="evw-phone-<?php echo esc_attr( (string) $eventwright_id ); ?>"><?php esc_html_e( 'Phone (optional)', 'eventwright' ); ?></label>
					<input type="tel" id="evw-phone-<?php echo esc_attr( (string) $eventwright_id ); ?>" name="evwr_phone" maxlength="40" autocomplete="tel">
				</p>
			<?php endif; ?>
			<?php if ( $args['max_per'] > 1 ) : ?>
				<p class="evw-field evw-field-guests">
					<label for="evw-guests-<?php echo esc_attr( (string) $eventwright_id ); ?>"><?php esc_html_e( 'How many people (including you)?', 'eventwright' ); ?></label>
					<select id="evw-guests-<?php echo esc_attr( (string) $eventwright_id ); ?>" name="evwr_guests">
						<?php for ( $eventwright_i = 1; $eventwright_i <= $args['max_per']; $eventwright_i++ ) : ?>
							<option value="<?php echo esc_attr( (string) $eventwright_i ); ?>"><?php echo esc_html( (string) $eventwright_i ); ?></option>
						<?php endfor; ?>
					</select>
				</p>
			<?php else : ?>
				<input type="hidden" name="evwr_guests" value="1">
			<?php endif; ?>
			<?php
			/**
			 * Fires inside the RSVP form, just before the submit button. Add-ons can print extra fields here.
			 *
			 * @param int        $event_id   Event ID.
			 * @param array|null $occurrence Occurrence row being shown.
			 */
			do_action( 'eventwright_rsvp_form_before_submit', $eventwright_id, $args['occurrence'] );
			?>
			<p class="evw-field evw-submit">
				<button type="submit" class="evw-btn evw-btn-primary"><?php echo ! empty( $args['waitlist'] ) ? esc_html__( 'Join the waitlist', 'eventwright' ) : esc_html__( "I'm going", 'eventwright' ); ?></button>
			</p>
		</form>
	<?php endif; ?>
</section>
