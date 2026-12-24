<?php
/**
 * Deadline digest, admin (plain text).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text: tags are stripped, HTML entities must not be added.
echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";
echo wp_strip_all_tags( __( 'These requests are due within 3 days or overdue:', 'zwrotka-returns-refunds-for-woocommerce' ) ) . "\n\n";
foreach ( $items as $wa_item ) {
	echo wp_strip_all_tags( $wa_item['number'] . ' - ' . $wa_item['type'] . ', ' . $wa_item['customer'] . ' - ' . wp_date( get_option( 'date_format' ), $wa_item['due'] ) ) . ( $wa_item['due'] < time() ? ' ' . __( '(overdue)', 'zwrotka-returns-refunds-for-woocommerce' ) : '' ) . "\n" . esc_url( $wa_item['url'] ) . "\n\n";
}
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
