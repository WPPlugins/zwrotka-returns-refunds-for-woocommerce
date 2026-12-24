<?php
/**
 * Store credit at checkout (classic and block): a negative, non-taxable fee and the ledger debit.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Wallet;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * The customer's choice lives in the WooCommerce session; both checkouts toggle the same flag.
 */
final class WalletCheckout {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'render_checkbox' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'on_update_order_review' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'add_fee' ) );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( __CLASS__, 'fee_without_tax' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( __CLASS__, 'tag_fee_item' ), 10, 3 );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( __CLASS__, 'untax_fee_item' ) );
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'restore_fee_item' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_checkout' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_order_processed' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_store_api_order' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_order_processed' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'give_back' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'give_back' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'give_back' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_paid_again' ), 10, 4 );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api();
		}
	}

	/**
	 * Session key of the "use store credit" choice (also the posted field name).
	 *
	 * @return string
	 */
	public static function session_key(): string {
		return Prefix::hook( 'use_wallet' );
	}

	/**
	 * Fee id (also the Store API extension namespace).
	 *
	 * @return string
	 */
	public static function fee_id(): string {
		return Prefix::css( 'wallet' );
	}

	/**
	 * Whether the customer ticked the box.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return function_exists( 'WC' ) && WC()->session && (bool) WC()->session->get( self::session_key() );
	}

	/**
	 * Whether the current visitor can use credit now.
	 *
	 * @return float Balance (0 for guests).
	 */
	private static function balance(): float {
		return is_user_logged_in() ? WalletLedger::balance( get_current_user_id() ) : 0.0;
	}

	/**
	 * Checkbox above the payment methods (the fragment is re-rendered on every checkout update).
	 */
	public static function render_checkbox(): void {
		$balance = self::balance();
		if ( $balance <= 0 ) {
			return;
		}
		printf(
			'<p class="form-row update_totals_on_change %1$s"><label><input type="checkbox" name="%2$s" value="1" %3$s> %4$s</label></p>',
			esc_attr( Prefix::css( 'wallet-use' ) ),
			esc_attr( self::session_key() ),
			checked( self::enabled(), true, false ),
			wp_kses_post(
				sprintf(
					/* translators: %s: balance with currency */
					__( 'Use store credit (balance: %s)', 'zwrotka-returns-refunds-for-woocommerce' ),
					wc_price( $balance )
				)
			)
		);
	}

	/**
	 * Remember the checkbox from the posted checkout form.
	 *
	 * @param string $post_data Serialized form.
	 */
	public static function on_update_order_review( $post_data ): void {
		parse_str( (string) $post_data, $fields );
		self::set( ! empty( $fields[ self::session_key() ] ) );
	}

	/**
	 * Store the choice.
	 *
	 * @param bool $on Use credit.
	 */
	private static function set( bool $on ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::session_key(), $on ? 1 : 0 );
		}
	}

	/**
	 * Negative fee up to the balance and the cart total (items, shipping and tax, before this fee).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function add_fee( $cart ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$balance = self::balance();
		$total   = (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax() + (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
		foreach ( $cart->fees_api()->get_fees() as $fee ) {
			$total += (float) $fee->amount;
		}
		$amount = round( min( $balance, $total ), wc_get_price_decimals() );
		if ( $amount <= 0 ) {
			return;
		}
		$cart->fees_api()->add_fee(
			array(
				'id'      => self::fee_id(),
				'name'    => __( 'Store credit', 'zwrotka-returns-refunds-for-woocommerce' ),
				'amount'  => -$amount,
				'taxable' => false,
			)
		);
	}

	/**
	 * The credit is a means of payment, not a discount: no tax correction, and not limited to the net total
	 * (the cart already limited it to the gross total, so the order never goes below zero).
	 *
	 * @param array  $taxes Fee taxes.
	 * @param object $fee   Fee props from WC_Cart_Totals.
	 * @return array
	 */
	public static function fee_without_tax( $taxes, $fee = null ) {
		if ( is_object( $fee ) && is_object( $fee->object ) && self::fee_id() === $fee->object->id ) {
			$fee->total = wc_add_number_precision( (float) $fee->object->amount );
			return array();
		}
		return $taxes;
	}

	/**
	 * Mark the order line of the credit.
	 *
	 * @param \WC_Order_Item_Fee $item    Fee item.
	 * @param string             $fee_key Cart fee id.
	 * @param object             $fee     Cart fee.
	 */
	public static function tag_fee_item( $item, $fee_key, $fee = null ): void {
		if ( self::fee_id() === $fee_key ) {
			$item->add_meta_data( Prefix::meta( 'wallet_fee' ), 1, true );
			// The intended amount: WooCommerce clips negative fee lines to the net total when it recalculates an order.
			$item->add_meta_data( Prefix::meta( 'wallet_gross' ), abs( (float) ( is_object( $fee ) ? $fee->amount : $item->get_total() ) ), true );
		}
	}

	/**
	 * WooCommerce gives a negative fee a share of VAT when an order is recalculated; the credit carries none.
	 *
	 * @param \WC_Order_Item_Fee $item Fee item.
	 */
	public static function untax_fee_item( $item ): void {
		if ( $item->get_meta( Prefix::meta( 'wallet_fee' ) ) ) {
			$item->set_taxes( false );
		}
	}

	/**
	 * After an order recalculation (Store API, admin "Recalculate"): put the credit back to its full amount,
	 * limited to the gross total of the rest of the order, and fix the order total.
	 *
	 * @param bool      $and_taxes Whether taxes were calculated.
	 * @param \WC_Order $order     Order.
	 */
	public static function restore_fee_item( $and_taxes, $order ): void {
		unset( $and_taxes );
		if ( $order instanceof \WC_Order_Refund ) {
			return;
		}
		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( ! $item->get_meta( Prefix::meta( 'wallet_fee' ) ) ) {
				continue;
			}
			$dec  = wc_get_price_decimals();
			$base = round( (float) $order->get_total() - (float) $item->get_total(), $dec );
			$fee  = -min( max( 0.0, $base ), (float) $item->get_meta( Prefix::meta( 'wallet_gross' ) ) );
			$item->set_total( $fee );
			$item->set_total_tax( 0 );
			$order->set_total( round( max( 0.0, $base + $fee ), $dec ) );
		}
	}

	/**
	 * Amount of the credit lines of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private static function order_amount( \WC_Order $order ): float {
		$amount = 0.0;
		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( $item->get_meta( Prefix::meta( 'wallet_fee' ) ) ) {
				$amount += abs( (float) $item->get_total() );
			}
		}
		return round( $amount, wc_get_price_decimals() );
	}

	/**
	 * Classic checkout: refuse to continue when the credit in the cart is more than the balance.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Validation errors.
	 */
	public static function validate_checkout( $data, $errors ): void {
		unset( $data );
		if ( ! self::enabled() || ! is_user_logged_in() ) {
			return;
		}
		$fees = WC()->cart->fees_api()->get_fees();
		if ( isset( $fees[ self::fee_id() ] ) && round( abs( (float) $fees[ self::fee_id() ]->amount ), wc_get_price_decimals() ) > self::balance() ) {
			$errors->add( 'wallet_balance', __( 'Your store credit balance is too low. Please review your order.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
	}

	/**
	 * Store API: same check on the order built from the request.
	 *
	 * @param \WC_Order $order Order.
	 * @throws RouteException When the balance does not cover the credit line.
	 */
	public static function validate_store_api_order( $order ): void {
		$amount = $order instanceof \WC_Order ? self::order_amount( $order ) : 0.0;
		if ( $amount > 0 && $amount > self::balance() ) {
			throw new RouteException( 'wallet_balance', esc_html__( 'Your store credit balance is too low. Please review your order.', 'zwrotka-returns-refunds-for-woocommerce' ), 400 );
		}
	}

	/**
	 * Classic checkout hook: a failure aborts the checkout (WooCommerce shows the message, the order stays unpaid).
	 *
	 * @param int       $order_id Order ID.
	 * @param array     $data     Posted data.
	 * @param \WC_Order $order    Order.
	 * @throws \Exception When the credit cannot be spent.
	 */
	public static function on_order_processed( $order_id, $data = array(), $order = null ): void {
		unset( $data );
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		// WooCommerce reuses a failed order for the same cart without resetting it; a second decline would then not be a status change.
		// Only orders carrying our credit line matter here; others are none of our business.
		if ( $order instanceof \WC_Order && $order->has_status( 'failed' ) && self::order_amount( $order ) > 0 ) {
			$order->update_status( 'pending' );
		}
		self::apply_to_order( $order );
	}

	/**
	 * Store API hook: a failure becomes an error response and the order is not paid.
	 *
	 * @param \WC_Order $order Order.
	 * @throws RouteException When the credit cannot be spent.
	 */
	public static function on_store_api_order_processed( $order ): void {
		try {
			self::apply_to_order( $order );
		} catch ( \Exception $e ) {
			throw new RouteException( 'wallet_debit_failed', esc_html( $e->getMessage() ), 400 );
		}
	}

	/**
	 * Turn the credit line of a new order into a ledger debit.
	 *
	 * @param \WC_Order|false $order Order.
	 * @throws \Exception When the credit cannot be spent (nothing was debited).
	 */
	public static function apply_to_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$amount = self::order_amount( $order );
		if ( $amount <= 0 ) {
			return;
		}
		$user_id = $order->get_customer_id();
		$active  = WalletLedger::active_debit( $order->get_id() );
		if ( $active && round( $active['amount'], wc_get_price_decimals() ) === $amount ) {
			return;
		}
		if ( $active ) {
			// A reused order with a different credit: give back the old debit first.
			self::return_credit( $order );
		}
		$debit = $user_id ? WalletLedger::debit( $user_id, $amount, $order->get_id() ) : new \WP_Error( 'guest_no_wallet', 'guest' );
		if ( is_wp_error( $debit ) ) {
			$order->add_order_note( __( 'Store credit could not be applied', 'zwrotka-returns-refunds-for-woocommerce' ) );
			throw new \Exception( esc_html__( 'Your store credit could not be applied. Please review your order and try again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$order->update_meta_data( Prefix::meta( 'wallet_debit_id' ), $debit );
		$order->update_meta_data( Prefix::meta( 'wallet_amount' ), wc_format_decimal( $amount ) );
		$order->save();
		/* translators: %s: amount with currency */
		$order->add_order_note( sprintf( __( 'Store credit used: %s', 'zwrotka-returns-refunds-for-woocommerce' ), wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) ) );
	}

	/**
	 * Give an order's credit back to the customer (once) and note it.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function return_credit( \WC_Order $order ): void {
		// Withdrawals may already have returned part of it.
		$amount = WalletLedger::unreturned( $order->get_id() );
		if ( ! WalletLedger::active_debit( $order->get_id() ) || ! WalletLedger::reverse_order( $order->get_id() ) ) {
			return;
		}
		$order->delete_meta_data( Prefix::meta( 'wallet_debit_id' ) );
		$order->delete_meta_data( Prefix::meta( 'wallet_amount' ) );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %s: amount with currency */
				__( 'Store credit %s returned to the customer\'s balance.', 'zwrotka-returns-refunds-for-woocommerce' ),
				wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) )
			)
		);
	}

	/**
	 * Failed, cancelled or fully refunded: the credit goes back to the customer (once per debit).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function give_back( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order ) {
			self::return_credit( $order );
		}
	}

	/**
	 * An order whose credit was returned (failed/cancelled/refunded) gets paid after all, e.g. by a late gateway notification:
	 * spend the credit again, or hold the order for the shop when that is no longer possible.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public static function on_paid_again( $order_id, $from, $to, $order = null ): void {
		static $busy = false;
		unset( $order_id );
		if ( $busy || ! $order instanceof \WC_Order || ! in_array( $to, array( 'processing', 'completed', 'on-hold' ), true ) || ! in_array( $from, array( 'failed', 'cancelled', 'pending', 'refunded' ), true ) ) {
			return;
		}
		$amount = self::order_amount( $order );
		if ( $amount <= 0 || WalletLedger::active_debit( $order->get_id() ) ) {
			return;
		}
		$user_id = $order->get_customer_id();
		$debit   = $user_id ? WalletLedger::debit( $user_id, $amount, $order->get_id() ) : new \WP_Error( 'guest_no_wallet', 'guest' );
		$price   = wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) );
		if ( ! is_wp_error( $debit ) ) {
			$order->update_meta_data( Prefix::meta( 'wallet_debit_id' ), $debit );
			$order->update_meta_data( Prefix::meta( 'wallet_amount' ), wc_format_decimal( $amount ) );
			$order->save();
			/* translators: %s: amount with currency */
			$order->add_order_note( sprintf( __( 'Store credit %s was spent again after the order was paid.', 'zwrotka-returns-refunds-for-woocommerce' ), $price ) );
			return;
		}
		$busy = true;
		try {
			$order->update_meta_data( Prefix::meta( 'wallet_needs_attention' ), 1 );
			$order->delete_meta_data( Prefix::meta( 'wallet_debit_id' ) );
			$order->delete_meta_data( Prefix::meta( 'wallet_amount' ) );
			$order->update_status(
				'on-hold',
				/* translators: %s: amount with currency */
				sprintf( __( 'Store credit %s could not be re-applied; collect the difference or cancel.', 'zwrotka-returns-refunds-for-woocommerce' ), $price )
			);
		} finally {
			$busy = false;
		}
	}

	/**
	 * Store API: data for the block and the toggle callback.
	 */
	public static function register_store_api(): void {
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
					'namespace'       => self::fee_id(),
					'data_callback'   => array( __CLASS__, 'cart_data' ),
					'schema_callback' => array( __CLASS__, 'cart_schema' ),
					'schema_type'     => ARRAY_A,
				)
			);
		}
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => self::fee_id(),
					'callback'  => array( __CLASS__, 'update_callback' ),
				)
			);
		}
	}

	/**
	 * Extension data of the cart.
	 *
	 * @return array{available:bool,applied:bool,balance:string,display:string,label:string}
	 */
	public static function cart_data(): array {
		$balance = self::balance();
		return array(
			'available' => $balance > 0,
			'applied'   => self::enabled(),
			'balance'   => wc_format_decimal( $balance, wc_get_price_decimals() ),
			'display'   => html_entity_decode( wp_strip_all_tags( wc_price( $balance ) ), ENT_QUOTES, 'UTF-8' ),
			'label'     => __( 'Use store credit', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * Schema of the extension data.
	 *
	 * @return array
	 */
	public static function cart_schema(): array {
		$field = static function ( string $type ) {
			return array(
				'type'     => $type,
				'readonly' => true,
			);
		};
		return array(
			'available' => $field( 'boolean' ),
			'applied'   => $field( 'boolean' ),
			'balance'   => $field( 'string' ),
			'display'   => $field( 'string' ),
			'label'     => $field( 'string' ),
		);
	}

	/**
	 * Handle extensionCartUpdate (the cart is recalculated afterwards).
	 *
	 * @param array $data Posted data: use (bool).
	 */
	public static function update_callback( $data ): void {
		self::set( ! empty( ( (array) $data )['use'] ) );
	}
}
