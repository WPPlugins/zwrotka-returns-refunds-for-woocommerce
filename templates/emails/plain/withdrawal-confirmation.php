<?php
/**
 * Withdrawal confirmation (plain text).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text: tags are stripped, HTML entities must not be added.
echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";
echo $body . "\n\n";
esc_html_e( 'Statement:', 'zwrotka-returns-refunds-for-woocommerce' );
echo "\n" . wp_strip_all_tags( $request->statement() ) . "\n\n";
echo wp_strip_all_tags( sprintf( /* translators: %s: date and time */ __( 'Submitted: %s', 'zwrotka-returns-refunds-for-woocommerce' ), $submitted ) ) . "\n";
echo wp_strip_all_tags( sprintf( /* translators: %s: order number */ __( 'Order: #%s', 'zwrotka-returns-refunds-for-woocommerce' ), \WebAsedi\Zwrotka\Emails\RequestEmail::order_number( $request ) ) ) . "\n";
echo wp_strip_all_tags( sprintf( /* translators: %s: request number */ __( 'Request number: %s', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ) ) . "\n\n";
esc_html_e( 'Next steps', 'zwrotka-returns-refunds-for-woocommerce' );
echo "\n";
esc_html_e( 'We will review your statement and contact you with return instructions. You will be informed by e-mail about every status change.', 'zwrotka-returns-refunds-for-woocommerce' );
echo "\n\n";
if ( ! empty( $inpost_return ) ) {
	\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $inpost_return, true );
}
if ( $additional_content ) {
	echo wp_strip_all_tags( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
