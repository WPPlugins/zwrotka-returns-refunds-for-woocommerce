<?php
/**
 * Order lookup for guests. Override in yourtheme/zwrotka/form/lookup.php.
 *
 * @package Zwrotka
 * @var string $title
 * @var string $intro
 * @var string $error
 * @var string $form_class
 * @var string $action
 * @var string $action_key
 * @var string $email
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="<?php echo esc_attr( $form_class ); ?> <?php echo esc_attr( $form_class ); ?>--lookup">
	<?php if ( '' !== $title ) : ?>
		<h2 class="<?php echo esc_attr( $form_class ); ?>__title"><?php echo esc_html( $title ); ?></h2>
	<?php endif; ?>
	<?php if ( '' !== $intro ) : ?>
		<p class="<?php echo esc_attr( $form_class ); ?>__intro"><?php echo esc_html( $intro ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $error ) : ?>
		<div class="<?php echo esc_attr( $form_class ); ?>__error" role="alert"><?php echo esc_html( $error ); ?></div>
	<?php endif; ?>
	<p><?php esc_html_e( 'Enter your order number and the e-mail address used for the order.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
	<form method="post" action="<?php echo esc_url( $action ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( $action_key ); ?>">
		<input type="hidden" name="step" value="lookup">
		<?php wp_nonce_field( $action_key ); ?>
		<p class="<?php echo esc_attr( $form_class ); ?>__field">
			<label for="<?php echo esc_attr( $form_class ); ?>-number"><?php esc_html_e( 'Order number', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $form_class ); ?>-number" name="order_number" required>
		</p>
		<p class="<?php echo esc_attr( $form_class ); ?>__field">
			<label for="<?php echo esc_attr( $form_class ); ?>-lookup-email"><?php esc_html_e( 'E-mail', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
			<input type="email" id="<?php echo esc_attr( $form_class ); ?>-lookup-email" name="customer_email" value="<?php echo esc_attr( $email ); ?>" required>
		</p>
		<p><button type="submit" class="<?php echo esc_attr( $form_class ); ?>__button"><?php esc_html_e( 'Find order', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button></p>
	</form>
</div>
