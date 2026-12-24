<?php
/**
 * InPost return code or label, plain text.
 *
 * @package Zwrotka
 * @var array $view pending, and when ready: code, label_url, expires.
 */

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text: tags are stripped, HTML entities must not be added.
if ( $view['pending'] ) {
	echo wp_strip_all_tags( __( 'We will send you the InPost return code by e-mail.', 'zwrotka-returns-refunds-for-woocommerce' ) ) . "\n\n";
	return;
}
if ( '' !== $view['code'] ) {
	echo wp_strip_all_tags( __( 'Your InPost drop-off code', 'zwrotka-returns-refunds-for-woocommerce' ) ) . ': ' . wp_strip_all_tags( $view['code'] ) . "\n";
	echo wp_strip_all_tags( __( 'Pack the goods and enter this code at any InPost Paczkomat. You do not need to print anything.', 'zwrotka-returns-refunds-for-woocommerce' ) ) . "\n";
} else {
	echo wp_strip_all_tags( __( 'Download the InPost label (PDF)', 'zwrotka-returns-refunds-for-woocommerce' ) ) . ': ' . esc_url( $view['label_url'] ) . "\n";
}
if ( '' !== $view['cost'] ) {
	echo wp_strip_all_tags( sprintf( /* translators: %s: amount */ __( 'The return shipment costs %s. It will be deducted from your refund.', 'zwrotka-returns-refunds-for-woocommerce' ), $view['cost'] ) ) . "\n";
}
if ( '' !== $view['expires'] ) {
	echo wp_strip_all_tags( sprintf( /* translators: %s: date */ __( 'Send it by %s.', 'zwrotka-returns-refunds-for-woocommerce' ), $view['expires'] ) ) . "\n";
}
echo "\n";
