<?php
/**
 * Admin screens: settings, activity log, and the Agency field on user profiles.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Admin {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// WordPress's own login page, wp-admin and toolbar: focus ring and reduced motion fixes.
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'core_fixes' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'core_fixes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'core_fixes' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'user_agency_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_agency_field' ) );
		add_action( 'user_new_form', array( __CLASS__, 'user_agency_field' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_agency' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_agency' ) );
		add_action( 'user_register', array( __CLASS__, 'save_user_agency' ) );
		// Work phone: every staff member can set their own, so shelters can follow up on a referral.
		add_action( 'show_user_profile', array( __CLASS__, 'user_phone_field' ), 5 );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_phone_field' ), 5 );
		add_action( 'user_new_form', array( __CLASS__, 'user_phone_field' ), 5 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_phone' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_phone' ) );
		add_action( 'user_register', array( __CLASS__, 'save_user_phone' ) );
		add_filter( 'manage_users_columns', array( __CLASS__, 'user_columns' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'user_column' ), 10, 3 );
		add_action( 'admin_post_hsc_run_daily', array( __CLASS__, 'run_daily' ) );
		add_action( 'hsc_agency_add_form_fields', array( __CLASS__, 'agency_website_add' ) );
		add_action( 'hsc_agency_edit_form_fields', array( __CLASS__, 'agency_website_edit' ) );
		add_action( 'created_hsc_agency', array( __CLASS__, 'save_agency_website' ) );
		add_action( 'edited_hsc_agency', array( __CLASS__, 'save_agency_website' ) );
		add_filter( 'manage_edit-hsc_agency_columns', array( __CLASS__, 'agency_columns' ) );
		add_filter( 'manage_hsc_agency_custom_column', array( __CLASS__, 'agency_column' ), 10, 3 );
	}

	/* ---------- Agency website (Programs > Agencies) ---------- */

	private static function agency_website_help(): string {
		return __( 'Optional. The agency\'s own website, for example https://www.example.org. It is shown as a link next to the agency\'s name on the public home page.', 'hsc-bed-tracker' );
	}

	public static function agency_website_add(): void {
		?>
		<div class="form-field">
			<label for="hsc_website"><?php esc_html_e( 'Website', 'hsc-bed-tracker' ); ?></label>
			<input type="text" inputmode="url" autocomplete="url" name="hsc_website" id="hsc_website" value="" placeholder="https://" aria-describedby="hsc_website_help">
			<p id="hsc_website_help"><?php echo esc_html( self::agency_website_help() ); ?></p>
		</div>
		<?php
	}

	public static function agency_website_edit( WP_Term $term ): void {
		?>
		<tr class="form-field">
			<th scope="row"><label for="hsc_website"><?php esc_html_e( 'Website', 'hsc-bed-tracker' ); ?></label></th>
			<td>
				<input type="text" inputmode="url" autocomplete="url" name="hsc_website" id="hsc_website" value="<?php echo esc_attr( (string) get_term_meta( $term->term_id, 'hsc_website', true ) ); ?>" placeholder="https://" aria-describedby="hsc_website_help">
				<p class="description" id="hsc_website_help"><?php echo esc_html( self::agency_website_help() ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** WordPress has already checked the Agencies form's own security code before this runs. */
	public static function save_agency_website( int $term_id ): void {
		if ( ! current_user_can( 'manage_hsc_terms' ) || ! isset( $_POST['hsc_website'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$url = trim( (string) wp_unslash( $_POST['hsc_website'] ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $url && ! preg_match( '~^https?://~i', $url ) ) {
			$url = 'https://' . $url; // "krm.org" is fine to type.
		}
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url || ! HSC_BT_Data::is_web_address( $url ) ) {
			delete_term_meta( $term_id, 'hsc_website' );
			return;
		}
		update_term_meta( $term_id, 'hsc_website', $url );
	}

	public static function agency_columns( array $cols ): array {
		unset( $cols['description'], $cols['slug'] );
		$cols['hsc_website'] = __( 'Website', 'hsc-bed-tracker' );
		return $cols;
	}

	/** @param string $out */
	public static function agency_column( $out, string $col, int $term_id ) {
		if ( 'hsc_website' !== $col ) {
			return $out;
		}
		$url = HSC_BT_Data::agency_website( $term_id );
		return $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>' : '&mdash;';
	}

	/** Accessibility fixes for core WordPress screens staff use (see assets/css/wp-core.css). */
	public static function core_fixes(): void {
		if ( 'wp_enqueue_scripts' === current_action() && ! is_admin_bar_showing() ) {
			return;
		}
		wp_enqueue_style( 'hsc-bed-tracker-wp-core', HSC_BT_URL . 'assets/css/wp-core.css', array(), HSC_BT_VERSION );
	}

	public static function assets( string $hook ): void {
		$screen = get_current_screen();
		if ( $screen && in_array( $screen->post_type, array( 'hsc_program', 'hsc_bed_group' ), true ) ) {
			wp_enqueue_style( 'hsc-bed-tracker-admin', HSC_BT_URL . 'assets/css/admin.css', array(), HSC_BT_VERSION );
		}
	}

	public static function menu(): void {
		// Bed type lists live on bed types, which sit inside the Bed Tracker menu, so link them there.
		foreach ( array( 'hsc_population', 'hsc_unit_type', 'hsc_bed_feature' ) as $tax ) {
			$t = get_taxonomy( $tax );
			if ( $t ) {
				add_submenu_page( 'edit.php?post_type=hsc_program', $t->labels->name, $t->labels->name, 'manage_hsc_terms', 'edit-tags.php?taxonomy=' . $tax . '&post_type=hsc_bed_group' );
			}
		}
		add_submenu_page( 'edit.php?post_type=hsc_program', __( 'Activity log', 'hsc-bed-tracker' ), __( 'Activity log', 'hsc-bed-tracker' ), 'hsc_manage_all', 'hsc-log', array( __CLASS__, 'log_page' ) );
		add_submenu_page( 'edit.php?post_type=hsc_program', __( 'Bed Tracker settings', 'hsc-bed-tracker' ), __( 'Settings', 'hsc-bed-tracker' ), 'hsc_manage_settings', 'hsc-settings', array( __CLASS__, 'settings_page' ) );
	}

	public static function register_settings(): void {
		register_setting( 'hsc_bt', HSC_BT_Settings::OPTION, array( 'sanitize_callback' => array( 'HSC_BT_Settings', 'sanitize' ) ) );
	}

	public static function settings_page(): void {
		$s = HSC_BT_Settings::all();
		$o = HSC_BT_Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Bed Tracker settings', 'hsc-bed-tracker' ); ?></h1>
			<?php settings_errors( HSC_BT_Settings::OPTION ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'hsc_bt' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hsc_hold_flag_days"><?php esc_html_e( 'Flag holds with no intake after (business days)', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="number" min="1" max="30" id="hsc_hold_flag_days" name="<?php echo esc_attr( $o ); ?>[hold_flag_days]" value="<?php echo (int) $s['hold_flag_days']; ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_default_autoclose"><?php esc_html_e( 'Default auto-close for new referral lists (days, 0 = never)', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="number" min="0" max="365" id="hsc_default_autoclose" name="<?php echo esc_attr( $o ); ?>[default_autoclose]" value="<?php echo (int) $s['default_autoclose']; ?>">
						<p class="description"><?php esc_html_e( 'Each program can override this on its own page.', 'hsc-bed-tracker' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_retention_days"><?php esc_html_e( 'Delete closed referrals after (days)', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="number" min="7" max="3650" id="hsc_retention_days" name="<?php echo esc_attr( $o ); ?>[retention_days]" value="<?php echo (int) $s['retention_days']; ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Reminder emails', 'hsc-bed-tracker' ); ?></th>
						<td><label><input type="hidden" name="<?php echo esc_attr( $o ); ?>[stale_emails]" value="0"><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[stale_emails]" value="1" <?php checked( (int) $s['stale_emails'], 1 ); ?>> <?php esc_html_e( 'Email shelter staff on weekday mornings when their counts are out of date (red)', 'hsc-bed-tracker' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_hsc_email"><?php esc_html_e( 'HSC email for the daily out-of-date summary', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="email" class="regular-text" id="hsc_hsc_email" name="<?php echo esc_attr( $o ); ?>[hsc_email]" value="<?php echo esc_attr( $s['hsc_email'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_hsc_contact"><?php esc_html_e( 'HSC contact details for the public', 'hsc-bed-tracker' ); ?></label></th>
						<td><textarea class="large-text" rows="6" id="hsc_hsc_contact" name="<?php echo esc_attr( $o ); ?>[hsc_contact]" aria-describedby="hsc_hsc_contact_help"><?php echo esc_textarea( (string) $s['hsc_contact'] ); ?></textarea>
						<p class="description" id="hsc_hsc_contact_help"><?php esc_html_e( 'One location per line, written like this: Town (agency): address. phone. hours. The Contact page shows each location as its own box with Address, Phone and Hours. A line with no phone number (for example "More about HSC: https://www.kcr.org/housing/") is shown under the boxes. Phone numbers, emails and web addresses become links.', 'hsc-bed-tracker' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_hsc_public_email"><?php esc_html_e( 'HSC email for the public', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="email" class="regular-text" id="hsc_hsc_public_email" name="<?php echo esc_attr( $o ); ?>[hsc_public_email]" value="<?php echo esc_attr( (string) $s['hsc_public_email'] ); ?>" aria-describedby="hsc_hsc_public_email_help">
						<p class="description" id="hsc_hsc_public_email_help"><?php esc_html_e( 'Shown on the Contact and Accessibility pages, for example hsc@kcr.org. Leave blank to hide it.', 'hsc-bed-tracker' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_webmaster_email"><?php esc_html_e( 'Webmaster email', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="email" class="regular-text" id="hsc_webmaster_email" name="<?php echo esc_attr( $o ); ?>[webmaster_email]" value="<?php echo esc_attr( (string) $s['webmaster_email'] ); ?>" aria-describedby="hsc_webmaster_email_help">
						<p class="description" id="hsc_webmaster_email_help"><?php esc_html_e( 'Optional. Who to write to about problems with the website. Shown as "Contact the webmaster" at the bottom of every page and on the Contact page. Leave blank to hide it.', 'hsc-bed-tracker' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_resources_url"><?php esc_html_e( 'Community resources website', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="url" class="regular-text" id="hsc_resources_url" name="<?php echo esc_attr( $o ); ?>[resources_url]" value="<?php echo esc_attr( (string) $s['resources_url'] ); ?>" aria-describedby="hsc_resources_help">
						<p><label for="hsc_resources_name"><?php esc_html_e( 'Link text:', 'hsc-bed-tracker' ); ?></label> <input type="text" class="regular-text" id="hsc_resources_name" name="<?php echo esc_attr( $o ); ?>[resources_name]" value="<?php echo esc_attr( (string) $s['resources_name'] ); ?>"></p>
						<p><label for="hsc_resources_by"><?php esc_html_e( 'Maintained by:', 'hsc-bed-tracker' ); ?></label> <input type="text" class="regular-text" id="hsc_resources_by" name="<?php echo esc_attr( $o ); ?>[resources_by]" value="<?php echo esc_attr( (string) $s['resources_by'] ); ?>"></p>
						<p class="description" id="hsc_resources_help"><?php esc_html_e( 'Shown at the bottom of every page as "[link text], maintained by [maintained by]". Leave the website blank to hide it.', 'hsc-bed-tracker' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_copyright"><?php esc_html_e( 'Copyright holder', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="text" class="regular-text" id="hsc_copyright" name="<?php echo esc_attr( $o ); ?>[copyright]" value="<?php echo esc_attr( (string) $s['copyright'] ); ?>" aria-describedby="hsc_copyright_help">
						<p class="description" id="hsc_copyright_help"><?php esc_html_e( 'Shown after "©" and the year at the bottom of every page, for example Housing Solutions Center of Kitsap County. Leave blank to use the site title.', 'hsc-bed-tracker' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsc_board_refresh"><?php esc_html_e( 'Bed board refresh (seconds)', 'hsc-bed-tracker' ); ?></label></th>
						<td><input type="number" min="30" max="600" id="hsc_board_refresh" name="<?php echo esc_attr( $o ); ?>[board_refresh]" value="<?php echo (int) $s['board_refresh']; ?>"></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Daily tasks', 'hsc-bed-tracker' ); ?></h2>
			<p><?php esc_html_e( 'Every morning the site closes quiet referrals, deletes old closed ones and sends reminders. You can run it now to test.', 'hsc-bed-tracker' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="hsc_run_daily">
				<?php wp_nonce_field( 'hsc_run_daily' ); ?>
				<?php submit_button( __( 'Run daily tasks now', 'hsc-bed-tracker' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php
			if ( isset( $_GET['hsc_ran'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				echo '<div class="notice notice-success"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['hsc_ran'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
			}
			?>

			<?php HSC_BT_Updates::settings_section(); ?>

			<h2><?php esc_html_e( 'Staff pages', 'hsc-bed-tracker' ); ?></h2>
			<ul>
				<?php foreach ( HSC_BT_Install::page_defs() as $key => $def ) : ?>
					<li><a href="<?php echo esc_url( HSC_BT_Install::page_url( $key ) ); ?>"><?php echo esc_html( $def[0] ); ?></a> <code><?php echo esc_html( $def[1] ); ?></code></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	public static function run_daily(): void {
		if ( ! current_user_can( 'hsc_manage_settings' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hsc-bed-tracker' ), 403 );
		}
		check_admin_referer( 'hsc_run_daily' );
		$r = HSC_BT_Cron::run();
		/* translators: 1: closed, 2: deleted, 3: emails */
		$msg = sprintf( __( 'Done. Auto-closed %1$d, deleted %2$d, sent %3$d emails.', 'hsc-bed-tracker' ), $r['closed'], $r['purged'], $r['emails'] );
		wp_safe_redirect( add_query_arg( array( 'post_type' => 'hsc_program', 'page' => 'hsc-settings', 'hsc_ran' => rawurlencode( $msg ) ), admin_url( 'edit.php' ) ) );
		exit;
	}

	public static function log_page(): void {
		$rows = HSC_BT_Log::recent( 300 );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Activity log', 'hsc-bed-tracker' ); ?></h1>
			<p><?php esc_html_e( 'The last 300 changes. Entries older than two years are deleted automatically.', 'hsc-bed-tracker' ); ?></p>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'When', 'hsc-bed-tracker' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Who', 'hsc-bed-tracker' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Program', 'hsc-bed-tracker' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What', 'hsc-bed-tracker' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Detail', 'hsc-bed-tracker' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php $u = get_userdata( (int) $row->user_id ); ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i', strtotime( $row->created_at . ' UTC' ) ) ); ?></td>
						<td><?php echo $u ? esc_html( $u->display_name ) : esc_html__( 'System', 'hsc-bed-tracker' ); ?></td>
						<td><?php echo (int) $row->program_id ? esc_html( get_the_title( (int) $row->program_id ) ) : '&mdash;'; ?></td>
						<td><?php echo esc_html( str_replace( '_', ' ', $row->action ) . ' (' . $row->object_type . ' #' . $row->object_id . ')' ); ?></td>
						<td><?php echo esc_html( $row->detail ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** @param WP_User|string $user */
	public static function user_agency_field( $user ): void {
		if ( ! current_user_can( 'edit_users' ) ) {
			return;
		}
		$current = $user instanceof WP_User ? HSC_BT_Data::user_agency( $user->ID ) : 0;
		$terms   = get_terms( array( 'taxonomy' => 'hsc_agency', 'hide_empty' => false ) );
		wp_nonce_field( 'hsc_user_agency', 'hsc_user_agency_nonce' );
		?>
		<h2><?php esc_html_e( 'Bed Tracker', 'hsc-bed-tracker' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="hsc_agency_id"><?php esc_html_e( 'Agency', 'hsc-bed-tracker' ); ?></label></th>
				<td>
					<select name="hsc_agency_id" id="hsc_agency_id">
						<option value="0"><?php esc_html_e( 'None', 'hsc-bed-tracker' ); ?></option>
						<?php if ( ! is_wp_error( $terms ) ) : ?>
							<?php foreach ( $terms as $t ) : ?>
								<option value="<?php echo (int) $t->term_id; ?>" <?php selected( $current, (int) $t->term_id ); ?>><?php echo esc_html( $t->name ); ?></option>
							<?php endforeach; ?>
						<?php endif; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Shelter staff can update only their own agency\'s programs.', 'hsc-bed-tracker' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Work phone on the profile page (My account). Shown with the account email to shelter
	 * staff, navigators, outreach and HSC leads on referrals this person made.
	 *
	 * @param WP_User|string $user The user being edited, or 'add-new-user'.
	 */
	public static function user_phone_field( $user ): void {
		$is_user = $user instanceof WP_User;
		if ( $is_user && ! $user->has_cap( 'hsc_view_board' ) && ! current_user_can( 'edit_users' ) ) {
			return;
		}
		$phone = $is_user ? HSC_BT_Data::staff_phone( $user->ID ) : '';
		wp_nonce_field( 'hsc_user_phone', 'hsc_user_phone_nonce' );
		?>
		<h2><?php esc_html_e( 'Work contact', 'hsc-bed-tracker' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="hsc_phone"><?php esc_html_e( 'Work phone', 'hsc-bed-tracker' ); ?></label></th>
				<td>
					<input type="tel" name="hsc_phone" id="hsc_phone" class="regular-text" autocomplete="tel" maxlength="30" value="<?php echo esc_attr( $phone ); ?>" aria-describedby="hsc_phone_help">
					<p class="description" id="hsc_phone_help"><?php esc_html_e( 'Shelter staff see this work phone and your email (below, under Contact Info) on households you refer or place, so they can follow up with you. Use a work number, not a personal one.', 'hsc-bed-tracker' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function save_user_phone( int $user_id ): void {
		if ( ! isset( $_POST['hsc_user_phone_nonce'], $_POST['hsc_phone'] ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['hsc_user_phone_nonce'] ), 'hsc_user_phone' ) ) {
			return;
		}
		$phone = HSC_BT_Data::clean_phone( sanitize_text_field( wp_unslash( $_POST['hsc_phone'] ) ) );
		if ( '' === $phone ) {
			delete_user_meta( $user_id, 'hsc_phone' );
		} else {
			update_user_meta( $user_id, 'hsc_phone', $phone );
		}
	}

	public static function save_user_agency( int $user_id ): void {
		if ( ! current_user_can( 'edit_users' ) || ! isset( $_POST['hsc_user_agency_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['hsc_user_agency_nonce'] ), 'hsc_user_agency' ) ) {
			return;
		}
		$agency = isset( $_POST['hsc_agency_id'] ) ? absint( $_POST['hsc_agency_id'] ) : 0;
		update_user_meta( $user_id, 'hsc_agency_id', $agency );
	}

	public static function user_columns( array $cols ): array {
		$cols['hsc_agency'] = __( 'Agency', 'hsc-bed-tracker' );
		return $cols;
	}

	public static function user_column( $value, string $col, int $user_id ) {
		if ( 'hsc_agency' !== $col ) {
			return $value;
		}
		$term = get_term( HSC_BT_Data::user_agency( $user_id ), 'hsc_agency' );
		return ( $term && ! is_wp_error( $term ) ) ? esc_html( $term->name ) : '&mdash;';
	}
}
