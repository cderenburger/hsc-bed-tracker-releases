<?php
/**
 * Activity log: who changed what and when. Stores record numbers only, never client details.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Log {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hsc_log';
	}

	public static function add( string $object_type, int $object_id, int $program_id, string $action, string $detail = '' ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'  => current_time( 'mysql', true ),
				'user_id'     => get_current_user_id(),
				'program_id'  => $program_id,
				'object_type' => substr( $object_type, 0, 20 ),
				'object_id'   => $object_id,
				'action'      => substr( $action, 0, 40 ),
				'detail'      => substr( $detail, 0, 255 ),
			),
			array( '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
		);
	}

	public static function recent( int $limit = 200, int $program_id = 0 ): array {
		global $wpdb;
		$table = self::table();
		if ( $program_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE program_id = %d ORDER BY id DESC LIMIT %d", $program_id, $limit ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) );
	}

	/** Delete log rows older than N days. */
	public static function purge( int $days ): void {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 30, $days ) * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}
}
