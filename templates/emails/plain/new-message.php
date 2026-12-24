<?php
/**
 * New message (plain text).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text: tags are stripped, HTML entities must not be added.
echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";
echo $body . "\n\n";
echo wp_strip_all_tags( $message ) . "\n\n";
if ( $sent_to_admin ) {
	echo esc_url( $edit_url ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
