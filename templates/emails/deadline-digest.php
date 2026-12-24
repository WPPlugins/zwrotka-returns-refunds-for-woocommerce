<?php
/**
 * Deadline digest, admin (HTML).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<p><?php esc_html_e( 'These requests are due within 3 days or overdue:', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
<ul>
<?php foreach ( $items as $wa_item ) : // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
	<li><a href="<?php echo esc_url( $wa_item['url'] ); ?>"><?php echo esc_html( $wa_item['number'] ); ?></a> &ndash; <?php echo esc_html( $wa_item['type'] . ', ' . $wa_item['customer'] ); ?> &ndash; <?php echo esc_html( wp_date( get_option( 'date_format' ), $wa_item['due'] ) ); ?><?php echo $wa_item['due'] < time() ? ' <strong>' . esc_html__( '(overdue)', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped. ?></li>
<?php endforeach; ?>
</ul>
<?php
do_action( 'woocommerce_email_footer', $email );
