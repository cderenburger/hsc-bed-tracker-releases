<?php
/**
 * Who can reach what: staff pages need a login, staff stay out of wp-admin,
 * internal programs are hidden from the public.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Access {

	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'protect_pages' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_staff_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
		add_filter( 'logout_redirect', array( __CLASS__, 'logout_redirect' ), 10, 3 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'cookie_expiration' ), 10, 3 );
	}

	/** Pages that need a staff login. */
	public static function staff_page_ids(): array {
		return array_filter(
			array(
				HSC_BT_Install::page_id( 'staff' ),
				HSC_BT_Install::page_id( 'board' ),
				HSC_BT_Install::page_id( 'update' ),
				HSC_BT_Install::page_id( 'referrals' ),
				HSC_BT_Install::page_id( 'hold' ),
			)
		);
	}

	public static function is_staff(): bool {
		return current_user_can( 'hsc_view_board' );
	}

	/**
	 * A Viewer: a read-only case worker. Sees the bed board, drop-in status and program pages,
	 * but no referral lists, staff contacts, intake notes, HMIS IDs or notes.
	 */
	public static function is_viewer(): bool {
		return self::is_staff() && ! current_user_can( 'hsc_see_private' );
	}

	public static function protect_pages(): void {
		if ( is_page( self::staff_page_ids() ) && ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( get_permalink() ) );
			exit;
		}

		if ( is_singular( 'hsc_program' ) ) {
			$visibility = (string) HSC_BT_Data::meta( get_queried_object_id(), 'visibility' );
			if ( 'internal' === $visibility && ! self::is_staff() ) {
				if ( ! is_user_logged_in() ) {
					wp_safe_redirect( wp_login_url( get_permalink() ) );
					exit;
				}
				global $wp_query;
				$wp_query->set_404();
				status_header( 404 );
			}
		}
	}

	public static function keep_staff_out_of_admin(): void {
		if ( wp_doing_ajax() || ! is_user_logged_in() ) {
			return;
		}
		if ( current_user_can( 'edit_posts' ) || current_user_can( 'hsc_manage_all' ) ) {
			return;
		}
		global $pagenow;
		// Profile stays reachable for password changes and two-factor setup.
		if ( in_array( $pagenow, array( 'profile.php', 'admin-post.php' ), true ) ) {
			return;
		}
		wp_safe_redirect( HSC_BT_Install::page_url( 'staff' ) );
		exit;
	}

	public static function admin_bar( bool $show ): bool {
		if ( is_user_logged_in() && ! current_user_can( 'edit_posts' ) && ! current_user_can( 'hsc_manage_all' ) ) {
			return false;
		}
		return $show;
	}

	/**
	 * Can this user use one of the tracker's pages? Matches what each screen checks, so nobody is
	 * sent after login to a page that only says "no access".
	 *
	 * @param string  $key  Page key from HSC_BT_Install::page_defs().
	 * @param WP_User $user The user.
	 */
	public static function user_can_page( string $key, WP_User $user ): bool {
		$staff = $user->has_cap( 'hsc_view_board' );
		switch ( $key ) {
			case 'staff':
			case 'board':
				return $staff;
			case 'update':
			case 'beds':
				return $user->has_cap( 'hsc_update_counts' ) || $user->has_cap( 'hsc_manage_all' );
			case 'mine':
			case 'hold':
				return $user->has_cap( 'hsc_place_holds' );
			case 'referrals':
				return $staff && $user->has_cap( 'hsc_see_private' );
			case 'all':
				return $user->has_cap( 'hsc_view_all_referrals' ) && $user->has_cap( 'hsc_see_private' );
			default:
				return true; // Public pages (home, Contact).
		}
	}

	/** The tracker page key for a URL on this site, or ''. */
	private static function page_key_for_url( string $url ): string {
		$id = url_to_postid( $url );
		if ( ! $id ) {
			return '';
		}
		foreach ( array_keys( HSC_BT_Install::page_defs() ) as $key ) {
			if ( HSC_BT_Install::page_id( $key ) === $id ) {
				return $key;
			}
		}
		return '';
	}

	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof WP_User && $user->has_cap( 'hsc_view_board' ) && ! $user->has_cap( 'manage_options' ) ) {
			$home = HSC_BT_Install::page_url( 'staff' );
			if ( ! $requested || false !== strpos( $requested, 'wp-admin' ) ) {
				return $home;
			}
			// Logging in from the public home page means "take me to work": Staff home.
			$path = untrailingslashit( (string) wp_parse_url( $requested, PHP_URL_PATH ) );
			if ( untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) === $path ) {
				return $home;
			}
			// A deep link (for example from a reminder email) is kept, but only to a page this
			// person can use: after someone else logged out there, it may be theirs (Cory, Dec 9).
			$key = self::page_key_for_url( $requested );
			if ( 'status' === $key || ( '' !== $key && ! self::user_can_page( $key, $user ) ) ) {
				return $home;
			}
			return $requested;
		}
		return $redirect_to;
	}

	/**
	 * Staff go to the public home page after logging out, not back to the page they were on,
	 * so the next person to log in on a shared computer starts fresh (Cory, Dec 9).
	 */
	public static function logout_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof WP_User && $user->has_cap( 'hsc_view_board' ) && false === strpos( (string) $requested, 'wp-login.php' ) ) {
			return home_url( '/' );
		}
		return $redirect_to;
	}

	public static function robots( array $robots ): array {
		if ( is_page( self::staff_page_ids() ) || is_singular( 'hsc_program' ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/** Staff are logged out after 12 hours (or 14 days with "Remember me"). */
	public static function cookie_expiration( int $length, int $user_id, bool $remember ): int {
		$user = get_userdata( $user_id );
		if ( $user && $user->has_cap( 'hsc_view_board' ) && ! $remember ) {
			return 12 * HOUR_IN_SECONDS;
		}
		return $length;
	}
}
