<?php
/**
 * Validation and sanitization of builder fields.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Forms;

use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Withdrawal (Directive 2023/2673, art. 11a): extra fields are optional, so no error is ever returned for it;
 * values that are provided are still sanitized and kept.
 */
final class FieldValidator {

	/**
	 * Sanitized values of the input fields (html fields carry none).
	 *
	 * @param array $fields Field config list.
	 * @param array $input  Raw input (id => value). Upload fields: attachment IDs.
	 * @return array id => string|string[]|int[]
	 */
	public static function sanitize( array $fields, array $input ): array {
		$values = array();
		foreach ( $fields as $field ) {
			if ( 'html' === $field['type'] ) {
				continue;
			}
			$raw                    = $input[ $field['id'] ] ?? '';
			$values[ $field['id'] ] = self::clean( $field, $raw );
		}
		return $values;
	}

	/**
	 * Clean one value.
	 *
	 * @param array $field Field.
	 * @param mixed $raw   Raw value.
	 * @return string|array
	 */
	private static function clean( array $field, $raw ) {
		$options = (array) $field['options'];
		switch ( $field['type'] ) {
			case 'textarea':
				return is_scalar( $raw ) ? sanitize_textarea_field( (string) $raw ) : '';
			case 'checkbox':
			case 'consent':
				return is_scalar( $raw ) && in_array( (string) $raw, array( '1', 'on', 'true' ), true ) ? '1' : '';
			case 'radio':
			case 'select':
				$value = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
				return ! $options || in_array( $value, $options, true ) ? $value : '';
			case 'multiselect':
				$values = array_map( 'sanitize_text_field', array_map( 'strval', array_filter( (array) $raw, 'is_scalar' ) ) );
				return array_values( array_unique( array_intersect( $values, $options ) ) );
			case 'upload':
				return array_slice( array_values( array_filter( array_map( 'absint', (array) $raw ) ) ), 0, max( 1, (int) $field['max_files'] ) );
			default:
				return is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		}
	}

	/**
	 * Validate input against the fields.
	 *
	 * @param array  $fields Field config list.
	 * @param array  $input  Raw input (id => value).
	 * @param string $type   Request type.
	 * @return \WP_Error|array Sanitized values, or an error whose data maps field id => message.
	 */
	public static function validate( array $fields, array $input, string $type ) {
		$values = self::sanitize( $fields, $input );
		if ( RequestType::WITHDRAWAL === $type ) {
			return $values;
		}
		$errors = array();
		foreach ( $fields as $field ) {
			$id = $field['id'];
			if ( ! array_key_exists( $id, $values ) ) {
				continue;
			}
			$value = $values[ $id ];
			$empty = '' === $value || array() === $value;
			if ( $empty && $field['required'] ) {
				/* translators: %s: field label */
				$errors[ $id ] = sprintf( __( '%s is required.', 'zwrotka-returns-refunds-for-woocommerce' ), $field['label'] );
			} elseif ( ! $empty && is_string( $value ) && in_array( $field['type'], array( 'text', 'textarea' ), true ) ) {
				$length = mb_strlen( $value );
				if ( $field['min_length'] && $length < $field['min_length'] ) {
					/* translators: 1: field label, 2: minimum length */
					$errors[ $id ] = sprintf( __( '%1$s must have at least %2$d characters.', 'zwrotka-returns-refunds-for-woocommerce' ), $field['label'], $field['min_length'] );
				} elseif ( $field['max_length'] && $length > $field['max_length'] ) {
					/* translators: 1: field label, 2: maximum length */
					$errors[ $id ] = sprintf( __( '%1$s must have at most %2$d characters.', 'zwrotka-returns-refunds-for-woocommerce' ), $field['label'], $field['max_length'] );
				}
			}
		}//end foreach
		return $errors ? new \WP_Error( 'fields', implode( ' ', $errors ), $errors ) : $values;
	}
}
