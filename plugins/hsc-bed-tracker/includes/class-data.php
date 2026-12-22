<?php
/**
 * Reading and writing programs, bed groups and counts.
 *
 * How counts work:
 *   Shelters report "empty beds now", including beds on hold.
 *   Open for a new hold = empty beds - active holds (never below 0).
 *   When a held household moves in, the empty count drops by one automatically.
 *   When a hold ends as a no-show or is released, the bed is open again.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Data {

	/** @var array<int,int>|null */
	private static $hold_counts = null;

	/** Plain-text title (no HTML entities), for logs and emails. */
	public static function plain_title( int $post_id ): string {
		return html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' );
	}

	public static function user_agency( ?int $user_id = null ): int {
		$user_id = $user_id ?? get_current_user_id();
		return (int) get_user_meta( $user_id, 'hsc_agency_id', true );
	}

	/**
	 * A staff member's work phone (user meta hsc_phone), as they typed it.
	 * Staff contact details, not client details: clients are never stored by name or phone.
	 */
	public static function staff_phone( int $user_id ): string {
		return (string) get_user_meta( $user_id, 'hsc_phone', true );
	}

	/** Keep a phone number to digits and the usual separators (and "ext"), 30 characters at most. */
	public static function clean_phone( string $phone ): string {
		$phone = preg_replace( '/[^0-9+().\-\s#extEXT]/', '', $phone );
		return substr( trim( (string) preg_replace( '/\s+/', ' ', (string) $phone ) ), 0, 30 );
	}

	public static function program_agency( int $program_id ): int {
		$terms = wp_get_object_terms( $program_id, 'hsc_agency', array( 'fields' => 'ids' ) );
		return ( ! is_wp_error( $terms ) && $terms ) ? (int) $terms[0] : 0;
	}

	/** An agency's own website (Agencies screen in the WordPress admin), or ''. */
	public static function agency_website( int $agency_id ): string {
		$url = $agency_id ? (string) get_term_meta( $agency_id, 'hsc_website', true ) : '';
		return self::is_web_address( $url ) ? $url : '';
	}

	/** An http(s) address with a host, for example https://www.example.org. */
	public static function is_web_address( string $url ): bool {
		return (bool) preg_match( '~^https?://~i', $url ) && false !== filter_var( $url, FILTER_VALIDATE_URL ) && (bool) wp_parse_url( $url, PHP_URL_HOST );
	}

	/**
	 * Programs grouped by agency, for public lists that name each agency once (Cory, Dec 9).
	 * A program with no agency is its own group, named by its title.
	 *
	 * @param WP_Post[] $programs
	 * @return array<int,array{name:string,website:string,programs:WP_Post[]}>
	 */
	public static function group_by_agency( array $programs ): array {
		$groups = array();
		foreach ( self::by_shelter( $programs ) as $p ) {
			$agency = self::program_agency( (int) $p->ID );
			$key    = $agency ? 'a' . $agency : 'p' . $p->ID;
			if ( ! isset( $groups[ $key ] ) ) {
				$term           = $agency ? get_term( $agency, 'hsc_agency' ) : null;
				$groups[ $key ] = array(
					'name'     => $term && ! is_wp_error( $term ) ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : self::plain_title( (int) $p->ID ),
					'website'  => self::agency_website( $agency ),
					'programs' => array(),
				);
			}
			$groups[ $key ]['programs'][] = $p;
		}
		return array_values( $groups );
	}

	/** Can the current user update this program's counts, details and referral list? */
	public static function can_edit_program( int $program_id ): bool {
		if ( ! $program_id || 'hsc_program' !== get_post_type( $program_id ) ) {
			return false;
		}
		if ( current_user_can( 'hsc_manage_all' ) ) {
			return true;
		}
		if ( ! current_user_can( 'hsc_update_counts' ) ) {
			return false;
		}
		$agency = self::user_agency();
		return $agency > 0 && self::program_agency( $program_id ) === $agency;
	}

	/** Can the current user see this program's referral list? */
	public static function can_view_referrals( int $program_id ): bool {
		return current_user_can( 'hsc_view_all_referrals' ) || self::can_edit_program( $program_id );
	}

	/** Programs the current user can update. */
	public static function my_programs(): array {
		$args = array(
			'post_type'      => 'hsc_program',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);
		if ( ! current_user_can( 'hsc_manage_all' ) ) {
			$agency = self::user_agency();
			if ( ! $agency || ! current_user_can( 'hsc_update_counts' ) ) {
				return array();
			}
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'taxonomy' => 'hsc_agency',
					'terms'    => $agency,
				),
			);
		}
		return self::by_shelter( get_posts( $args ) );
	}

	/** The shelter (agency) a program belongs to, for example "Kitsap Rescue Mission". */
	public static function shelter_name( int $program_id ): string {
		return self::term_list( $program_id, 'hsc_agency' );
	}

	/**
	 * "Kitsap Rescue Mission: Men's pod" (or "Men's pod (Kitsap Rescue Mission)" inside a sentence);
	 * just one name when it has no agency or one name holds the other.
	 */
	public static function program_label( $program, bool $in_sentence = false ): string {
		$title   = html_entity_decode( get_the_title( $program ), ENT_QUOTES, 'UTF-8' );
		$shelter = self::shelter_name( is_object( $program ) ? (int) $program->ID : (int) $program );
		if ( '' === $shelter || false !== stripos( $title, $shelter ) ) {
			return $title; // "Salvation Army Drop-in Shelter" already names its shelter.
		}
		if ( false !== stripos( $shelter, $title ) ) {
			return $shelter;
		}
		if ( $in_sentence ) {
			/* translators: 1: program, 2: shelter (agency). Used inside a sentence: "Code K7M-4Q2 at Men's pod (Kitsap Rescue Mission)" */
			return sprintf( __( '%1$s (%2$s)', 'hsc-bed-tracker' ), $title, $shelter );
		}
		/* translators: 1: shelter (agency), 2: program */
		return sprintf( __( '%1$s: %2$s', 'hsc-bed-tracker' ), $shelter, $title );
	}

	/**
	 * Programs in shelter (agency) order, then by name; programs with no agency last.
	 *
	 * @param WP_Post[] $programs
	 * @return WP_Post[]
	 */
	public static function by_shelter( array $programs ): array {
		usort(
			$programs,
			static function ( $a, $b ) {
				$sa = self::shelter_name( (int) $a->ID );
				$sb = self::shelter_name( (int) $b->ID );
				return ( '' === $sa ) <=> ( '' === $sb ) ?: strcasecmp( $sa, $sb ) ?: strcasecmp( $a->post_title, $b->post_title );
			}
		);
		return $programs;
	}

	public static function all_programs( string $kind = '' ): array {
		$args = array(
			'post_type'      => 'hsc_program',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);
		if ( $kind ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'dropin' === $kind
					? array( 'key' => '_hsc_kind', 'value' => 'dropin' )
					: array(
						'relation' => 'OR',
						array( 'key' => '_hsc_kind', 'value' => 'beds' ),
						array( 'key' => '_hsc_kind', 'compare' => 'NOT EXISTS' ),
					),
			);
		}
		return self::by_shelter( get_posts( $args ) );
	}

	public static function is_dropin( int $program_id ): bool {
		return 'dropin' === get_post_meta( $program_id, '_hsc_kind', true );
	}

	public static function meta( int $program_id, string $key ) {
		$fields = HSC_BT_Fields::program();
		return HSC_BT_Fields::value( $program_id, $key, $fields[ $key ] ?? array() );
	}

	public static function bed_groups( int $program_id ): array {
		return get_posts(
			array(
				'post_type'      => 'hsc_bed_group',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
				'meta_key'       => '_hsc_program_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $program_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	public static function bed_group_program( int $bed_group_id ): int {
		return (int) get_post_meta( $bed_group_id, '_hsc_program_id', true );
	}

	public static function empty_count( int $bed_group_id ): int {
		return max( 0, (int) get_post_meta( $bed_group_id, '_hsc_open_count', true ) );
	}

	public static function held_count( int $bed_group_id ): int {
		if ( null === self::$hold_counts ) {
			self::$hold_counts = HSC_BT_Referrals::active_hold_counts();
		}
		return (int) ( self::$hold_counts[ $bed_group_id ] ?? 0 );
	}

	public static function flush_cache(): void {
		self::$hold_counts = null;
		HSC_BT_Rooms::flush();
	}

	/**
	 * Places open for a new hold: beds, rooms, or (flexible rooms) rooms open to anyone.
	 */
	public static function available( int $bed_group_id ): int {
		if ( HSC_BT_Rooms::is_flex( $bed_group_id ) ) {
			return HSC_BT_Rooms::summary( $bed_group_id )['open_rooms'];
		}
		return max( 0, self::empty_count( $bed_group_id ) - self::held_count( $bed_group_id ) );
	}

	/**
	 * Places open for this household: for flexible rooms, empty family rooms for a household that
	 * needs a whole room, or shared spots for a single adult. Otherwise the same as available().
	 */
	public static function available_for( int $bed_group_id, object $r, ?bool $manager = null ): int {
		if ( HSC_BT_Rooms::is_flex( $bed_group_id ) ) {
			$manager = $manager ?? self::can_edit_program( self::bed_group_program( $bed_group_id ) );
			return HSC_BT_Rooms::available_for( $r, $bed_group_id, $manager );
		}
		return self::available( $bed_group_id );
	}

	/** "3 beds open", "2 rooms open", or for flexible rooms "Families: 1 room · Single adults: 3 spots". */
	public static function open_text( int $bed_group_id ): string {
		$unit = HSC_BT_Rooms::unit( $bed_group_id );
		if ( 'flex' === $unit ) {
			/* translators: 1: who it fits, 2: what is open */
			return implode( ' · ', array_map( static fn( $l ) => sprintf( __( '%1$s: %2$s', 'hsc-bed-tracker' ), $l[0], $l[1] ), HSC_BT_Rooms::fits_lines( $bed_group_id ) ) );
		}
		$n = self::available( $bed_group_id );
		return 'room' === $unit
			/* translators: %d: rooms */
			? sprintf( _n( '%d room open', '%d rooms open', $n, 'hsc-bed-tracker' ), $n )
			/* translators: %d: beds */
			: sprintf( _n( '%d bed open', '%d beds open', $n, 'hsc-bed-tracker' ), $n );
	}

	/** Set a bed group's empty count. Returns true when it changed. */
	public static function set_empty_count( int $bed_group_id, int $count ): bool {
		$count = max( 0, min( 999, $count ) );
		$old   = self::empty_count( $bed_group_id );
		if ( $old === $count && metadata_exists( 'post', $bed_group_id, '_hsc_open_count' ) ) {
			return false;
		}
		update_post_meta( $bed_group_id, '_hsc_open_count', $count );
		HSC_BT_Events::record( 'count_changed', array( 'bed_group_id' => $bed_group_id, 'old_value' => $old, 'new_value' => $count ) );
		HSC_BT_Log::add( 'bed_group', $bed_group_id, self::bed_group_program( $bed_group_id ), 'count_changed', $old . ' → ' . $count );
		return true;
	}

	/** Stamp "confirmed now by me" on a program. */
	public static function verify( int $program_id, string $how = 'confirmed', array $data = array() ): void {
		$prev = (int) get_post_meta( $program_id, '_hsc_verified_at', true );
		update_post_meta( $program_id, '_hsc_verified_at', time() );
		update_post_meta( $program_id, '_hsc_verified_by', get_current_user_id() );
		if ( 'confirmed' === $how ) {
			$data['hours_since_last'] = $prev ? round( ( time() - $prev ) / HOUR_IN_SECONDS, 1 ) : null;
			$data['freshness_before'] = $prev ? HSC_BT_Freshness::level( $prev, time(), (string) self::meta( $program_id, 'update_schedule' ) ?: 'weekdays', wp_timezone() )['level'] : 'never';
			HSC_BT_Events::record( 'count_confirmed', array( 'program_id' => $program_id, 'data' => $data ) );
			HSC_BT_Log::add( 'program', $program_id, $program_id, 'counts_confirmed' );
		}
	}

	/**
	 * Freshness for display.
	 *
	 * @return array{level:string,text:string,label:string,verified_at:int}
	 */
	public static function freshness( int $program_id ): array {
		$ts       = (int) get_post_meta( $program_id, '_hsc_verified_at', true );
		$schedule = (string) self::meta( $program_id, 'update_schedule' );
		$f        = HSC_BT_Freshness::level( $ts ?: null, time(), $schedule ?: 'weekdays', wp_timezone() );

		if ( ! $ts ) {
			return array(
				'level'       => HSC_BT_Freshness::NEVER,
				'text'        => __( 'Never confirmed', 'hsc-bed-tracker' ),
				'label'       => __( 'Not confirmed yet', 'hsc-bed-tracker' ),
				'verified_at' => 0,
			);
		}

		$by   = get_userdata( (int) get_post_meta( $program_id, '_hsc_verified_by', true ) );
		$ago  = human_time_diff( $ts, time() );
		$text = $by
			/* translators: 1: time ago, 2: person's name */
			? sprintf( __( 'Confirmed %1$s ago by %2$s', 'hsc-bed-tracker' ), $ago, $by->display_name )
			/* translators: %s: time ago */
			: sprintf( __( 'Confirmed %s ago', 'hsc-bed-tracker' ), $ago );

		$labels = array(
			HSC_BT_Freshness::FRESH => __( 'Up to date', 'hsc-bed-tracker' ),
			HSC_BT_Freshness::AMBER => __( 'Update late', 'hsc-bed-tracker' ),
			// "Call to confirm" only for someone who places and can see a phone number to call:
			// never Viewers (Cory, Dec 8).
			HSC_BT_Freshness::RED   => '' !== self::phone( $program_id ) && ! HSC_BT_Access::is_viewer() ? __( 'Out of date: call to confirm', 'hsc-bed-tracker' ) : __( 'Out of date', 'hsc-bed-tracker' ),
		);

		return array(
			'level'       => $f['level'],
			'text'        => $text,
			'label'       => $labels[ $f['level'] ] ?? '',
			'verified_at' => $ts,
		);
	}

	/** Should the current user see this program's street address? */
	/** A flexible-rooms bed type with an ADA room counts as having the ADA feature (for the board filter). */
	private static function flex_has_feature( int $bed_group_id, int $term_id ): bool {
		$ada = HSC_BT_Referrals::need_features()['accessible'] ?? '';
		$t   = get_term( $term_id, 'hsc_bed_feature' );
		return $ada && $t && ! is_wp_error( $t ) && $t->name === $ada && HSC_BT_Rooms::has_ada_room( $bed_group_id );
	}

	/**
	 * The program has an ADA bed type or an ADA room (in a bed type that is in use). A shelter
	 * with ADA space is an accessible building, whatever its "Accessible building" setting says.
	 */
	public static function has_ada_space( int $program_id ): bool {
		$ada = HSC_BT_Referrals::need_features()['accessible'] ?? '';
		foreach ( self::bed_groups( $program_id ) as $g ) {
			if ( HSC_BT_Rooms::has_ada_room( $g->ID ) || ( $ada && has_term( $ada, 'hsc_bed_feature', $g ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Accessible building: set by the shelter on Beds and rooms, or automatic when it has ADA space. */
	public static function is_accessible( int $program_id ): bool {
		return (bool) self::meta( $program_id, 'accessible' ) || self::has_ada_space( $program_id );
	}

	/** Counts are late, out of date or never confirmed. */
	public static function needs_update( int $program_id ): bool {
		return in_array( self::freshness( $program_id )['level'], array( HSC_BT_Freshness::AMBER, HSC_BT_Freshness::RED, HSC_BT_Freshness::NEVER ), true );
	}

	/** "every weekday" or "once a week": how often this program is asked to confirm its counts. */
	public static function schedule_text( int $program_id ): string {
		return 'weekly' === (string) self::meta( $program_id, 'update_schedule' )
			? __( 'once a week', 'hsc-bed-tracker' )
			: __( 'every weekday', 'hsc-bed-tracker' );
	}

	/**
	 * The shelter phone, or '' when this person may not see it. Navigators, outreach, shelter
	 * staff and HSC leads always see it. The public and Viewers see it only for drop-in shelters
	 * and shelters people can call directly ("How people get in": own line). For the others it is
	 * the line navigators call to place someone (Cory, Dec 8): the public is sent to HSC instead.
	 */
	public static function phone( int $program_id ): string {
		$phone = (string) self::meta( $program_id, 'phone' );
		if ( '' === $phone || current_user_can( 'hsc_see_private' ) ) {
			return $phone;
		}
		return self::is_dropin( $program_id ) || self::own_line( $program_id ) ? $phone : '';
	}

	/** Can people call this shelter directly, rather than go through HSC? */
	public static function own_line( int $program_id ): bool {
		return 'own' === (string) self::meta( $program_id, 'access' );
	}

	/** Staff contacts (label, phone, email lines) for navigators and outreach; [] for anyone else. */
	public static function staff_contacts( int $program_id ): array {
		if ( ! current_user_can( 'hsc_see_private' ) ) {
			return array();
		}
		$lines = preg_split( '/\R/', (string) self::meta( $program_id, 'staff_contacts' ) );
		return array_values( array_filter( array_map( 'trim', $lines ) ) );
	}

	public static function can_see_address( int $program_id ): bool {
		if ( ! self::meta( $program_id, 'hide_address' ) ) {
			return true;
		}
		return current_user_can( 'hsc_manage_all' ) || self::can_edit_program( $program_id );
	}

	/** Term names for a post, comma separated. */
	public static function term_list( int $post_id, string $tax ): string {
		$names = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'names' ) );
		return is_wp_error( $names ) ? '' : implode( ', ', $names );
	}

	/**
	 * Bed board query.
	 *
	 * @param array $f Filters: q, population, unit_type, feature, area, open_only, pets, sober, accessible, same_day.
	 * @return array<int,array{program:WP_Post,groups:WP_Post[],open:int}>
	 */
	public static function board( array $f ): array {
		$programs = self::all_programs( 'beds' );
		$rows     = array();
		$q        = isset( $f['q'] ) ? mb_strtolower( trim( (string) $f['q'] ) ) : '';

		foreach ( $programs as $program ) {
			if ( ! empty( $f['area'] ) && ! has_term( (int) $f['area'], 'hsc_area', $program ) ) {
				continue;
			}
			foreach ( array( 'pets', 'sober', 'same_day' ) as $flag ) {
				if ( ! empty( $f[ $flag ] ) && ! self::meta( $program->ID, $flag ) ) {
					continue 2;
				}
			}
			if ( ! empty( $f['accessible'] ) && ! self::is_accessible( $program->ID ) ) {
				continue;
			}

			$program_text = mb_strtolower(
				$program->post_title . ' ' . self::term_list( $program->ID, 'hsc_agency' ) . ' ' . self::term_list( $program->ID, 'hsc_area' )
				. ' ' . wp_strip_all_tags( $program->post_content ) . ' ' . self::meta( $program->ID, 'requirements' )
			);

			$groups = array();
			$open   = 0;
			foreach ( self::bed_groups( $program->ID ) as $g ) {
				if ( ! empty( $f['population'] ) && ! has_term( (int) $f['population'], 'hsc_population', $g ) ) {
					continue;
				}
				if ( ! empty( $f['unit_type'] ) && ! has_term( (int) $f['unit_type'], 'hsc_unit_type', $g ) ) {
					continue;
				}
				if ( ! empty( $f['feature'] ) && ! has_term( (int) $f['feature'], 'hsc_bed_feature', $g ) && ! self::flex_has_feature( $g->ID, (int) $f['feature'] ) ) {
					continue;
				}
				$avail = self::available( $g->ID );
				if ( ! empty( $f['open_only'] ) && $avail < 1 ) {
					continue;
				}
				if ( '' !== $q ) {
					$text = $program_text . ' ' . mb_strtolower(
						$g->post_title . ' ' . self::term_list( $g->ID, 'hsc_population' ) . ' '
						. self::term_list( $g->ID, 'hsc_unit_type' ) . ' ' . self::term_list( $g->ID, 'hsc_bed_feature' )
					);
					if ( false === mb_strpos( $text, $q ) ) {
						continue;
					}
				}
				$groups[] = $g;
				$open    += $avail;
			}

			if ( ! $groups ) {
				continue;
			}
			$rows[] = array(
				'program' => $program,
				'groups'  => $groups,
				'open'    => $open,
			);
		}

		// Programs with open beds first, then by name.
		usort(
			$rows,
			static function ( $a, $b ) {
				if ( ( $a['open'] > 0 ) !== ( $b['open'] > 0 ) ) {
					return $a['open'] > 0 ? -1 : 1;
				}
				return strcasecmp( $a['program']->post_title, $b['program']->post_title );
			}
		);
		return $rows;
	}
}
