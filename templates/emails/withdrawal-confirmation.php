<?php
/**
 * Withdrawal confirmation (HTML). Override in yourtheme/woocommerce/emails/.
 *
 * @package Zwrotka
 * @var \WebAsedi\Zwrotka\Requests\Request $request
 * @var string $submitted
 * @var string $body Editable introduction (sanitized HTML).
 */

defined( 'ABSPATH' ) || exit;
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post() and escaped placeholders. ?>
<p>
	<strong><?php esc_html_e( 'Statement:', 'zwrotka-returns-refunds-for-woocommerce' ); ?></strong><br>
	<?php echo nl2br( esc_html( $request->statement() ) ); ?>
</p>
<ul>
	<li><?php echo esc_html( sprintf( /* translators: %s: date and time */ __( 'Submitted: %s', 'zwrotka-returns-refunds-for-woocommerce' ), $submitted ) ); ?></li>
	<li><?php echo esc_html( sprintf( /* translators: %s: order number */ __( 'Order: #%s', 'zwrotka-returns-refunds-for-woocommerce' ), \WebAsedi\Zwrotka\Emails\RequestEmail::order_number( $request ) ) ); ?></li>
	<li><?php echo esc_html( sprintf( /* translators: %s: request number */ __( 'Request number: %s', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ) ); ?></li>
</ul>
<p><strong><?php esc_html_e( 'Next steps', 'zwrotka-returns-refunds-for-woocommerce' ); ?></strong><br><?php esc_html_e( 'We will review your statement and contact you with return instructions. You will be informed by e-mail about every status change.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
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
