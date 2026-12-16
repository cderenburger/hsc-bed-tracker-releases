<?php
/**
 * Demo data for a local test site. Never run this on the live site.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Demo {

	public const PASSWORD = 'try-the-tracker';

	private static function find( string $title ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'hsc_program',
				'title'          => $title,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** @return string[] Lines describing what was created. */
	public static function seed(): array {
		$log = array();

		// A fresh test site is called "My WordPress Website"; give it the tracker's name.
		if ( in_array( get_option( 'blogname' ), array( 'My WordPress Website', 'WordPress', '' ), true ) ) {
			update_option( 'blogname', 'HSC Bed Tracker' );
			$log[] = 'Site title: HSC Bed Tracker';
		}

		$agencies = array();
		foreach ( array( 'Kitsap Rescue Mission', 'Coffee Oasis', 'Salvation Army', 'Kitsap Community Resources', 'Kitsap County Severe Weather Shelters', 'Demo Women\'s Agency' ) as $name ) {
			$t                   = term_exists( $name, 'hsc_agency' ) ?: wp_insert_term( $name, 'hsc_agency' );
			$agencies[ $name ]   = (int) $t['term_id'];
		}
		// A made-up webmaster address so the footer's "Contact the webmaster" shows in the demo.
		$settings = get_option( HSC_BT_Settings::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( empty( $settings['webmaster_email'] ) ) {
			$settings['webmaster_email'] = 'webmaster@example.org';
			update_option( HSC_BT_Settings::OPTION, $settings );
		}
		// Agency websites, shown next to the agency's name on the public home page.
		foreach ( array( 'Kitsap Rescue Mission' => 'https://www.kitsaprescuemission.org/', 'Coffee Oasis' => 'https://thecoffeeoasis.com/' ) as $name => $url ) {
			if ( ! get_term_meta( $agencies[ $name ], 'hsc_website', true ) ) {
				update_term_meta( $agencies[ $name ], 'hsc_website', $url );
			}
		}
		$areas = array();
		foreach ( array( 'Bremerton', 'Port Orchard', 'Poulsbo', 'Silverdale' ) as $name ) {
			$t               = term_exists( $name, 'hsc_area' ) ?: wp_insert_term( $name, 'hsc_area' );
			$areas[ $name ]  = (int) $t['term_id'];
		}
		$term = static function ( string $tax, string $name ): int {
			$t = term_exists( $name, $tax ) ?: wp_insert_term( $name, $tax );
			return (int) $t['term_id'];
		};

		$programs = array(
			array(
				// Kitsap Rescue Mission's building has pods: areas (like a wing or floor) that each hold
				// beds for one household type. Each pod is its own listing with its own referral list.
				'title'  => 'Men\'s pod',
				'agency' => 'Kitsap Rescue Mission',
				'area'   => 'Bremerton',
				'meta'   => array( 'phone' => '360-555-0101', 'address' => '100 Example St, Bremerton', 'hours' => 'Intake 9am to 3pm', 'requirements' => 'Photo ID if available. Background check at intake.', 'intake_notes' => 'Call the front desk before sending anyone.', 'staff_contacts' => "Intake coordinator: 360-555-0111, intake@example.org\nNight staff (after 5 PM): 360-555-0112", 'sober' => 1, 'autoclose_days' => 14, 'same_day' => 1, 'same_day_hours' => 'Every day until 9 PM' ),
				'beds'   => array(
					array( 'Lower bunk', 3, array( 'Single men' ), 'Bed', array( 'Lower bunk' ) ),
					array( 'Upper bunk', 5, array( 'Single men' ), 'Bed', array( 'Upper bunk' ) ),
					array( 'ADA bed', 1, array( 'Single men' ), 'Bed', array( 'ADA accessible', 'Lower bunk' ) ),
				),
				'verified' => '-2 hours',
			),
			array(
				'title'  => 'Women\'s pod',
				'agency' => 'Kitsap Rescue Mission',
				'area'   => 'Bremerton',
				'meta'   => array( 'phone' => '360-555-0101', 'address' => '100 Example St, Bremerton', 'hours' => 'Intake 9am to 3pm', 'requirements' => 'Photo ID if available. Background check at intake.', 'sober' => 1, 'accessible' => 1, 'autoclose_days' => 14 ),
				'beds'   => array(
					array( 'Single bed', 4, array( 'Single women' ), 'Bed', array() ),
				),
				'verified' => '-2 hours',
			),
			array(
				'title'  => 'Family pod',
				'agency' => 'Kitsap Rescue Mission',
				'area'   => 'Bremerton',
				'meta'   => array( 'phone' => '360-555-0102', 'address' => '100 Example St, Bremerton', 'hours' => 'Intake by appointment', 'requirements' => 'At least one child under 18.', 'pets' => 1, 'accessible' => 1, 'autoclose_days' => 0 ),
				'beds'   => array(
					// The shelter rearranges the family pod to fit a number of families; it enters how many
					// family rooms it can offer today. One family per room, up to 5 people.
					array( 'Family room', 1, array( 'Families with children' ), 'Family unit', array( 'Private family room' ), array( 'unit' => 'room', 'size' => 5 ) ),
				),
				'verified' => '-3 days',
			),
			array(
				'title'  => 'Women and Children\'s Shelter',
				'agency' => 'Demo Women\'s Agency',
				'area'   => 'Silverdale',
				'meta'   => array( 'phone' => '360-555-0104', 'hours' => 'Intake 10am to 4pm', 'requirements' => 'Single women, and women with children.', 'autoclose_days' => 30, 'same_day' => 1, 'same_day_hours' => 'Weekdays 9 AM to 5 PM' ),
				'beds'   => array(
					// Flexible rooms: each room can take a family, or be shared by single women.
					array(
						'Women\'s and family rooms',
						0,
						array( 'Single women', 'Families with children' ),
						'Room',
						array(),
						array(
							'unit'  => 'flex',
							'rooms' => array(
								array( 'key' => 'r1', 'name' => 'Room 1', 'size' => 4, 'ada' => 0, 'families' => 1, 'singles' => 1, 'state' => 'empty', 'spots' => 0 ),
								array( 'key' => 'r2', 'name' => 'Room 2', 'size' => 3, 'ada' => 0, 'families' => 1, 'singles' => 1, 'state' => 'singles', 'spots' => 2 ),
								array( 'key' => 'r3', 'name' => 'Room 3', 'size' => 5, 'ada' => 0, 'families' => 1, 'singles' => 0, 'state' => 'full', 'spots' => 0 ),
								array( 'key' => 'r4', 'name' => 'ADA room', 'size' => 3, 'ada' => 1, 'families' => 1, 'singles' => 1, 'state' => 'empty', 'spots' => 0 ),
							),
						),
					),
				),
				'verified' => '-1 hours',
			),
			array(
				'title'  => 'Youth Shelter',
				'agency' => 'Coffee Oasis',
				'area'   => 'Port Orchard',
				// Based on the real youth shelter's listing; contact details here are made up.
				'meta'   => array(
					'phone'           => '360-555-0103',
					'access'          => 'own', // Youth can call the shelter line directly.
					'hours'           => 'Shelter phone answered 9pm to 8am. Office 9am to 5pm, Monday to Friday.',
					'intake_times'    => 'New guests arrive between 9pm and 11pm.',
					'requirements'    => "Ages 16 to 20.\nBackground check; no active warrants.\nStaff must contact parents within 8 hours.\nNo sex offenders or assaultive behavior. Clean and sober.\nNo income requirement.",
					'intake_notes'    => 'Guests must leave by 8am. Case management is required. Limited accessibility: no elevator, bunk beds.',
					'length_of_stay'  => '28 days',
					'sober'           => 1,
					'accessible'      => 0,
					'hide_address'    => 1,
					'update_schedule' => 'weekly',
				),
				'beds'   => array(
					array( 'Youth bed (ages 16 to 20)', 0, array( 'Youth and young adults' ), 'Bed', array() ),
				),
				'verified' => '-20 days',
			),
		);

		foreach ( $programs as $def ) {
			$existing = self::find( $def['title'] );
			if ( $existing ) {
				$log[] = 'Skipped (exists): ' . $def['title'];
				continue;
			}
			$pid = wp_insert_post(
				array(
					'post_type'    => 'hsc_program',
					'post_status'  => 'publish',
					'post_title'   => $def['title'],
					'post_content' => 'Demo program for testing. Replace with the real description.',
				)
			);
			wp_set_object_terms( $pid, $agencies[ $def['agency'] ], 'hsc_agency' );
			wp_set_object_terms( $pid, $areas[ $def['area'] ], 'hsc_area' );
			update_post_meta( $pid, '_hsc_kind', 'beds' );
			update_post_meta( $pid, '_hsc_visibility', 'basic' );
			foreach ( $def['meta'] as $k => $v ) {
				update_post_meta( $pid, '_hsc_' . $k, $v );
			}
			update_post_meta( $pid, '_hsc_verified_at', strtotime( $def['verified'] ) );
			$order = 0;
			foreach ( $def['beds'] as $bed ) {
				$bid = wp_insert_post(
					array(
						'post_type'   => 'hsc_bed_group',
						'post_status' => 'publish',
						'post_title'  => $bed[0],
						'menu_order'  => $order++,
					)
				);
				update_post_meta( $bid, '_hsc_program_id', $pid );
				update_post_meta( $bid, '_hsc_open_count', $bed[1] );
				wp_set_object_terms( $bid, array_map( static fn( $n ) => $term( 'hsc_population', $n ), $bed[2] ), 'hsc_population' );
				wp_set_object_terms( $bid, $term( 'hsc_unit_type', $bed[3] ), 'hsc_unit_type' );
				wp_set_object_terms( $bid, array_map( static fn( $n ) => $term( 'hsc_bed_feature', $n ), $bed[4] ), 'hsc_bed_feature' );
				$how = $bed[5] ?? array();
				if ( ! empty( $how['unit'] ) ) {
					update_post_meta( $bid, '_hsc_count_unit', $how['unit'] );
				}
				if ( ! empty( $how['size'] ) ) {
					update_post_meta( $bid, '_hsc_room_size', $how['size'] );
				}
				if ( ! empty( $how['rooms'] ) ) {
					HSC_BT_Rooms::save_rooms( $bid, $how['rooms'] );
				}
			}
			$log[] = 'Program: ' . $def['title'];
		}

		// Drop-in programs for the public page. Starter text comes from the county's public
		// severe weather page (Dec 2026); HSC checks it each season.
		$dropins = array(
			array(
				'title'   => 'Salvation Army Drop-in Shelter',
				'agency'  => 'Salvation Army',
				'status'  => 'open',
				'message' => array(
					'open'   => 'Open tonight. Check in 7 pm to 8:45 pm.',
					'full'   => 'Full tonight. Call 211 for other shelters.',
					'closed' => 'Closed tonight. Call 211 for other shelters.',
				),
				'nights'  => 'Every night, November 1 to March 31.',
				'meta'    => array( 'address' => '832 6th St, Bremerton, WA 98337', 'phone' => '360-373-5550', 'hours' => 'Check in 7 pm to 8:45 pm. Doors close at 9 pm.' ),
				'content' => "Adults, couples and families. Pets are welcome. Youth only with their family.\n\nNo referral and no background check. You are asked for your name, birth date and a short form at check-in.\n\nPhone 360-373-5550 before 4 pm, or 360-649-6628 after 4 pm.",
			),
			array(
				'title'   => 'Severe Weather Shelters',
				'agency'  => 'Kitsap County Severe Weather Shelters',
				'status'  => 'closed',
				'message' => array(
					'open'   => 'Open tonight. See Nights open for which sites. Free ride: call G2G2 at 360-286-3100 before 8 pm.',
					'full'   => 'Full tonight. Call 211 for other shelters.',
					'closed' => 'Not open tonight. Text KITSAPSWS to 898211 to get a text when they open.',
				),
				'nights'  => '',
				'meta'    => array(
					'phone'    => '211',
					'hours'    => 'When open: Kingston 6:30 pm to 6:30 am; Silverdale and Port Orchard 6 pm to 7 am. Check in by 9 pm.',
					'info_url' => 'https://www.kitsap.gov/hs/Pages/HH-Severe-Weather-Shelters.aspx',
					// From the county page (Dec 2026).
					'sites'    => "Kingston, Village Green Community Center: 26159 Dulay Rd NE, Kingston, WA 98346\nSilverdale, Silverdale Community Church: 9982 Silverdale Way NW, Silverdale, WA 98383\nPort Orchard, Port Orchard United Methodist Church: 725 Kitsap St, Port Orchard, WA 98366",
				),
				'content' => "Three sites, open November 1 to March 31 on nights with freezing or severe weather: Kingston (Village Green Community Center, 26159 Dulay Rd NE), Silverdale (Silverdale Community Church, 9982 Silverdale Way NW) and Port Orchard (Port Orchard United Methodist Church, 725 Kitsap St).\n\nFree, for anyone who needs a safe, warm place for the night. No referral needed. Pets are not allowed; service animals are welcome.\n\nFree ride on open nights: call G2G2 at 360-286-3100 before 8 pm.",
			),
		);
		foreach ( $dropins as $d ) {
			if ( self::find( $d['title'] ) ) {
				continue;
			}
			$pid = wp_insert_post( array( 'post_type' => 'hsc_program', 'post_status' => 'publish', 'post_title' => $d['title'], 'post_content' => wpautop( $d['content'] ) ) );
			wp_set_object_terms( $pid, $agencies[ $d['agency'] ], 'hsc_agency' );
			update_post_meta( $pid, '_hsc_kind', 'dropin' );
			update_post_meta( $pid, '_hsc_visibility', 'public' );
			update_post_meta( $pid, '_hsc_dropin_status', $d['status'] );
			foreach ( HSC_BT_Fields::dropin_message_keys() as $st => $key ) {
				update_post_meta( $pid, '_hsc_' . $key, $d['message'][ $st ] );
			}
			update_post_meta( $pid, '_hsc_dropin_nights', $d['nights'] );
			foreach ( $d['meta'] as $k => $v ) {
				update_post_meta( $pid, '_hsc_' . $k, $v );
			}
			update_post_meta( $pid, '_hsc_verified_at', time() - HOUR_IN_SECONDS );
			$log[] = 'Drop-in: ' . $d['title'];
		}

		// Demo users.
		// Work phones are made up (555-01xx numbers are reserved for fiction).
		$users = array(
			array( 'shelter', 'Sam Shelter', 'hsc_shelter_staff', $agencies['Kitsap Rescue Mission'], '(360) 555-0111' ),
			array( 'oasis', 'Olivia Oasis', 'hsc_shelter_staff', $agencies['Coffee Oasis'], '(360) 555-0112' ),
			array( 'salvation', 'Sal Army', 'hsc_shelter_staff', $agencies['Salvation Army'], '(360) 555-0113' ),
			array( 'women', 'Wren Women\'s', 'hsc_shelter_staff', $agencies['Demo Women\'s Agency'], '(360) 555-0114' ),
			array( 'navigator', 'Nina Navigator', 'hsc_navigator', 0, '(360) 555-0142' ),
			array( 'outreach', 'Omar Outreach', 'hsc_outreach', 0, '(360) 555-0143' ),
			array( 'viewer', 'Val Viewer', 'hsc_viewer', 0, '' ),
			array( 'lead', 'Lee Lead', 'hsc_lead', 0, '(360) 555-0150' ),
		);
		foreach ( $users as $u ) {
			$existing = username_exists( $u[0] );
			if ( $existing ) {
				// Sites seeded before work phones existed get one too.
				if ( $u[4] && '' === HSC_BT_Data::staff_phone( (int) $existing ) ) {
					update_user_meta( (int) $existing, 'hsc_phone', $u[4] );
				}
				continue;
			}
			$id = wp_insert_user(
				array(
					'user_login'   => $u[0],
					'user_pass'    => self::PASSWORD,
					'user_email'   => $u[0] . '@example.org',
					'display_name' => $u[1],
					'role'         => $u[2],
				)
			);
			if ( ! is_wp_error( $id ) && $u[3] ) {
				update_user_meta( $id, 'hsc_agency_id', $u[3] );
			}
			if ( ! is_wp_error( $id ) && $u[4] ) {
				update_user_meta( $id, 'hsc_phone', $u[4] );
			}
			$log[] = 'User: ' . $u[0] . ' (' . $u[2] . ')';
		}
		return $log;
	}
}
