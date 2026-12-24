<?php
/**
 * Request form. Override in yourtheme/zwrotka/form/form.php.
 *
 * @package Zwrotka
 * @var \WC_Order $order
 * @var array     $types          Type => label.
 * @var string    $type           Selected type.
 * @var array     $values         Prefilled values.
 * @var array     $fields         Visible optional fields.
 * @var array     $refs           Carried upload references.
 * @var array     $rows           Item rows (id, name, max, image, price, bought, details).
 * @var bool      $multistep      Show one step at a time.
 * @var string[]  $steps          Step titles.
 * @var array     $reasons
 * @var array     $groups         Type => fields, policy_url, policy_title.
 * @var array     $field_errors   Field id => message.
 * @var array     $field_refs     Carried upload references of other upload fields (id => refs).
 * @var array     $refund_methods
 * @var array     $refund_labels
 * @var bool      $show_basis     Offer the complaint basis (an item has a warranty).
 * @var bool      $show_shipping  Offer the delivery-cost refund checkbox.
 * @var int       $max_files
 * @var string    $accept
 * @var string    $button_label
 * @var string    $title
 * @var string    $intro
 * @var string    $error
 * @var string    $form_class
 * @var string    $action
 * @var string    $action_key
 * @var string    $new_url
 */

defined( 'ABSPATH' ) || exit;

