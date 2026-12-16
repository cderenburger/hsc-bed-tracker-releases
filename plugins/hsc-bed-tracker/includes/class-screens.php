<?php
/**
 * Front-end screens, placed on pages with shortcodes:
 *   [hsc_staff_home] [hsc_bed_board] [hsc_update_today] [hsc_referrals] [hsc_my_referrals]
 *   [hsc_all_referrals] [hsc_hold_form] [hsc_public_status]
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Screens {

	public static function init(): void {
		add_shortcode( 'hsc_staff_home', array( __CLASS__, 'staff_home' ) );
		add_shortcode( 'hsc_bed_board', array( __CLASS__, 'bed_board' ) );
		add_shortcode( 'hsc_update_today', array( __CLASS__, 'update_today' ) );
		add_shortcode( 'hsc_referrals', array( __CLASS__, 'referrals' ) );
		add_shortcode( 'hsc_my_referrals', array( __CLASS__, 'my_referrals' ) );
		add_shortcode( 'hsc_all_referrals', array( __CLASS__, 'all_referrals' ) );
		add_shortcode( 'hsc_hold_form', array( __CLASS__, 'hold_form' ) );
		add_shortcode( 'hsc_public_status', array( __CLASS__, 'public_status' ) );
		add_shortcode( 'hsc_contact', array( __CLASS__, 'contact_page' ) );
		add_shortcode( 'hsc_help_contact', array( __CLASS__, 'help_contact' ) );
		add_filter( 'the_content', array( __CLASS__, 'program_profile' ), 20 );
		add_filter( 'the_title', array( __CLASS__, 'hold_page_title' ), 10, 2 );
		add_filter(
			'document_title_parts',
			static function ( $parts ) {
				if ( is_page() && isset( $parts['title'] ) ) {
					$parts['title'] = self::hold_page_title( $parts['title'], (int) get_queried_object_id() );
				}
				return $parts;
			}
		);
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** The hold page is also the "add a household" page: name it for what it is doing. */
	public static function hold_page_title( $title, $post_id = 0 ) {
		if ( is_admin() || ! $post_id || (int) $post_id !== HSC_BT_Install::page_id( 'hold' ) || ! empty( $_GET['bed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $title;
		}
		return __( 'Add a household', 'hsc-bed-tracker' );
	}

	public static function assets(): void {
		wp_enqueue_style( 'hsc-bed-tracker', HSC_BT_URL . 'assets/css/hsc.css', array(), HSC_BT_VERSION );
		if ( is_user_logged_in() ) {
			wp_enqueue_script( 'hsc-bed-tracker', HSC_BT_URL . 'assets/js/hsc.js', array(), HSC_BT_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
			wp_localize_script(
				'hsc-bed-tracker',
				'hscBT',
				array(
					'rest'    => esc_url_raw( rest_url( 'hsc/v1/board' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'refresh' => (int) HSC_BT_Settings::get( 'board_refresh' ),
					'i18n'    => array(
						'updated' => __( 'Bed board updated at %s.', 'hsc-bed-tracker' ),
						'pause'   => __( 'Pause auto-refresh', 'hsc-bed-tracker' ),
						'resume'  => __( 'Resume auto-refresh', 'hsc-bed-tracker' ),
						'failed'  => __( 'Could not refresh the bed board. Check your connection.', 'hsc-bed-tracker' ),
					),
				)
			);
		}
	}

	/* ---------- Shared bits ---------- */

	public static function denied( string $text = '' ): string {
		if ( ! is_user_logged_in() ) {
			return sprintf(
				'<p class="hsc-notice">%s <a href="%s">%s</a></p>',
				esc_html__( 'This page is for HSC and shelter staff.', 'hsc-bed-tracker' ),
				esc_url( wp_login_url( get_permalink() ) ),
				esc_html__( 'Log in', 'hsc-bed-tracker' )
			);
		}
		$out  = '<div class="hsc-notice hsc-notice--error hsc-denied">';
		$out .= '<p>' . esc_html( $text ?: __( 'Your account does not have access to this page. Ask an HSC administrator.', 'hsc-bed-tracker' ) ) . '</p>';
		$out .= '<p>' . esc_html__( 'Where to go instead:', 'hsc-bed-tracker' ) . '</p>' . self::start_links() . '</div>';
		return $out;
	}

	/**
	 * Links to the pages this account can use, for "no access" messages (Cory, Dec 9: after
	 * logging in as someone else, the old page said "no access" with nowhere to go).
	 */
	public static function start_links(): string {
		$links = array();
		$user  = wp_get_current_user();
		foreach ( array( 'staff', 'update', 'board', 'mine' ) as $key ) {
			if ( HSC_BT_Install::page_id( $key ) && HSC_BT_Access::user_can_page( $key, $user ) ) {
				$links[] = array( HSC_BT_Install::page_url( $key ), self::page_names()[ $key ] );
			}
		}
		$links[] = array( home_url( '/' ), __( 'Home page (shelter status)', 'hsc-bed-tracker' ) );
		$links[] = array( wp_logout_url( wp_login_url() ), __( 'Log out and log in as someone else', 'hsc-bed-tracker' ) );
		$out     = '<ul class="hsc-linklist">';
		foreach ( $links as $l ) {
			$out .= sprintf( '<li><a href="%s">%s</a></li>', esc_url( $l[0] ), esc_html( $l[1] ) );
		}
		return $out . '</ul>';
	}

	/** On-screen names of the staff pages. */
	private static function page_names(): array {
		return array(
			'staff'  => __( 'Staff home', 'hsc-bed-tracker' ),
			'update' => __( 'Update today', 'hsc-bed-tracker' ),
			'board'  => __( 'Bed board', 'hsc-bed-tracker' ),
			'mine'   => __( 'My referrals', 'hsc-bed-tracker' ),
		);
	}

	public static function staff_nav( string $current ): string {
		$links = array();
		if ( current_user_can( 'hsc_view_board' ) ) {
			$links['board'] = __( 'Bed board', 'hsc-bed-tracker' );
		}
		if ( current_user_can( 'hsc_update_counts' ) || current_user_can( 'hsc_manage_all' ) ) {
			$links['update'] = __( 'Update today', 'hsc-bed-tracker' );
			$links['beds']   = __( 'Beds and rooms', 'hsc-bed-tracker' );
		}
		$urls = array();
		if ( current_user_can( 'hsc_place_holds' ) ) {
			$links['mine'] = __( 'My referrals', 'hsc-bed-tracker' );
		}
		// Every open referral from everyone: never for Viewers (Cory, Dec 9).
		if ( current_user_can( 'hsc_view_all_referrals' ) && ! HSC_BT_Access::is_viewer() ) {
			$links['all'] = __( 'All referrals', 'hsc-bed-tracker' );
		}
		if ( current_user_can( 'hsc_view_board' ) && ! HSC_BT_Access::is_viewer() ) {
			list( $links['referrals'], $urls['referrals'] ) = self::referral_lists_link();
		}
		if ( current_user_can( 'hsc_view_board' ) ) {
			// The public drop-in and severe weather page, so staff never have to log out to see it.
			$links['status'] = __( 'Drop-in status', 'hsc-bed-tracker' );
		}
		$out = '<nav class="hsc-staffnav" aria-label="' . esc_attr__( 'Staff tools', 'hsc-bed-tracker' ) . '"><ul>';
		foreach ( $links as $key => $label ) {
			$aria = $key === $current ? ' aria-current="page"' : '';
			$out .= sprintf( '<li><a href="%s"%s>%s</a></li>', esc_url( $urls[ $key ] ?? HSC_BT_Install::page_url( $key ) ), $aria, esc_html( $label ) );
		}
		/*
		 * Log out in the staff menu, for themes without one in their header.
		 * The HSC theme turns it off: its header already has Log out (Cory, Dec 8).
		 */
		if ( apply_filters( 'hsc_bt_staffnav_logout', true ) ) {
			$out .= sprintf( '<li><a href="%s">%s</a></li>', esc_url( wp_logout_url( home_url( '/' ) ) ), esc_html__( 'Log out', 'hsc-bed-tracker' ) );
		}
		$out .= '</ul></nav>';
		return $out . HSC_BT_Actions::notice();
	}

	/**
	 * "Go to a shelter" links when a screen lists three or more shelters (HSC leads see them all).
	 *
	 * @param WP_Post[] $programs Programs on the screen, in order.
	 * @param string    $prefix   Card id prefix, for example "program-".
	 */
	/** Small heading line above a program name with its shelter (agency) name, for example "KITSAP RESCUE MISSION". */
	public static function shelter_kicker( int $program_id ): string {
		$shelter = HSC_BT_Data::shelter_name( $program_id );
		return '<span class="hsc-shelter-head__kicker">' . esc_html( '' !== $shelter ? $shelter : __( 'Shelter', 'hsc-bed-tracker' ) ) . '<span class="screen-reader-text">:</span></span> ';
	}

	public static function jump_list( array $programs, string $prefix ): string {
		if ( count( $programs ) < 3 ) {
			return '';
		}
		$out = '<nav class="hsc-jump" aria-label="' . esc_attr__( 'Go to a shelter', 'hsc-bed-tracker' ) . '"><p class="hsc-jump__label">' . esc_html__( 'Go to a shelter:', 'hsc-bed-tracker' ) . '</p><ul>';
		foreach ( $programs as $p ) {
			$out .= '<li><a href="#' . esc_attr( $prefix . (int) $p->ID ) . '">' . esc_html( HSC_BT_Data::program_label( $p ) ) . '</a></li>';
		}
		return $out . '</ul></nav>';
	}

	/**
	 * Label and URL for the referral lists link. Navigators and HSC see every shelter's list
	 * ("Shelter lists"); shelter staff with one program go straight to it ("Referral list").
	 *
	 * @return array{0:string,1:string}
	 */
	private static function referral_lists_link(): array {
		if ( current_user_can( 'hsc_view_all_referrals' ) ) {
			return array( __( 'Shelter lists', 'hsc-bed-tracker' ), HSC_BT_Install::page_url( 'referrals' ) );
		}
		$mine = array_values( array_filter( HSC_BT_Data::my_programs(), static fn( $p ) => ! HSC_BT_Data::is_dropin( $p->ID ) ) );
		if ( 1 === count( $mine ) ) {
			return array( __( 'Referral list', 'hsc-bed-tracker' ), HSC_BT_Install::page_url( 'referrals', array( 'program' => $mine[0]->ID ) ) );
		}
		return array( __( 'Referral lists', 'hsc-bed-tracker' ), HSC_BT_Install::page_url( 'referrals' ) );
	}

	/**
	 * @param bool $own On the shelter's own screens: plain labels ("Out of date"), without the
	 *                  "call to confirm" advice meant for navigators.
	 */
	public static function freshness_badge( int $program_id, bool $own = false ): string {
		$f     = HSC_BT_Data::freshness( $program_id );
		$label = $own && HSC_BT_Freshness::RED === $f['level'] ? __( 'Out of date', 'hsc-bed-tracker' ) : $f['label'];
		return sprintf(
			'<p class="hsc-fresh hsc-fresh--%1$s"><span class="hsc-badge hsc-badge--%1$s">%2$s</span> <span>%3$s</span></p>',
			esc_attr( $f['level'] ),
			esc_html( $label ),
			esc_html( $f['text'] )
		);
	}

	/**
	 * For the shelter: why its counts show as late or out of date, what navigators see, and how
	 * to fix it. Empty when the counts are up to date.
	 */
	public static function stale_explainer( int $program_id ): string {
		if ( ! HSC_BT_Data::needs_update( $program_id ) ) {
			return '';
		}
		$f    = HSC_BT_Data::freshness( $program_id );
		$when = $f['verified_at']
			/* translators: %s: time ago */
			? sprintf( __( 'Last confirmed %s ago.', 'hsc-bed-tracker' ), human_time_diff( $f['verified_at'], time() ) )
			: __( 'Never confirmed.', 'hsc-bed-tracker' );
		$what = HSC_BT_Freshness::AMBER === $f['level']
			? __( 'Navigators see an "Update late" badge on your numbers.', 'hsc-bed-tracker' )
			: __( 'Navigators see your numbers greyed out and are told to call you before sending anyone.', 'hsc-bed-tracker' );
		return '<p class="hsc-callout hsc-callout--stale">' . esc_html(
			sprintf(
				/* translators: 1: last confirmed, 2: what navigators see, 3: how often, e.g. "every weekday" */
				__( '%1$s %2$s Confirm your counts %3$s: press Save if a number changed, or No change if not. Either one fixes this right away.', 'hsc-bed-tracker' ),
				$when,
				$what,
				HSC_BT_Data::schedule_text( $program_id )
			)
		) . '</p>';
	}

	private static function program_badges( int $program_id ): string {
		$out = '';
		foreach ( HSC_BT_Beds::setting_labels() as $key => $label ) {
			if ( 'accessible' === $key ? HSC_BT_Data::is_accessible( $program_id ) : HSC_BT_Data::meta( $program_id, $key ) ) {
				$hours = 'same_day' === $key ? (string) HSC_BT_Data::meta( $program_id, 'same_day_hours' ) : '';
				$out  .= '<li class="hsc-tag">' . esc_html( $label . ( '' !== $hours ? ': ' . $hours : '' ) ) . '</li>';
			}
		}
		$area = HSC_BT_Data::term_list( $program_id, 'hsc_area' );
		if ( $area ) {
			$out .= '<li class="hsc-tag hsc-tag--plain">' . esc_html( $area ) . '</li>';
		}
		return $out ? '<ul class="hsc-tags" aria-label="' . esc_attr__( 'Program features', 'hsc-bed-tracker' ) . '">' . $out . '</ul>' : '';
	}

	public static function phone_link( string $phone ): string {
		if ( '' === $phone ) {
			return '';
		}
		$digits = preg_replace( '/[^0-9+]/', '', $phone );
		return sprintf( '<a href="tel:%s">%s</a>', esc_attr( $digits ), esc_html( $phone ) );
	}

	/** Escape a line of contact text and turn phone numbers, emails and web addresses into links. */
	public static function link_contacts( string $text ): string {
		$html = esc_html( $text );
		return (string) preg_replace_callback(
			'~(https?://[^\s<]+[^\s<.,;:)])|([A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})|(\(?\b\d{3}\)?[\-. ]\d{3}[\-. ]\d{4}\b)~',
			static function ( $m ) {
				if ( ! empty( $m[1] ) ) {
					return '<a href="' . esc_url( html_entity_decode( $m[1] ) ) . '">' . $m[1] . '</a>';
				}
				if ( ! empty( $m[2] ) ) {
					return '<a href="mailto:' . esc_attr( $m[2] ) . '">' . $m[2] . '</a>';
				}
				return '<a href="tel:' . esc_attr( preg_replace( '/[^0-9]/', '', $m[3] ) ) . '">' . $m[3] . '</a>';
			},
			$html
		);
	}

	/**
	 * A staff member's name, with their work phone and email as links so shelter staff can
	 * follow up. Contacts are left off for Viewers and on your own entries.
	 *
	 * @param WP_User $user Staff member.
	 * @param string  $role Optional word shown after the name, such as "outreach".
	 */
	public static function staff_person( WP_User $user, string $role = '' ): string {
		$out = '<span class="hsc-person__name">' . esc_html( $user->display_name ) . '</span>';
		if ( '' !== $role ) {
			$out .= ' (' . esc_html( $role ) . ')';
		}
		if ( HSC_BT_Access::is_viewer() || get_current_user_id() === (int) $user->ID ) {
			return $out;
		}
		$links = array();
		$phone = HSC_BT_Data::staff_phone( (int) $user->ID );
		if ( '' !== $phone ) {
			$digits  = preg_replace( '/[^0-9+]/', '', (string) preg_replace( '/\s*(#|ext|x).*$/i', '', $phone ) );
			$links[] = '<a href="tel:' . esc_attr( $digits ) . '">' . esc_html( $phone ) . '</a>';
		}
		if ( is_email( $user->user_email ) ) {
			$links[] = '<a href="mailto:' . esc_attr( $user->user_email ) . '">' . esc_html( $user->user_email ) . '</a>';
		}
		if ( $links ) {
			$out .= '<span class="hsc-person__contacts">' . implode( '', $links ) . '</span>';
		}
		return $out;
	}

	/** Staff contacts as a list, for navigators, outreach and HSC leads only ('' for anyone else). */
	public static function staff_contacts_list( int $program_id ): string {
		$lines = HSC_BT_Data::staff_contacts( $program_id );
		if ( ! $lines ) {
			return '';
		}
		$out = '<ul class="hsc-contacts">';
		foreach ( $lines as $line ) {
			$out .= '<li>' . self::link_contacts( $line ) . '</li>';
		}
		return $out . '</ul>';
	}

	/**
	 * HSC's contact details for the public (shelters that take referrals through HSC).
	 *
	 * @param string $level Heading level for the block title.
	 */
	public static function hsc_contact_block( string $level = 'h2' ): string {
		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) HSC_BT_Settings::get( 'hsc_contact' ) ) ) ) );
		$sub   = 'h2' === $level ? 'h3' : 'h4';
		$out   = '<section class="hsc-hsc-contact" id="hsc-contact" aria-labelledby="hsc-contact-title">';
		$out  .= '<' . $level . ' id="hsc-contact-title">' . esc_html__( 'Housing Solutions Center (HSC)', 'hsc-bed-tracker' ) . '</' . $level . '>';
		$out  .= '<p>' . esc_html__( 'The Housing Solutions Center is the way in to shelter and housing help in Kitsap County. Visit or call any location to be referred. Services are free.', 'hsc-bed-tracker' ) . '</p>';
		$email = (string) HSC_BT_Settings::get( 'hsc_public_email' );
		if ( '' !== $email ) {
			$lines[] = __( 'Email:', 'hsc-bed-tracker' ) . ' ' . $email;
		}
		// Each location becomes a box (Cory, Dec 9: the list read as a wall of text). The setting
		// stays one plain line per location, so it is still easy to edit.
		$cards = '';
		$other = '';
		foreach ( $lines as $line ) {
			$loc = self::parse_location( $line );
			if ( $loc ) {
				$cards .= '<li class="hsc-card hsc-location"><' . $sub . ' class="hsc-card__title">' . esc_html( $loc['place'] ) . '</' . $sub . '>';
				if ( '' !== $loc['org'] ) {
					$cards .= '<p class="hsc-card__agency">' . esc_html( $loc['org'] ) . '</p>';
				}
				$cards .= '<dl class="hsc-summary">';
				if ( '' !== $loc['address'] ) {
					$cards .= '<dt>' . esc_html__( 'Address', 'hsc-bed-tracker' ) . '</dt><dd><a href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $loc['address'] ) ) . '">' . esc_html( $loc['address'] ) . '</a></dd>';
				}
				$cards .= '<dt>' . esc_html__( 'Phone', 'hsc-bed-tracker' ) . '</dt><dd>' . self::phone_link( $loc['phone'] ) . '</dd>';
				if ( $loc['hours'] ) {
					$cards .= '<dt>' . esc_html__( 'Hours', 'hsc-bed-tracker' ) . '</dt><dd>' . implode( '<br>', array_map( 'esc_html', $loc['hours'] ) ) . '</dd>';
				}
				$cards .= '</dl></li>';
			} elseif ( preg_match( '/^([^:\/]{1,40}):\s*(.+)$/', $line, $m ) ) {
				$other .= '<dt>' . esc_html( $m[1] ) . '</dt><dd>' . self::link_contacts( $m[2] ) . '</dd>';
			} else {
				$other .= '<dt class="screen-reader-text">' . esc_html__( 'Note', 'hsc-bed-tracker' ) . '</dt><dd>' . self::link_contacts( $line ) . '</dd>';
			}
		}
		if ( $cards ) {
			$out .= '<ul class="hsc-locations">' . $cards . '</ul>';
		}
		if ( $other ) {
			$out .= '<dl class="hsc-summary hsc-contact-more">' . $other . '</dl>';
		}
		return $out . '</section>';
	}

	/**
	 * One line of the HSC contact setting, "Town (Agency): address. phone. hours", split into
	 * parts; null when the line has no phone number (for example "Email: hsc@kcr.org").
	 *
	 * @return array{place:string,org:string,address:string,phone:string,hours:string[]}|null
	 */
	public static function parse_location( string $line ): ?array {
		if ( ! preg_match( '/^([^:]{1,80}):\s*(.*)$/', $line, $m )
			|| ! preg_match( '/\(?\b\d{3}\)?[\-. ]\d{3}[\-. ]\d{4}\b/', $m[2], $ph, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$place = trim( $m[1] );
		$org   = '';
		if ( preg_match( '/^(.*?)\s*\((.+)\)$/', $place, $pm ) ) {
			$place = $pm[1];
			$org   = $pm[2];
		}
		$address = trim( substr( $m[2], 0, $ph[0][1] ), " .,;\t" );
		$hours   = trim( substr( $m[2], $ph[0][1] + strlen( $ph[0][0] ) ), " ,;\t" );
		$hours   = ltrim( $hours, '. ' );
		// "... 3 p.m. Friday, 8:30 to 10:30 a.m." reads better as one line per group of days.
		$hours = '' === $hours ? array() : preg_split( '/(?<=\.)\s+(?=[A-Z])/', $hours );
		return array(
			'place'   => $place,
			'org'     => $org,
			'address' => $address,
			'phone'   => $ph[0][0],
			'hours'   => $hours,
		);
	}

	/** The Contact page: HSC's locations, phone numbers and hours, and the webmaster. */
	public static function contact_page(): string {
		$out  = '<div class="hsc-app hsc-public">';
		$out .= self::hsc_contact_block( 'h2' );
		$email = (string) HSC_BT_Settings::get( 'webmaster_email' );
		if ( '' !== $email ) {
			$out .= '<h2>' . esc_html__( 'Problems with this website', 'hsc-bed-tracker' ) . '</h2>';
			$out .= sprintf(
				'<p>%1$s <a href="mailto:%2$s">%3$s</a></p>',
				esc_html__( 'Something not working, or a shelter listed wrong? Email the webmaster:', 'hsc-bed-tracker' ),
				antispambot( $email ), // sanitize_email() on save: only safe characters.
				antispambot( $email )
			);
		}
		return $out . '</div>';
	}

	/** How to reach a person about the website: the webmaster, and HSC (Accessibility page). */
	public static function help_contact(): string {
		$items = array();
		$email = (string) HSC_BT_Settings::get( 'webmaster_email' );
		if ( '' !== $email ) {
			$items[] = sprintf( '%1$s <a href="mailto:%2$s">%2$s</a>', esc_html__( 'Email the webmaster:', 'hsc-bed-tracker' ), antispambot( $email ) );
		}
		$hsc = (string) HSC_BT_Settings::get( 'hsc_public_email' );
		if ( '' !== $hsc ) {
			$items[] = sprintf( '%1$s <a href="mailto:%2$s">%2$s</a>', esc_html__( 'Email the Housing Solutions Center:', 'hsc-bed-tracker' ), antispambot( $hsc ) );
		}
		if ( HSC_BT_Install::page_id( 'contact' ) ) {
			$items[] = sprintf( '%1$s <a href="%2$s">%3$s</a>', esc_html__( 'Call or visit the Housing Solutions Center:', 'hsc-bed-tracker' ), esc_url( HSC_BT_Install::page_url( 'contact' ) ), esc_html__( 'locations, phone numbers and hours', 'hsc-bed-tracker' ) );
		}
		return $items ? '<ul><li>' . implode( '</li><li>', $items ) . '</li></ul>' : '';
	}

	/** One line linking to the Contact page (or HSC's details in full when that page is missing). */
	public static function contact_link_line(): string {
		if ( ! HSC_BT_Install::page_id( 'contact' ) ) {
			return self::hsc_contact_block( 'h3' );
		}
		return sprintf(
			'<p class="hsc-contact-link"><a href="%s">%s</a></p>',
			esc_url( HSC_BT_Install::page_url( 'contact' ) ),
			esc_html__( 'Contact HSC: locations, phone numbers and hours', 'hsc-bed-tracker' )
		);
	}

	public static function action_url(): string {
		return esc_url( admin_url( 'admin-post.php' ) );
	}

	private static function terms_select( string $tax, string $name, string $label, int $current ): string {
		$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return '';
		}
		$id  = 'hsc-filter-' . $name;
		$out = sprintf( '<div class="hsc-field"><label for="%s">%s</label><select id="%s" name="%s"><option value="">%s</option>', esc_attr( $id ), esc_html( $label ), esc_attr( $id ), esc_attr( $name ), esc_html__( 'Any', 'hsc-bed-tracker' ) );
		foreach ( $terms as $t ) {
			$out .= sprintf( '<option value="%d"%s>%s</option>', (int) $t->term_id, selected( $current, (int) $t->term_id, false ), esc_html( $t->name ) );
		}
		return $out . '</select></div>';
	}

	/* ---------- Staff home ---------- */

	public static function staff_home(): string {
		if ( ! HSC_BT_Access::is_staff() ) {
			return self::denied();
		}
		$user  = wp_get_current_user();
		$out   = self::staff_nav( 'staff' );
		/* translators: %s: user's name */
		$out  .= '<p class="hsc-lead">' . esc_html( sprintf( __( 'Hello, %s.', 'hsc-bed-tracker' ), $user->display_name ) ) . '</p>';
		$out  .= '<div class="hsc-grid">';

		if ( current_user_can( 'hsc_update_counts' ) || current_user_can( 'hsc_manage_all' ) ) {
			$mine  = HSC_BT_Data::my_programs();
			$stale = array();
			foreach ( $mine as $p ) {
				if ( HSC_BT_Data::needs_update( $p->ID ) ) {
					$f       = HSC_BT_Data::freshness( $p->ID );
					$stale[] = sprintf(
						/* translators: 1: program, 2: e.g. "Out of date", 3: e.g. "Confirmed 3 weeks ago" */
						__( '%1$s: %2$s (%3$s)', 'hsc-bed-tracker' ),
						html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
						HSC_BT_Freshness::RED === $f['level'] ? __( 'out of date, navigators are told to call you', 'hsc-bed-tracker' ) : ( HSC_BT_Freshness::AMBER === $f['level'] ? __( 'update late', 'hsc-bed-tracker' ) : __( 'never confirmed', 'hsc-bed-tracker' ) ),
						lcfirst( $f['text'] )
					);
				}
			}
			$out .= self::home_tile(
				HSC_BT_Install::page_url( 'update' ),
				__( 'Update today', 'hsc-bed-tracker' ),
				$stale
					/* translators: %s: programs and their state */
					? sprintf( _n( 'Needs today\'s update: %s.', 'Need today\'s update: %s.', count( $stale ), 'hsc-bed-tracker' ), implode( '; ', $stale ) )
					: __( 'Your counts are up to date.', 'hsc-bed-tracker' ),
				(bool) $stale
			);
			$out .= self::home_tile( HSC_BT_Install::page_url( 'beds' ), __( 'Beds and rooms', 'hsc-bed-tracker' ), __( 'Add or change your bed types and rooms.', 'hsc-bed-tracker' ) );
		}
		$out .= self::home_tile( HSC_BT_Install::page_url( 'board' ), __( 'Bed board', 'hsc-bed-tracker' ), current_user_can( 'hsc_place_holds' ) ? __( 'Find an open bed and place a hold.', 'hsc-bed-tracker' ) : __( 'See open beds at every shelter.', 'hsc-bed-tracker' ) );
		$out .= self::home_tile( HSC_BT_Install::page_url( 'status' ), __( 'Drop-in status', 'hsc-bed-tracker' ), self::dropin_line() ?: __( 'Drop-in and severe weather shelters, as the public sees them.', 'hsc-bed-tracker' ) );
		if ( current_user_can( 'hsc_place_holds' ) ) {
			$open      = HSC_BT_Referrals::for_creator( get_current_user_id() );
			$attention = count( array_filter( $open, static fn( $r ) => (bool) HSC_BT_Referrals::attention_reasons( $r ) ) );
			$text      = $open
				/* translators: %d: households */
				? sprintf( _n( '%d household you referred.', '%d households you referred.', count( $open ), 'hsc-bed-tracker' ), count( $open ) )
				: __( 'Households you referred, across all shelters.', 'hsc-bed-tracker' );
			if ( $attention ) {
				/* translators: %d: households */
				$text .= ' ' . sprintf( _n( '%d needs attention.', '%d need attention.', $attention, 'hsc-bed-tracker' ), $attention );
			}
			$ids = count( HSC_BT_Referrals::hmis_to_follow( get_current_user_id() ) );
			if ( $ids ) {
				/* translators: %d: households */
				$text .= ' ' . sprintf( _n( '%d HMIS ID to add.', '%d HMIS IDs to add.', $ids, 'hsc-bed-tracker' ), $ids );
			}
			$out .= self::home_tile( HSC_BT_Install::page_url( 'mine' ), __( 'My referrals', 'hsc-bed-tracker' ), $text, (bool) $ids );
		}
		if ( current_user_can( 'hsc_view_all_referrals' ) && ! HSC_BT_Access::is_viewer() ) {
			$n    = array_sum( HSC_BT_Referrals::open_counts() );
			$out .= self::home_tile(
				HSC_BT_Install::page_url( 'all' ),
				__( 'All referrals', 'hsc-bed-tracker' ),
				/* translators: %d: households */
				sprintf( _n( '%d household open at all shelters, from everyone.', '%d households open at all shelters, from everyone.', $n, 'hsc-bed-tracker' ), $n )
			);
		}
		// Viewers (read-only case workers) get no referral lists at all (Cory, Dec 8).
		if ( ! HSC_BT_Access::is_viewer() ) {
			list( $label, $url ) = self::referral_lists_link();
			$out .= self::home_tile(
				$url,
				$label,
				current_user_can( 'hsc_view_all_referrals' )
					? __( 'Each shelter\'s waiting list, in the shelter\'s order.', 'hsc-bed-tracker' )
					: __( 'Holds, intake stages and waiting households.', 'hsc-bed-tracker' )
			);
		}
		if ( current_user_can( 'hsc_manage_all' ) ) {
			$out .= self::home_tile( admin_url( 'edit.php?post_type=hsc_program' ), __( 'Manage programs', 'hsc-bed-tracker' ), __( 'Add programs, bed types and agencies (opens the admin area).', 'hsc-bed-tracker' ) );
		}
		$out .= self::home_tile( admin_url( 'profile.php' ), __( 'My account', 'hsc-bed-tracker' ), __( 'Change your password, add your work phone or set up two-step login.', 'hsc-bed-tracker' ) );
		$out .= '</div>';
		return '<div class="hsc-app">' . $out . '</div>';
	}

	private static function home_tile( string $url, string $title, string $text, bool $alert = false ): string {
		return sprintf( '<a class="hsc-tile%s" href="%s"><span class="hsc-tile__title">%s</span><span class="hsc-tile__text">%s</span></a>', $alert ? ' hsc-tile--alert' : '', esc_url( $url ), esc_html( $title ), esc_html( $text ) );
	}

	/* ---------- Update today ---------- */

	public static function update_today(): string {
		if ( ! current_user_can( 'hsc_update_counts' ) && ! current_user_can( 'hsc_manage_all' ) ) {
			return self::denied( __( 'Only shelter staff can update counts. Ask an HSC administrator to set your role and agency.', 'hsc-bed-tracker' ) );
		}
		$programs = HSC_BT_Data::my_programs();
		$out      = self::staff_nav( 'update' );

		if ( ! $programs ) {
			return '<div class="hsc-app">' . $out . self::denied( __( 'Your account is not linked to an agency yet, or your agency has no programs. Ask an HSC administrator.', 'hsc-bed-tracker' ) ) . '</div>';
		}

		$out .= '<p class="hsc-lead">' . esc_html__( 'Check each number, then press Save. If nothing changed, press "No change" so navigators know the count is current.', 'hsc-bed-tracker' ) . '</p>';
		$open = HSC_BT_Referrals::open_counts();

		// Several programs to confirm: one tap for all of them, at the top. Only for shelter staff
		// confirming their own shelter; an HSC lead sees every shelter and confirms each one on its card.
		$late = array_filter( $programs, static fn( $p ) => HSC_BT_Data::can_edit_program( $p->ID ) && HSC_BT_Data::needs_update( $p->ID ) );
		if ( count( $late ) > 1 && ! current_user_can( 'hsc_manage_all' ) ) {
			ob_start();
			?>
			<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form hsc-confirm-all">
				<?php HSC_BT_Actions::form_fields( 'hsc_no_change_all' ); ?>
				<button type="submit" class="hsc-btn hsc-btn--primary hsc-btn--wide">
					<?php
					/* translators: %d: number of programs */
					echo esc_html( sprintf( _n( 'No change: confirm all %d program', 'No change: confirm all %d programs', count( $late ), 'hsc-bed-tracker' ), count( $late ) ) );
					?>
				</button>
				<p class="hsc-help">
					<?php
					/* translators: %s: program names */
					echo esc_html( sprintf( __( 'For: %s. If a number changed, update it in that program below instead.', 'hsc-bed-tracker' ), implode( ', ', array_map( static fn( $p ) => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ), $late ) ) ) );
					?>
				</p>
			</form>
			<?php
			$out .= (string) ob_get_clean();
		}

		$out .= self::jump_list( $programs, 'program-' );
		foreach ( $programs as $p ) {
			$out .= self::update_card( $p, (int) ( $open[ $p->ID ] ?? 0 ) );
		}
		return '<div class="hsc-app">' . $out . '</div>';
	}

	private static function update_card( WP_Post $p, int $open_referrals ): string {
		$pid      = $p->ID;
		$title_id = 'program-' . $pid . '-title';
		ob_start();
		?>
		<section class="hsc-card" id="program-<?php echo (int) $pid; ?>" aria-labelledby="<?php echo esc_attr( $title_id ); ?>">
			<h2 id="<?php echo esc_attr( $title_id ); ?>" class="hsc-shelter-head"><?php echo self::shelter_kicker( $pid ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo esc_html( get_the_title( $p ) ); ?></h2>
			<?php echo self::freshness_badge( $pid, true ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php echo self::stale_explainer( $pid ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php
			// Long cards (flexible rooms): "No change" at the top too, so nobody has to scroll for it.
			$long = ! HSC_BT_Data::is_dropin( $pid ) && array_filter( HSC_BT_Data::bed_groups( $pid ), static fn( $g ) => HSC_BT_Rooms::is_flex( $g->ID ) );
			if ( $long ) {
				echo self::no_change_form( $p ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			?>

			<?php if ( HSC_BT_Data::is_dropin( $pid ) ) : ?>
				<?php $status = (string) HSC_BT_Data::meta( $pid, 'dropin_status' ); ?>
				<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form">
					<?php HSC_BT_Actions::form_fields( 'hsc_dropin_status' ); ?>
					<input type="hidden" name="program_id" value="<?php echo (int) $pid; ?>">
					<fieldset class="hsc-choice">
						<legend><?php esc_html_e( 'Public status tonight', 'hsc-bed-tracker' ); ?></legend>
						<?php foreach ( HSC_BT_Fields::dropin_statuses() as $key => $label ) : ?>
							<label class="hsc-choice__item"><input type="radio" name="dropin_status" value="<?php echo esc_attr( $key ); ?>" <?php checked( $status, $key ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</fieldset>
					<fieldset class="hsc-dropin-msgs" aria-describedby="dropin-msg-help-<?php echo (int) $pid; ?>">
						<legend><?php esc_html_e( 'Message for the public (optional)', 'hsc-bed-tracker' ); ?></legend>
						<p class="hsc-help" id="dropin-msg-help-<?php echo (int) $pid; ?>"><?php esc_html_e( 'The public sees only the message for the status you pick, so you can leave all three filled in.', 'hsc-bed-tracker' ); ?></p>
						<?php foreach ( HSC_BT_Fields::dropin_message_keys() as $st => $key ) : ?>
							<div class="hsc-field">
								<label for="<?php echo esc_attr( $key . '-' . $pid ); ?>">
									<?php
									/* translators: %s: Open, Full or Closed */
									echo esc_html( sprintf( __( 'When %s', 'hsc-bed-tracker' ), HSC_BT_Fields::dropin_statuses()[ $st ] ) );
									?>
								</label>
								<input type="text" id="<?php echo esc_attr( $key . '-' . $pid ); ?>" name="<?php echo esc_attr( $key ); ?>" maxlength="140" value="<?php echo esc_attr( (string) HSC_BT_Data::meta( $pid, $key ) ); ?>">
							</div>
						<?php endforeach; ?>
					</fieldset>
					<div class="hsc-field">
						<label for="dropin-nights-<?php echo (int) $pid; ?>"><?php esc_html_e( 'Nights open', 'hsc-bed-tracker' ); ?></label>
						<textarea id="dropin-nights-<?php echo (int) $pid; ?>" name="dropin_nights" rows="3" maxlength="500" aria-describedby="dropin-nights-help-<?php echo (int) $pid; ?>"><?php echo esc_textarea( (string) HSC_BT_Data::meta( $pid, 'dropin_nights' ) ); ?></textarea>
						<p class="hsc-help" id="dropin-nights-help-<?php echo (int) $pid; ?>"><?php esc_html_e( 'The days or dates it is open. For several sites, say which site opens which night, for example "Mon Dec 8: Kingston and Silverdale. Tue Dec 9: all three sites." Leave blank when it is not activated.', 'hsc-bed-tracker' ); ?></p>
					</div>
					<button type="submit" class="hsc-btn hsc-btn--primary"><?php esc_html_e( 'Save status', 'hsc-bed-tracker' ); ?></button>
				</form>
			<?php else : ?>
				<?php $groups = HSC_BT_Data::bed_groups( $pid ); ?>
				<?php if ( ! $groups ) : ?>
					<p><?php esc_html_e( 'No bed types are set up for this program yet.', 'hsc-bed-tracker' ); ?> <a href="<?php echo esc_url( HSC_BT_Install::page_url( 'beds' ) . '#beds-' . $pid ); ?>"><?php esc_html_e( 'Add one on Beds and rooms.', 'hsc-bed-tracker' ); ?></a></p>
				<?php else : ?>
					<?php
					$counted = array_filter( $groups, static fn( $g ) => ! HSC_BT_Rooms::is_flex( $g->ID ) );
					$pools   = array_filter( $groups, static fn( $g ) => HSC_BT_Rooms::is_flex( $g->ID ) );
					?>
					<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form">
						<?php HSC_BT_Actions::form_fields( 'hsc_save_counts' ); ?>
						<input type="hidden" name="program_id" value="<?php echo (int) $pid; ?>">
						<?php foreach ( $pools as $g ) : ?>
							<?php echo self::room_pool_fields( $g ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
							<?php if ( $counted ) : ?>
								<?php // A Save right under the rooms, so nobody scrolls past the other bed types to find it. ?>
								<div class="hsc-savebar"><button type="submit" class="hsc-btn hsc-btn--primary"><?php echo esc_html( sprintf( /* translators: %s: program name */ __( 'Save and confirm: %s', 'hsc-bed-tracker' ), get_the_title( $p ) ) ); ?></button></div>
							<?php endif; ?>
						<?php endforeach; ?>
						<?php if ( $counted ) : ?>
						<fieldset>
							<legend><?php esc_html_e( 'Empty right now (include any on hold)', 'hsc-bed-tracker' ); ?></legend>
							<?php foreach ( $counted as $g ) : ?>
								<?php
								$input_id = 'count-' . $g->ID;
								$held     = HSC_BT_Data::held_count( $g->ID );
								$hint_id  = $input_id . '-hint';
								?>
								<div class="hsc-stepper">
									<label for="<?php echo esc_attr( $input_id ); ?>" class="hsc-stepper__label"><?php echo esc_html( get_the_title( $g ) . ( 'room' === HSC_BT_Rooms::unit( $g->ID ) ? ' ' . __( '(rooms)', 'hsc-bed-tracker' ) : '' ) ); ?></label>
									<p class="hsc-stepper__hint" id="<?php echo esc_attr( $hint_id ); ?>">
										<?php
										echo esc_html(
											$held
												/* translators: %d: number of held beds */
												? sprintf( _n( '%d of these is on hold for a referral.', '%d of these are on hold for referrals.', $held, 'hsc-bed-tracker' ), $held )
												: HSC_BT_Data::term_list( $g->ID, 'hsc_population' )
										);
										?>
									</p>
									<div class="hsc-stepper__controls">
										<button type="button" class="hsc-btn hsc-stepper__btn" data-step="-1" data-target="<?php echo esc_attr( $input_id ); ?>" hidden>
											<span aria-hidden="true">&minus;</span><span class="screen-reader-text">
											<?php
											/* translators: %s: bed type */
											echo esc_html( sprintf( __( 'One fewer: %s', 'hsc-bed-tracker' ), get_the_title( $g ) ) );
											?>
											</span>
										</button>
										<input type="number" id="<?php echo esc_attr( $input_id ); ?>" name="counts[<?php echo (int) $g->ID; ?>]" value="<?php echo (int) HSC_BT_Data::empty_count( $g->ID ); ?>" min="0" max="999" inputmode="numeric" aria-describedby="<?php echo esc_attr( $hint_id ); ?>" class="hsc-stepper__input">
										<button type="button" class="hsc-btn hsc-stepper__btn" data-step="1" data-target="<?php echo esc_attr( $input_id ); ?>" hidden>
											<span aria-hidden="true">+</span><span class="screen-reader-text">
											<?php
											/* translators: %s: bed type */
											echo esc_html( sprintf( __( 'One more: %s', 'hsc-bed-tracker' ), get_the_title( $g ) ) );
											?>
											</span>
										</button>
									</div>
								</div>
							<?php endforeach; ?>
						</fieldset>
						<?php endif; ?>
						<div class="hsc-savebar">
							<button type="submit" class="hsc-btn hsc-btn--primary hsc-btn--wide">
								<?php
								/* translators: %s: program name */
								echo esc_html( sprintf( __( 'Save and confirm: %s', 'hsc-bed-tracker' ), get_the_title( $p ) ) );
								?>
							</button>
						</div>
					</form>
				<?php endif; ?>
			<?php endif; ?>

			<?php echo $long ? '' : self::no_change_form( $p ); // phpcs:ignore WordPress.Security.EscapeOutput ?>

			<?php if ( ! HSC_BT_Data::is_dropin( $pid ) ) : ?>
				<p>
					<a href="<?php echo esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => $pid ) ) ); ?>">
						<?php
						/* translators: %d: number of households */
						echo esc_html( sprintf( _n( 'Referral list: %d household', 'Referral list: %d households', $open_referrals, 'hsc-bed-tracker' ), $open_referrals ) );
						?>
					</a>
				</p>
			<?php endif; ?>

			<?php if ( ! HSC_BT_Data::is_dropin( $pid ) ) : ?>
				<p><a href="<?php echo esc_url( HSC_BT_Install::page_url( 'beds' ) . '#beds-' . $pid ); ?>"><?php esc_html_e( 'Add or change bed types and rooms', 'hsc-bed-tracker' ); ?></a></p>
			<?php endif; ?>

			<details class="hsc-details">
				<summary><?php esc_html_e( 'Edit program details (phone, hours, requirements)', 'hsc-bed-tracker' ); ?></summary>
				<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form">
					<?php HSC_BT_Actions::form_fields( 'hsc_save_details' ); ?>
					<input type="hidden" name="program_id" value="<?php echo (int) $pid; ?>">
					<?php
					foreach ( HSC_BT_Fields::program() as $key => $field ) {
						if ( empty( $field['staff'] ) ) {
							continue;
						}
						HSC_BT_Fields::render( $key, $field, HSC_BT_Fields::value( $pid, $key, $field ), 'hsc' . $pid );
					}
					?>
					<button type="submit" class="hsc-btn hsc-btn--secondary"><?php esc_html_e( 'Save details', 'hsc-bed-tracker' ); ?></button>
				</form>
			</details>
		</section>
		<?php
		$html = (string) ob_get_clean();
		// The details form uses a per-program id prefix; post it back under the plain "hsc" key.
		return str_replace( 'name="hsc' . $pid . '[', 'name="hsc[', $html );
	}

	private static function no_change_form( WP_Post $p ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form hsc-form--inline">
			<?php HSC_BT_Actions::form_fields( 'hsc_no_change' ); ?>
			<input type="hidden" name="program_id" value="<?php echo (int) $p->ID; ?>">
			<button type="submit" class="hsc-btn hsc-btn--secondary hsc-btn--wide">
				<?php
				/* translators: %s: program name */
				echo esc_html( sprintf( __( 'No change: confirm %s', 'hsc-bed-tracker' ), get_the_title( $p ) ) );
				?>
			</button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Update today for a flexible-rooms bed type: one small group of controls per room.
	 * The shelter says what is physically there (empty, shared with spots open, or full) and who
	 * the room can take today. Holds are shown so staff know a room is spoken for.
	 */
	private static function room_pool_fields( WP_Post $g ): string {
		$gid   = (int) $g->ID;
		$rooms = HSC_BT_Rooms::rooms( $gid );
		$holds = HSC_BT_Rooms::holds_in( $gid );
		$pid   = 'pool-' . $gid;
		$out   = '<fieldset class="hsc-pool" aria-describedby="' . esc_attr( $pid ) . '-help"><legend>' . esc_html( get_the_title( $g ) ) . '</legend>';
		$out  .= '<p class="hsc-help" id="' . esc_attr( $pid ) . '-help">' . esc_html__( 'For each room: is it empty, shared by single adults (with spots still open), or full? For an empty room, tick who it can take. Include rooms on hold as they are now: the tracker takes holds off for you.', 'hsc-bed-tracker' ) . '</p>';
		if ( ! $rooms ) {
			return $out . '<p>' . esc_html__( 'No rooms are set up for this bed type yet. Ask HSC to add them.', 'hsc-bed-tracker' ) . '</p></fieldset>';
		}
		$states = array(
			'empty'   => __( 'Empty', 'hsc-bed-tracker' ),
			'singles' => __( 'Shared: single adults in it', 'hsc-bed-tracker' ),
			'full'    => __( 'Full', 'hsc-bed-tracker' ),
		);
		foreach ( $rooms as $key => $room ) {
			$base  = 'rooms[' . $gid . '][' . $key . ']';
			$id    = 'room-' . $gid . '-' . $key;
			$held  = $holds[ $key ] ?? array();
			$title = $room['name'] . ' · ' . sprintf(
				/* translators: %d: people */
				_n( 'fits %d', 'fits %d', $room['size'], 'hsc-bed-tracker' ),
				$room['size']
			) . ( $room['ada'] ? ' · ' . __( 'ADA room', 'hsc-bed-tracker' ) : '' );
			$out  .= '<fieldset class="hsc-room" data-hsc-room id="' . esc_attr( $id ) . '"><legend>' . esc_html( $title ) . '</legend>';
			if ( $held ) {
				$out .= '<p class="hsc-help">' . esc_html(
					sprintf(
						/* translators: %s: HMIS client IDs */
						__( 'On hold for: %s', 'hsc-bed-tracker' ),
						implode( ', ', array_map( static fn( $x ) => HSC_BT_Referrals::who( $x ) . ( HSC_BT_Rooms::is_whole( $x ) ? ' (' . __( 'whole room', 'hsc-bed-tracker' ) . ')' : '' ), $held ) )
					)
				) . '</p>';
			}
			$out .= '<div class="hsc-choice" role="radiogroup" aria-label="' . esc_attr( sprintf( /* translators: %s: room */ __( '%s: what is in the room now', 'hsc-bed-tracker' ), $room['name'] ) ) . '">';
			foreach ( $states as $state => $label ) {
				$out .= sprintf(
					'<label class="hsc-choice__item"><input type="radio" name="%1$s[state]" value="%2$s"%3$s> %4$s</label>',
					esc_attr( $base ),
					esc_attr( $state ),
					checked( $room['state'], $state, false ),
					esc_html( $label )
				);
			}
			$out .= '</div>';
			$out .= sprintf(
				'<div class="hsc-field hsc-field--number" data-show="singles"><label for="%1$s-spots">%2$s</label><input type="number" id="%1$s-spots" name="%3$s[spots]" value="%4$d" min="1" max="%5$d" inputmode="numeric" aria-describedby="%1$s-spots-help"><p class="hsc-help" id="%1$s-spots-help">%6$s</p></div>',
				esc_attr( $id ),
				/* translators: %d: people the room fits */
				esc_html( sprintf( __( 'Empty beds left in this room (it fits %d)', 'hsc-bed-tracker' ), $room['size'] ) ),
				esc_attr( $base ),
				'singles' === $room['state'] && $room['spots'] > 0 ? (int) $room['spots'] : max( 1, (int) $room['size'] - 1 ),
				max( 1, (int) $room['size'] - 1 ),
				/* translators: %d: people the room fits */
				esc_html( sprintf( __( 'Not the number of people in it. Example: 1 woman in a room that fits %1$d leaves %2$d. No beds left means Full; every bed empty means Empty.', 'hsc-bed-tracker' ), $room['size'], max( 0, $room['size'] - 1 ) ) )
			);
			// Who the room can take only matters while it is empty: a shared room takes single adults,
			// a full room takes no one. The ticks are kept for the next time the room is empty.
			$out .= '<div class="hsc-checks hsc-checks--inline" data-show="empty"><p class="hsc-checks__label">' . esc_html__( 'If empty: who can it take?', 'hsc-bed-tracker' ) . '</p>';
			$out .= sprintf( '<input type="hidden" name="%1$s[families]" value="0"><label><input type="checkbox" name="%1$s[families]" value="1"%2$s> %3$s</label>', esc_attr( $base ), checked( (bool) $room['families'], true, false ), esc_html__( 'Families (whole room)', 'hsc-bed-tracker' ) );
			$out .= sprintf( '<input type="hidden" name="%1$s[singles]" value="0"><label><input type="checkbox" name="%1$s[singles]" value="1"%2$s> %3$s</label>', esc_attr( $base ), checked( (bool) $room['singles'], true, false ), esc_html__( 'Single adults (shared)', 'hsc-bed-tracker' ) );
			$out .= '</div></fieldset>';
		}
		return $out . '</fieldset>';
	}

	/** Flexible rooms: one line per kind of open space; each open ADA room on its own line. */
	private static function fits_list( int $bed_group_id ): string {
		$out = '<ul class="hsc-bed__fits" aria-label="' . esc_attr__( 'Open space by who it fits', 'hsc-bed-tracker' ) . '">';
		foreach ( HSC_BT_Rooms::fits_lines( $bed_group_id ) as $i => $line ) {
			$out .= '<li' . ( $i > 1 ? ' class="hsc-bed__fits-ada"' : '' ) . '>' . esc_html( $line[0] ) . ': <strong>' . esc_html( $line[1] ) . '</strong></li>';
		}
		return $out . '</ul>';
	}

	/** "Salvation Army Drop-in Shelter: Open · Severe Weather Shelters: Closed" (empty if there are none). */
	public static function dropin_line(): string {
		$statuses = HSC_BT_Fields::dropin_statuses();
		$bits     = array();
		foreach ( HSC_BT_Data::all_programs( 'dropin' ) as $p ) {
			$st     = (string) HSC_BT_Data::meta( $p->ID, 'dropin_status' );
			$bits[] = html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ) . ': ' . ( $statuses[ $st ] ?? __( 'No status yet', 'hsc-bed-tracker' ) );
		}
		return implode( ' · ', $bits );
	}

	/* ---------- Bed board ---------- */

	/**
	 * Outreach staff (who can place same-day, and don't manage every shelter) see only shelters
	 * that take same-day outreach placements until they untick that filter.
	 */
	public static function same_day_default(): bool {
		return current_user_can( 'hsc_same_day' ) && ! current_user_can( 'hsc_manage_all' );
	}

	public static function board_filters(): array {
		$get = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		// "f" is sent with the filter form, so an unticked box can be told apart from a first visit.
		$sent = isset( $get['f'] );
		return array(
			'q'          => isset( $get['q'] ) ? sanitize_text_field( (string) $get['q'] ) : '',
			'population' => absint( $get['population'] ?? 0 ),
			'unit_type'  => absint( $get['unit_type'] ?? 0 ),
			'feature'    => absint( $get['feature'] ?? 0 ),
			'area'       => absint( $get['area'] ?? 0 ),
			'open_only'  => ! empty( $get['open_only'] ),
			'pets'       => ! empty( $get['pets'] ),
			'sober'      => ! empty( $get['sober'] ),
			'accessible' => ! empty( $get['accessible'] ),
			'same_day'   => $sent ? ! empty( $get['same_day'] ) : self::same_day_default(),
		);
	}

	public static function bed_board(): string {
		if ( ! current_user_can( 'hsc_view_board' ) ) {
			return self::denied();
		}
		$f   = self::board_filters();
		$out = self::staff_nav( 'board' );
		$line = self::dropin_line();
		if ( $line ) {
			$out .= '<p class="hsc-dropin-strip"><strong>' . esc_html__( 'Drop-in and severe weather tonight:', 'hsc-bed-tracker' ) . '</strong> ' . esc_html( $line ) . ' <a href="' . esc_url( HSC_BT_Install::page_url( 'status' ) ) . '">' . esc_html__( 'Details, addresses and hours', 'hsc-bed-tracker' ) . '</a></p>';
		}

		ob_start();
		?>
		<form class="hsc-filters" method="get" role="search" aria-label="<?php esc_attr_e( 'Filter beds', 'hsc-bed-tracker' ); ?>">
			<input type="hidden" name="f" value="1">
			<div class="hsc-field hsc-field--grow">
				<label for="hsc-filter-q"><?php esc_html_e( 'Search', 'hsc-bed-tracker' ); ?></label>
				<input type="search" id="hsc-filter-q" name="q" value="<?php echo esc_attr( $f['q'] ); ?>" placeholder="<?php esc_attr_e( 'Shelter, agency, town or bed type', 'hsc-bed-tracker' ); ?>">
			</div>
			<?php
			echo self::terms_select( 'hsc_population', 'population', __( 'Household type', 'hsc-bed-tracker' ), $f['population'] ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo self::terms_select( 'hsc_unit_type', 'unit_type', __( 'Unit type', 'hsc-bed-tracker' ), $f['unit_type'] ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo self::terms_select( 'hsc_bed_feature', 'feature', __( 'Bed feature', 'hsc-bed-tracker' ), $f['feature'] ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo self::terms_select( 'hsc_area', 'area', __( 'Area', 'hsc-bed-tracker' ), $f['area'] ); // phpcs:ignore WordPress.Security.EscapeOutput
			?>
			<fieldset class="hsc-checks">
				<legend><?php esc_html_e( 'Only show', 'hsc-bed-tracker' ); ?></legend>
				<label><input type="checkbox" name="open_only" value="1" <?php checked( $f['open_only'] ); ?>> <?php esc_html_e( 'Open beds', 'hsc-bed-tracker' ); ?></label>
				<?php foreach ( HSC_BT_Beds::setting_labels() as $key => $label ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( $f[ $key ] ); ?>> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
				<p class="hsc-help"><?php esc_html_e( 'A pet never rules out a shelter. "Pets OK" shows shelters that take pets; at any other shelter you get a reminder to plan for the pet.', 'hsc-bed-tracker' ); ?></p>
				<p class="hsc-help"><?php esc_html_e( '"Accessible building" includes every shelter with an ADA bed or ADA room.', 'hsc-bed-tracker' ); ?></p>
				<?php if ( self::same_day_default() ) : ?>
					<p class="hsc-help"><?php esc_html_e( '"Takes same-day outreach placements" is ticked for you to start with. Untick it to see every shelter.', 'hsc-bed-tracker' ); ?></p>
				<?php endif; ?>
			</fieldset>
			<div class="hsc-filters__actions">
				<button type="submit" class="hsc-btn hsc-btn--primary"><?php esc_html_e( 'Show beds', 'hsc-bed-tracker' ); ?></button>
				<a class="hsc-btn hsc-btn--link" href="<?php echo esc_url( get_permalink() ); ?>"><?php esc_html_e( 'Clear filters', 'hsc-bed-tracker' ); ?></a>
			</div>
		</form>
		<div class="hsc-refresh">
			<button type="button" class="hsc-btn hsc-btn--secondary hsc-refresh__toggle" aria-pressed="false" hidden><?php esc_html_e( 'Pause auto-refresh', 'hsc-bed-tracker' ); ?></button>
			<p class="hsc-refresh__status" role="status" aria-live="polite"></p>
		</div>
		<div class="hsc-board" data-hsc-board>
			<?php echo self::board_results( $f ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
		</div>
		<?php
		return '<div class="hsc-app">' . $out . ob_get_clean() . '</div>';
	}

	/** The board results, also served by the REST endpoint for auto-refresh. */
	public static function board_results( array $f ): string {
		$rows = HSC_BT_Data::board( $f );
		$sum  = 0;
		foreach ( $rows as $row ) {
			$sum += $row['open'] > 0 ? 1 : 0;
		}
		$out = '<p class="hsc-board__summary">' . esc_html(
			sprintf(
				/* translators: 1: programs with open space, 2: programs shown */
				_n( '%1$d of %2$d program shown has open space.', '%1$d of %2$d programs shown have open space.', count( $rows ), 'hsc-bed-tracker' ),
				$sum,
				count( $rows )
			)
		) . '</p>';

		if ( ! $rows ) {
			return $out . '<p>' . esc_html__( 'No beds match these filters. Try clearing some filters.', 'hsc-bed-tracker' ) . '</p>';
		}

		$out .= '<ul class="hsc-board__list">';
		foreach ( $rows as $row ) {
			$out .= '<li>' . self::board_card( $row['program'], $row['groups'] ) . '</li>';
		}
		return $out . '</ul>';
	}

	private static function board_card( WP_Post $p, array $groups ): string {
		$pid   = $p->ID;
		$fresh = HSC_BT_Data::freshness( $pid );
		$red   = 'red' === $fresh['level'];
		$phone = HSC_BT_Data::phone( $pid );
		$tid   = 'board-' . $pid;

		$out  = sprintf( '<article class="hsc-card hsc-card--%s" aria-labelledby="%s">', esc_attr( $fresh['level'] ), esc_attr( $tid ) );
		$out .= sprintf( '<h2 id="%s" class="hsc-card__title"><a href="%s">%s</a></h2>', esc_attr( $tid ), esc_url( get_permalink( $p ) ), esc_html( get_the_title( $p ) ) );
		$agency = HSC_BT_Data::term_list( $pid, 'hsc_agency' );
		if ( $agency ) {
			$out .= '<p class="hsc-card__agency">' . esc_html( $agency ) . '</p>';
		}
		$out .= self::freshness_badge( $pid );
		$out .= self::program_badges( $pid );

		// Viewers only look, so they get no "call to confirm" (Cory, Dec 8); just the phone line.
		if ( $red && $phone && ! HSC_BT_Access::is_viewer() ) {
			/* translators: %s: phone link */
			$out .= '<p class="hsc-callout">' . sprintf( esc_html__( 'Counts may be wrong. Call to confirm: %s', 'hsc-bed-tracker' ), self::phone_link( $phone ) ) . '</p>';
		} elseif ( $phone ) {
			$out .= '<p class="hsc-card__phone">' . esc_html__( 'Phone:', 'hsc-bed-tracker' ) . ' ' . self::phone_link( $phone ) . '</p>';
		}
		if ( HSC_BT_Data::own_line( $pid ) ) {
			$out .= '<p class="hsc-help">' . esc_html__( 'Own line: people can also call this shelter directly, without HSC.', 'hsc-bed-tracker' ) . '</p>';
		}
		$contacts = self::staff_contacts_list( $pid );
		if ( $contacts ) {
			$out .= '<details class="hsc-details hsc-card__contacts"><summary>' . esc_html(
				/* translators: %d: number of contacts */
				sprintf( _n( 'Staff contact (%d)', 'Staff contacts (%d)', count( HSC_BT_Data::staff_contacts( $pid ) ), 'hsc-bed-tracker' ), count( HSC_BT_Data::staff_contacts( $pid ) ) )
			) . '</summary>' . $contacts . '</details>';
		}

		$out .= '<ul class="hsc-beds">';
		foreach ( $groups as $g ) {
			$avail = HSC_BT_Data::available( $g->ID );
			$held  = HSC_BT_Data::held_count( $g->ID );
			$pop   = HSC_BT_Data::term_list( $g->ID, 'hsc_population' );
			$feat  = trim( HSC_BT_Data::term_list( $g->ID, 'hsc_unit_type' ) . ', ' . HSC_BT_Data::term_list( $g->ID, 'hsc_bed_feature' ), ', ' );
			$unit  = HSC_BT_Rooms::unit( $g->ID );
			/* translators: %d: held beds */
			$held_text = $held ? sprintf( _n( '%d on hold', '%d on hold', $held, 'hsc-bed-tracker' ), $held ) : '';

			if ( 'flex' === $unit ) {
				// Flexible rooms: a heading for the bed type, then one row per kind of open space,
				// each with its own count, laid out like separate bed types.
				$out .= '<li class="hsc-bed-pool"><p class="hsc-bed-pool__name">' . esc_html( get_the_title( $g ) ) . '</p>';
				$meta = array_filter( array( $pop, $held_text ) );
				if ( $meta ) {
					$out .= '<p class="hsc-bed__meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>';
				}
				$out .= '<ul class="hsc-beds hsc-beds--pool">';
				foreach ( HSC_BT_Rooms::board_rows( $g->ID ) as $row ) {
					$out .= self::bed_row( $p, $g, $row['count'], $row['unit'], $row['label'], array( $row['detail'] ), $red, 'hsc-bed--' . $row['kind'], $row['kind'] );
				}
				$out .= '</ul></li>';
				continue;
			}

			$units = array(
				/* translators: unit after a number on the bed board */
				'bed'  => _n( 'open', 'open', $avail, 'hsc-bed-tracker' ),
				/* translators: unit after a number on the bed board */
				'room' => _n( 'room open', 'rooms open', $avail, 'hsc-bed-tracker' ),
			);
			$meta = array();
			if ( 'room' === $unit ) {
				$meta[] = HSC_BT_Rooms::room_size( $g->ID )
					/* translators: %d: people */
					? sprintf( __( 'One household per room, up to %d people', 'hsc-bed-tracker' ), HSC_BT_Rooms::room_size( $g->ID ) )
					: __( 'One household per room', 'hsc-bed-tracker' );
			}
			$meta[] = $pop;
			$meta[] = $feat;
			if ( isset( HSC_BT_Referrals::strict_conflicts( (object) array( 'needs' => '' ), (int) $g->ID )['accessible'] ) ) {
				$meta[] = __( 'For ADA needs', 'hsc-bed-tracker' ); // Full rule is on the hold form and in the refusal message.
			}
			$meta[] = $held_text;
			$out   .= self::bed_row( $p, $g, $avail, $units[ $unit ] ?? $units['bed'], get_the_title( $g ), array_filter( $meta ), $red );
		}
		$out .= '</ul></article>';
		return $out;
	}

	/** One row on a bed board card: count box, name and details, and a Hold or Add to list button. */
	private static function bed_row( WP_Post $p, WP_Post $g, int $count, string $unit, string $name, array $meta, bool $red, string $class = '', string $kind = '' ): string {
		$out  = '<li class="hsc-bed' . ( $count > 0 ? ' hsc-bed--open' : '' ) . ( $red ? ' hsc-bed--stale' : '' ) . ( $class ? ' ' . esc_attr( $class ) : '' ) . '">';
		$out .= '<div class="hsc-bed__count"><span class="hsc-bed__num">' . (int) $count . '</span> <span class="hsc-bed__unit">' . esc_html( $unit ) . '</span></div>';
		$out .= '<div class="hsc-bed__info"><p class="hsc-bed__name">' . esc_html( $name ) . '</p>';
		foreach ( $meta as $line ) {
			$out .= '<p class="hsc-bed__meta">' . esc_html( $line ) . '</p>';
		}
		$out .= '</div>';
		if ( current_user_can( 'hsc_place_holds' ) ) {
			$where = $name === get_the_title( $g ) ? get_the_title( $g ) : $name . ', ' . get_the_title( $g );
			$out  .= '<div class="hsc-bed__action">';
			if ( $count > 0 ) {
				$out .= sprintf(
					'<a class="hsc-btn hsc-btn--primary" href="%s">%s<span class="screen-reader-text">: %s, %s</span></a>',
					esc_url( HSC_BT_Install::page_url( 'hold', array_filter( array( 'bed' => $g->ID, 'kind' => $kind ) ) ) ),
					esc_html__( 'Hold', 'hsc-bed-tracker' ),
					esc_html( $where ),
					esc_html( get_the_title( $p ) )
				);
				// Outreach: take the bed at once for someone they will bring in today.
				if ( current_user_can( 'hsc_same_day' ) && HSC_BT_Data::meta( $p->ID, 'same_day' ) ) {
					$out .= sprintf(
						'<a class="hsc-btn hsc-btn--secondary" href="%s">%s<span class="screen-reader-text">: %s, %s</span></a>',
						esc_url( HSC_BT_Install::page_url( 'hold', array_filter( array( 'bed' => $g->ID, 'kind' => $kind, 'same_day' => 1 ) ) ) ),
						esc_html__( 'Place today', 'hsc-bed-tracker' ),
						esc_html( $where ),
						esc_html( get_the_title( $p ) )
					);
				}
			} else {
				$out .= sprintf(
					'<a class="hsc-btn hsc-btn--secondary" href="%s">%s<span class="screen-reader-text">: %s, %s</span></a>',
					esc_url( HSC_BT_Install::page_url( 'hold', array( 'program' => $p->ID, 'from' => $g->ID ) ) ),
					esc_html__( 'Add to list', 'hsc-bed-tracker' ),
					esc_html( $where ),
					esc_html( get_the_title( $p ) )
				);
			}
			$out .= '</div>';
		}
		return $out . '</li>';
	}

	/* ---------- Hold a bed / add to list ---------- */

	public static function hold_form(): string {
		if ( ! current_user_can( 'hsc_place_holds' ) && ! current_user_can( 'hsc_update_counts' ) ) {
			return self::denied();
		}
		$bed        = isset( $_GET['bed'] ) ? absint( $_GET['bed'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$program_id = $bed ? HSC_BT_Data::bed_group_program( $bed ) : ( isset( $_GET['program'] ) ? absint( $_GET['program'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification

		$out = self::staff_nav( 'hold' );
		if ( ! $program_id || 'hsc_program' !== get_post_type( $program_id ) ) {
			return '<div class="hsc-app">' . $out . '<p>' . sprintf(
				/* translators: %s: link to the bed board */
				esc_html__( 'Choose a bed from the %s first.', 'hsc-bed-tracker' ),
				'<a href="' . esc_url( HSC_BT_Install::page_url( 'board' ) ) . '">' . esc_html__( 'bed board', 'hsc-bed-tracker' ) . '</a>'
			) . '</p></div>';
		}
		if ( ! current_user_can( 'hsc_place_holds' ) && ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			return '<div class="hsc-app">' . $out . self::denied() . '</div>';
		}

		$avail = $bed ? HSC_BT_Data::available( $bed ) : 0;
		$kinds = array(
			'family' => __( 'Family rooms', 'hsc-bed-tracker' ),
			'single' => __( 'Single-adult spots', 'hsc-bed-tracker' ),
			'ada'    => __( 'ADA room', 'hsc-bed-tracker' ),
		);
		$kind  = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$kind  = $bed && HSC_BT_Rooms::is_flex( $bed ) && isset( $kinds[ $kind ] ) ? $kind : '';
		$from  = isset( $_GET['from'] ) ? absint( $_GET['from'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$from  = $bed ?: ( $from && HSC_BT_Data::bed_group_program( $from ) === $program_id ? $from : 0 );
		$phone = HSC_BT_Data::phone( $program_id );
		// "Placed today by outreach": the same form, for someone outreach will bring in today.
		$same_day = ! empty( $_GET['same_day'] ) && $bed; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $same_day ) {
			$err = HSC_BT_Referrals::same_day_error( $program_id, $bed );
			if ( $err ) {
				return '<div class="hsc-app">' . $out . '<p class="hsc-notice hsc-notice--error" role="alert">' . esc_html( $err->get_error_message() ) . '</p></div>';
			}
			if ( $avail < 1 ) {
				return '<div class="hsc-app">' . $out . '<h2>' . esc_html__( 'Placed today by outreach', 'hsc-bed-tracker' ) . '</h2><p class="hsc-notice hsc-notice--error" role="alert">' . sprintf(
					/* translators: %s: link to the bed board */
					esc_html__( 'This bed type is full now, so it can\'t be taken. Choose another open bed on the %s.', 'hsc-bed-tracker' ),
					'<a href="' . esc_url( HSC_BT_Install::page_url( 'board' ) ) . '">' . esc_html__( 'bed board', 'hsc-bed-tracker' ) . '</a>'
				) . '</p></div>';
			}
		}
		ob_start();
		?>
		<h2><?php echo esc_html( $same_day ? __( 'Placed today by outreach', 'hsc-bed-tracker' ) : ( $bed ? __( 'Hold a bed', 'hsc-bed-tracker' ) : __( 'Add a household to a referral list', 'hsc-bed-tracker' ) ) ); ?></h2>
		<?php if ( $same_day ) : ?>
			<p class="hsc-lead"><?php esc_html_e( 'For someone who will go to this shelter today. Saving takes the bed at once, so nobody else holds it while you drive. Then call the shelter to say you are on your way.', 'hsc-bed-tracker' ); ?></p>
		<?php endif; ?>
		<?php if ( HSC_BT_Data::needs_update( $program_id ) && ! HSC_BT_Data::can_edit_program( $program_id ) ) : ?>
			<?php echo self::freshness_badge( $program_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<p class="hsc-callout hsc-callout--stale">
				<?php
				echo esc_html__( 'This shelter\'s counts may be out of date, so this space may already be taken. Call to check before you send anyone.', 'hsc-bed-tracker' );
				echo $phone ? ' ' . self::phone_link( $phone ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput
				?>
			</p>
		<?php endif; ?>
		<dl class="hsc-summary">
			<dt><?php esc_html_e( 'Shelter', 'hsc-bed-tracker' ); ?></dt>
			<dd><?php echo esc_html( HSC_BT_Data::program_label( $program_id ) ); ?></dd>
			<?php if ( $phone ) : ?>
				<dt><?php esc_html_e( 'Phone', 'hsc-bed-tracker' ); ?></dt>
				<dd><?php echo self::phone_link( $phone ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
			<?php endif; ?>
			<?php $contacts = self::staff_contacts_list( $program_id ); ?>
			<?php if ( $contacts ) : ?>
				<dt><?php esc_html_e( 'Staff contacts', 'hsc-bed-tracker' ); ?></dt>
				<dd><?php echo $contacts; // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
			<?php endif; ?>
			<?php if ( $bed ) : ?>
				<dt><?php esc_html_e( 'Bed type', 'hsc-bed-tracker' ); ?></dt>
				<dd><?php echo esc_html( get_the_title( $bed ) . ( $kind ? ' · ' . $kinds[ $kind ] : '' ) ); ?></dd>
				<dt><?php esc_html_e( 'Open now', 'hsc-bed-tracker' ); ?></dt>
				<dd><?php echo HSC_BT_Rooms::is_flex( $bed ) ? self::fits_list( $bed ) : esc_html( HSC_BT_Data::open_text( $bed ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
			<?php endif; ?>
			<?php if ( $same_day ) : ?>
				<dt><?php esc_html_e( 'Same-day hours', 'hsc-bed-tracker' ); ?></dt>
				<dd><?php echo esc_html( (string) HSC_BT_Data::meta( $program_id, 'same_day_hours' ) ?: __( 'Not given: call to check', 'hsc-bed-tracker' ) ); ?></dd>
			<?php endif; ?>
		</dl>
		<?php if ( $bed && HSC_BT_Rooms::is_flex( $bed ) ) : ?>
			<p class="hsc-help"><?php esc_html_e( 'These are flexible rooms. A household with children or more than one adult takes a whole room; a single adult takes a spot in a shared room. The tracker picks the room that fits best, and the shelter can change it.', 'hsc-bed-tracker' ); ?></p>
			<?php if ( 'ada' !== $kind ) : ?>
				<p class="hsc-help hsc-help--ada"><?php esc_html_e( 'A household that needs ADA goes into the ADA room. Other households go into the other rooms.', 'hsc-bed-tracker' ); ?></p>
			<?php endif; ?>
		<?php elseif ( $bed && 'room' === HSC_BT_Rooms::unit( $bed ) ) : ?>
			<p class="hsc-help"><?php echo esc_html( HSC_BT_Rooms::room_size( $bed ) ? sprintf( /* translators: %d: people */ __( 'One household takes one room. Rooms fit up to %d people; a bigger household gets a reminder to plan for extra space, but can still be held.', 'hsc-bed-tracker' ), HSC_BT_Rooms::room_size( $bed ) ) : __( 'One household takes one room.', 'hsc-bed-tracker' ) ); ?></p>
		<?php endif; ?>
		<?php if ( $bed && $avail < 1 ) : ?>
			<p class="hsc-notice hsc-notice--error" role="alert"><?php esc_html_e( 'This bed type is full now. You can still add the household to the referral list.', 'hsc-bed-tracker' ); ?></p>
			<?php $bed = 0; ?>
		<?php endif; ?>
		<?php $wanted_default = isset( $_GET['bed'] ) ? absint( $_GET['bed'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification ?>
		<?php $groups = HSC_BT_Data::bed_groups( $program_id ); ?>

		<?php
		// After a hold that couldn't be placed: what was typed, and a one-press way onto the list.
		$retry = null;
		if ( ! empty( $_GET['hsc_retry'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$retry = get_transient( 'hsc_retry_' . get_current_user_id() );
			delete_transient( 'hsc_retry_' . get_current_user_id() );
			$retry = ( is_array( $retry ) && (int) $retry['program_id'] === (int) $program_id ) ? $retry : null;
		}
		$prev = $retry ?? array();
		if ( $retry && ! $same_day && empty( $retry['same_day'] ) ) {
			echo self::retry_box( $retry, $program_id ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( $retry && ( $same_day || ! empty( $retry['same_day'] ) ) ) {
			$retry = null; // Same-day: the form below keeps what was typed; there is no list to fall back to.
		}
		?>
		<p class="hsc-privacy" id="hsc-privacy"><strong><?php esc_html_e( 'Privacy:', 'hsc-bed-tracker' ); ?></strong> <?php esc_html_e( 'Do not enter names, birth dates, phone numbers or health details. Pass contact details to the shelter by phone.', 'hsc-bed-tracker' ); ?></p>

		<?php
		// Data for the live "needs don't fit this bed type" check in hsc.js. The server checks again.
		$fit = array(
			'unmet'  => HSC_BT_Referrals::unmet_by_group( $program_id ),
			'labels' => HSC_BT_Referrals::needs(),
			'titles' => array(),
			'open'   => array(),
			'block'  => ! HSC_BT_Data::can_edit_program( $program_id ),
			'flex'   => null,
			// Same-day placements never turn into "Add to referral list".
			'sameDay' => (bool) $same_day,
			'i18n'   => array(
				/* translators: 1: needs, 2: bed type */
				'conflict' => __( 'This household is listed as “%1$s”, but %2$s is not marked for that.', 'hsc-bed-tracker' ),
				'block'    => __( 'Choose a bed type that fits, or call the shelter if you think this bed works.', 'hsc-bed-tracker' ),
				'allow'    => __( 'You manage this shelter\'s list, so you can still save it.', 'hsc-bed-tracker' ),
				/* translators: %s: list of bed types */
				'fits'     => __( 'Open now that fits: %s.', 'hsc-bed-tracker' ),
				/* translators: 1: bed type, 2: open beds */
				'open'     => __( '%1$s (%2$d open)', 'hsc-bed-tracker' ),
				/* translators: 1: bed type, 2: needs */
				'reservedNav'     => __( '%1$s is kept for households listed as “%2$s”. Check that need if it applies, or choose another bed type. The shelter can place other households there when nobody who needs it is waiting.', 'hsc-bed-tracker' ),
				/* translators: 1: bed type, 2: needs, 3: HMIS client IDs */
				'reservedShelter' => __( '%1$s is kept for households listed as “%2$s”, and these are waiting at this shelter: %3$s. Hold it for one of them first. If one can\'t take it, remove them from the list or fix their needs.', 'hsc-bed-tracker' ),
				'noteUnmet'       => __( '(does not meet needs)', 'hsc-bed-tracker' ),
				'noteKept'        => __( '(kept for households that need it)', 'hsc-bed-tracker' ),
				'noneTicked'      => __( 'Tick at least one bed type this household can use.', 'hsc-bed-tracker' ),
				'pet'             => self::pet_text(),
				'holdBtn'         => __( 'Hold this bed', 'hsc-bed-tracker' ),
				'listBtn'         => __( 'Add to referral list', 'hsc-bed-tracker' ),
				/* translators: %s: bed type */
				'noFamily'        => __( 'No room for a family is open in %s right now: a household with children or more than one adult needs a whole room. The button below now adds them to the referral list instead.', 'hsc-bed-tracker' ),
				'adaRoomOther'    => __( 'The ADA room is kept for households that need ADA. This household doesn\'t, so it gets a regular room or spot instead; the message after you hold names the room.', 'hsc-bed-tracker' ),
				/* translators: %s: bed type */
				'noSingle'        => __( 'No spot for a single adult is open in %s right now. The button below now adds them to the referral list instead.', 'hsc-bed-tracker' ),
				/* translators: %s: bed type */
				'noFamilyToday'   => __( 'No room for a family is open in %s right now: a household with children or more than one adult needs a whole room. Choose another shelter on the bed board.', 'hsc-bed-tracker' ),
				/* translators: %s: bed type */
				'noSingleToday'   => __( 'No spot for a single adult is open in %s right now. Choose another shelter on the bed board.', 'hsc-bed-tracker' ),
			),
		);
		if ( $bed && HSC_BT_Rooms::is_flex( $bed ) ) {
			// Open space by who it fits, for the live check: a family needs a family room.
			$sum         = HSC_BT_Rooms::summary( $bed );
			$fit['flex'] = array(
				'bed'       => $bed,
				'kind'      => $kind,
				'family'    => (int) $sum['family_rooms'],
				'single'    => (int) $sum['single_spots'],
				'adaFamily' => (int) $sum['ada_family_rooms'],
				'adaSingle' => (int) $sum['ada_single_spots'],
			);
		}
		$fit['petsOk'] = (bool) HSC_BT_Data::meta( $program_id, 'pets' );
		$fit['reserved'] = array();
		$fit['waiting']  = array();
		foreach ( $groups as $g ) {
			$fit['titles'][ (int) $g->ID ]   = get_the_title( $g );
			$fit['open'][ (int) $g->ID ]     = HSC_BT_Data::available( $g->ID );
			// Only ADA-style (strict) needs block here; a lower bunk is checked against the waiting list when saved.
			$fit['reserved'][ (int) $g->ID ] = array_keys( HSC_BT_Referrals::strict_conflicts( (object) array( 'needs' => '' ), (int) $g->ID ) );
		}
		foreach ( array_keys( HSC_BT_Referrals::reserved_features() ) as $need ) {
			$fit['waiting'][ $need ] = HSC_BT_Referrals::waiting_ids( $program_id, array( $need ) );
		}
		?>
		<?php if ( $retry ) : ?>
			<details class="hsc-retry-edit">
				<summary><?php esc_html_e( 'Change the details and try the hold again', 'hsc-bed-tracker' ); ?></summary>
		<?php endif; ?>
		<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form" data-hsc-fit="<?php echo esc_attr( wp_json_encode( $fit ) ); ?>">
			<?php HSC_BT_Actions::form_fields( 'hsc_create_referral' ); ?>
			<input type="hidden" name="program_id" value="<?php echo (int) $program_id; ?>">
			<input type="hidden" name="bed_group_id" value="<?php echo (int) $bed; ?>" data-bed="<?php echo (int) $bed; ?>">
			<input type="hidden" name="from_bed" value="<?php echo (int) $from; ?>">
			<?php if ( $same_day ) : ?>
				<input type="hidden" name="same_day" value="1">
				<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
				<div class="hsc-field">
					<label for="hsc-hmis"><?php esc_html_e( 'HMIS client ID', 'hsc-bed-tracker' ); ?></label>
					<input type="text" id="hsc-hmis" name="hmis_id" value="<?php echo esc_attr( (string) ( $prev['hmis_id'] ?? '' ) ); ?>" maxlength="32" pattern="[A-Za-z0-9\-]+" autocomplete="off" inputmode="text" aria-describedby="hsc-hmis-help">
					<p class="hsc-help" id="hsc-hmis-help"><?php esc_html_e( 'Letters, numbers and dashes only. No ID yet? Leave it empty and tick the box below.', 'hsc-bed-tracker' ); ?></p>
				</div>
				<div class="hsc-field hsc-field--checkbox">
					<label for="hsc-hmis-later"><input type="checkbox" id="hsc-hmis-later" name="hmis_later" value="1" aria-describedby="hsc-hmis-later-help" <?php checked( ! empty( $prev['hmis_later'] ) ); ?>> <?php esc_html_e( 'HMIS ID to follow', 'hsc-bed-tracker' ); ?></label>
					<p class="hsc-help" id="hsc-hmis-later-help"><?php esc_html_e( 'The person has no HMIS ID yet. Add it on My referrals within one business day.', 'hsc-bed-tracker' ); ?></p>
				</div>
			<?php else : ?>
			<div class="hsc-field">
				<label for="hsc-hmis"><?php esc_html_e( 'HMIS client ID (required)', 'hsc-bed-tracker' ); ?></label>
				<input type="text" id="hsc-hmis" name="hmis_id" value="<?php echo esc_attr( (string) ( $prev['hmis_id'] ?? '' ) ); ?>" required maxlength="32" pattern="[A-Za-z0-9\-]+" autocomplete="off" inputmode="text" aria-describedby="hsc-hmis-help">
				<p class="hsc-help" id="hsc-hmis-help"><?php esc_html_e( 'Letters, numbers and dashes only.', 'hsc-bed-tracker' ); ?></p>
			</div>
			<?php endif; ?>
			<fieldset class="hsc-row">
				<legend><?php esc_html_e( 'Household', 'hsc-bed-tracker' ); ?></legend>
				<div class="hsc-field">
					<label for="hsc-adults"><?php esc_html_e( 'Adults', 'hsc-bed-tracker' ); ?></label>
					<input type="number" id="hsc-adults" name="adults" value="<?php echo (int) ( $prev['adults'] ?? 1 ); ?>" min="0" max="20" inputmode="numeric" required>
				</div>
				<div class="hsc-field">
					<label for="hsc-children"><?php esc_html_e( 'Children', 'hsc-bed-tracker' ); ?></label>
					<input type="number" id="hsc-children" name="children" value="<?php echo (int) ( $prev['children'] ?? 0 ); ?>" min="0" max="20" inputmode="numeric" required>
				</div>
			</fieldset>
			<fieldset class="hsc-checks<?php echo $same_day ? ' hsc-screening' : ''; ?>">
				<legend><?php echo esc_html( $same_day ? __( 'Screening at the door: ask the person, and tick each one that applies', 'hsc-bed-tracker' ) : __( 'Needs (check all that apply)', 'hsc-bed-tracker' ) ); ?></legend>
				<?php foreach ( HSC_BT_Referrals::needs() as $key => $label ) : ?>
					<label><input type="checkbox" name="needs[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) ( $prev['needs'] ?? array() ), true ) ); ?>> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
				<p class="hsc-help"><?php echo esc_html( self::service_animal_help() ); ?></p>
				<?php if ( $same_day ) : ?>
					<?php $reqs = trim( (string) HSC_BT_Data::meta( $program_id, 'requirements' ) ); ?>
					<?php if ( '' !== $reqs ) : ?>
						<p class="hsc-help"><strong><?php esc_html_e( 'This shelter\'s requirements:', 'hsc-bed-tracker' ); ?></strong> <?php echo esc_html( $reqs ); ?></p>
					<?php endif; ?>
					<label class="hsc-screening__confirm"><input type="checkbox" name="screened" value="1" required <?php checked( ! empty( $prev['screened'] ) ); ?>> <?php esc_html_e( 'I asked every question above, and the shelter\'s requirements.', 'hsc-bed-tracker' ); ?></label>
				<?php endif; ?>
			</fieldset>
			<?php if ( $same_day ) : ?>
				<input type="hidden" name="accepted[]" value="<?php echo (int) $bed; ?>" data-held="1">
			<?php else : ?>
			<fieldset class="hsc-checks" id="hsc-accepted" aria-describedby="hsc-accepted-help">
				<legend><?php esc_html_e( 'Bed types this household can use', 'hsc-bed-tracker' ); ?></legend>
				<?php
				$none = (object) array( 'needs' => '' );
				foreach ( $groups as $g ) :
					$gid  = (int) $g->ID;
					$kept = (bool) HSC_BT_Referrals::strict_conflicts( $none, $gid );
					$on   = isset( $prev['accepted'] )
						? in_array( $gid, array_map( 'intval', (array) $prev['accepted'] ), true ) // Keep what was ticked before.
						: ( $gid === $wanted_default || ( ! $kept && ! HSC_BT_Referrals::unmet_needs( $none, $gid ) ) );
					?>
					<label><input type="checkbox" name="accepted[]" value="<?php echo (int) $gid; ?>" <?php checked( $on ); ?><?php echo $gid === $bed ? ' data-held="1"' : ''; ?><?php echo isset( $prev['accepted'] ) ? ' data-keep="1"' : ''; ?>> <?php echo esc_html( get_the_title( $g ) ); ?> <span class="hsc-accepted-note" data-group="<?php echo (int) $gid; ?>"><?php echo $kept && $gid !== $bed ? esc_html__( '(kept for households that need it)', 'hsc-bed-tracker' ) : ''; ?></span></label>
				<?php endforeach; ?>
				<p class="hsc-help" id="hsc-accepted-help"><?php echo esc_html( $bed ? __( 'The bed you hold is always included. If the hold ends (for example a no-show), the household goes back on the list for each ticked bed type, at its original place.', 'hsc-bed-tracker' ) : __( 'Ticked from the household\'s needs; change them if you need to. The household joins each ticked bed type\'s list, in the order referred. When the shelter holds one bed for them, they leave the other lists; if the hold ends, they go back at their original place.', 'hsc-bed-tracker' ) ); ?></p>
			</fieldset>
			<?php endif; ?>
			<div class="hsc-fit-warning" id="hsc-fit-warning" aria-live="polite"></div>
			<div class="hsc-pet-reminder" id="hsc-pet-reminder" aria-live="polite"></div>
			<div class="hsc-field">
				<label for="hsc-score"><?php esc_html_e( 'HSC vulnerability score (optional)', 'hsc-bed-tracker' ); ?></label>
				<input type="number" id="hsc-score" name="vuln_score" value="<?php echo esc_attr( (string) ( $prev['vuln_score'] ?? '' ) ); ?>" min="0" max="999" inputmode="numeric">
			</div>
			<div class="hsc-field">
				<label for="hsc-note"><?php esc_html_e( 'Short note for the shelter (optional)', 'hsc-bed-tracker' ); ?></label>
				<textarea id="hsc-note" name="note" rows="3" maxlength="200" aria-describedby="hsc-privacy"><?php echo esc_textarea( (string) ( $prev['note'] ?? '' ) ); ?></textarea>
			</div>
			<button type="submit" class="hsc-btn hsc-btn--primary hsc-btn--wide" data-hsc-submit><?php echo esc_html( $same_day ? __( 'Place today: take this bed', 'hsc-bed-tracker' ) : ( $bed ? __( 'Hold this bed', 'hsc-bed-tracker' ) : __( 'Add to referral list', 'hsc-bed-tracker' ) ) ); ?></button>
		</form>
		<?php if ( $retry ) : ?>
			</details>
		<?php endif; ?>
		<?php
		return '<div class="hsc-app">' . $out . ob_get_clean() . '</div>';
	}

	/**
	 * Shown after a hold couldn't be placed but the household can still join the shelter's list:
	 * one button adds it with the details already entered.
	 */
	private static function retry_box( array $data, int $program_id ): string {
		$fields = '';
		foreach ( array( 'program_id', 'hmis_id', 'adults', 'children', 'vuln_score', 'note' ) as $key ) {
			$fields .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $key ), esc_attr( (string) ( $data[ $key ] ?? '' ) ) );
		}
		$fields .= '<input type="hidden" name="bed_group_id" value="0">';
		foreach ( (array) ( $data['needs'] ?? array() ) as $need ) {
			$fields .= '<input type="hidden" name="needs[]" value="' . esc_attr( (string) $need ) . '">';
		}
		foreach ( (array) ( $data['accepted'] ?? array() ) as $gid ) {
			$fields .= '<input type="hidden" name="accepted[]" value="' . (int) $gid . '">';
		}
		$household = (object) array(
			'adults'   => (int) ( $data['adults'] ?? 1 ),
			'children' => (int) ( $data['children'] ?? 0 ),
			'needs'    => implode( ',', (array) ( $data['needs'] ?? array() ) ),
		);
		$types = array_map( 'get_the_title', HSC_BT_Referrals::clean_types( (array) ( $data['accepted'] ?? array() ), $program_id ) );
		ob_start();
		?>
		<section class="hsc-card hsc-retry" id="hsc-retry" aria-labelledby="hsc-retry-title">
			<h3 id="hsc-retry-title"><?php esc_html_e( 'Add to the referral list instead', 'hsc-bed-tracker' ); ?></h3>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: HMIS client ID, 2: household, 3: shelter, 4: bed types */
						__( 'No bed was held. HMIS %1$s (%2$s) can go on the %3$s referral list now, for: %4$s. The shelter can hold space for them when it opens.', 'hsc-bed-tracker' ),
						(string) $data['hmis_id'],
						HSC_BT_Referrals::household_text( $household ),
						get_the_title( $program_id ),
						implode( ', ', $types )
					)
				);
				?>
			</p>
			<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-form hsc-form--inline">
				<?php HSC_BT_Actions::form_fields( 'hsc_create_referral' ); ?>
				<?php echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<button type="submit" class="hsc-btn hsc-btn--primary"><?php esc_html_e( 'Add to referral list', 'hsc-bed-tracker' ); ?></button>
			</form>
			<p class="hsc-help"><?php esc_html_e( 'Press the button once. You will go to the shelter\'s referral list, with this household on it. To try the hold again with different details instead, open “Change the details and try the hold again” below.', 'hsc-bed-tracker' ); ?></p>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/* ---------- Referral lists ---------- */

	public static function referrals(): string {
		if ( ! current_user_can( 'hsc_view_board' ) ) {
			return self::denied();
		}
		if ( HSC_BT_Access::is_viewer() ) {
			return '<div class="hsc-app">' . self::staff_nav( '' ) . self::denied( __( 'Referral lists are only for shelter staff, navigators, outreach and HSC leads.', 'hsc-bed-tracker' ) ) . '</div>';
		}
		$out        = self::staff_nav( 'referrals' );
		$program_id = isset( $_GET['program'] ) ? absint( $_GET['program'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification

		if ( $program_id ) {
			if ( ! HSC_BT_Data::can_view_referrals( $program_id ) ) {
				return '<div class="hsc-app">' . $out . self::denied( __( 'You can only see your own agency\'s referral lists.', 'hsc-bed-tracker' ) ) . '</div>';
			}
			$show_closed = ! empty( $_GET['closed'] ); // phpcs:ignore WordPress.Security.NonceVerification
			return '<div class="hsc-app">' . $out . self::referral_list( $program_id, $show_closed ) . '</div>';
		}

		// Overview.
		$counts = HSC_BT_Referrals::open_counts();
		$all      = current_user_can( 'hsc_view_all_referrals' );
		$programs = $all ? HSC_BT_Data::all_programs( 'beds' ) : HSC_BT_Data::my_programs();

		// Shelter staff with several programs: every list on one page, with links to jump to each.
		$mine = $all ? array() : array_values( array_filter( $programs, static fn( $p ) => ! HSC_BT_Data::is_dropin( $p->ID ) ) );
		if ( count( $mine ) > 1 ) {
			$out .= '<h2>' . esc_html__( 'Referral lists', 'hsc-bed-tracker' ) . '</h2><nav aria-label="' . esc_attr__( 'Jump to a list', 'hsc-bed-tracker' ) . '"><ul class="hsc-linklist">';
			foreach ( $mine as $p ) {
				$n    = (int) ( $counts[ $p->ID ] ?? 0 );
				/* translators: %d: households */
				$out .= sprintf( '<li><a href="#list-%1$d">%2$s</a> <span class="hsc-count">%3$s</span></li>', (int) $p->ID, esc_html( get_the_title( $p ) ), esc_html( sprintf( _n( '%d household', '%d households', $n, 'hsc-bed-tracker' ), $n ) ) );
			}
			$out .= '</ul></nav>';
			foreach ( $mine as $p ) {
				$out .= '<section class="hsc-program-list" id="list-' . (int) $p->ID . '">' . self::referral_list( (int) $p->ID, false ) . '</section>';
			}
			return '<div class="hsc-app">' . $out . '</div>';
		}

		$out .= '<h2>' . esc_html( $all ? __( 'Shelter lists', 'hsc-bed-tracker' ) : __( 'Referral lists', 'hsc-bed-tracker' ) ) . '</h2>';
		if ( current_user_can( 'hsc_place_holds' ) ) {
			$out .= '<p class="hsc-help">' . sprintf(
				/* translators: %s: link to My referrals */
				esc_html__( 'Each shelter\'s waiting list, in the order the shelter set. For the households you referred, see %s.', 'hsc-bed-tracker' ),
				'<a href="' . esc_url( HSC_BT_Install::page_url( 'mine' ) ) . '">' . esc_html__( 'My referrals', 'hsc-bed-tracker' ) . '</a>'
			) . '</p>';
		}
		if ( ! $programs ) {
			return '<div class="hsc-app">' . $out . '<p>' . esc_html__( 'No programs yet.', 'hsc-bed-tracker' ) . '</p></div>';
		}
		// Grouped by shelter (agency), so "Men's pod" reads as Kitsap Rescue Mission's list.
		$by_shelter = array();
		foreach ( $programs as $p ) {
			if ( HSC_BT_Data::is_dropin( $p->ID ) ) {
				continue;
			}
			$by_shelter[ HSC_BT_Data::term_list( $p->ID, 'hsc_agency' ) ][] = $p;
		}
		uksort( $by_shelter, static fn( $a, $b ) => ( '' === $a ) <=> ( '' === $b ) ?: strcasecmp( $a, $b ) );
		foreach ( $by_shelter as $shelter => $list ) {
			$hid  = 'shelter-' . sanitize_title( '' === $shelter ? 'other' : $shelter );
			$out .= '<section class="hsc-group" aria-labelledby="' . esc_attr( $hid ) . '"><h3 id="' . esc_attr( $hid ) . '" class="hsc-group__title">'
				. esc_html( '' === $shelter ? __( 'Other shelters', 'hsc-bed-tracker' ) : $shelter ) . '</h3><ul class="hsc-linklist">';
			foreach ( $list as $p ) {
				$n    = (int) ( $counts[ $p->ID ] ?? 0 );
				$out .= sprintf(
					'<li><a href="%s">%s</a> <span class="hsc-count">%s</span></li>',
					esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => $p->ID ) ) ),
					esc_html( get_the_title( $p ) ),
					/* translators: %d: households */
					esc_html( sprintf( _n( '%d household', '%d households', $n, 'hsc-bed-tracker' ), $n ) )
				);
			}
			$out .= '</ul></section>';
		}
		return '<div class="hsc-app">' . $out . '</div>';
	}

	/** A navigator's own open referrals across all shelters, grouped by shelter, plus recent outcomes. */
	public static function my_referrals(): string {
		if ( ! current_user_can( 'hsc_place_holds' ) ) {
			return self::denied();
		}
		$user = get_current_user_id();
		$open = HSC_BT_Referrals::for_creator( $user );
		$out  = self::staff_nav( 'mine' );
		$out .= '<h2>' . esc_html__( 'My referrals', 'hsc-bed-tracker' ) . '</h2>';
		$out .= '<p class="hsc-help">' . sprintf(
			/* translators: %s: link to Shelter lists */
			esc_html__( 'Households you referred or placed that are still open, by shelter. Only the shelter can change the bed or the order; call them if something needs to change. To see whole waiting lists, go to %s.', 'hsc-bed-tracker' ),
			'<a href="' . esc_url( HSC_BT_Install::page_url( 'referrals' ) ) . '">' . esc_html__( 'Shelter lists', 'hsc-bed-tracker' ) . '</a>'
		) . '</p>';

		if ( ! $open ) {
			$out .= '<p>' . sprintf(
				/* translators: %s: link to the bed board */
				esc_html__( 'You have no open referrals. Find a bed on the %s.', 'hsc-bed-tracker' ),
				'<a href="' . esc_url( HSC_BT_Install::page_url( 'board' ) ) . '">' . esc_html__( 'bed board', 'hsc-bed-tracker' ) . '</a>'
			) . '</p>';
		}

		// Same-day placements still waiting for their HMIS ID (open or already moved in).
		$to_add = HSC_BT_Referrals::hmis_to_follow( $user );
		if ( $to_add ) {
			$late = count( array_filter( $to_add, array( 'HSC_BT_Referrals', 'hmis_late' ) ) );
			$out .= '<section class="hsc-hmis-todo' . ( $late ? ' hsc-hmis-todo--late' : '' ) . '" aria-labelledby="hsc-hmis-todo-title"><h3 id="hsc-hmis-todo-title">' . esc_html(
				/* translators: %d: households */
				sprintf( _n( 'HMIS ID to add (%d)', 'HMIS IDs to add (%d)', count( $to_add ), 'hsc-bed-tracker' ), count( $to_add ) )
			) . '</h3><ul class="hsc-list">';
			foreach ( $to_add as $r ) {
				$stages = HSC_BT_Referrals::stages();
				$out   .= '<li class="hsc-card" id="hmis-task-' . (int) $r->id . '"><p><strong>' . esc_html( HSC_BT_Data::program_label( (int) $r->program_id ) ) . '</strong>: '
					. esc_html( HSC_BT_Referrals::household_text( $r ) ) . ' · '
					. esc_html( $stages[ $r->stage ] ?? $r->stage ) . ' · '
					/* translators: %s: date */
					. esc_html( sprintf( __( 'placed %s', 'hsc-bed-tracker' ), wp_date( 'D, M j', strtotime( $r->created_at . ' UTC' ) ) ) ) . '</p>'
					. self::hmis_form( $r, 'hmis-todo' ) . '</li>';
			}
			$out .= '</ul></section>';
		}

		// Needs attention: a short list of links to the cards below.
		$attention = array();
		$reminders = array();
		$pet_text  = __( 'Has a pet, and this shelter does not take pets: plan for the pet', 'hsc-bed-tracker' );
		foreach ( $open as $r ) {
			$why = HSC_BT_Referrals::attention_reasons( $r );
			// A pet never rules out a shelter: it is a reminder (amber), not a problem (red).
			if ( in_array( $pet_text, $why, true ) ) {
				$reminders[ (int) $r->id ] = $pet_text;
				$why                       = array_values( array_diff( $why, array( $pet_text ) ) );
			}
			if ( $why ) {
				$attention[ (int) $r->id ] = $why;
			}
		}
		if ( $reminders ) {
			$out .= '<section class="hsc-reminders" aria-labelledby="hsc-reminders-title"><h3 id="hsc-reminders-title">' . esc_html__( 'Reminders', 'hsc-bed-tracker' ) . '</h3><ul>';
			foreach ( $open as $r ) {
				if ( isset( $reminders[ (int) $r->id ] ) ) {
					$out .= sprintf(
						'<li><a href="#referral-%1$d">%2$s</a>: %3$s</li>',
						(int) $r->id,
						/* translators: 1: "HMIS 1234" or "HMIS ID to follow", 2: shelter */
						esc_html( sprintf( __( '%1$s at %2$s', 'hsc-bed-tracker' ), HSC_BT_Referrals::who( $r ), HSC_BT_Data::program_label( (int) $r->program_id, true ) ) ),
						esc_html( $reminders[ (int) $r->id ] )
					);
				}
			}
			$out .= '</ul></section>';
		}
		if ( $attention ) {
			$out .= '<section class="hsc-attention" aria-labelledby="hsc-attention-title"><h3 id="hsc-attention-title">' . esc_html(
				/* translators: %d: households */
				sprintf( _n( 'Needs attention (%d)', 'Needs attention (%d)', count( $attention ), 'hsc-bed-tracker' ), count( $attention ) )
			) . '</h3><ul>';
			foreach ( $open as $r ) {
				if ( isset( $attention[ (int) $r->id ] ) ) {
					$out .= sprintf(
						'<li><a href="#referral-%1$d">%2$s</a>: %3$s</li>',
						(int) $r->id,
						/* translators: 1: "HMIS 1234" or "HMIS ID to follow", 2: shelter */
						esc_html( sprintf( __( '%1$s at %2$s', 'hsc-bed-tracker' ), HSC_BT_Referrals::who( $r ), HSC_BT_Data::program_label( (int) $r->program_id, true ) ) ),
						esc_html( implode( '; ', $attention[ (int) $r->id ] ) )
					);
				}
			}
			$out .= '</ul></section>';
		}

		// One section per shelter; within it, households in the shelter's list order.
		$by_program = array();
		foreach ( $open as $r ) {
			$by_program[ (int) $r->program_id ][] = $r;
		}
		uksort( $by_program, static fn( $a, $b ) => strcasecmp( get_the_title( $a ), get_the_title( $b ) ) );
		foreach ( $by_program as $pid => $rows ) {
			// Same order as the shelter's list: #1 first.
			$all_rows = HSC_BT_Referrals::for_program( $pid );
			$place    = HSC_BT_Referrals::list_order( $pid, $all_rows );
			usort( $rows, static fn( $a, $b ) => ( $place[ (int) $a->id ] ?? PHP_INT_MAX ) <=> ( $place[ (int) $b->id ] ?? PHP_INT_MAX ) ?: strcmp( $a->created_at, $b->created_at ) );
			$hid  = 'mine-program-' . $pid;
			$out .= '<section class="hsc-group" aria-labelledby="' . esc_attr( $hid ) . '">';
			$phone = HSC_BT_Data::phone( $pid );
			$out  .= sprintf(
				'<h3 id="%1$s" class="hsc-group__title">%2$s <span class="hsc-count">%3$s</span></h3><p>%7$s%6$s<a href="%4$s">%5$s</a></p>',
				esc_attr( $hid ),
				esc_html( get_the_title( $pid ) ),
				/* translators: %d: households */
				esc_html( sprintf( _n( '%d household', '%d households', count( $rows ), 'hsc-bed-tracker' ), count( $rows ) ) ),
				esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => $pid ) ) ),
				/* translators: %s: shelter */
				esc_html( sprintf( __( 'Open the %s list', 'hsc-bed-tracker' ), get_the_title( $pid ) ) ),
				$phone ? esc_html__( 'Call:', 'hsc-bed-tracker' ) . ' ' . self::phone_link( $phone ) . ' · ' : '',
				HSC_BT_Data::term_list( $pid, 'hsc_agency' ) ? esc_html( HSC_BT_Data::term_list( $pid, 'hsc_agency' ) ) . ' · ' : ''
			);
			$out .= '<ul class="hsc-list">';
			foreach ( $rows as $r ) {
				// The card shows its place on each of its lists, so the navigator can tell the client.
				if ( isset( $attention[ (int) $r->id ] ) ) {
					$out .= '<li>' . self::referral_card( $r, false, 0, 0, 0, $all_rows ) . '</li>';
					continue;
				}
				// Nothing to do: one line, with the full card behind it.
				$stages = HSC_BT_Referrals::stages();
				$bits   = HSC_BT_Referrals::holds_bed( $r ) ? array( HSC_BT_Rooms::place_label( (int) $r->bed_group_id, (string) $r->room ) ) : array();
				foreach ( HSC_BT_Referrals::holds_bed( $r ) ? array() : HSC_BT_Referrals::places( $r, $all_rows ) as $g => $pl ) {
					/* translators: 1: bed type, 2: place, 3: list size */
					$bits[] = sprintf( __( '%1$s #%2$d of %3$d', 'hsc-bed-tracker' ), HSC_BT_Data::plain_title( $g ), $pl[0], $pl[1] );
				}
				$out .= sprintf(
					'<li><details class="hsc-details hsc-referral-fold" id="referral-%1$d-fold"><summary><span class="hsc-referral-fold__id">%2$s</span> <span class="hsc-badge hsc-badge--stage-%3$s">%4$s</span><span class="hsc-referral-fold__places">%5$s</span></summary>%6$s</details></li>',
					(int) $r->id,
					/* translators: %s: HMIS client ID */
					esc_html( HSC_BT_Referrals::who( $r ) ),
					esc_attr( $r->stage ),
					esc_html( $stages[ $r->stage ] ?? $r->stage ),
					esc_html( implode( '; ', $bits ) ),
					self::referral_card( $r, false, 0, 0, 0, $all_rows )
				);
			}
			$out .= '</ul></section>';
		}

		// Recent outcomes, so a navigator learns what happened after the shelter closed one.
		$closed = HSC_BT_Referrals::for_creator_closed( $user, 14 );
		if ( $closed ) {
			$reasons = HSC_BT_Referrals::close_reasons() + array( 'auto_closed' => __( 'Closed automatically (no update)', 'hsc-bed-tracker' ), 'moved_in' => __( 'Moved in', 'hsc-bed-tracker' ) );
			$out    .= '<section class="hsc-closed" aria-labelledby="hsc-closed-title"><h3 id="hsc-closed-title">' . esc_html__( 'Closed in the last 14 days', 'hsc-bed-tracker' ) . '</h3><ul class="hsc-linklist">';
			foreach ( $closed as $r ) {
				$out .= sprintf(
					'<li>%1$s, %2$s: <strong>%3$s</strong> <span class="hsc-count">%4$s</span></li>',
					/* translators: %s: HMIS client ID */
					esc_html( HSC_BT_Referrals::who( $r ) ),
					esc_html( HSC_BT_Data::program_label( (int) $r->program_id, true ) ),
					esc_html( $reasons[ $r->close_reason ] ?? ( HSC_BT_Referrals::stages()[ $r->stage ] ?? $r->stage ) ),
					esc_html( wp_date( get_option( 'date_format' ), strtotime( $r->closed_at . ' UTC' ) ) )
				);
			}
			$out .= '</ul></section>';
		}
		return '<div class="hsc-app">' . $out . '</div>';
	}

	/**
	 * Every open referral at every shelter, from every navigator, outreach worker and shelter,
	 * grouped by shelter like My referrals. For staff who can see every shelter's list; never Viewers.
	 * Filters (plain GET form, works without JavaScript): shelter, referred by, HMIS ID.
	 */
	public static function all_referrals(): string {
		if ( ! current_user_can( 'hsc_view_all_referrals' ) || HSC_BT_Access::is_viewer() ) {
			if ( ! is_user_logged_in() ) {
				return self::denied();
			}
			return '<div class="hsc-app">' . self::staff_nav( '' ) . self::denied( __( 'All referrals is only for navigators, outreach and HSC leads.', 'hsc-bed-tracker' ) ) . '</div>';
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$f_program = isset( $_GET['shelter'] ) ? absint( $_GET['shelter'] ) : 0;
		$f_user    = isset( $_GET['by'] ) ? absint( $_GET['by'] ) : 0;
		$find      = isset( $_GET['find'] ) ? HSC_BT_Referrals::clean_hmis_id( (string) wp_unslash( $_GET['find'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		$all = HSC_BT_Referrals::all_open();
		$out = self::staff_nav( 'all' );
		$out .= '<h2>' . esc_html__( 'All referrals', 'hsc-bed-tracker' ) . '</h2>';
		$out .= '<p class="hsc-help">' . sprintf(
			/* translators: 1: link to My referrals, 2: link to Shelter lists */
			esc_html__( 'Every household still open at every shelter, whoever referred or placed them, by shelter. For just your own, see %1$s. For a shelter\'s list in its order, see %2$s.', 'hsc-bed-tracker' ),
			'<a href="' . esc_url( HSC_BT_Install::page_url( 'mine' ) ) . '">' . esc_html__( 'My referrals', 'hsc-bed-tracker' ) . '</a>',
			'<a href="' . esc_url( HSC_BT_Install::page_url( 'referrals' ) ) . '">' . esc_html__( 'Shelter lists', 'hsc-bed-tracker' ) . '</a>'
		) . '</p>';

		// Filter choices come from the open referrals themselves, so nothing leads to an empty page.
		$programs = array();
		$people   = array();
		foreach ( $all as $r ) {
			$programs[ (int) $r->program_id ] = HSC_BT_Data::program_label( (int) $r->program_id );
			$uid                              = HSC_BT_Referrals::referrer_id( $r );
			if ( ! isset( $people[ $uid ] ) ) {
				$u              = get_userdata( $uid );
				$people[ $uid ] = $u ? $u->display_name : __( 'Former staff member', 'hsc-bed-tracker' );
			}
		}
		asort( $programs, SORT_NATURAL | SORT_FLAG_CASE );
		asort( $people, SORT_NATURAL | SORT_FLAG_CASE );

		$out .= '<form class="hsc-find hsc-filters-all" method="get" role="search" aria-label="' . esc_attr__( 'Filter all referrals', 'hsc-bed-tracker' ) . '">';
		$out .= '<div class="hsc-field"><label for="hsc-all-shelter">' . esc_html__( 'Shelter', 'hsc-bed-tracker' ) . '</label><select id="hsc-all-shelter" name="shelter"><option value="0">' . esc_html__( 'All shelters', 'hsc-bed-tracker' ) . '</option>';
		foreach ( $programs as $pid => $label ) {
			$out .= '<option value="' . (int) $pid . '"' . selected( $f_program, $pid, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$out .= '</select></div>';
		$out .= '<div class="hsc-field"><label for="hsc-all-by">' . esc_html__( 'Referred or placed by', 'hsc-bed-tracker' ) . '</label><select id="hsc-all-by" name="by"><option value="0">' . esc_html__( 'Anyone', 'hsc-bed-tracker' ) . '</option>';
		foreach ( $people as $uid => $name ) {
			$out .= '<option value="' . (int) $uid . '"' . selected( $f_user, $uid, false ) . '>' . esc_html( $name ) . '</option>';
		}
		$out .= '</select></div>';
		$out .= '<div class="hsc-field"><label for="hsc-all-find">' . esc_html__( 'Find HMIS ID', 'hsc-bed-tracker' ) . '</label><input type="search" id="hsc-all-find" name="find" value="' . esc_attr( $find ) . '" autocomplete="off"></div>';
		$out .= '<button type="submit" class="hsc-btn hsc-btn--secondary">' . esc_html__( 'Show', 'hsc-bed-tracker' ) . '</button>';
		$filtered = $f_program || $f_user || '' !== $find;
		if ( $filtered ) {
			$out .= ' <a class="hsc-btn hsc-btn--link" href="' . esc_url( HSC_BT_Install::page_url( 'all' ) ) . '">' . esc_html__( 'Show everyone', 'hsc-bed-tracker' ) . '</a>';
		}
		$out .= '</form>';

		$open = array_values(
			array_filter(
				$all,
				static fn( $r ) => ( ! $f_program || (int) $r->program_id === $f_program )
					&& ( ! $f_user || HSC_BT_Referrals::referrer_id( $r ) === $f_user || (int) $r->created_by === $f_user )
					&& ( '' === $find || false !== stripos( (string) $r->hmis_id, $find ) )
			)
		);
		$by_program = array();
		foreach ( $open as $r ) {
			$by_program[ (int) $r->program_id ][] = $r;
		}
		$out .= '<p class="hsc-help" role="status">' . esc_html(
			sprintf(
				/* translators: 1: households, 2: shelters */
				__( '%1$s open at %2$s.', 'hsc-bed-tracker' ),
				/* translators: %d: households */
				sprintf( _n( '%d household', '%d households', count( $open ), 'hsc-bed-tracker' ), count( $open ) ),
				/* translators: %d: shelters */
				sprintf( _n( '%d shelter', '%d shelters', count( $by_program ), 'hsc-bed-tracker' ), count( $by_program ) )
			)
		) . '</p>';
		if ( ! $open ) {
			$out .= '<p>' . esc_html( $filtered ? __( 'No open referrals match. Try Show everyone.', 'hsc-bed-tracker' ) : __( 'No households are open at any shelter.', 'hsc-bed-tracker' ) ) . '</p>';
			return '<div class="hsc-app">' . $out . '</div>';
		}

		// Needs attention: links to the cards below (pets are reminders, not problems).
		$pet_text  = __( 'Has a pet, and this shelter does not take pets: plan for the pet', 'hsc-bed-tracker' );
		$attention = array();
		foreach ( $open as $r ) {
			$why = array_values( array_diff( HSC_BT_Referrals::attention_reasons( $r ), array( $pet_text ) ) );
			if ( $why ) {
				$attention[ (int) $r->id ] = $why;
			}
		}
		if ( $attention ) {
			$out .= '<details class="hsc-details hsc-attention"><summary><h3 id="hsc-all-attention-title">' . esc_html(
				/* translators: %d: households */
				sprintf( _n( 'Needs attention (%d)', 'Needs attention (%d)', count( $attention ), 'hsc-bed-tracker' ), count( $attention ) )
			) . '</h3></summary><ul>';
			foreach ( $open as $r ) {
				if ( isset( $attention[ (int) $r->id ] ) ) {
					$out .= sprintf(
						'<li><a href="#referral-%1$d">%2$s</a>: %3$s</li>',
						(int) $r->id,
						/* translators: 1: "HMIS 1234" or "HMIS ID to follow", 2: shelter */
						esc_html( sprintf( __( '%1$s at %2$s', 'hsc-bed-tracker' ), HSC_BT_Referrals::who( $r ), HSC_BT_Data::program_label( (int) $r->program_id, true ) ) ),
						esc_html( implode( '; ', $attention[ (int) $r->id ] ) )
					);
				}
			}
			$out .= '</ul></details>';
		}

		$order   = array_map( static fn( $p ) => (int) $p->ID, HSC_BT_Data::by_shelter( array_filter( array_map( 'get_post', array_keys( $by_program ) ) ) ) );
		$order   = array_merge( $order, array_diff( array_keys( $by_program ), $order ) );
		$out    .= count( $order ) >= 3 ? self::jump_list( array_filter( array_map( 'get_post', $order ) ), 'all-program-' ) : '';
		$stages  = HSC_BT_Referrals::stages();
		foreach ( $order as $pid ) {
			$rows = $by_program[ $pid ];
			// Same order as the shelter's list: #1 first.
			$all_rows = HSC_BT_Referrals::for_program( $pid );
			$place    = HSC_BT_Referrals::list_order( $pid, $all_rows );
			usort( $rows, static fn( $a, $b ) => ( $place[ (int) $a->id ] ?? PHP_INT_MAX ) <=> ( $place[ (int) $b->id ] ?? PHP_INT_MAX ) ?: strcmp( $a->created_at, $b->created_at ) );
			$hid   = 'all-program-' . $pid . '-title';
			$phone = HSC_BT_Data::phone( $pid );
			$out  .= '<section class="hsc-group" id="all-program-' . (int) $pid . '" aria-labelledby="' . esc_attr( $hid ) . '">';
			$out  .= sprintf(
				'<h3 id="%1$s" class="hsc-group__title">%2$s%3$s <span class="hsc-count">%4$s</span></h3><p>%5$s<a href="%6$s">%7$s</a></p>',
				esc_attr( $hid ),
				self::shelter_kicker( $pid ),
				esc_html( get_the_title( $pid ) ),
				/* translators: %d: households */
				esc_html( sprintf( _n( '%d household', '%d households', count( $rows ), 'hsc-bed-tracker' ), count( $rows ) ) ),
				$phone ? esc_html__( 'Call:', 'hsc-bed-tracker' ) . ' ' . self::phone_link( $phone ) . ' · ' : '',
				esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => $pid ) ) ),
				/* translators: %s: shelter */
				esc_html( sprintf( __( 'Open the %s list', 'hsc-bed-tracker' ), HSC_BT_Data::program_label( $pid, true ) ) )
			);
			$out     .= '<ul class="hsc-list">';
			foreach ( $rows as $r ) {
				$uid  = HSC_BT_Referrals::referrer_id( $r );
				$by   = sprintf(
					HSC_BT_Referrals::is_same_day( $r )
						/* translators: %s: staff member */
						? __( 'placed by %s', 'hsc-bed-tracker' )
						/* translators: %s: staff member */
						: __( 'referred by %s', 'hsc-bed-tracker' ),
					$people[ $uid ] ?? __( 'Former staff member', 'hsc-bed-tracker' )
				);
				$bits = HSC_BT_Referrals::holds_bed( $r ) ? array( HSC_BT_Rooms::place_label( (int) $r->bed_group_id, (string) $r->room ) ) : array();
				foreach ( HSC_BT_Referrals::holds_bed( $r ) ? array() : HSC_BT_Referrals::places( $r, $all_rows ) as $g => $pl ) {
					/* translators: 1: bed type, 2: place, 3: list size */
					$bits[] = sprintf( __( '%1$s #%2$d of %3$d', 'hsc-bed-tracker' ), HSC_BT_Data::plain_title( $g ), $pl[0], $pl[1] );
				}
				$bits[] = $by;
				$needs  = isset( $attention[ (int) $r->id ] );
				$out   .= sprintf(
					'<li><details class="hsc-details hsc-referral-fold" id="referral-%1$d-fold"%7$s><summary><span class="hsc-referral-fold__id">%2$s</span> <span class="hsc-badge hsc-badge--stage-%3$s">%4$s</span>%8$s<span class="hsc-referral-fold__places">%5$s</span></summary>%6$s</details></li>',
					(int) $r->id,
					esc_html( HSC_BT_Referrals::who( $r ) ),
					esc_attr( $r->stage ),
					esc_html( $stages[ $r->stage ] ?? $r->stage ),
					esc_html( implode( '; ', $bits ) ),
					self::referral_card( $r, false, 0, 0, 0, $all_rows ),
					$needs ? ' open' : '',
					$needs ? ' <span class="hsc-badge hsc-badge--red">' . esc_html__( 'Needs attention', 'hsc-bed-tracker' ) . '</span>' : ''
				);
			}
			$out .= '</ul></section>';
		}
		return '<div class="hsc-app">' . $out . '</div>';
	}

	private static function referral_list( int $program_id, bool $show_closed ): string {
		$rows     = HSC_BT_Referrals::for_program( $program_id, $show_closed );
		$autoclose = (int) HSC_BT_Data::meta( $program_id, 'autoclose_days' );

		$out  = '<h2>' . esc_html(
			/* translators: %s: program name */
			sprintf( __( 'Referral list: %s', 'hsc-bed-tracker' ), get_the_title( $program_id ) )
		) . '</h2>';
		$agency = HSC_BT_Data::term_list( $program_id, 'hsc_agency' );
		if ( $agency ) {
			$out .= '<p class="hsc-card__agency">' . esc_html( $agency ) . '</p>';
		}
		$phone = HSC_BT_Data::phone( $program_id );
		if ( $phone && ! HSC_BT_Data::can_edit_program( $program_id ) ) {
			$out .= '<p class="hsc-card__phone">' . esc_html__( 'Shelter phone:', 'hsc-bed-tracker' ) . ' ' . self::phone_link( $phone ) . '</p>';
		}
		$contacts = HSC_BT_Data::can_edit_program( $program_id ) ? '' : self::staff_contacts_list( $program_id );
		if ( $contacts ) {
			$out .= '<details class="hsc-details"><summary>' . esc_html__( 'Staff contacts', 'hsc-bed-tracker' ) . '</summary>' . $contacts . '</details>';
		}
		// Find one household by HMIS ID (works without JavaScript: the list reloads filtered).
		// Viewers don't see HMIS IDs, so they get no search by ID either.
		$viewer = HSC_BT_Access::is_viewer();
		$find   = ! $viewer && isset( $_GET['find'] ) ? HSC_BT_Referrals::clean_hmis_id( (string) wp_unslash( $_GET['find'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $find ) {
			$rows = array_values( array_filter( $rows, static fn( $x ) => false !== stripos( (string) $x->hmis_id, $find ) ) );
		}
		$fid  = 'hsc-find-' . $program_id;
		$out .= $viewer ? '<p class="hsc-help">' . esc_html__( 'You can look but not change anything. HMIS IDs, notes and shelter staff phone numbers are hidden.', 'hsc-bed-tracker' ) . '</p>' : ( '<form class="hsc-find" method="get" role="search" aria-label="' . esc_attr__( 'Find a household', 'hsc-bed-tracker' ) . '">'
			. '<input type="hidden" name="program" value="' . (int) $program_id . '">'
			. ( $show_closed ? '<input type="hidden" name="closed" value="1">' : '' )
			. '<div class="hsc-field"><label for="' . esc_attr( $fid ) . '">' . esc_html__( 'Find HMIS ID', 'hsc-bed-tracker' ) . '</label>'
			. '<input type="search" id="' . esc_attr( $fid ) . '" name="find" value="' . esc_attr( $find ) . '" autocomplete="off"></div>'
			. '<button type="submit" class="hsc-btn hsc-btn--secondary">' . esc_html__( 'Find', 'hsc-bed-tracker' ) . '</button>'
			. ( '' !== $find ? ' <a class="hsc-btn hsc-btn--link" href="' . esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => $program_id ) ) ) . '">' . esc_html__( 'Show everyone', 'hsc-bed-tracker' ) . '</a>' : '' )
			. '</form>' );
		if ( '' !== $find ) {
			/* translators: 1: search, 2: number found */
			$out .= '<p class="hsc-help" role="status">' . esc_html( sprintf( _n( '%2$d household matches “%1$s”.', '%2$d households match “%1$s”.', count( $rows ), 'hsc-bed-tracker' ), $find, count( $rows ) ) ) . '</p>';
		}
		$out .= '<p class="hsc-help">' . esc_html(
			$autoclose
				/* translators: %d: days */
				? sprintf( _n( 'Households with no update for %d day are closed automatically.', 'Households with no update for %d days are closed automatically.', $autoclose, 'hsc-bed-tracker' ), $autoclose )
				: __( 'This list does not close entries automatically.', 'hsc-bed-tracker' )
		) . '</p>';

		$out .= '<p class="hsc-actions">';
		if ( current_user_can( 'hsc_place_holds' ) || HSC_BT_Data::can_edit_program( $program_id ) ) {
			$out .= sprintf( '<a class="hsc-btn hsc-btn--primary" href="%s">%s</a> ', esc_url( HSC_BT_Install::page_url( 'hold', array( 'program' => $program_id ) ) ), esc_html__( 'Add a household', 'hsc-bed-tracker' ) );
		}
		$out .= sprintf(
			'<a class="hsc-btn hsc-btn--link" href="%s">%s</a>',
			esc_url( HSC_BT_Install::page_url( 'referrals', $show_closed ? array( 'program' => $program_id ) : array( 'program' => $program_id, 'closed' => 1 ) ) ),
			esc_html( $show_closed ? __( 'Hide closed', 'hsc-bed-tracker' ) : __( 'Show closed', 'hsc-bed-tracker' ) )
		);
		$out .= '</p>';

		$open_rows   = array_filter( $rows, array( 'HSC_BT_Referrals', 'is_open' ) );
		$closed_rows = array_filter( $rows, static fn( $r ) => ! HSC_BT_Referrals::is_open( $r ) );

		if ( ! $open_rows ) {
			$out .= '<p>' . esc_html__( 'No households are waiting on this list.', 'hsc-bed-tracker' ) . '</p>';
		}

		// One ordered list per bed type. A household that can use several bed types is on each of
		// those lists: full details and actions on the first, a short entry on the others.
		$open_rows = array_values( $open_rows );
		$seen      = array();
		$groups    = HSC_BT_Data::bed_groups( $program_id );
		$out      .= '<p class="hsc-help">' . esc_html__( 'A household can be on more than one bed type\'s list. When it holds a bed, it shows only on that bed type\'s list. If the hold ends, it goes back on its other lists at its original place.', 'hsc-bed-tracker' ) . '</p>';
		foreach ( $groups as $grp ) {
			$g    = (int) $grp->ID;
			$list = HSC_BT_Referrals::list_rows( $program_id, $g, $open_rows );
			if ( ! $list ) {
				continue;
			}
			$total = count( $list );
			$gid   = 'group-' . $program_id . '-' . $g;
			$out  .= '<section class="hsc-group" aria-labelledby="' . esc_attr( $gid ) . '">';
			$out  .= '<h3 id="' . esc_attr( $gid ) . '" class="hsc-group__title">' . esc_html( get_the_title( $g ) ) . ' <span class="hsc-count">' . esc_html(
				HSC_BT_Rooms::is_flex( $g )
					/* translators: 1: households waiting, 2: open space, e.g. "Families: 1 room · Single adults: 2 spots" */
					? sprintf( _n( '%1$d household · %2$s', '%1$d households · %2$s', $total, 'hsc-bed-tracker' ), $total, HSC_BT_Data::open_text( $g ) )
					/* translators: 1: households waiting, 2: open beds */
					: sprintf( _n( '%1$d household · %2$d open now', '%1$d households · %2$d open now', $total, 'hsc-bed-tracker' ), $total, HSC_BT_Data::available( $g ) )
			) . '</span></h3>';
			$out .= '<ol class="hsc-list">';
			foreach ( $list as $i => $r ) {
				if ( isset( $seen[ (int) $r->id ] ) ) {
					$out .= '<li>' . self::referral_stub( $r, $g, $i + 1, $total, $seen[ (int) $r->id ] ) . '</li>';
				} else {
					$seen[ (int) $r->id ] = $g;
					$out                 .= '<li>' . self::referral_card( $r, false, $i + 1, $total, $g, $open_rows ) . '</li>';
				}
			}
			$out .= '</ol></section>';
		}

		if ( $show_closed ) {
			$out .= '<h3>' . esc_html__( 'Closed', 'hsc-bed-tracker' ) . '</h3>';
			if ( ! $closed_rows ) {
				$out .= '<p>' . esc_html__( 'No closed referrals.', 'hsc-bed-tracker' ) . '</p>';
			} else {
				$out .= '<ul class="hsc-list">';
				foreach ( $closed_rows as $r ) {
					$out .= '<li>' . self::referral_card( $r, false ) . '</li>';
				}
				$out .= '</ul>';
			}
		}
		return $out;
	}

	private static function date_text( ?string $ymd ): string {
		return $ymd ? wp_date( get_option( 'date_format' ), strtotime( $ymd . ' 12:00:00' ) ) : '';
	}

	/**
	 * One household card.
	 *
	 * @param object $r            Referral row.
	 * @param bool   $show_program Show the shelter name (for the "Households I referred" list).
	 * @param int    $rank         Place in its bed-type list (0 = don't show).
	 * @param int    $total        Size of that list.
	 * @param int    $list         The bed-type list this card is shown on (for Move up/down).
	 * @param array|null $rows     The shelter's open rows, if already loaded.
	 */
	private static function referral_card( object $r, bool $show_program, int $rank = 0, int $total = 0, int $list = 0, ?array $rows = null ): string {
		$id      = (int) $r->id;
		$stages  = HSC_BT_Referrals::stages();
		$open    = HSC_BT_Referrals::is_open( $r );
		$manage  = HSC_BT_Referrals::can_manage( $r );
		$release = HSC_BT_Referrals::can_release( $r );
		$flagged = $open && HSC_BT_Referrals::is_flagged( $r );
		$holding = HSC_BT_Referrals::holds_bed( $r );
		$moved   = HSC_BT_Referrals::moved_in_elsewhere( $r );
		$creator = get_userdata( (int) $r->created_by );
		$tid     = 'referral-' . $id . '-title';
		$level   = $show_program ? 'h3' : 'h4';
		$places  = $open ? HSC_BT_Referrals::places( $r, $rows ) : array();
		$reasons = HSC_BT_Referrals::close_reasons() + array( 'auto_closed' => __( 'Closed automatically (no update)', 'hsc-bed-tracker' ), 'moved_in' => __( 'Moved in', 'hsc-bed-tracker' ) );

		ob_start();
		?>
		<article class="hsc-card hsc-referral<?php echo $open ? '' : ' hsc-referral--closed'; ?>" id="referral-<?php echo (int) $id; ?>" aria-labelledby="<?php echo esc_attr( $tid ); ?>">
			<<?php echo $level; // phpcs:ignore WordPress.Security.EscapeOutput ?> id="<?php echo esc_attr( $tid ); ?>" class="hsc-card__title">
				<?php if ( $rank ) : ?>
					<span class="hsc-rank">
						<?php
						/* translators: 1: place in list, 2: list size */
						echo esc_html( sprintf( __( '#%1$d of %2$d', 'hsc-bed-tracker' ), $rank, $total ) );
						?>
					</span>
				<?php endif; ?>
				<?php
				/* translators: %s: HMIS client ID */
				echo esc_html( HSC_BT_Referrals::who( $r ) );
				?>
				<span class="hsc-badge hsc-badge--stage-<?php echo esc_attr( $r->stage ); ?>"><?php echo esc_html( $stages[ $r->stage ] ?? $r->stage ); ?></span>
				<?php if ( HSC_BT_Referrals::is_same_day( $r ) ) : ?>
					<span class="hsc-badge hsc-badge--same-day"><?php esc_html_e( 'Placed today by outreach', 'hsc-bed-tracker' ); ?></span>
				<?php endif; ?>
				<?php if ( $moved ) : ?>
					<span class="hsc-badge hsc-badge--moved-elsewhere"><?php esc_html_e( 'Moved in elsewhere', 'hsc-bed-tracker' ); ?></span>
				<?php endif; ?>
			</<?php echo $level; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<?php echo $moved ? self::moved_elsewhere_callout( $r, $moved, $release ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php if ( $flagged ) : ?>
				<p class="hsc-callout">
					<?php
					/* translators: %d: business days */
					echo esc_html( sprintf( __( 'Bed held for %d+ business days with no intake scheduled.', 'hsc-bed-tracker' ), (int) HSC_BT_Settings::get( 'hold_flag_days' ) ) );
					?>
				</p>
			<?php endif; ?>
			<?php $guide = $open && ! HSC_BT_Access::is_viewer(); // Placement advice is for people who place. ?>
			<?php echo $guide ? self::fit_callout( $r, $manage, $release ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php echo $guide ? self::reserved_callout( $r, $manage ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php echo $open && HSC_BT_Referrals::pet_warning( $r ) ? '<p class="hsc-callout hsc-callout--pet">' . esc_html( self::pet_text() ) . '</p>' : ''; ?>
			<?php $size_warning = $holding ? HSC_BT_Rooms::size_warning( $r ) : ''; ?>
			<?php echo $size_warning ? '<p class="hsc-callout hsc-callout--size">' . esc_html( $size_warning ) . '</p>' : ''; ?>
			<?php
			// One line for the household, so each card stays short on a phone.
			$line = array( HSC_BT_Referrals::household_text( $r ) );
			if ( null !== $r->vuln_score ) {
				/* translators: %d: vulnerability score */
				$line[] = sprintf( __( 'score %d', 'hsc-bed-tracker' ), (int) $r->vuln_score );
			}
			$days   = HSC_BT_Referrals::days_waiting( $r );
			/* translators: %d: days */
			$line[] = sprintf( _n( '%d day on list', '%d days on list', $days, 'hsc-bed-tracker' ), $days );
			// Who referred or placed the household, with their work phone and email to follow up.
			$referrer = ( $creator && ! ( HSC_BT_Referrals::is_same_day( $r ) && (int) $r->created_by === (int) $r->placed_by ) ) ? $creator : null;
			$placer   = HSC_BT_Referrals::is_same_day( $r ) ? get_userdata( (int) $r->placed_by ) : null;
			?>
			<p class="hsc-referral__line"><?php echo esc_html( implode( ' · ', $line ) ); ?></p>
			<dl class="hsc-summary hsc-summary--compact">
				<?php if ( $referrer ) : ?>
					<dt><?php esc_html_e( 'Referred by', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo self::staff_person( $referrer ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
				<?php endif; ?>
				<?php if ( $placer ) : ?>
					<dt><?php esc_html_e( 'Placed by', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo self::staff_person( $placer, __( 'outreach', 'hsc-bed-tracker' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
				<?php endif; ?>
				<?php if ( $show_program ) : ?>
					<dt><?php esc_html_e( 'Shelter', 'hsc-bed-tracker' ); ?></dt>
					<dd><a href="<?php echo esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => (int) $r->program_id ) ) . '#referral-' . $id ); ?>"><?php echo esc_html( HSC_BT_Data::program_label( (int) $r->program_id ) ); ?></a></dd>
				<?php endif; ?>
				<?php if ( $holding ) : ?>
					<dt><?php esc_html_e( 'Holding', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo esc_html( HSC_BT_Rooms::place_label( (int) $r->bed_group_id, (string) $r->room ) ); ?></dd>
				<?php elseif ( $open ) : ?>
					<dt><?php esc_html_e( 'Waiting for', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo esc_html( implode( ', ', array_map( 'get_the_title', HSC_BT_Referrals::accepted( $r ) ) ) ); ?></dd>
				<?php endif; ?>
				<?php if ( $places && ( ! $rank || count( $places ) > 1 ) ) : ?>
					<dt><?php esc_html_e( 'Place on list', 'hsc-bed-tracker' ); ?></dt>
					<dd>
						<?php
						$bits = array();
						foreach ( $places as $g => $pl ) {
							/* translators: 1: bed type, 2: place, 3: list size */
							$bits[] = sprintf( __( '%1$s: #%2$d of %3$d', 'hsc-bed-tracker' ), get_the_title( $g ), $pl[0], $pl[1] );
						}
						echo esc_html( implode( '; ', $bits ) );
						?>
					</dd>
				<?php endif; ?>
				<?php if ( $r->intake_date || $r->intake_done_on ) : ?>
					<dt><?php esc_html_e( 'Intake', 'hsc-bed-tracker' ); ?></dt>
					<dd>
						<?php
						$parts = array();
						if ( $r->intake_date ) {
							/* translators: %s: date */
							$parts[] = sprintf( __( 'Scheduled for %s', 'hsc-bed-tracker' ), self::date_text( $r->intake_date ) );
						}
						if ( $r->intake_done_on ) {
							/* translators: %s: date */
							$parts[] = sprintf( __( 'Done %s', 'hsc-bed-tracker' ), self::date_text( $r->intake_done_on ) );
						}
						echo esc_html( implode( '. ', $parts ) );
						?>
					</dd>
				<?php endif; ?>
				<?php if ( (int) $r->no_shows > 0 ) : ?>
					<dt><?php esc_html_e( 'No-shows', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo (int) $r->no_shows; ?></dd>
				<?php endif; ?>
				<?php if ( ! $open && $r->close_reason && isset( $reasons[ $r->close_reason ] ) ) : ?>
					<dt><?php esc_html_e( 'Reason', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo esc_html( $reasons[ $r->close_reason ] ); ?></dd>
				<?php endif; ?>
				<?php if ( '' !== (string) $r->note && ! HSC_BT_Access::is_viewer() ) : ?>
					<dt><?php esc_html_e( 'Note', 'hsc-bed-tracker' ); ?></dt>
					<dd><?php echo esc_html( $r->note ); ?></dd>
				<?php endif; ?>
			</dl>

			<?php
			if ( '' === (string) $r->hmis_id && ( $manage || $release ) ) {
				echo self::hmis_form( $r ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			if ( $open && ! $manage && $holding && HSC_BT_Referrals::can_move_in( $r ) ) {
				// Outreach who placed them same-day marks them moved in at drop-off.
				echo '<div class="hsc-actions">' . self::action_form( $r, 'moved_in', __( 'Moved in', 'hsc-bed-tracker' ), '', 'primary', HSC_BT_Referrals::who( $r ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<p class="hsc-help">' . esc_html(
					(int) $r->created_by === (int) $r->placed_by
						? __( 'Press Moved in when you drop them off. If they changed their mind, use Remove from list so the bed opens again.', 'hsc-bed-tracker' )
						// They were already waiting on this shelter's list: a No-show keeps their place there.
						: __( 'Press Moved in when you drop them off. They were already on this shelter\'s list, so if they changed their mind, call the shelter to mark a No-show: the bed opens again and they keep their place on the list.', 'hsc-bed-tracker' )
				) . '</p>';
			}
			if ( $open && $manage ) {
				echo self::referral_actions( $r, $rank, $total, $list ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			if ( $open && ( $manage || $release ) ) {
				echo self::referral_remove_and_note( $r, $manage ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			?>
		</article>
		<?php
		return (string) ob_get_clean();
	}

	/** "HMIS ID to follow": when it is due, and a small form to add it. */
	private static function hmis_form( object $r, string $prefix = 'hmis' ): string {
		$id   = (int) $r->id;
		$late = HSC_BT_Referrals::hmis_late( $r );
		$due  = wp_date( 'l, F j', strtotime( HSC_BT_Referrals::hmis_due( $r ) . ' 12:00' ) );
		$out  = '<div class="hsc-hmis-due' . ( $late ? ' hsc-hmis-due--late' : '' ) . '"><p>' . esc_html(
			$late
				/* translators: %s: date */
				? sprintf( __( 'HMIS ID late: it was due %s. Add it now.', 'hsc-bed-tracker' ), $due )
				/* translators: %s: date */
				: sprintf( __( 'HMIS ID to follow: add it by %s.', 'hsc-bed-tracker' ), $due )
		) . '</p>';
		$fields = sprintf(
			'<div class="hsc-field"><label for="%3$s-%1$d">%2$s</label><input type="text" id="%3$s-%1$d" name="hmis_id" required maxlength="32" pattern="[A-Za-z0-9\-]+" autocomplete="off"></div>',
			$id,
			esc_html__( 'HMIS client ID', 'hsc-bed-tracker' ),
			esc_attr( $prefix )
		);
		return $out . self::action_form( $r, 'set_hmis', __( 'Add HMIS ID', 'hsc-bed-tracker' ), $fields, 'primary' ) . '</div>';
	}

	/**
	 * Short entry for a household on its second (or later) list: place, stage, a link to the full
	 * card, and the shelter's Move up/down for this list.
	 */
	private static function referral_stub( object $r, int $list, int $rank, int $total, int $first ): string {
		$id     = (int) $r->id;
		$stages = HSC_BT_Referrals::stages();
		$out    = '<article class="hsc-card hsc-referral-stub" aria-labelledby="referral-' . $id . '-' . $list . '-title">';
		$out   .= '<h4 id="referral-' . $id . '-' . $list . '-title" class="hsc-card__title"><span class="hsc-rank">' . esc_html(
			/* translators: 1: place in list, 2: list size */
			sprintf( __( '#%1$d of %2$d', 'hsc-bed-tracker' ), $rank, $total )
		) . '</span> ' . esc_html(
			/* translators: %s: HMIS client ID */
			HSC_BT_Referrals::who( $r )
		) . ' <span class="hsc-badge hsc-badge--stage-' . esc_attr( $r->stage ) . '">' . esc_html( $stages[ $r->stage ] ?? $r->stage ) . '</span>'
			. ( HSC_BT_Referrals::moved_in_elsewhere( $r ) ? ' <span class="hsc-badge hsc-badge--moved-elsewhere">' . esc_html__( 'Moved in elsewhere', 'hsc-bed-tracker' ) . '</span>' : '' ) . '</h4>';
		$out   .= '<p>' . esc_html( HSC_BT_Referrals::household_text( $r ) ) . '. <a href="#referral-' . $id . '">' . esc_html(
			/* translators: %s: bed type */
			sprintf( HSC_BT_Access::is_viewer() ? __( 'Details on the %s list', 'hsc-bed-tracker' ) : __( 'Details and actions on the %s list', 'hsc-bed-tracker' ), get_the_title( $first ) )
		) . '</a></p>';
		if ( HSC_BT_Referrals::can_manage( $r ) && $total > 1 ) {
			$out .= self::order_buttons( $r, $rank, $total, $list );
		}
		return $out . '</article>';
	}

	/** Move up / Move down on one bed type's list. */
	private static function order_buttons( object $r, int $rank, int $total, int $list ): string {
		$who    = HSC_BT_Referrals::who( $r );
		$fields = '<input type="hidden" name="list" value="' . (int) $list . '">';
		$out    = '<div class="hsc-actions hsc-actions--order">';
		if ( $rank > 1 ) {
			$out .= self::action_form( $r, 'move_up', __( 'Move up', 'hsc-bed-tracker' ), $fields, 'secondary', $who );
		}
		if ( $rank < $total ) {
			$out .= self::action_form( $r, 'move_down', __( 'Move down', 'hsc-bed-tracker' ), $fields, 'secondary', $who );
		}
		return $out . '</div>';
	}

	/** Small form with one action button and optional extra fields. */
	private static function action_form( object $r, string $do, string $label, string $fields = '', string $style = 'primary', string $sr = '' ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo self::action_url(); // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="hsc-actionform">
			<?php HSC_BT_Actions::form_fields( 'hsc_update_referral' ); ?>
			<input type="hidden" name="referral_id" value="<?php echo (int) $r->id; ?>">
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
			<?php echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<button type="submit" class="hsc-btn hsc-btn--<?php echo esc_attr( $style ); ?>"><?php echo esc_html( $label ); ?><?php echo $sr ? '<span class="screen-reader-text"> ' . esc_html( $sr ) . '</span>' : ''; ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/** The shelter's action buttons for an open referral. */
	private static function referral_actions( object $r, int $rank, int $total, int $list = 0 ): string {
		$id      = (int) $r->id;
		$holding = HSC_BT_Referrals::holds_bed( $r );
		$who     = HSC_BT_Referrals::who( $r );
		$out     = '<div class="hsc-actions-block"><p class="hsc-actions-block__title">' . esc_html__( 'Next step', 'hsc-bed-tracker' ) . '</p><div class="hsc-actions">';

		// 1. Hold a bed (or move the hold). Bed types the household can use come first.
		$accepted = HSC_BT_Referrals::accepted( $r );
		$groups   = HSC_BT_Data::bed_groups( (int) $r->program_id );
		usort( $groups, static fn( $a, $b ) => (int) in_array( (int) $b->ID, $accepted, true ) <=> (int) in_array( (int) $a->ID, $accepted, true ) );
		$preselect = (int) ( $list ?: ( $accepted[0] ?? 0 ) );
		$open_fit  = 0; // Open places in the bed types this household can use.
		$whole     = HSC_BT_Rooms::is_whole( $r );
		if ( ! $holding || count( $groups ) > 1 ) {
			$options = '';
			foreach ( $groups as $g ) {
				$flex = HSC_BT_Rooms::is_flex( $g->ID );
				if ( $holding && (int) $g->ID === (int) $r->bed_group_id && ! $flex ) {
					continue;
				}
				$n = HSC_BT_Data::available_for( $g->ID, $r, true );
				if ( in_array( (int) $g->ID, $accepted, true ) ) {
					$open_fit += $n;
				}
				if ( ! $holding || (int) $g->ID !== (int) $r->bed_group_id ) {
					if ( $flex ) {
						$text = sprintf(
							/* translators: 1: bed type, 2: open rooms or spots */
							$whole ? _n( '%1$s: best room (%2$d room open)', '%1$s: best room (%2$d rooms open)', $n, 'hsc-bed-tracker' ) : _n( '%1$s: best room (%2$d spot open)', '%1$s: best room (%2$d spots open)', $n, 'hsc-bed-tracker' ),
							get_the_title( $g ),
							$n
						);
					} else {
						/* translators: 1: bed type, 2: open count */
						$text = sprintf( __( '%1$s (%2$d open)', 'hsc-bed-tracker' ), get_the_title( $g ), $n );
					}
					$options .= sprintf(
						'<option value="%d"%s>%s</option>',
						(int) $g->ID,
						selected( $preselect, (int) $g->ID, false ),
						esc_html( $text . self::type_option_notes( $r, (int) $g->ID ) )
					);
				}
				if ( $flex ) {
					// The shelter can also choose a specific room.
					$holds = HSC_BT_Rooms::holds_in( $g->ID );
					foreach ( HSC_BT_Rooms::rooms( $g->ID ) as $key => $room ) {
						if ( $holding && (int) $g->ID === (int) $r->bed_group_id && $key === (string) $r->room ) {
							continue;
						}
						$o = HSC_BT_Rooms::room_open( $room, $holds[ $key ] ?? array(), $id );
						if ( ! $o['family'] && $o['spots'] < 1 && ! ( 'empty' === $room['state'] && empty( $holds[ $key ] ) ) ) {
							continue;
						}
						$state = $o['family'] ? __( 'empty, for families', 'hsc-bed-tracker' ) : sprintf( /* translators: %d: spots */ _n( '%d spot for single adults', '%d spots for single adults', $o['spots'], 'hsc-bed-tracker' ), $o['spots'] );
						$options .= sprintf(
							'<option value="%s">%s</option>',
							esc_attr( (int) $g->ID . '|' . $key ),
							/* translators: 1: room, 2: size, 3: what is open */
							esc_html( sprintf( __( '%1$s (fits %2$d; %3$s)', 'hsc-bed-tracker' ), $room['name'], $room['size'], $state ) . ( $room['ada'] ? ' ' . __( '(ADA room)', 'hsc-bed-tracker' ) : '' ) )
						);
					}
				}
			}
			if ( $options ) {
				$fields = sprintf(
					'<div class="hsc-field"><label for="hold-%1$d">%2$s</label><select id="hold-%1$d" name="bed_group_id">%3$s</select></div>',
					$id,
					esc_html( $holding ? __( 'Move the hold to', 'hsc-bed-tracker' ) : __( 'Bed type', 'hsc-bed-tracker' ) ),
					$options
				);
				$form   = self::action_form( $r, 'hold', $holding ? __( 'Move hold', 'hsc-bed-tracker' ) : __( 'Hold this bed', 'hsc-bed-tracker' ), $fields, $holding ? 'secondary' : 'primary' );
				$out   .= $holding ? '' : $form;
				$move   = $holding ? '<details class="hsc-details"><summary>' . esc_html__( 'Move hold to another bed type', 'hsc-bed-tracker' ) . '</summary>' . $form . '</details>' : '';
				if ( ! $holding && $open_fit > 0 && in_array( $r->stage, array( 'intake_scheduled', 'intake_done' ), true ) ) {
					// Moving in today with no bed held yet: one tap holds the bed and moves them in.
					$movein = self::action_form(
						$r,
						'moved_in',
						__( 'Moved in', 'hsc-bed-tracker' ),
						sprintf(
							'<div class="hsc-field"><label for="movein-%1$d">%2$s</label><select id="movein-%1$d" name="bed_group_id">%3$s</select></div>',
							$id,
							esc_html__( 'Moved into', 'hsc-bed-tracker' ),
							$options
						),
						'primary',
						$who
					);
				}
			}
		}

		// 2. Schedule (or reschedule) intake: the date is required.
		if ( in_array( $r->stage, array( 'waiting', 'held', 'intake_scheduled' ), true ) ) {
			$fields = sprintf(
				'<div class="hsc-field"><label for="intake-%1$d">%2$s</label><input type="date" id="intake-%1$d" name="intake_date" value="%3$s" required></div>',
				$id,
				esc_html__( 'Intake appointment date', 'hsc-bed-tracker' ),
				esc_attr( (string) $r->intake_date )
			);
			$label  = 'intake_scheduled' === $r->stage ? __( 'Change intake date', 'hsc-bed-tracker' ) : __( 'Schedule intake', 'hsc-bed-tracker' );
			$out   .= self::action_form( $r, 'schedule', $label, $fields, 'intake_scheduled' === $r->stage ? 'secondary' : 'primary' );
		}
		$out .= '</div><div class="hsc-actions">';

		// 3. One-tap steps.
		if ( in_array( $r->stage, array( 'waiting', 'held', 'intake_scheduled' ), true ) ) {
			$out .= self::action_form( $r, 'intake_done', __( 'Intake done (today)', 'hsc-bed-tracker' ), '', 'primary', $who );
		}
		if ( $holding ) {
			$out .= self::action_form( $r, 'moved_in', __( 'Moved in', 'hsc-bed-tracker' ), '', 'primary', $who );
		} elseif ( isset( $movein ) ) {
			$out .= $movein;
		}
		$out .= '</div>';
		if ( ! $holding && 'intake_done' === $r->stage && ! isset( $movein ) ) {
			$out .= '<p class="hsc-help">' . esc_html__( 'Intake is done. No bed this household can use is open right now. Hold one when it opens, then mark them moved in.', 'hsc-bed-tracker' ) . '</p>';
		}

		// 4. Order within this bed type's list.
		if ( $total > 1 && $list ) {
			$out .= self::order_buttons( $r, $rank, $total, $list );
		}
		$out .= $move ?? '';

		// 5. No-show, on its own row away from the main steps. It can be undone for 15 minutes.
		if ( $holding || $r->intake_date ) {
			$out .= '<div class="hsc-actions hsc-actions--noshow"><p class="hsc-help">' . esc_html__( 'Didn\'t come to intake or move-in?', 'hsc-bed-tracker' ) . '</p>'
				. self::action_form( $r, 'no_show', __( 'No-show', 'hsc-bed-tracker' ), '', 'secondary', $who ) . '</div>';
		}
		return $out . '</div>';
	}

	/**
	 * Warn when the bed held (or the list the household is on) does not meet its needs,
	 * and name any open bed type at the shelter that does.
	 */
	private static function fit_callout( object $r, bool $manage, bool $release ): string {
		$holding = HSC_BT_Referrals::holds_bed( $r );
		$bad     = HSC_BT_Referrals::unmet_accepted( $r );
		if ( ! $bad ) {
			return '';
		}
		$parts = array();
		foreach ( $bad as $bed => $unmet ) {
			$parts[] = sprintf(
				/* translators: 1: needs, 2: bed type */
				$holding ? __( 'Check the bed: this household is listed as “%1$s”, but the bed it holds (%2$s) is not marked for that.', 'hsc-bed-tracker' ) : __( 'Check the list: this household is listed as “%1$s”, but %2$s is not marked for that.', 'hsc-bed-tracker' ),
				implode( '”, “', $unmet ),
				get_the_title( $bed )
			);
		}
		$text = implode( ' ', $parts );
		$fits = array_map(
			/* translators: 1: bed type, 2: open beds */
			static fn( $g ) => sprintf( __( '%1$s (%2$d open)', 'hsc-bed-tracker' ), get_the_title( $g ), HSC_BT_Data::available_for( $g->ID, $r ) ),
			HSC_BT_Referrals::fitting_open_beds( $r )
		);
		if ( $fits ) {
			/* translators: %s: list of bed types */
			$text .= ' ' . sprintf( __( 'Open now that fits: %s.', 'hsc-bed-tracker' ), implode( ', ', $fits ) );
		}
		if ( $manage ) {
			$text .= ' ' . __( 'Use “Bed types household can use”, “Move hold” or “Edit household” below.', 'hsc-bed-tracker' );
		} elseif ( $release ) {
			$text .= ' ' . __( 'If the needs are wrong, use “Edit household” below. If the bed type is wrong, call the shelter to change it.', 'hsc-bed-tracker' );
		} else {
			$text .= ' ' . __( 'Call the shelter to change the bed type.', 'hsc-bed-tracker' );
		}
		return '<p class="hsc-callout hsc-callout--fit">' . esc_html( $text ) . '</p>';
	}

	/** Shown under the needs checkboxes. */
	/**
	 * The household moved in at another shelter but is still on this list. It is not taken off
	 * automatically (they may have left, or the move-in was a mistake): staff check and remove it.
	 */
	private static function moved_elsewhere_callout( object $r, object $moved, bool $can_remove ): string {
		$text = HSC_BT_Referrals::moved_in_elsewhere_text( $moved );
		if ( HSC_BT_Access::is_viewer() ) {
			$next = '';
		} elseif ( $can_remove ) {
			$next = __( 'If they are still staying there, use “Remove from list” below (reason: Housed or sheltered elsewhere).', 'hsc-bed-tracker' );
		} else {
			$next = __( 'If they are still staying there, ask this shelter to remove them from its list.', 'hsc-bed-tracker' );
		}
		return '<p class="hsc-callout hsc-callout--moved"><strong>' . esc_html__( 'Already sheltered:', 'hsc-bed-tracker' ) . '</strong> ' . esc_html( trim( $text . ' ' . $next ) ) . '</p>';
	}

	private static function service_animal_help(): string {
		$ada = current_user_can( 'hsc_place_holds' ) && ! current_user_can( 'hsc_manage_all' )
			? __( 'ADA beds and rooms are only for households that need ADA, and a household that needs ADA can be held only there.', 'hsc-bed-tracker' )
			: __( 'A household that needs ADA can be held only in an ADA bed or ADA room.', 'hsc-bed-tracker' );
		return $ada . ' ' . __( 'Every shelter must accept service animals. Checking “Service animal” tells the shelter; it never rules out a bed. “Has a pet” never rules out a shelter either: if the shelter doesn\'t take pets, you\'ll see a reminder to plan for the pet.', 'hsc-bed-tracker' );
	}

	/** The pet warning (hold form, cards). */
	private static function pet_text(): string {
		return __( 'This household has a pet, and this shelter does not take pets. This does not stop the referral: plan for the pet before intake (a friend or family member, foster or boarding).', 'hsc-bed-tracker' );
	}

	/** Flag a hold on a bed kept for a need (ADA) this household doesn't have, once someone with that need is waiting. */
	private static function reserved_callout( object $r, bool $manage ): string {
		$waiting = HSC_BT_Referrals::reserved_flag( $r );
		if ( ! $waiting ) {
			return '';
		}
		$text = sprintf(
			/* translators: 1: bed type, 2: HMIS client IDs */
			__( '%1$s is kept for households that need it. This household doesn\'t, and these do and are now waiting: %2$s.', 'hsc-bed-tracker' ),
			HSC_BT_Rooms::place_label( (int) $r->bed_group_id, (string) $r->room ),
			implode( ', ', $waiting )
		);
		$text .= ' ' . ( $manage
			? __( 'Before move-in, consider using “Move hold” for this household and holding this bed for one of them.', 'hsc-bed-tracker' )
			: __( 'The shelter may move this household to another bed type before move-in.', 'hsc-bed-tracker' ) );
		return '<p class="hsc-callout hsc-callout--reserved">' . esc_html( $text ) . '</p>';
	}

	/** Suffixes for a bed-type option: doesn't meet needs, or kept for a household that needs it. */
	private static function type_option_notes( object $r, int $bed_group_id ): string {
		$out = '';
		if ( HSC_BT_Referrals::unmet_needs( $r, $bed_group_id ) ) {
			$out .= ' ' . __( '(does not meet needs)', 'hsc-bed-tracker' );
		}
		if ( HSC_BT_Referrals::reserved_error( $r, (int) $r->program_id, $bed_group_id, true ) ) {
			$out .= ' ' . __( '(kept for a waiting household that needs it)', 'hsc-bed-tracker' );
		}
		return $out;
	}

	/** "Bed types household can use" (shelter only), "Edit household", "Remove from list" with a reason, and the note editor. */
	private static function referral_remove_and_note( object $r, bool $manage ): string {
		$id      = (int) $r->id;
		$holding = HSC_BT_Referrals::holds_bed( $r );
		$out     = '';

		if ( $manage ) {
			$accepted = HSC_BT_Referrals::accepted( $r );
			$boxes    = '';
			foreach ( HSC_BT_Data::bed_groups( (int) $r->program_id ) as $g ) {
				$label = get_the_title( $g );
				if ( $holding && (int) $g->ID === (int) $r->bed_group_id ) {
					$label .= ' ' . __( '(held now)', 'hsc-bed-tracker' );
				}
				$label .= self::type_option_notes( $r, (int) $g->ID );
				$boxes .= sprintf( '<label><input type="checkbox" name="accepted[]" value="%d"%s> %s</label>', (int) $g->ID, checked( in_array( (int) $g->ID, $accepted, true ), true, false ), esc_html( $label ) );
			}
			$help   = $holding
				? __( 'While a bed is held, the household shows only on that bed type\'s list. Unticking the held bed type releases the hold, and the household goes back on the lists still ticked, at its original place.', 'hsc-bed-tracker' )
				: __( 'The household is on the list for each ticked bed type, at its original place.', 'hsc-bed-tracker' );
			$change = self::action_form(
				$r,
				'set_types',
				__( 'Save bed types', 'hsc-bed-tracker' ),
				sprintf(
					'<fieldset class="hsc-checks" aria-describedby="types-help-%1$d"><legend>%2$s</legend>%3$s<p class="hsc-help" id="types-help-%1$d">%4$s</p></fieldset>',
					$id,
					esc_html__( 'Bed types this household can use', 'hsc-bed-tracker' ),
					$boxes,
					esc_html( $help )
				),
				'secondary'
			);
			$out .= '<details class="hsc-details"><summary>' . esc_html__( 'Bed types household can use', 'hsc-bed-tracker' ) . '</summary>' . $change . '</details>';
		}

		$have   = array_filter( explode( ',', (string) $r->needs ) );
		$checks = '';
		foreach ( HSC_BT_Referrals::needs() as $key => $label ) {
			$checks .= sprintf( '<label><input type="checkbox" name="needs[]" value="%s"%s> %s</label>', esc_attr( $key ), checked( in_array( $key, $have, true ), true, false ), esc_html( $label ) );
		}
		$household = self::action_form(
			$r,
			'edit_household',
			__( 'Save household', 'hsc-bed-tracker' ),
			sprintf(
				'<fieldset class="hsc-row"><legend>%2$s</legend>'
				. '<div class="hsc-field"><label for="hh-adults-%1$d">%3$s</label><input type="number" id="hh-adults-%1$d" name="adults" value="%4$d" min="0" max="20" inputmode="numeric" required></div>'
				. '<div class="hsc-field"><label for="hh-children-%1$d">%5$s</label><input type="number" id="hh-children-%1$d" name="children" value="%6$d" min="0" max="20" inputmode="numeric" required></div>'
				. '</fieldset>'
				. '<fieldset class="hsc-checks"><legend>%7$s</legend>%8$s<p class="hsc-help">%11$s</p></fieldset>'
				. '<div class="hsc-field"><label for="hh-score-%1$d">%9$s</label><input type="number" id="hh-score-%1$d" name="vuln_score" value="%10$s" min="0" max="999" inputmode="numeric"></div>',
				$id,
				esc_html__( 'Household', 'hsc-bed-tracker' ),
				esc_html__( 'Adults', 'hsc-bed-tracker' ),
				(int) $r->adults,
				esc_html__( 'Children', 'hsc-bed-tracker' ),
				(int) $r->children,
				esc_html__( 'Needs (check all that apply)', 'hsc-bed-tracker' ),
				$checks,
				esc_html__( 'HSC vulnerability score (optional)', 'hsc-bed-tracker' ),
				null === $r->vuln_score ? '' : (int) $r->vuln_score,
				esc_html( self::service_animal_help() )
			),
			'secondary'
		);
		$out .= '<details class="hsc-details"><summary>' . esc_html__( 'Edit household', 'hsc-bed-tracker' ) . '</summary>' . $household . '</details>';

		$options = '<option value="">' . esc_html__( 'Choose a reason', 'hsc-bed-tracker' ) . '</option>';
		// Moved in at another shelter: the likely reason is chosen already (staff can change it).
		$likely = HSC_BT_Referrals::moved_in_elsewhere( $r ) ? 'housed_elsewhere' : '';
		foreach ( HSC_BT_Referrals::close_reasons() as $key => $label ) {
			$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $likely, $key, false ), esc_html( $label ) );
		}
		$remove = self::action_form(
			$r,
			'remove',
			__( 'Remove from list', 'hsc-bed-tracker' ),
			sprintf( '<div class="hsc-field"><label for="reason-%1$d">%2$s</label><select id="reason-%1$d" name="reason" required>%3$s</select></div>', $id, esc_html__( 'Why is the household coming off the list?', 'hsc-bed-tracker' ), $options ),
			'secondary'
		);
		$note = self::action_form(
			$r,
			'note',
			__( 'Save note', 'hsc-bed-tracker' ),
			sprintf( '<div class="hsc-field"><label for="note-%1$d">%2$s</label><textarea id="note-%1$d" name="note" rows="2" maxlength="200">%3$s</textarea></div>', $id, esc_html__( 'Note (no names or phone numbers)', 'hsc-bed-tracker' ), esc_textarea( (string) $r->note ) ),
			'secondary'
		);
		return $out
			. '<details class="hsc-details"><summary>' . esc_html__( 'Remove from list', 'hsc-bed-tracker' ) . '</summary>' . $remove . '</details>'
			. '<details class="hsc-details"><summary>' . esc_html__( 'Edit note', 'hsc-bed-tracker' ) . '</summary>' . $note . '</details>';
	}

	/* ---------- Public status ---------- */

	public static function public_status(): string {
		$dropins = array_filter(
			HSC_BT_Data::all_programs( 'dropin' ),
			static fn( $p ) => 'internal' !== HSC_BT_Data::meta( $p->ID, 'visibility' )
		);
		$others  = array_filter(
			HSC_BT_Data::all_programs( 'beds' ),
			static fn( $p ) => 'internal' !== HSC_BT_Data::meta( $p->ID, 'visibility' )
		);

		$out = '<div class="hsc-app hsc-public">';
		if ( HSC_BT_Access::is_staff() ) {
			$out .= self::staff_nav( 'status' );
			$out .= '<p class="hsc-help">' . esc_html__( 'This is what the public sees. You are logged in, so the staff menu is above.', 'hsc-bed-tracker' ) . '</p>';
		}

		$out .= '<h2>' . esc_html__( 'Drop-in and severe weather shelters', 'hsc-bed-tracker' ) . '</h2>';
		if ( ! $dropins ) {
			$out .= '<p>' . esc_html__( 'No drop-in shelters are listed right now.', 'hsc-bed-tracker' ) . '</p>';
		} else {
			$out .= '<ul class="hsc-board__list">';
			foreach ( $dropins as $p ) {
				$out .= '<li>' . self::dropin_card( $p ) . '</li>';
			}
			$out .= '</ul>';
		}

		// Shelters that take referrals through HSC, with a link to HSC's contact details, then
		// shelters people can call directly (own line). Each agency is named once, with its website
		// when it has one: "Kitsap Rescue Mission · kitsaprescuemission.org" (Cory, Dec 9).
		$own = array_filter( $others, static fn( $p ) => HSC_BT_Data::own_line( $p->ID ) );
		$hsc = array_filter( $others, static fn( $p ) => ! HSC_BT_Data::own_line( $p->ID ) );
		if ( $hsc ) {
			$out .= '<h2>' . esc_html__( 'Shelters by referral through HSC', 'hsc-bed-tracker' ) . '</h2>';
			$out .= '<p>' . esc_html__( 'These shelters take guests only by referral from the Housing Solutions Center (HSC). Contact HSC to be referred.', 'hsc-bed-tracker' ) . '</p>';
			$out .= '<ul class="hsc-linklist">';
			foreach ( HSC_BT_Data::group_by_agency( $hsc ) as $g ) {
				$out .= '<li>' . self::agency_line( $g ) . '</li>';
			}
			$out .= '</ul>';
			// HSC's locations, phone numbers and hours are on the Contact page (Cory, Dec 9).
			$out .= self::contact_link_line();
		}
		if ( $own ) {
			$out .= '<h2>' . esc_html__( 'Shelters you can call directly', 'hsc-bed-tracker' ) . '</h2>';
			$out .= '<ul class="hsc-linklist">';
			foreach ( HSC_BT_Data::group_by_agency( $own ) as $g ) {
				$phones = array();
				foreach ( $g['programs'] as $p ) {
					$phone = HSC_BT_Data::phone( $p->ID );
					if ( '' !== $phone ) {
						$phones[ preg_replace( '/[^0-9]/', '', $phone ) ][] = array( $p, $phone );
					}
				}
				$line = self::agency_line( $g );
				if ( 1 === count( $phones ) ) {
					$line .= ' &middot; ' . self::phone_link( reset( $phones )[0][1] );
				} elseif ( $phones ) {
					// Different numbers for different programs: say which is which.
					$line .= '<ul>';
					foreach ( $phones as $same ) {
						$line .= '<li>' . esc_html( get_the_title( $same[0][0] ) ) . ': ' . self::phone_link( $same[0][1] ) . '</li>';
					}
					$line .= '</ul>';
				}
				$out .= '<li>' . $line . '</li>';
			}
			$out .= '</ul>';
		}
		return $out . '</div>';
	}

	/**
	 * One agency in a public list: its name, then its website when it has one.
	 *
	 * @param array{name:string,website:string} $g From HSC_BT_Data::group_by_agency().
	 */
	private static function agency_line( array $g ): string {
		$out = esc_html( $g['name'] );
		if ( '' !== $g['website'] ) {
			$host = preg_replace( '/^www\./', '', (string) wp_parse_url( $g['website'], PHP_URL_HOST ) );
			$out .= sprintf(
				' &middot; <a href="%1$s">%2$s<span class="screen-reader-text"> (%3$s)</span></a>',
				esc_url( $g['website'] ),
				esc_html( $host ?: $g['website'] ),
				/* translators: %s: agency, for example Kitsap Rescue Mission */
				esc_html( sprintf( __( '%s website', 'hsc-bed-tracker' ), $g['name'] ) )
			);
		}
		return $out;
	}

	/** One drop-in or severe weather shelter on the public status page. */
	private static function dropin_card( WP_Post $p ): string {
		$pid  = (int) $p->ID;
		$out  = '<article class="hsc-card" aria-labelledby="status-' . $pid . '">';
		$out .= sprintf( '<h3 id="status-%1$d" class="hsc-card__title">%2$s %3$s</h3>', $pid, esc_html( get_the_title( $p ) ), self::dropin_badge( $pid ) );
		$agency = HSC_BT_Data::shelter_name( $pid );
		if ( '' !== $agency && false === stripos( html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ), $agency ) ) {
			$out .= '<p class="hsc-card__agency">' . esc_html( $agency ) . '</p>';
		}
		$out .= self::dropin_status_block( $pid );
		$out .= self::contact_list( $pid );
		$out .= self::more_info_link( $p );
		return $out . '</article>';
	}

	/**
	 * "More information": the program's "More information link" (for example kitsap.gov) when
	 * one is set, otherwise the program's own page (public programs, or any logged-in staff).
	 */
	private static function more_info_link( WP_Post $p, bool $external_only = false ): string {
		$url = (string) HSC_BT_Data::meta( $p->ID, 'info_url' );
		if ( $url ) {
			$host = preg_replace( '/^www\./', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
			return sprintf(
				'<p><a href="%1$s">%2$s<span class="screen-reader-text">: %3$s</span></a></p>',
				esc_url( $url ),
				/* translators: %s: website, for example kitsap.gov */
				esc_html( $host ? sprintf( __( 'More information on %s', 'hsc-bed-tracker' ), $host ) : __( 'More information', 'hsc-bed-tracker' ) ),
				esc_html( get_the_title( $p ) )
			);
		}
		if ( $external_only || ( 'public' !== HSC_BT_Data::meta( $p->ID, 'visibility' ) && ! HSC_BT_Access::is_staff() ) ) {
			return '';
		}
		return sprintf(
			'<p><a href="%s">%s<span class="screen-reader-text">: %s</span></a></p>',
			esc_url( get_permalink( $p ) ),
			esc_html__( 'More information', 'hsc-bed-tracker' ),
			esc_html( get_the_title( $p ) )
		);
	}

	private static function dropin_badge( int $pid ): string {
		$statuses = HSC_BT_Fields::dropin_statuses();
		$status   = (string) HSC_BT_Data::meta( $pid, 'dropin_status' );
		if ( ! isset( $statuses[ $status ] ) ) {
			$status = 'closed';
		}
		return '<span class="hsc-badge hsc-badge--' . esc_attr( $status ) . '">' . esc_html( $statuses[ $status ] ) . '</span>';
	}

	/** Message, nights open and when the status was last set. */
	private static function dropin_status_block( int $pid ): string {
		$out = '';
		// Only the message written for tonight's status (an Open card never says "Not open tonight").
		$status = (string) HSC_BT_Data::meta( $pid, 'dropin_status' );
		$keys   = HSC_BT_Fields::dropin_message_keys();
		$msg    = (string) HSC_BT_Data::meta( $pid, $keys[ $status ] ?? $keys['closed'] );
		if ( $msg ) {
			$out .= '<p class="hsc-lead">' . esc_html( $msg ) . '</p>';
		}
		$nights = trim( (string) HSC_BT_Data::meta( $pid, 'dropin_nights' ) );
		if ( '' !== $nights ) {
			$out .= '<dl class="hsc-summary"><dt>' . esc_html__( 'Nights open', 'hsc-bed-tracker' ) . '</dt><dd>' . nl2br( esc_html( $nights ) ) . '</dd></dl>';
		}
		$f = HSC_BT_Data::freshness( $pid );
		if ( $f['verified_at'] ) {
			/* translators: %s: date and time */
			$out .= '<p class="hsc-help">' . esc_html( sprintf( __( 'Status updated %s.', 'hsc-bed-tracker' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $f['verified_at'] ) ) ) . '</p>';
		}
		return $out;
	}

	/** A map search link for an address (opens the phone's map app on most phones). */
	private static function map_link( string $addr ): string {
		return sprintf( '<a href="%s">%s</a>', esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $addr ) ), esc_html( $addr ) );
	}

	/**
	 * Severe weather sites ("Name: address", one per line), each address linked to a map.
	 * Only while the listing is Open or Full: on a closed night nobody should head to a site.
	 */
	private static function sites_list( int $pid ): string {
		$raw = trim( (string) HSC_BT_Data::meta( $pid, 'sites' ) );
		if ( '' === $raw || ! HSC_BT_Data::can_see_address( $pid ) || ( HSC_BT_Data::is_dropin( $pid ) && ! in_array( (string) HSC_BT_Data::meta( $pid, 'dropin_status' ), array( 'open', 'full' ), true ) ) ) {
			return '';
		}
		$items = '';
		foreach ( preg_split( '/\R/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$cut = strpos( $line, ':' );
			if ( false === $cut ) {
				$items .= '<li>' . self::map_link( $line ) . '</li>';
				continue;
			}
			$name  = trim( substr( $line, 0, $cut ) );
			$addr  = trim( substr( $line, $cut + 1 ) );
			$items .= '<li>' . ( '' !== $name ? esc_html( $name ) . ': ' : '' ) . ( '' !== $addr ? self::map_link( $addr ) : '' ) . '</li>';
		}
		return '' !== $items ? '<ul class="hsc-sites">' . $items . '</ul>' : '';
	}

	private static function contact_list( int $pid ): string {
		$rows = array();
		if ( HSC_BT_Data::can_see_address( $pid ) && HSC_BT_Data::meta( $pid, 'address' ) ) {
			$addr   = (string) HSC_BT_Data::meta( $pid, 'address' );
			$rows[] = array( __( 'Address', 'hsc-bed-tracker' ), self::map_link( $addr ) );
		}
		$sites = self::sites_list( $pid );
		if ( '' !== $sites ) {
			$rows[] = array( __( 'Sites', 'hsc-bed-tracker' ), $sites );
		}
		if ( ! HSC_BT_Data::is_dropin( $pid ) ) {
			$rows[] = array(
				__( 'How to get in', 'hsc-bed-tracker' ),
				HSC_BT_Data::own_line( $pid )
					? esc_html__( 'Call the shelter.', 'hsc-bed-tracker' )
					: esc_html__( 'By referral through the Housing Solutions Center (HSC).', 'hsc-bed-tracker' ) . ' <a href="' . esc_url( HSC_BT_Install::page_id( 'contact' ) ? HSC_BT_Install::page_url( 'contact' ) : HSC_BT_Install::page_url( 'status' ) ) . '">' . esc_html__( 'How to contact HSC', 'hsc-bed-tracker' ) . '</a>',
			);
		}
		if ( HSC_BT_Data::phone( $pid ) ) {
			$rows[] = array( __( 'Phone', 'hsc-bed-tracker' ), self::phone_link( HSC_BT_Data::phone( $pid ) ) );
		}
		if ( self::staff_contacts_list( $pid ) ) {
			$rows[] = array( __( 'Staff contacts', 'hsc-bed-tracker' ), self::staff_contacts_list( $pid ) );
		}
		if ( HSC_BT_Data::meta( $pid, 'hours' ) ) {
			$rows[] = array( __( 'Hours', 'hsc-bed-tracker' ), esc_html( (string) HSC_BT_Data::meta( $pid, 'hours' ) ) );
		}
		if ( ! $rows ) {
			return '';
		}
		$out = '<dl class="hsc-summary">';
		foreach ( $rows as $row ) {
			$out .= '<dt>' . esc_html( $row[0] ) . '</dt><dd>' . $row[1] . '</dd>';
		}
		return $out . '</dl>';
	}

	/* ---------- Program profile (single program page) ---------- */

	public static function program_profile( string $content ): string {
		if ( ! is_singular( 'hsc_program' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$pid   = get_the_ID();
		$staff = HSC_BT_Access::is_staff();
		$vis   = (string) HSC_BT_Data::meta( $pid, 'visibility' );

		if ( ! $staff ) {
			if ( 'basic' === $vis ) {
				return '<div class="hsc-app">' . self::contact_list_basic( $pid ) . '</div>';
			}
			if ( 'public' !== $vis ) {
				return '';
			}
		}

		$out = '<div class="hsc-app">';
		if ( $staff ) {
			$out .= self::staff_nav( '' ) . self::freshness_badge( $pid );
		}
		$out .= self::program_badges( $pid );
		if ( HSC_BT_Data::is_dropin( $pid ) ) {
			$out .= '<p class="hsc-lead"><strong>' . esc_html__( 'Tonight:', 'hsc-bed-tracker' ) . '</strong> ' . self::dropin_badge( $pid ) . '</p>';
			$out .= self::dropin_status_block( $pid );
		}
		$out .= self::contact_list( $pid );
		$out .= $content;
		$out .= self::more_info_link( get_post( $pid ), true );

		$details = array(
			'intake_times'   => __( 'Intake times', 'hsc-bed-tracker' ),
			'requirements'   => __( 'Requirements', 'hsc-bed-tracker' ),
			'length_of_stay' => __( 'Length of stay', 'hsc-bed-tracker' ),
		);
		if ( $staff && ! HSC_BT_Access::is_viewer() ) {
			$details['intake_notes'] = __( 'Intake notes', 'hsc-bed-tracker' );
		}
		$dl = '';
		foreach ( $details as $key => $label ) {
			$val = (string) HSC_BT_Data::meta( $pid, $key );
			if ( '' !== $val ) {
				$dl .= '<dt>' . esc_html( $label ) . '</dt><dd>' . nl2br( esc_html( $val ) ) . '</dd>';
			}
		}
		if ( $dl ) {
			$out .= '<h2>' . esc_html__( 'Details', 'hsc-bed-tracker' ) . '</h2><dl class="hsc-summary">' . $dl . '</dl>';
		}

		if ( $staff && ! HSC_BT_Data::is_dropin( $pid ) ) {
			$groups = HSC_BT_Data::bed_groups( $pid );
			if ( $groups ) {
				$out .= '<h2>' . esc_html__( 'Beds', 'hsc-bed-tracker' ) . '</h2>' . self::board_card( get_post( $pid ), $groups );
			}
			if ( ! HSC_BT_Access::is_viewer() ) {
				$out .= sprintf( '<p><a href="%s">%s</a></p>', esc_url( HSC_BT_Install::page_url( 'referrals', array( 'program' => $pid ) ) ), esc_html__( 'Open the referral list', 'hsc-bed-tracker' ) );
			}
		}
		if ( $staff && HSC_BT_Data::can_edit_program( $pid ) ) {
			$label = HSC_BT_Data::is_dropin( $pid ) ? __( 'Update status and nights open', 'hsc-bed-tracker' ) : __( 'Update counts and details', 'hsc-bed-tracker' );
			$out  .= sprintf( '<p><a href="%s">%s</a></p>', esc_url( HSC_BT_Install::page_url( 'update' ) . '#program-' . $pid ), esc_html( $label ) );
		}
		if ( HSC_BT_Data::is_dropin( $pid ) ) {
			$out .= sprintf( '<p><a href="%s">%s</a></p>', esc_url( HSC_BT_Install::page_url( 'status' ) ), esc_html__( 'Back to all drop-in and severe weather shelters', 'hsc-bed-tracker' ) );
		}
		return $out . '</div>';
	}

	private static function contact_list_basic( int $pid ): string {
		$phone = HSC_BT_Data::phone( $pid );
		if ( $phone ) {
			return '<p>' . esc_html__( 'Phone:', 'hsc-bed-tracker' ) . ' ' . self::phone_link( $phone ) . '</p>';
		}
		return HSC_BT_Data::is_dropin( $pid ) ? '' : '<p>' . esc_html__( 'This shelter takes referrals through the Housing Solutions Center (HSC).', 'hsc-bed-tracker' ) . '</p>' . self::contact_link_line();
	}
}
