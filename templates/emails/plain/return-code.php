<?php
/**
 * Return code (plain text).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text: tags are stripped, HTML entities must not be added.
echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";
echo $body . "\n\n";
if ( ! empty( $inpost_return ) ) {
	\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $inpost_return, true );
}
if ( $additional_content ) {
	echo wp_strip_all_tags( wptexturize( $additional_content ) ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
