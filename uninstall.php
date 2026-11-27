<?php
/**
 * Uninstall: removes data only when the site owner asked for it in Settings.
 *
 * @package Eventwright
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$eventwright_settings = get_option( 'evwr_settings', array() );
if ( empty( $eventwright_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;

foreach ( array( 'evwr_event', 'evwr_venue', 'evwr_organizer', 'evwr_attendee' ) as $eventwright_type ) {
	do {
		$eventwright_ids = get_posts(
			array(
				'post_type'      => $eventwright_type,
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $eventwright_ids as $eventwright_id ) {
			wp_delete_post( $eventwright_id, true );
		}
	} while ( $eventwright_ids );
}

$eventwright_terms = get_terms(
	array(
		'taxonomy'   => 'evwr_event_cat',
		'hide_empty' => false,
		'fields'     => 'ids',
	)
);
if ( is_array( $eventwright_terms ) ) {
	foreach ( $eventwright_terms as $eventwright_term ) {
		wp_delete_term( $eventwright_term, 'evwr_event_cat' );
	}
}

$eventwright_page = isset( $eventwright_settings['events_page_id'] ) ? (int) $eventwright_settings['events_page_id'] : 0;
if ( $eventwright_page ) {
	wp_delete_post( $eventwright_page, true );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing our own table.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}evwr_occurrences" );

foreach ( array( 'evwr_settings', 'evwr_db_version', 'evwr_flush_rewrites', 'evwr_activated_at', 'evwr_tec_import_report', 'evwr_tec_import_state', 'evwr_ics_imports' ) as $eventwright_option ) {
	delete_option( $eventwright_option );
}
// Short-lived transients (import previews, address lookups, sign-up rate limits).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing our own transients.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_evwr_' ) . '%', $wpdb->esc_like( '_transient_timeout_evwr_' ) . '%' ) );
wp_clear_scheduled_hook( 'evwr_extend_recurrences' );
