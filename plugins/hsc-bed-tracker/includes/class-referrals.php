<?php
/**
 * Referrals and holds.
 *
 * One record per household per shelter. A referral can sit on the shelter's list without a
 * bed ("On list"), or hold a specific bed type. While a hold is active, that bed is not open
 * to anyone else.
 *
 * Client data is kept to the minimum: a random referral code the tracker makes, household
 * makeup, a few yes/no needs and vulnerability score. No HMIS IDs, names, birth dates, phone
 * numbers or free-text notes. The code is not built from anything about the person, so the
 * tracker holds no link to an HMIS record: staff keep that link in their own agency's records.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Referrals {

	public const OPEN_STAGES   = array( 'waiting', 'held', 'intake_scheduled', 'intake_done' );
	public const CLOSED_STAGES = array( 'moved_in', 'no_show', 'released', 'closed' );

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hsc_referrals';
	}

	public static function stages(): array {
		return array(
			'waiting'          => __( 'On list', 'hsc-bed-tracker' ),
			'held'             => __( 'Bed held', 'hsc-bed-tracker' ),
			'intake_scheduled' => __( 'Intake scheduled', 'hsc-bed-tracker' ),
			'intake_done'      => __( 'Intake done', 'hsc-bed-tracker' ),
			'moved_in'         => __( 'Moved in', 'hsc-bed-tracker' ),
			'no_show'          => __( 'No-show', 'hsc-bed-tracker' ),
			'released'         => __( 'Removed from list', 'hsc-bed-tracker' ),
			'closed'           => __( 'Closed (no update)', 'hsc-bed-tracker' ),
		);
	}

	public static function needs(): array {
		return array(
			'accessible'     => __( 'Needs accessible (ADA) bed', 'hsc-bed-tracker' ),
			'lower_bunk'     => __( 'Needs lower bunk', 'hsc-bed-tracker' ),
			'service_animal' => __( 'Service animal', 'hsc-bed-tracker' ),
			'pet'            => __( 'Has a pet', 'hsc-bed-tracker' ),
			'couple'         => __( 'Couple', 'hsc-bed-tracker' ),
		);
	}

	/**
	 * Which bed feature (by name) satisfies each need. Needs without a feature are not checked.
	 * If an admin renames or deletes the feature, that need is simply not checked.
	 */
	public static function need_features(): array {
		$map = (array) apply_filters(
			'hsc_bt_need_features',
			array(
				'accessible' => 'ADA accessible',
				'lower_bunk' => 'Lower bunk',
			)
		);
		// Every shelter must accept service animals (ADA), so a service animal is shown to the
		// shelter for information but can never rule a bed out. A pet is a barrier to plan for
		// (see pet_warning()), never a reason to rule a shelter out.
		unset( $map['service_animal'], $map['pet'] );
		return $map;
	}

	/**
	 * True when the household has a pet and the shelter doesn't take pets. This is a warning
	 * only: the referral goes ahead, and the barrier is logged for reports.
	 */
	public static function pet_warning( object $r, int $program_id = 0 ): bool {
		$program_id = $program_id ?: (int) $r->program_id;
		return self::has_need( $r, 'pet' ) && ! HSC_BT_Data::meta( $program_id, 'pets' );
	}

	/** Barriers to note for reports (not reasons to refuse). */
	public static function barriers( object $r ): array {
		$out = array();
		if ( ! empty( $r->program_id ) && self::pet_warning( $r ) ) {
			$out[] = 'pet_not_accepted';
		}
		return $out;
	}

	/**
	 * Bed types the household can use at its shelter (ids), as the navigator or shelter ticked them.
	 * The household is on each of these lists until it holds a bed.
	 *
	 * @return int[]
	 */
	public static function accepted( object $r ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', explode( ',', (string) ( $r->accepted ?? '' ) ) ) ) ) );
		if ( self::holds_bed( $r ) && ! in_array( (int) $r->bed_group_id, $ids, true ) ) {
			$ids[] = (int) $r->bed_group_id;
		}
		return $ids;
	}

	/** Clean a list of bed type ids down to this shelter's bed types, in the shelter's order. */
	public static function clean_types( array $ids, int $program_id ): array {
		$ids = array_map( 'intval', $ids );
		$out = array();
		foreach ( HSC_BT_Data::bed_groups( $program_id ) as $g ) {
			if ( in_array( (int) $g->ID, $ids, true ) ) {
				$out[] = (int) $g->ID;
			}
		}
		return $out;
	}

	/**
	 * Which lists an open entry shows on: the bed type it holds, or every type it accepts.
	 *
	 * @return int[]
	 */
	public static function lists_of( object $r ): array {
		if ( ! self::is_open( $r ) ) {
			return array();
		}
		return self::holds_bed( $r ) ? array( (int) $r->bed_group_id ) : self::accepted( $r );
	}

	/**
	 * Bed types at a shelter that fit a household: meet its needs and are not kept for a need it
	 * doesn't have. Used to pre-tick the hold form and to convert old "Any bed type" entries.
	 */
	public static function fitting_types( object $r, int $program_id ): array {
		$out = array();
		foreach ( HSC_BT_Data::bed_groups( $program_id ) as $g ) {
			if ( ! self::unmet_needs( $r, (int) $g->ID ) && ! self::strict_conflicts( $r, (int) $g->ID ) ) {
				$out[] = (int) $g->ID;
			}
		}
		return $out;
	}

	/** Accepted bed types (not the held one) that don't meet the household's needs: id => unmet labels. */
	public static function unmet_accepted( object $r ): array {
		$out = array();
		foreach ( self::lists_of( $r ) as $g ) {
			$unmet = self::unmet_needs( $r, $g );
			if ( $unmet ) {
				$out[ $g ] = $unmet;
			}
		}
		return $out;
	}

	/**
	 * Needs of this household that a bed type does not meet.
	 *
	 * @return array<string,string> need key => label. Empty when it fits, or for "any bed type".
	 */
	public static function unmet_needs( object $r, int $bed_group_id ): array {
		if ( ! $bed_group_id ) {
			return array();
		}
		$labels = self::needs();
		$map    = self::need_features();
		$out    = array();
		foreach ( array_filter( explode( ',', (string) $r->needs ) ) as $need ) {
			if ( empty( $map[ $need ] ) ) {
				continue;
			}
			// A flexible-rooms pool with an ADA room meets the ADA need (the hold goes into that room).
			if ( 'accessible' === $need && HSC_BT_Rooms::has_ada_room( $bed_group_id ) ) {
				continue;
			}
			$term = get_term_by( 'name', $map[ $need ], 'hsc_bed_feature' );
			if ( $term && ! has_term( (int) $term->term_id, 'hsc_bed_feature', $bed_group_id ) ) {
				$out[ $need ] = $labels[ $need ] ?? $need;
			}
		}
		return $out;
	}

	/**
	 * Bed features kept for households with a need: need key => feature name. A bed type with the
	 * feature is kept for households with that need while one of them is waiting.
	 *
	 * ADA is strict: navigators can never hold or list an ADA bed for a household without the
	 * need; the shelter can, when nobody who needs it is waiting. Lower bunk is soft (see
	 * soft_reserved()): anyone, navigators included, can hold one when nobody who needs it is waiting.
	 */
	public static function reserved_features(): array {
		$map = (array) apply_filters(
			'hsc_bt_reserved_features',
			array(
				'accessible' => 'ADA accessible',
				'lower_bunk' => 'Lower bunk',
			)
		);
		unset( $map['service_animal'], $map['pet'] ); // Never a reason to keep a bed from anyone.
		return $map;
	}

	/** Needs whose beds are kept only while a household with the need is waiting (no age rules). */
	public static function soft_reserved(): array {
		return (array) apply_filters( 'hsc_bt_soft_reserved', array( 'lower_bunk' ) );
	}

	/** reserved_conflicts() without the soft needs: the ones a navigator can never get around. */
	public static function strict_conflicts( object $r, int $bed_group_id ): array {
		return array_diff_key( self::reserved_conflicts( $r, $bed_group_id ), array_flip( self::soft_reserved() ) );
	}

	private static function bed_has_feature( int $bed_group_id, string $feature ): bool {
		$term = get_term_by( 'name', $feature, 'hsc_bed_feature' );
		return $term && has_term( (int) $term->term_id, 'hsc_bed_feature', $bed_group_id );
	}

	public static function has_need( object $r, string $need ): bool {
		return in_array( $need, array_filter( explode( ',', (string) $r->needs ) ), true );
	}

	/**
	 * Needs a bed type is kept for that this household doesn't have.
	 *
	 * @return array<string,string> need key => label.
	 */
	public static function reserved_conflicts( object $r, int $bed_group_id ): array {
		if ( ! $bed_group_id ) {
			return array();
		}
		$labels = self::needs();
		$out    = array();
		foreach ( self::reserved_features() as $need => $feature ) {
			if ( ! self::has_need( $r, $need ) && self::bed_has_feature( $bed_group_id, $feature ) ) {
				$out[ $need ] = $labels[ $need ] ?? $need;
			}
		}
		return $out;
	}

	/**
	 * Open households at a shelter with this need that don't already hold a bed with the feature,
	 * on any of the shelter's lists.
	 */
	public static function waiting_with_need( int $program_id, string $need ): array {
		$feature = self::reserved_features()[ $need ] ?? '';
		return array_values(
			array_filter(
				self::for_program( $program_id ),
				static fn( $x ) => self::has_need( $x, $need )
					&& ! ( self::holds_bed( $x ) && (
						( $feature && self::bed_has_feature( (int) $x->bed_group_id, $feature ) )
						|| ( 'accessible' === $need && HSC_BT_Rooms::is_ada_room( (int) $x->bed_group_id, (string) ( $x->room ?? '' ) ) )
					) )
			)
		);
	}

	/**
	 * Why this household can't go into a bed type kept for a need it doesn't have, or null if it can.
	 * ADA: navigators never; shelter staff and HSC leads only when nobody with that need is waiting.
	 * Lower bunk: anyone, when nobody with that need is waiting. Joining a list (not holding) is only
	 * stopped by the strict needs.
	 */
	public static function reserved_error( object $r, int $program_id, int $bed_group_id, bool $manager, bool $holding = true ): ?string {
		$conflicts = $holding ? self::reserved_conflicts( $r, $bed_group_id ) : self::strict_conflicts( $r, $bed_group_id );
		if ( ! $conflicts ) {
			return null;
		}
		$strict = array_diff_key( $conflicts, array_flip( self::soft_reserved() ) );
		if ( ! $manager && $strict ) {
			$conflicts = $strict;
		}
		$needs = implode( '”, “', $conflicts );
		if ( ! $manager && $strict ) {
			return sprintf(
				/* translators: 1: bed type, 2: needs */
				__( '%1$s is kept for households listed as “%2$s”. Check that need if it applies, or choose another bed type. The shelter can place other households there when nobody who needs it is waiting.', 'hsc-bed-tracker' ),
				get_the_title( $bed_group_id ),
				$needs
			);
		}
		$waiting = self::waiting_ids( $program_id, array_keys( $conflicts ) );
		if ( ! $waiting ) {
			return null;
		}
		return sprintf(
			/* translators: 1: bed type, 2: needs, 3: referral codes */
			__( '%1$s is kept for households listed as “%2$s”, and these are waiting at this shelter: %3$s. Hold it for one of them first. If one can\'t take it, remove them from the list or fix their needs.', 'hsc-bed-tracker' ),
			get_the_title( $bed_group_id ),
			$needs,
			implode( ', ', $waiting )
		);
	}

	/** "Code x" labels of households waiting for any of these needs at a shelter. */
	public static function waiting_ids( int $program_id, array $needs ): array {
		$ids = array();
		foreach ( $needs as $need ) {
			foreach ( self::waiting_with_need( $program_id, $need ) as $x ) {
				$ids[ (int) $x->id ] = self::who( $x );
			}
		}
		return array_values( $ids );
	}

	/**
	 * For a household holding a bed kept for a need it doesn't have: the households with that
	 * need who are now waiting (they joined after the hold). Empty when there's nothing to flag.
	 */
	public static function reserved_flag( object $r ): array {
		if ( ! self::is_open( $r ) || ! self::holds_bed( $r ) ) {
			return array();
		}
		$conflicts = self::reserved_conflicts( $r, (int) $r->bed_group_id );
		if ( ! self::has_need( $r, 'accessible' ) && HSC_BT_Rooms::is_ada_room( (int) $r->bed_group_id, (string) ( $r->room ?? '' ) ) ) {
			$conflicts['accessible'] = self::needs()['accessible'];
		}
		return $conflicts ? self::waiting_ids( (int) $r->program_id, array_keys( $conflicts ) ) : array();
	}

	/** The message shown when a navigator picks a bed type that doesn't meet the household's needs. */
	public static function fit_error( array $unmet, int $bed_group_id ): string {
		return sprintf(
			/* translators: 1: needs, 2: bed type */
			__( 'This household is listed as “%1$s”, but %2$s is not marked for that. Choose a bed type that fits, or call the shelter if you think this bed works.', 'hsc-bed-tracker' ),
			implode( '”, “', $unmet ),
			get_the_title( $bed_group_id )
		);
	}

	/**
	 * For each bed type at a shelter, which needs it does not meet. Used by the hold form's live check.
	 *
	 * @return array<int,string[]> bed_group_id => need keys not met.
	 */
	public static function unmet_by_group( int $program_id ): array {
		$all = (object) array( 'needs' => implode( ',', array_keys( self::need_features() ) ) );
		$out = array();
		foreach ( HSC_BT_Data::bed_groups( $program_id ) as $g ) {
			$out[ (int) $g->ID ] = array_keys( self::unmet_needs( $all, (int) $g->ID ) );
		}
		return $out;
	}

	/** Bed types at this household's shelter with an open bed that meet all its needs (not the one it holds). */
	public static function fitting_open_beds( object $r ): array {
		return array_values(
			array_filter(
				HSC_BT_Data::bed_groups( (int) $r->program_id ),
				static fn( $g ) => (int) $g->ID !== (int) $r->bed_group_id
					&& HSC_BT_Data::available_for( $g->ID, $r ) > 0
					&& ! self::unmet_needs( $r, (int) $g->ID )
			)
		);
	}

	public static function is_open( object $r ): bool {
		return in_array( $r->stage, self::OPEN_STAGES, true );
	}

	public static function holds_bed( object $r ): bool {
		return (int) $r->bed_group_id > 0 && in_array( $r->stage, array( 'held', 'intake_scheduled', 'intake_done' ), true );
	}

	/** @return array<int,int> bed_group_id => active holds */
	public static function active_hold_counts(): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT bed_group_id, COUNT(*) AS n FROM {$table} WHERE bed_group_id > 0 AND stage IN ('held','intake_scheduled','intake_done') GROUP BY bed_group_id" );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->bed_group_id ] = (int) $row->n;
		}
		return $out;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
		return $row ?: null;
	}

	public static function for_program( int $program_id, bool $include_closed = false ): array {
		global $wpdb;
		$table = self::table();
		$where = $include_closed ? '' : " AND stage IN ('waiting','held','intake_scheduled','intake_done')";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE program_id = %d{$where} ORDER BY position ASC, created_at ASC, id ASC", $program_id ) );
	}

	public static function for_creator( int $user_id ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE (created_by = %d OR placed_by = %d) AND stage IN ('waiting','held','intake_scheduled','intake_done') ORDER BY created_at DESC", $user_id, $user_id ) );
	}

	/** Every open referral at every shelter, newest first (All referrals page). */
	public static function all_open(): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT * FROM {$table} WHERE stage IN ('waiting','held','intake_scheduled','intake_done') ORDER BY created_at DESC" );
	}

	/** The staff member a referral belongs to: who placed it today (outreach), else who referred it. */
	public static function referrer_id( object $r ): int {
		return self::is_same_day( $r ) && (int) $r->placed_by ? (int) $r->placed_by : (int) $r->created_by;
	}

	/** Referrals this user made that closed in the last N days, newest first. */
	public static function for_creator_closed( int $user_id, int $days = 14 ): array {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE (created_by = %d OR placed_by = %d) AND closed_at IS NOT NULL AND closed_at >= %s ORDER BY closed_at DESC", $user_id, $user_id, $since ) );
	}

	/**
	 * Why an open referral needs someone to look at it (empty when it doesn't).
	 *
	 * @return string[]
	 */
	public static function attention_reasons( object $r ): array {
		if ( ! self::is_open( $r ) ) {
			return array();
		}
		$out = array();
		if ( self::is_flagged( $r ) ) {
			/* translators: %d: business days */
			$out[] = sprintf( __( 'Bed held %d+ business days with no intake scheduled', 'hsc-bed-tracker' ), (int) HSC_BT_Settings::get( 'hold_flag_days' ) );
		}
		if ( 'intake_scheduled' === $r->stage && $r->intake_date && $r->intake_date < wp_date( 'Y-m-d' ) ) {
			$out[] = __( 'Intake date has passed and the shelter has not updated it', 'hsc-bed-tracker' );
		}
		if ( 'waiting' === $r->stage && (int) $r->no_shows > 0 && ! $r->intake_date ) {
			$out[] = __( 'Missed intake: not rescheduled yet', 'hsc-bed-tracker' );
		}
		if ( self::unmet_accepted( $r ) ) {
			$out[] = __( 'Bed type does not fit the household\'s needs', 'hsc-bed-tracker' );
		}
		if ( self::is_same_day( $r ) && self::holds_bed( $r ) && $r->held_at && wp_date( 'Y-m-d', strtotime( $r->held_at . ' UTC' ) ) < wp_date( 'Y-m-d' ) ) {
			$out[] = __( 'Placed today by outreach on an earlier day, and not marked Moved in yet', 'hsc-bed-tracker' );
		}
		$moved = self::moved_in_elsewhere( $r );
		if ( $moved ) {
			$out[] = self::moved_in_elsewhere_text( $moved ) . ' ' . __( 'Check with that shelter, then remove from this list', 'hsc-bed-tracker' );
		}
		if ( self::pet_warning( $r ) ) {
			$out[] = __( 'Has a pet, and this shelter does not take pets: plan for the pet', 'hsc-bed-tracker' );
		}
		if ( self::reserved_flag( $r ) ) {
			$out[] = __( 'Holds a bed kept for a need it doesn\'t have, and a household with that need is now waiting', 'hsc-bed-tracker' );
		}
		return $out;
	}

	/** @return array<int,int> program_id => open referrals */
	public static function open_counts(): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT program_id, COUNT(*) AS n FROM {$table} WHERE stage IN ('waiting','held','intake_scheduled','intake_done') GROUP BY program_id" );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->program_id ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Letters and digits a referral code is made of. No look-alikes (0/O, 1/I/L, 2/Z, 5/S, 8/B, U/V),
	 * so a code can be read aloud over the phone and typed back without mistakes.
	 */
	public const CODE_CHARS = 'ACDEFGHJKMNPQRTWXY34679';

	/**
	 * A typed referral code in its saved form ("K7M-4Q2"), or '' if it can't be one.
	 * Case, spaces and dashes don't matter.
	 */
	public static function clean_code( string $raw ): string {
		$raw = strtoupper( preg_replace( '/[\s\-]+/', '', $raw ) );
		if ( 6 !== strlen( $raw ) || strspn( $raw, self::CODE_CHARS ) !== 6 ) {
			return '';
		}
		return substr( $raw, 0, 3 ) . '-' . substr( $raw, 3 );
	}

	/**
	 * A new random referral code no entry has ever used. Random only: never built from an HMIS ID,
	 * a name, a birth date or anything else about the person.
	 */
	public static function new_code(): string {
		global $wpdb;
		$max = strlen( self::CODE_CHARS ) - 1;
		for ( $try = 0; $try < 20; $try++ ) {
			$code = '';
			for ( $i = 0; $i < 6; $i++ ) {
				$code .= self::CODE_CHARS[ random_int( 0, $max ) ];
			}
			$code = substr( $code, 0, 3 ) . '-' . substr( $code, 3 );
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE ref_code = %s LIMIT 1', $code ) ) ) { // phpcs:ignore WordPress.DB
				return $code;
			}
		}
		return '';
	}

	/** Every entry with this referral code, open or closed, oldest first. */
	public static function entries_for_code( string $code ): array {
		global $wpdb;
		if ( '' === $code ) {
			return array();
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ref_code = %s ORDER BY id', $code ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Is this code still in use: is the household on at least one shelter's list? A code retires
	 * once the household has moved in or left every list, and then can't be used again.
	 */
	public static function code_is_live( string $code ): bool {
		global $wpdb;
		$stages = "'" . implode( "','", self::OPEN_STAGES ) . "'";
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . " WHERE ref_code = %s AND stage IN ($stages) LIMIT 1", $code ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Create a referral (with a held bed when bed_group_id is set).
	 *
	 * @param array $data program_id, bed_group_id (hold now), accepted[] (bed types the household can use),
	 *                    ref_code (the household's code from another list; empty makes a new one),
	 *                    adults, children, needs[], vuln_score, once (form token against double presses).
	 * @param bool  $check_only Run every check but save nothing (returns true when it would save).
	 * @return int|true|WP_Error New id.
	 */
	public static function create( array $data, bool $check_only = false ) {
		global $wpdb;

		$program_id   = absint( $data['program_id'] ?? 0 );
		$bed_group_id = absint( $data['bed_group_id'] ?? 0 );

		if ( $bed_group_id ) {
			$program_id = HSC_BT_Data::bed_group_program( $bed_group_id );
		}
		if ( ! $program_id || 'hsc_program' !== get_post_type( $program_id ) ) {
			return new WP_Error( 'hsc_program', __( 'Choose a shelter program.', 'hsc-bed-tracker' ) );
		}
		if ( ! current_user_can( 'hsc_place_holds' ) && ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			return new WP_Error( 'hsc_denied', __( 'You do not have permission to add referrals to this list.', 'hsc-bed-tracker' ) );
		}

		// "Placed today by outreach": take an Open bed at once for someone going to shelter now.
		$same_day = ! empty( $data['same_day'] );
		if ( $same_day ) {
			$err = self::same_day_error( $program_id, $bed_group_id );
			if ( $err ) {
				return $err;
			}
		}

		// A household already on another list keeps its code, so every shelter sees it is the same
		// household. Empty: a new household, and the tracker makes a new code when it saves.
		$typed = trim( (string) ( $data['ref_code'] ?? '' ) );
		$code  = '' === $typed ? '' : self::clean_code( $typed );
		if ( '' !== $typed && '' === $code ) {
			return new WP_Error( 'hsc_code', __( 'Check the referral code. A code is 6 letters and numbers, like K7M-4Q2. For a household that isn\'t on any list yet, leave the box empty.', 'hsc-bed-tracker' ) );
		}
		if ( '' !== $code && ! self::code_is_live( $code ) ) {
			return new WP_Error(
				'hsc_code',
				sprintf(
					/* translators: %s: referral code */
					__( 'No household on a referral list has the code %s. Check the code. A code stops working once the household has moved in or left every list: leave the box empty to make a new one.', 'hsc-bed-tracker' ),
					$code
				)
			);
		}

		// One open entry per household per shelter list. A same-day placement for a household
		// already waiting on this shelter's list uses that entry (it keeps its history).
		$existing = null;
		if ( '' !== $code ) {
			$existing = $same_day ? self::open_entry( $program_id, $code ) : null;
			if ( $existing && self::holds_bed( $existing ) ) {
				return new WP_Error(
					'hsc_duplicate',
					sprintf(
						/* translators: 1: referral code, 2: shelter */
						__( 'Code %1$s already has a bed held at %2$s. Call the shelter: they can mark them moved in when they arrive.', 'hsc-bed-tracker' ),
						$existing->ref_code,
						HSC_BT_Data::program_label( $program_id, true )
					)
				);
			}
			$dupe = $existing ? null : self::duplicate_error( $program_id, $code );
			if ( $dupe ) {
				return $dupe;
			}
		}

		$adults   = min( 20, absint( $data['adults'] ?? 1 ) );
		$children = min( 20, absint( $data['children'] ?? 0 ) );
		if ( $adults + $children < 1 ) {
			return new WP_Error( 'hsc_household', __( 'A household needs at least one person.', 'hsc-bed-tracker' ) );
		}

		$needs = array_values( array_intersect( (array) ( $data['needs'] ?? array() ), array_keys( self::needs() ) ) );
		$score = ( isset( $data['vuln_score'] ) && '' !== $data['vuln_score'] ) ? min( 999, absint( $data['vuln_score'] ) ) : null;

		// Every bed type the household can use. A held bed is always one of them. A same-day
		// placement is for the one bed outreach is driving them to.
		$accepted = self::clean_types( $same_day ? array( $bed_group_id ) : (array) ( $data['accepted'] ?? array() ), $program_id );
		if ( $bed_group_id && ! in_array( $bed_group_id, $accepted, true ) ) {
			$accepted[] = $bed_group_id;
			$accepted   = self::clean_types( $accepted, $program_id );
		}
		if ( ! $accepted ) {
			return new WP_Error( 'hsc_types', __( 'Tick at least one bed type this household can use.', 'hsc-bed-tracker' ) );
		}

		// Navigators can't place a household on a bed type that doesn't meet its needs.
		// Shelter staff and HSC leads decide eligibility, so they can.
		$manager = HSC_BT_Data::can_edit_program( $program_id );
		$draft   = (object) array( 'needs' => implode( ',', $needs ) );
		foreach ( $accepted as $target ) {
			if ( ! $manager ) {
				$unmet = self::unmet_needs( $draft, $target );
				if ( $unmet ) {
					return new WP_Error( 'hsc_fit', self::fit_error( $unmet, $target ) );
				}
			}
			// Beds kept for a need: navigators can't hold or list for an ADA bed without the need, and
			// can hold a lower bunk only when nobody who needs one is waiting. The shelter can hold
			// either only when nobody with the need is waiting.
			if ( ! $manager || $target === $bed_group_id ) {
				$reserved = self::reserved_error( $draft, $program_id, $target, $manager, $target === $bed_group_id );
				if ( $reserved ) {
					return new WP_Error( 'hsc_reserved', $reserved );
				}
			}
		}

		$room = '';
		if ( $bed_group_id ) {
			HSC_BT_Data::flush_cache();
			if ( HSC_BT_Rooms::is_flex( $bed_group_id ) ) {
				// Flexible rooms: pick the room that fits this household best.
				$room = HSC_BT_Rooms::pick( (object) array( 'id' => 0, 'adults' => $adults, 'children' => $children, 'needs' => implode( ',', $needs ) ), $bed_group_id, $manager );
				if ( is_wp_error( $room ) ) {
					return $room;
				}
			} elseif ( HSC_BT_Data::available( $bed_group_id ) < 1 ) {
				return new WP_Error( 'hsc_full', __( 'That bed type has no open beds right now.', 'hsc-bed-tracker' ) );
			}
		}

		if ( $check_only ) {
			return true;
		}

		if ( $existing ) {
			return self::same_day_existing( $existing, $bed_group_id, $room, $accepted, $adults, $children, $needs );
		}

		// Two clicks (or two people) at once: only one request may add this household. A new
		// household is known by the form's one-time token, so a double press adds it once.
		$once = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $data['once'] ?? '' ) );
		$lock = self::lock( $program_id, '' !== $code ? $code : 'new|' . $once . '|' . get_current_user_id() );
		if ( ! $lock ) {
			return new WP_Error( 'hsc_duplicate', __( 'This household is being added to this list right now. Check the list before trying again.', 'hsc-bed-tracker' ) );
		}
		if ( '' === $code && '' !== $once ) {
			$done = (int) get_transient( 'hsc_once_' . $once );
			if ( $done && self::get( $done ) ) {
				self::unlock( $lock );
				return $done;
			}
		}
		$dupe = '' === $code ? null : self::duplicate_error( $program_id, $code );
		if ( $dupe ) {
			self::unlock( $lock );
			return $dupe;
		}
		if ( '' === $code ) {
			$code = self::new_code();
			if ( '' === $code ) {
				self::unlock( $lock );
				return new WP_Error( 'hsc_db', __( 'Could not save. Please try again.', 'hsc-bed-tracker' ) );
			}
		}

		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'program_id'   => $program_id,
				'bed_group_id' => $bed_group_id,
				'room'         => $room,
				'accepted'     => implode( ',', $accepted ),
				'position'     => self::next_position( $program_id ),
				'ref_code'     => $code,
				'adults'       => $adults,
				'children'     => $children,
				'needs'        => implode( ',', $needs ),
				'vuln_score'   => $score,
				'stage'        => $bed_group_id ? 'held' : 'waiting',
				'created_by'   => get_current_user_id(),
				'created_at'   => $now,
				'updated_at'   => $now,
				'updated_by'   => get_current_user_id(),
				'held_at'      => $bed_group_id ? $now : null,
				'same_day'     => $same_day ? 1 : 0,
				'placed_by'    => $same_day ? get_current_user_id() : 0,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( $ok && '' !== $once ) {
			set_transient( 'hsc_once_' . $once, $id, 10 * MINUTE_IN_SECONDS );
		}
		self::unlock( $lock );
		if ( ! $ok ) {
			return new WP_Error( 'hsc_db', __( 'Could not save. Please try again.', 'hsc-bed-tracker' ) );
		}
		HSC_BT_Data::flush_cache();
		$row = self::get( $id );
		HSC_BT_Events::record( 'referral_created', array( 'program_id' => $program_id, 'bed_group_id' => $bed_group_id, 'referral_id' => $id, 'data' => HSC_BT_Events::household( $row ) + array( 'held' => $bed_group_id ? 1 : 0 ) ) );
		if ( $bed_group_id ) {
			HSC_BT_Events::record( 'hold_placed', array( 'bed_group_id' => $bed_group_id, 'referral_id' => $id, 'new_value' => HSC_BT_Data::available( $bed_group_id ), 'data' => self::room_data( $row ) ) );
		}
		HSC_BT_Log::add( 'referral', $id, $program_id, $bed_group_id ? ( $same_day ? 'same_day_outreach' : 'hold_placed' ) : 'referral_added', $bed_group_id ? html_entity_decode( HSC_BT_Rooms::place_label( $bed_group_id, $room ), ENT_QUOTES, 'UTF-8' ) : '' );
		if ( $same_day ) {
			self::same_day_event( $row, false );
		}
		return $id;
	}

	/* ---------- Same-day placement by outreach ---------- */

	/** Why the current user can't place same-day at this shelter, or null if they can. */
	public static function same_day_error( int $program_id, int $bed_group_id ): ?WP_Error {
		if ( ! current_user_can( 'hsc_same_day' ) ) {
			return new WP_Error( 'hsc_denied', __( 'Only outreach staff and HSC leads can place someone the same day. Hold the bed instead.', 'hsc-bed-tracker' ) );
		}
		if ( ! HSC_BT_Data::meta( $program_id, 'same_day' ) ) {
			return new WP_Error(
				'hsc_same_day',
				sprintf(
					/* translators: %s: shelter */
					__( '%s doesn\'t take same-day outreach placements. Hold the bed instead, or call the shelter.', 'hsc-bed-tracker' ),
					HSC_BT_Data::program_label( $program_id )
				)
			);
		}
		if ( ! $bed_group_id ) {
			return new WP_Error( 'hsc_bed', __( 'Choose an open bed on the bed board first.', 'hsc-bed-tracker' ) );
		}
		return null;
	}

	/**
	 * Same-day placement for a household already waiting on this shelter's list: that entry takes
	 * the bed, with the household as outreach found it at the door.
	 *
	 * @return int|WP_Error The entry's id.
	 */
	private static function same_day_existing( object $r, int $bed_group_id, string $room, array $accepted, int $adults, int $children, array $needs ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$set = array(
			'bed_group_id' => $bed_group_id,
			'room'         => $room,
			'accepted'     => implode( ',', self::clean_types( array_merge( self::accepted( $r ), $accepted ), (int) $r->program_id ) ),
			'adults'       => $adults,
			'children'     => $children,
			'needs'        => implode( ',', $needs ),
			'stage'        => 'held',
			'held_at'      => $now,
			'same_day'     => 1,
			'placed_by'    => get_current_user_id(),
			'updated_at'   => $now,
			'updated_by'   => get_current_user_id(),
		);
		$wpdb->update( self::table(), $set, array( 'id' => (int) $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		HSC_BT_Data::flush_cache();
		self::record_events( $r, 'hold', $set, false );
		$row = self::get( (int) $r->id );
		HSC_BT_Log::add( 'referral', (int) $r->id, (int) $r->program_id, 'same_day_outreach', 'was on the list; ' . html_entity_decode( HSC_BT_Rooms::place_label( $bed_group_id, $room ), ENT_QUOTES, 'UTF-8' ) );
		self::same_day_event( $row, true );
		return (int) $r->id;
	}

	/** Reporting event for a same-day placement. No referral code. */
	private static function same_day_event( object $row, bool $was_on_list ): void {
		HSC_BT_Events::record(
			'same_day_outreach',
			array(
				'program_id'   => (int) $row->program_id,
				'bed_group_id' => (int) $row->bed_group_id,
				'referral_id'  => (int) $row->id,
				'new_value'    => HSC_BT_Data::available( (int) $row->bed_group_id ),
				'data'         => array(
					'was_on_list' => $was_on_list ? 1 : 0,
				) + HSC_BT_Events::household( $row ) + self::room_data( $row ),
			)
		);
	}

	/** Was this entry placed same-day by outreach? */
	public static function is_same_day( object $r ): bool {
		return ! empty( $r->same_day );
	}

	/** "Code K7M-4Q2": how a household is named on every screen (never a name or HMIS ID). */
	public static function who( object $r ): string {
		// Viewers (read-only case workers) never see referral codes.
		if ( HSC_BT_Access::is_viewer() ) {
			return __( 'Household', 'hsc-bed-tracker' );
		}
		/* translators: %s: referral code such as K7M-4Q2 */
		return sprintf( __( 'Code %s', 'hsc-bed-tracker' ), (string) $r->ref_code );
	}

	/** Entries closed by close_others() in this request (for the success message). */
	public static $closed_others = 0;

	/**
	 * One record per person: once a same-day placement moves in, the person's open entries on
	 * other shelters' lists close as "Housed or sheltered elsewhere" (any held bed there opens).
	 */
	public static function close_others( object $r ): int {
		global $wpdb;
		if ( '' === (string) $r->ref_code ) {
			return 0;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ref_code = %s AND id <> %d AND stage IN ('waiting','held','intake_scheduled','intake_done')", (string) $r->ref_code, (int) $r->id ) );
		$now  = current_time( 'mysql', true );
		foreach ( (array) $rows as $x ) {
			$set = array(
				'stage'        => 'released',
				'close_reason' => 'housed_elsewhere',
				'closed_at'    => $now,
				'updated_at'   => $now,
				'updated_by'   => get_current_user_id(),
			);
			$was = self::holds_bed( $x );
			$wpdb->update( $table, $set, array( 'id' => (int) $x->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			HSC_BT_Data::flush_cache();
			self::record_events( $x, 'remove', $set, $was );
			self::renumber_program( (int) $x->program_id );
			HSC_BT_Log::add( 'referral', (int) $x->id, (int) $x->program_id, 'referral_remove', 'removed: moved in at ' . HSC_BT_Data::plain_title( (int) $r->program_id ) . ' (same-day placement)' );
		}
		self::$closed_others += count( (array) $rows );
		return count( (array) $rows );
	}

	/** Move-ins looked up once per page: referral code => newest moved-in entries. */
	private static $moved_in_map = null;

	/** Forget the cached move-ins (after a move-in, or between tests). */
	public static function flush_moved_in(): void {
		self::$moved_in_map = null;
	}

	/**
	 * Where this household has moved in at another shelter, if it has: the newest moved-in entry
	 * with the same referral code at a different program. Only for open entries, and only move-ins from
	 * 30 days before the entry was added onward (an older stay is history, not a duplicate).
	 * The entry stays on the list (Cory, Dec 9): staff see a warning and remove it themselves.
	 */
	public static function moved_in_elsewhere( object $r ): ?object {
		if ( '' === (string) $r->ref_code || ! self::is_open( $r ) ) {
			return null;
		}
		if ( null === self::$moved_in_map ) {
			global $wpdb;
			$table = self::table();
			$since = gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows               = $wpdb->get_results( $wpdb->prepare( "SELECT id, ref_code, program_id, closed_at FROM {$table} WHERE stage = 'moved_in' AND ref_code <> '' AND closed_at IS NOT NULL AND closed_at >= %s ORDER BY closed_at DESC", $since ) );
			self::$moved_in_map = array();
			foreach ( (array) $rows as $x ) {
				self::$moved_in_map[ (string) $x->ref_code ][] = $x;
			}
		}
		$from = gmdate( 'Y-m-d H:i:s', strtotime( $r->created_at . ' UTC' ) - 30 * DAY_IN_SECONDS );
		foreach ( self::$moved_in_map[ (string) $r->ref_code ] ?? array() as $x ) {
			if ( (int) $x->program_id !== (int) $r->program_id && $x->closed_at >= $from ) {
				return $x;
			}
		}
		return null;
	}

	/** "Moved in at KRM: Family pod on December 9, 2026." for a moved_in_elsewhere() entry. */
	public static function moved_in_elsewhere_text( object $x ): string {
		return sprintf(
			/* translators: 1: shelter and program, 2: date */
			__( 'Moved in at %1$s on %2$s.', 'hsc-bed-tracker' ),
			HSC_BT_Data::program_label( (int) $x->program_id, true ),
			wp_date( get_option( 'date_format' ) ?: 'F j, Y', strtotime( $x->closed_at . ' UTC' ) )
		);
	}

	/** The open entry for this referral code on a shelter's list, if there is one. */
	public static function open_entry( int $program_id, string $code ): ?object {
		global $wpdb;
		$stages = "'" . implode( "','", self::OPEN_STAGES ) . "'";
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE program_id = %d AND ref_code = %s AND stage IN ($stages) ORDER BY id LIMIT 1", $program_id, $code ) ); // phpcs:ignore WordPress.DB
		return $row ?: null;
	}

	/** One open entry per household per shelter list. */
	public static function duplicate_error( int $program_id, string $code ): ?WP_Error {
		$row = self::open_entry( $program_id, $code );
		if ( ! $row ) {
			return null;
		}
		$stages = self::stages();
		$intro  = sprintf(
			/* translators: 1: referral code, 2: shelter name, 3: stage such as "On list" */
			__( 'Code %1$s is already on the %2$s referral list (%3$s). A household can be on each shelter\'s list only once.', 'hsc-bed-tracker' ),
			$row->ref_code,
			html_entity_decode( get_the_title( $row->program_id ), ENT_QUOTES, 'UTF-8' ),
			$stages[ $row->stage ] ?? $row->stage
		);
		// Navigators can't hold a bed for a household already on a shelter's list: the shelter
		// decides who in its order gets a bed. Say so, and who to call, instead of pointing at a
		// button they don't have.
		$next = HSC_BT_Data::can_edit_program( $program_id )
			? __( 'Use its entry on the list to hold a bed or make changes.', 'hsc-bed-tracker' )
			: __( 'Only the shelter can hold a bed for a household already on its list. Call the shelter to ask; don\'t remove and re-add the household, or it loses its place.', 'hsc-bed-tracker' );
		return new WP_Error( 'hsc_duplicate', $intro . ' ' . $next );
	}

	/**
	 * Short lock so two requests at the same moment can't both add a household.
	 * Uses the options table's unique key, so it works on MySQL and SQLite.
	 */
	private static function lock( int $program_id, string $key ): string {
		global $wpdb;
		$name = 'hsc_lock_' . md5( $program_id . '|' . $key );
		for ( $try = 0; $try < 2; $try++ ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) ); // phpcs:ignore WordPress.DB
			if ( 1 === (int) $wpdb->rows_affected ) {
				return $name;
			}
			// A lock left behind by a crashed request is cleared after 30 seconds.
			$at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
			if ( $at && time() - $at < 30 ) {
				return '';
			}
			self::unlock( $name );
		}
		return '';
	}

	private static function unlock( string $name ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB
	}

	/** Can the current user change this referral's stage, bed and position? */
	public static function can_manage( object $r ): bool {
		return HSC_BT_Data::can_edit_program( (int) $r->program_id );
	}

	/** Navigators may remove or edit the household on referrals they created. */
	public static function can_release( object $r ): bool {
		$me = get_current_user_id();
		return self::can_manage( $r ) || ( current_user_can( 'hsc_place_holds' ) && ( (int) $r->created_by === $me || ( self::is_same_day( $r ) && (int) $r->placed_by === $me ) ) );
	}

	/** Outreach who placed a household same-day can mark them moved in when they drop them off. */
	public static function can_move_in( object $r ): bool {
		return self::can_manage( $r ) || ( self::is_same_day( $r ) && (int) $r->placed_by === get_current_user_id() && current_user_can( 'hsc_same_day' ) );
	}

	public static function close_reasons(): array {
		return array(
			'housed_elsewhere' => __( 'Housed or sheltered elsewhere', 'hsc-bed-tracker' ),
			'client_declined'  => __( 'Client declined the bed', 'hsc-bed-tracker' ),
			'shelter_declined' => __( 'Shelter declined the household', 'hsc-bed-tracker' ),
			'not_eligible'     => __( 'Not eligible for this program', 'hsc-bed-tracker' ),
			'lost_contact'     => __( 'Lost contact', 'hsc-bed-tracker' ),
			'no_show'          => __( 'No-show (too many missed intakes)', 'hsc-bed-tracker' ),
		);
	}

	/*
	 * List order. Each shelter keeps one order key ("position") per open household, starting in
	 * date-referred order. Every bed-type list shows its households in that key's order, so a
	 * household that leaves a list for a hold and comes back (no-show, hold moved off) returns to
	 * its original place. Move up/down on one list moves the household just past its neighbour
	 * on that list.
	 */

	/** Next position: the end of the shelter's lists. */
	public static function next_position( int $program_id ): int {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$max = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(position) FROM {$table} WHERE program_id = %d AND stage IN ('waiting','held','intake_scheduled','intake_done')", $program_id ) );
		return $max + 1;
	}

	/**
	 * Open entries on one bed type's list, in list order.
	 *
	 * @param array|null $rows The shelter's open rows, if already loaded.
	 */
	public static function list_rows( int $program_id, int $bed_group_id, ?array $rows = null ): array {
		$rows = $rows ?? self::for_program( $program_id );
		return array_values( array_filter( $rows, static fn( $x ) => in_array( $bed_group_id, self::lists_of( $x ), true ) ) );
	}

	/**
	 * The order households appear on a shelter's Shelter lists page: bed type by bed type,
	 * each list top to bottom, a household counted at its first place.
	 *
	 * @return array<int,int> referral id => 0-based place.
	 */
	public static function list_order( int $program_id, ?array $rows = null ): array {
		$rows  = $rows ?? self::for_program( $program_id );
		$order = array();
		foreach ( HSC_BT_Data::bed_groups( $program_id ) as $grp ) {
			foreach ( self::list_rows( $program_id, (int) $grp->ID, $rows ) as $x ) {
				$order[ (int) $x->id ] = $order[ (int) $x->id ] ?? count( $order );
			}
		}
		foreach ( $rows as $x ) {
			$order[ (int) $x->id ] = $order[ (int) $x->id ] ?? count( $order );
		}
		return $order;
	}

	/**
	 * Where this household is on each of its lists.
	 *
	 * @return array<int,array{0:int,1:int}> bed_group_id => [place, list size].
	 */
	public static function places( object $r, ?array $rows = null ): array {
		$rows = $rows ?? self::for_program( (int) $r->program_id );
		$out  = array();
		foreach ( self::lists_of( $r ) as $g ) {
			$ids = array_map( static fn( $x ) => (int) $x->id, self::list_rows( (int) $r->program_id, $g, $rows ) );
			$i   = array_search( (int) $r->id, $ids, true );
			if ( false !== $i ) {
				$out[ $g ] = array( $i + 1, count( $ids ) );
			}
		}
		return $out;
	}

	/** Rewrite a shelter's open positions as 1..n, keeping their order. */
	public static function renumber_program( int $program_id ): void {
		global $wpdb;
		$n = 0;
		foreach ( self::for_program( $program_id ) as $x ) {
			if ( (int) $x->position !== ++$n ) {
				$wpdb->update( self::table(), array( 'position' => $n ), array( 'id' => (int) $x->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Move one household just ahead of (or behind) its neighbour on one list. Everyone between
	 * them in the shelter's order shifts by one, so no other list changes more than it has to.
	 */
	private static function move( object $r, int $list, bool $up ): bool {
		global $wpdb;
		$pid  = (int) $r->program_id;
		self::renumber_program( $pid );
		$rows = self::for_program( $pid );
		$on   = self::list_rows( $pid, $list, $rows );
		$ids  = array_map( static fn( $x ) => (int) $x->id, $on );
		$i    = array_search( (int) $r->id, $ids, true );
		$j    = $up ? $i - 1 : $i + 1;
		if ( false === $i || $j < 0 || $j >= count( $ids ) ) {
			return false;
		}
		$order = array_map( static fn( $x ) => (int) $x->id, $rows );
		$from  = array_search( (int) $r->id, $order, true );
		$to    = array_search( $ids[ $j ], $order, true );
		array_splice( $order, $from, 1 );
		array_splice( $order, $to, 0, array( (int) $r->id ) );
		foreach ( $order as $n => $id ) {
			$wpdb->update( self::table(), array( 'position' => $n + 1 ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return true;
	}

	/**
	 * Upgrade to database version 5: "Any bed type" becomes every bed type that fits the
	 * household, a single bed type stays as it was, and list order becomes one order per shelter.
	 */
	public static function migrate_accepted(): void {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE stage IN ('waiting','held','intake_scheduled','intake_done') AND accepted = '' ORDER BY program_id, position, created_at, id" );
		foreach ( (array) $rows as $r ) {
			$pid  = (int) $r->program_id;
			$want = (int) ( $r->wanted_group ?? 0 );
			$ids  = $want ? array( $want ) : self::fitting_types( $r, $pid );
			if ( (int) $r->bed_group_id ) {
				$ids[] = (int) $r->bed_group_id;
			}
			$ids = self::clean_types( $ids, $pid ) ?: array_map( static fn( $g ) => (int) $g->ID, HSC_BT_Data::bed_groups( $pid ) );
			$wpdb->update( $table, array( 'accepted' => implode( ',', $ids ) ), array( 'id' => (int) $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( array_unique( array_map( static fn( $r ) => (int) $r->program_id, (array) $rows ) ) as $pid ) {
			self::renumber_program( $pid );
		}
	}

	/**
	 * Do one action on a referral.
	 *
	 * Actions (shelter staff of that program, HSC leads, admins):
	 *   hold         args: bed_group_id   Hold a specific bed type (or move the hold to it). Stage becomes
	 *                                     "Bed held" if it was "On list". The household leaves its other lists.
	 *   schedule     args: intake_date    Intake appointment date (required).
	 *   intake_done                       Records today's date.
	 *   moved_in                          Fills the held bed (empty count drops by one) and closes the entry.
	 *   moved_in     args: bed_group_id   (optional) With no bed held yet, holds this bed type (or "12|r3" room) first.
 *   no_show                           Frees the bed, counts the no-show, back to "On list". Entry stays open.
 *   undo_no_show                      Within 15 minutes: takes the no-show back, and the same bed if still free.
	 *   remove       args: reason         Removes from the list (frees any bed).
	 *   move_up / move_down  args: list    Reorder within one bed type's list.
	 *   set_types    args: accepted[]     Change the bed types the household can use. Unticking the held
	 *                                     bed type releases the hold.
	 *   edit_household args: adults, children, needs[], vuln_score   Fix the household details.
	 * Navigators who referred the household may "remove" and "edit_household".
	 * Outreach who placed a household same-day may also mark it "moved_in".
	 *
	 * @return true|WP_Error
	 */
	public static function apply( int $id, string $action, array $args = array() ) {
		global $wpdb;
		$r = self::get( $id );
		if ( ! $r ) {
			return new WP_Error( 'hsc_missing', __( 'That referral no longer exists.', 'hsc-bed-tracker' ) );
		}
		$manage = self::can_manage( $r );
		$own    = self::can_release( $r ) && in_array( $action, array( 'remove', 'edit_household' ), true );
		$own    = $own || ( 'moved_in' === $action && self::can_move_in( $r ) && self::holds_bed( $r ) );
		if ( ! $manage && ! $own ) {
			return new WP_Error( 'hsc_denied', __( 'Only the shelter can do that. You can remove a household you referred, or edit its details.', 'hsc-bed-tracker' ) );
		}
		if ( ! self::is_open( $r ) ) {
			return new WP_Error( 'hsc_closed', __( 'This referral is already closed.', 'hsc-bed-tracker' ) );
		}

		$now   = current_time( 'mysql', true );
		$set   = array();
		$log   = '';
		$after = null; // Callback after saving.

		switch ( $action ) {
			case 'hold':
				// "12" = a bed type; "12|r3" = a specific room in a flexible-rooms bed type.
				$parts = explode( '|', (string) ( $args['bed_group_id'] ?? '' ) . '|' );
				$bg    = absint( $parts[0] );
				$want  = sanitize_key( (string) ( $args['room'] ?? $parts[1] ) );
				if ( ! $bg || HSC_BT_Data::bed_group_program( $bg ) !== (int) $r->program_id ) {
					return new WP_Error( 'hsc_bed', __( 'Choose one of this shelter\'s bed types.', 'hsc-bed-tracker' ) );
				}
				$flex = HSC_BT_Rooms::is_flex( $bg );
				if ( $bg === (int) $r->bed_group_id && self::holds_bed( $r ) && ( ! $flex || '' === $want || $want === (string) $r->room ) ) {
					return true;
				}
				HSC_BT_Data::flush_cache();
				$room = '';
				if ( $flex ) {
					$room = HSC_BT_Rooms::pick( $r, $bg, true, $want );
					if ( is_wp_error( $room ) ) {
						return $room;
					}
				} elseif ( HSC_BT_Data::available( $bg ) < 1 ) {
					return new WP_Error( 'hsc_full', __( 'That bed type has no open beds right now.', 'hsc-bed-tracker' ) );
				}
				$reserved = self::reserved_error( $r, (int) $r->program_id, $bg, true );
				if ( $reserved ) {
					return new WP_Error( 'hsc_reserved', $reserved );
				}
				$set = array(
					'bed_group_id' => $bg,
					'room'         => $room,
					// Moving a hold keeps the clock for the "no intake scheduled" flag running.
					'held_at'      => self::holds_bed( $r ) ? $r->held_at : $now,
					'stage'        => 'waiting' === $r->stage ? 'held' : $r->stage,
				);
				$accepted = self::accepted( $r );
				if ( ! in_array( $bg, $accepted, true ) ) {
					$accepted[]      = $bg;
					$set['accepted'] = implode( ',', self::clean_types( $accepted, (int) $r->program_id ) );
				}
				$log = ( self::holds_bed( $r ) ? 'hold moved: ' : 'bed held: ' ) . html_entity_decode( HSC_BT_Rooms::place_label( $bg, $room ), ENT_QUOTES, 'UTF-8' );
				break;

			case 'schedule':
				$date = (string) ( $args['intake_date'] ?? '' );
				if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
					return new WP_Error( 'hsc_date', __( 'Choose the intake appointment date first.', 'hsc-bed-tracker' ) );
				}
				$set = array(
					'stage'       => 'intake_scheduled',
					'intake_date' => $date,
				);
				$log = 'intake scheduled for ' . $date;
				break;

			case 'intake_done':
				$set = array(
					'stage'          => 'intake_done',
					'intake_done_on' => wp_date( 'Y-m-d' ),
				);
				$log = 'intake done';
				break;

			case 'moved_in':
				// Moved in without a hold yet: hold the chosen bed (or the best room) first, in one tap.
				if ( ! self::holds_bed( $r ) && ! empty( $args['bed_group_id'] ) ) {
					$held = self::apply( $id, 'hold', array( 'bed_group_id' => $args['bed_group_id'] ) );
					if ( is_wp_error( $held ) ) {
						return $held;
					}
					$r = self::get( $id );
				}
				if ( ! self::holds_bed( $r ) ) {
					return new WP_Error( 'hsc_bed', __( 'Choose the bed type they moved into.', 'hsc-bed-tracker' ) );
				}
				$set   = array(
					'stage'        => 'moved_in',
					'close_reason' => 'moved_in',
					'closed_at'    => $now,
				);
				$log   = 'moved in';
				self::flush_moved_in();
				$bed   = self::holds_bed( $r ) ? (int) $r->bed_group_id : 0;
				$after = static function () use ( $bed, $r ) {
					// One record per person: a same-day placement closes their other list entries.
					if ( self::is_same_day( $r ) ) {
						self::close_others( $r );
					}
					if ( ! $bed ) {
						return;
					}
					if ( HSC_BT_Rooms::is_flex( $bed ) ) {
						// The room fills (family) or loses one shared spot (single adult).
						HSC_BT_Rooms::moved_in( $bed, (string) $r->room, $r );
					} else {
						HSC_BT_Data::set_empty_count( $bed, HSC_BT_Data::empty_count( $bed ) - 1 );
					}
				};
				break;

			case 'no_show':
				$set = array(
					'stage'        => 'waiting',
					'bed_group_id' => 0,
					'room'         => '',
					'held_at'      => null,
					'intake_date'  => null,
					'no_shows'     => min( 255, (int) $r->no_shows + 1 ),
				);
				$log = 'no-show (' . $set['no_shows'] . ')';
				// Kept for 15 minutes so a mistaken tap can be undone (see undo_no_show).
				set_transient(
					'hsc_undo_' . $id,
					array(
						'user'         => get_current_user_id(),
						'no_shows'     => (int) $r->no_shows,
						'stage'        => $r->stage,
						'bed_group_id' => (int) $r->bed_group_id,
						'room'         => (string) $r->room,
						'held_at'      => $r->held_at,
						'intake_date'  => $r->intake_date,
					),
					15 * MINUTE_IN_SECONDS
				);
				break;

			case 'undo_no_show':
				$undo = get_transient( 'hsc_undo_' . $id );
				if ( ! is_array( $undo ) || 'waiting' !== $r->stage || (int) $r->no_shows !== (int) $undo['no_shows'] + 1 ) {
					return new WP_Error( 'hsc_undo', __( 'This no-show can no longer be undone. Use the household\'s card to hold a bed or schedule intake again.', 'hsc-bed-tracker' ) );
				}
				delete_transient( 'hsc_undo_' . $id );
				$set = array(
					'stage'       => $undo['stage'],
					'no_shows'    => (int) $undo['no_shows'],
					'intake_date' => $undo['intake_date'],
				);
				$log = 'no-show undone';
				if ( (int) $undo['bed_group_id'] ) {
					// Take the same bed (or room) back, if it is still free.
					$bg   = (int) $undo['bed_group_id'];
					$room = '';
					HSC_BT_Data::flush_cache();
					if ( HSC_BT_Rooms::is_flex( $bg ) ) {
						$room = HSC_BT_Rooms::pick( $r, $bg, true, (string) $undo['room'] );
						if ( is_wp_error( $room ) ) {
							return new WP_Error( 'hsc_undo', __( 'The no-show can\'t be undone: that room has been taken since. The household is still on the list.', 'hsc-bed-tracker' ) );
						}
					} elseif ( HSC_BT_Data::available( $bg ) < 1 ) {
						return new WP_Error( 'hsc_undo', __( 'The no-show can\'t be undone: that bed has been taken since. The household is still on the list.', 'hsc-bed-tracker' ) );
					}
					$set += array(
						'bed_group_id' => $bg,
						'room'         => $room,
						'held_at'      => $undo['held_at'],
					);
				}
				break;

			case 'remove':
				$reason = (string) ( $args['reason'] ?? '' );
				if ( ! array_key_exists( $reason, self::close_reasons() ) ) {
					return new WP_Error( 'hsc_reason', __( 'Choose why the household is coming off the list.', 'hsc-bed-tracker' ) );
				}
				$set = array(
					'stage'        => 'released',
					'close_reason' => $reason,
					'closed_at'    => $now,
				);
				$log = 'removed: ' . $reason;
				break;

			case 'move_up':
			case 'move_down':
				$lists = self::lists_of( $r );
				$list  = absint( $args['list'] ?? 0 );
				$list  = in_array( $list, $lists, true ) ? $list : (int) ( $lists[0] ?? 0 );
				if ( $list && self::move( $r, $list, 'move_up' === $action ) ) {
					$place = self::places( self::get( $id ) )[ $list ][0] ?? 0;
					HSC_BT_Log::add( 'referral', $id, (int) $r->program_id, 'referral_moved', HSC_BT_Data::plain_title( $list ) . ': now #' . $place );
				}
				return true;

			case 'set_types':
				// The bed types this household can use. Only the shelter (or an HSC lead) can change
				// them, because each list's order is the shelter's call.
				if ( ! $manage ) {
					return new WP_Error( 'hsc_denied', __( 'Only the shelter can change the bed types. Call them.', 'hsc-bed-tracker' ) );
				}
				$new = self::clean_types( (array) ( $args['accepted'] ?? array() ), (int) $r->program_id );
				if ( ! $new ) {
					return new WP_Error( 'hsc_types', __( 'Tick at least one bed type this household can use.', 'hsc-bed-tracker' ) );
				}
				$old = self::clean_types( self::accepted( $r ), (int) $r->program_id );
				if ( $new === $old ) {
					return true;
				}
				$set = array( 'accepted' => implode( ',', $new ) );
				if ( self::holds_bed( $r ) && ! in_array( (int) $r->bed_group_id, $new, true ) ) {
					// Unticking the held bed type releases the hold.
					$set['bed_group_id'] = 0;
					$set['room']         = '';
					$set['held_at']      = null;
					if ( 'held' === $r->stage ) {
						$set['stage'] = 'waiting';
					}
				}
				$log = 'bed types: ' . implode( ', ', array_map( array( 'HSC_BT_Data', 'plain_title' ), $new ) ) . ( isset( $set['bed_group_id'] ) ? ' (hold released)' : '' );
				break;

			case 'edit_household':
				$adults   = min( 20, absint( $args['adults'] ?? $r->adults ) );
				$children = min( 20, absint( $args['children'] ?? $r->children ) );
				if ( $adults + $children < 1 ) {
					return new WP_Error( 'hsc_household', __( 'A household needs at least one person.', 'hsc-bed-tracker' ) );
				}
				$needs = array_values( array_intersect( array_keys( self::needs() ), (array) ( $args['needs'] ?? array() ) ) );
				$score = ( isset( $args['vuln_score'] ) && '' !== $args['vuln_score'] ) ? min( 999, absint( $args['vuln_score'] ) ) : null;
				$new   = array(
					'adults'     => $adults,
					'children'   => $children,
					'needs'      => implode( ',', $needs ),
					'vuln_score' => $score,
				);
				$changed = array();
				foreach ( $new as $key => $value ) {
					if ( (string) $value !== (string) $r->$key ) {
						$changed[] = $key;
					}
				}
				if ( ! $changed ) {
					return true;
				}
				// A navigator can't drop the need that a bed it holds is kept for (ADA): that would
				// be a way around the rule. The shelter can move the household first.
				if ( ! $manage && self::holds_bed( $r ) && ! self::strict_conflicts( $r, (int) $r->bed_group_id )
					&& self::strict_conflicts( (object) $new, (int) $r->bed_group_id ) ) {
					return new WP_Error(
						'hsc_reserved',
						sprintf(
							/* translators: 1: bed type */
							__( 'This household holds %1$s, which is kept for households with that need. Call the shelter to move them to another bed type first.', 'hsc-bed-tracker' ),
							get_the_title( (int) $r->bed_group_id )
						)
					);
				}
				$set = $new;
				$log = 'household edited: ' . implode( ', ', $changed );
				break;

			default:
				return new WP_Error( 'hsc_action', __( 'Unknown action.', 'hsc-bed-tracker' ) );
		}

		$set['updated_at'] = $now;
		$set['updated_by'] = get_current_user_id();
		$was_holding = self::holds_bed( $r );
		$wpdb->update( self::table(), $set, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		HSC_BT_Data::flush_cache();
		self::record_events( $r, $action, $set, $was_holding );
		if ( $after ) {
			$after();
		}
		if ( isset( $set['closed_at'] ) ) {
			// Close the gap in the list order it left.
			self::renumber_program( (int) $r->program_id );
		}

		// Shelter-side activity counts as confirming the program's numbers.
		if ( $manage && ! current_user_can( 'hsc_manage_all' ) ) {
			HSC_BT_Data::verify( (int) $r->program_id, 'activity' );
		}
		HSC_BT_Log::add( 'referral', $id, (int) $r->program_id, 'referral_' . $action, $log );
		return true;
	}

	/** Reporting events for one action (see class-events.php). */
	private static function record_events( object $r, string $action, array $set, bool $was_holding ): void {
		$base = array(
			'program_id'   => (int) $r->program_id,
			'referral_id'  => (int) $r->id,
			'bed_group_id' => (int) ( $set['bed_group_id'] ?? $r->bed_group_id ),
		);
		$days = self::days_waiting( $r );

		if ( 'hold' === $action && $was_holding ) {
			HSC_BT_Events::record( 'hold_released', array_merge( $base, array( 'bed_group_id' => (int) $r->bed_group_id, 'data' => array( 'why' => 'hold_moved' ) + self::room_data( $r ) ) ) );
		}
		if ( 'hold' === $action ) {
			HSC_BT_Events::record( 'hold_placed', array_merge( $base, array( 'bed_group_id' => (int) $set['bed_group_id'], 'new_value' => HSC_BT_Data::available( (int) $set['bed_group_id'] ), 'data' => self::room_data( (object) array_merge( (array) $r, $set ) ) ) ) );
		}
		if ( 'set_types' === $action ) {
			if ( $was_holding && isset( $set['bed_group_id'] ) ) {
				HSC_BT_Events::record( 'hold_released', array_merge( $base, array( 'bed_group_id' => (int) $r->bed_group_id, 'data' => array( 'why' => 'type_removed' ) ) ) );
			}
			$after = (object) array_merge( (array) $r, $set );
			HSC_BT_Events::record(
				'referral_types_changed',
				array_merge(
					$base,
					array(
						'data' => array(
							'from'       => array_map( array( 'HSC_BT_Events', 'bed_type_text' ), self::accepted( $r ) ),
							'to'         => array_map( array( 'HSC_BT_Events', 'bed_type_text' ), self::accepted( $after ) ),
							'hold'       => ! $was_holding ? 'none' : ( isset( $set['bed_group_id'] ) ? 'released' : 'kept' ),
						),
					)
				)
			);
		}
		if ( 'edit_household' === $action ) {
			$after = (object) array_merge( (array) $r, $set );
			HSC_BT_Events::record( 'referral_edited', array_merge( $base, array( 'data' => array( 'before' => HSC_BT_Events::household( $r ), 'after' => HSC_BT_Events::household( $after ) ) ) ) );
		}
		if ( $was_holding && in_array( $action, array( 'no_show', 'remove' ), true ) ) {
			HSC_BT_Events::record( 'hold_released', array_merge( $base, array( 'bed_group_id' => (int) $r->bed_group_id, 'data' => array( 'why' => 'no_show' === $action ? 'no_show' : 'removed' ) ) ) );
		}
		if ( 'undo_no_show' === $action ) {
			// Reports subtract this from the no-show count; the hold (if any) is placed again.
			HSC_BT_Events::record( 'no_show_undone', array_merge( $base, array( 'new_value' => (int) $set['no_shows'] ) ) );
			if ( (int) ( $set['bed_group_id'] ?? 0 ) ) {
				HSC_BT_Events::record( 'hold_placed', array_merge( $base, array( 'new_value' => HSC_BT_Data::available( (int) $set['bed_group_id'] ), 'data' => array( 'why' => 'no_show_undone' ) + self::room_data( (object) array_merge( (array) $r, $set ) ) ) ) );
			}
		}
		if ( 'no_show' === $action ) {
			HSC_BT_Events::record( 'referral_no_show', array_merge( $base, array( 'new_value' => (int) $set['no_shows'], 'data' => array( 'count' => (int) $set['no_shows'], 'stage_before' => $r->stage, 'intake_date' => $r->intake_date ) ) ) );
		}
		if ( isset( $set['stage'] ) && $set['stage'] !== $r->stage ) {
			$has_bed = in_array( $set['stage'], array( 'held', 'intake_scheduled', 'intake_done' ), true ) && (int) ( $set['bed_group_id'] ?? $r->bed_group_id ) > 0;
			HSC_BT_Events::record(
				'referral_stage',
				array_merge(
					$base,
					array(
						'data' => array(
							'from'          => $r->stage,
							'to'            => $set['stage'],
							'ready_for_bed' => 'intake_done' === $set['stage'] && ! $has_bed ? 1 : 0,
							'has_bed'       => $has_bed ? 1 : 0,
							'intake_date'   => $set['intake_date'] ?? $r->intake_date,
							'days_on_list'  => $days,
						),
					)
				)
			);
		} elseif ( 'schedule' === $action ) {
			HSC_BT_Events::record( 'referral_stage', array_merge( $base, array( 'data' => array( 'from' => $r->stage, 'to' => 'intake_scheduled', 'rescheduled' => 1, 'intake_date' => $set['intake_date'], 'days_on_list' => $days ) ) ) );
		}
		if ( isset( $set['closed_at'] ) ) {
			// same_day: 1 for a same-day outreach placement, so reports can compare outreach move-ins with list move-ins.
			HSC_BT_Events::record( 'referral_closed', array_merge( $base, array( 'data' => array( 'reason' => 'moved_in' === $action ? 'moved_in' : (string) ( $set['close_reason'] ?? '' ), 'days_on_list' => $days, 'no_shows' => (int) $r->no_shows, 'same_day' => self::is_same_day( (object) array_merge( (array) $r, $set ) ) ? 1 : 0 ) + HSC_BT_Events::household( $r ) ) ) );
		}
	}

	/**
	 * Room details for hold events: which room, its size, whether the household needs a whole room,
	 * and whether it is bigger than the room. Empty for bed types counted by bed.
	 */
	private static function room_data( object $r ): array {
		$bg   = (int) $r->bed_group_id;
		$unit = $bg ? HSC_BT_Rooms::unit( $bg ) : 'bed';
		if ( 'bed' === $unit ) {
			return array();
		}
		$room = (string) ( $r->room ?? '' );
		$size = 'room' === $unit ? HSC_BT_Rooms::room_size( $bg ) : (int) ( HSC_BT_Rooms::rooms( $bg )[ $room ]['size'] ?? 0 );
		return array(
			'unit'       => $unit,
			'room'       => 'flex' === $unit ? HSC_BT_Rooms::room_name( $bg, $room ) : '',
			'room_size'  => $size,
			'whole_room' => HSC_BT_Rooms::is_whole( $r ) ? 1 : 0,
			'over_size'  => '' !== HSC_BT_Rooms::size_warning( $r, $bg, $room ) ? 1 : 0,
		);
	}

	/** Hold with no intake scheduled after N business days. */
	public static function is_flagged( object $r ): bool {
		if ( 'held' !== $r->stage || ! $r->held_at ) {
			return false;
		}
		$held = strtotime( $r->held_at . ' UTC' );
		return HSC_BT_Freshness::business_days_since( $held, time(), wp_timezone() ) >= (int) HSC_BT_Settings::get( 'hold_flag_days' );
	}

	public static function days_waiting( object $r ): int {
		return (int) floor( ( time() - strtotime( $r->created_at . ' UTC' ) ) / DAY_IN_SECONDS );
	}

	/** Close open referrals with no update for longer than their list's auto-close setting. */
	public static function autoclose(): int {
		global $wpdb;
		$closed = 0;
		foreach ( HSC_BT_Data::all_programs() as $program ) {
			$days = (int) HSC_BT_Data::meta( $program->ID, 'autoclose_days' );
			if ( $days < 1 ) {
				continue;
			}
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$table  = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE program_id = %d AND stage IN ('waiting','held','intake_scheduled','intake_done') AND updated_at < %s", $program->ID, $cutoff ) );
			foreach ( $ids as $id ) {
				$now = current_time( 'mysql', true );
				$wpdb->update( $table, array( 'stage' => 'closed', 'close_reason' => 'auto_closed', 'closed_at' => $now, 'updated_at' => $now, 'updated_by' => 0 ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				HSC_BT_Log::add( 'referral', (int) $id, $program->ID, 'auto_closed', $days . ' days without update' );
				$r = self::get( (int) $id );
				if ( $r && (int) $r->bed_group_id && $r->held_at ) {
					HSC_BT_Events::record( 'hold_released', array( 'program_id' => $program->ID, 'bed_group_id' => (int) $r->bed_group_id, 'referral_id' => (int) $id, 'user_id' => 0, 'data' => array( 'why' => 'auto_closed' ) ) );
				}
				if ( $r ) {
					HSC_BT_Events::record( 'referral_closed', array( 'program_id' => $program->ID, 'bed_group_id' => (int) $r->bed_group_id, 'referral_id' => (int) $id, 'user_id' => 0, 'data' => array( 'reason' => 'auto_closed', 'rule_days' => $days, 'days_on_list' => self::days_waiting( $r ), 'no_shows' => (int) $r->no_shows ) + HSC_BT_Events::household( $r ) ) );
				}
				++$closed;
			}
		}
		HSC_BT_Data::flush_cache();
		return $closed;
	}

	/** Delete closed referrals older than the retention period. */
	public static function purge(): int {
		global $wpdb;
		$days   = (int) HSC_BT_Settings::get( 'retention_days' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE closed_at IS NOT NULL AND closed_at < %s", $cutoff ) );
	}

	public static function household_text( object $r ): string {
		$parts = array();
		/* translators: %d: number of adults */
		$parts[] = sprintf( _n( '%d adult', '%d adults', (int) $r->adults, 'hsc-bed-tracker' ), (int) $r->adults );
		if ( (int) $r->children > 0 ) {
			/* translators: %d: number of children */
			$parts[] = sprintf( _n( '%d child', '%d children', (int) $r->children, 'hsc-bed-tracker' ), (int) $r->children );
		}
		$needs = self::needs();
		foreach ( array_filter( explode( ',', (string) $r->needs ) ) as $n ) {
			if ( isset( $needs[ $n ] ) ) {
				$parts[] = $needs[ $n ];
			}
		}
		return implode( ', ', $parts );
	}
}
