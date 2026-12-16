<?php
/**
 * HSC theme. Kept tiny on purpose: the block editor and theme.json do the work.
 *
 * @package HSC
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'wp_enqueue_scripts',
	static function () {
		$version = wp_get_theme()->get( 'Version' );
		wp_enqueue_style( 'hsc-theme', get_stylesheet_uri(), array(), $version );
		// Dark colors: front end only, so the block editor always shows the light look.
		wp_enqueue_style( 'hsc-dark', get_theme_file_uri( 'assets/css/dark.css' ), array( 'hsc-theme' ), $version );
		wp_enqueue_script( 'hsc-mode', get_theme_file_uri( 'assets/js/mode.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );
	}
);

/*
 * Apply a saved Dark mode choice before the page draws, so it never flashes
 * the wrong colors. Also colors the phone browser's address bar.
 */
add_action(
	'wp_head',
	static function () {
		echo '<meta name="theme-color" content="#0b4d27">' . "\n";
		wp_print_inline_script_tag( "try{var t=localStorage.getItem('hsc-theme');if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}}catch(e){}" );
	},
	1
);

// The header has Log out, so the bed tracker's staff menu leaves it out.
add_filter( 'hsc_bt_staffnav_logout', '__return_false' );

/*
 * Who is logged in, next to Log out: "Nina Navigator, Navigator". The name links to
 * My account (profile), where people change their password and work phone.
 */
add_filter(
	'render_block_core/loginout',
	static function ( $content ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return $content;
		}
		$role  = '';
		$names = wp_roles()->role_names;
		foreach ( (array) $user->roles as $slug ) {
			if ( isset( $names[ $slug ] ) ) {
				$role = translate_user_role( $names[ $slug ] );
				break;
			}
		}
		$who = sprintf(
			'<a class="hsc-whoami" href="%1$s"><span class="screen-reader-text">%2$s </span><span class="hsc-whoami__name">%3$s</span>%4$s</a>',
			esc_url( admin_url( 'profile.php' ) ),
			esc_html__( 'Logged in as', 'hsc' ),
			esc_html( $user->display_name ),
			$role ? '<span class="screen-reader-text">, </span><span class="hsc-whoami__role">' . esc_html( $role ) . '</span>' : ''
		);
		return '<div class="hsc-account">' . $who . $content . '</div>';
	}
);

add_action(
	'after_setup_theme',
	static function () {
		load_theme_textdomain( 'hsc', get_template_directory() . '/languages' );
		add_theme_support( 'editor-styles' );
		add_editor_style( 'style.css' );
	}
);
