<?php
/**
 * One form-builder field. Override in yourtheme/zwrotka/form/field.php.
 *
 * @package Zwrotka
 * @var array  $field        Field config (id, type, label, description, help, required, options, css_class, min_length, max_length, max_files).
 * @var string $input_name         Input name (without [] for lists).
 * @var string $field_id     HTML id.
 * @var mixed  $value        Current value (string or list).
 * @var string $error        Error message.
 * @var string $policy_url   Policy page URL for consent fields.
 * @var string $policy_title Policy page title.
 * @var string $accept       Accepted file extensions for uploads.
 * @var string $form_class
 * @var string $form_type    Request type of the field group.
 */

defined( 'ABSPATH' ) || exit;
if ( 'withdrawal' === ( $form_type ?? '' ) ) {
	// Art. 11a: nothing may hold a withdrawal back, not even browser-side validation.
	$field = array_merge(
		$field,
		array(
			'required'   => false,
			'min_length' => 0,
			'max_length' => 0,
		)
	);
}
$wa_type  = $field['type'];
$wa_class = $form_class . '__field' . ( '' !== $field['css_class'] ? ' ' . $field['css_class'] : '' );
if ( 'html' === $wa_type ) :
	?>
	<div class="<?php echo esc_attr( $wa_class ); ?>"><?php echo wp_kses_post( $field['description'] ); ?></div>
	<?php
	return;
endif;
$wa_described = array();
foreach ( array(
	'desc'  => '' !== $field['description'],
	'help'  => '' !== $field['help'],
	'error' => '' !== $error,
) as $wa_part => $wa_present ) {
	if ( $wa_present ) {
		$wa_described[] = $field_id . '-' . $wa_part;
	}
}
$wa_attrs = ( $wa_described ? ' aria-describedby="' . esc_attr( implode( ' ', $wa_described ) ) . '"' : '' )
	. ( $field['required'] ? ' aria-required="true"' : '' )
	. ( '' !== $error ? ' aria-invalid="true"' : '' );
$wa_mark  = $field['required'] ? ' <span class="' . esc_attr( $form_class ) . '__required" aria-hidden="true">*</span>' : '';
$wa_list  = (array) $value;
$wa_wrap  = 'radio' === $wa_type ? 'fieldset' : 'p';
?>
<<?php echo esc_html( $wa_wrap ); ?> class="<?php echo esc_attr( $wa_class ); ?>"<?php echo 'fieldset' === $wa_wrap ? $wa_attrs : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>>
	<?php if ( 'radio' === $wa_type ) : ?>
		<legend><?php echo esc_html( $field['label'] ); ?><?php echo $wa_mark; // phpcs:ignore WordPress.Security.EscapeOutput ?></legend>
	<?php elseif ( ! in_array( $wa_type, array( 'checkbox', 'consent' ), true ) ) : ?>
		<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ); ?><?php echo $wa_mark; // phpcs:ignore WordPress.Security.EscapeOutput ?></label>
	<?php endif; ?>
	<?php if ( '' !== $field['description'] ) : ?>
		<span class="<?php echo esc_attr( $form_class ); ?>__description" id="<?php echo esc_attr( $field_id . '-desc' ); ?>"><?php echo esc_html( $field['description'] ); ?></span>
	<?php endif; ?>
	<?php if ( 'text' === $wa_type ) : ?>
		<input type="text" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $input_name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>"<?php echo $field['min_length'] ? ' minlength="' . esc_attr( (string) $field['min_length'] ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $field['max_length'] ? ' maxlength="' . esc_attr( (string) $field['max_length'] ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $wa_attrs; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
	<?php elseif ( 'textarea' === $wa_type ) : ?>
		<textarea id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $input_name ); ?>" rows="4"<?php echo $field['min_length'] ? ' minlength="' . esc_attr( (string) $field['min_length'] ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $field['max_length'] ? ' maxlength="' . esc_attr( (string) $field['max_length'] ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $wa_attrs; // phpcs:ignore WordPress.Security.EscapeOutput ?>><?php echo esc_textarea( (string) $value ); ?></textarea>
	<?php elseif ( 'select' === $wa_type || 'multiselect' === $wa_type ) : ?>
		<select id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $input_name . ( 'multiselect' === $wa_type ? '[]' : '' ) ); ?>"<?php echo 'multiselect' === $wa_type ? ' multiple' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $wa_attrs; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<?php if ( 'select' === $wa_type ) : ?>
				<option value=""></option>
			<?php endif; ?>
			<?php foreach ( $field['options'] as $wa_option ) : ?>
				<option value="<?php echo esc_attr( $wa_option ); ?>" <?php selected( in_array( $wa_option, $wa_list, true ) ); ?>><?php echo esc_html( $wa_option ); ?></option>
			<?php endforeach; ?>
		</select>
	<?php elseif ( 'radio' === $wa_type ) : ?>
		<?php foreach ( $field['options'] as $wa_i => $wa_option ) : ?>
			<label><input type="radio" id="<?php echo esc_attr( $field_id . '-' . $wa_i ); ?>" name="<?php echo esc_attr( $input_name ); ?>" value="<?php echo esc_attr( $wa_option ); ?>" <?php checked( (string) $value, $wa_option ); ?>> <?php echo esc_html( $wa_option ); ?></label>
		<?php endforeach; ?>
	<?php elseif ( 'checkbox' === $wa_type || 'consent' === $wa_type ) : ?>
		<label>
			<input type="checkbox" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $input_name ); ?>" value="1" <?php checked( '1', (string) $value ); ?><?php echo $wa_attrs; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<?php echo esc_html( $field['label'] ); ?><?php echo $wa_mark; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php if ( 'consent' === $wa_type && '' !== $policy_url ) : ?>
				(<a href="<?php echo esc_url( $policy_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '' !== $policy_title ? $policy_title : __( 'Read more', 'zwrotka-returns-refunds-for-woocommerce' ) ); ?></a>)
			<?php endif; ?>
		</label>
	<?php elseif ( 'upload' === $wa_type ) : ?>
		<input type="file" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $input_name ); ?>[]" multiple accept="<?php echo esc_attr( $accept ); ?>"<?php echo $wa_attrs; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
	<?php endif; ?>
	<?php if ( '' !== $field['help'] ) : ?>
		<span class="<?php echo esc_attr( $form_class ); ?>__help" id="<?php echo esc_attr( $field_id . '-help' ); ?>"><?php echo esc_html( $field['help'] ); ?></span>
	<?php endif; ?>
	<?php if ( '' !== $error ) : ?>
		<span class="<?php echo esc_attr( $form_class ); ?>__field-error" id="<?php echo esc_attr( $field_id . '-error' ); ?>" role="alert"><?php echo esc_html( $error ); ?></span>
	<?php endif; ?>
</<?php echo esc_html( $wa_wrap ); ?>>
