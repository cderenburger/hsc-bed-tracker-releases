<?php
/**
 * Plugin Name:       HSC Bed Tracker
 * Description:       Shared bed board, shelter "Update today" screen, bed holds and shelter referral lists for the Housing Solutions Center.
 * Version:           0.6.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Housing Solutions Center
 * Update URI:        https://github.com/cderenburger/hsc-bed-tracker-releases
 * License:           GPL-2.0-or-later
 * Text Domain:       hsc-bed-tracker
 * Domain Path:       /languages
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

define( 'HSC_BT_VERSION', '0.6.0' );
define( 'HSC_BT_DB_VERSION', '15' );
define( 'HSC_BT_FILE', __FILE__ );
define( 'HSC_BT_DIR', plugin_dir_path( __FILE__ ) );
define( 'HSC_BT_URL', plugin_dir_url( __FILE__ ) );

require_once HSC_BT_DIR . 'includes/class-freshness.php';
require_once HSC_BT_DIR . 'includes/class-settings.php';
require_once HSC_BT_DIR . 'includes/class-roles.php';
require_once HSC_BT_DIR . 'includes/class-fields.php';
require_once HSC_BT_DIR . 'includes/class-post-types.php';
require_once HSC_BT_DIR . 'includes/class-log.php';
require_once HSC_BT_DIR . 'includes/class-events.php';
require_once HSC_BT_DIR . 'includes/class-data.php';
require_once HSC_BT_DIR . 'includes/class-rooms.php';
require_once HSC_BT_DIR . 'includes/class-referrals.php';
require_once HSC_BT_DIR . 'includes/class-install.php';
require_once HSC_BT_DIR . 'includes/class-access.php';
require_once HSC_BT_DIR . 'includes/class-actions.php';
require_once HSC_BT_DIR . 'includes/class-screens.php';
require_once HSC_BT_DIR . 'includes/class-beds.php';
require_once HSC_BT_DIR . 'includes/class-rest.php';
require_once HSC_BT_DIR . 'includes/class-cron.php';
require_once HSC_BT_DIR . 'includes/class-admin.php';
require_once HSC_BT_DIR . 'includes/class-updates.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once HSC_BT_DIR . 'includes/class-cli.php';
}

register_activation_hook( __FILE__, array( 'HSC_BT_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'HSC_BT_Install', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'hsc-bed-tracker', false, dirname( plugin_basename( HSC_BT_FILE ) ) . '/languages' );
		HSC_BT_Install::maybe_upgrade();
		HSC_BT_Post_Types::init();
		HSC_BT_Access::init();
		HSC_BT_Actions::init();
		HSC_BT_Screens::init();
		HSC_BT_Beds::init();
		HSC_BT_Rest::init();
		HSC_BT_Cron::init();
		HSC_BT_Admin::init();
		HSC_BT_Updates::init();
	}
);
