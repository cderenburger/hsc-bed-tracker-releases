<?php
/**
 * WP-CLI commands.
 *
 *   wp hsc seed-demo   Add demo agencies, programs, bed types and users (local test sites only).
 *   wp hsc daily       Run the daily tasks now.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

require_once HSC_BT_DIR . 'includes/class-demo.php';

WP_CLI::add_command(
	'hsc seed-demo',
	static function () {
		foreach ( HSC_BT_Demo::seed() as $line ) {
			WP_CLI::log( $line );
		}
		WP_CLI::success( 'Demo data ready. Demo users share the password: ' . HSC_BT_Demo::PASSWORD );
	}
);

WP_CLI::add_command(
	'hsc daily',
	static function () {
		$r = HSC_BT_Cron::run();
		WP_CLI::success( sprintf( 'Auto-closed %d, deleted %d, sent %d emails.', $r['closed'], $r['purged'], $r['emails'] ) );
	}
);
