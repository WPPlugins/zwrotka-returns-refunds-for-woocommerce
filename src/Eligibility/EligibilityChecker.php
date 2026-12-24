<?php
/**
 * Order / item eligibility.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Eligibility;

use WebAsedi\Zwrotka\Forms\VisibilityRules;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Settings\ProductFields;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a request of a given type may be filed. Exclusions apply to withdrawal only.
 */
final class EligibilityChecker {

	/**
	 * Check an order.
	 *
	 * @param \WC_Order               $order Order.
	 * @param string                  $type  withdrawal|complaint|cancellation.
	 * @param \DateTimeImmutable|null $now   Current time (default: now).
	 * @param string                  $basis Complaint basis: non_conformity|warranty.
	 * @return EligibilityResult
	 */
	public function check_order( \WC_Order $order, string $type, ?\DateTimeImmutable $now = null, string $basis = 'non_conformity' ): EligibilityResult {
		$result = $this->apply_rules( $order, $type, $this->order_verdict( $order, $type, $now ?? new \DateTimeImmutable( 'now', wp_timezone() ), $basis ) );
		/**
		 * Filters the order verdict.
		 *
		 * @param EligibilityResult $result Result.
		 * @param \WC_Order         $order  Order.
		 * @param string            $type   Request type.
		 * @param string            $basis  Complaint basis.
		 */
		$filtered = apply_filters( Prefix::hook( 'is_order_eligible' ), $result, $order, $type, $basis );
		return $filtered instanceof EligibilityResult ? $filtered : $result;
	}

	/**
	 * Form-builder visibility rules: withdrawal is only hidden (the statutory path stays open), other types are refused.
	 *
	 * @param \WC_Order         $order  Order.
	 * @param string            $type   Type.
	 * @param EligibilityResult $result Verdict so far.
	 * @return EligibilityResult
	 */
	private function apply_rules( \WC_Order $order, string $type, EligibilityResult $result ): EligibilityResult {
		if ( ( ! $result->eligible && 'status' === $result->reason ) || VisibilityRules::matches( $order, $type ) ) {
			return $result;
		}
		if ( 'withdrawal' === $type ) {
			$result->visible = false;
			return $result;
		}
		$refused          = $result->eligible ? new EligibilityResult( false, 'rules' ) : $result;
		$refused->visible = false;
		return $refused;
	}

	/**
	 * Check one line item.
	 *
	 * @param \WC_Order_Item_Product  $item Item.
	 * @param string                  $type Request type.
	 * @param \DateTimeImmutable|null $now   Current time (default: now).
	 * @param string                  $basis Complaint basis: non_conformity|warranty.
	 * @return EligibilityResult
	 */
	public function check_item( \WC_Order_Item_Product $item, string $type, ?\DateTimeImmutable $now = null, string $basis = 'non_conformity' ): EligibilityResult {
		$result = $this->item_verdict( $item, $type, $now ?? new \DateTimeImmutable( 'now', wp_timezone() ), $basis );
		/**
		 * Filters the item verdict.
		 *
		 * @param EligibilityResult      $result Result.
		 * @param \WC_Order_Item_Product $item   Item.
		 * @param string                 $type   Request type.
		 * @param string                 $basis  Complaint basis.
		 */
		$filtered = apply_filters( Prefix::hook( 'is_item_eligible' ), $result, $item, $type, $basis );
		return $filtered instanceof EligibilityResult ? $filtered : $result;
	}

	/**
	 * Quantity still available: ordered minus WooCommerce refunds (filter subtracts active requests).
	 *
	 * @param \WC_Order_Item_Product $item Item.
	 * @return int
	 */
	public function available_qty( \WC_Order_Item_Product $item ): int {
		$order = $item->get_order();
		$qty   = (int) $item->get_quantity() + ( $order ? (int) $order->get_qty_refunded_for_item( $item->get_id() ) : 0 );
		/**
		 * Filters the available quantity.
		 *
		 * @param int                    $qty  Quantity.
		 * @param \WC_Order_Item_Product $item Item.
		 */
		return max( 0, (int) apply_filters( Prefix::hook( 'available_qty' ), $qty, $item ) );
	}

	/**
	 * Warranty-like types (complaint, repair): settings exclusions never apply.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	private function warranty( string $type ): bool {
		return in_array( $type, array( 'complaint', 'repair' ), true );
	}

	/**
	 * Whether a complaint rests on the voluntary warranty.
	 *
	 * @param string $type  Type.
	 * @param string $basis Basis.
	 * @return bool
	 */
	private function warranty_basis( string $type, string $basis ): bool {
		return 'complaint' === $type && 'warranty' === $basis;
	}

