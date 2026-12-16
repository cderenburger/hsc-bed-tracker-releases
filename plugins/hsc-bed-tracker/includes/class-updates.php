<?php
/**
 * Updates from GitHub: shows "Update available" for the plugin and the HSC theme on
 * Dashboard > Updates, Plugins and Themes, and installs them with WordPress's own Update button.
 *
 * Uses the bundled Plugin Update Checker (vendor/plugin-update-checker). The code repository
 * is private, so each new version is copied to the PUBLIC repository hsc-bed-tracker-releases
 * (.github/workflows/release.yml), which makes a GitHub release carrying two files,
 * hsc-bed-tracker.zip and hsc-theme.zip. The release's tag (v0.5.0) is the version number.
 * No token is needed. Steps for Cory are in docs/UPDATES.md.
 *
 * Off on local test sites (WP_ENVIRONMENT_TYPE local, which wp-env sets) and in the online
 * demo, so a test site never replaces the code it runs from. The filter
 * hsc_bt_github_updates can turn it on or off anywhere.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Updates {

	public const REPO        = 'https://github.com/cderenburger/hsc-bed-tracker-releases/';
	public const RELEASES    = 'https://github.com/cderenburger/hsc-bed-tracker-releases/releases';
	public const PLUGIN_SLUG = 'hsc-bed-tracker';
	public const PLUGIN_ZIP  = 'hsc-bed-tracker.zip';
	public const THEME_SLUG  = 'hsc';
	public const THEME_ZIP   = 'hsc-theme.zip';

	/** @var array<string, object> 'plugin' and 'theme' update checkers, when updates are on. */
	private static array $checkers = array();

	public static function init(): void {
		add_action( 'admin_post_hsc_check_updates', array( __CLASS__, 'check_now' ) );
		if ( ! self::enabled() ) {
			return;
		}
		require_once HSC_BT_DIR . 'vendor/plugin-update-checker/plugin-update-checker.php';

		self::$checkers['plugin'] = self::build( HSC_BT_FILE, self::PLUGIN_SLUG, self::PLUGIN_ZIP );
		$style = trailingslashit( get_theme_root() ) . self::THEME_SLUG . '/style.css';
		if ( is_readable( $style ) ) {
			self::$checkers['theme'] = self::build( $style, self::THEME_SLUG, self::THEME_ZIP );
		}
	}

	public static function enabled(): bool {
		$on = 'local' !== wp_get_environment_type() && ! defined( 'HSC_DEMO' );
		return (bool) apply_filters( 'hsc_bt_github_updates', $on );
	}

	/**
	 * Optional: a GitHub token in wp-config.php (HSC_BT_GITHUB_TOKEN) lifts GitHub's limit of
	 * 60 checks an hour per server address. Only needed if a shared host hits that limit.
	 */
	private static function token(): string {
		return defined( 'HSC_BT_GITHUB_TOKEN' ) && is_string( HSC_BT_GITHUB_TOKEN ) ? trim( HSC_BT_GITHUB_TOKEN ) : '';
	}

	private static function build( string $file, string $slug, string $zip ) {
		$checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker( self::REPO, $file, $slug );
		$checker->setBranch( 'main' );
		if ( '' !== self::token() ) {
			$checker->setAuthentication( self::token() );
		}
		// Only the release's own zip will do: the repository's source zip holds both folders
		// and would break the site if installed.
		$checker->getVcsApi()->enableReleaseAssets(
			'/^' . preg_quote( $zip, '/' ) . '$/',
			\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api::REQUIRE_RELEASE_ASSETS
		);
		// Look at releases only: never fall back to a tag or the main branch (same reason).
		add_filter(
			$checker->getUniqueName( 'vcs_update_detection_strategies' ),
			static function ( $strategies ) {
				return is_array( $strategies ) ? array_intersect_key( $strategies, array( 'latest_release' => true ) ) : array();
			}
		);
		return $checker;
	}

	/** "Check GitHub now" on the settings page: checks both, then says what it found. */
	public static function check_now(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hsc-bed-tracker' ), 403 );
		}
		check_admin_referer( 'hsc_check_updates' );

		if ( empty( self::$checkers ) ) {
			$lines = array( __( 'Updates from GitHub are off on this site (it is a test or demo site).', 'hsc-bed-tracker' ) );
		} else {
			$lines = array();
			foreach ( self::$checkers as $kind => $checker ) {
				$lines[] = self::check_one( $kind, $checker );
			}
			// Make Dashboard > Updates show the result straight away.
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );
		}
		set_transient( 'hsc_bt_update_check_' . get_current_user_id(), $lines, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( array( 'post_type' => 'hsc_program', 'page' => 'hsc-settings' ), admin_url( 'edit.php' ) ) . '#hsc-updates' );
		exit;
	}

	private static function check_one( string $kind, $checker ): string {
		$name = 'plugin' === $kind ? __( 'Plugin', 'hsc-bed-tracker' ) : __( 'Theme', 'hsc-bed-tracker' );
		$have = (string) $checker->getInstalledVersion();
		$update = $checker->checkForUpdates();
		if ( $update ) {
			/* translators: 1: Plugin or Theme, 2: new version, 3: installed version */
			return sprintf( __( '%1$s: version %2$s is ready to install (this site has %3$s). Go to Dashboard > Updates.', 'hsc-bed-tracker' ), $name, $update->version, $have );
		}
		// The latest release GitHub gave, even if it is not newer. While gathering details the
		// checker also asks for files the release doesn't have (a changelog, readme, the main
		// file at the top of the repository) and logs a 404 for each: those don't matter.
		$found = $checker->getUpdateState()->getUpdate();
		if ( $found && ! empty( $found->version ) ) {
			/* translators: 1: Plugin or Theme, 2: installed version, 3: newest version on GitHub */
			return sprintf( __( '%1$s: up to date (this site has %2$s; the newest on GitHub is %3$s).', 'hsc-bed-tracker' ), $name, $have, $found->version );
		}
		$errors = $checker->getLastRequestApiErrors();
		if ( empty( $errors ) ) {
			/* translators: %s: Plugin or Theme */
			return sprintf( __( '%s: could not check. Try again later.', 'hsc-bed-tracker' ), $name );
		}
		$code = 0;
		foreach ( $errors as $e ) {
			$c = isset( $e['httpResponse'] ) && is_array( $e['httpResponse'] ) ? (int) wp_remote_retrieve_response_code( $e['httpResponse'] ) : 0;
			$code = $code ?: $c;
		}
		/* translators: %s: Plugin or Theme */
		$prefix = sprintf( __( '%s: could not check.', 'hsc-bed-tracker' ), $name ) . ' ';
		switch ( $code ) {
			case 401:
				return $prefix . __( 'GitHub did not accept the token in wp-config.php (401). Remove the HSC_BT_GITHUB_TOKEN line or make a new token.', 'hsc-bed-tracker' );
			case 403:
			case 429:
				return $prefix . __( 'GitHub is limiting checks from this server for now. Try again in an hour.', 'hsc-bed-tracker' );
			case 404:
				return $prefix . __( 'GitHub found no release yet (404). Check the hsc-bed-tracker-releases repository has one (see docs/UPDATES.md).', 'hsc-bed-tracker' );
			case 0:
				return $prefix . __( 'The site could not reach GitHub, or the latest release has no zip file for it. Try again later.', 'hsc-bed-tracker' );
			default:
				/* translators: %d: HTTP status code */
				return $prefix . sprintf( __( 'GitHub answered with error %d. Try again later.', 'hsc-bed-tracker' ), $code );
		}
	}

	/** "Check GitHub now" button and the result of the last check. Goes outside the settings form. */
	public static function settings_section(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$key   = 'hsc_bt_update_check_' . get_current_user_id();
		$lines = get_transient( $key );
		delete_transient( $key );
		?>
		<h2><?php esc_html_e( 'Updates from GitHub', 'hsc-bed-tracker' ); ?></h2>
		<p>
			<?php
			if ( ! self::enabled() ) {
				esc_html_e( 'Off on this site, because it is a test or demo site.', 'hsc-bed-tracker' );
				echo ' ';
			}
			/* translators: 1: plugin version, 2: theme version */
			echo esc_html( sprintf( __( 'This site has Bed Tracker plugin %1$s and HSC theme %2$s. WordPress checks GitHub for new versions twice a day and lists them on Dashboard > Updates; press the button to check now.', 'hsc-bed-tracker' ), HSC_BT_VERSION, (string) wp_get_theme( self::THEME_SLUG )->get( 'Version' ) ) );
			?>
		</p>
		<?php if ( is_array( $lines ) && $lines ) : ?>
			<div class="notice notice-info inline" role="status"><?php foreach ( $lines as $line ) : ?><p><?php echo esc_html( (string) $line ); ?></p><?php endforeach; ?></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="hsc_check_updates">
			<?php wp_nonce_field( 'hsc_check_updates' ); ?>
			<?php submit_button( __( 'Check GitHub now', 'hsc-bed-tracker' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}
}
