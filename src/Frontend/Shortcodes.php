<?php
/**
 * Shortcodes (also used by the blocks' server render).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Blocks\Blocks;
use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * [form], [button] and [requests] shortcodes, named through Prefix::hook().
 */
final class Shortcodes {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_shortcode( Prefix::hook( 'form' ), array( __CLASS__, 'form' ) );
		add_shortcode( Prefix::hook( 'button' ), array( __CLASS__, 'button' ) );
		add_shortcode( Prefix::hook( 'requests' ), array( __CLASS__, 'requests' ) );
	}

	/**
	 * The request form.
	 *
	 * @param array|string $atts types, show_items, title, intro, button_label, confirm_label.
	 * @return string
	 */
	public static function form( $atts = array() ): string {
		return ( new FormRenderer() )->render( array_filter( (array) $atts, 'is_scalar' ) );
	}

	/**
	 * Withdrawal button: a link to the form page. Empty when no URL can be resolved.
	 *
	 * @param array|string $atts label, url, model_link (false hides the model form link).
	 * @return string
	 */
	public static function button( $atts = array() ): string {
		$atts = (array) $atts;
		$url  = ! empty( $atts['url'] ) ? (string) $atts['url'] : Blocks::form_page_url();
		if ( '' === $url ) {
			return '';
		}
		$model = ! isset( $atts['model_link'] ) || filter_var( $atts['model_link'], FILTER_VALIDATE_BOOLEAN );
		$label = ! empty( $atts['label'] ) ? (string) $atts['label'] : MyAccount::label();
		return sprintf(
			'<a class="%s wp-element-button" href="%s">%s</a>%s',
			esc_attr( Prefix::css( 'button' ) ),
			esc_url( $url ),
			esc_html( $label ),
			$model ? sprintf( '<p class="%s"><a href="%s" target="_blank" rel="noopener">%s</a></p>', esc_attr( Prefix::css( 'model-form' ) ), esc_url( ReturnSlip::model_form_url() ), esc_html__( 'Model withdrawal form', 'zwrotka-returns-refunds-for-woocommerce' ) ) : ''
		);
	}

	/**
	 * The logged-in customer's requests.
	 *
	 * @param array|string $atts Unused.
	 * @return string
	 */
	public static function requests( $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- shortcode/block signature.
		ob_start();
		MyAccount::render_endpoint();
		return (string) ob_get_clean();
	}
}
