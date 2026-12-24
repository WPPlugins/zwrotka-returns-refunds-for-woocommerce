<?php
/**
 * New message (HTML).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post() and escaped placeholders. ?>
<blockquote><?php echo nl2br( esc_html( $message ) ); ?></blockquote>
<?php if ( $sent_to_admin ) : ?>
<p><a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Reply in the admin panel', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
<?php endif; ?>
<?php
do_action( 'woocommerce_email_footer', $email );
