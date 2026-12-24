<?php
/**
 * New request, admin (plain text).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text: tags are stripped, HTML entities must not be added.
echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";
echo $body . "\n\n";
if ( '' !== $request->basis() ) {
	echo wp_strip_all_tags( sprintf( /* translators: %s: complaint basis */ __( 'Complaint basis: %s', 'zwrotka-returns-refunds-for-woocommerce' ), \WebAsedi\Zwrotka\Admin\RequestMetaBox::basis_label( $request->basis() ) ) ) . "\n\n";
}
echo esc_url( $edit_url ) . "\n\n";
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
