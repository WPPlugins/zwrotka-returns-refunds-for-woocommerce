<?php
/**
 * Summary before the request is registered. Override in yourtheme/zwrotka/form/summary.php.
 *
 * @package Zwrotka
 * @var \WC_Order $order
 * @var string    $type
 * @var string    $label
 * @var array     $values
 * @var array     $lines
 * @var array     $refs
 * @var array     $field_rows    Label => display value of the form-builder answers.
 * @var array     $field_hidden  Hidden inputs (name, value) carrying those answers.
 * @var string    $confirm_label
 * @var string    $error
 * @var string    $form_class
 * @var string    $action
 * @var string    $action_key
 * @var string    $back
 * @var bool      $multistep
 * @var string[]  $steps
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="<?php echo esc_attr( $form_class ); ?> <?php echo esc_attr( $form_class ); ?>--summary">
	<h2 class="<?php echo esc_attr( $form_class ); ?>__title"><?php esc_html_e( 'Check your request', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h2>
	<?php
	if ( $multistep ) {
		\WebAsedi\Zwrotka\Frontend\Template::get(
			'form/steps.php',
			array(
				'steps'      => $steps,
				'current'    => 2,
				'form_class' => $form_class,
			)
		);
	}
	?>
	<dl class="<?php echo esc_attr( $form_class ); ?>__summary">
		<dt><?php esc_html_e( 'Request type', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
		<dd><?php echo esc_html( $label ); ?></dd>
		<dt><?php esc_html_e( 'Order', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
		<dd><?php echo esc_html( '#' . $order->get_order_number() ); ?></dd>
		<dt><?php esc_html_e( 'Name', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
		<dd><?php echo esc_html( $values['customer_name'] ); ?></dd>
		<dt><?php esc_html_e( 'E-mail', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
		<dd><?php echo esc_html( $values['customer_email'] ); ?></dd>
		<dt><?php esc_html_e( 'Items', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
		<dd><?php echo $lines ? implode( '<br>', array_map( 'esc_html', $lines ) ) : esc_html__( 'Whole order', 'zwrotka-returns-refunds-for-woocommerce' ); // phpcs:ignore WordPress.Security.EscapeOutput -- each line is escaped. ?></dd>
		<?php if ( 'complaint' === $type && 'warranty' === ( $values['basis'] ?? '' ) ) : ?>
			<dt><?php esc_html_e( 'Complaint basis', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
			<dd><?php esc_html_e( 'Warranty', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dd>
		<?php endif; ?>
		<?php if ( ! empty( $values['refund_shipping'] ) ) : ?>
			<dt><?php esc_html_e( 'Delivery cost', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
			<dd><?php esc_html_e( 'Refund requested', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dd>
		<?php endif; ?>
		<?php if ( '' !== $values['reason'] ) : ?>
			<dt><?php esc_html_e( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
			<dd><?php echo esc_html( $values['reason'] ); ?></dd>
		<?php endif; ?>
		<?php if ( '' !== $values['comment'] ) : ?>
			<dt><?php esc_html_e( 'Comment', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
			<dd><?php echo nl2br( esc_html( $values['comment'] ) ); ?></dd>
		<?php endif; ?>
		<?php if ( '' !== $values['bank_account'] ) : ?>
			<?php $wa_account = preg_replace( '/[\s-]+/', '', strtoupper( $values['bank_account'] ) ); ?>
			<dt><?php esc_html_e( 'Bank account (check it)', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
			<?php
			// Polish numbers read as 2 digits and then groups of 4; IBANs as groups of 4.
			?>
			<dd><?php echo esc_html( trim( ctype_digit( $wa_account ) ? substr( $wa_account, 0, 2 ) . ' ' . chunk_split( substr( $wa_account, 2 ), 4, ' ' ) : chunk_split( $wa_account, 4, ' ' ) ) ); ?></dd>
		<?php endif; ?>
		<?php foreach ( $field_rows as $wa_label => $wa_display ) : ?>
			<dt><?php echo esc_html( $wa_label ); ?></dt>
			<dd><?php echo nl2br( esc_html( $wa_display ) ); ?></dd>
		<?php endforeach; ?>
		<?php if ( $refs ) : ?>
			<dt><?php esc_html_e( 'Attachments', 'zwrotka-returns-refunds-for-woocommerce' ); ?></dt>
			<dd><?php echo esc_html( (string) count( $refs ) ); ?></dd>
		<?php endif; ?>
	</dl>
	<form method="post" action="<?php echo esc_url( $action ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( $action_key ); ?>">
		<input type="hidden" name="step" value="confirm">
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>">
		<input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>">
		<?php foreach ( array( 'customer_name', 'customer_email', 'reason', 'comment', 'refund_method', 'bank_account' ) as $wa_field ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $wa_field ); ?>" value="<?php echo esc_attr( $values[ $wa_field ] ); ?>">
		<?php endforeach; ?>
		<?php foreach ( array( 'basis', 'refund_shipping' ) as $wa_field ) : ?>
			<?php if ( ! empty( $values[ $wa_field ] ) ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $wa_field ); ?>" value="<?php echo esc_attr( $values[ $wa_field ] ); ?>">
			<?php endif; ?>
		<?php endforeach; ?>
		<?php foreach ( $values['items'] as $wa_item_id => $wa_qty ) : ?>
			<input type="hidden" name="items[<?php echo esc_attr( (string) $wa_item_id ); ?>]" value="<?php echo esc_attr( (string) $wa_qty ); ?>">
		<?php endforeach; ?>
		<?php foreach ( $refs as $wa_ref ) : ?>
			<input type="hidden" name="attachment_refs[]" value="<?php echo esc_attr( $wa_ref ); ?>">
		<?php endforeach; ?>
		<?php foreach ( $field_hidden as $wa_hidden ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $wa_hidden[0] ); ?>" value="<?php echo esc_attr( $wa_hidden[1] ); ?>">
		<?php endforeach; ?>
		<?php wp_nonce_field( $action_key ); ?>
		<p class="<?php echo esc_attr( $form_class ); ?>__actions">
			<a class="<?php echo esc_attr( $form_class ); ?>__back" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a>
			<button type="submit" class="<?php echo esc_attr( $form_class ); ?>__button"><?php echo esc_html( $confirm_label ); ?></button>
		</p>
	</form>
</div>
