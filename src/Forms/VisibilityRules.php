<?php
/**
 * Visibility rules of a request type.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Forms;

use WebAsedi\Zwrotka\Eligibility\CategoryResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Role, status, payment method (all must hold when set) and products / categories (any|all of the listed ones).
 */
final class VisibilityRules {

	/**
	 * Whether the order passes the type's rules (no rules = true).
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  Request type.
	 * @return bool
	 */
	public static function matches( \WC_Order $order, string $type ): bool {
		$rules = FormConfig::for_type( $type )['visibility'];
		if ( $rules['statuses'] && ! in_array( $order->get_status(), $rules['statuses'], true ) ) {
			return false;
		}
		if ( $rules['payment_methods'] && ! in_array( $order->get_payment_method(), $rules['payment_methods'], true ) ) {
			return false;
		}
		if ( $rules['roles'] ) {
			$user  = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : false;
			$roles = $user ? (array) $user->roles : array( 'guest' );
			if ( ! array_intersect( $roles, $rules['roles'] ) ) {
				return false;
			}
		}
		$products   = array();
		$categories = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$products[] = (int) $item->get_product_id();
			$products[] = (int) $item->get_variation_id();
			$product    = wc_get_product( $item->get_product_id() );
			if ( $product ) {
				$categories = array_merge( $categories, CategoryResolver::ids( $product ) );
			}
		}
		return self::holds( $rules['products'], $products, $rules['mode'] ) && self::holds( $rules['categories'], $categories, $rules['mode'] );
	}

	/**
	 * Listed IDs present in the order: at least one (any) or every one (all). Empty list = no rule.
	 *
	 * @param int[]  $wanted Listed IDs.
	 * @param int[]  $have   IDs in the order.
	 * @param string $mode   any|all.
	 * @return bool
	 */
	private static function holds( array $wanted, array $have, string $mode ): bool {
		if ( ! $wanted ) {
			return true;
		}
		$found = array_intersect( array_map( 'intval', $wanted ), array_map( 'intval', $have ) );
		return 'all' === $mode ? count( $found ) === count( $wanted ) : (bool) $found;
	}
}
