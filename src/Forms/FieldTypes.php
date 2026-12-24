<?php
/**
 * Form builder field types.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * The nine field types of the builder.
 */
final class FieldTypes {

	/**
	 * Type => label.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'text'        => __( 'Text', 'zwrotka-returns-refunds-for-woocommerce' ),
			'textarea'    => __( 'Text area', 'zwrotka-returns-refunds-for-woocommerce' ),
			'checkbox'    => __( 'Checkbox', 'zwrotka-returns-refunds-for-woocommerce' ),
			'radio'       => __( 'Radio buttons', 'zwrotka-returns-refunds-for-woocommerce' ),
			'select'      => __( 'Dropdown', 'zwrotka-returns-refunds-for-woocommerce' ),
			'multiselect' => __( 'Multiple choice', 'zwrotka-returns-refunds-for-woocommerce' ),
			'upload'      => __( 'File upload', 'zwrotka-returns-refunds-for-woocommerce' ),
			'html'        => __( 'Static text (HTML)', 'zwrotka-returns-refunds-for-woocommerce' ),
			'consent'     => __( 'Consent', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * Type keys.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::labels() );
	}

	/**
	 * Whether the type has a list of options.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	public static function has_options( string $type ): bool {
		return in_array( $type, array( 'radio', 'select', 'multiselect' ), true );
	}
}
