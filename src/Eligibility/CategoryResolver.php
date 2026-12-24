<?php
/**
 * Product categories including ancestors.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Eligibility;

defined( 'ABSPATH' ) || exit;

/**
 * Child-only products inherit rules of parent categories.
 */
final class CategoryResolver {

	/**
	 * Direct and ancestor product_cat term IDs.
	 *
	 * @param \WC_Product $product Product.
	 * @return int[]
	 */
	public static function ids( \WC_Product $product ): array {
		$ids = array_map( 'intval', $product->get_category_ids() );
		foreach ( $ids as $id ) {
			$ids = array_merge( $ids, array_map( 'intval', get_ancestors( $id, 'product_cat', 'taxonomy' ) ) );
		}
		return array_values( array_unique( $ids ) );
	}
}
