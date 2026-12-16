<?php
/**
 * Roles and capabilities.
 *
 * Roles:
 * - Shelter staff  (hsc_shelter_staff): update their own agency's counts, details and referral lists.
 * - Navigator      (hsc_navigator):     see every bed, place holds, add to any referral list.
 * - Outreach       (hsc_outreach):      everything a navigator can, plus "Placed today by outreach"
 *                                       (take an Open bed at once for someone going to shelter now).
 * - HSC lead       (hsc_lead):          everything a navigator can, plus edit any program and referral.
 * - Viewer         (hsc_viewer):        read-only, for case workers: see the bed board, drop-in status and
 *                                       program pages. No referral lists, holds or updates, and no staff
 *                                       contacts, intake notes or phones of shelters reached through HSC.
 * - Administrator  (administrator):     everything, plus settings and users.
 * - Landlord       (hsc_landlord):      reserved for Phase 3 rental listings; can only log in for now.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Roles {

	/** Capabilities for editing programs and bed groups in wp-admin. */
	public static function content_caps(): array {
		$caps = array();
		foreach ( array( 'hsc_program', 'hsc_bed_group' ) as $type ) {
			$plural = $type . 's';
			$caps   = array_merge(
				$caps,
				array(
					"edit_{$plural}",
					"edit_others_{$plural}",
					"edit_published_{$plural}",
					"edit_private_{$plural}",
					"publish_{$plural}",
					"read_private_{$plural}",
					"delete_{$plural}",
					"delete_others_{$plural}",
					"delete_published_{$plural}",
					"delete_private_{$plural}",
				)
			);
		}
		$caps[] = 'manage_hsc_terms';
		return $caps;
	}

	public static function role_caps(): array {
		$staff_base = array(
			'read'            => true,
			'hsc_view_board'  => true,
			// Staff phone numbers, intake notes, HMIS IDs and notes: everyone but Viewers.
			'hsc_see_private' => true,
		);

		$navigator = $staff_base + array(
			'hsc_place_holds'         => true,
			'hsc_view_all_referrals'  => true,
		);

		// Outreach staff work in the field: the same as navigators, plus same-day placements.
		$outreach = $navigator + array(
			'hsc_same_day' => true,
		);

		$lead = $outreach + array(
			'hsc_manage_all' => true,
			'upload_files'   => true,
		);
		foreach ( self::content_caps() as $cap ) {
			$lead[ $cap ] = true;
		}

		return array(
			'hsc_shelter_staff' => array(
				'label' => __( 'Shelter staff', 'hsc-bed-tracker' ),
				'caps'  => $staff_base + array( 'hsc_update_counts' => true ),
			),
			'hsc_navigator'     => array(
				'label' => __( 'Navigator', 'hsc-bed-tracker' ),
				'caps'  => $navigator,
			),
			'hsc_outreach'      => array(
				'label' => __( 'Outreach', 'hsc-bed-tracker' ),
				'caps'  => $outreach,
			),
			'hsc_viewer'        => array(
				'label' => __( 'Viewer', 'hsc-bed-tracker' ),
				// No referral lists for Viewers (Cory, Dec 8): bed board, drop-in status, program pages.
				'caps'  => array(
					'read'           => true,
					'hsc_view_board' => true,
				),
			),
			'hsc_lead'          => array(
				'label' => __( 'HSC lead', 'hsc-bed-tracker' ),
				'caps'  => $lead,
			),
			'hsc_landlord'      => array(
				'label' => __( 'Landlord (Phase 3)', 'hsc-bed-tracker' ),
				'caps'  => array( 'read' => true ),
			),
		);
	}

	/** Create or refresh roles. Safe to run more than once. */
	public static function install(): void {
		foreach ( self::role_caps() as $slug => $role ) {
			remove_role( $slug );
			add_role( $slug, $role['label'], $role['caps'] );
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$all = array_merge(
				array( 'hsc_view_board', 'hsc_see_private', 'hsc_place_holds', 'hsc_view_all_referrals', 'hsc_same_day', 'hsc_manage_all', 'hsc_manage_settings' ),
				self::content_caps()
			);
			foreach ( $all as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	public static function uninstall(): void {
		foreach ( array_keys( self::role_caps() ) as $slug ) {
			remove_role( $slug );
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_merge( array( 'hsc_view_board', 'hsc_see_private', 'hsc_place_holds', 'hsc_view_all_referrals', 'hsc_same_day', 'hsc_manage_all', 'hsc_manage_settings' ), self::content_caps() ) as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
	}
}
