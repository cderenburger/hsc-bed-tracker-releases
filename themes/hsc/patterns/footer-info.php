<?php
/**
 * Title: Footer: Contact HSC, 211, community resources, copyright, webmaster, accessibility
 * Slug: hsc/footer-info
 * Inserter: no
 *
 * Used by the footer template part. The Contact page, webmaster email and copyright holder
 * come from the HSC Bed Tracker plugin (Bed Tracker > Settings); without the plugin the footer
 * keeps the plain text.
 *
 * @package HSC
 */

$hsc_has_plugin = class_exists( 'HSC_BT_Install' ) && class_exists( 'HSC_BT_Settings' );
$hsc_contact    = $hsc_has_plugin && HSC_BT_Install::page_id( 'contact' ) ? HSC_BT_Install::page_url( 'contact' ) : '';
$hsc_webmaster  = $hsc_has_plugin ? (string) HSC_BT_Settings::get( 'webmaster_email' ) : '';
$hsc_holder     = $hsc_has_plugin ? HSC_BT_Settings::copyright_holder() : __( 'Housing Solutions Center of Kitsap County', 'hsc' );
$hsc_res_url    = $hsc_has_plugin ? (string) HSC_BT_Settings::get( 'resources_url' ) : '';
$hsc_res_name   = $hsc_has_plugin ? (string) HSC_BT_Settings::get( 'resources_name' ) : '';
$hsc_res_by     = $hsc_has_plugin ? (string) HSC_BT_Settings::get( 'resources_by' ) : '';
$hsc_a11y       = $hsc_has_plugin && HSC_BT_Install::page_id( 'accessibility' ) ? HSC_BT_Install::page_url( 'accessibility' ) : '';
?>
<!-- wp:paragraph {"className":"hsc-footer__lead"} -->
<p class="hsc-footer__lead">
	<?php if ( $hsc_contact ) : ?>
		<?php esc_html_e( 'For shelter and housing help,', 'hsc' ); ?> <a href="<?php echo esc_url( $hsc_contact ); ?>"><?php esc_html_e( 'contact the Housing Solutions Center', 'hsc' ); ?></a>.
	<?php else : ?>
		<?php esc_html_e( 'For shelter and housing help, contact the Housing Solutions Center.', 'hsc' ); ?>
	<?php endif; ?>
</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size">
	<?php esc_html_e( 'For other help, like food, call', 'hsc' ); ?> <a href="tel:211">211</a> <?php esc_html_e( 'or visit', 'hsc' ); ?> <a href="https://wa211.org/">wa211.org</a>.
	<?php if ( $hsc_res_url ) : ?>
		<a href="<?php echo esc_url( $hsc_res_url ); ?>"><?php echo esc_html( $hsc_res_name ); ?></a><?php if ( $hsc_res_by ) : ?>, <?php /* translators: %s: organization, for example Kitsap Community Resources */ echo esc_html( sprintf( __( 'maintained by %s', 'hsc' ), $hsc_res_by ) ); ?><?php endif; ?>.
	<?php endif; ?>
</p>
<!-- /wp:paragraph -->
<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size">
	&copy; <?php echo esc_html( wp_date( 'Y' ) . ' ' . $hsc_holder ); ?>
	<?php if ( $hsc_webmaster ) : ?>
		<span aria-hidden="true">&middot;</span> <a href="mailto:<?php echo antispambot( $hsc_webmaster ); // phpcs:ignore WordPress.Security.EscapeOutput -- sanitize_email() on save. ?>"><?php esc_html_e( 'Contact the webmaster', 'hsc' ); ?></a>
	<?php endif; ?>
	<?php if ( $hsc_a11y ) : ?>
		<span aria-hidden="true">&middot;</span> <a href="<?php echo esc_url( $hsc_a11y ); ?>"><?php esc_html_e( 'Accessibility', 'hsc' ); ?></a>
	<?php endif; ?>
</p>
<!-- /wp:paragraph -->
