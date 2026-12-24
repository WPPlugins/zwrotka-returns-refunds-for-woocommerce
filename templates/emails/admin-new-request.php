<?php
/**
 * New request, admin (HTML).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post() and escaped placeholders. ?>
<?php if ( '' !== $request->basis() ) : ?>
<p><?php echo esc_html( sprintf( /* translators: %s: complaint basis */ __( 'Complaint basis: %s', 'zwrotka-returns-refunds-for-woocommerce' ), \WebAsedi\Zwrotka\Admin\RequestMetaBox::basis_label( $request->basis() ) ) ); ?></p>
<?php endif; ?>
<p><a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Open the request', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
<?php
do_action( 'woocommerce_email_footer', $email );
