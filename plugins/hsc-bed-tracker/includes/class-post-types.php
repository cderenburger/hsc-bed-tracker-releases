<?php
/**
 * Programs, bed groups and their small admin-managed lists (agencies, populations,
 * unit types, bed features, areas).
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Post_Types {

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_hsc_program', array( __CLASS__, 'save_program' ), 10, 2 );
		add_action( 'save_post_hsc_bed_group', array( __CLASS__, 'save_bed_group' ), 10, 2 );
		add_filter( 'manage_hsc_bed_group_posts_columns', array( __CLASS__, 'bed_group_columns' ) );
		add_action( 'manage_hsc_bed_group_posts_custom_column', array( __CLASS__, 'bed_group_column' ), 10, 2 );
		add_filter( 'manage_hsc_program_posts_columns', array( __CLASS__, 'program_columns' ) );
		add_action( 'manage_hsc_program_posts_custom_column', array( __CLASS__, 'program_column' ), 10, 2 );
	}

	public static function register(): void {
		register_post_type(
			'hsc_program',
			array(
				'labels'          => array(
					'name'          => __( 'Programs', 'hsc-bed-tracker' ),
					'singular_name' => __( 'Program', 'hsc-bed-tracker' ),
					'add_new'       => __( 'Add program', 'hsc-bed-tracker' ),
					'add_new_item'  => __( 'Add program', 'hsc-bed-tracker' ),
					'edit_item'     => __( 'Edit program', 'hsc-bed-tracker' ),
					'menu_name'     => __( 'Bed Tracker', 'hsc-bed-tracker' ),
					'all_items'     => __( 'Programs', 'hsc-bed-tracker' ),
				),
				'public'          => true,
				'has_archive'     => false,
				'rewrite'         => array( 'slug' => 'program' ),
				'menu_icon'       => 'dashicons-building',
				'menu_position'   => 25,
				'supports'        => array( 'title', 'editor', 'revisions' ),
				'show_in_rest'    => false, // Classic editor + meta boxes; nothing exposed over the REST API.
				'capability_type' => array( 'hsc_program', 'hsc_programs' ),
				'map_meta_cap'    => true,
			)
		);

		register_post_type(
			'hsc_bed_group',
			array(
				'labels'          => array(
					'name'          => __( 'Bed types', 'hsc-bed-tracker' ),
					'singular_name' => __( 'Bed type', 'hsc-bed-tracker' ),
					'add_new_item'  => __( 'Add bed type', 'hsc-bed-tracker' ),
					'edit_item'     => __( 'Edit bed type', 'hsc-bed-tracker' ),
					'all_items'     => __( 'Bed types', 'hsc-bed-tracker' ),
				),
				'description'     => __( 'One row per kind of bed in a program, for example "Lower bunk".', 'hsc-bed-tracker' ),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => 'edit.php?post_type=hsc_program',
				'supports'        => array( 'title', 'page-attributes' ),
				'show_in_rest'    => false,
				'capability_type' => array( 'hsc_bed_group', 'hsc_bed_groups' ),
				'map_meta_cap'    => true,
			)
		);

		$tax_caps = array(
			'manage_terms' => 'manage_hsc_terms',
			'edit_terms'   => 'manage_hsc_terms',
			'delete_terms' => 'manage_hsc_terms',
			'assign_terms' => 'edit_hsc_programs',
		);

		$taxonomies = array(
			'hsc_agency'      => array( array( 'hsc_program' ), __( 'Agencies', 'hsc-bed-tracker' ), __( 'Agency', 'hsc-bed-tracker' ) ),
			'hsc_area'        => array( array( 'hsc_program' ), __( 'Areas', 'hsc-bed-tracker' ), __( 'Area', 'hsc-bed-tracker' ) ),
			'hsc_population'  => array( array( 'hsc_bed_group' ), __( 'Household types', 'hsc-bed-tracker' ), __( 'Household type', 'hsc-bed-tracker' ) ),
			'hsc_unit_type'   => array( array( 'hsc_bed_group' ), __( 'Unit types', 'hsc-bed-tracker' ), __( 'Unit type', 'hsc-bed-tracker' ) ),
			'hsc_bed_feature' => array( array( 'hsc_bed_group' ), __( 'Bed features', 'hsc-bed-tracker' ), __( 'Bed feature', 'hsc-bed-tracker' ) ),
		);
		foreach ( $taxonomies as $tax => $def ) {
			register_taxonomy(
				$tax,
				$def[0],
				array(
					'labels'            => array(
						'name'          => $def[1],
						'singular_name' => $def[2],
						'menu_name'     => $def[1],
					),
					'public'            => false,
					'show_ui'           => true,
					'show_in_menu'      => true,
					'show_admin_column' => true,
					'show_in_rest'      => false,
					'hierarchical'      => true, // Checkbox UI, easier than tag typing.
					'capabilities'      => $tax_caps,
					'rewrite'           => false,
				)
			);
		}
	}

	public static function meta_boxes(): void {
		add_meta_box( 'hsc_program_details', __( 'Program details', 'hsc-bed-tracker' ), array( __CLASS__, 'program_box' ), 'hsc_program', 'normal', 'high' );
		add_meta_box( 'hsc_program_beds', __( 'Bed types in this program', 'hsc-bed-tracker' ), array( __CLASS__, 'program_beds_box' ), 'hsc_program', 'side' );
		add_meta_box( 'hsc_bed_group_details', __( 'Bed type details', 'hsc-bed-tracker' ), array( __CLASS__, 'bed_group_box' ), 'hsc_bed_group', 'normal', 'high' );
	}

	public static function program_box( WP_Post $post ): void {
		wp_nonce_field( 'hsc_save_program', 'hsc_program_nonce' );
		echo '<div class="hsc-admin-fields">';
		foreach ( HSC_BT_Fields::program() as $key => $field ) {
			HSC_BT_Fields::render( $key, $field, HSC_BT_Fields::value( $post->ID, $key, $field ) );
		}
		echo '</div>';
	}

	public static function program_beds_box( WP_Post $post ): void {
		$groups = HSC_BT_Data::bed_groups( $post->ID );
		if ( ! $groups ) {
			echo '<p>' . esc_html__( 'No bed types yet.', 'hsc-bed-tracker' ) . '</p>';
		} else {
			echo '<ul>';
			foreach ( $groups as $g ) {
				printf(
					'<li><a href="%s">%s</a>: %d</li>',
					esc_url( get_edit_post_link( $g->ID ) ),
					esc_html( get_the_title( $g ) ),
					(int) get_post_meta( $g->ID, '_hsc_open_count', true )
				);
			}
			echo '</ul>';
		}
		printf(
			'<p><a class="button" href="%s">%s</a></p>',
			esc_url( admin_url( 'post-new.php?post_type=hsc_bed_group&hsc_program=' . $post->ID ) ),
			esc_html__( 'Add bed type', 'hsc-bed-tracker' )
		);
	}

	public static function bed_group_box( WP_Post $post ): void {
		wp_nonce_field( 'hsc_save_bed_group', 'hsc_bed_group_nonce' );
		echo '<p>' . esc_html__( 'Use the title for what navigators should read, for example "Lower bunk" or "Family room". Pick household types, unit type and features in the boxes on the right.', 'hsc-bed-tracker' ) . '</p>';
		echo '<div class="hsc-admin-fields">';
		foreach ( HSC_BT_Fields::bed_group() as $key => $field ) {
			$value = HSC_BT_Fields::value( $post->ID, $key, $field );
			if ( 'program_id' === $key && ! $value && isset( $_GET['hsc_program'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$value = absint( $_GET['hsc_program'] ); // phpcs:ignore WordPress.Security.NonceVerification
			}
			HSC_BT_Fields::render( $key, $field, $value );
		}
		echo '</div>';
		self::rooms_table( $post->ID );
	}

	/** The rooms in a flexible-rooms bed type: name, size, ADA, and who each room is for. */
	private static function rooms_table( int $post_id ): void {
		$rooms = array_values( HSC_BT_Rooms::rooms( $post_id ) );
		$blank = array( 'key' => '', 'name' => '', 'size' => '', 'ada' => 0, 'families' => 1, 'singles' => 1 );
		$rows  = array_merge( $rooms, array_fill( 0, 3, $blank ) );
		echo '<h3 id="hsc-rooms-title">' . esc_html__( 'Rooms (flexible rooms only)', 'hsc-bed-tracker' ) . '</h3>';
		echo '<p class="description" id="hsc-rooms-help">' . esc_html__( 'One row per room. Size is how many people it fits (going over is only a warning). Tick who the room is usually for; shelter staff can switch this on Update today. To add more rooms, save and three blank rows appear. To remove a room, clear its name.', 'hsc-bed-tracker' ) . '</p>';
		echo '<table class="widefat hsc-rooms-admin" aria-labelledby="hsc-rooms-title" aria-describedby="hsc-rooms-help"><thead><tr>';
		foreach ( array( __( 'Room name', 'hsc-bed-tracker' ), __( 'Fits (people)', 'hsc-bed-tracker' ), __( 'ADA room', 'hsc-bed-tracker' ), __( 'Families', 'hsc-bed-tracker' ), __( 'Single adults', 'hsc-bed-tracker' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $i => $room ) {
			$n = 'hsc_rooms[' . $i . ']';
			/* translators: %d: row number */
			$row_label = sprintf( __( 'Room row %d', 'hsc-bed-tracker' ), $i + 1 );
			printf(
				'<tr><td><input type="hidden" name="%1$s[key]" value="%2$s"><input type="text" name="%1$s[name]" value="%3$s" maxlength="60" aria-label="%4$s"></td>'
				. '<td><input type="number" name="%1$s[size]" value="%5$s" min="1" max="99" inputmode="numeric" class="small-text" aria-label="%6$s"></td>'
				. '<td><input type="checkbox" name="%1$s[ada]" value="1"%7$s aria-label="%8$s"></td>'
				. '<td><input type="checkbox" name="%1$s[families]" value="1"%9$s aria-label="%10$s"></td>'
				. '<td><input type="checkbox" name="%1$s[singles]" value="1"%11$s aria-label="%12$s"></td></tr>',
				esc_attr( $n ),
				esc_attr( $room['key'] ),
				esc_attr( $room['name'] ),
				esc_attr( $row_label . ': ' . __( 'Room name', 'hsc-bed-tracker' ) ),
				esc_attr( (string) $room['size'] ),
				esc_attr( $row_label . ': ' . __( 'Fits (people)', 'hsc-bed-tracker' ) ),
				checked( (bool) $room['ada'], true, false ),
				esc_attr( $row_label . ': ' . __( 'ADA room', 'hsc-bed-tracker' ) ),
				checked( (bool) $room['families'], true, false ),
				esc_attr( $row_label . ': ' . __( 'Families', 'hsc-bed-tracker' ) ),
				checked( (bool) $room['singles'], true, false ),
				esc_attr( $row_label . ': ' . __( 'Single adults', 'hsc-bed-tracker' ) )
			);
		}
		echo '</tbody></table>';
	}

	public static function save_program( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['hsc_program_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['hsc_program_nonce'] ), 'hsc_save_program' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$submitted = isset( $_POST['hsc'] ) && is_array( $_POST['hsc'] ) ? wp_unslash( $_POST['hsc'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$changed   = HSC_BT_Fields::save( $post_id, HSC_BT_Fields::program(), $submitted );
		if ( $changed ) {
			HSC_BT_Log::add( 'program', $post_id, $post_id, 'details_updated', implode( ', ', array_keys( $changed ) ) );
		}
	}

	public static function save_bed_group( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['hsc_bed_group_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['hsc_bed_group_nonce'] ), 'hsc_save_bed_group' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$submitted = isset( $_POST['hsc'] ) && is_array( $_POST['hsc'] ) ? wp_unslash( $_POST['hsc'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$old_count = (int) get_post_meta( $post_id, '_hsc_open_count', true );
		$changed   = HSC_BT_Fields::save( $post_id, HSC_BT_Fields::bed_group(), $submitted );
		$program   = (int) get_post_meta( $post_id, '_hsc_program_id', true );
		if ( isset( $_POST['hsc_rooms'] ) && is_array( $_POST['hsc_rooms'] ) ) {
			HSC_BT_Rooms::save_admin_rows( $post_id, wp_unslash( $_POST['hsc_rooms'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		if ( isset( $changed['count_unit'] ) ) {
			HSC_BT_Log::add( 'bed_group', $post_id, $program, 'count_unit', (string) $changed['count_unit'][0] . ' → ' . (string) $changed['count_unit'][1] );
		}
		if ( isset( $changed['open_count'] ) && ! HSC_BT_Rooms::is_flex( $post_id ) ) {
			HSC_BT_Log::add( 'bed_group', $post_id, $program, 'count_changed', $old_count . ' → ' . (int) $changed['open_count'][1] );
			HSC_BT_Events::record( 'count_changed', array( 'bed_group_id' => $post_id, 'old_value' => $old_count, 'new_value' => (int) $changed['open_count'][1], 'data' => array( 'via' => 'admin' ) ) );
		}
	}

	public static function bed_group_columns( array $cols ): array {
		$new = array();
		foreach ( $cols as $k => $v ) {
			$new[ $k ] = $v;
			if ( 'title' === $k ) {
				$new['hsc_program'] = __( 'Program', 'hsc-bed-tracker' );
				$new['hsc_unit']    = __( 'Counted by', 'hsc-bed-tracker' );
				$new['hsc_open']    = __( 'Empty now', 'hsc-bed-tracker' );
			}
		}
		return $new;
	}

	public static function bed_group_column( string $col, int $post_id ): void {
		if ( 'hsc_program' === $col ) {
			$pid = (int) get_post_meta( $post_id, '_hsc_program_id', true );
			echo $pid ? esc_html( get_the_title( $pid ) ) : '&mdash;';
		} elseif ( 'hsc_unit' === $col ) {
			$labels = array( 'bed' => __( 'Beds', 'hsc-bed-tracker' ), 'room' => __( 'Rooms', 'hsc-bed-tracker' ), 'flex' => __( 'Flexible rooms', 'hsc-bed-tracker' ) );
			echo esc_html( $labels[ HSC_BT_Rooms::unit( $post_id ) ] );
		} elseif ( 'hsc_open' === $col ) {
			echo (int) get_post_meta( $post_id, '_hsc_open_count', true );
		}
	}

	public static function program_columns( array $cols ): array {
		$cols['hsc_verified'] = __( 'Last confirmed', 'hsc-bed-tracker' );
		return $cols;
	}

	public static function program_column( string $col, int $post_id ): void {
		if ( 'hsc_verified' === $col ) {
			$f = HSC_BT_Data::freshness( $post_id );
			echo esc_html( $f['text'] );
		}
	}
}
