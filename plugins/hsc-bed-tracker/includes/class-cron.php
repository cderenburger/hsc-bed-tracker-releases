<?php
/**
 * Daily housekeeping: auto-close quiet referrals, delete old closed ones,
 * and send reminder emails for out-of-date counts.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Cron {

	public const HOOK = 'hsc_bt_daily';

	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			// Next 7:00 am site time.
			$next = new DateTimeImmutable( 'today 07:00', wp_timezone() );
			if ( $next->getTimestamp() < time() ) {
				$next = $next->modify( '+1 day' );
			}
			wp_schedule_event( $next->getTimestamp(), 'daily', self::HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function run(): array {
		$snapshot = HSC_BT_Events::daily_snapshot(); // Before auto-close, so it shows the lists as staff left them.
		self::flag_holds();
		$closed = HSC_BT_Referrals::autoclose();
		$purged = HSC_BT_Referrals::purge();
		HSC_BT_Log::purge( 730 );
		$emails = 0;
		$today  = (int) wp_date( 'N' );
		// Stale flags and reminders go out once per weekday, even if the tasks run twice.
		$day = wp_date( 'Y-m-d' );
		if ( $today <= 5 && get_option( 'hsc_bt_last_morning' ) !== $day ) {
			update_option( 'hsc_bt_last_morning', $day, false );
			self::flag_stale();
			if ( HSC_BT_Settings::get( 'stale_emails' ) ) {
				$emails = self::stale_reminders();
			}
		}
		return compact( 'closed', 'purged', 'emails', 'snapshot' );
	}

	/** Record each hold that has passed the "no intake scheduled" limit (once per hold). */
	public static function flag_holds(): void {
		global $wpdb;
		$table = HSC_BT_Referrals::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE stage = 'held'" );
		foreach ( (array) $rows as $r ) {
			if ( HSC_BT_Referrals::is_flagged( $r ) && ! HSC_BT_Events::exists( 'hold_flagged', (int) $r->id ) ) {
				HSC_BT_Events::record(
					'hold_flagged',
					array(
						'program_id'   => (int) $r->program_id,
						'bed_group_id' => (int) $r->bed_group_id,
						'referral_id'  => (int) $r->id,
						'user_id'      => 0,
						'data'         => array( 'business_days' => HSC_BT_Freshness::business_days_since( strtotime( $r->held_at . ' UTC' ), time(), wp_timezone() ), 'referred_by' => (int) $r->created_by ),
					)
				);
			}
		}
	}

	/** Record programs whose counts are late (amber) or out of date (red) at the morning check. */
	public static function flag_stale(): void {
		foreach ( HSC_BT_Data::all_programs( 'beds' ) as $p ) {
			$ts       = (int) get_post_meta( $p->ID, '_hsc_verified_at', true );
			$schedule = (string) HSC_BT_Data::meta( $p->ID, 'update_schedule' ) ?: 'weekdays';
			$f        = HSC_BT_Freshness::level( $ts ?: null, time(), $schedule, wp_timezone() );
			if ( HSC_BT_Freshness::FRESH !== $f['level'] ) {
				HSC_BT_Events::record( 'stale_flagged', array( 'program_id' => $p->ID, 'user_id' => 0, 'data' => array( 'level' => $f['level'], 'missed' => $f['missed'], 'schedule' => $schedule ) ) );
			}
		}
	}

	/** Email shelter staff whose counts are red. HSC gets one summary. */
	public static function stale_reminders(): int {
		$red = array();
		foreach ( HSC_BT_Data::all_programs( 'beds' ) as $p ) {
			if ( 'red' === HSC_BT_Data::freshness( $p->ID )['level'] ) {
				$red[] = $p;
			}
		}
		if ( ! $red ) {
			return 0;
		}

		$sent    = 0;
		$link    = HSC_BT_Install::page_url( 'update' );
		$by_user = array();
		foreach ( $red as $p ) {
			$agency = HSC_BT_Data::program_agency( $p->ID );
			if ( ! $agency ) {
				continue;
			}
			$users = get_users(
				array(
					'role'       => 'hsc_shelter_staff',
					'meta_key'   => 'hsc_agency_id', // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => $agency, // phpcs:ignore WordPress.DB.SlowDBQuery
					'fields'     => array( 'ID', 'user_email' ),
				)
			);
			foreach ( $users as $u ) {
				$by_user[ $u->user_email ][] = HSC_BT_Data::plain_title( $p->ID );
			}
		}

		foreach ( $by_user as $email => $titles ) {
			$body  = __( 'These bed counts have not been confirmed for two or more update cycles, so navigators see them as out of date:', 'hsc-bed-tracker' ) . "\n\n";
			$body .= '- ' . implode( "\n- ", $titles ) . "\n\n";
			/* translators: %s: link */
			$body .= sprintf( __( 'Update or confirm them here (one tap if nothing changed): %s', 'hsc-bed-tracker' ), $link ) . "\n";
			if ( wp_mail( $email, __( 'Bed counts need confirming', 'hsc-bed-tracker' ), $body ) ) {
				++$sent;
				HSC_BT_Events::record( 'reminder_sent', array( 'user_id' => 0, 'data' => array( 'to_role' => 'hsc_shelter_staff', 'programs' => $titles ) ) );
			}
		}

		$hsc = (string) HSC_BT_Settings::get( 'hsc_email' );
		if ( $hsc ) {
			$titles = array_map( static fn( $p ) => HSC_BT_Data::plain_title( $p->ID ), $red );
			$body   = __( 'Programs with out-of-date bed counts today:', 'hsc-bed-tracker' ) . "\n\n- " . implode( "\n- ", $titles ) . "\n";
			if ( wp_mail( $hsc, __( 'Out-of-date bed counts', 'hsc-bed-tracker' ), $body ) ) {
				++$sent;
				HSC_BT_Events::record( 'reminder_sent', array( 'user_id' => 0, 'data' => array( 'to_role' => 'hsc_summary', 'programs' => $titles ) ) );
			}
		}
		return $sent;
	}
}
