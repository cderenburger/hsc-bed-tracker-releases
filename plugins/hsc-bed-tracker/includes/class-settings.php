<?php
/**
 * Plugin settings, stored in one option.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Settings {

	public const OPTION = 'hsc_bt_settings';

	public static function defaults(): array {
		return array(
			'hold_flag_days'  => 2,   // Business days a hold can sit with no intake scheduled before it is flagged.
			'retention_days'  => 90,  // Closed referrals are deleted after this many days.
			'stale_emails'    => 1,   // Email shelter staff (and HSC) when a count turns red.
			'hsc_email'       => '',  // HSC inbox copied on red-count reminders.
			'board_refresh'   => 60,  // Seconds between bed board refreshes.
			'default_autoclose' => 14, // Default auto-close days for new referral lists.
			// HSC's own contact details, shown to the public for shelters that take referrals through
			// HSC. From the County's Housing, Shelter, and Community Resources page (reviewed Nov 2026).
			'hsc_contact'     => "Bremerton (Kitsap Community Resources): 1201 Park Ave., Bremerton. 360-473-2035. Monday to Friday, 8:30 to 10:30 a.m. and 12:30 to 3 p.m.\n"
				. "Port Orchard (Kitsap Community Resources): 3200 SE Rainshadow Court, Port Orchard. 360-473-2146. Monday to Thursday, 8:30 to 10:30 a.m. and 12:30 to 3 p.m. Friday, 8:30 to 10:30 a.m.\n"
				. "Poulsbo (North Kitsap Fishline): 19705 Viking Ave. NW, Poulsbo. 360-932-9889. Monday, Wednesday and Thursday, 8:30 to 10:30 a.m. and 12:30 to 3 p.m.\n"
				. "Bainbridge Island (Helpline House): 282 Knechtel Way, Bainbridge Island. 206-842-7621. Tuesday, 10:30 a.m. to 2:30 p.m., walk-in or by appointment.\n"
				. 'More about HSC: https://www.kcr.org/housing/',
			// Footer (Cory, Dec 9): who to write to about the website, and the copyright holder
			// (blank = the site title).
			'webmaster_email' => '',
			// HSC's email for the public (Contact page, Accessibility page). Cory, Dec 9.
			'hsc_public_email' => 'hsc@kcr.org',
			'copyright'       => 'Housing Solutions Center of Kitsap County',
			// Footer link to KCR's community resources (Cory, Dec 9). Blank URL hides it.
			'resources_url'   => 'https://sites.google.com/view/southkitsapresources/',
			'resources_name'  => 'Online Kitsap Resource Guide',
			'resources_by'    => 'Kitsap Community Resources', // Footer: the link, then "maintained by" this.
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();
		$out['hold_flag_days']    = max( 1, min( 30, absint( $input['hold_flag_days'] ?? 2 ) ) );
		$out['retention_days']    = max( 7, min( 3650, absint( $input['retention_days'] ?? 90 ) ) );
		$out['stale_emails']      = empty( $input['stale_emails'] ) ? 0 : 1;
		$out['hsc_email']         = sanitize_email( $input['hsc_email'] ?? '' );
		$out['board_refresh']     = max( 30, min( 600, absint( $input['board_refresh'] ?? 60 ) ) );
		$out['default_autoclose'] = min( 365, absint( $input['default_autoclose'] ?? 14 ) );
		$contact                  = trim( mb_substr( sanitize_textarea_field( (string) ( $input['hsc_contact'] ?? '' ) ), 0, 3000 ) );
		$out['hsc_contact']       = '' !== $contact ? $contact : $out['hsc_contact'];
		$out['webmaster_email']   = sanitize_email( $input['webmaster_email'] ?? '' );
		$out['hsc_public_email']  = sanitize_email( $input['hsc_public_email'] ?? '' );
		$url                      = esc_url_raw( trim( (string) ( $input['resources_url'] ?? '' ) ), array( 'http', 'https' ) );
		$out['resources_url']     = HSC_BT_Data::is_web_address( $url ) ? $url : '';
		$name                     = trim( mb_substr( sanitize_text_field( (string) ( $input['resources_name'] ?? '' ) ), 0, 120 ) );
		$out['resources_name']    = '' !== $name ? $name : $out['resources_name'];
		$out['resources_by']      = trim( mb_substr( sanitize_text_field( (string) ( $input['resources_by'] ?? '' ) ), 0, 120 ) );
		$out['copyright']         = trim( mb_substr( sanitize_text_field( (string) ( $input['copyright'] ?? '' ) ), 0, 120 ) );
		return $out;
	}

	/** Copyright holder for the footer: the setting, else the site title. */
	public static function copyright_holder(): string {
		$holder = (string) self::get( 'copyright' );
		return '' !== $holder ? $holder : html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
	}
}
