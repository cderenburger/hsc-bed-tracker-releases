<?php
/**
 * Reporting events: an append-only record of what happened, for the Phase 2 reports
 * (demand vs supply by bed type, timeliness, no-shows, and who is or isn't updating).
 *
 * Rules:
 * - Rows are only ever inserted. Nothing in the plugin updates or deletes them, and they
 *   are kept when referrals are purged.
 * - No client names, HMIS IDs, referral codes or contact details. Household makeup and
 *   vulnerability score are kept so demand can be described without identifying anyone.
 * - Bed type and population are copied as text at the time of the event, so renaming a
 *   bed type later doesn't rewrite history.
 *
 * Event names:
 *   count_changed      Empty count for a bed type changed (old_value -> new_value).
 *   count_confirmed    A program's counts were confirmed. data.no_change = 1 for "No change".
 *   dropin_status      Drop-in status set (data.status).
 *   daily_snapshot     One per bed type per day: data.empty, open, held, capacity, list_by_stage.
 *   referral_created   data.adults, children, needs, vuln_score, accepted, accepted_types, barriers, held (0/1).
 *   referral_types_changed  The shelter changed the bed types a household can use (data.from, to, hold).
 *   referral_stage     Stage change: data.from, to, intake_date, has_bed.
 *   hold_placed        A bed was held for a referral.
 *   hold_released      A held bed was freed (data.why: no_show, removed, auto_closed, hold_moved, type_removed).
 *   referral_no_show   A no-show (data.count = this household's no-shows so far).
 *   no_show_undone     The shelter took back a no-show within 15 minutes (new_value = no-shows now).
 *   referral_closed    data.reason: moved_in or one of HSC_BT_Referrals::close_reasons(), or auto_closed.
 *   hold_flagged       A hold passed the "no intake scheduled" limit (logged once per hold).
 *   stale_flagged      A program's counts were amber or red at the morning check (data.level, missed).
 *   reminder_sent      A stale-count reminder email went out (data.to_role, programs).
 *   room_changed       A flexible room changed (data.room, size, ada, from and to {state, spots,
 *                      families, singles}, use_switched = 1 when who it can take changed, via).
 *   bed_type_changed   A bed type was added, changed, retired or brought back on Beds and rooms
 *                      (data.action created|updated|retired|restored, changed[], unit,
 *                      rooms_added, rooms_removed, rooms_changed).
 *   hold_placed / hold_released on room and flexible-room bed types also carry data.unit, room,
 *                      room_size, whole_room and over_size.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Events {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hsc_events';
	}

	/**
	 * Record one event.
	 *
	 * @param string $event Event name.
	 * @param array  $ctx   program_id, bed_group_id, referral_id, old_value, new_value, data (array), user_id.
	 */
	public static function record( string $event, array $ctx = array() ): void {
		global $wpdb;

		$bed_group_id = (int) ( $ctx['bed_group_id'] ?? 0 );
		$program_id   = (int) ( $ctx['program_id'] ?? 0 );
		if ( ! $program_id && $bed_group_id ) {
			$program_id = HSC_BT_Data::bed_group_program( $bed_group_id );
		}
		$user_id = (int) ( $ctx['user_id'] ?? get_current_user_id() );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'   => current_time( 'mysql', true ),
				'event'        => substr( $event, 0, 30 ),
				'user_id'      => $user_id,
				'user_agency'  => $user_id ? HSC_BT_Data::user_agency( $user_id ) : 0,
				'user_role'    => $user_id ? self::role_of( $user_id ) : 'system',
				'agency_id'    => $program_id ? HSC_BT_Data::program_agency( $program_id ) : 0,
				'program_id'   => $program_id,
				'bed_group_id' => $bed_group_id,
				'bed_type'     => $bed_group_id ? self::bed_type_text( $bed_group_id ) : '',
				'population'   => $bed_group_id ? mb_substr( HSC_BT_Data::term_list( $bed_group_id, 'hsc_population' ), 0, 190 ) : '',
				'referral_id'  => (int) ( $ctx['referral_id'] ?? 0 ),
				'old_value'    => isset( $ctx['old_value'] ) ? (int) $ctx['old_value'] : null,
				'new_value'    => isset( $ctx['new_value'] ) ? (int) $ctx['new_value'] : null,
				'data'         => isset( $ctx['data'] ) ? wp_json_encode( $ctx['data'] ) : '',
			)
		);
	}

	/** "Lower bunk (Bed; Lower bunk)" */
	public static function bed_type_text( int $bed_group_id ): string {
		$terms = trim( HSC_BT_Data::term_list( $bed_group_id, 'hsc_unit_type' ) . '; ' . HSC_BT_Data::term_list( $bed_group_id, 'hsc_bed_feature' ), '; ' );
		$text  = HSC_BT_Data::plain_title( $bed_group_id ) . ( $terms ? ' (' . $terms . ')' : '' );
		return mb_substr( $text, 0, 190 );
	}

	private static function role_of( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}
		foreach ( array( 'administrator', 'hsc_lead', 'hsc_outreach', 'hsc_navigator', 'hsc_viewer', 'hsc_shelter_staff', 'hsc_landlord' ) as $role ) {
			if ( in_array( $role, (array) $user->roles, true ) ) {
				return $role;
			}
		}
		return (string) ( $user->roles[0] ?? '' );
	}

	/** Household fields that are safe to keep for reporting. */
	public static function household( object $r ): array {
		return array(
			'adults'       => (int) $r->adults,
			'children'     => (int) $r->children,
			'needs'        => array_values( array_filter( explode( ',', (string) $r->needs ) ) ),
			'vuln_score'   => null === $r->vuln_score ? null : (int) $r->vuln_score,
			// Bed types the household can use: demand by bed type, without double-counting households.
			'accepted'       => HSC_BT_Referrals::accepted( $r ),
			'accepted_types' => array_map( array( __CLASS__, 'bed_type_text' ), HSC_BT_Referrals::accepted( $r ) ),
			// Barriers to work on (not reasons a shelter was ruled out), e.g. pet_not_accepted.
			'barriers'       => HSC_BT_Referrals::barriers( $r ),
			'referred_by'    => (int) $r->created_by,
		);
	}

	/** Has this event already been recorded for a referral? (for once-only flags) */
	public static function exists( string $event, int $referral_id ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event = %s AND referral_id = %d LIMIT 1", $event, $referral_id ) );
	}

	/** Has a snapshot already been taken today (site time)? */
	public static function snapshot_taken_today(): bool {
		global $wpdb;
		$table = self::table();
		$start = ( new DateTimeImmutable( 'today', wp_timezone() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event = 'daily_snapshot' AND created_at >= %s LIMIT 1", $start ) );
	}

	/**
	 * Daily snapshot: one row per bed type, with empty, open, held and total beds, and the
	 * length of that bed type's list by stage. A household that accepts several bed types is
	 * counted on each of their lists (list_total), and once in households_only_here when this
	 * is the only type it can use.
	 */
	public static function daily_snapshot(): int {
		global $wpdb;
		if ( self::snapshot_taken_today() ) {
			return 0;
		}
		HSC_BT_Data::flush_cache();
		$table = HSC_BT_Referrals::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} WHERE stage IN ('waiting','held','intake_scheduled','intake_done')" );
		$lists = array();
		$only  = array();
		foreach ( (array) $rows as $row ) {
			$on = HSC_BT_Referrals::lists_of( $row );
			foreach ( $on as $g ) {
				$lists[ (int) $row->program_id ][ $g ][ $row->stage ] = ( $lists[ (int) $row->program_id ][ $g ][ $row->stage ] ?? 0 ) + 1;
			}
			if ( 1 === count( $on ) ) {
				$only[ $on[0] ] = ( $only[ $on[0] ] ?? 0 ) + 1;
			}
		}

		$n = 0;
		foreach ( HSC_BT_Data::all_programs( 'beds' ) as $p ) {
			$fresh = HSC_BT_Data::freshness( $p->ID );
			foreach ( HSC_BT_Data::bed_groups( $p->ID ) as $g ) {
				$list = $lists[ $p->ID ][ $g->ID ] ?? array();
				self::record(
					'daily_snapshot',
					array(
						'program_id'   => $p->ID,
						'bed_group_id' => $g->ID,
						'user_id'      => 0,
						'new_value'    => HSC_BT_Data::available( $g->ID ),
						'data'         => array(
							'empty'         => HSC_BT_Data::empty_count( $g->ID ),
							'open'          => HSC_BT_Data::available( $g->ID ),
							'held'          => HSC_BT_Data::held_count( $g->ID ),
							'capacity'      => (int) get_post_meta( $g->ID, '_hsc_capacity', true ),
							'list_by_stage' => $list,
							'list_total'    => array_sum( $list ),
							'households_only_here' => $only[ $g->ID ] ?? 0,
							'freshness'     => $fresh['level'],
							'unit'          => HSC_BT_Rooms::unit( $g->ID ),
						) + ( HSC_BT_Rooms::is_flex( $g->ID ) ? array( 'pool' => HSC_BT_Rooms::summary( $g->ID ) ) : array() ),
					)
				);
				++$n;
			}
		}
		foreach ( HSC_BT_Data::all_programs( 'dropin' ) as $p ) {
			self::record(
				'daily_snapshot',
				array(
					'program_id' => $p->ID,
					'user_id'    => 0,
					'data'       => array( 'dropin_status' => (string) HSC_BT_Data::meta( $p->ID, 'dropin_status' ) ),
				)
			);
			++$n;
		}
		return $n;
	}
}
