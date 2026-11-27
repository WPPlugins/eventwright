<?php
/**
 * Settings screen.
 *
 * @package Eventwright
 */

namespace Eventwright\Admin;

use Eventwright\Post_Types;
use Eventwright\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page.
 */
class Settings_Page {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'after_save' ), 10, 2 );
	}

	/**
	 * Menu item.
	 */
	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . Post_Types::EVENT,
			__( 'Eventwright settings', 'eventwright' ),
			__( 'Settings', 'eventwright' ),
			'manage_options',
			'eventwright-settings',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Register the option.
	 */
	public static function register() {
		register_setting(
			'eventwright',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * Flush links when slugs or the events page change.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function after_save( $old, $new ) {
		Settings::flush();
		$keys = array( 'event_slug', 'venue_slug', 'organizer_slug', 'events_page_id', 'tec_urls', 'category_base' );
		foreach ( $keys as $k ) {
			if ( ( isset( $old[ $k ] ) ? $old[ $k ] : null ) !== ( isset( $new[ $k ] ) ? $new[ $k ] : null ) ) {
				update_option( 'evwr_flush_rewrites', 1 );
				break;
			}
		}
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 */
	private static function checkbox( $key, $label ) {
		echo '<label><input type="checkbox" name="' . esc_attr( Settings::OPTION . '[' . $key . ']' ) . '" value="1" ' . checked( (bool) Settings::get( $key ), true, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	/**
	 * Text row.
	 *
	 * @param string $key   Key.
	 * @param string $type  Type.
	 * @param string $extra Extra attributes (fixed strings only).
	 */
	private static function text( $key, $type = 'text', $extra = '' ) {
		echo '<input type="' . esc_attr( $type ) . '" id="evw-s-' . esc_attr( $key ) . '" name="' . esc_attr( Settings::OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( (string) Settings::get( $key ) ) . '" ' . $extra . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute strings.
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$opt = Settings::OPTION;
		?>
		<div class="wrap evw-settings">
			<h1><?php esc_html_e( 'Eventwright settings', 'eventwright' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'eventwright' ); ?>
				<input type="hidden" name="<?php echo esc_attr( $opt ); ?>[_form]" value="1">

				<h2><?php esc_html_e( 'Calendar', 'eventwright' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="evw-s-events_page_id"><?php esc_html_e( 'Events page', 'eventwright' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => esc_attr( $opt . '[events_page_id]' ),
									'id'                => 'evw-s-events_page_id',
									'selected'          => (int) Settings::get( 'events_page_id' ),
									'show_option_none'  => esc_html__( '— None —', 'eventwright' ),
									'option_none_value' => '0',
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'The page that shows your calendar. Add the "Events Calendar" block to it. Its address is also the base for category links.', 'eventwright' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-s-default_view"><?php esc_html_e( 'Default view', 'eventwright' ); ?></label></th>
						<td>
							<select id="evw-s-default_view" name="<?php echo esc_attr( $opt ); ?>[default_view]">
								<option value="month" <?php selected( Settings::get( 'default_view' ), 'month' ); ?>><?php esc_html_e( 'Month', 'eventwright' ); ?></option>
								<option value="week" <?php selected( Settings::get( 'default_view' ), 'week' ); ?>><?php esc_html_e( 'Week', 'eventwright' ); ?></option>
								<option value="list" <?php selected( Settings::get( 'default_view' ), 'list' ); ?>><?php esc_html_e( 'List', 'eventwright' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-s-list_per_page"><?php esc_html_e( 'Events per list page', 'eventwright' ); ?></label></th>
						<td><?php self::text( 'list_per_page', 'number', 'min="1" max="100" class="small-text"' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Map links', 'eventwright' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( $opt ); ?>[map_provider]" aria-label="<?php esc_attr_e( 'Map links', 'eventwright' ); ?>">
								<option value="google" <?php selected( Settings::get( 'map_provider' ), 'google' ); ?>><?php esc_html_e( 'Google Maps', 'eventwright' ); ?></option>
								<option value="osm" <?php selected( Settings::get( 'map_provider' ), 'osm' ); ?>><?php esc_html_e( 'OpenStreetMap', 'eventwright' ); ?></option>
								<option value="none" <?php selected( Settings::get( 'map_provider' ), 'none' ); ?>><?php esc_html_e( 'No map links', 'eventwright' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Only a link is shown. Nothing is loaded from map services.', 'eventwright' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Show a map', 'eventwright' ); ?></th>
						<td>
							<?php self::checkbox( 'show_map', __( 'Show a "Show map" button on event and venue pages (needs latitude and longitude on the venue)', 'eventwright' ) ); ?>
							<p class="description"><?php esc_html_e( 'Off by default. Nothing is loaded from OpenStreetMap until a visitor clicks the button; then their browser loads the map from openstreetmap.org, which receives their IP address and the map position.', 'eventwright' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Styles', 'eventwright' ); ?></th>
						<td><?php self::checkbox( 'load_css', __( 'Load Eventwright styles (turn off to style everything in your theme)', 'eventwright' ) ); ?></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Links', 'eventwright' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="evw-s-event_slug"><?php esc_html_e( 'Event address', 'eventwright' ); ?></label></th>
						<td><code><?php echo esc_html( home_url( '/' ) ); ?></code><?php self::text( 'event_slug', 'text', 'class="regular-text code"' ); ?><code>/my-event/</code></td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-s-venue_slug"><?php esc_html_e( 'Venue address', 'eventwright' ); ?></label></th>
						<td><code><?php echo esc_html( home_url( '/' ) ); ?></code><?php self::text( 'venue_slug', 'text', 'class="regular-text code"' ); ?><code>/my-venue/</code></td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-s-organizer_slug"><?php esc_html_e( 'Organizer address', 'eventwright' ); ?></label></th>
						<td><code><?php echo esc_html( home_url( '/' ) ); ?></code><?php self::text( 'organizer_slug', 'text', 'class="regular-text code"' ); ?><code>/my-organizer/</code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Old links', 'eventwright' ); ?></th>
						<td>
							<?php self::checkbox( 'tec_urls', __( 'Keep links from The Events Calendar working (/events/list/, /events/2026-12/, /event/name/2026-12-01/, ?ical=1, [tribe_events])', 'eventwright' ) ); ?>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Money', 'eventwright' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="evw-s-currency"><?php esc_html_e( 'Currency code', 'eventwright' ); ?></label></th>
						<td><?php self::text( 'currency', 'text', 'class="small-text" maxlength="3"' ); ?> <label for="evw-s-currency_symbol"><?php esc_html_e( 'Symbol', 'eventwright' ); ?></label> <?php self::text( 'currency_symbol', 'text', 'class="small-text" maxlength="5"' ); ?>
						<p class="description"><?php esc_html_e( 'Used to show costs and for search engines. Example: USD and $.', 'eventwright' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'RSVP', 'eventwright' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'New events', 'eventwright' ); ?></th>
						<td><?php self::checkbox( 'rsvp_default', __( 'Turn RSVP on for new events', 'eventwright' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-s-rsvp_notify_email"><?php esc_html_e( 'Send RSVP alerts to', 'eventwright' ); ?></label></th>
						<td><?php self::text( 'rsvp_notify_email', 'email', 'class="regular-text" placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '"' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="evw-s-rsvp_from_name"><?php esc_html_e( 'Email sender name', 'eventwright' ); ?></label></th>
						<td><?php self::text( 'rsvp_from_name', 'text', 'class="regular-text" placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '"' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Phone number', 'eventwright' ); ?></th>
						<td><?php self::checkbox( 'rsvp_collect_phone', __( 'Ask for a phone number (optional for guests)', 'eventwright' ) ); ?></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Removing the plugin', 'eventwright' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Data', 'eventwright' ); ?></th>
						<td><?php self::checkbox( 'delete_on_uninstall', __( 'Delete all events, venues, organizers and RSVPs when the plugin is deleted', 'eventwright' ) ); ?></td>
					</tr>
				</table>

				<?php
				/**
				 * Fires inside the settings form, above the save button. Add-ons print their own sections here
				 * (use field names like evwr_settings[your_key] and accept the keys with the eventwright_settings_sanitize filter).
				 *
				 * @param string $option_name Name of the settings option, 'evwr_settings'.
				 */
				do_action( 'eventwright_settings_sections', Settings::OPTION );
				?>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
