<?php
/**
 * Loads the store-credit control into the Checkout block.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Wallet;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Block-checkout integration: registers and attaches one small script (no build step; it only uses WordPress/WooCommerce globals).
 */
final class WalletBlocksIntegration implements IntegrationInterface {

	/**
	 * Hook the integration into the Checkout block.
	 */
	public static function register(): void {
		add_action(
			'woocommerce_blocks_checkout_block_registration',
			static function ( $registry ) {
				$registry->register( new self() );
			}
		);
	}

	/**
	 * Integration name.
	 *
	 * @return string
	 */
	public function get_name() {
		return Prefix::css( 'wallet' );
	}

	/**
	 * Register the script.
	 */
	public function initialize() {
		wp_register_script(
			Prefix::css( 'wallet-checkout' ),
			WA_ZWROTKA_URL . 'assets/js/wallet-checkout-block.js',
			array( 'wc-blocks-checkout', 'wc-blocks-data-store', 'wc-settings', 'wp-data', 'wp-element', 'wp-plugins' ),
			WA_ZWROTKA_VERSION,
			true
		);
	}

	/**
	 * Frontend script handles.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( Prefix::css( 'wallet-checkout' ) );
	}

	/**
	 * Editor script handles (none: the control is frontend-only).
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array();
	}

	/**
	 * Data passed to the script.
	 *
	 * @return array
	 */
	public function get_script_data() {
		return array( 'namespace' => WalletCheckout::fee_id() );
	}
}
