<?php
/**
 * Field definitions for programs and bed groups, plus one renderer and one sanitizer
 * shared by the wp-admin boxes and the front-end "Program details" form.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Fields {

	/**
	 * Program fields. 'staff' => true means shelter staff may edit it on the front end.
	 */
	public static function program(): array {
		return array(
			'kind'            => array(
				'label'   => __( 'Program kind', 'hsc-bed-tracker' ),
				'type'    => 'select',
				'options' => array(
					'beds'  => __( 'Referral shelter (bed counts)', 'hsc-bed-tracker' ),
					'dropin' => __( 'Drop-in / severe weather (open or closed only)', 'hsc-bed-tracker' ),
				),
				'default' => 'beds',
			),
			'visibility'      => array(
				'label'   => __( 'Public visibility', 'hsc-bed-tracker' ),
				'type'    => 'select',
				'options' => array(
					'internal' => __( 'Internal only (staff must log in)', 'hsc-bed-tracker' ),
					'basic'    => __( 'Public: name and phone only', 'hsc-bed-tracker' ),
					'public'   => __( 'Public: full profile and open/closed status', 'hsc-bed-tracker' ),
				),
				'default' => 'internal',
			),
			'update_schedule' => array(
				'label'   => __( 'Update schedule', 'hsc-bed-tracker' ),
				'type'    => 'select',
				'options' => array(
					'weekdays' => __( 'Every weekday', 'hsc-bed-tracker' ),
					'weekly'   => __( 'Weekly', 'hsc-bed-tracker' ),
				),
				'default' => 'weekdays',
				'help'    => __( 'Counts turn amber one cycle late and red two cycles late.', 'hsc-bed-tracker' ),
			),
			'autoclose_days'  => array(
				'label'   => __( 'Referral list: auto-close after days with no update (0 = never)', 'hsc-bed-tracker' ),
				'type'    => 'number',
				'min'     => 0,
				'max'     => 365,
				'default' => null, // Filled from settings.
				'staff'   => true,
			),
			// How people get into this shelter (Cory, Dec 8): most shelters take guests only by
			// referral through HSC; a few (for example a domestic violence shelter) have their own line.
			'access'          => array(
				'label'     => __( 'How people get in', 'hsc-bed-tracker' ),
				'type'      => 'select',
				'options'   => array(
					'hsc' => __( 'By referral through the Housing Solutions Center (HSC)', 'hsc-bed-tracker' ),
					'own' => __( 'People can call this shelter directly (its own line)', 'hsc-bed-tracker' ),
				),
				'default'   => 'hsc',
				// Set on Beds and rooms with the other "Whole program" settings, not on Update today.
				'help'      => __( 'Referral through HSC: the public sees HSC\'s contact details, not your phone. Own line: the public and Viewers see your phone.', 'hsc-bed-tracker' ),
			),
			'phone'           => array(
				'label' => __( 'Shelter phone', 'hsc-bed-tracker' ),
				'type'  => 'tel',
				'staff' => true,
				'help'  => __( 'Navigators, outreach and HSC leads always see it. The public sees it only for drop-in shelters and shelters people can call directly.', 'hsc-bed-tracker' ),
			),
			'staff_contacts'  => array(
				'label' => __( 'Staff contacts for navigators and outreach', 'hsc-bed-tracker' ),
				'type'  => 'textarea',
				// Set on Beds and rooms with the other "Whole program" settings.
				'help'  => __( 'One per line, for example "Intake coordinator: 360-555-0199, intake@example.org". Work phone numbers and emails only. Only navigators, outreach and HSC leads see them: never the public or Viewers.', 'hsc-bed-tracker' ),
			),
			'address'         => array(
				'label' => __( 'Address', 'hsc-bed-tracker' ),
				'type'  => 'text',
				'staff' => true,
			),
			// Several sites under one listing (severe weather). Shown with map links while Open or Full.
			'sites'           => array(
				'label' => __( 'Sites (several locations)', 'hsc-bed-tracker' ),
				'type'  => 'textarea',
				'staff' => true,
				'help'  => __( 'One site per line: its name, a colon, then the address. For example "Kingston, Village Green Community Center: 26159 Dulay Rd NE, Kingston, WA 98346". The public sees them, each address linked to a map, only while the status is Open or Full.', 'hsc-bed-tracker' ),
			),
			'hide_address'    => array(
				'label' => __( 'Hide address (domestic violence program). Hidden from the public and from navigators.', 'hsc-bed-tracker' ),
				'type'  => 'checkbox',
			),
			'hours'           => array(
				'label' => __( 'Hours', 'hsc-bed-tracker' ),
				'type'  => 'text',
				'staff' => true,
			),
			'intake_times'    => array(
				'label' => __( 'Intake times', 'hsc-bed-tracker' ),
				'type'  => 'text',
				'staff' => true,
			),
			'requirements'    => array(
				'label' => __( 'Requirements (ID, income, background check, etc.)', 'hsc-bed-tracker' ),
				'type'  => 'textarea',
				'staff' => true,
			),
			'intake_notes'    => array(
				'label' => __( 'Intake notes for navigators', 'hsc-bed-tracker' ),
				'type'  => 'textarea',
				'staff' => true,
			),
			'length_of_stay'  => array(
				'label' => __( 'Length of stay', 'hsc-bed-tracker' ),
				'type'  => 'text',
				'staff' => true,
			),
			// Pets OK, Sober living and Accessible building match the bed board's "Only show" filters.
			// Shelter staff set them on Beds and rooms (HSC_BT_Beds::settings_block). Not 'staff', so
			// the program details form on Update today doesn't show them a second time.
			'pets'            => array(
				'label' => __( 'Pets OK: takes household pets, not only service animals', 'hsc-bed-tracker' ),
				'type'  => 'checkbox',
			),
			'sober'           => array(
				'label' => __( 'Sober living: residents must stay clean and sober', 'hsc-bed-tracker' ),
				'type'  => 'checkbox',
			),
			'accessible'      => array(
				'label' => __( 'Accessible building: someone who uses a wheelchair can get in and around, including a bathroom. Shelters with an ADA bed or ADA room count as accessible automatically.', 'hsc-bed-tracker' ),
				'type'  => 'checkbox',
			),
			// Same-day outreach placements: outreach can take an Open bed at once for someone going to
			// shelter now. Set on Beds and rooms with the other "Whole program" settings.
			'same_day'        => array(
				'label' => __( 'Takes same-day outreach placements', 'hsc-bed-tracker' ),
				'type'  => 'checkbox',
			),
			'same_day_hours'  => array(
				'label' => __( 'Hours you can take same-day placements', 'hsc-bed-tracker' ),
				'type'  => 'text',
			),
			'dropin_status'   => array(
				'label'   => __( 'Drop-in status', 'hsc-bed-tracker' ),
				'type'    => 'select',
				'options' => self::dropin_statuses(),
				'default' => 'closed',
			),
			// One message per status: the public sees only the one that matches (Cory, Dec 9:
			// "Not open tonight" showed under an Open badge when there was one shared message).
			'dropin_msg_open'   => array(
				'label' => __( 'Public message when Open (for example "Open tonight 7 pm to 7 am")', 'hsc-bed-tracker' ),
				'type'  => 'text',
			),
			'dropin_msg_full'   => array(
				'label' => __( 'Public message when Full', 'hsc-bed-tracker' ),
				'type'  => 'text',
			),
			'dropin_msg_closed' => array(
				'label' => __( 'Public message when Closed', 'hsc-bed-tracker' ),
				'type'  => 'text',
			),
			'dropin_nights'   => array(
				'label' => __( 'Nights open (drop-in and severe weather)', 'hsc-bed-tracker' ),
				'type'  => 'textarea',
				'help'  => __( 'The days or dates this shelter is open. If it has several sites that open on different nights, say which, for example: "Mon Dec 8: Kingston and Silverdale. Tue Dec 9: all three sites."', 'hsc-bed-tracker' ),
			),
			'info_url'        => array(
				'label' => __( 'More information link (optional)', 'hsc-bed-tracker' ),
				'type'  => 'url',
				'help'  => __( 'A web address, for example the county\'s severe weather page. If you fill this in, "More information" opens that page instead of this program\'s own page.', 'hsc-bed-tracker' ),
			),
		);
	}

	/** The message field for each drop-in status. */
	public static function dropin_message_keys(): array {
		return array(
			'open'   => 'dropin_msg_open',
			'full'   => 'dropin_msg_full',
			'closed' => 'dropin_msg_closed',
		);
	}

	public static function dropin_statuses(): array {
		return array(
			'open'   => __( 'Open', 'hsc-bed-tracker' ),
			'full'   => __( 'Full', 'hsc-bed-tracker' ),
			'closed' => __( 'Closed', 'hsc-bed-tracker' ),
		);
	}

	/** Bed group fields. */
	public static function bed_group(): array {
		return array(
			'program_id' => array(
				'label' => __( 'Program', 'hsc-bed-tracker' ),
				'type'  => 'program',
			),
			'count_unit' => array(
				'label'   => __( 'Counted by', 'hsc-bed-tracker' ),
				'type'    => 'select',
				'options' => HSC_BT_Rooms::units(),
				'default' => 'bed',
				'help'    => __( 'Beds: any open bed, for example bunks. Rooms or units: one household per room, for example a family house. Flexible rooms: rooms that can take a family or be shared by single adults; list the rooms below.', 'hsc-bed-tracker' ),
			),
			'open_count' => array(
				'label'   => __( 'Empty now, including any on hold (beds or rooms; not used for flexible rooms)', 'hsc-bed-tracker' ),
				'type'    => 'number',
				'min'     => 0,
				'max'     => 999,
				'default' => 0,
			),
			'room_size'  => array(
				'label' => __( 'Rooms or units: people one room fits (optional, a warning only)', 'hsc-bed-tracker' ),
				'type'  => 'number',
				'min'   => 0,
				'max'   => 99,
			),
			'capacity'   => array(
				'label' => __( 'Total beds of this type (optional, for reference)', 'hsc-bed-tracker' ),
				'type'  => 'number',
				'min'   => 0,
				'max'   => 999,
			),
		);
	}

	/** Read a field value with its default. */
	public static function value( int $post_id, string $key, array $field ) {
		$meta_key = '_hsc_' . $key;
		if ( ! metadata_exists( 'post', $post_id, $meta_key ) ) {
			if ( 'autoclose_days' === $key ) {
				return (int) HSC_BT_Settings::get( 'default_autoclose' );
			}
			return $field['default'] ?? '';
		}
		return get_post_meta( $post_id, $meta_key, true );
	}

	/** Render one field as a labelled control. */
	public static function render( string $key, array $field, $value, string $prefix = 'hsc' ): void {
		$id   = $prefix . '_' . $key;
		$name = $prefix . '[' . $key . ']';
		$help = isset( $field['help'] ) ? '<p class="hsc-help" id="' . esc_attr( $id ) . '_help">' . esc_html( $field['help'] ) . '</p>' : '';
		$desc = isset( $field['help'] ) ? ' aria-describedby="' . esc_attr( $id ) . '_help"' : '';

		echo '<div class="hsc-field hsc-field--' . esc_attr( $field['type'] ) . '">';
		switch ( $field['type'] ) {
			case 'checkbox':
				printf(
					'<input type="hidden" name="%2$s" value="0"><label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s%4$s> %5$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (bool) $value, true, false ),
					$desc, // phpcs:ignore WordPress.Security.EscapeOutput
					esc_html( $field['label'] )
				);
				break;
			case 'select':
				printf( '<label for="%s">%s</label>', esc_attr( $id ), esc_html( $field['label'] ) );
				printf( '<select id="%s" name="%s"%s>', esc_attr( $id ), esc_attr( $name ), $desc ); // phpcs:ignore WordPress.Security.EscapeOutput
				foreach ( $field['options'] as $opt => $label ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $opt ), selected( (string) $value, (string) $opt, false ), esc_html( $label ) );
				}
				echo '</select>';
				break;
			case 'textarea':
				printf(
					'<label for="%1$s">%2$s</label><textarea id="%1$s" name="%3$s" rows="3"%5$s>%4$s</textarea>',
					esc_attr( $id ),
					esc_html( $field['label'] ),
					esc_attr( $name ),
					esc_textarea( (string) $value ),
					$desc // phpcs:ignore WordPress.Security.EscapeOutput
				);
				break;
			case 'program':
				printf( '<label for="%s">%s</label>', esc_attr( $id ), esc_html( $field['label'] ) );
				printf( '<select id="%s" name="%s" required>', esc_attr( $id ), esc_attr( $name ) );
				echo '<option value="">' . esc_html__( 'Choose a program', 'hsc-bed-tracker' ) . '</option>';
				$programs = get_posts(
					array(
						'post_type'      => 'hsc_program',
						'post_status'    => array( 'publish', 'private', 'draft' ),
						'posts_per_page' => -1,
						'orderby'        => 'title',
						'order'          => 'ASC',
					)
				);
				foreach ( $programs as $p ) {
					printf( '<option value="%d"%s>%s</option>', (int) $p->ID, selected( (int) $value, (int) $p->ID, false ), esc_html( get_the_title( $p ) ) );
				}
				echo '</select>';
				break;
			default:
				$type = in_array( $field['type'], array( 'number', 'tel', 'email', 'url' ), true ) ? $field['type'] : 'text';
				$attr = '';
				if ( 'number' === $type ) {
					$attr .= ' inputmode="numeric"';
					$attr .= isset( $field['min'] ) ? ' min="' . (int) $field['min'] . '"' : '';
					$attr .= isset( $field['max'] ) ? ' max="' . (int) $field['max'] . '"' : '';
				}
				if ( 'tel' === $type ) {
					$attr .= ' autocomplete="tel"';
				}
				printf(
					'<label for="%1$s">%2$s</label><input type="%3$s" id="%1$s" name="%4$s" value="%5$s"%6$s%7$s>',
					esc_attr( $id ),
					esc_html( $field['label'] ),
					esc_attr( $type ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					$attr, // phpcs:ignore WordPress.Security.EscapeOutput
					$desc // phpcs:ignore WordPress.Security.EscapeOutput
				);
		}
		echo $help; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div>';
	}

	/** Sanitize one submitted value. */
	public static function sanitize( array $field, $raw ) {
		switch ( $field['type'] ) {
			case 'checkbox':
				return empty( $raw ) ? 0 : 1;
			case 'number':
			case 'program':
				$n = absint( $raw );
				if ( isset( $field['max'] ) ) {
					$n = min( (int) $field['max'], $n );
				}
				return $n;
			case 'select':
				$raw = (string) $raw;
				return array_key_exists( $raw, $field['options'] ) ? $raw : ( $field['default'] ?? '' );
			case 'textarea':
				return sanitize_textarea_field( (string) $raw );
			case 'url':
				return esc_url_raw( trim( (string) $raw ), array( 'http', 'https' ) );
			default:
				return sanitize_text_field( (string) $raw );
		}
	}

	/**
	 * Save submitted fields onto a post.
	 *
	 * @param int   $post_id    Post.
	 * @param array $fields     Field definitions.
	 * @param array $submitted  Raw submitted values (already unslashed).
	 * @param bool  $staff_only Only save fields marked 'staff'.
	 * @return array Changed keys => [old, new].
	 */
	public static function save( int $post_id, array $fields, array $submitted, bool $staff_only = false ): array {
		$changed = array();
		foreach ( $fields as $key => $field ) {
			if ( $staff_only && empty( $field['staff'] ) ) {
				continue;
			}
			if ( ! array_key_exists( $key, $submitted ) ) {
				continue;
			}
			$new = self::sanitize( $field, $submitted[ $key ] );
			$old = get_post_meta( $post_id, '_hsc_' . $key, true );
			if ( (string) $old !== (string) $new ) {
				update_post_meta( $post_id, '_hsc_' . $key, $new );
				$changed[ $key ] = array( $old, $new );
			}
		}
		return $changed;
	}
}
