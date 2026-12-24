<?php
/**
 * Status changed (HTML).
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
<?php if ( 'rejected' === $request->status() && '' !== $request->rejection_text() ) : ?>
<p><strong><?php esc_html_e( 'Reason:', 'zwrotka-returns-refunds-for-woocommerce' ); ?></strong><br><?php echo nl2br( esc_html( $request->rejection_text() ) ); ?></p>
<?php endif; ?>
<?php
if ( ! empty( $inpost_return ) ) {
	\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $inpost_return );
}
?>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