	/**
	 * Whether the order status closes every request type.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function dead_status( \WC_Order $order ): bool {
		return in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded', 'trash', 'checkout-draft' ), true );
	}

	/**
	 * Order rules. Settings exclusions hide withdrawal (the statutory path stays open),
	 * block cancellation and other types, and never touch complaints.
	 *
	 * @param \WC_Order          $order Order.
	 * @param string             $type  Type.
	 * @param \DateTimeImmutable $now   Now.
	 * @param string             $basis Complaint basis.
	 * @return EligibilityResult
	 */
	private function order_verdict( \WC_Order $order, string $type, \DateTimeImmutable $now, string $basis ): EligibilityResult {
		if ( $this->dead_status( $order ) ) {
			return new EligibilityResult( false, 'status' );
		}
		if ( 'cancellation' === $type && ! in_array( $order->get_status(), (array) Options::get( 'cancellation_statuses' ), true ) ) {
			return new EligibilityResult( false, 'status' );
		}
		$result   = new EligibilityResult();
		$calc     = new WindowCalculator();
		$deadline = $calc->deadline( $order, $type, null, $basis );
		if ( $this->warranty_basis( $type, $basis ) && ! array_filter( array_map( array( $calc, 'warranty_months' ), array_values( $order->get_items() ) ) ) ) {
			return new EligibilityResult( false, 'no_warranty' );
		}
		if ( null !== $deadline && $now > $deadline ) {
			$result = new EligibilityResult( false, 'late' );
		}
		if ( ! $this->warranty( $type ) && $this->order_excluded( $order ) ) {
			return $this->excluded( $type, $result );
		}
		return $result;
	}

	/**
	 * Settings exclusion verdict: hidden for withdrawal, refused otherwise.
	 *
	 * @param string            $type   Type.
	 * @param EligibilityResult $result Verdict from the status and deadline checks.
	 * @return EligibilityResult
	 */
	private function excluded( string $type, EligibilityResult $result ): EligibilityResult {
		if ( 'withdrawal' === $type ) {
			$result->visible = false;
			return $result;
		}
		return new EligibilityResult( false, 'excluded' );
	}

	/**
	 * Item rules (same exclusion semantics as the order).
	 *
	 * @param \WC_Order_Item_Product $item Item.
	 * @param string                 $type Type.
	 * @param \DateTimeImmutable     $now  Now.
	 * @param string                 $basis Complaint basis.
	 * @return EligibilityResult
	 */
	private function item_verdict( \WC_Order_Item_Product $item, string $type, \DateTimeImmutable $now, string $basis ): EligibilityResult {
		$order = $item->get_order();
		if ( $order && $this->dead_status( $order ) ) {
			return new EligibilityResult( false, 'status' );
		}
		$settings_excluded = false;
		if ( ! $this->warranty( $type ) ) {
			$product = wc_get_product( $item->get_product_id() );
			if ( $product && 'withdrawal' === $type && $this->art38( $product ) ) {
				return new EligibilityResult( false, 'excluded_art38' );
			}
			$settings_excluded = $product && $this->settings_excluded( $product );
			if ( $settings_excluded && 'withdrawal' !== $type ) {
				return $this->excluded( $type, new EligibilityResult() );
			}
		}
		$result   = new EligibilityResult();
		$calc     = new WindowCalculator();
		$deadline = $order ? $calc->deadline( $order, $type, $item, $basis ) : null;
		if ( $this->warranty_basis( $type, $basis ) && $calc->warranty_months( $item ) < 1 ) {
			return new EligibilityResult( false, 'no_warranty' );
		}
		if ( null !== $deadline && $now > $deadline ) {
			$result = new EligibilityResult( false, 'late' );
		}
		if ( $result->eligible && $this->available_qty( $item ) <= 0 ) {
			$result = new EligibilityResult( false, 'fully_returned' );
		}
		$result->visible = ! $settings_excluded;
		return $result;
	}

	/**
	 * Payment method or customer role excluded in settings.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function order_excluded( \WC_Order $order ): bool {
		if ( in_array( $order->get_payment_method(), (array) Options::get( 'excluded_payment_methods' ), true ) ) {
			return true;
		}
		$user = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : false;
		return $user && array_intersect( $user->roles, (array) Options::get( 'excluded_roles' ) );
	}

	/**
	 * Art. 38 flag on the product or any category (ancestors included).
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	private function art38( \WC_Product $product ): bool {
		if ( ProductFields::excluded( $product ) ) {
			return true;
		}
		foreach ( CategoryResolver::ids( $product ) as $term_id ) {
			if ( 'yes' === get_term_meta( $term_id, Prefix::meta( 'excluded' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Product or category (ancestors included) excluded in settings.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	private function settings_excluded( \WC_Product $product ): bool {
		return in_array( $product->get_id(), array_map( 'intval', (array) Options::get( 'excluded_products' ) ), true )
			|| array_intersect( CategoryResolver::ids( $product ), array_map( 'intval', (array) Options::get( 'excluded_categories' ) ) );
	}
}
