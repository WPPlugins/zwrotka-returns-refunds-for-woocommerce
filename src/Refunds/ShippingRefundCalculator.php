<?php
/**
 * Shipping part of a refund.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Refunds;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;

defined( 'ABSPATH' ) || exit;

/**
 * EU CRD art. 13: the trader refunds delivery up to the cheapest standard option offered.
 */
final class ShippingRefundCalculator {

	/**
	 * Shipping amount (with tax) to refund for a full-order withdrawal.
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public function amount( Request $request ): float {
		$order = wc_get_order( $request->order_id() );
		if ( ! $order ) {
			return 0.0;
		}
		$net = 0.0;
		$tax = 0.0;
		foreach ( $order->get_items( 'shipping' ) as $id => $item ) {
			$net += (float) $item->get_total() - $order->get_total_refunded_for_item( $id, 'shipping' );
			foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate => $value ) {
				$tax += (float) $value - $order->get_tax_refunded_for_item( $id, (int) $rate, 'shipping' );
			}
		}
		$net    = max( 0.0, $net );
		$tax    = max( 0.0, $tax );
		$amount = $net + $tax;
		$cheap  = $net > 0 ? $this->cheapest_rate( $order ) : null;
		if ( null !== $cheap && $cheap < $net ) {
			// Tax follows proportionally when the refund is capped below the paid net.
			$amount = $cheap * ( 1 + $tax / $net );
		}
		$amount = (float) wc_format_decimal( min( $amount, $net + $tax ), wc_get_price_decimals() );
		/**
		 * Filters the shipping amount refunded with a full-order withdrawal.
		 *
		 * @param float   $amount  Amount with tax.
		 * @param Request $request Request.
		 */
		return (float) apply_filters( Prefix::hook( 'refund_shipping_amount' ), $amount, $request );
	}

	/**
	 * Cheapest flat_rate / free_shipping cost in the zone of the order's address. A flat rate with shipping-class costs or a
	 * formula may have been the cheapest for this cart, so then nothing is known and the paid shipping counts.
	 *
	 * @param \WC_Order $order Order.
	 * @return float|null Null when the cheapest standard delivery cannot be established.
	 */
	private function cheapest_rate( \WC_Order $order ): ?float {
		$ship    = (bool) $order->get_shipping_country();
		$country = $ship ? $order->get_shipping_country() : $order->get_billing_country();
		$zone    = \WC_Shipping_Zones::get_zone_matching_package(
			array(
				'destination' => array(
					'country'  => $country,
					'state'    => $ship ? $order->get_shipping_state() : $order->get_billing_state(),
					'postcode' => $ship ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
					'city'     => $ship ? $order->get_shipping_city() : $order->get_billing_city(),
					'address'  => $ship ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
				),
			)
		);
		$costs   = array();
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( 'free_shipping' === $method->id ) {
				// Coupon-based conditions cannot be judged after the fact; only an unconditional or met minimum counts.
				$requires = (string) $method->get_option( 'requires' );
				$total    = (float) $order->get_subtotal() - ( 'no' === $method->get_option( 'ignore_discounts' ) ? (float) $order->get_total_discount() : 0.0 );
				if ( '' === $requires || ( 'min_amount' === $requires && $total >= (float) $method->get_option( 'min_amount' ) ) ) {
					$costs[] = 0.0;
				}
			} elseif ( 'flat_rate' === $method->id ) {
				$cost = trim( (string) $method->get_option( 'cost' ) );
				if ( ! is_numeric( $cost ) || $this->has_class_costs( $method ) ) {
					return null;
				}
				$costs[] = (float) $cost;
			}
		}
		return $costs ? min( $costs ) : null;
	}

	/**
	 * Whether a flat rate charges per shipping class.
	 *
	 * @param \WC_Shipping_Method $method Flat rate instance.
	 * @return bool
	 */
	private function has_class_costs( \WC_Shipping_Method $method ): bool {
		foreach ( (array) $method->instance_settings as $key => $value ) {
			if ( ( 0 === strpos( (string) $key, 'class_cost_' ) || 'no_class_cost' === $key ) && '' !== trim( (string) $value ) ) {
				return true;
			}
		}
		return false;
	}
}
