<?php
/**
 * Title: HSC logo, Bed Tracker name and Dark mode button
 * Slug: hsc/header-brand
 * Inserter: no
 *
 * Used by the header template part. The logo file is in assets/images.
 *
 * @package HSC
 */

?>
<!-- wp:html -->
<a class="hsc-brand" href="<?php echo esc_url( home_url( '/' ) ); ?>">
	<img class="hsc-brand__logo" src="<?php echo esc_url( get_theme_file_uri( 'assets/images/hsc-logo-white.png' ) ); ?>" width="864" height="167" alt="<?php esc_attr_e( 'Housing Solutions Center of Kitsap County', 'hsc' ); ?>">
	<span class="hsc-brand__name"><?php esc_html_e( 'Bed Tracker', 'hsc' ); ?></span>
</a>
<button type="button" class="hsc-mode" aria-pressed="false" hidden>
	<svg class="hsc-mode__moon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>
	<svg class="hsc-mode__sun" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></g></svg>
	<span class="hsc-mode__tip"><?php esc_html_e( 'Dark mode', 'hsc' ); ?></span>
</button>
<!-- /wp:html -->
