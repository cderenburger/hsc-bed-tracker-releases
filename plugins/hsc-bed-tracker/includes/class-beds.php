<?php
/**
 * "Beds and rooms": shelter staff add, change and retire their own bed types and rooms,
 * without the admin area. Changes go live at once and each one is logged (activity log and
 * a bed_type_changed reporting event).
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Beds {

	private const ACTIONS = array(
		'hsc_save_bed_type'    => 'save_action',
		'hsc_retire_bed_type'  => 'retire_action',
		'hsc_restore_bed_type' => 'restore_action',
		'hsc_save_settings'    => 'settings_action',
	);

	/** Taxonomies a bed type is tagged with, and their labels on the form. */
	public static function taxonomies(): array {
		return array(
			'hsc_population'  => __( 'Household type (who it is for)', 'hsc-bed-tracker' ),
			'hsc_unit_type'   => __( 'Unit type', 'hsc-bed-tracker' ),
			'hsc_bed_feature' => __( 'Bed features', 'hsc-bed-tracker' ),
		);
	}

	public static function init(): void {
		add_shortcode( 'hsc_beds_rooms', array( __CLASS__, 'screen' ) );
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $method ) );
			add_action( 'admin_post_nopriv_' . $action, array( 'HSC_BT_Actions', 'logged_out' ) );
		}
	}

	/* ---------- Rules ---------- */

	/** Open referrals that hold this bed type or list it as a bed type they can use. */
	public static function open_entries_using( int $bed_group_id ): array {
		$program_id = HSC_BT_Data::bed_group_program( $bed_group_id );
		$out        = array();
		foreach ( HSC_BT_Referrals::for_program( $program_id ) as $r ) {
			if ( ! HSC_BT_Referrals::is_open( $r ) ) {
				continue;
			}
			if ( (int) $r->bed_group_id === $bed_group_id || in_array( $bed_group_id, HSC_BT_Referrals::accepted( $r ), true ) ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/** Retired (hidden) bed types of a program. */
	public static function retired( int $program_id ): array {
		return get_posts(
			array(
				'post_type'      => 'hsc_bed_group',
				'post_status'    => 'draft',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'meta_key'       => '_hsc_program_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $program_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	/** Term ids from a form that really exist in the taxonomy (staff can't make new terms). */
	private static function clean_terms( string $tax, $ids ): array {
		$ids = array_filter( array_map( 'absint', (array) $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$real = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'include' => $ids, 'fields' => 'ids' ) );
		return is_wp_error( $real ) ? array() : array_map( 'intval', $real );
	}

	/**
	 * Add (bed_group_id 0) or change a bed type.
	 *
	 * @param array $in program_id, bed_group_id, name, unit, room_size, terms[tax][], rooms[].
	 * @return int|WP_Error Bed type id.
	 */
	public static function save( array $in ) {
		$gid = absint( $in['bed_group_id'] ?? 0 );
		if ( $gid ) {
			if ( 'hsc_bed_group' !== get_post_type( $gid ) ) {
				return new WP_Error( 'hsc_bed', __( 'That bed type no longer exists.', 'hsc-bed-tracker' ) );
			}
			$program_id = HSC_BT_Data::bed_group_program( $gid );
		} else {
			$program_id = absint( $in['program_id'] ?? 0 );
		}
		if ( ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			return new WP_Error( 'hsc_denied', __( 'You can only change your own agency\'s bed types.', 'hsc-bed-tracker' ) );
		}

		$name = mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 80 );
		if ( '' === $name ) {
			return new WP_Error( 'hsc_name', __( 'Give the bed type a name navigators will understand, for example "Lower bunk" or "Family room".', 'hsc-bed-tracker' ) );
		}
		$unit = (string) ( $in['unit'] ?? 'bed' );
		if ( ! isset( HSC_BT_Rooms::units()[ $unit ] ) ) {
			$unit = 'bed';
		}
		$size = min( 99, absint( $in['room_size'] ?? 0 ) );

		$old_unit = $gid ? HSC_BT_Rooms::unit( $gid ) : '';
		if ( $gid && $old_unit !== $unit ) {
			HSC_BT_Data::flush_cache();
			$held = HSC_BT_Data::held_count( $gid );
			if ( $held ) {
				return new WP_Error(
					'hsc_held',
					sprintf(
						/* translators: %d: households */
						_n( 'How this bed type is counted can\'t change while %d household holds space in it. Move or end the hold first.', 'How this bed type is counted can\'t change while %d households hold space in it. Move or end the holds first.', $held, 'hsc-bed-tracker' ),
						$held
					)
				);
			}
		}

		$changes = array();
		if ( ! $gid ) {
			$gid = wp_insert_post(
				array(
					'post_type'   => 'hsc_bed_group',
					'post_status' => 'publish',
					'post_title'  => $name,
				),
				true
			);
			if ( is_wp_error( $gid ) ) {
				return new WP_Error( 'hsc_db', __( 'Could not save. Please try again.', 'hsc-bed-tracker' ) );
			}
			update_post_meta( $gid, '_hsc_program_id', $program_id );
			update_post_meta( $gid, '_hsc_open_count', 0 ); // Nothing shows as open until the shelter sets counts.
			$changes[] = 'created';
		} elseif ( get_post_field( 'post_title', $gid, 'raw' ) !== $name ) {
			wp_update_post( array( 'ID' => $gid, 'post_title' => $name ) );
			$changes[] = 'name';
		}

		if ( $old_unit !== $unit ) {
			update_post_meta( $gid, '_hsc_count_unit', $unit );
			if ( $old_unit ) {
				$changes[] = 'count_unit';
			}
		}
		if ( (int) get_post_meta( $gid, '_hsc_room_size', true ) !== $size ) {
			update_post_meta( $gid, '_hsc_room_size', $size ?: '' );
			$changes[] = 'room_size';
		}

		foreach ( array_keys( self::taxonomies() ) as $tax ) {
			$want = self::clean_terms( $tax, $in['terms'][ $tax ] ?? array() );
			$have = wp_get_object_terms( $gid, $tax, array( 'fields' => 'ids' ) );
			$have = is_wp_error( $have ) ? array() : array_map( 'intval', $have );
			sort( $want );
			sort( $have );
			if ( $want !== $have ) {
				wp_set_object_terms( $gid, $want, $tax );
				$changes[] = $tax;
			}
		}

		$rooms = array( 'added' => array(), 'removed' => array(), 'changed' => array(), 'kept' => array() );
		if ( 'flex' === $unit && isset( $in['rooms'] ) && is_array( $in['rooms'] ) ) {
			$rooms = HSC_BT_Rooms::save_admin_rows( $gid, $in['rooms'] );
			if ( $rooms['added'] || $rooms['removed'] || $rooms['changed'] ) {
				$changes[] = 'rooms';
			}
		}

		HSC_BT_Data::flush_cache();
		if ( $changes ) {
			self::record( $gid, in_array( 'created', $changes, true ) ? 'created' : 'updated', $changes, $rooms );
		}
		return $gid;
	}

	/** Hide a bed type from the board, Update today and new referrals. Kept for reports; can be brought back. */
	public static function retire( int $gid ) {
		$program_id = HSC_BT_Data::bed_group_program( $gid );
		if ( 'hsc_bed_group' !== get_post_type( $gid ) || ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			return new WP_Error( 'hsc_denied', __( 'You can only change your own agency\'s bed types.', 'hsc-bed-tracker' ) );
		}
		$using = self::open_entries_using( $gid );
		if ( $using ) {
			return new WP_Error(
				'hsc_in_use',
				sprintf(
					/* translators: 1: bed type, 2: HMIS client IDs */
					__( '%1$s can\'t be retired yet. These households hold it or are on its list: %2$s. Move their holds, change their bed types, or take them off the list first.', 'hsc-bed-tracker' ),
					get_the_title( $gid ),
					implode( ', ', array_map( array( 'HSC_BT_Referrals', 'who' ), $using ) )
				)
			);
		}
		wp_update_post( array( 'ID' => $gid, 'post_status' => 'draft' ) );
		HSC_BT_Data::flush_cache();
		self::record( $gid, 'retired', array( 'status' ) );
		return true;
	}

	public static function restore( int $gid ) {
		$program_id = HSC_BT_Data::bed_group_program( $gid );
		if ( 'hsc_bed_group' !== get_post_type( $gid ) || ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			return new WP_Error( 'hsc_denied', __( 'You can only change your own agency\'s bed types.', 'hsc-bed-tracker' ) );
		}
		wp_update_post( array( 'ID' => $gid, 'post_status' => 'publish' ) );
		HSC_BT_Data::flush_cache();
		self::record( $gid, 'restored', array( 'status' ) );
		return true;
	}

	/** Activity log line plus a reporting event (no personal data). */
	private static function record( int $gid, string $what, array $changes, array $rooms = array() ): void {
		$program_id = HSC_BT_Data::bed_group_program( $gid );
		$detail     = get_the_title( $gid ) . ': ' . implode( ', ', $changes );
		foreach ( array( 'added', 'removed', 'changed' ) as $k ) {
			if ( ! empty( $rooms[ $k ] ) ) {
				$detail .= '; rooms ' . $k . ': ' . implode( ', ', $rooms[ $k ] );
			}
		}
		HSC_BT_Log::add( 'bed_group', $gid, $program_id, 'bed_type_' . $what, mb_substr( $detail, 0, 250 ) );
		HSC_BT_Events::record(
			'bed_type_changed',
			array(
				'bed_group_id' => $gid,
				'data'         => array(
					'action'        => $what,
					'changed'       => array_values( array_diff( $changes, array( 'created' ) ) ),
					'unit'          => HSC_BT_Rooms::unit( $gid ),
					'rooms_added'   => count( $rooms['added'] ?? array() ),
					'rooms_removed' => count( $rooms['removed'] ?? array() ),
					'rooms_changed' => count( $rooms['changed'] ?? array() ),
				),
			)
		);
	}

	/* ---------- Form handlers ---------- */

	public static function save_action(): void {
		HSC_BT_Actions::check( 'hsc_save_bed_type' );
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification
		$result = self::save(
			array(
				'program_id'   => $post['program_id'] ?? 0,
				'bed_group_id' => $post['bed_group_id'] ?? 0,
				'name'         => $post['name'] ?? '',
				'unit'         => $post['unit'] ?? 'bed',
				'room_size'    => $post['room_size'] ?? 0,
				'terms'        => isset( $post['terms'] ) && is_array( $post['terms'] ) ? $post['terms'] : array(),
				'rooms'        => isset( $post['rooms'] ) && is_array( $post['rooms'] ) ? $post['rooms'] : null,
			)
		);
		if ( is_wp_error( $result ) ) {
			HSC_BT_Actions::done( 'error', $result->get_error_message() );
		}
		$new  = empty( $post['bed_group_id'] );
		$text = $new
			/* translators: %s: bed type */
			? sprintf( __( 'Added %s. It shows on the bed board now. Set its count on Update today.', 'hsc-bed-tracker' ), get_the_title( $result ) )
			/* translators: %s: bed type */
			: sprintf( __( 'Saved %s. The bed board shows the change now.', 'hsc-bed-tracker' ), get_the_title( $result ) );
		$kept = array();
		if ( HSC_BT_Rooms::is_flex( $result ) ) {
			// Tell the user when a held room couldn't be removed.
			$names = wp_list_pluck( HSC_BT_Rooms::rooms( $result ), 'name' );
			foreach ( (array) ( $post['rooms'] ?? array() ) as $row ) {
				$row = (array) $row;
				if ( ! empty( $row['remove'] ) && in_array( sanitize_text_field( (string) ( $row['name'] ?? '' ) ), $names, true ) ) {
					$kept[] = sanitize_text_field( (string) $row['name'] );
				}
			}
			if ( $new || ! empty( array_filter( (array) ( $post['rooms'] ?? array() ), static fn( $r ) => empty( $r['key'] ) && '' !== trim( (string) ( $r['name'] ?? '' ) ) ) ) ) {
				$text .= ' ' . __( 'New rooms start as Full; set them on Update today.', 'hsc-bed-tracker' );
			}
		}
		if ( $kept ) {
			/* translators: %s: room names */
			$text .= ' ' . sprintf( __( 'Not removed, because a household holds it: %s.', 'hsc-bed-tracker' ), implode( ', ', $kept ) );
		}
		HSC_BT_Actions::done( $kept ? 'error' : 'success', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), 'bed-' . (int) $result );
	}

	public static function retire_action(): void {
		HSC_BT_Actions::check( 'hsc_retire_bed_type' );
		$gid    = absint( $_POST['bed_group_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$result = self::retire( $gid );
		if ( is_wp_error( $result ) ) {
			HSC_BT_Actions::done( 'error', html_entity_decode( $result->get_error_message(), ENT_QUOTES, 'UTF-8' ), 'bed-' . $gid );
		}
		/* translators: %s: bed type */
		HSC_BT_Actions::done( 'success', html_entity_decode( sprintf( __( 'Retired %s. It no longer shows on the bed board. You can bring it back below.', 'hsc-bed-tracker' ), get_the_title( $gid ) ), ENT_QUOTES, 'UTF-8' ), 'beds-' . HSC_BT_Data::bed_group_program( $gid ) );
	}

	public static function restore_action(): void {
		HSC_BT_Actions::check( 'hsc_restore_bed_type' );
		$gid    = absint( $_POST['bed_group_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$result = self::restore( $gid );
		if ( is_wp_error( $result ) ) {
			HSC_BT_Actions::done( 'error', $result->get_error_message() );
		}
		/* translators: %s: bed type */
		HSC_BT_Actions::done( 'success', html_entity_decode( sprintf( __( 'Brought back %s. Check its count on Update today.', 'hsc-bed-tracker' ), get_the_title( $gid ) ), ENT_QUOTES, 'UTF-8' ), 'bed-' . $gid );
	}

	/**
	 * The program-wide settings navigators filter the bed board by: area, Pets OK, Sober living,
	 * Accessible building and Takes same-day outreach placements (with its hours). Bed type settings (household type, unit type, bed features) are
	 * on each bed type.
	 */
	public static function settings_action(): void {
		HSC_BT_Actions::check( 'hsc_save_settings' );
		$pid = absint( $_POST['program_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! HSC_BT_Data::can_edit_program( $pid ) || HSC_BT_Data::is_dropin( $pid ) ) {
			HSC_BT_Actions::done( 'error', __( 'You can only update your own agency\'s programs.', 'hsc-bed-tracker' ) );
		}
		$fields = HSC_BT_Fields::program();
		$keys   = array( 'pets', 'sober' );
		// With an ADA bed or ADA room the building is accessible automatically, and there is no box.
		if ( ! HSC_BT_Data::has_ada_space( $pid ) ) {
			$keys[] = 'accessible';
		}
		$values = array();
		foreach ( $keys as $key ) {
			$values[ $key ] = empty( $_POST[ $key ] ) ? 0 : 1; // phpcs:ignore WordPress.Security.NonceVerification
		}
		// Same-day outreach placements, and when the shelter can take them (free text, kept short).
		$values['same_day']       = empty( $_POST['same_day'] ) ? 0 : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$values['same_day_hours'] = mb_substr( sanitize_text_field( wp_unslash( (string) ( $_POST['same_day_hours'] ?? '' ) ) ), 0, 100 ); // phpcs:ignore WordPress.Security.NonceVerification
		// How people get in, and staff contacts for navigators and outreach.
		$values['access']         = 'own' === ( $_POST['access'] ?? '' ) ? 'own' : 'hsc'; // phpcs:ignore WordPress.Security.NonceVerification
		$values['staff_contacts'] = mb_substr( wp_unslash( (string) ( $_POST['staff_contacts'] ?? '' ) ), 0, 1000 ); // phpcs:ignore WordPress.Security.NonceVerification
		$changed = array_keys( HSC_BT_Fields::save( $pid, array_intersect_key( $fields, $values ), $values ) );

		// Area: only terms that exist (an admin adds new ones in wp-admin).
		$areas = self::posted_area_ids();
		$have  = wp_get_object_terms( $pid, 'hsc_area', array( 'fields' => 'ids' ) );
		$have  = is_wp_error( $have ) ? array() : array_map( 'intval', $have );
		sort( $have );
		if ( null !== $areas && $areas !== $have ) {
			wp_set_object_terms( $pid, $areas, 'hsc_area' );
			$changed[] = 'area';
		}
		if ( $changed ) {
			HSC_BT_Log::add( 'program', $pid, $pid, 'details_updated', implode( ', ', $changed ) );
		}

		$name = html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' );
		$on   = array();
		foreach ( self::setting_labels() as $key => $label ) {
			if ( 'accessible' === $key ? HSC_BT_Data::is_accessible( $pid ) : HSC_BT_Data::meta( $pid, $key ) ) {
				$on[] = $label;
			}
		}
		HSC_BT_Actions::done(
			'success',
			$on
				/* translators: 1: program name, 2: list such as "Pets OK, Accessible building" */
				? sprintf( __( 'Saved %1$s: %2$s.', 'hsc-bed-tracker' ), $name, implode( ', ', $on ) )
				/* translators: %s: program name */
				: sprintf( __( 'Saved %s: not Pets OK, not Sober living, not an accessible building, no same-day outreach placements.', 'hsc-bed-tracker' ), $name ),
			'settings-' . $pid
		);
	}

	/** Labels shared with the bed board's "Only show" filters, so both say the same thing. */
	public static function setting_labels(): array {
		return array(
			'pets'       => __( 'Pets OK', 'hsc-bed-tracker' ),
			'sober'      => __( 'Sober living', 'hsc-bed-tracker' ),
			'accessible' => __( 'Accessible building', 'hsc-bed-tracker' ),
			'same_day'   => __( 'Takes same-day outreach placements', 'hsc-bed-tracker' ),
		);
	}

	/** Posted area term ids (sorted), or null when the form had no area boxes. */
	private static function posted_area_ids(): ?array {
		if ( empty( $_POST['has_area'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return null;
		}
		$raw   = isset( $_POST['area'] ) && is_array( $_POST['area'] ) ? array_map( 'absint', wp_unslash( $_POST['area'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$valid = get_terms( array( 'taxonomy' => 'hsc_area', 'hide_empty' => false, 'fields' => 'ids' ) );
		$valid = is_wp_error( $valid ) ? array() : array_map( 'intval', $valid );
		$ids   = array_values( array_unique( array_intersect( $raw, $valid ) ) );
		sort( $ids );
		return $ids;
	}

	/* ---------- Screen ---------- */

	public static function screen(): string {
		if ( ! current_user_can( 'hsc_update_counts' ) && ! current_user_can( 'hsc_manage_all' ) ) {
			return HSC_BT_Screens::denied( __( 'Only shelter staff can change bed types and rooms. Ask an HSC administrator to set your role and agency.', 'hsc-bed-tracker' ) );
		}
		$out      = HSC_BT_Screens::staff_nav( 'beds' );
		$programs = array_values( array_filter( HSC_BT_Data::my_programs(), static fn( $p ) => ! HSC_BT_Data::is_dropin( $p->ID ) ) );
		if ( ! $programs ) {
			return '<div class="hsc-app">' . $out . HSC_BT_Screens::denied( __( 'Your account is not linked to an agency with bed programs yet. Ask an HSC administrator.', 'hsc-bed-tracker' ) ) . '</div>';
		}
		$out .= '<p class="hsc-lead">' . esc_html__( 'Add, rename or change your bed types and rooms. Changes show on the bed board right away, and each change is recorded. To change counts, use Update today.', 'hsc-bed-tracker' ) . '</p>';
		$out .= HSC_BT_Screens::jump_list( $programs, 'beds-' );
		foreach ( $programs as $p ) {
			$out .= self::program_card( $p );
		}
		return '<div class="hsc-app">' . $out . '</div>';
	}

	private static function program_card( WP_Post $p ): string {
		$pid   = (int) $p->ID;
		$title = 'beds-' . $pid . '-title';
		$out   = '<section class="hsc-card hsc-card--shelter" id="beds-' . $pid . '" aria-labelledby="' . esc_attr( $title ) . '">';
		$out  .= '<h2 id="' . esc_attr( $title ) . '" class="hsc-shelter-head">' . HSC_BT_Screens::shelter_kicker( $pid ) . esc_html( get_the_title( $p ) ) . '</h2>';
		$out  .= '<p class="hsc-help">' . esc_html(
			sprintf(
				/* translators: %s: shelter name */
				__( 'Bed types at %s. Open one to rename it or change how it is counted.', 'hsc-bed-tracker' ),
				html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' )
			)
		) . '</p>';

		$out .= self::settings_block( $pid );

		$groups = HSC_BT_Data::bed_groups( $pid );
		if ( ! $groups ) {
			$out .= '<p>' . esc_html__( 'No bed types yet. Add one below.', 'hsc-bed-tracker' ) . '</p>';
		}
		foreach ( $groups as $g ) {
			$out .= self::bed_type_block( $p, $g );
		}

		// Add a bed type.
		$out .= '<details class="hsc-details hsc-beds-add" id="beds-' . $pid . '-add"><summary>' . esc_html__( 'Add a bed type', 'hsc-bed-tracker' ) . '</summary>';
		$out .= self::bed_type_form( $p, null );
		$out .= '</details>';

		// Retired bed types.
		$retired = self::retired( $pid );
		if ( $retired ) {
			$out .= '<h3>' . esc_html__( 'Retired bed types', 'hsc-bed-tracker' ) . '</h3><ul class="hsc-list hsc-retired">';
			foreach ( $retired as $g ) {
				$out .= '<li id="bed-' . (int) $g->ID . '"><span>' . esc_html( get_the_title( $g ) ) . '</span> ';
				$out .= '<form method="post" action="' . HSC_BT_Screens::action_url() . '" class="hsc-form hsc-form--inline">';
				ob_start();
				HSC_BT_Actions::form_fields( 'hsc_restore_bed_type' );
				$out .= (string) ob_get_clean();
				$out .= '<input type="hidden" name="bed_group_id" value="' . (int) $g->ID . '">';
				$out .= '<button type="submit" class="hsc-btn hsc-btn--secondary">' . esc_html__( 'Bring back', 'hsc-bed-tracker' ) . '<span class="screen-reader-text">: ' . esc_html( get_the_title( $g ) ) . '</span></button></form></li>';
			}
			$out .= '</ul>';
		}
		return $out . '</section>';
	}

	/**
	 * Program-wide settings, one per bed board filter: Area, Pets OK, Sober living, Accessible
	 * building. Accessible building is automatic (and not a choice) with an ADA bed or ADA room.
	 */
	private static function settings_block( int $pid ): string {
		$id     = 'settings-' . $pid;
		$labels = self::setting_labels();
		$out    = '<form method="post" action="' . HSC_BT_Screens::action_url() . '" class="hsc-form hsc-settings" id="' . esc_attr( $id ) . '">';
		ob_start();
		HSC_BT_Actions::form_fields( 'hsc_save_settings' );
		$out .= (string) ob_get_clean();
		$out .= '<input type="hidden" name="program_id" value="' . (int) $pid . '">';
		$out .= '<fieldset class="hsc-settings__set"><legend>' . esc_html__( 'Whole program: navigators can filter the bed board by these', 'hsc-bed-tracker' ) . '</legend>';

		$areas = get_terms( array( 'taxonomy' => 'hsc_area', 'hide_empty' => false ) );
		if ( ! is_wp_error( $areas ) && $areas ) {
			$have = wp_get_object_terms( $pid, 'hsc_area', array( 'fields' => 'ids' ) );
			$have = is_wp_error( $have ) ? array() : array_map( 'intval', $have );
			$out .= '<input type="hidden" name="has_area" value="1">';
			$out .= '<fieldset class="hsc-checks hsc-checks--inline"><legend>' . esc_html__( 'Area', 'hsc-bed-tracker' ) . '</legend>';
			foreach ( $areas as $t ) {
				$out .= sprintf( '<label><input type="checkbox" name="area[]" value="%d"%s> %s</label>', (int) $t->term_id, checked( in_array( (int) $t->term_id, $have, true ), true, false ), esc_html( $t->name ) );
			}
			$out .= '</fieldset>';
		}

		$help = array(
			'pets'  => __( 'You take household pets, not only service animals. A pet never rules out a shelter: at shelters without "Pets OK", navigators get a reminder to plan for the pet. Every shelter must accept service animals.', 'hsc-bed-tracker' ),
			'sober' => __( 'Residents must stay clean and sober.', 'hsc-bed-tracker' ),
		);
		foreach ( $help as $key => $text ) {
			$out .= '<div class="hsc-field hsc-field--checkbox"><label for="' . esc_attr( $id . '-' . $key ) . '">';
			$out .= '<input type="checkbox" id="' . esc_attr( $id . '-' . $key ) . '" name="' . esc_attr( $key ) . '" value="1" aria-describedby="' . esc_attr( $id . '-' . $key ) . '-help"' . checked( (bool) HSC_BT_Data::meta( $pid, $key ), true, false ) . '> ';
			$out .= esc_html( $labels[ $key ] ) . '</label>';
			$out .= '<p class="hsc-help" id="' . esc_attr( $id . '-' . $key ) . '-help">' . esc_html( $text ) . '</p></div>';
		}

		$what = __( 'Accessible building means someone who uses a wheelchair can get in and around, including a bathroom.', 'hsc-bed-tracker' );
		if ( HSC_BT_Data::has_ada_space( $pid ) ) {
			$out .= '<div class="hsc-access"><p><strong>' . esc_html__( 'Accessible building: Yes', 'hsc-bed-tracker' ) . '</strong> ';
			$out .= esc_html__( '(automatic, because you have an ADA bed or ADA room).', 'hsc-bed-tracker' ) . '</p>';
			$out .= '<p class="hsc-help">' . esc_html( $what ) . '</p></div>';
		} else {
			$out .= '<div class="hsc-field hsc-field--checkbox hsc-access"><label for="' . esc_attr( $id ) . '-accessible">';
			$out .= '<input type="checkbox" id="' . esc_attr( $id ) . '-accessible" name="accessible" value="1" aria-describedby="' . esc_attr( $id ) . '-accessible-help"' . checked( (bool) HSC_BT_Data::meta( $pid, 'accessible' ), true, false ) . '> ';
			$out .= esc_html( $labels['accessible'] ) . '</label>';
			$out .= '<p class="hsc-help" id="' . esc_attr( $id ) . '-accessible-help">' . esc_html( $what . ' ' . __( 'Any shelter with an ADA bed or ADA room counts as accessible automatically.', 'hsc-bed-tracker' ) ) . '</p></div>';
		}

		// Same-day outreach placements, with the hours the shelter can take them.
		$sd   = $id . '-same_day';
		$out .= '<div class="hsc-field hsc-field--checkbox"><label for="' . esc_attr( $sd ) . '">';
		$out .= '<input type="checkbox" id="' . esc_attr( $sd ) . '" name="same_day" value="1" aria-describedby="' . esc_attr( $sd ) . '-help"' . checked( (bool) HSC_BT_Data::meta( $pid, 'same_day' ), true, false ) . '> ';
		$out .= esc_html( $labels['same_day'] ) . '</label>';
		$out .= '<p class="hsc-help" id="' . esc_attr( $sd ) . '-help">' . esc_html__( 'Outreach staff can take an Open bed here at once for someone they will bring in today, and screen them at the door with your yes/no questions. Leave it unticked if you can\'t take someone the same day (for example, a background check takes days).', 'hsc-bed-tracker' ) . '</p></div>';
		$out .= '<div class="hsc-field"><label for="' . esc_attr( $sd ) . '-hours">' . esc_html__( 'Hours you can take same-day placements', 'hsc-bed-tracker' ) . '</label>';
		$out .= '<input type="text" id="' . esc_attr( $sd ) . '-hours" name="same_day_hours" maxlength="100" value="' . esc_attr( (string) HSC_BT_Data::meta( $pid, 'same_day_hours' ) ) . '" aria-describedby="' . esc_attr( $sd ) . '-hours-help">';
		$out .= '<p class="hsc-help" id="' . esc_attr( $sd ) . '-hours-help">' . esc_html__( 'For example "Every day until 8 PM". Outreach sees this before they drive anyone over.', 'hsc-bed-tracker' ) . '</p></div>';
		$out .= '</fieldset>';

		// How people get in, and staff contacts (Cory, Dec 8). Not bed board filters, so their own set.
		$fields = HSC_BT_Fields::program();
		$out   .= '<fieldset class="hsc-settings__set"><legend>' . esc_html__( 'How people get in, and staff contacts', 'hsc-bed-tracker' ) . '</legend>';
		$out   .= '<fieldset class="hsc-checks"><legend>' . esc_html( $fields['access']['label'] ) . '</legend>';
		foreach ( $fields['access']['options'] as $val => $label ) {
			$out .= sprintf(
				'<label><input type="radio" name="access" value="%1$s"%2$s aria-describedby="%3$s"> %4$s</label>',
				esc_attr( $val ),
				checked( (string) HSC_BT_Fields::value( $pid, 'access', $fields['access'] ), $val, false ),
				esc_attr( $id . '-access-help' ),
				esc_html( $label )
			);
		}
		$out .= '<p class="hsc-help" id="' . esc_attr( $id ) . '-access-help">' . esc_html( $fields['access']['help'] ) . '</p></fieldset>';
		$sc   = $id . '-staff_contacts';
		$out .= '<div class="hsc-field"><label for="' . esc_attr( $sc ) . '">' . esc_html( $fields['staff_contacts']['label'] ) . '</label>';
		$out .= '<textarea id="' . esc_attr( $sc ) . '" name="staff_contacts" rows="3" maxlength="1000" aria-describedby="' . esc_attr( $sc ) . '-help">' . esc_textarea( (string) HSC_BT_Data::meta( $pid, 'staff_contacts' ) ) . '</textarea>';
		$out .= '<p class="hsc-help" id="' . esc_attr( $sc ) . '-help">' . esc_html( $fields['staff_contacts']['help'] ) . '</p></div>';
		$out .= '</fieldset>';
		$out .= '<button type="submit" class="hsc-btn hsc-btn--secondary">' . esc_html__( 'Save program settings', 'hsc-bed-tracker' ) . '<span class="screen-reader-text">: ' . esc_html( get_the_title( $pid ) ) . '</span></button>';
		return $out . '</form>';
	}

	private static function bed_type_block( WP_Post $p, WP_Post $g ): string {
		$gid   = (int) $g->ID;
		$units = array(
			'bed'  => __( 'Counted by beds', 'hsc-bed-tracker' ),
			'room' => __( 'Counted by rooms', 'hsc-bed-tracker' ),
			'flex' => __( 'Flexible rooms', 'hsc-bed-tracker' ),
		);
		$unit = HSC_BT_Rooms::unit( $gid );
		$sum  = $units[ $unit ] ?? '';
		if ( 'flex' === $unit ) {
			$n    = count( HSC_BT_Rooms::rooms( $gid ) );
			/* translators: %d: rooms */
			$sum .= ', ' . sprintf( _n( '%d room', '%d rooms', $n, 'hsc-bed-tracker' ), $n );
		}
		$out  = '<details class="hsc-details hsc-beds-type" id="bed-' . $gid . '"><summary><strong>' . esc_html( get_the_title( $g ) ) . '</strong> <span class="hsc-muted">· ' . esc_html( $sum ) . '</span></summary>';
		$out .= self::bed_type_form( $p, $g );

		// Retire.
		$out .= '<form method="post" action="' . HSC_BT_Screens::action_url() . '" class="hsc-form hsc-beds-retire">';
		ob_start();
		HSC_BT_Actions::form_fields( 'hsc_retire_bed_type' );
		$out .= (string) ob_get_clean();
		$out .= '<input type="hidden" name="bed_group_id" value="' . $gid . '">';
		$out .= '<p class="hsc-help">' . esc_html__( 'Retire a bed type you no longer have. It leaves the bed board and Update today, but its history stays in reports, and you can bring it back. You can\'t retire it while a household holds it or is on its list.', 'hsc-bed-tracker' ) . '</p>';
		$out .= '<button type="submit" class="hsc-btn hsc-btn--secondary">' . esc_html__( 'Retire this bed type', 'hsc-bed-tracker' ) . '<span class="screen-reader-text">: ' . esc_html( get_the_title( $g ) ) . '</span></button></form>';
		return $out . '</details>';
	}

	/** The add/change form. $g is null when adding. */
	private static function bed_type_form( WP_Post $p, ?WP_Post $g ): string {
		$gid  = $g ? (int) $g->ID : 0;
		$id   = $gid ? 'bt-' . $gid : 'bt-new-' . (int) $p->ID;
		$unit = $gid ? HSC_BT_Rooms::unit( $gid ) : 'bed';
		$size = $gid ? (int) get_post_meta( $gid, '_hsc_room_size', true ) : 0;

		$out  = '<form method="post" action="' . HSC_BT_Screens::action_url() . '" class="hsc-form" data-hsc-unit-form>';
		ob_start();
		HSC_BT_Actions::form_fields( 'hsc_save_bed_type' );
		$out .= (string) ob_get_clean();
		$out .= '<input type="hidden" name="program_id" value="' . (int) $p->ID . '"><input type="hidden" name="bed_group_id" value="' . $gid . '">';

		$out .= sprintf(
			'<div class="hsc-field"><label for="%1$s-name">%2$s</label><input type="text" id="%1$s-name" name="name" value="%3$s" maxlength="80" required aria-describedby="%1$s-name-help"><p class="hsc-help" id="%1$s-name-help">%4$s</p></div>',
			esc_attr( $id ),
			esc_html__( 'Bed type name', 'hsc-bed-tracker' ),
			esc_attr( $g ? get_post_field( 'post_title', $g->ID, 'raw' ) : '' ),
			esc_html__( 'What navigators should read, for example "Lower bunk", "Upper bunk" or "Family room".', 'hsc-bed-tracker' )
		);

		$out .= '<fieldset class="hsc-choice"><legend>' . esc_html__( 'How is it counted?', 'hsc-bed-tracker' ) . '</legend>';
		foreach ( HSC_BT_Rooms::units() as $key => $label ) {
			$out .= sprintf( '<label class="hsc-choice__item"><input type="radio" name="unit" value="%s"%s> %s</label>', esc_attr( $key ), checked( $unit, $key, false ), esc_html( $label ) );
		}
		if ( $gid && HSC_BT_Data::held_count( $gid ) ) {
			$out .= '<p class="hsc-help">' . esc_html__( 'Households hold space here, so how it is counted can\'t change until their holds end.', 'hsc-bed-tracker' ) . '</p>';
		}
		$out .= '</fieldset>';

		$out .= sprintf(
			'<div class="hsc-field hsc-field--number" data-unit="room"><label for="%1$s-size">%2$s</label><input type="number" id="%1$s-size" name="room_size" value="%3$s" min="0" max="99" inputmode="numeric" aria-describedby="%1$s-size-help"><p class="hsc-help" id="%1$s-size-help">%4$s</p></div>',
			esc_attr( $id ),
			esc_html__( 'Rooms: people one room fits (optional)', 'hsc-bed-tracker' ),
			$size ? (int) $size : '',
			esc_html__( 'A bigger household gets a reminder, never a block.', 'hsc-bed-tracker' )
		);

		foreach ( self::taxonomies() as $tax => $label ) {
			$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			$have = $gid ? wp_get_object_terms( $gid, $tax, array( 'fields' => 'ids' ) ) : array();
			$have = is_wp_error( $have ) ? array() : array_map( 'intval', $have );
			$out .= '<fieldset class="hsc-checks hsc-checks--inline"><legend>' . esc_html( $label ) . '</legend>';
			foreach ( $terms as $t ) {
				$out .= sprintf( '<label><input type="checkbox" name="terms[%s][]" value="%d"%s> %s</label>', esc_attr( $tax ), (int) $t->term_id, checked( in_array( (int) $t->term_id, $have, true ), true, false ), esc_html( $t->name ) );
			}
			if ( 'hsc_bed_feature' === $tax ) {
				$out .= '<p class="hsc-help">' . esc_html__( 'Beds marked "ADA accessible" are kept for households that need them. For flexible rooms, mark the ADA room below instead.', 'hsc-bed-tracker' ) . '</p>';
			}
			$out .= '</fieldset>';
		}

		$out .= self::rooms_fields( $id, $gid );
		$out .= '<button type="submit" class="hsc-btn hsc-btn--primary">' . esc_html( $gid ? __( 'Save bed type', 'hsc-bed-tracker' ) : __( 'Add bed type', 'hsc-bed-tracker' ) ) . '</button>';
		return $out . '</form>';
	}

	/** Flexible rooms: one small group per room, plus a blank one to add a room. */
	private static function rooms_fields( string $id, int $gid ): string {
		$rooms = $gid ? array_values( HSC_BT_Rooms::rooms( $gid ) ) : array();
		$holds = $gid ? HSC_BT_Rooms::holds_in( $gid ) : array();
		$rooms[] = array( 'key' => '', 'name' => '', 'size' => '', 'ada' => 0, 'families' => 1, 'singles' => 1 );

		$out  = '<fieldset class="hsc-pool" data-unit="flex"><legend>' . esc_html__( 'Rooms (flexible rooms only)', 'hsc-bed-tracker' ) . '</legend>';
		$out .= '<p class="hsc-help">' . esc_html__( 'One group per room: its name, how many people it fits, whether it is the ADA room, and who it is usually for (you can switch that on Update today). Fill in the last group to add a room; save again to add another.', 'hsc-bed-tracker' ) . '</p>';
		foreach ( $rooms as $i => $room ) {
			$base  = 'rooms[' . $i . ']';
			$rid   = $id . '-room-' . $i;
			$isnew = '' === $room['key'];
			$out  .= '<fieldset class="hsc-room"><legend>' . esc_html( $isnew ? __( 'Add a room', 'hsc-bed-tracker' ) : $room['name'] ) . '</legend>';
			$out  .= '<input type="hidden" name="' . esc_attr( $base ) . '[key]" value="' . esc_attr( $room['key'] ) . '">';
			$out  .= sprintf( '<div class="hsc-row"><div class="hsc-field"><label for="%1$s-name">%2$s</label><input type="text" id="%1$s-name" name="%3$s[name]" value="%4$s" maxlength="60"></div>', esc_attr( $rid ), esc_html__( 'Room name', 'hsc-bed-tracker' ), esc_attr( $base ), esc_attr( $room['name'] ) );
			$out  .= sprintf( '<div class="hsc-field hsc-field--number"><label for="%1$s-size">%2$s</label><input type="number" id="%1$s-size" name="%3$s[size]" value="%4$s" min="1" max="99" inputmode="numeric"></div></div>', esc_attr( $rid ), esc_html__( 'Fits (people)', 'hsc-bed-tracker' ), esc_attr( $base ), esc_attr( (string) $room['size'] ) );
			$out  .= '<div class="hsc-checks hsc-checks--inline">';
			$out  .= sprintf( '<label><input type="checkbox" name="%s[ada]" value="1"%s> %s</label>', esc_attr( $base ), checked( (bool) $room['ada'], true, false ), esc_html__( 'ADA room', 'hsc-bed-tracker' ) );
			$out  .= sprintf( '<label><input type="checkbox" name="%s[families]" value="1"%s> %s</label>', esc_attr( $base ), checked( (bool) $room['families'], true, false ), esc_html__( 'Families', 'hsc-bed-tracker' ) );
			$out  .= sprintf( '<label><input type="checkbox" name="%s[singles]" value="1"%s> %s</label>', esc_attr( $base ), checked( (bool) $room['singles'], true, false ), esc_html__( 'Single adults', 'hsc-bed-tracker' ) );
			if ( ! $isnew ) {
				if ( ! empty( $holds[ $room['key'] ] ) ) {
					$out .= '<p class="hsc-help">' . esc_html__( 'A household holds this room, so it can\'t be removed now.', 'hsc-bed-tracker' ) . '</p>';
				} else {
					$out .= sprintf( '<label><input type="checkbox" name="%s[remove]" value="1"> %s</label>', esc_attr( $base ), esc_html__( 'Remove this room', 'hsc-bed-tracker' ) );
				}
			}
			$out .= '</div></fieldset>';
		}
		return $out . '</fieldset>';
	}
}
