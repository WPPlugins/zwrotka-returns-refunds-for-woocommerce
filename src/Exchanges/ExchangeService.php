<?php
/**
 * Replacement orders for exchange requests.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Exchanges;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\MessageRepository;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the replacement order: free up to the value of the returned goods, the customer pays any surplus,
 * and a shortfall is refunded on the original order. The value given free (exchange_value) counts as paid out.
 */
final class ExchangeService {

	/**
	 * Create the replacement order (once per request).
	 *
	 * @param Request $request     Exchange request.
	 * @param array   $replacement Item ID => array( product ID, variation ID, quantity ).
	 * @param bool    $via_gateway Refund a shortfall through the payment gateway (default: manual).
	 * @return \WC_Order|\WP_Error
	 * @throws \Throwable Whatever order creation throws (the claim and the lock are released first).
	 */
	public function create_replacement_order( Request $request, array $replacement, bool $via_gateway = false ) {
		$original = wc_get_order( $request->order_id() );
		if ( RequestType::EXCHANGE !== $request->type() || ! $original ) {
			return new \WP_Error( 'invalid_request', __( 'This request is not an exchange.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( ! in_array( $request->status(), array( RequestStatus::ACCEPTED, RequestStatus::RECEIVED ), true ) ) {
			return new \WP_Error( 'invalid_status', __( 'A replacement order can only be created for an accepted or received request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$lines = $this->lines( $original, $request, $replacement );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}
		if ( '' !== get_post_meta( $request->id(), Prefix::meta( 'replacement_order' ), true ) ) {
			return new \WP_Error( 'already_exchanged', __( 'A replacement order was already created for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$refunds = new RefundService();
		$value   = min( $lines['returned'], $lines['replacement'] );
		// Same lock and cap as every other payout: the goods given free count as paid out.
		$order = $refunds->guarded(
			$request,
			$value,
			function () use ( $original, $request, $lines, $value ) {
				$key = Prefix::meta( 'replacement_order' );
				if ( ! add_post_meta( $request->id(), $key, 'pending', true ) ) {
					return new \WP_Error( 'already_exchanged', __( 'A replacement order was already created for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				try {
					$order = $this->build( $original, $request, $lines );
				} catch ( \Throwable $e ) {
					delete_post_meta( $request->id(), $key );
					throw $e;
				}
				update_post_meta( $request->id(), $key, $order->get_id() );
				update_post_meta( $request->id(), Prefix::meta( 'exchange_value' ), wc_format_decimal( $value, wc_get_price_decimals() ) );
				return $order;
			},
			'goods'
		);
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$diff = $lines['replacement'] - $lines['returned'];
		if ( $diff > 0 ) {
			$text = sprintf(
				/* translators: %s: payment URL */
				__( 'Your replacement order is ready. Please pay the difference here: %s', 'zwrotka-returns-refunds-for-woocommerce' ),
				$order->get_checkout_payment_url()
			);
			( new MessageRepository() )->add( $request->id(), 'shop', $text );
		} elseif ( $diff < 0 ) {
			// On a wallet-paid order part of the shortfall goes back as store credit (with the refund, or alone).
			$cash   = $refunds->cash_part( $request, abs( $diff ) );
			$refund = $cash > 0 ? $refunds->refund( $request, $cash, $via_gateway ) : $refunds->return_share( $request );
			if ( is_wp_error( $refund ) ) {
				$this->refund_failed( $request, $original, $order, abs( $diff ), $refund->get_error_message() );
			}
		}
		/**
		 * Fires after a replacement order is created.
		 *
		 * @param \WC_Order $order   Replacement order.
		 * @param Request   $request Exchange request.
		 */
		do_action( Prefix::hook( 'exchange_created' ), $order, $request );
		return $order;
	}

	/**
	 * Record a failed shortfall refund where the admin will see it; the Refund box is the retry path.
	 *
	 * @param Request   $request  Request.
	 * @param \WC_Order $original Original order.
	 * @param \WC_Order $order    Replacement order.
	 * @param float     $amount   Difference.
	 * @param string    $message  Error.
	 */
	private function refund_failed( Request $request, \WC_Order $original, \WC_Order $order, float $amount, string $message ): void {
		update_post_meta( $request->id(), Prefix::meta( 'exchange_refund_failed' ), wp_slash( $message ) );
		$price = wp_strip_all_tags( wc_price( $amount, array( 'currency' => $original->get_currency() ) ) );
		( new MessageRepository() )->add(
			$request->id(),
			'internal',
			sprintf(
				/* translators: 1: order number, 2: amount, 3: error */
				__( 'Replacement order #%1$s created, but refunding the difference of %2$s failed: %3$s. Use the Refund box to retry.', 'zwrotka-returns-refunds-for-woocommerce' ),
				$order->get_order_number(),
				html_entity_decode( $price, ENT_QUOTES, 'UTF-8' ),
				$message
			)
		);
		$original->add_order_note( sprintf( /* translators: %s: error */ __( 'The difference of the exchange could not be refunded automatically: %s', 'zwrotka-returns-refunds-for-woocommerce' ), $message ) );
	}

	/**
	 * Validate the replacements and compute the gross values.
	 *
	 * @param \WC_Order $original    Original order.
	 * @param Request   $request     Request.
	 * @param array     $replacement Item ID => array( product, variation, qty ).
	 * @return array|\WP_Error products (list of array( product, qty )), returned and replacement gross values.
	 */
	private function lines( \WC_Order $original, Request $request, array $replacement ) {
		$products = array();
		$returned = 0.0;
		$wanted   = 0.0;
		foreach ( $replacement as $item_id => $row ) {
			$row  = array_values( (array) $row );
			$qty  = (int) ( $row[2] ?? 0 );
			$item = $original->get_item( (int) $item_id );
			$back = (int) ( $request->items()[ (int) $item_id ] ?? 0 );
			$prod = wc_get_product( (int) ( $row[1] ?? 0 ) ? (int) $row[1] : (int) ( $row[0] ?? 0 ) );
			if ( ! $item instanceof \WC_Order_Item_Product || $back < 1 || $qty < 1 || ! $prod || ! $prod->is_purchasable() || 'trash' === get_post_status( $prod->get_id() ) ) {
				return new \WP_Error( 'invalid_replacement', __( 'Choose a valid product and quantity for every returned item.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
			$products[] = array( $prod, $qty );
			$returned  += ( (float) $item->get_total() + (float) $item->get_total_tax() ) / max( 1, (int) $item->get_quantity() ) * $back;
			$wanted    += (float) wc_get_price_including_tax( $prod, array( 'qty' => $qty ) );
		}
		if ( ! $products ) {
			return new \WP_Error( 'invalid_replacement', __( 'Choose a valid product and quantity for every returned item.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$dec = wc_get_price_decimals();
		return array(
			'products'    => $products,
			'returned'    => round( $returned, $dec ),
			'replacement' => round( $wanted, $dec ),
		);
	}

	/**
	 * Create and save the order.
	 *
	 * @param \WC_Order $original Original order.
	 * @param Request   $request  Request.
	 * @param array     $lines    Result of lines().
	 * @return \WC_Order
	 */
	private function build( \WC_Order $original, Request $request, array $lines ): \WC_Order {
		$order = new \WC_Order();
		$order->set_customer_id( $original->get_customer_id() );
		$order->set_currency( $original->get_currency() );
		$order->set_created_via( 'zwrotka' );
		$order->set_prices_include_tax( wc_prices_include_tax() );
		$order->set_address( $original->get_address( 'billing' ), 'billing' );
		$order->set_address( $original->get_address( 'shipping' ), 'shipping' );
		// Charge only the surplus: scale every line down by the covered share of the replacement value.
		$ratio = $lines['replacement'] > 0 ? max( 0.0, ( $lines['replacement'] - $lines['returned'] ) / $lines['replacement'] ) : 0.0;
		foreach ( $lines['products'] as $pair ) {
			$order->add_product( $pair[0], $pair[1] );
		}
		foreach ( $order->get_items() as $item ) {
			$item->set_total( (string) ( (float) $item->get_subtotal() * $ratio ) );
		}
		$order->calculate_totals( true );
		$order->set_status( (float) $order->get_total() > 0 ? 'pending' : 'processing' );
		$order->update_meta_data( Prefix::meta( 'replacement_for' ), $request->id() );
		$order->add_order_note(
			sprintf(
				/* translators: 1: request number, 2: original order number */
				__( 'Replacement order for request %1$s (order #%2$s).', 'zwrotka-returns-refunds-for-woocommerce' ),
				$request->number(),
				$original->get_order_number()
			)
		);
		$order->save();
		$original->add_order_note( sprintf( /* translators: 1: order number, 2: request number */ __( 'Replacement order #%1$s created for request %2$s.', 'zwrotka-returns-refunds-for-woocommerce' ), $order->get_order_number(), $request->number() ) );
		return $order;
	}
}
