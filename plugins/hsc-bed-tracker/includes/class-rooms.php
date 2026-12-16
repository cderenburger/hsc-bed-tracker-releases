<?php
/**
 * How a bed type's space is counted: by bed, by room, or as a pool of flexible rooms.
 *
 *   bed   (default) Shelters enter empty beds. One person takes one bed.
 *   room            Shelters enter empty rooms. One household takes one whole room, whatever its
 *                   size. "Room size" is how many people a room fits: going over it is a warning only.
 *   flex            A pool of named rooms (for example a women's shelter that serves single women
 *                   and women with children). Each room is marked for families, single adults or both,
 *                   and the shelter sets each room's state on Update today:
 *                     empty    nobody in it
 *                     singles  single adults in it, with a number of spots still open
 *                     full     no space
 *                   A household with children or more than one adult needs a whole (empty) room.
 *                   A single adult takes one spot; the room then stays open to more single adults.
 *
 * Holds on flexible rooms record which room they hold (referrals.room). Open space is worked out
 * from the room states minus the active holds in each room, the same way empty beds minus holds
 * gives open beds.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Rooms {

	public const STATES = array( 'empty', 'singles', 'full' );

	/** @var array<int,array<string,object[]>>|null bed_group_id => room key => holding referrals */
	private static $holds = null;

	public static function units(): array {
		return array(
			'bed'  => __( 'Beds: one person takes one bed', 'hsc-bed-tracker' ),
			'room' => __( 'Rooms or units: one household takes a whole room', 'hsc-bed-tracker' ),
			'flex' => __( 'Flexible rooms: each room is for families, single adults or both', 'hsc-bed-tracker' ),
		);
	}

	public static function unit( int $bed_group_id ): string {
		$u = (string) get_post_meta( $bed_group_id, '_hsc_count_unit', true );
		return isset( self::units()[ $u ] ) ? $u : 'bed';
	}

	public static function is_flex( int $bed_group_id ): bool {
		return 'flex' === self::unit( $bed_group_id );
	}

	/** People a room fits, for "room" bed types (0 = not set). */
	public static function room_size( int $bed_group_id ): int {
		return (int) get_post_meta( $bed_group_id, '_hsc_room_size', true );
	}

	/**
	 * Rooms in a flexible pool, in order.
	 *
	 * @return array<string,array{key:string,name:string,size:int,ada:int,families:int,singles:int,state:string,spots:int}>
	 */
	public static function rooms( int $bed_group_id ): array {
		$raw = get_post_meta( $bed_group_id, '_hsc_rooms', true );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $room ) {
			$room = self::clean_room( (array) $room );
			if ( $room ) {
				$out[ $room['key'] ] = $room;
			}
		}
		return $out;
	}

	private static function clean_room( array $room ): ?array {
		$key  = sanitize_key( (string) ( $room['key'] ?? '' ) );
		$name = sanitize_text_field( (string) ( $room['name'] ?? '' ) );
		if ( '' === $key || '' === $name ) {
			return null;
		}
		$size  = max( 1, min( 99, absint( $room['size'] ?? 1 ) ) );
		$state = in_array( $room['state'] ?? '', self::STATES, true ) ? $room['state'] : 'full';
		return array(
			'key'      => $key,
			'name'     => mb_substr( $name, 0, 60 ),
			'size'     => $size,
			'ada'      => empty( $room['ada'] ) ? 0 : 1,
			'families' => empty( $room['families'] ) ? 0 : 1,
			'singles'  => empty( $room['singles'] ) ? 0 : 1,
			'state'    => $state,
			'spots'    => 'singles' === $state ? max( 0, min( $size, absint( $room['spots'] ?? 0 ) ) ) : 0,
		);
	}

	public static function save_rooms( int $bed_group_id, array $rooms ): void {
		update_post_meta( $bed_group_id, '_hsc_rooms', array_values( $rooms ) );
		// Keep the plain "empty" count meaningful for lists and exports: rooms that are not full.
		update_post_meta( $bed_group_id, '_hsc_open_count', count( array_filter( $rooms, static fn( $x ) => 'full' !== $x['state'] ) ) );
		self::flush();
	}

	public static function flush(): void {
		self::$holds = null;
	}

	/** Does this household need a whole room? (children, more than one adult, or a couple) */
	public static function is_whole( object $r ): bool {
		return (int) $r->children > 0 || (int) $r->adults > 1 || in_array( 'couple', explode( ',', (string) ( $r->needs ?? '' ) ), true );
	}

	public static function people( object $r ): int {
		return max( 1, (int) $r->adults + (int) $r->children );
	}

	/** @return array<string,object[]> room key => referrals holding it */
	public static function holds_in( int $bed_group_id ): array {
		global $wpdb;
		if ( null === self::$holds ) {
			$table = HSC_BT_Referrals::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows        = $wpdb->get_results( "SELECT * FROM {$table} WHERE bed_group_id > 0 AND room <> '' AND stage IN ('held','intake_scheduled','intake_done')" );
			self::$holds = array();
			foreach ( (array) $rows as $row ) {
				self::$holds[ (int) $row->bed_group_id ][ (string) $row->room ][] = $row;
			}
		}
		return self::$holds[ $bed_group_id ] ?? array();
	}

	/**
	 * What one room is open for right now, after its holds.
	 *
	 * @param object[] $holds Referrals holding this room.
	 * @param int      $skip  A referral to leave out (when moving its own hold).
	 * @return array{family:bool,spots:int}
	 */
	public static function room_open( array $room, array $holds, int $skip = 0 ): array {
		$holds  = array_filter( $holds, static fn( $x ) => (int) $x->id !== $skip );
		$whole  = count( array_filter( $holds, array( __CLASS__, 'is_whole' ) ) );
		$single = count( $holds ) - $whole;
		if ( 'full' === $room['state'] || $whole > 0 ) {
			return array( 'family' => false, 'spots' => 0 );
		}
		if ( 'singles' === $room['state'] ) {
			return array( 'family' => false, 'spots' => max( 0, $room['spots'] - $single ) );
		}
		// Empty room.
		if ( $single > 0 ) {
			return array( 'family' => false, 'spots' => max( 0, $room['size'] - $single ) );
		}
		return array(
			'family' => (bool) $room['families'],
			'spots'  => $room['singles'] ? $room['size'] : 0,
		);
	}

	/**
	 * Open space in a flexible pool, by who it fits. ADA rooms are counted apart
	 * (ada_family_rooms, ada_single_spots), because they are kept for households that need ADA:
	 * family_rooms, single_spots and single_rooms are what any household can be held into.
	 *
	 * @return array{family_rooms:int,single_spots:int,single_rooms:int,ada_family_rooms:int,ada_single_spots:int,ada_single_rooms:int,open_rooms:int,rooms:int}
	 */
	public static function summary( int $bed_group_id ): array {
		$holds = self::holds_in( $bed_group_id );
		$out   = array( 'family_rooms' => 0, 'single_spots' => 0, 'single_rooms' => 0, 'ada_family_rooms' => 0, 'ada_single_spots' => 0, 'ada_single_rooms' => 0, 'open_rooms' => 0, 'rooms' => 0 );
		foreach ( self::rooms( $bed_group_id ) as $key => $room ) {
			++$out['rooms'];
			$o = self::room_open( $room, $holds[ $key ] ?? array() );
			if ( $room['ada'] ) {
				$out['ada_family_rooms'] += $o['family'] ? 1 : 0;
				$out['ada_single_spots'] += $o['spots'];
				$out['ada_single_rooms'] += $o['spots'] > 0 ? 1 : 0;
			} else {
				if ( $o['family'] ) {
					++$out['family_rooms'];
				}
				if ( $o['spots'] > 0 ) {
					$out['single_spots'] += $o['spots'];
					++$out['single_rooms'];
				}
			}
			if ( $o['family'] || $o['spots'] > 0 ) {
				++$out['open_rooms'];
			}
		}
		return $out;
	}

	/** Households at this shelter waiting with the ADA need (not already holding ADA space). */
	private static function ada_waiting( int $program_id ): bool {
		return (bool) HSC_BT_Referrals::waiting_with_need( $program_id, 'accessible' );
	}

	private static function has_need( object $r, string $need ): bool {
		return in_array( $need, array_filter( explode( ',', (string) ( $r->needs ?? '' ) ) ), true );
	}

	/**
	 * Rooms in a pool this household can go into now, best first.
	 *
	 * Rules: a whole-room household needs an empty room marked for families; a single adult needs a
	 * spot in a room open to single adults. ADA rooms are kept for households that need ADA:
	 * navigators never get one for anyone else, and the shelter only when nobody who needs it is waiting.
	 * A household that needs ADA goes into an ADA room when the pool has one.
	 *
	 * @return array<string,int> room key => spots it offers this household (1 for a whole room).
	 */
	public static function candidates( object $r, int $bed_group_id, bool $manager ): array {
		$rooms   = self::rooms( $bed_group_id );
		$holds   = self::holds_in( $bed_group_id );
		$whole   = self::is_whole( $r );
		$ada     = self::has_need( $r, 'accessible' );
		$has_ada = (bool) array_filter( $rooms, static fn( $x ) => $x['ada'] );
		$pid     = HSC_BT_Data::bed_group_program( $bed_group_id );
		$ada_ok  = $manager && ! self::ada_waiting( $pid );
		$skip    = (int) ( $r->id ?? 0 );
		$people  = self::people( $r );
		$out     = array();
		$rank    = array();

		foreach ( $rooms as $key => $room ) {
			if ( $ada && $has_ada && ! $room['ada'] ) {
				continue;
			}
			if ( ! $ada && $room['ada'] && ! $ada_ok ) {
				continue;
			}
			$o = self::room_open( $room, $holds[ $key ] ?? array(), $skip );
			if ( $whole ? ! $o['family'] : $o['spots'] < 1 ) {
				continue;
			}
			$out[ $key ] = $whole ? 1 : $o['spots'];
			// Lower is better. Non-ADA rooms before ADA rooms for households that don't need ADA.
			$score = ( ! $ada && $room['ada'] ) ? 1000 : 0;
			if ( $whole ) {
				// The smallest room that fits, then the largest of those that don't.
				$score += $room['size'] >= $people ? $room['size'] : 100 - $room['size'];
			} else {
				// Fill shared rooms first, then rooms only for single adults, then rooms for either.
				$shared = 'singles' === $room['state'] || ! empty( $holds[ $key ] );
				$score += $shared ? 0 : ( $room['families'] ? 200 : 100 );
			}
			$rank[ $key ] = $score;
		}
		uksort( $out, static fn( $a, $b ) => $rank[ $a ] <=> $rank[ $b ] ?: strcmp( $a, $b ) );
		return $out;
	}

	/**
	 * Open space as lines of text, by who it fits. Each open ADA room gets its own line, because
	 * it is kept for households that need ADA:
	 *   [ ['Families', '0 rooms'], ['Single adults', '2 spots in 1 room'],
	 *     ['ADA room (kept for ADA needs)', 'Empty: 1 family or 3 single adults'] ]
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function fits_lines( int $bed_group_id ): array {
		$s = self::summary( $bed_group_id );
		/* translators: %d: rooms */
		$lines   = array( array( __( 'Families', 'hsc-bed-tracker' ), sprintf( _n( '%d room', '%d rooms', $s['family_rooms'], 'hsc-bed-tracker' ), $s['family_rooms'] ) ) );
		/* translators: %d: spots */
		$spots   = sprintf( _n( '%d spot', '%d spots', $s['single_spots'], 'hsc-bed-tracker' ), $s['single_spots'] );
		/* translators: %d: rooms */
		$in      = $s['single_spots'] ? ' ' . sprintf( _n( 'in %d room', 'in %d rooms', $s['single_rooms'], 'hsc-bed-tracker' ), $s['single_rooms'] ) : '';
		$lines[] = array( __( 'Single adults', 'hsc-bed-tracker' ), $spots . $in );

		$holds = self::holds_in( $bed_group_id );
		foreach ( self::rooms( $bed_group_id ) as $key => $room ) {
			if ( ! $room['ada'] ) {
				continue;
			}
			$o = self::room_open( $room, $holds[ $key ] ?? array() );
			if ( ! $o['family'] && $o['spots'] < 1 ) {
				continue;
			}
			if ( $o['family'] && $o['spots'] ) {
				/* translators: %d: people */
				$what = sprintf( __( '1 open (fits 1 family or %d single adults)', 'hsc-bed-tracker' ), $o['spots'] );
			} elseif ( $o['family'] ) {
				$what = __( '1 open (fits 1 family)', 'hsc-bed-tracker' );
			} else {
				/* translators: %d: spots */
				$what = sprintf( _n( '%d spot open for a single adult', '%d spots open for single adults', $o['spots'], 'hsc-bed-tracker' ), $o['spots'] );
			}
			/* translators: %s: room name */
			$lines[] = array( false !== stripos( $room['name'], 'ADA' ) ? sprintf( __( '%s (only for ADA needs)', 'hsc-bed-tracker' ), $room['name'] ) : sprintf( __( '%s (ADA, only for ADA needs)', 'hsc-bed-tracker' ), $room['name'] ), $what );
		}
		return $lines;
	}

	/**
	 * Bed board rows for flexible rooms, one per kind of open space, each with its own count:
	 * family rooms, single-adult spots, then each open ADA room.
	 *
	 * @return array[] Each: kind (family|single|ada), label, count, unit, detail.
	 */
	public static function board_rows( int $bed_group_id ): array {
		$s    = self::summary( $bed_group_id );
		$rows = array(
			array(
				'kind'   => 'family',
				'label'  => __( 'Family rooms', 'hsc-bed-tracker' ),
				'count'  => (int) $s['family_rooms'],
				/* translators: unit after a number on the bed board */
				'unit'   => _n( 'room open', 'rooms open', (int) $s['family_rooms'], 'hsc-bed-tracker' ),
				'detail' => __( 'A whole room for one household with children, or more than one adult', 'hsc-bed-tracker' ),
			),
			array(
				'kind'   => 'single',
				'label'  => __( 'Single-adult spots', 'hsc-bed-tracker' ),
				'count'  => (int) $s['single_spots'],
				/* translators: unit after a number on the bed board */
				'unit'   => _n( 'spot open', 'spots open', (int) $s['single_spots'], 'hsc-bed-tracker' ),
				'detail' => $s['single_spots']
					/* translators: %d: rooms */
					? sprintf( _n( 'Shared, in %d room', 'Shared, in %d rooms', (int) $s['single_rooms'], 'hsc-bed-tracker' ), (int) $s['single_rooms'] )
					: __( 'Shared room, one spot per adult', 'hsc-bed-tracker' ),
			),
		);
		$holds = self::holds_in( $bed_group_id );
		foreach ( self::rooms( $bed_group_id ) as $key => $room ) {
			if ( ! $room['ada'] ) {
				continue;
			}
			$o = self::room_open( $room, $holds[ $key ] ?? array() );
			if ( ! $o['family'] && $o['spots'] < 1 ) {
				continue;
			}
			if ( $o['family'] && $o['spots'] ) {
				/* translators: %d: people */
				$what = sprintf( __( 'For ADA needs: 1 family, or %d single adults', 'hsc-bed-tracker' ), $o['spots'] );
			} elseif ( $o['family'] ) {
				$what = __( 'For ADA needs: 1 family', 'hsc-bed-tracker' );
			} else {
				/* translators: %d: spots */
				$what = sprintf( _n( 'For ADA needs: %d spot for a single adult', 'For ADA needs: %d spots for single adults', $o['spots'], 'hsc-bed-tracker' ), $o['spots'] );
			}
			$rows[] = array(
				'kind'   => 'ada',
				'label'  => false !== stripos( $room['name'], 'ADA' ) ? $room['name'] : $room['name'] . ' ' . __( '(ADA)', 'hsc-bed-tracker' ),
				'count'  => 1,
				/* translators: unit after a number on the bed board */
				'unit'   => _n( 'room open', 'rooms open', 1, 'hsc-bed-tracker' ),
				'detail' => $what,
			);
		}
		return $rows;
	}

	/** Places open to this household in a pool: rooms for a whole-room household, spots for a single adult. */
	public static function available_for( object $r, int $bed_group_id, bool $manager ): int {
		return array_sum( self::candidates( $r, $bed_group_id, $manager ) );
	}

	/**
	 * The room to hold for a household: the one asked for if it fits, else the best one.
	 *
	 * @return string|WP_Error Room key.
	 */
	public static function pick( object $r, int $bed_group_id, bool $manager, string $want = '' ) {
		$rooms = self::rooms( $bed_group_id );
		if ( '' !== $want ) {
			if ( ! isset( $rooms[ $want ] ) ) {
				return new WP_Error( 'hsc_room', __( 'That room is not part of this bed type.', 'hsc-bed-tracker' ) );
			}
			if ( $manager ) {
				// The shelter can choose a specific room even outside the usual rules, as long as it has space.
				$o = self::room_open( $rooms[ $want ], self::holds_in( $bed_group_id )[ $want ] ?? array(), (int) ( $r->id ?? 0 ) );
				if ( self::is_whole( $r ) ? $o['family'] || ( 'empty' === $rooms[ $want ]['state'] && $o['spots'] >= $rooms[ $want ]['size'] ) : $o['spots'] > 0 ) {
					if ( $rooms[ $want ]['ada'] && ! self::has_need( $r, 'accessible' ) && self::ada_waiting( HSC_BT_Data::bed_group_program( $bed_group_id ) ) ) {
						return new WP_Error( 'hsc_reserved', self::ada_room_text( $rooms[ $want ]['name'], HSC_BT_Data::bed_group_program( $bed_group_id ) ) );
					}
					return $want;
				}
				return new WP_Error( 'hsc_full', __( 'That room has no space for this household right now.', 'hsc-bed-tracker' ) );
			}
		}
		$keys = array_keys( self::candidates( $r, $bed_group_id, $manager ) );
		if ( $keys ) {
			return (string) $keys[0];
		}
		// Say so when the only space that would fit is an ADA room kept for ADA needs.
		if ( ! self::has_need( $r, 'accessible' ) && self::candidates( (object) array_merge( (array) $r, array( 'needs' => trim( (string) ( $r->needs ?? '' ) . ',accessible', ',' ) ) ), $bed_group_id, $manager ) ) {
			return new WP_Error(
				'hsc_reserved',
				$manager
					? self::ada_room_text( __( 'The only open room that fits', 'hsc-bed-tracker' ), HSC_BT_Data::bed_group_program( $bed_group_id ) )
					: __( 'The only open room that fits this household is an ADA room, kept for households that need ADA. If this household needs ADA, check “Needs accessible (ADA) bed”. Otherwise the shelter can place them in the ADA room when nobody who needs ADA is waiting.', 'hsc-bed-tracker' )
			);
		}
		return new WP_Error(
			'hsc_full',
			self::is_whole( $r )
				? __( 'No empty room for families is open in this bed type right now. A household with children or more than one adult needs a whole room.', 'hsc-bed-tracker' )
				: __( 'No spot for a single adult is open in this bed type right now.', 'hsc-bed-tracker' )
		);
	}

	public static function ada_room_text( string $room, int $program_id ): string {
		return sprintf(
			/* translators: 1: room name, 2: HMIS client IDs */
			__( '%1$s is an ADA room, kept for households that need ADA, and these are waiting at this shelter: %2$s. Hold it for one of them first.', 'hsc-bed-tracker' ),
			$room,
			implode( ', ', HSC_BT_Referrals::waiting_ids( $program_id, array( 'accessible' ) ) )
		);
	}

	public static function room_name( int $bed_group_id, string $key ): string {
		return self::rooms( $bed_group_id )[ $key ]['name'] ?? '';
	}

	/** "Women's rooms: Room 2" or just the bed type. */
	public static function place_label( int $bed_group_id, string $room = '' ): string {
		$name = '' !== $room ? self::room_name( $bed_group_id, $room ) : '';
		return $name ? get_the_title( $bed_group_id ) . ': ' . $name : get_the_title( $bed_group_id );
	}

	/** Is the room a household holds an ADA room? */
	public static function is_ada_room( int $bed_group_id, string $key ): bool {
		return '' !== $key && ! empty( self::rooms( $bed_group_id )[ $key ]['ada'] );
	}

	/** Does the pool have an ADA room? */
	public static function has_ada_room( int $bed_group_id ): bool {
		return (bool) array_filter( self::rooms( $bed_group_id ), static fn( $x ) => $x['ada'] );
	}

	/**
	 * Over-size warning (never a block): the household is bigger than the room it holds.
	 * Single adults share and never trigger it.
	 */
	public static function size_warning( object $r, int $bed_group_id = 0, string $room = '' ): string {
		$bed_group_id = $bed_group_id ?: (int) $r->bed_group_id;
		$room         = '' !== $room ? $room : (string) ( $r->room ?? '' );
		if ( ! $bed_group_id || ! self::is_whole( $r ) ) {
			return '';
		}
		$unit = self::unit( $bed_group_id );
		$size = 0;
		$name = get_the_title( $bed_group_id );
		if ( 'room' === $unit ) {
			$size = self::room_size( $bed_group_id );
		} elseif ( 'flex' === $unit && '' !== $room ) {
			$size = (int) ( self::rooms( $bed_group_id )[ $room ]['size'] ?? 0 );
			$name = self::place_label( $bed_group_id, $room );
		}
		$people = self::people( $r );
		if ( ! $size || $people <= $size ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of people, 2: room, 3: room size */
			__( 'This household has %1$d people, and %2$s fits %3$d. That is allowed: plan for extra space with the shelter (mats, a play pen, a shared space or a second room).', 'hsc-bed-tracker' ),
			$people,
			$name,
			$size
		);
	}

	/** A household moved into its held room: the room fills, or loses one shared spot. */
	public static function moved_in( int $bed_group_id, string $key, object $r ): void {
		$rooms = self::rooms( $bed_group_id );
		if ( ! isset( $rooms[ $key ] ) ) {
			return;
		}
		$old  = $rooms[ $key ];
		$room = $old;
		if ( self::is_whole( $r ) ) {
			$room['state'] = 'full';
			$room['spots'] = 0;
		} else {
			$spots         = 'singles' === $room['state'] ? $room['spots'] - 1 : $room['size'] - 1;
			$room['state'] = $spots > 0 ? 'singles' : 'full';
			$room['spots'] = max( 0, $spots );
		}
		$rooms[ $key ] = $room;
		self::save_rooms( $bed_group_id, $rooms );
		self::record_change( $bed_group_id, $old, $room, 'moved_in' );
	}

	/**
	 * Save the shelter's room states from Update today.
	 *
	 * @param array $submitted room key => [state, spots, families, singles].
	 * @return int Rooms changed.
	 */
	public static function save_states( int $bed_group_id, array $submitted ): int {
		$rooms   = self::rooms( $bed_group_id );
		$changed = 0;
		foreach ( $rooms as $key => $old ) {
			if ( ! isset( $submitted[ $key ] ) || ! is_array( $submitted[ $key ] ) ) {
				continue;
			}
			$in            = $submitted[ $key ];
			$room          = $old;
			$room['state'] = in_array( $in['state'] ?? '', self::STATES, true ) ? $in['state'] : $old['state'];
			$room['spots'] = 'singles' === $room['state'] ? max( 0, min( $room['size'], absint( $in['spots'] ?? 0 ) ) ) : 0;
			if ( 'singles' === $room['state'] && $room['spots'] < 1 ) {
				$room['state'] = 'full';
			}
			// Who it can take is set while the room is empty. A shared room takes single adults;
			// a full room takes no one, and keeps its ticks for when it is empty again.
			if ( 'empty' === $room['state'] ) {
				$room['families'] = empty( $in['families'] ) ? 0 : 1;
				$room['singles']  = empty( $in['singles'] ) ? 0 : 1;
			} elseif ( 'singles' === $room['state'] ) {
				$room['singles'] = 1;
			}
			if ( $room !== $old ) {
				$rooms[ $key ] = $room;
				self::record_change( $bed_group_id, $old, $room, 'update_today' );
				++$changed;
			}
		}
		if ( $changed ) {
			self::save_rooms( $bed_group_id, $rooms );
		}
		return $changed;
	}

	/** One reporting event per room change, so reports can show how often rooms flex. */
	private static function record_change( int $bed_group_id, array $old, array $new, string $via ): void {
		$pick = static fn( $x ) => array(
			'state'    => $x['state'],
			'spots'    => $x['spots'],
			'families' => $x['families'],
			'singles'  => $x['singles'],
		);
		$uses = $old['families'] !== $new['families'] || $old['singles'] !== $new['singles'];
		HSC_BT_Events::record(
			'room_changed',
			array(
				'bed_group_id' => $bed_group_id,
				'data'         => array(
					'room'         => $new['name'],
					'room_key'     => $new['key'],
					'size'         => $new['size'],
					'ada'          => $new['ada'],
					'from'         => $pick( $old ),
					'to'           => $pick( $new ),
					'use_switched' => $uses ? 1 : 0,
					'via'          => $via,
				),
			)
		);
		HSC_BT_Log::add( 'bed_group', $bed_group_id, HSC_BT_Data::bed_group_program( $bed_group_id ), 'room_changed', $new['name'] . ': ' . self::state_text( $old ) . ' → ' . self::state_text( $new ) );
	}

	/** Short text for a room's state and use, for logs and screens. */
	public static function state_text( array $room ): string {
		$state = array(
			'empty'   => __( 'Empty', 'hsc-bed-tracker' ),
			/* translators: %d: open spots */
			'singles' => sprintf( _n( 'Shared, %d spot open', 'Shared, %d spots open', $room['spots'], 'hsc-bed-tracker' ), $room['spots'] ),
			'full'    => __( 'Full', 'hsc-bed-tracker' ),
		);
		return $state[ $room['state'] ] . ' (' . self::uses_text( $room ) . ')';
	}

	public static function uses_text( array $room ): string {
		$uses = array();
		if ( $room['families'] ) {
			$uses[] = __( 'families', 'hsc-bed-tracker' );
		}
		if ( $room['singles'] ) {
			$uses[] = __( 'single adults', 'hsc-bed-tracker' );
		}
		return $uses ? implode( ' or ', $uses ) : __( 'not in use', 'hsc-bed-tracker' );
	}

	/**
	 * Admin: room rows from the bed type screen. Rows with no name are dropped. A new row gets a
	 * new key; existing keys keep their state.
	 */
	/**
	 * Save the rooms list from wp-admin or the Beds and rooms page. A row with no name is skipped
	 * (a blank "add a room" row); a row with remove ticked is removed. A room that someone holds
	 * is never removed, so a hold can't lose its room.
	 *
	 * @return array{added:string[],removed:string[],changed:string[],kept:string[]} Room names.
	 */
	public static function save_admin_rows( int $bed_group_id, array $rows ): array {
		$old   = self::rooms( $bed_group_id );
		$holds = self::holds_in( $bed_group_id );
		$out   = array();
		$res   = array( 'added' => array(), 'removed' => array(), 'changed' => array(), 'kept' => array() );
		$next  = 1;
		foreach ( array_keys( $old ) as $k ) {
			$next = max( $next, (int) substr( $k, 1 ) + 1 );
		}
		foreach ( $rows as $row ) {
			$row  = (array) $row;
			$key  = sanitize_key( (string) ( $row['key'] ?? '' ) );
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			if ( isset( $old[ $key ] ) && ( ! empty( $row['remove'] ) || '' === $name ) ) {
				continue; // Removed (checked below, so a held room stays).
			}
			if ( '' === $name ) {
				continue;
			}
			if ( '' === $key || ! isset( $old[ $key ] ) ) {
				$key = 'r' . $next++;
			}
			$base = $old[ $key ] ?? array( 'state' => 'full', 'spots' => 0 );
			$room = self::clean_room(
				array(
					'key'      => $key,
					'name'     => $name,
					'size'     => $row['size'] ?? 1,
					'ada'      => ! empty( $row['ada'] ),
					'families' => ! empty( $row['families'] ),
					'singles'  => ! empty( $row['singles'] ),
					'state'    => $base['state'],
					'spots'    => $base['spots'],
				)
			);
			if ( ! $room ) {
				continue;
			}
			$out[ $key ] = $room;
			if ( ! isset( $old[ $key ] ) ) {
				$res['added'][] = $room['name'];
			} elseif ( $room !== $old[ $key ] ) {
				$res['changed'][] = $room['name'];
			}
		}
		foreach ( $old as $key => $room ) {
			if ( isset( $out[ $key ] ) ) {
				continue;
			}
			if ( ! empty( $holds[ $key ] ) ) {
				$out[ $key ]     = $room; // Someone holds it: keep it.
				$res['kept'][]   = $room['name'];
			} else {
				$res['removed'][] = $room['name'];
			}
		}
		// Keep the original order, with new rooms at the end.
		$ordered = array();
		foreach ( array_keys( $old ) as $key ) {
			if ( isset( $out[ $key ] ) ) {
				$ordered[ $key ] = $out[ $key ];
			}
		}
		$ordered += $out;
		if ( $res['added'] || $res['removed'] || $res['changed'] || array_keys( $ordered ) !== array_keys( $old ) ) {
			self::save_rooms( $bed_group_id, $ordered );
		}
		return $res;
	}
}
