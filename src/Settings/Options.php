<?php
/**
 * Plugin settings storage.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Settings;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Single option holding all settings. New key = entry in defaults() + entry in sanitizers().
 */
final class Options {

	/**
	 * Default values; the key set defines which keys are allowed.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		$defaults = array(
			'withdrawal_days'            => 14,
			'withdrawal_start'           => 'delivered',
			'complaint_days'             => 730,
			'complaint_response_days'    => 14,
			'refund_after_receipt'       => true,
			'deadline_digest'            => false,
			'abuse_threshold'            => 30,
			'enabled_types'              => array( 'withdrawal', 'complaint', 'cancellation' ),
			'cancellation_statuses'      => array( 'pending', 'processing' ),
			'allow_item_selection'       => true,
			'reasons'                    => array(
				__( 'Changed my mind', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Item does not fit', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Item is damaged or defective', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Wrong item delivered', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Item differs from the description', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Other', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
			'uploads_enabled'            => true,
			'uploads_max_files'          => 5,
			'uploads_max_mb'             => 5,
			'uploads_types'              => array( 'jpg', 'jpeg', 'png', 'webp', 'pdf' ),
			'refund_methods'             => array( 'original', 'bank_transfer', 'coupon' ),
			'coupon_expiry_days'         => 0,
			'auto_accept_complaints'     => false,
			'single_active_request'      => false,
			'shipping_refund_mode'       => 'auto',
			'refund_fees'                => false,
			'number_format'              => 'ZW/{Y}/{n:5}',
			'restock_on_received'        => true,
			'excluded_categories'        => array(),
			'excluded_products'          => array(),
			'excluded_payment_methods'   => array(),
			'excluded_roles'             => array(),
			'multistep'                  => true,
			'step_titles'                => array( '', '', '' ),
			'load_css'                   => true,
			'style'                      => array(
				'primary' => '#1e1e1e',
				'radius'  => '4px',
			),
			'withdrawal_button_label'    => 'Withdraw from contract here',
			'inpost_api_client_id'       => '',
			'inpost_api_secret'          => '',
			'inpost_api_org'             => '',
			'inpost_api_sandbox'         => false,
			'inpost_return_format'       => 'code',
			'inpost_return_instant'      => false,
			'return_shipping_payer'      => 'shop',
			'return_shipping_cost'       => 0,
			'inpost_parcel_size'         => '',
			'inpost_return_skip_classes' => array(),
			'availability_unit'          => array(),
			'availability_value'         => array(),
			'form_page_id'               => 0,
			'status_page_id'             => 0,
			'model_form_in_order_email'  => false,
			'delete_data_on_uninstall'   => false,
		);

		/**
		 * Filters option defaults. Add the matching sanitizer via the sanitizers filter.
		 *
		 * @param array $defaults Defaults.
		 */
		return apply_filters( Prefix::hook( 'option_defaults' ), $defaults );
	}

	/**
	 * Sanitizer per key: callable( $value, $default ) returning the clean value.
	 *
	 * @return array
	 */
	private static function sanitizers(): array {
		$bool  = static function ( $v ) {
			return (bool) filter_var( $v, FILTER_VALIDATE_BOOLEAN );
		};
		$int   = static function ( $min ) {
			return static function ( $v, $d ) use ( $min ) {
				return is_numeric( $v ) ? max( $min, (int) $v ) : $d;
			};
		};
		$enum  = static function ( array $allowed ) {
			return static function ( $v, $d ) use ( $allowed ) {
				return in_array( $v, $allowed, true ) ? $v : $d;
			};
		};
		$slugs = static function ( array $allowed = null ) {
			return static function ( $v ) use ( $allowed ) {
				$v = is_array( $v ) ? $v : explode( ',', (string) $v );
				$v = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $v ) ) ) ) );
				return null === $allowed ? $v : array_values( array_intersect( $v, $allowed ) );
			};
		};
		$ids   = static function ( $v ) {
			return array_values( array_unique( array_filter( array_map( 'absint', (array) $v ) ) ) );
		};
		$types = $slugs( array( 'withdrawal', 'complaint', 'cancellation', 'repair', 'exchange' ) );

		$sanitizers = array(
			'withdrawal_days'            => static function ( $v, $d ) {
				return is_numeric( $v ) ? max( 1, (int) $v ) : $d;
			},
			'withdrawal_start'           => $enum( array( 'order_date', 'completed', 'delivered' ) ),
			'complaint_days'             => $int( 1 ),
			'complaint_response_days'    => $int( 1 ),
			'refund_after_receipt'       => $bool,
			'deadline_digest'            => $bool,
			'abuse_threshold'            => static function ( $v, $d ) {
				return is_numeric( $v ) ? min( 100, max( 0, (int) $v ) ) : $d;
			},
			'enabled_types'              => static function ( $v ) use ( $types ) {
				return array_values( array_unique( array_merge( array( 'withdrawal' ), $types( $v ) ) ) );
			},
			'cancellation_statuses'      => $slugs(),
			'allow_item_selection'       => $bool,
			'reasons'                    => static function ( $v ) {
				$v = is_array( $v ) ? $v : explode( "\n", (string) $v );
				return array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $v ) ) ) );
			},
			'uploads_enabled'            => $bool,
			'uploads_max_files'          => $int( 1 ),
			'uploads_max_mb'             => $int( 1 ),
			'uploads_types'              => $slugs(),
			'refund_methods'             => $slugs( array( 'original', 'bank_transfer', 'coupon', 'wallet' ) ),
			'coupon_expiry_days'         => $int( 0 ),
			'auto_accept_complaints'     => $bool,
			'single_active_request'      => $bool,
			'shipping_refund_mode'       => $enum( array( 'off', 'customer', 'auto' ) ),
			'refund_fees'                => $bool,
			'number_format'              => static function ( $v, $d ) {
				$v = sanitize_text_field( (string) $v );
				// A counter alone repeats every year, so it needs a year or ID token as well.
				if ( preg_match( '/\{(id|n(:\d{1,2})?)\}/', $v ) && ( false !== strpos( $v, '{id}' ) || preg_match( '/\{[Yy]\}/', $v ) ) ) {
					return $v;
				}
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error( Prefix::option( 'settings' ), 'number_format', __( 'The request number format needs {id}, or {n} together with {Y} or {y}. The previous format was kept.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				$old = get_option( Prefix::option( 'settings' ), array() );
				return is_array( $old ) && ! empty( $old['number_format'] ) ? (string) $old['number_format'] : $d;
			},
			'restock_on_received'        => $bool,
			'excluded_categories'        => $ids,
			'excluded_products'          => $ids,
			'excluded_payment_methods'   => $slugs(),
			'excluded_roles'             => $slugs(),
			'multistep'                  => $bool,
			'step_titles'                => static function ( $v ) {
				$v = array_values( (array) $v );
				return array_map(
					static function ( $i ) use ( $v ) {
						return sanitize_text_field( (string) ( $v[ $i ] ?? '' ) );
					},
					array( 0, 1, 2 )
				);
			},
			'load_css'                   => $bool,
			'inpost_api_client_id'       => static function ( $v ) {
				return sanitize_text_field( (string) $v );
			},
			// Not sanitize_text_field: it would silently drop characters a secret may hold.
			'inpost_api_secret'          => static function ( $v ) {
				return trim( preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $v ) );
			},
			'inpost_api_org'             => static function ( $v ) {
				$v = strtolower( trim( sanitize_text_field( (string) $v ) ) );
				if ( '' === $v || wp_is_uuid( $v ) ) {
					return $v;
				}
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error( Prefix::option( 'settings' ), 'inpost_api_org', __( 'The InPost organization ID must have the form xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx. It was not saved.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				return '';
			},
			'inpost_api_sandbox'         => $bool,
			'inpost_return_format'       => $enum( array( 'code', 'label' ) ),
			'inpost_return_instant'      => $bool,
			'return_shipping_payer'      => $enum( array( 'shop', 'customer' ) ),
			'return_shipping_cost'       => static function ( $v, $d ) {
				$v = str_replace( ',', '.', trim( (string) $v ) );
				return is_numeric( $v ) ? max( 0.0, round( (float) $v, 2 ) ) : $d;
			},
			'inpost_parcel_size'         => $enum( array( '', 'a', 'b', 'c' ) ),
			'inpost_return_skip_classes' => $ids,
			'style'                      => static function ( $v, $d ) {
				$v     = is_array( $v ) ? $v : array();
				$color = sanitize_hex_color( $v['primary'] ?? '' );
				return array(
					'primary' => $color ? $color : $d['primary'],
					'radius'  => preg_match( '/^\d{1,2}(px|rem)$/', $v['radius'] ?? '' ) ? $v['radius'] : $d['radius'],
				);
			},
			'withdrawal_button_label'    => static function ( $v, $d ) {
				$v = sanitize_text_field( (string) $v );
				return '' === $v ? $d : $v;
			},
			'availability_unit'          => static function ( $v ) {
				$units = array( 'hours', 'days', 'weeks', 'months', 'years' );
				$out   = array();
				foreach ( is_array( $v ) ? $v : array() as $type => $unit ) {
					if ( in_array( $unit, $units, true ) && sanitize_key( (string) $type ) ) {
						$out[ sanitize_key( (string) $type ) ] = $unit;
					}
				}
				return $out;
			},
			'availability_value'         => static function ( $v ) {
				$out = array();
				foreach ( is_array( $v ) ? $v : array() as $type => $value ) {
					if ( is_numeric( $value ) && sanitize_key( (string) $type ) ) {
						$out[ sanitize_key( (string) $type ) ] = max( 0, (int) $value );
					}
				}
				return $out;
			},
			'form_page_id'               => $int( 0 ),
			'status_page_id'             => $int( 0 ),
			'model_form_in_order_email'  => $bool,
			'delete_data_on_uninstall'   => $bool,
		);

		/**
		 * Filters sanitizers (key => callable( $value, $default )).
		 *
		 * @param array $sanitizers Sanitizers.
		 */
		return apply_filters( Prefix::hook( 'option_sanitizers' ), $sanitizers );
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array
	 */
	public static function all(): array {
		$stored = get_option( Prefix::option( 'settings' ), array() );
		return array_merge( self::defaults(), array_intersect_key( is_array( $stored ) ? $stored : array(), self::defaults() ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed Null for unknown keys.
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Sanitize raw input. Unknown keys are dropped; keys missing from input keep defaults
	 * (checkbox semantics are handled by the settings page, which posts every field).
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( array $input ): array {
		$defaults   = self::defaults();
		$sanitizers = self::sanitizers();
		$out        = array();
		foreach ( $defaults as $key => $default ) {
			$value       = array_key_exists( $key, $input ) ? $input[ $key ] : $default;
			$out[ $key ] = isset( $sanitizers[ $key ] ) ? $sanitizers[ $key ]( $value, $default ) : $default;
		}
		return $out;
	}
}
