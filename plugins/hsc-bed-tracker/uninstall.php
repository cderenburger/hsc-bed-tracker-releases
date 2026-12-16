<?php
/**
 * Runs when the plugin is deleted (not just deactivated) from the Plugins screen.
 * Removes roles, settings and the referral and log tables. Programs, bed types and the
 * reporting events table (wp_hsc_events) are left in place so history is not lost by accident.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

require_once __DIR__ . '/includes/class-roles.php';
HSC_BT_Roles::uninstall();

delete_option( 'hsc_bt_settings' );
delete_option( 'hsc_bt_db_version' );
delete_option( 'hsc_bt_pages' );
// Update checker bookkeeping (see includes/class-updates.php).
delete_option( 'external_updates-hsc-bed-tracker' );
delete_option( 'puc_external_updates_theme-hsc' );
wp_clear_scheduled_hook( 'hsc_bt_daily' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}hsc_referrals, {$wpdb->prefix}hsc_log" );
