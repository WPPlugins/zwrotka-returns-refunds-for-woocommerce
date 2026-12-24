<?php
/**
 * InPost return code or label. Override in yourtheme/zwrotka/inpost-return.php.
 *
 * @package Zwrotka
 * @var array $view pending, and when ready: code, label_url, expires.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="<?php echo esc_attr( \WebAsedi\Zwrotka\Prefix::css( 'inpost-return' ) ); ?>" style="margin:1.25em 0;padding:1em 1.25em;border:2px solid #ffcc00;border-radius:8px;text-align:center">
<?php if ( $view['pending'] ) : ?>
	<p style="margin:0"><?php esc_html_e( 'We will send you the InPost return code by e-mail.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
<?php else : ?>
	<?php if ( '' !== $view['code'] ) : ?>
		<p style="margin:0"><?php esc_html_e( 'Your InPost drop-off code', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
		<p style="margin:.25em 0;font-size:2em;font-weight:700;letter-spacing:.12em"><?php echo esc_html( $view['code'] ); ?></p>
		<p style="margin:0"><?php esc_html_e( 'Pack the goods and enter this code at any InPost Paczkomat. You do not need to print anything.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
	<?php else : ?>
		<p style="margin:0 0 .75em"><a class="button" href="<?php echo esc_url( $view['label_url'] ); ?>"><?php esc_html_e( 'Download the InPost label (PDF)', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
		<p style="margin:0"><?php esc_html_e( 'Print the label, stick it on the parcel and send it with InPost.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $view['cost'] ) : ?>
		<p style="margin:.5em 0 0"><?php echo esc_html( sprintf( /* translators: %s: amount */ __( 'The return shipment costs %s. It will be deducted from your refund.', 'zwrotka-returns-refunds-for-woocommerce' ), $view['cost'] ) ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $view['expires'] ) : ?>
		<p style="margin:.5em 0 0"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Send it by %s.', 'zwrotka-returns-refunds-for-woocommerce' ), $view['expires'] ) ); ?></p>
	<?php endif; ?>
<?php endif; ?>
</div>
