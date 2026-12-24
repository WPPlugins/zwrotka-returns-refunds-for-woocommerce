<?php
/**
 * Printable return slip and model withdrawal form.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Requests\StatusMachine;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Standalone print pages served through admin-post.php (no theme chrome).
 */
final class ReturnSlip {

	const SLIP_ACTION  = 'return_slip';
	const MODEL_ACTION = 'withdrawal_model';

	/**
	 * WooCommerce e-mails that may carry the model form link.
	 */
	const ORDER_EMAILS = array( 'customer_processing_order', 'customer_completed_order' );

	/**
	 * Hooks.
	 */
	public static function register(): void {
		foreach ( array( 'admin_post_', 'admin_post_nopriv_' ) as $prefix ) {
			add_action( $prefix . Prefix::hook( self::SLIP_ACTION ), array( __CLASS__, 'handle' ) );
			add_action( $prefix . Prefix::hook( self::MODEL_ACTION ), array( __CLASS__, 'handle_model_form' ) );
		}
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email_model_link' ), 30, 4 );
	}

	/**
	 * Slip URL: the signed status-link signature is its credential for guests.
	 *
	 * @param Request $request Request.
	 * @param bool    $signed  Add the guest signature (leave it out for admin links).
	 * @return string
	 */
	public static function url( Request $request, bool $signed = true ): string {
		return add_query_arg(
			array_filter(
				array(
					'action'     => Prefix::hook( self::SLIP_ACTION ),
					'request_id' => $request->id(),
					'sig'        => $signed ? GuestAccess::status_signature( $request ) : '',
				)
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * URL of the model withdrawal form (public, no personal data).
	 *
	 * @return string
	 */
	public static function model_form_url(): string {
		return add_query_arg( 'action', Prefix::hook( self::MODEL_ACTION ), admin_url( 'admin-post.php' ) );
	}

	/**
	 * Whether a slip makes sense for the request: not for cancellations and not once the request is closed.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function available( Request $request ): bool {
		return ! in_array( $request->status(), StatusMachine::CLOSING, true ) && RequestType::CANCELLATION !== $request->type();
	}

	/**
	 * Whether the visitor may see the slip: a manager, the order's owner or the holder of a valid signature.
	 *
	 * @param Request $request   Request.
	 * @param string  $signature Signature from the URL.
	 * @return bool
	 */
	public static function can_view( Request $request, string $signature ): bool {
		if ( current_user_can( Prefix::capability() ) ) {
			return true;
		}
		$order = wc_get_order( $request->order_id() );
		if ( $order && is_user_logged_in() && ( new GuestAccess() )->can_access( $order ) ) {
			return true;
		}
		return null !== ( new GuestAccess() )->verify_status( $request->id(), $signature );
	}

	/**
	 * Admin-post handler of the slip.
	 */
	public static function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signature or the session is the credential of a read-only view.
		$id        = isset( $_GET['request_id'] ) ? absint( $_GET['request_id'] ) : 0;
		$signature = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		// phpcs:enable
		$request = $id ? ( new RequestRepository() )->find( $id ) : null;
		if ( ! $request || ! self::can_view( $request, $signature ) ) {
			wp_die( esc_html__( 'This link is not valid or has expired.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::render( $request ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
		exit;
	}

	/**
	 * Admin-post handler of the model form.
	 */
	public static function handle_model_form(): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::render_model_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
		exit;
	}

	/**
	 * Slip page.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function render( Request $request ): string {
		$order = wc_get_order( $request->order_id() );
		$items = array();
		foreach ( $request->items() as $item_id => $qty ) {
			$item    = $order ? $order->get_item( (int) $item_id ) : null;
			$items[] = ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . (int) $qty;
		}
		return self::page(
			'print/return-slip.php',
			array(
				'number'       => $request->number(),
				'order_number' => $order ? $order->get_order_number() : (string) $request->order_id(),
				'items'        => $items,
				'scripts'      => Prefix::css( 'return-slip' ),
			)
		);
	}

	/**
	 * Model withdrawal form page (Directive 2011/83/EU, Annex I(B)).
	 *
	 * @return string
	 */
	public static function render_model_form(): string {
		$email = (string) get_option( 'woocommerce_email_from_address' );
		/**
		 * Filters the trader e-mail printed on the model form.
		 *
		 * @param string $email E-mail (the WooCommerce sender address, else the admin e-mail).
		 */
		$email = (string) apply_filters( Prefix::hook( 'trader_email' ), is_email( $email ) ? $email : (string) get_option( 'admin_email' ) );
		return self::page( 'print/withdrawal-model-form.php', array( 'email' => $email ) );
	}

	/**
	 * Render a print template with the shop data every page needs.
	 *
	 * @param string $template Template.
	 * @param array  $args     Template variables.
	 * @return string
	 */
	private static function page( string $template, array $args ): string {
		self::register_assets();
		ob_start();
		Template::get(
			$template,
			array_merge(
				array(
					'shop'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
					'address' => self::address(),
					'styles'  => Prefix::css( 'print' ),
				),
				$args
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Register the print stylesheet and the QR scripts (printed by the templates, the pages have no wp_head).
	 */
	private static function register_assets(): void {
		wp_register_style( Prefix::css( 'print' ), WA_ZWROTKA_URL . 'assets/css/print.css', array(), WA_ZWROTKA_VERSION );
		wp_register_script( Prefix::css( 'qrcode' ), WA_ZWROTKA_URL . 'assets/js/qrcode.js', array(), WA_ZWROTKA_VERSION, true );
		wp_register_script( Prefix::css( 'return-slip' ), WA_ZWROTKA_URL . 'assets/js/return-slip.js', array( Prefix::css( 'qrcode' ) ), WA_ZWROTKA_VERSION, true );
	}

	/**
	 * Return address lines: the WooCommerce store address, filterable (a warehouse, say).
	 *
	 * @return string[]
	 */
	private static function address(): array {
		$countries = WC()->countries;
		$country   = $countries->get_base_country();
		$lines     = array_filter(
			array(
				$countries->get_base_address(),
				$countries->get_base_address_2(),
				trim( $countries->get_base_postcode() . ' ' . $countries->get_base_city() ),
				$countries->countries[ $country ] ?? $country,
			)
		);
		/**
		 * Filters the return address lines printed on the slip and the model form.
		 *
		 * @param string[] $lines Lines.
		 */
		return array_values( (array) apply_filters( Prefix::hook( 'return_address' ), $lines ) );
	}

	/**
	 * Link to the model form in the customer processing/completed order e-mails (setting, off by default).
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the mail goes to the shop.
	 * @param bool      $plain_text    Plain-text mail.
	 * @param mixed     $email         E-mail.
	 */
	public static function email_model_link( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- hook signature.
		if ( $sent_to_admin || ! Options::get( 'model_form_in_order_email' ) || ! is_object( $email ) || ! in_array( $email->id ?? '', self::ORDER_EMAILS, true ) ) {
			return;
		}
		$label = __( 'Model withdrawal form', 'zwrotka-returns-refunds-for-woocommerce' );
		if ( $plain_text ) {
			echo "\n" . esc_html( wp_strip_all_tags( $label ) ) . ': ' . esc_url( self::model_form_url() ) . "\n";
			return;
		}
		echo '<p><a href="' . esc_url( self::model_form_url() ) . '">' . esc_html( $label ) . '</a></p>';
	}
}
