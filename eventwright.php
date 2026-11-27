<?php
/**
 * Plugin Name:       Eventwright – Events Calendar & RSVP
 * Plugin URI:        https://wordpress.org/plugins/eventwright/
 * Description:       A fast, theme-friendly events calendar with recurring events, RSVP and calendar feeds. Moves your events from The Events Calendar in one click and keeps your old links working.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Eventwright
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       eventwright
 *
 * @package Eventwright
 */

defined( 'ABSPATH' ) || exit;

define( 'EVWR_VERSION', '1.1.0' );
define( 'EVWR_DB_VERSION', '2' );
define( 'EVWR_FILE', __FILE__ );
define( 'EVWR_DIR', plugin_dir_path( __FILE__ ) );
define( 'EVWR_URL', plugin_dir_url( __FILE__ ) );

require_once EVWR_DIR . 'includes/functions.php';
require_once EVWR_DIR . 'includes/class-settings.php';
require_once EVWR_DIR . 'includes/class-post-types.php';
require_once EVWR_DIR . 'includes/class-recurrence.php';
require_once EVWR_DIR . 'includes/class-occurrences.php';
require_once EVWR_DIR . 'includes/class-views.php';
require_once EVWR_DIR . 'includes/class-frontend.php';
require_once EVWR_DIR . 'includes/class-blocks.php';
require_once EVWR_DIR . 'includes/class-ical.php';
require_once EVWR_DIR . 'includes/class-maps.php';
require_once EVWR_DIR . 'includes/class-rsvp.php';
require_once EVWR_DIR . 'includes/class-compat-tec.php';
require_once EVWR_DIR . 'includes/class-privacy.php';
require_once EVWR_DIR . 'includes/class-rest.php';
require_once EVWR_DIR . 'includes/class-plugin.php';

if ( is_admin() ) {
	require_once EVWR_DIR . 'includes/admin/class-admin.php';
	require_once EVWR_DIR . 'includes/admin/class-editor.php';
	require_once EVWR_DIR . 'includes/admin/class-meta-boxes.php';
	require_once EVWR_DIR . 'includes/admin/class-settings-page.php';
	require_once EVWR_DIR . 'includes/admin/class-attendees-admin.php';
}
// The importer also runs from WP-CLI and admin-ajax.
if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	foreach ( array( 'class-importer-tec.php', 'class-importer-page.php', 'class-importer-ics.php', 'class-importer-ics-page.php' ) as $eventwright_file ) {
		if ( file_exists( EVWR_DIR . 'includes/importer/' . $eventwright_file ) ) {
			require_once EVWR_DIR . 'includes/importer/' . $eventwright_file;
		}
	}
}

register_activation_hook( __FILE__, array( 'Eventwright\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Eventwright\\Plugin', 'deactivate' ) );

Eventwright\Plugin::instance();
