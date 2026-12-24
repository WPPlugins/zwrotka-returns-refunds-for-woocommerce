<?php
/**
 * Return code (HTML).
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;
do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post() and escaped placeholders. ?>
<?php
if ( ! empty( $inpost_return ) ) {
	\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $inpost_return );
}
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}
do_action( 'woocommerce_email_footer', $email );