$wa_values = array_merge(
	array(
		'customer_name'   => '',
		'customer_email'  => '',
		'items'           => array(),
		'reason'          => '',
		'comment'         => '',
		'refund_method'   => '',
		'bank_account'    => '',
		'basis'           => 'non_conformity',
		'refund_shipping' => '',
		'fields'          => array(),
	),
	$values
);
?>
<div class="<?php echo esc_attr( $form_class ); ?>">
	<?php if ( '' !== $title ) : ?>
		<h2 class="<?php echo esc_attr( $form_class ); ?>__title"><?php echo esc_html( $title ); ?></h2>
	<?php endif; ?>
	<?php if ( '' !== $intro ) : ?>
		<p class="<?php echo esc_attr( $form_class ); ?>__intro"><?php echo esc_html( $intro ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $error ) : ?>
		<div class="<?php echo esc_attr( $form_class ); ?>__error" role="alert"><?php echo esc_html( $error ); ?></div>
	<?php endif; ?>
	<div class="<?php echo esc_attr( $form_class ); ?>__order">
		<div>
			<?php /* translators: %s: order number */ ?>
			<strong><?php echo esc_html( sprintf( __( 'Order #%s', 'zwrotka-returns-refunds-for-woocommerce' ), $order->get_order_number() ) ); ?></strong>
			<?php if ( $order->get_date_created() ) : ?>
				<?php /* translators: %s: date */ ?>
				<span><?php echo esc_html( sprintf( __( 'Placed on %s', 'zwrotka-returns-refunds-for-woocommerce' ), wc_format_datetime( $order->get_date_created() ) ) ); ?></span>
			<?php endif; ?>
		</div>
		<a class="<?php echo esc_attr( $form_class ); ?>__link" href="<?php echo esc_url( $new_url ); ?>"><?php esc_html_e( 'Not this order?', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a>
	</div>
	<?php if ( ! $types ) : ?>
		<div class="<?php echo esc_attr( $form_class ); ?>__error" role="alert"><?php esc_html_e( 'No request can be submitted for this order.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></div>
	<?php else : ?>
		<?php
		if ( $multistep ) {
			\WebAsedi\Zwrotka\Frontend\Template::get(
				'form/steps.php',
				array(
					'steps'      => $steps,
					'current'    => 0,
					'form_class' => $form_class,
				)
			);
		}
		?>
	<form method="post" action="<?php echo esc_url( $action ); ?>" enctype="multipart/form-data" data-zwrotka-form<?php echo $multistep ? ' data-multistep' : ''; ?>>
		<input type="hidden" name="action" value="<?php echo esc_attr( $action_key ); ?>">
		<input type="hidden" name="step" value="review">
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>">
		<?php wp_nonce_field( $action_key ); ?>
		<?php foreach ( $refs as $wa_ref ) : ?>
			<input type="hidden" name="attachment_refs[]" value="<?php echo esc_attr( $wa_ref ); ?>">
		<?php endforeach; ?>
		<?php foreach ( $field_refs as $wa_field_id => $wa_field_refs ) : ?>
			<?php foreach ( $wa_field_refs as $wa_ref ) : ?>
				<input type="hidden" name="zf_refs[<?php echo esc_attr( (string) $wa_field_id ); ?>][]" value="<?php echo esc_attr( $wa_ref ); ?>">
			<?php endforeach; ?>
		<?php endforeach; ?>
		<?php do_action( \WebAsedi\Zwrotka\Prefix::hook( 'form_before_fields' ), $order ); ?>
		<div class="<?php echo esc_attr( $form_class ); ?>__step" data-step>
			<h3 class="<?php echo esc_attr( $form_class ); ?>__step-title" tabindex="-1"><?php echo esc_html( $steps[0] ); ?></h3>
			<?php
			$wa_hints = array(
				'withdrawal'   => array( __( 'Send the goods back without giving a reason.', 'zwrotka-returns-refunds-for-woocommerce' ), 'M9 14 4 9l5-5M4 9h11a5 5 0 0 1 0 10h-3' ),
				'complaint'    => array( __( 'Something is faulty or not as described.', 'zwrotka-returns-refunds-for-woocommerce' ), 'M12 8v5m0 3.5v.01M10.3 4 2.6 18a2 2 0 0 0 1.7 3h15.4a2 2 0 0 0 1.7-3L13.7 4a2 2 0 0 0-3.4 0Z' ),
				'cancellation' => array( __( 'Cancel an order you have not received yet.', 'zwrotka-returns-refunds-for-woocommerce' ), 'M18 6 6 18M6 6l12 12' ),
				'repair'       => array( __( 'Have the product repaired.', 'zwrotka-returns-refunds-for-woocommerce' ), 'M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-3-3Z' ),
				'exchange'     => array( __( 'Swap it for another product or variant.', 'zwrotka-returns-refunds-for-woocommerce' ), 'M7 7h13l-4-4M17 17H4l4 4' ),
			);
			?>
			<fieldset class="<?php echo esc_attr( $form_class ); ?>__field <?php echo esc_attr( $form_class ); ?>__types">
				<legend><?php esc_html_e( 'What would you like to do?', 'zwrotka-returns-refunds-for-woocommerce' ); ?></legend>
				<div class="<?php echo esc_attr( $form_class ); ?>__tiles">
					<?php foreach ( $types as $key => $label ) : ?>
						<label class="<?php echo esc_attr( $form_class ); ?>__tile">
							<input type="radio" name="type" value="<?php echo esc_attr( $key ); ?>" <?php checked( $type, $key ); ?>>
							<?php if ( isset( $wa_hints[ $key ] ) ) : ?>
								<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?php echo esc_attr( $wa_hints[ $key ][1] ); ?>"/></svg>
							<?php endif; ?>
							<strong><?php echo esc_html( $label ); ?></strong>
							<?php if ( isset( $wa_hints[ $key ] ) ) : ?>
								<span><?php echo esc_html( $wa_hints[ $key ][0] ); ?></span>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>
			<?php if ( ! empty( $fields['items'] ) && $rows ) : ?>
				<fieldset class="<?php echo esc_attr( $form_class ); ?>__field">
					<legend><?php esc_html_e( 'Which products?', 'zwrotka-returns-refunds-for-woocommerce' ); ?></legend>
					<div class="<?php echo esc_attr( $form_class ); ?>__items-head">
						<p class="<?php echo esc_attr( $form_class ); ?>__help"><?php esc_html_e( 'Tick the products. Tick nothing to include the whole order.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
						<button type="button" class="<?php echo esc_attr( $form_class ); ?>__link" data-all data-none="<?php esc_attr_e( 'Clear selection', 'zwrotka-returns-refunds-for-woocommerce' ); ?>" hidden><?php esc_html_e( 'Select all', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button>
					</div>
					<ul class="<?php echo esc_attr( $form_class ); ?>__items">
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$wa_id     = $form_class . '-item-' . $row['id'];
							$wa_picked = (int) ( $wa_values['items'][ $row['id'] ] ?? 0 );
							?>
							<li class="<?php echo esc_attr( $form_class ); ?>__item<?php echo 0 === $row['max'] ? ' is-unavailable' : ''; ?>">
								<label for="<?php echo esc_attr( $wa_id ); ?>">
									<input type="checkbox" id="<?php echo esc_attr( $wa_id ); ?>" name="items[<?php echo esc_attr( (string) $row['id'] ); ?>]" value="<?php echo esc_attr( (string) $row['max'] ); ?>" <?php checked( $wa_picked > 0 ); ?> <?php disabled( 0 === $row['max'] ); ?>>
									<span class="<?php echo esc_attr( $form_class ); ?>__thumb"><?php echo wp_kses_post( $row['image'] ); ?></span>
									<span class="<?php echo esc_attr( $form_class ); ?>__item-text">
										<strong><?php echo esc_html( $row['name'] ); ?></strong>
										<?php /* translators: %d: quantity */ ?>
										<span><?php echo esc_html( sprintf( __( 'Quantity: %d', 'zwrotka-returns-refunds-for-woocommerce' ), $row['bought'] ) ); ?> · <?php echo wp_kses_post( $row['price'] ); ?></span>
										<?php if ( 0 === $row['max'] ) : ?>
											<em><?php esc_html_e( 'Cannot be selected for this request.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></em>
										<?php endif; ?>
									</span>
								</label>
								<?php if ( $row['max'] > 1 ) : ?>
									<p class="<?php echo esc_attr( $form_class ); ?>__qty">
										<label for="<?php echo esc_attr( $wa_id ); ?>-qty"><?php esc_html_e( 'How many?', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
										<select id="<?php echo esc_attr( $wa_id ); ?>-qty" name="qty[<?php echo esc_attr( (string) $row['id'] ); ?>]" data-stepper data-less="<?php esc_attr_e( 'One less', 'zwrotka-returns-refunds-for-woocommerce' ); ?>" data-more="<?php esc_attr_e( 'One more', 'zwrotka-returns-refunds-for-woocommerce' ); ?>">
											<?php for ( $wa_n = 1; $wa_n <= $row['max']; $wa_n++ ) : ?>
												<option value="<?php echo esc_attr( (string) $wa_n ); ?>" <?php selected( $wa_picked ? $wa_picked : $row['max'], $wa_n ); ?>><?php echo esc_html( (string) $wa_n ); ?></option>
											<?php endfor; ?>
										</select>
									</p>
								<?php endif; ?>
								<?php if ( '' !== $row['details'] ) : ?>
									<details>
										<summary><?php esc_html_e( 'Show details', 'zwrotka-returns-refunds-for-woocommerce' ); ?></summary>
										<?php echo wp_kses_post( $row['details'] ); ?>
									</details>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</fieldset>
			<?php endif; ?>
		</div>
		<div class="<?php echo esc_attr( $form_class ); ?>__step" data-step>
		<h3 class="<?php echo esc_attr( $form_class ); ?>__step-title" tabindex="-1"><?php echo esc_html( $steps[1] ); ?></h3>
		<?php if ( ! empty( $show_basis ) ) : ?>
			<p class="<?php echo esc_attr( $form_class ); ?>__field" data-type="complaint">
				<label for="<?php echo esc_attr( $form_class ); ?>-basis"><?php esc_html_e( 'Complaint basis', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
				<select id="<?php echo esc_attr( $form_class ); ?>-basis" name="basis">
					<option value="non_conformity" <?php selected( $wa_values['basis'], 'non_conformity' ); ?>><?php esc_html_e( 'Statutory non-conformity of the goods', 'zwrotka-returns-refunds-for-woocommerce' ); ?></option>
					<option value="warranty" <?php selected( $wa_values['basis'], 'warranty' ); ?>><?php esc_html_e( 'Warranty', 'zwrotka-returns-refunds-for-woocommerce' ); ?></option>
				</select>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $show_shipping ) ) : ?>
			<p class="<?php echo esc_attr( $form_class ); ?>__field">
				<label><input type="checkbox" name="refund_shipping" value="1" <?php checked( '1', (string) $wa_values['refund_shipping'] ); ?>> <?php esc_html_e( 'Please also refund the delivery cost', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
			</p>
		<?php endif; ?>
		<?php foreach ( $groups as $wa_type => $wa_group ) : ?>
			<?php if ( $wa_group['fields'] ) : ?>
				<div class="<?php echo esc_attr( $form_class ); ?>__group" data-type="<?php echo esc_attr( $wa_type ); ?>">
					<?php if ( count( $groups ) > 1 ) : ?>
						<p class="<?php echo esc_attr( $form_class ); ?>__group-title"><strong><?php echo esc_html( $types[ $wa_type ] ?? $wa_type ); ?></strong></p>
					<?php endif; ?>
					<?php foreach ( $wa_group['fields'] as $wa_field ) : ?>
						<?php
						$wa_core = 'upload' === $wa_field['type'] ? ( 'attachments' === $wa_field['id'] ? 'attachments' : 'zfile_' . $wa_field['id'] ) : 'zf[' . $wa_type . '][' . $wa_field['id'] . ']';
						\WebAsedi\Zwrotka\Frontend\Template::get(
							'form/field.php',
							array(
								'field'        => $wa_field,
								'input_name'   => $wa_core,
								'field_id'     => $form_class . '-' . $wa_type . '-' . $wa_field['id'],
								'value'        => $wa_type === $type ? ( in_array( $wa_field['id'], array( 'reason', 'comment' ), true ) ? $wa_values[ $wa_field['id'] ] : ( $wa_values['fields'][ $wa_field['id'] ] ?? '' ) ) : '',
								'error'        => $wa_type === $type ? (string) ( $field_errors[ $wa_field['id'] ] ?? '' ) : '',
								'policy_url'   => $wa_group['policy_url'],
								'policy_title' => $wa_group['policy_title'],
								'accept'       => $accept,
								'form_class'   => $form_class,
								'form_type'    => $wa_type,
							)
						);
						?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		<?php endforeach; ?>
		<?php do_action( \WebAsedi\Zwrotka\Prefix::hook( 'form_after_fields' ), $order ); ?>
		<?php if ( ! empty( $fields['refund'] ) && $refund_methods ) : ?>
			<fieldset class="<?php echo esc_attr( $form_class ); ?>__field">
				<legend><?php esc_html_e( 'Refund method (optional)', 'zwrotka-returns-refunds-for-woocommerce' ); ?></legend>
				<div class="<?php echo esc_attr( $form_class ); ?>__chips">
					<?php foreach ( array( '' => __( 'No preference', 'zwrotka-returns-refunds-for-woocommerce' ) ) + array_combine( $refund_methods, $refund_methods ) as $wa_method => $wa_text ) : ?>
						<label class="<?php echo esc_attr( $form_class ); ?>__chip">
							<input type="radio" name="refund_method" value="<?php echo esc_attr( $wa_method ); ?>" <?php checked( (string) $wa_values['refund_method'], (string) $wa_method ); ?>>
							<span><?php echo esc_html( '' === $wa_method ? $wa_text : ( $refund_labels[ $wa_method ] ?? $wa_method ) ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>
		<?php endif; ?>
		<?php if ( ! empty( $fields['bank'] ) && in_array( 'bank_transfer', $refund_methods, true ) ) : ?>
			<?php $wa_bank_error = (string) ( $field_errors['bank_account'] ?? '' ); ?>
			<p class="<?php echo esc_attr( $form_class ); ?>__field"<?php echo ! empty( $fields['refund'] ) ? ' data-when="bank_transfer"' : ''; ?>>
				<label for="<?php echo esc_attr( $form_class ); ?>-bank"><?php esc_html_e( 'Bank account number (for a bank transfer)', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $form_class ); ?>-bank" name="bank_account" value="<?php echo esc_attr( $wa_values['bank_account'] ); ?>" autocomplete="off" maxlength="42" spellcheck="false"<?php echo 0 === strpos( get_locale(), 'pl' ) ? ' inputmode="numeric"' : ''; ?> data-iban data-invalid="<?php esc_attr_e( 'This account number is not correct. Check the digits.', 'zwrotka-returns-refunds-for-woocommerce' ); ?>" aria-describedby="<?php echo esc_attr( $form_class ); ?>-bank-help"<?php echo '' !== $wa_bank_error ? ' aria-invalid="true"' : ''; ?>>
				<span class="<?php echo esc_attr( $form_class ); ?>__field-error" role="alert"<?php echo '' === $wa_bank_error ? ' hidden' : ''; ?>><?php echo esc_html( $wa_bank_error ); ?></span>
				<span class="<?php echo esc_attr( $form_class ); ?>__help" id="<?php echo esc_attr( $form_class ); ?>-bank-help"><?php esc_html_e( 'Check the account number carefully: we will send your money to it.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></span>
			</p>
		<?php endif; ?>
		<h4 class="<?php echo esc_attr( $form_class ); ?>__section"><?php esc_html_e( 'Your details', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h4>
		<div class="<?php echo esc_attr( $form_class ); ?>__columns">
		<p class="<?php echo esc_attr( $form_class ); ?>__field">
			<label for="<?php echo esc_attr( $form_class ); ?>-name"><?php esc_html_e( 'Name', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $form_class ); ?>-name" name="customer_name" value="<?php echo esc_attr( $wa_values['customer_name'] ); ?>" required autocomplete="name">
		</p>
		<p class="<?php echo esc_attr( $form_class ); ?>__field">
			<label for="<?php echo esc_attr( $form_class ); ?>-email"><?php esc_html_e( 'E-mail', 'zwrotka-returns-refunds-for-woocommerce' ); ?></label>
			<input type="email" id="<?php echo esc_attr( $form_class ); ?>-email" name="customer_email" value="<?php echo esc_attr( $wa_values['customer_email'] ); ?>" required autocomplete="email">
		</p>
		</div>
		<?php do_action( \WebAsedi\Zwrotka\Prefix::hook( 'form_before_submit' ), $order ); ?>
		</div>
		<p class="<?php echo esc_attr( $form_class ); ?>__actions">
			<button type="button" class="<?php echo esc_attr( $form_class ); ?>__back" data-back hidden><?php esc_html_e( 'Back', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button>
			<button type="button" class="<?php echo esc_attr( $form_class ); ?>__button" data-next hidden><?php esc_html_e( 'Next', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button>
			<button type="submit" class="<?php echo esc_attr( $form_class ); ?>__button" data-send><?php echo esc_html( $button_label ); ?></button>
		</p>
		<?php if ( isset( $types['withdrawal'] ) ) : ?>
			<p class="<?php echo esc_attr( $form_class ); ?>__model"><a href="<?php echo esc_url( \WebAsedi\Zwrotka\Frontend\ReturnSlip::model_form_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Model withdrawal form', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
		<?php endif; ?>
	</form>
	<?php endif; ?>
</div>
