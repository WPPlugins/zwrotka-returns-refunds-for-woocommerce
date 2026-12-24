<?php
/**
 * Per-type form configuration.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Forms;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in one non-autoloaded option (type => config), merged over built-in defaults when read.
 *
 * Field ids "reason", "comment" and "attachments" are core: their values go to the request's own columns.
 */
final class FormConfig {

	/**
	 * Core field ids and the types they accept.
	 */
	const RESERVED = array(
		'reason'      => array( 'text', 'select', 'radio' ),
		'comment'     => array( 'text', 'textarea' ),
		'attachments' => array( 'upload' ),
	);

	/**
	 * Built-in config of a type.
	 *
	 * @param string $type Request type.
	 * @return array
	 */
	public static function defaults( string $type ): array {
		$complaint = RequestType::COMPLAINT === $type;
		$reason    = self::field(
			array(
				'id'       => 'reason',
				'type'     => 'select',
				'label'    => $complaint ? __( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Reason (optional)', 'zwrotka-returns-refunds-for-woocommerce' ),
				'required' => $complaint,
			)
		);
		$comment   = self::field(
			array(
				'id'       => 'comment',
				'type'     => 'textarea',
				'label'    => $complaint ? __( 'Description', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Comment (optional)', 'zwrotka-returns-refunds-for-woocommerce' ),
				'required' => $complaint,
			)
		);
		$files     = self::upload_field();
		$fields    = array(
			RequestType::WITHDRAWAL   => array(),
			RequestType::CANCELLATION => array( $reason, $comment ),
		);
		return array(
			'title'          => '',
			'button_label'   => '',
			'page_id'        => 0,
			'policy_page_id' => 0,
			'reasons'        => array(),
			'fields'         => $fields[ $type ] ?? array( $reason, $comment, $files ),
			'visibility'     => self::visibility_defaults(),
		);
	}

	/**
	 * The core optional file upload.
	 *
	 * @return array
	 */
	private static function upload_field(): array {
		return self::field(
			array(
				'id'        => 'attachments',
				'type'      => 'upload',
				'label'     => __( 'Photos or documents (optional)', 'zwrotka-returns-refunds-for-woocommerce' ),
				'max_files' => (int) Options::get( 'uploads_max_files' ),
			)
		);
	}

	/**
	 * Empty visibility rules.
	 *
	 * @return array
	 */
	private static function visibility_defaults(): array {
		return array(
			'roles'           => array(),
			'statuses'        => array(),
			'products'        => array(),
			'categories'      => array(),
			'payment_methods' => array(),
			'mode'            => 'any',
		);
	}

	/**
	 * A field with every key present.
	 *
	 * @param array $field Partial field.
	 * @return array
	 */
	private static function field( array $field ): array {
		return array_merge(
			array(
				'id'          => '',
				'type'        => 'text',
				'label'       => '',
				'description' => '',
				'help'        => '',
				'required'    => false,
				'options'     => array(),
				'css_class'   => '',
				'min_length'  => 0,
				'max_length'  => 0,
				'max_files'   => 5,
			),
			$field
		);
	}

	/**
	 * Stored config of all types.
	 *
	 * @return array
	 */
	private static function stored(): array {
		$stored = get_option( Prefix::option( 'forms' ), array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Configuration of one request type: stored values over defaults.
	 *
	 * @param string $type Request type.
	 * @return array title, button_label, page_id, policy_page_id, reasons, fields, visibility.
	 */
	public static function for_type( string $type ): array {
		$config               = array_merge( self::defaults( $type ), array_intersect_key( (array) ( self::stored()[ $type ] ?? array() ), self::defaults( $type ) ) );
		$config['visibility'] = array_merge( self::visibility_defaults(), (array) $config['visibility'] );
		$config['fields']     = array_map( array( __CLASS__, 'field' ), array_values( (array) $config['fields'] ) );
		/**
		 * Filters the form configuration of a request type.
		 *
		 * @param array  $config Config.
		 * @param string $type   Request type.
		 */
		$filtered = apply_filters( Prefix::hook( 'form_config' ), $config, $type );
		return is_array( $filtered ) ? $filtered : $config;
	}

	/**
	 * Selectable reasons: the type's own list, else the global one (filtered).
	 *
	 * @param string $type Request type.
	 * @return string[]
	 */
	public static function reasons( string $type ): array {
		$own = (array) self::for_type( $type )['reasons'];
		/**
		 * Filters the selectable reasons.
		 *
		 * @param string[] $reasons Reasons.
		 */
		return array_values( (array) apply_filters( Prefix::hook( 'return_reasons' ), $own ? $own : (array) Options::get( 'reasons' ) ) );
	}

	/**
	 * Fields that are actually offered: uploads off in settings or switched off by the form_fields filter drop out.
	 * The reason field gets its options from reasons().
	 *
	 * @param string $type   Request type.
	 * @param bool   $legacy Also accept the core file upload when the form does not show it (API callers).
	 * @return array
	 */
	public static function active_fields( string $type, bool $legacy = false ): array {
		/** This filter is documented in src/Frontend/FormRenderer.php */
		$flags = (array) apply_filters(
			Prefix::hook( 'form_fields' ),
			array(
				'items'   => true,
				'reason'  => true,
				'comment' => true,
				'refund'  => true,
				'bank'    => true,
				'uploads' => (bool) Options::get( 'uploads_enabled' ),
			)
		);
		$out   = array();
		foreach ( self::for_type( $type )['fields'] as $field ) {
			$off = ( 'upload' === $field['type'] && empty( $flags['uploads'] ) )
				|| ( 'reason' === $field['id'] && empty( $flags['reason'] ) )
				|| ( 'comment' === $field['id'] && empty( $flags['comment'] ) );
			if ( $off ) {
				continue;
			}
			if ( 'reason' === $field['id'] && ! $field['options'] ) {
				$field['options'] = self::reasons( $type );
			}
			$out[] = $field;
		}
		if ( $legacy && Options::get( 'uploads_enabled' ) && ! in_array( 'attachments', wp_list_pluck( $out, 'id' ), true ) ) {
			$out[] = self::upload_field();
		}
		return $out;
	}

	/**
	 * Sanitize and store the keys given for one type; keys not given keep their stored value.
	 *
	 * @param string $type Request type.
	 * @param array  $raw  Raw input (title, button_label, page_id, policy_page_id, reasons, fields, visibility).
	 */
	public static function save_type( string $type, array $raw ): void {
		if ( ! in_array( $type, RequestType::all(), true ) ) {
			return;
		}
		$all     = self::stored();
		$current = (array) ( $all[ $type ] ?? array() );
		foreach ( array( 'title', 'button_label' ) as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$current[ $key ] = sanitize_text_field( self::str( $raw[ $key ] ) );
			}
		}
		foreach ( array( 'page_id', 'policy_page_id' ) as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$current[ $key ] = absint( is_scalar( $raw[ $key ] ) ? $raw[ $key ] : 0 );
			}
		}
		if ( isset( $raw['reasons'] ) ) {
			$lines              = is_array( $raw['reasons'] ) ? $raw['reasons'] : explode( "\n", self::str( $raw['reasons'] ) );
			$current['reasons'] = self::lines( $lines );
		}
		if ( isset( $raw['fields'] ) ) {
			$current['fields'] = self::sanitize_fields( (array) $raw['fields'] );
		}
		if ( isset( $raw['visibility'] ) ) {
			$current['visibility'] = self::sanitize_visibility( (array) $raw['visibility'] );
		}
		$all[ $type ] = $current;
		// No autoload: only the form and settings screens read it.
		if ( false === get_option( Prefix::option( 'forms' ), false ) ) {
			add_option( Prefix::option( 'forms' ), $all, '', false );
		} else {
			update_option( Prefix::option( 'forms' ), $all, false );
		}
	}

	/**
	 * Scalar to string, anything else to ''.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function str( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Non-empty unique text lines.
	 *
	 * @param array $lines Lines.
	 * @return string[]
	 */
	private static function lines( array $lines ): array {
		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_map( array( __CLASS__, 'str' ), array_filter( $lines, 'is_scalar' ) ) ) ) ) );
	}

	/**
	 * Sanitize raw fields: ordered by "position" (when given), unique ids, whitelisted types.
	 *
	 * @param array $raw Raw field list.
	 * @return array
	 */
	public static function sanitize_fields( array $raw ): array {
		$raw = array_values( array_filter( $raw, 'is_array' ) );
		// Stable sort: equal or missing positions keep the posted order.
		$indexed = array();
		foreach ( $raw as $i => $row ) {
			$indexed[] = array( isset( $row['position'] ) && is_scalar( $row['position'] ) ? (int) $row['position'] : $i, $i, $row );
		}
		usort(
			$indexed,
			static function ( $a, $b ) {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);
		$fields = array();
		$seen   = array();
		foreach ( $indexed as $entry ) {
			$row   = $entry[2];
			$label = sanitize_text_field( self::str( $row['label'] ?? '' ) );
			$id    = sanitize_key( self::str( $row['id'] ?? '' ) );
			$id    = '' !== $id ? $id : sanitize_key( $label );
			$type  = in_array( $row['type'] ?? '', FieldTypes::all(), true ) ? self::str( $row['type'] ) : 'text';
			if ( '' === $id ) {
				continue;
			}
			// Core ids keep their meaning only with a matching type.
			if ( isset( self::RESERVED[ $id ] ) && ! in_array( $type, self::RESERVED[ $id ], true ) ) {
				$id .= '_x';
			}
			$base = $id;
			for ( $n = 2; isset( $seen[ $id ] ); $n++ ) {
				$id = $base . '_' . $n;
			}
			$seen[ $id ] = true;
			$options     = $row['options'] ?? array();
			$options     = self::lines( is_array( $options ) ? $options : explode( "\n", self::str( $options ) ) );
			$min         = max( 0, (int) self::str( $row['min_length'] ?? 0 ) );
			$max         = max( 0, (int) self::str( $row['max_length'] ?? 0 ) );
			$classes     = array_filter( array_map( 'sanitize_html_class', explode( ' ', (string) preg_replace( '/\s+/', ' ', trim( self::str( $row['css_class'] ?? '' ) ) ) ) ) );
			$fields[]    = self::field(
				array(
					'id'          => $id,
					'type'        => $type,
					'label'       => $label,
					'description' => 'html' === $type ? wp_kses_post( self::str( $row['description'] ?? '' ) ) : sanitize_text_field( self::str( $row['description'] ?? '' ) ),
					'help'        => sanitize_text_field( self::str( $row['help'] ?? '' ) ),
					'required'    => 'html' !== $type && (bool) filter_var( $row['required'] ?? false, FILTER_VALIDATE_BOOLEAN ),
					'options'     => FieldTypes::has_options( $type ) ? $options : array(),
					'css_class'   => implode( ' ', $classes ),
					'min_length'  => $min,
					'max_length'  => $max > 0 ? max( $min, $max ) : 0,
					'max_files'   => min( 10, max( 1, (int) self::str( $row['max_files'] ?? 5 ) ) ),
				)
			);
		}//end foreach
		return $fields;
	}

	/**
	 * Sanitize visibility rules.
	 *
	 * @param array $raw Raw rules.
	 * @return array
	 */
	public static function sanitize_visibility( array $raw ): array {
		$slugs = static function ( $v ) {
			$v = is_array( $v ) ? $v : explode( ',', self::str( $v ) );
			return array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( array( __CLASS__, 'str' ), $v ) ) ) ) );
		};
		$ids   = static function ( $v ) {
			$v = is_array( $v ) ? $v : explode( ',', self::str( $v ) );
			return array_values( array_unique( array_filter( array_map( 'absint', array_filter( $v, 'is_scalar' ) ) ) ) );
		};
		return array(
			'roles'           => $slugs( $raw['roles'] ?? array() ),
			'statuses'        => array_map(
				static function ( $s ) {
					return preg_replace( '/^wc-/', '', $s );
				},
				$slugs( $raw['statuses'] ?? array() )
			),
			'products'        => $ids( $raw['products'] ?? array() ),
			'categories'      => $ids( $raw['categories'] ?? array() ),
			'payment_methods' => $slugs( $raw['payment_methods'] ?? array() ),
			'mode'            => 'all' === ( $raw['mode'] ?? '' ) ? 'all' : 'any',
		);
	}
}
