<?php
/**
 * Activation: database tables, roles, starter pages and terms, scheduled jobs.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Install {

	public const PAGES_OPTION = 'hsc_bt_pages';

	public static function activate(): void {
		self::create_tables();
		self::erase_hmis_ids();
		HSC_BT_Roles::install();
		HSC_BT_Post_Types::register();
		self::seed_terms();
		self::create_pages();
		HSC_BT_Cron::schedule();
		update_option( 'hsc_bt_db_version', HSC_BT_DB_VERSION );
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		HSC_BT_Cron::unschedule();
		flush_rewrite_rules();
	}

	/** Run table/role upgrades after the plugin files are updated. */
	public static function maybe_upgrade(): void {
		if ( get_option( 'hsc_bt_db_version' ) !== HSC_BT_DB_VERSION ) {
			self::create_tables();
			// Version 15: no HMIS IDs or free-text notes in the tracker (state HMIS rules). Each
			// household gets a random referral code, then stored HMIS IDs and notes are erased.
			self::erase_hmis_ids();
			HSC_BT_Roles::install();
			// Add pages new in this version once WordPress is fully loaded (existing ones are left alone).
			add_action( 'init', array( __CLASS__, 'create_pages' ), 20 );
			// Version 14: one drop-in public message per status. The old single message moves to
			// the status the program has now.
			add_action( 'init', array( __CLASS__, 'split_dropin_messages' ), 20 );
			// Version 13 adds the public Contact and Accessibility pages, created by create_pages.
			// Version 12 adds the All referrals page (created by create_pages above).
			// Version 11: Viewers lose referral lists (hsc_view_all_referrals).
			// Version 10 adds the Viewer role and the hsc_see_private capability (HSC_BT_Roles::install).
			// Version 9 adds referrals.same_day and referrals.placed_by ("Placed today by outreach")
			// and the Outreach role (HSC_BT_Roles::install above). Existing rows get 0: not same-day.
			// Version 8: drop unused starter terms "Shared pod" (a pod is an area of the building)
			// and "Any adult" (tick Single men and Single women instead).
			add_action( 'init', array( __CLASS__, 'drop_unused_starter_terms' ), 20 );
			// Version 7 adds the Beds and rooms page (created by create_pages above).
			// Version 6 adds referrals.room (the room a hold takes in a flexible-rooms bed type).
			// Bed types with no "counted by" setting count by bed, so existing data needs no change.
			// Version 5: "Any bed type" becomes a list of accepted bed types (needs bed types loaded).
			add_action( 'init', array( 'HSC_BT_Referrals', 'migrate_accepted' ), 20 );
			update_option( 'hsc_bt_db_version', HSC_BT_DB_VERSION );
		}
	}

	/**
	 * Replace stored HMIS IDs with random referral codes, then erase the IDs and the free-text
	 * notes for good (the columns are dropped where the database allows; otherwise left empty).
	 * Entries that shared an HMIS ID share the new code, so a household on several lists is still
	 * one household. A same-day entry saved with no ID gets a code of its own. Safe to run again.
	 */
	public static function erase_hmis_ids(): void {
		global $wpdb;
		$t    = HSC_BT_Referrals::table();
		$cols = array_map( 'strtolower', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( true );
		if ( in_array( 'hmis_id', $cols, true ) ) {
			// phpcs:disable WordPress.DB
			foreach ( (array) $wpdb->get_col( "SELECT DISTINCT LOWER(hmis_id) FROM {$t} WHERE hmis_id <> '' AND ref_code = ''" ) as $hmis ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET ref_code = %s WHERE LOWER(hmis_id) = %s AND ref_code = ''", HSC_BT_Referrals::new_code(), $hmis ) );
			}
			$wpdb->query( "UPDATE {$t} SET hmis_id = ''" );
			$wpdb->query( "ALTER TABLE {$t} DROP COLUMN hmis_id" );
			// phpcs:enable WordPress.DB
		}
		if ( in_array( 'note', $cols, true ) ) {
			$wpdb->query( "UPDATE {$t} SET note = ''" ); // phpcs:ignore WordPress.DB
			$wpdb->query( "ALTER TABLE {$t} DROP COLUMN note" ); // phpcs:ignore WordPress.DB
		}
		foreach ( (array) $wpdb->get_col( "SELECT id FROM {$t} WHERE ref_code = ''" ) as $id ) { // phpcs:ignore WordPress.DB
			$wpdb->update( $t, array( 'ref_code' => HSC_BT_Referrals::new_code() ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB
		}
		if ( in_array( 'hmis_id', $cols, true ) || in_array( 'note', $cols, true ) ) {
			// Rebuild the table so the erased values don't linger in its storage (MySQL).
			$wpdb->query( "OPTIMIZE TABLE {$t}" ); // phpcs:ignore WordPress.DB
		}
		$wpdb->suppress_errors( false );
		// Short-lived copies: duplicate-check locks (named from a hash of the ID), a form kept for
		// a retry, and on-screen messages, which could hold an HMIS ID or a note.
		foreach ( array( 'hsc_lock_', '_transient_hsc_retry_', '_transient_timeout_hsc_retry_', '_transient_hsc_notice_', '_transient_timeout_hsc_notice_' ) as $start ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $start ) . '%' ) ); // phpcs:ignore WordPress.DB
		}
		HSC_BT_Referrals::flush_moved_in();
	}

	/** Move the old single drop-in message into the message for the program's current status. */
	public static function split_dropin_messages(): void {
		$keys = HSC_BT_Fields::dropin_message_keys();
		foreach ( HSC_BT_Data::all_programs( 'dropin' ) as $p ) {
			$old = (string) get_post_meta( $p->ID, '_hsc_dropin_message', true );
			if ( '' !== $old ) {
				$key = $keys[ (string) get_post_meta( $p->ID, '_hsc_dropin_status', true ) ] ?? $keys['closed'];
				if ( '' === (string) get_post_meta( $p->ID, '_hsc_' . $key, true ) ) {
					update_post_meta( $p->ID, '_hsc_' . $key, $old );
				}
			}
			delete_post_meta( $p->ID, '_hsc_dropin_message' );
		}
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$ref     = HSC_BT_Referrals::table();
		$log     = HSC_BT_Log::table();
		$events  = HSC_BT_Events::table();

		dbDelta(
			"CREATE TABLE {$ref} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				program_id bigint(20) unsigned NOT NULL DEFAULT 0,
				bed_group_id bigint(20) unsigned NOT NULL DEFAULT 0,
				room varchar(20) NOT NULL DEFAULT '',
				wanted_group bigint(20) unsigned NOT NULL DEFAULT 0,
				accepted varchar(255) NOT NULL DEFAULT '',
				ref_code varchar(8) NOT NULL DEFAULT '',
				adults tinyint(3) unsigned NOT NULL DEFAULT 1,
				children tinyint(3) unsigned NOT NULL DEFAULT 0,
				needs varchar(100) NOT NULL DEFAULT '',
				vuln_score smallint(5) unsigned NULL,
				stage varchar(20) NOT NULL DEFAULT 'waiting',
				intake_date date NULL,
				intake_done_on date NULL,
				no_shows tinyint(3) unsigned NOT NULL DEFAULT 0,
				close_reason varchar(20) NOT NULL DEFAULT '',
				position smallint(5) unsigned NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
				held_at datetime NULL,
				closed_at datetime NULL,
				same_day tinyint(1) unsigned NOT NULL DEFAULT 0,
				placed_by bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY program_stage (program_id,stage),
				KEY bed_group (bed_group_id),
				KEY created_by (created_by),
				KEY ref_code (ref_code),
				KEY closed_at (closed_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				program_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_type varchar(20) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				action varchar(40) NOT NULL DEFAULT '',
				detail varchar(255) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY program_id (program_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		// Append-only reporting events (see class-events.php). No client names, HMIS IDs or referral codes.
		dbDelta(
			"CREATE TABLE {$events} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				event varchar(30) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_agency bigint(20) unsigned NOT NULL DEFAULT 0,
				user_role varchar(30) NOT NULL DEFAULT '',
				agency_id bigint(20) unsigned NOT NULL DEFAULT 0,
				program_id bigint(20) unsigned NOT NULL DEFAULT 0,
				bed_group_id bigint(20) unsigned NOT NULL DEFAULT 0,
				bed_type varchar(191) NOT NULL DEFAULT '',
				population varchar(191) NOT NULL DEFAULT '',
				referral_id bigint(20) unsigned NOT NULL DEFAULT 0,
				old_value int(11) NULL,
				new_value int(11) NULL,
				data text NULL,
				PRIMARY KEY  (id),
				KEY event_time (event,created_at),
				KEY program_time (program_id,created_at),
				KEY referral_id (referral_id)
			) {$charset};"
		);
	}

	/** Starter terms so the filters are useful from day one. Admins can rename or add more. */
	public static function seed_terms(): void {
		$terms = array(
			'hsc_population'  => array( 'Single men', 'Single women', 'Families with children', 'Couples', 'Youth and young adults', 'Veterans' ),
			'hsc_unit_type'   => array( 'Bed', 'Room', 'Family unit', 'Parking space', 'Motel voucher' ),
			'hsc_bed_feature' => array( 'Lower bunk', 'Upper bunk', 'ADA accessible', 'Private family room' ),
		);
		foreach ( $terms as $tax => $names ) {
			if ( wp_count_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) > 0 ) {
				continue;
			}
			foreach ( $names as $name ) {
				wp_insert_term( $name, $tax );
			}
		}
	}

	/**
	 * Remove starter terms that turned out to be wrong, if no bed type uses them:
	 * "Shared pod" (a pod is an area of a building, set up as its own program) and
	 * "Any adult" (it matched no household-type filter; tick Single men and Single women).
	 */
	public static function drop_unused_starter_terms(): void {
		foreach ( array( 'hsc_bed_feature' => 'Shared pod', 'hsc_population' => 'Any adult' ) as $tax => $name ) {
			$old = get_term_by( 'name', $name, $tax );
			if ( $old && 0 === (int) $old->count ) {
				wp_delete_term( (int) $old->term_id, $tax );
			}
		}
	}

	public static function page_defs(): array {
		return array(
			'status'    => array( __( 'Shelter status', 'hsc-bed-tracker' ), '[hsc_public_status]' ),
			'staff'     => array( __( 'Staff home', 'hsc-bed-tracker' ), '[hsc_staff_home]' ),
			'board'     => array( __( 'Bed board', 'hsc-bed-tracker' ), '[hsc_bed_board]' ),
			'update'    => array( __( 'Update today', 'hsc-bed-tracker' ), '[hsc_update_today]' ),
			'mine'      => array( __( 'My referrals', 'hsc-bed-tracker' ), '[hsc_my_referrals]' ),
			'all'       => array( __( 'All referrals', 'hsc-bed-tracker' ), '[hsc_all_referrals]' ),
			'referrals' => array( __( 'Referral lists', 'hsc-bed-tracker' ), '[hsc_referrals]' ),
			'hold'      => array( __( 'Hold a bed', 'hsc-bed-tracker' ), '[hsc_hold_form]' ),
			'beds'      => array( __( 'Beds and rooms', 'hsc-bed-tracker' ), '[hsc_beds_rooms]' ),
			'contact'   => array( __( 'Contact', 'hsc-bed-tracker' ), '[hsc_contact]' ),
			// An ordinary page HSC can edit in the block editor; only the "how to reach us" part
			// is filled in from the settings.
			'accessibility' => array( __( 'Accessibility', 'hsc-bed-tracker' ), '' ), // Text: accessibility_content().
		);
	}

	/** Starting text for the Accessibility statement (Cory, Dec 9). HSC edits it as a normal page. */
	public static function accessibility_content(): string {
		$p  = static fn( string $t ) => "<!-- wp:paragraph -->\n<p>" . esc_html( $t ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		$h  = static fn( string $t ) => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $t ) . "</h2>\n<!-- /wp:heading -->\n\n";
		$ul = static function ( array $items ): string {
			$out = "<!-- wp:list -->\n<ul class=\"wp-block-list\">";
			foreach ( $items as $i ) {
				$out .= "<!-- wp:list-item -->\n<li>" . esc_html( $i ) . "</li>\n<!-- /wp:list-item -->";
			}
			return $out . "</ul>\n<!-- /wp:list -->\n\n";
		};
		return $p( __( 'We want everyone to be able to use this website, including people who use a screen reader, a keyboard, voice control, zoom or a phone.', 'hsc-bed-tracker' ) )
			. $h( __( 'Our goal', 'hsc-bed-tracker' ) )
			. $p( __( 'We aim to meet the Web Content Accessibility Guidelines (WCAG) 2.2 at level AA.', 'hsc-bed-tracker' ) )
			. $h( __( 'What we do', 'hsc-bed-tracker' ) )
			. $ul(
				array(
					__( 'Every page works with a keyboard alone, and you can always see where you are on the page.', 'hsc-bed-tracker' ),
					__( 'Buttons, form fields and links have names that screen readers read out.', 'hsc-bed-tracker' ),
					__( 'Text and controls have strong color contrast, in both the light and the dark look (the Dark mode button at the top).', 'hsc-bed-tracker' ),
					__( 'Nothing is shown by color alone: counts and warnings also use words.', 'hsc-bed-tracker' ),
					__( 'Pages fit phones and work when zoomed in, and buttons are large enough to tap.', 'hsc-bed-tracker' ),
					__( 'We test each update with an automatic accessibility checker (axe) and by hand.', 'hsc-bed-tracker' ),
				)
			)
			. $h( __( 'What we know is not right yet', 'hsc-bed-tracker' ) )
			. $ul(
				array(
					__( 'The site is in English only for now.', 'hsc-bed-tracker' ),
					__( 'Links to other websites, such as the County\'s severe weather page, go to pages we do not control.', 'hsc-bed-tracker' ),
				)
			)
			. $h( __( 'Tell us about a problem, or ask for another format', 'hsc-bed-tracker' ) )
			. $p( __( 'If something on this site is hard to use, or you need the information in another way (for example read to you over the phone), please tell us. We aim to reply within 5 business days.', 'hsc-bed-tracker' ) )
			. "<!-- wp:shortcode -->[hsc_help_contact]<!-- /wp:shortcode -->\n\n"
			/* translators: %s: date, for example December 9, 2026 */
			. $p( sprintf( __( 'Last reviewed: %s.', 'hsc-bed-tracker' ), wp_date( 'F j, Y' ) ) );
	}

	public static function create_pages(): void {
		$pages = get_option( self::PAGES_OPTION, array() );
		$pages = is_array( $pages ) ? $pages : array();
		foreach ( self::page_defs() as $key => $def ) {
			if ( ! empty( $pages[ $key ] ) && get_post( $pages[ $key ] ) && 'trash' !== get_post_status( $pages[ $key ] ) ) {
				continue;
			}
			$pages[ $key ] = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $def[0],
					'post_content' => 'accessibility' === $key ? self::accessibility_content() : '<!-- wp:shortcode -->' . $def[1] . '<!-- /wp:shortcode -->',
					// The HSC theme's wide template gives the board room for several columns.
					'meta_input'   => in_array( $key, array( 'board', 'referrals', 'mine', 'all' ), true ) ? array( '_wp_page_template' => 'page-wide' ) : array(),
				)
			);
		}
		update_option( self::PAGES_OPTION, $pages );

		// Use the public status page as the home page on a fresh site.
		if ( 'page' !== get_option( 'show_on_front' ) && ! empty( $pages['status'] ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', (int) $pages['status'] );
		}
	}

	public static function page_url( string $key, array $args = array() ): string {
		$pages = get_option( self::PAGES_OPTION, array() );
		$url   = ! empty( $pages[ $key ] ) ? get_permalink( (int) $pages[ $key ] ) : home_url( '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	public static function page_id( string $key ): int {
		$pages = get_option( self::PAGES_OPTION, array() );
		return (int) ( $pages[ $key ] ?? 0 );
	}
}
