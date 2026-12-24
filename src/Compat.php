<?php
/**
 * HPOS and Blocks compatibility declarations.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Declares WooCommerce feature compatibility.
 */
final class Compat {

	/**
	 * Declare custom order tables and cart/checkout blocks compatibility.
	 */
	public static function declare_compat(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}
		FeaturesUtil::declare_compatibility( 'custom_order_tables', WA_ZWROTKA_FILE, true );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WA_ZWROTKA_FILE, true );
	}
}
