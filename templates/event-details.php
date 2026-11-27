<?php
/**
 * Event details box shown on single event pages.
 *
 * Copy to yourtheme/eventwright/event-details.php to change it.
 *
 * @package Eventwright
 *
 * @var array $args {
 *     @type array        $event      Event data from eventwright_get_event().
 *     @type array|null   $occurrence Occurrence row being shown.
 *     @type array|null   $venue      Venue data.
 *     @type array        $organizers Organizer data.
 *     @type WP_Term[]|false $categories Categories.
 *     @type bool         $is_past    Occurrence is over.
 *     @type bool         $recurring  Event has several dates.
 *     @type string       $rule_text  Repeat rule in words.
 * }
 */

defined( 'ABSPATH' ) || exit;

$eventwright_event = $args['event'];
$eventwright_occ   = $args['occurrence'];
$eventwright_venue = $args['venue'];
$eventwright_label = eventwright_status_label( $eventwright_event['status'] );
?>
<div class="evw-details<?php echo $args['is_past'] ? ' evw-is-past' : ''; ?>">
	<?php if ( $eventwright_label ) : ?>
		<p class="evw-status-note evw-status-<?php echo esc_attr( $eventwright_event['status'] ); ?>"><strong><?php echo esc_html( $eventwright_label ); ?></strong></p>
	<?php endif; ?>
	<?php if ( $args['is_past'] ) : ?>
		<p class="evw-past-note"><?php esc_html_e( 'This event has passed.', 'eventwright' ); ?></p>
	<?php endif; ?>

	<dl class="evw-details-list">
		<?php if ( $eventwright_occ ) : ?>
			<div class="evw-detail evw-detail-when">
				<dt><?php esc_html_e( 'When', 'eventwright' ); ?></dt>
				<dd>
					<time datetime="<?php echo esc_attr( eventwright_iso8601( $eventwright_occ['start_local'], $eventwright_event['timezone'], (bool) $eventwright_occ['all_day'] ) ); ?>"><?php echo esc_html( eventwright_format_when( $eventwright_occ['start_local'], $eventwright_occ['end_local'], (bool) $eventwright_occ['all_day'], $eventwright_event['timezone'] ) ); ?></time>
					<?php if ( $args['rule_text'] ) : ?>
						<span class="evw-rule"><?php echo esc_html( $args['rule_text'] ); ?></span>
					<?php endif; ?>
				</dd>
			</div>
		<?php endif; ?>

		<?php if ( $eventwright_venue ) : ?>
			<div class="evw-detail evw-detail-where">
				<dt><?php esc_html_e( 'Where', 'eventwright' ); ?></dt>
				<dd>
					<?php if ( $eventwright_venue['url'] ) : ?>
						<a href="<?php echo esc_url( $eventwright_venue['url'] ); ?>"><?php echo esc_html( $eventwright_venue['name'] ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $eventwright_venue['name'] ); ?>
					<?php endif; ?>
					<?php if ( $eventwright_venue['full_address'] ) : ?>
						<span class="evw-address"><?php echo esc_html( $eventwright_venue['full_address'] ); ?></span>
					<?php endif; ?>
					<?php $eventwright_map = eventwright_venue_map_url( $eventwright_venue ); ?>
					<?php if ( $eventwright_map ) : ?>
						<a class="evw-map-link" href="<?php echo esc_url( $eventwright_map ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Map', 'eventwright' ); ?></a>
					<?php endif; ?>
					<?php echo Eventwright\Maps::button( $eventwright_venue ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in Maps::button(). ?>
				</dd>
			</div>
		<?php endif; ?>

		<?php if ( $eventwright_event['online_url'] ) : ?>
			<div class="evw-detail evw-detail-online">
				<dt><?php esc_html_e( 'Online', 'eventwright' ); ?></dt>
				<dd><a href="<?php echo esc_url( $eventwright_event['online_url'] ); ?>" rel="noopener nofollow"><?php esc_html_e( 'Join online', 'eventwright' ); ?></a></dd>
			</div>
		<?php endif; ?>

		<?php $eventwright_cost = eventwright_format_cost( $eventwright_event['cost'] ); ?>
		<?php if ( $eventwright_cost ) : ?>
			<div class="evw-detail evw-detail-cost">
				<dt><?php esc_html_e( 'Cost', 'eventwright' ); ?></dt>
				<dd><?php echo esc_html( $eventwright_cost ); ?></dd>
			</div>
		<?php endif; ?>

		<?php if ( $args['organizers'] ) : ?>
			<div class="evw-detail evw-detail-organizer">
				<dt><?php echo esc_html( _n( 'Organizer', 'Organizers', count( $args['organizers'] ), 'eventwright' ) ); ?></dt>
				<dd>
					<?php
					$eventwright_links = array();
					foreach ( $args['organizers'] as $eventwright_org ) {
						$eventwright_links[] = $eventwright_org['url'] ? '<a href="' . esc_url( $eventwright_org['url'] ) . '">' . esc_html( $eventwright_org['name'] ) . '</a>' : esc_html( $eventwright_org['name'] );
					}
					echo implode( ', ', $eventwright_links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
					?>
				</dd>
			</div>
		<?php endif; ?>

		<?php if ( $eventwright_event['website'] ) : ?>
			<div class="evw-detail evw-detail-website">
				<dt><?php esc_html_e( 'Website', 'eventwright' ); ?></dt>
				<dd><a href="<?php echo esc_url( $eventwright_event['website'] ); ?>" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( $eventwright_event['website'] ) ) ); ?></a></dd>
			</div>
		<?php endif; ?>

		<?php if ( $args['categories'] && ! is_wp_error( $args['categories'] ) ) : ?>
			<div class="evw-detail evw-detail-categories">
				<dt><?php esc_html_e( 'Category', 'eventwright' ); ?></dt>
				<dd>
					<?php
					$eventwright_links = array();
					foreach ( $args['categories'] as $eventwright_term ) {
						$eventwright_link    = get_term_link( $eventwright_term );
						$eventwright_links[] = is_wp_error( $eventwright_link ) ? esc_html( $eventwright_term->name ) : '<a href="' . esc_url( $eventwright_link ) . '">' . esc_html( $eventwright_term->name ) . '</a>';
					}
					echo implode( ', ', $eventwright_links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
					?>
				</dd>
			</div>
		<?php endif; ?>
		<?php
		/**
		 * Filters extra rows added to the end of the event details list.
		 *
		 * @param array      $rows  Key => array( 'label' => string, 'content' => HTML (allowed post HTML), 'class' => optional extra CSS class ).
		 * @param array      $event Event data from eventwright_get_event().
		 * @param array|null $occ   Occurrence row being shown.
		 * @param array|null $venue Venue data.
		 */
		$eventwright_extra_rows = apply_filters( 'eventwright_event_details_rows', array(), $eventwright_event, $eventwright_occ, $eventwright_venue );
		foreach ( is_array( $eventwright_extra_rows ) ? $eventwright_extra_rows : array() as $eventwright_row_key => $eventwright_row ) :
			if ( ! is_array( $eventwright_row ) || ! isset( $eventwright_row['label'], $eventwright_row['content'] ) ) {
				continue;
			}
			?>
			<div class="evw-detail evw-detail-<?php echo esc_attr( sanitize_html_class( (string) $eventwright_row_key ) ); ?><?php echo ! empty( $eventwright_row['class'] ) ? ' ' . esc_attr( sanitize_html_class( $eventwright_row['class'] ) ) : ''; ?>">
				<dt><?php echo esc_html( $eventwright_row['label'] ); ?></dt>
				<dd><?php echo wp_kses_post( $eventwright_row['content'] ); ?></dd>
			</div>
		<?php endforeach; ?>
	</dl>

	<?php if ( $eventwright_occ && ! $args['is_past'] ) : ?>
		<p class="evw-add-to-calendar">
			<span><?php esc_html_e( 'Add to calendar:', 'eventwright' ); ?></span>
			<a href="<?php echo esc_url( Eventwright\ICal::google_event_url( $eventwright_event['id'], $eventwright_occ ) ); ?>" target="_blank" rel="noopener nofollow"><?php esc_html_e( 'Google', 'eventwright' ); ?></a>
			<span aria-hidden="true">&middot;</span>
			<a href="<?php echo esc_url( Eventwright\ICal::event_url( $eventwright_event['id'] ) ); ?>" rel="nofollow"><?php esc_html_e( 'Apple / Outlook (.ics)', 'eventwright' ); ?></a>
		</p>
	<?php endif; ?>
</div>
