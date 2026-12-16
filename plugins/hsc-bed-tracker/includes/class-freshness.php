<?php
/**
 * Freshness ("stale") rules. Pure PHP with no WordPress calls, so it can be unit tested.
 *
 * Rule from the spec:
 * - Within schedule = fresh.
 * - One update cycle late = amber.
 * - Two or more cycles late = red ("call to confirm").
 * Counts are never zeroed automatically.
 *
 * Schedules:
 * - "weekdays": due every weekday (Mon-Fri). A count confirmed on Thursday is still fresh on Friday;
 *   it is amber on Monday (Friday was missed) and red on Tuesday (Friday and Monday were missed).
 * - "weekly": fresh for 7 days, amber up to 14 days, red after that.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || defined( 'HSC_BT_TESTING' ) || exit;

final class HSC_BT_Freshness {

	public const FRESH = 'fresh';
	public const AMBER = 'amber';
	public const RED   = 'red';
	public const NEVER = 'never';

	/**
	 * Work out how stale a count is.
	 *
	 * @param int|null      $verified_ts Unix time of the last confirmation, or null if never.
	 * @param int           $now_ts      Unix time now.
	 * @param string        $schedule    'weekdays' or 'weekly'.
	 * @param \DateTimeZone $tz          Site time zone.
	 * @return array{level:string,missed:int}
	 */
	public static function level( ?int $verified_ts, int $now_ts, string $schedule, \DateTimeZone $tz ): array {
		if ( empty( $verified_ts ) ) {
			return array( 'level' => self::NEVER, 'missed' => 0 );
		}

		if ( 'weekly' === $schedule ) {
			$days = (int) floor( max( 0, $now_ts - $verified_ts ) / DAY_IN_SECONDS_SAFE );
			if ( $days <= 7 ) {
				return array( 'level' => self::FRESH, 'missed' => 0 );
			}
			if ( $days <= 14 ) {
				return array( 'level' => self::AMBER, 'missed' => 1 );
			}
			return array( 'level' => self::RED, 'missed' => (int) floor( ( $days - 1 ) / 7 ) );
		}

		$missed = self::missed_weekdays( $verified_ts, $now_ts, $tz );
		if ( 0 === $missed ) {
			return array( 'level' => self::FRESH, 'missed' => 0 );
		}
		if ( 1 === $missed ) {
			return array( 'level' => self::AMBER, 'missed' => 1 );
		}
		return array( 'level' => self::RED, 'missed' => $missed );
	}

	/**
	 * Count weekdays strictly after the verified date and strictly before today.
	 */
	public static function missed_weekdays( int $verified_ts, int $now_ts, \DateTimeZone $tz ): int {
		$day   = ( new \DateTimeImmutable( '@' . $verified_ts ) )->setTimezone( $tz )->setTime( 0, 0 );
		$today = ( new \DateTimeImmutable( '@' . $now_ts ) )->setTimezone( $tz )->setTime( 0, 0 );

		$missed = 0;
		$day    = $day->modify( '+1 day' );
		// Cap the loop so a very old date can't spin for long.
		$guard = 0;
		while ( $day < $today && $guard < 400 ) {
			if ( (int) $day->format( 'N' ) <= 5 ) {
				++$missed;
			}
			$day = $day->modify( '+1 day' );
			++$guard;
		}
		return $missed;
	}

	/**
	 * Count business days (Mon-Fri) that have fully passed since a time.
	 * Used for the "no intake scheduled after 2 business days" flag.
	 */
	public static function business_days_since( int $from_ts, int $now_ts, \DateTimeZone $tz ): int {
		$from  = ( new \DateTimeImmutable( '@' . $from_ts ) )->setTimezone( $tz );
		$now   = ( new \DateTimeImmutable( '@' . $now_ts ) )->setTimezone( $tz );
		$count = 0;
		$day   = $from->modify( '+1 day' );
		$guard = 0;
		while ( $day <= $now && $guard < 400 ) {
			if ( (int) $day->format( 'N' ) <= 5 ) {
				++$count;
			}
			$day = $day->modify( '+1 day' );
			++$guard;
		}
		return $count;
	}
}

if ( ! defined( 'DAY_IN_SECONDS_SAFE' ) ) {
	define( 'DAY_IN_SECONDS_SAFE', 86400 );
}
