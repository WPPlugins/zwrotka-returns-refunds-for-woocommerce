<?php
/**
 * Refunds, store-credit coupons and restocking.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Refunds;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Requests\StatusMachine;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Support\Lock;
use WebAsedi\Zwrotka\Wallet\WalletCheckout;
use WebAsedi\Zwrotka\Wallet\WalletLedger;

defined( 'ABSPATH' ) || exit;

/**
 * Money handling for a request. Uses WooCommerce's own per-item refunded amounts.
 */
final class RefundService {

	/**
	 * Restock when goods are received.
	 */
	public static function register(): void {
		add_action( Prefix::hook( 'request_status_changed' ), array( __CLASS__, 'on_status_changed' ), 10, 3 );
	}

	/**
	 * Status listener.
	 *
	 * @param Request $request Request.
	 * @param string  $from    Old status.
	 * @param string  $to      New status.
	 */
	public static function on_status_changed( Request $request, string $from, string $to ): void {
		unset( $from );
		if ( RequestStatus::RECEIVED === $to && Options::get( 'restock_on_received' ) ) {
			self::restock( $request );
		}
	}

	/**
	 * Per requested item: refundable qty, net total and tax per rate (after earlier refunds).
	 *
	 * @param \WC_Order $order   Order.
	 * @param Request   $request Request.
	 * @return array<int,array{qty:int,total:float,tax:array<int,float>}>
	 */
	private function lines( \WC_Order $order, Request $request ): array {
		$lines = array();
		// Plugin refunds on a wallet-paid order record only the cash part of a line; count the line's full value as gone.
		// shortcut: refunds made directly in WooCommerce on such an order are assumed proportional too; track refund origin if that misleads.
		$cash = 1 - $this->wallet_ratio( $order );
		$cash = $cash > 0 ? $cash : 1.0;
		foreach ( $request->items() as $item_id => $qty ) {
			$item = $order->get_item( (int) $item_id );
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$left = $item->get_quantity() - abs( $order->get_qty_refunded_for_item( $item_id ) );
			$qty  = min( (int) $qty, $left );
			if ( $qty < 1 ) {
				continue;
			}
			$tax = array();
			foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate => $value ) {
				$tax[ (int) $rate ] = max( 0.0, (float) $value - $order->get_tax_refunded_for_item( (int) $item_id, (int) $rate ) / $cash ) / $left * $qty;
			}
			$lines[ (int) $item_id ] = array(
				'qty'   => $qty,
				'total' => max( 0.0, (float) $item->get_total() - $order->get_total_refunded_for_item( $item_id ) / $cash ) / $left * $qty,
				'tax'   => $tax,
			);
		}
		return $lines;
	}

	/**
	 * Whether the lines cover every remaining quantity of the order (also true when every item is already refunded).
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $lines Result of lines().
	 * @return bool
	 */
	private function covers_order( \WC_Order $order, array $lines ): bool {
		foreach ( $order->get_items() as $id => $item ) {
			$left = $item->get_quantity() - abs( $order->get_qty_refunded_for_item( $id ) );
			if ( $left > 0 && ( $lines[ $id ]['qty'] ?? 0 ) < $left ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Shipping to refund. A withdrawal from the whole remaining order always gets the cheapest standard delivery back
	 * (EU CRD art. 13); the shipping_refund_mode setting governs everything else.
	 *
	 * @param \WC_Order $order   Order.
	 * @param Request   $request Request.
	 * @param array     $lines   Result of lines().
	 * @return float
	 */
	private function shipping_part( \WC_Order $order, Request $request, array $lines ): float {
		$whole = $this->covers_order( $order, $lines );
		// Items already refunded (by an earlier refund of this request) still leave the shipping of a whole order due.
		if ( ! $lines && ! $whole ) {
			return 0.0;
		}
		$mode = (string) Options::get( 'shipping_refund_mode' );
		$give = ( $whole && RequestType::WITHDRAWAL === $request->type() )
			|| ( 'auto' === $mode && $whole )
			|| ( 'customer' === $mode && $request->refund_shipping() );
		return $give ? ( new ShippingRefundCalculator() )->amount( $request ) : 0.0;
	}

	/**
	 * Positive fee lines still unrefunded (the wallet credit and other negative fees never count): id => net and tax per rate.
	 * Only when the setting is on and the request covers the whole remaining order.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $lines Result of lines().
	 * @return array<int,array{0:float,1:array<int,float>}>
	 */
	private function fee_parts( \WC_Order $order, array $lines ): array {
		$out = array();
		if ( ! Options::get( 'refund_fees' ) || ! $this->covers_order( $order, $lines ) ) {
			return $out;
		}
		foreach ( $order->get_items( 'fee' ) as $id => $item ) {
			if ( (float) $item->get_total() <= 0 || $item->get_meta( Prefix::meta( 'wallet_fee' ) ) ) {
				continue;
			}
			$net = max( 0.0, (float) $item->get_total() - $order->get_total_refunded_for_item( $id, 'fee' ) );
			$tax = array();
			foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate => $value ) {
				$tax[ (int) $rate ] = max( 0.0, (float) $value - $order->get_tax_refunded_for_item( $id, (int) $rate, 'fee' ) );
			}
			if ( $net + array_sum( $tax ) > 0 ) {
				$out[ (int) $id ] = array( $net, $tax );
			}
		}
		return $out;
	}

	/**
	 * Gross amount of fee_parts().
	 *
	 * @param array $parts Result of fee_parts().
	 * @return float
	 */
	private function fees_total( array $parts ): float {
		$sum = 0.0;
		foreach ( $parts as $part ) {
			$sum += $part[0] + array_sum( $part[1] );
		}
		return $sum;
	}

	/**
	 * Shipping items as refund line items, proportional to the shipping amount refunded.
	 *
	 * @param \WC_Order $order Order.
	 * @param float     $ship  Gross shipping amount to refund.
	 * @return array
	 */
	private function shipping_line_items( \WC_Order $order, float $ship ): array {
		$dec  = wc_get_price_decimals();
		$left = array();
		$sum  = 0.0;
		foreach ( $order->get_items( 'shipping' ) as $id => $item ) {
			$net = max( 0.0, (float) $item->get_total() - $order->get_total_refunded_for_item( $id, 'shipping' ) );
			$tax = array();
			foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate => $value ) {
				$tax[ (int) $rate ] = max( 0.0, (float) $value - $order->get_tax_refunded_for_item( $id, (int) $rate, 'shipping' ) );
			}
			$left[ $id ] = array( $net, $tax );
			$sum        += $net + array_sum( $tax );
		}
		$out = array();
		if ( $sum <= 0 ) {
			return $out;
		}
		$ratio = min( 1, $ship / $sum );
		foreach ( $left as $id => $parts ) {
			$out[ $id ] = array(
				'refund_total' => wc_format_decimal( $parts[0] * $ratio, $dec ),
				'refund_tax'   => array_map(
					static function ( $v ) use ( $ratio, $dec ) {
						return wc_format_decimal( $v * $ratio, $dec );
					},
					$parts[1]
				),
			);
		}
		return $out;
	}

	/**
	 * Refundable value of the request (cash plus the store-credit part of a wallet-paid withdrawal), fixed on first use.
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public function cap( Request $request ): float {
		$cap = get_post_meta( $request->id(), Prefix::meta( 'refund_cap' ), true );
		if ( '' === $cap ) {
			$cap = $this->suggested_amount( $request ) + $this->share_of( $request, 0.0 );
			update_post_meta( $request->id(), Prefix::meta( 'refund_cap' ), $cap );
		}
		return (float) $cap;
	}

	/**
	 * Cash refunds, coupons (amount stored at issue), store credit, store credit returned from a wallet-paid order and the
	 * value of replacement goods already given for the request.
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public function paid( Request $request ): float {
		$paid = 0.0;
		foreach ( (array) get_post_meta( $request->id(), Prefix::meta( 'refund_ids' ), true ) as $id ) {
			$refund = $id ? wc_get_order( (int) $id ) : false;
			$paid  += $refund ? (float) $refund->get_amount() : 0.0;
		}
		$paid += (float) get_post_meta( $request->id(), Prefix::meta( 'coupon_amount' ), true );
		$paid += (float) get_post_meta( $request->id(), Prefix::meta( 'exchange_value' ), true );
		return $paid + WalletLedger::credited_for_request( $request->id() );
	}

	/**
	 * Money still owed for a request: its limit (or what would be suggested) less everything paid out.
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public function due( Request $request ): float {
		$cap    = get_post_meta( $request->id(), Prefix::meta( 'refund_cap' ), true );
		$target = '' !== $cap ? (float) $cap : $this->suggested_amount( $request ) + $this->wallet_share( $request );
		return max( 0.0, round( $target - $this->paid( $request ), wc_get_price_decimals() ) );
	}

	/**
	 * Count a refund made in WooCommerce towards a request, and complete the request once it is paid in full.
	 *
	 * @param Request          $request   Request.
	 * @param \WC_Order_Refund $refund    Saved refund of the request's order.
	 * @param bool             $restocked WooCommerce already put the items back in stock.
	 */
	public function attach( Request $request, \WC_Order_Refund $refund, bool $restocked = false ): void {
		Lock::with(
			self::lock_key( $request ),
			function () use ( $request, $refund ) {
				$ids   = array_map( 'intval', array_filter( (array) get_post_meta( $request->id(), Prefix::meta( 'refund_ids' ), true ) ) );
				$ids[] = $refund->get_id();
				update_post_meta( $request->id(), Prefix::meta( 'refund_ids' ), array_values( array_unique( $ids ) ) );
			}
		);
		if ( $restocked ) {
			update_post_meta( $request->id(), Prefix::meta( 'restocked' ), 1 );
		}
		$order = wc_get_order( $request->order_id() );
		if ( $order ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: request number */
					__( 'Refunded %1$s for request %2$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
					wp_strip_all_tags( wc_price( (float) $refund->get_amount(), array( 'currency' => $order->get_currency() ) ) ),
					$request->number()
				)
			);
		}
		/** This action is documented in RefundService::refund(). */
		do_action( Prefix::hook( 'refund_issued' ), $request, $refund );
		$this->settle( $request );
	}

	/**
	 * Lock key shared by every payout of a request (refund, coupon, store credit, replacement goods).
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function lock_key( Request $request ): string {
		return 'refund:' . $request->id();
	}

	/**
	 * Run a payout under the request lock, after checking status and cap under that same lock (so two requests cannot
	 * both pass the cap check).
	 *
	 * @param Request  $request Request.
	 * @param float    $amount  Amount about to be paid out.
	 * @param callable $pay     Payout; its return value is passed through.
	 * @param string   $kind    "money" (refund, coupon, store credit), "goods" (replacement goods, limited by the goods
	 *                          value rather than the cash paid) or "share" (only the store-credit part of a withdrawal).
	 * @return mixed|\WP_Error
	 */
	public function guarded( Request $request, float $amount, callable $pay, string $kind = 'money' ) {
		$result = Lock::with(
			self::lock_key( $request ),
			function () use ( $request, $amount, $pay, $kind ) {
				$error = $this->check( $request, $amount, $kind );
				if ( $error ) {
					return $error;
				}
				// The store-credit part of a wallet-paid order goes back with the first payout, and only once; it is valued
				// before the payout, which records refunded quantities.
				$share  = 'goods' === $kind ? 0.0 : $this->pending_wallet_share( $request );
				$result = $pay();
				if ( ! is_wp_error( $result ) && 'goods' !== $kind ) {
					$order = wc_get_order( $request->order_id() );
					if ( $order ) {
						$this->return_wallet_share( $request, $order, $share );
					}
				}
				return $result;
			}
		);
		if ( is_wp_error( $result ) && 'busy' === $result->get_error_code() ) {
			return new \WP_Error( 'refund_in_progress', __( 'A refund for this request is already being processed.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return $result;
	}

	/**
	 * Status and cap check. Besides the cap fixed on first use, the amount may never exceed what is refundable now
	 * (refunds made directly in WooCommerce lower it).
	 *
	 * @param Request $request Request.
	 * @param float   $amount  Amount.
	 * @param string  $kind    See guarded().
	 * @return \WP_Error|null
	 */
	private function check( Request $request, float $amount, string $kind ): ?\WP_Error {
		/**
		 * Filters statuses in which money may be paid out.
		 *
		 * @param string[] $statuses Status keys.
		 * @param Request  $request  Request.
		 */
		$allowed = (array) apply_filters(
			Prefix::hook( 'refund_allowed_statuses' ),
			array_diff( RequestStatus::all(), RequestStatus::inactive(), array( RequestStatus::COMPLETED ) ),
			$request
		);
		if ( ! in_array( $request->status(), $allowed, true ) ) {
			return new \WP_Error( 'invalid_status', __( 'Money cannot be refunded in the current status of this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$dec    = wc_get_price_decimals();
		$exceed = new \WP_Error( 'exceeds_request', __( 'This would exceed the amount refundable for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		if ( 'goods' === $kind ) {
			// Replacement goods are limited by the value of the goods returned, whatever share of them was paid in cash.
			$order = wc_get_order( $request->order_id() );
			$goods = $order ? $this->goods_value( $this->lines( $order, $request ) ) : 0.0;
			return round( $this->paid( $request ) + $amount, $dec ) > round( $goods, $dec ) ? $exceed : null;
		}
		$pending = $this->pending_wallet_share( $request );
		if ( 'share' === $kind && $pending <= 0 ) {
			return new \WP_Error( 'nothing_to_return', __( 'There is no store credit to return for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		// The store-credit part is never paid as money: it goes back to the wallet with the payout (see guarded()).
		if ( round( $this->paid( $request ) + $amount + $pending, $dec ) > round( $this->cap( $request ), $dec ) || round( $amount, $dec ) > round( $this->suggested_amount( $request ), $dec ) ) {
			return new \WP_Error( 'exceeds_request', __( 'This would exceed the amount refundable for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return null;
	}

	/**
	 * Share of the order paid with store credit: the active wallet debit over the gross the customer paid (0 when none).
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private function wallet_ratio( \WC_Order $order ): float {
		$debit = WalletLedger::active_debit( $order->get_id() );
		$spent = $debit ? (float) $debit['amount'] : 0.0;
		$gross = (float) $order->get_total() + $spent;
		return $spent > 0 && $gross > 0 ? $spent / $gross : 0.0;
	}

	/**
	 * Gross value of the request's lines, shipping and fees (before the store-credit split).
	 *
	 * @param \WC_Order $order   Order.
	 * @param Request   $request Request.
	 * @return float
	 */
	private function gross( \WC_Order $order, Request $request ): float {
		$lines = $this->lines( $order, $request );
		$gross = $this->goods_value( $lines ) + $this->shipping_part( $order, $request, $lines ) + $this->fees_total( $this->fee_parts( $order, $lines ) );
		// A return shipment the customer pays for comes off the refund.
		return max( 0.0, $gross - \WebAsedi\Zwrotka\Carriers\InPostReturns::deduction( $request ) );
	}

	/**
	 * Gross value of request lines.
	 *
	 * @param array<int,array{qty:int,total:float,tax:array<int,float>}> $lines Lines.
	 * @return float
	 */
	private function goods_value( array $lines ): float {
		$amount = 0.0;
		foreach ( $lines as $line ) {
			$amount += $line['total'] + array_sum( $line['tax'] );
		}
		return $amount;
	}

	/**
	 * Give back only the store-credit part of a withdrawal (an order paid wholly or partly with store credit when no
	 * money is refunded, or after the money was refunded outside the plugin): store credit is the original means of
	 * payment for that part.
	 *
	 * @param Request $request Request.
	 * @return float|\WP_Error Amount returned.
	 */
	public function return_share( Request $request ) {
		$result = $this->guarded(
			$request,
			0.0,
			function () use ( $request ) {
				return $this->pending_wallet_share( $request );
			},
			'share'
		);
		if ( ! is_wp_error( $result ) ) {
			$this->settle( $request );
		}
		return $result;
	}

	/**
	 * Store-credit part of a request on a wallet-paid order, in proportion to the value returned less replacement goods
	 * already given; once given back, the amount actually returned.
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public function wallet_share( Request $request ): float {
		$returned = WalletLedger::credited_for_request( $request->id(), 'order_return' );
		return $returned > 0 ? $returned : $this->share_of( $request, (float) get_post_meta( $request->id(), Prefix::meta( 'exchange_value' ), true ) );
	}

	/**
	 * Store-credit part of the request value less $given.
	 *
	 * @param Request $request Request.
	 * @param float   $given   Value already given as goods.
	 * @return float
	 */
	private function share_of( Request $request, float $given ): float {
		$order = wc_get_order( $request->order_id() );
		$ratio = $order ? $this->wallet_ratio( $order ) : 0.0;
		if ( $ratio <= 0 ) {
			return 0.0;
		}
		$dec = wc_get_price_decimals();
		return min( round( max( 0.0, $this->gross( $order, $request ) - $given ) * $ratio, $dec ), WalletLedger::unreturned( $order->get_id() ) );
	}

	/**
	 * Cash part of an amount owed on a wallet-paid order (the rest goes back as store credit).
	 *
	 * @param Request $request Request.
	 * @param float   $amount  Amount.
	 * @return float
	 */
	public function cash_part( Request $request, float $amount ): float {
		$order = wc_get_order( $request->order_id() );
		return (float) wc_format_decimal( $amount * ( 1 - ( $order ? $this->wallet_ratio( $order ) : 0.0 ) ), wc_get_price_decimals() );
	}

	/**
	 * Store-credit part not given back yet.
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	private function pending_wallet_share( Request $request ): float {
		return WalletLedger::credited_for_request( $request->id(), 'order_return' ) > 0 ? 0.0 : $this->wallet_share( $request );
	}

	/**
	 * Give the store-credit part of a refunded withdrawal back to the wallet (once per request), then close the order's
	 * debit when the order is fully refunded.
	 *
	 * @param Request   $request Request.
	 * @param \WC_Order $order   Order.
	 * @param float     $share   Store-credit part not given back yet.
	 */
	private function return_wallet_share( Request $request, \WC_Order $order, float $share ): void {
		$debit = WalletLedger::active_debit( $order->get_id() );
		if ( $share > 0 && $debit ) {
			$id = WalletLedger::credit( $debit['user_id'], $share, 'order_return', $request->id(), $order->get_id() );
			if ( $id ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount, 2: request number */
						__( 'Store credit %1$s returned to the customer wallet for request %2$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
						wp_strip_all_tags( wc_price( $share, array( 'currency' => $order->get_currency() ) ) ),
						$request->number()
					)
				);
				/**
				 * Fires after the store-credit part of a wallet-paid order is returned for a withdrawal.
				 *
				 * @param Request $request Request.
				 * @param int     $id      Ledger row ID.
				 * @param float   $share   Amount.
				 */
				do_action( Prefix::hook( 'wallet_returned' ), $request, $id, $share );
			}
		}//end if
		if ( $debit && 'refunded' === wc_get_order( $order->get_id() )->get_status() ) {
			WalletCheckout::give_back( $order->get_id() );
		}
	}

	/**
	 * Whether alternative reimbursement (coupon, store credit) may be used: CRD art. 13(1) requires the original means of
	 * payment for a withdrawal unless the customer chose otherwise.
	 *
	 * @param Request $request Request.
	 * @param string  $method  coupon|wallet.
	 * @return bool
	 */
	private function alternative_allowed( Request $request, string $method ): bool {
		if ( RequestType::WITHDRAWAL !== $request->type() || $method === $request->refund_method() ) {
			return true;
		}
		/**
		 * Filters whether a withdrawal may be reimbursed by coupon or store credit the customer did not choose.
		 *
		 * @param bool    $allow   Default false.
		 * @param Request $request Request.
		 * @param string  $method  coupon|wallet.
		 */
		return (bool) apply_filters( Prefix::hook( 'allow_alternative_reimbursement' ), false, $request, $method );
	}

	/**
	 * Complete a fully settled request (restocking when goods were never marked received).
	 *
	 * @param Request $request Request.
	 */
	private function settle( Request $request ): void {
		$dec = wc_get_price_decimals();
		if ( round( $this->paid( $request ), $dec ) < round( $this->cap( $request ), $dec ) ) {
			return;
		}
		// The status map has no "refunded"; a fully paid-out request is completed, when that is allowed.
		if ( in_array( RequestStatus::COMPLETED, RequestStatus::allowed_transitions()[ $request->status() ] ?? array(), true ) ) {
			( new StatusMachine( new RequestRepository() ) )->transition( $request, RequestStatus::COMPLETED );
			if ( Options::get( 'restock_on_received' ) ) {
				self::restock( $request );
			}
		}
	}

	/**
	 * Suggested cash refund (items with tax and discounts, plus shipping for a full order). For a withdrawal from a
	 * wallet-paid order only the cash part; the store-credit part goes back to the wallet (wallet_share()).
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public function suggested_amount( Request $request ): float {
		$order = wc_get_order( $request->order_id() );
		if ( ! $order ) {
			return 0.0;
		}
		// On a wallet-paid order only the cash part is refunded as money; the store-credit part goes back to the wallet.
		$amount = $this->gross( $order, $request ) * ( 1 - $this->wallet_ratio( $order ) );
		$dec    = wc_get_price_decimals();
		$amount = min( (float) wc_format_decimal( $amount, $dec ), (float) wc_format_decimal( $order->get_remaining_refund_amount(), $dec ) );
		/**
		 * Filters the suggested refund amount.
		 *
		 * @param float   $amount  Amount.
		 * @param Request $request Request.
		 */
		return (float) apply_filters( Prefix::hook( 'refund_amount' ), $amount, $request );
	}

	/**
	 * Create a WooCommerce refund.
	 *
	 * @param Request $request     Request.
	 * @param float   $amount      Amount.
	 * @param bool    $via_gateway Refund through the payment gateway when it supports it.
	 * @return \WC_Order_Refund|\WP_Error
	 */
	public function refund( Request $request, float $amount, bool $via_gateway ) {
		$order = wc_get_order( $request->order_id() );
		if ( ! $order ) {
			return new \WP_Error( 'invalid_order', __( 'Order not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$dec       = wc_get_price_decimals();
		$amount    = (float) wc_format_decimal( $amount, $dec );
		$remaining = (float) wc_format_decimal( $order->get_remaining_refund_amount(), $dec );
		if ( $amount <= 0 || $amount > $remaining ) {
			return new \WP_Error( 'invalid_amount', __( 'The refund amount must be greater than zero and not exceed the remaining refundable amount.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}

		// A wallet-paid order refunds only the cash part of each line; the store-credit part goes back to the wallet.
		$scale      = 1 - $this->wallet_ratio( $order );
		$money      = static function ( $v ) use ( $dec, $scale ) {
			return wc_format_decimal( $v * $scale, $dec );
		};
		$line_items = array();
		$sum        = 0.0;
		$lines      = $this->lines( $order, $request );
		foreach ( $lines as $id => $line ) {
			$line_items[ $id ] = array(
				'qty'          => $line['qty'],
				'refund_total' => $money( $line['total'] ),
				'refund_tax'   => array_map( $money, $line['tax'] ),
			);
			$sum              += (float) $line_items[ $id ]['refund_total'] + array_sum( $line_items[ $id ]['refund_tax'] );
		}
		$ship  = $this->shipping_part( $order, $request, $lines ) * $scale;
		$fees  = $this->fee_parts( $order, $lines );
		$extra = $ship + $this->fees_total( $fees ) * $scale;
		// Rounding each scaled line may add a cent per line.
		$slack = $scale < 1 ? count( $lines ) * pow( 10, -$dec ) : 0.0;
		if ( $extra > 0 && round( $amount + $slack, $dec ) >= round( $sum + $extra, $dec ) ) {
			$line_items = array_replace( $line_items, $ship > 0 ? $this->shipping_line_items( $order, $ship ) : array() );
			foreach ( $fees as $id => $part ) {
				$line_items[ $id ] = array(
					'refund_total' => $money( $part[0] ),
					'refund_tax'   => array_map( $money, $part[1] ),
				);
			}
		} elseif ( round( $amount + $slack, $dec ) < round( $sum, $dec ) ) {
			$line_items = array();
			// A smaller custom amount cannot be attributed to items.
		}

		$refund = $this->guarded(
			$request,
			$amount,
			function () use ( $request, $order, $amount, $line_items, $via_gateway ) {
				$gateway = $via_gateway ? wc_get_payment_gateway_by_order( $order ) : null;
				// The store-credit part is returned by guarded(); WooCommerce must not reverse the whole debit.
				$hook = 'woocommerce_order_status_refunded';
				$prio = has_action( $hook, array( WalletCheckout::class, 'give_back' ) );
				if ( $prio ) {
					remove_action( $hook, array( WalletCheckout::class, 'give_back' ), $prio );
				}
				try {
					$refund = wc_create_refund(
						array(
							'order_id'       => $order->get_id(),
							'amount'         => $amount,
							/* translators: %s: request number */
							'reason'         => sprintf( __( 'Request %s', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ),
							'line_items'     => $line_items,
							'refund_payment' => $gateway && $gateway->supports( 'refunds' ),
							'restock_items'  => false,
						)
					);
				} finally {
					if ( $prio ) {
						add_action( $hook, array( WalletCheckout::class, 'give_back' ), $prio );
					}
				}
				if ( is_wp_error( $refund ) ) {
					return $refund;
				}
				$ids   = array_map( 'intval', array_filter( (array) get_post_meta( $request->id(), Prefix::meta( 'refund_ids' ), true ) ) );
				$ids[] = $refund->get_id();
				update_post_meta( $request->id(), Prefix::meta( 'refund_ids' ), $ids );
				return $refund;
			}
		);
		if ( is_wp_error( $refund ) ) {
			return $refund;
		}
		delete_post_meta( $request->id(), Prefix::meta( 'exchange_refund_failed' ) );
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: request number */
				__( 'Refunded %1$s for request %2$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
				wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ),
				$request->number()
			)
		);
		/**
		 * Fires after a refund is issued for a request.
		 *
		 * @param Request          $request Request.
		 * @param \WC_Order_Refund $refund  Refund.
		 */
		do_action( Prefix::hook( 'refund_issued' ), $request, $refund );

		$this->settle( $request );
		return $refund;
	}

	/**
	 * Issue (once per request) a single-use store-credit coupon.
	 *
	 * @param Request $request Request.
	 * @param float   $amount  Amount.
	 * @return \WC_Coupon
	 * @throws \InvalidArgumentException When the amount is not positive, the request may not be paid out or a withdrawal
	 *                                   asked for another reimbursement method.
	 */
	public function issue_coupon( Request $request, float $amount ): \WC_Coupon {
		$existing = (int) get_post_meta( $request->id(), Prefix::meta( 'coupon_id' ), true );
		if ( $existing && 'shop_coupon' === get_post_type( $existing ) ) {
			return new \WC_Coupon( $existing );
		}
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Coupon amount must be positive.' );
		}
		if ( ! $this->alternative_allowed( $request, 'coupon' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The customer did not choose a coupon; a withdrawal is refunded with the original means of payment.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$coupon = $this->guarded(
			$request,
			$amount,
			function () use ( $request, $amount ) {
				return $this->create_coupon( $request, $amount );
			}
		);
		if ( is_wp_error( $coupon ) ) {
			throw new \InvalidArgumentException( esc_html( $coupon->get_error_message() ) );
		}
		$this->settle( $request );
		return $coupon;
	}

	/**
	 * Credit the customer's store-credit wallet (once per request).
	 *
	 * @param Request $request Request.
	 * @param float   $amount  Amount.
	 * @return int Ledger row ID.
	 * @throws \InvalidArgumentException When the order has no customer account, the amount is not positive, the request may not be
	 *                                   paid out or a withdrawal asked for another reimbursement method.
	 */
	public function refund_to_wallet( Request $request, float $amount ): int {
		$order = wc_get_order( $request->order_id() );
		$user  = $order ? $order->get_customer_id() : 0;
		if ( ! $user ) {
			throw new \InvalidArgumentException( 'guest_no_wallet' );
		}
		$existing = WalletLedger::request_credit_id( $request->id(), 'refund' );
		if ( $existing ) {
			return $existing;
		}
		$amount = (float) wc_format_decimal( $amount, wc_get_price_decimals() );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Wallet amount must be positive.' );
		}
		if ( ! $this->alternative_allowed( $request, 'wallet' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The customer did not choose store credit; a withdrawal is refunded with the original means of payment.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$id = $this->guarded(
			$request,
			$amount,
			static function () use ( $user, $amount, $request ) {
				return WalletLedger::credit( $user, $amount, 'refund', $request->id() );
			}
		);
		if ( is_wp_error( $id ) ) {
			throw new \InvalidArgumentException( esc_html( $id->get_error_message() ) );
		}
		if ( ! $id ) {
			throw new \InvalidArgumentException( esc_html__( 'The store credit could not be saved.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: request number */
				__( 'Store credit %1$s added to the customer wallet for request %2$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
				wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ),
				$request->number()
			)
		);
		/**
		 * Fires after a request is refunded to the store-credit wallet.
		 *
		 * @param Request $request Request.
		 * @param int     $id      Ledger row ID.
		 * @param float   $amount  Amount.
		 */
		do_action( Prefix::hook( 'wallet_credited' ), $request, $id, $amount );
		$this->settle( $request );
		return $id;
	}

	/**
	 * Create and store the coupon.
	 *
	 * @param Request $request Request.
	 * @param float   $amount  Amount.
	 * @return \WC_Coupon
	 */
	private function create_coupon( Request $request, float $amount ): \WC_Coupon {
		do {
			$code = strtoupper( 'ZW-' . $request->id() . '-' . wp_generate_password( 6, false ) );
		} while ( wc_get_coupon_id_by_code( $code ) );

		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( wc_format_decimal( $amount, wc_get_price_decimals() ) );
		$coupon->set_individual_use( false );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_email_restrictions( array( strtolower( $request->customer_email() ) ) );
		$days = (int) Options::get( 'coupon_expiry_days' );
		if ( $days > 0 ) {
			$coupon->set_date_expires( time() + $days * DAY_IN_SECONDS );
		}
		$coupon->save();
		update_post_meta( $request->id(), Prefix::meta( 'coupon_id' ), $coupon->get_id() );
		// Stored, so deleting or editing the coupon never reopens the cap.
		update_post_meta( $request->id(), Prefix::meta( 'coupon_amount' ), $coupon->get_amount() );
		$order = wc_get_order( $request->order_id() );
		if ( $order ) {
			/* translators: 1: coupon code, 2: request number */
			$order->add_order_note( sprintf( __( 'Store-credit coupon %1$s issued for request %2$s.', 'zwrotka-returns-refunds-for-woocommerce' ), $code, $request->number() ) );
		}
		/**
		 * Fires after a store-credit coupon is issued.
		 *
		 * @param Request     $request Request.
		 * @param \WC_Coupon  $coupon  Coupon.
		 */
		do_action( Prefix::hook( 'coupon_issued' ), $request, $coupon );
		return $coupon;
	}

	/**
	 * Put the requested quantities back into stock, once per request.
	 *
	 * @param Request $request Request.
	 */
	public static function restock( Request $request ): void {
		if ( get_post_meta( $request->id(), Prefix::meta( 'restocked' ), true ) ) {
			return;
		}
		$order = wc_get_order( $request->order_id() );
		if ( ! $order ) {
			return;
		}
		// Flag first: a repeated call must never add stock twice.
		update_post_meta( $request->id(), Prefix::meta( 'restocked' ), 1 );
		$notes = array();
		foreach ( $request->items() as $item_id => $qty ) {
			$item    = $order->get_item( (int) $item_id );
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : false;
			if ( ! $product || ! $product->managing_stock() || (int) $qty < 1 ) {
				continue;
			}
			wc_update_product_stock( $product, (int) $qty, 'increase' );
			$notes[] = $product->get_name() . ' × ' . (int) $qty;
		}
		if ( $notes ) {
			/* translators: %s: list of products */
			$order->add_order_note( sprintf( __( 'Restocked: %s.', 'zwrotka-returns-refunds-for-woocommerce' ), implode( ', ', $notes ) ) );
		}
	}
}
