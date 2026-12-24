<?php
/**
 * Per-product and per-category overrides.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Settings;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Withdrawal window override and exclusion flag.
 */
final class ProductFields {

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_advanced', array( __CLASS__, 'render_product' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'product_cat_add_form_fields', array( __CLASS__, 'render_term' ) );
		add_action( 'product_cat_edit_form_fields', array( __CLASS__, 'render_term' ) );
		add_action( 'created_product_cat', array( __CLASS__, 'save_term' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'save_term' ) );
	}

	/**
	 * Days override of a product (null = none).
	 *
	 * @param \WC_Product $product Product.
	 * @return int|null
	 */
	public static function days( \WC_Product $product ): ?int {
		$v = $product->get_meta( Prefix::meta( 'days' ) );
		return '' === $v ? null : (int) $v;
	}

	/**
	 * Warranty months override of a product (null = none; 0 = explicitly no warranty).
	 *
	 * @param \WC_Product $product Product.
	 * @return int|null
	 */
	public static function warranty_months( \WC_Product $product ): ?int {
		$v = $product->get_meta( Prefix::meta( 'warranty_months' ) );
		return is_numeric( $v ) ? max( 0, (int) $v ) : null;
	}

	/**
	 * Whether the product is excluded.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function excluded( \WC_Product $product ): bool {
		return 'yes' === $product->get_meta( Prefix::meta( 'excluded' ) );
	}

	/**
	 * Clean days from POST: '' unless a number >= 1.
	 *
	 * @return string
	 */
	private static function posted_days(): string {
		$v = isset( $_POST[ Prefix::meta( 'days' ) ] ) ? sanitize_text_field( wp_unslash( $_POST[ Prefix::meta( 'days' ) ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- nonce is verified by WooCommerce (product) or core (term) before the save hooks.
		return ( is_numeric( $v ) && (int) $v >= 1 ) ? (string) (int) $v : '';
	}

	/**
	 * Clean warranty months from POST: '' unless a number >= 0.
	 *
	 * @return string
	 */
	private static function posted_warranty(): string {
		$v = isset( $_POST[ Prefix::meta( 'warranty_months' ) ] ) ? sanitize_text_field( wp_unslash( $_POST[ Prefix::meta( 'warranty_months' ) ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- nonce is verified by WooCommerce (product) or core (term) before the save hooks.
		return ( is_numeric( $v ) && (int) $v >= 0 ) ? (string) (int) $v : '';
	}

	/**
	 * Whether the exclusion checkbox was posted.
	 *
	 * @return bool
	 */
	private static function posted_excluded(): bool {
		return isset( $_POST[ Prefix::meta( 'excluded' ) ] ); // phpcs:ignore WordPress.Security.NonceVerification -- nonce is verified by WooCommerce (product) or core (term) before the save hooks.
	}

	/**
	 * Product edit screen fields.
	 */
	public static function render_product(): void {
		global $post;
		$product = wc_get_product( $post );
		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'                => Prefix::meta( 'days' ),
				'label'             => __( 'Withdrawal period (days)', 'zwrotka-returns-refunds-for-woocommerce' ),
				'description'       => __( 'Overrides the store setting for this product. EU law requires at least 14 days for consumers. Leave empty to use the default.', 'zwrotka-returns-refunds-for-woocommerce' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 1 ),
				'value'             => $product ? $product->get_meta( Prefix::meta( 'days' ) ) : '',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Prefix::meta( 'warranty_months' ),
				'label'             => __( 'Warranty (months)', 'zwrotka-returns-refunds-for-woocommerce' ),
				'description'       => __( 'Voluntary warranty period customers can claim under. Overrides the category. 0 = no warranty; leave empty to use the category.', 'zwrotka-returns-refunds-for-woocommerce' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 0 ),
				'value'             => $product ? $product->get_meta( Prefix::meta( 'warranty_months' ) ) : '',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => Prefix::meta( 'excluded' ),
				'label'       => __( 'Excluded from withdrawal', 'zwrotka-returns-refunds-for-woocommerce' ),
				'description' => __( 'No right of withdrawal for this product (e.g. made to order, sealed hygiene items).', 'zwrotka-returns-refunds-for-woocommerce' ),
				'value'       => $product ? $product->get_meta( Prefix::meta( 'excluded' ) ) : '',
			)
		);
		echo '</div>';
	}

	/**
	 * Save product fields.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public static function save_product( $product ): void {
		$product->update_meta_data( Prefix::meta( 'days' ), self::posted_days() );
		$product->update_meta_data( Prefix::meta( 'warranty_months' ), self::posted_warranty() );
		$product->update_meta_data( Prefix::meta( 'excluded' ), self::posted_excluded() ? 'yes' : '' );
	}

	/**
	 * Category add/edit form fields (edit passes the term object).
	 *
	 * @param \WP_Term|string $term Term on the edit screen, taxonomy slug on the add screen.
	 */
	public static function render_term( $term ): void {
		$id   = $term instanceof \WP_Term ? $term->term_id : 0;
		$days = $id ? get_term_meta( $id, Prefix::meta( 'days' ), true ) : '';
		$excl = $id ? get_term_meta( $id, Prefix::meta( 'excluded' ), true ) : '';
		$warr = $id ? get_term_meta( $id, Prefix::meta( 'warranty_months' ), true ) : '';
		$edit = $term instanceof \WP_Term;
		echo $edit ? '<tr class="form-field"><th scope="row">' : '<div class="form-field">'; // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<label for="%1$s">%2$s</label>', esc_attr( Prefix::meta( 'days' ) ), esc_html__( 'Withdrawal period (days)', 'zwrotka-returns-refunds-for-woocommerce' ) );
		echo $edit ? '</th><td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<input type="number" min="1" id="%1$s" name="%1$s" value="%2$s" />', esc_attr( Prefix::meta( 'days' ) ), esc_attr( $days ) );
		echo '<p class="description">' . esc_html__( 'EU law requires at least 14 days for consumers. Leave empty to use the store default.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		echo $edit ? '</td></tr><tr class="form-field"><th scope="row">' : '</div><div class="form-field">'; // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<label for="%1$s">%2$s</label>', esc_attr( Prefix::meta( 'warranty_months' ) ), esc_html__( 'Warranty (months)', 'zwrotka-returns-refunds-for-woocommerce' ) );
		echo $edit ? '</th><td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<input type="number" min="0" id="%1$s" name="%1$s" value="%2$s" />', esc_attr( Prefix::meta( 'warranty_months' ) ), esc_attr( $warr ) );
		echo '<p class="description">' . esc_html__( 'Voluntary warranty period. 0 = no warranty. Leave empty for none.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		echo $edit ? '</td></tr><tr class="form-field"><th scope="row">' : '</div><div class="form-field">'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo $edit ? '<label for="' . esc_attr( Prefix::meta( 'excluded' ) ) . '">' . esc_html__( 'Excluded from withdrawal', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label></th><td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput
		printf(
			'<label><input type="checkbox" id="%1$s" name="%1$s" value="yes" %2$s /> %3$s</label>',
			esc_attr( Prefix::meta( 'excluded' ) ),
			checked( 'yes', $excl, false ),
			esc_html__( 'No right of withdrawal for products in this category', 'zwrotka-returns-refunds-for-woocommerce' )
		);
		echo $edit ? '</td></tr>' : '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Save category fields.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function save_term( $term_id ): void {
		// Quick Edit, imports and wp_update_term() fire the same hooks without our fields: leave meta alone.
		if ( ! isset( $_POST[ Prefix::meta( 'days' ) ] ) || ! current_user_can( 'manage_product_terms' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.WP.Capabilities.Unknown -- core verifies the term nonce; WooCommerce capability.
			return;
		}
		update_term_meta( $term_id, Prefix::meta( 'days' ), self::posted_days() );
		update_term_meta( $term_id, Prefix::meta( 'warranty_months' ), self::posted_warranty() );
		update_term_meta( $term_id, Prefix::meta( 'excluded' ), self::posted_excluded() ? 'yes' : '' );
	}
}
