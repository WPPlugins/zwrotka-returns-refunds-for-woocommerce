<?php
/**
 * Status changed (plain text).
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
if ( 'rejected' === $request->status() && '' !== $request->rejection_text() ) {
	esc_html_e( 'Reason:', 'zwrotka-returns-refunds-for-woocommerce' );
	echo "\n" . wp_strip_all_tags( $request->rejection_text() ) . "\n\n";
}
if ( ! empty( $inpost_return ) ) {
	\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $inpost_return, true );
}
if ( $additional_content ) {
	echo wp_strip_all_tags( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
