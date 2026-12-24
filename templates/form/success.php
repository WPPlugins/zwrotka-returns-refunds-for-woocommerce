<?php
/**
 * Success message. Override in yourtheme/zwrotka/form/success.php.
 *
 * @package Zwrotka
 * @var int    $request_id
 * @var string $number     Request number.
 * @var array|null $inpost InPost return code or label.
 */

defined( 'ABSPATH' ) || exit;
$wa_class = \WebAsedi\Zwrotka\Prefix::css( 'form' );
?>
<div class="<?php echo esc_attr( $wa_class ); ?> <?php echo esc_attr( $wa_class ); ?>--success" role="status">
	<svg viewBox="0 0 24 24" width="56" height="56" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m7.5 12.5 3 3 6-6.5"/></svg>
	<h2 class="<?php echo esc_attr( $wa_class ); ?>__title"><?php esc_html_e( 'Thank you, your request was received', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h2>
	<p>
		<?php
		/* translators: %s: request number */
		echo esc_html( sprintf( __( 'Request number: %s. We sent a confirmation to your e-mail address; keep it as proof.', 'zwrotka-returns-refunds-for-woocommerce' ), $number ?? '#' . $request_id ) );
		?>
	</p>
	<?php
	if ( ! empty( $inpost ) ) {
		\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $inpost );
	}
	?>
</div>
