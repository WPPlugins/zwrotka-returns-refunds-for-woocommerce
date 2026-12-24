<?php
/**
 * Gutenberg blocks and the form page.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Blocks;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the blocks built into build/ and owns the form page.
 */
final class Blocks {

	const BLOCKS = array( 'return-form', 'withdrawal-button', 'my-requests' );

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
	}

	/**
	 * Register every block from its built block.json (server render works without the editor JS).
	 */
	public static function register_blocks(): void {
		foreach ( self::BLOCKS as $name ) {
			if ( is_readable( WA_ZWROTKA_PATH . "build/$name/block.json" ) ) {
				$type = register_block_type( WA_ZWROTKA_PATH . "build/$name" );
				foreach ( $type ? $type->editor_script_handles : array() as $handle ) {
					wp_set_script_translations( $handle, 'zwrotka-returns-refunds-for-woocommerce' );
				}
			}
		}
	}

	/**
	 * Permalink of the published form page, or '' when none is set.
	 *
	 * @return string
	 */
	public static function form_page_url(): string {
		$id = (int) Options::get( 'form_page_id' );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	/**
	 * Create the form page unless the stored one still exists (activation).
	 *
	 * @return int Page ID.
	 */
	public static function ensure_form_page(): int {
		$id = (int) Options::get( 'form_page_id' );
		if ( $id && get_post( $id ) && 'trash' !== get_post_status( $id ) ) {
			return $id;
		}
		$id = (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' ),
				'post_content' => '<!-- wp:' . Prefix::DASH . '/return-form /-->',
			)
		);
		if ( $id ) {
			update_option( Prefix::option( 'settings' ), Options::sanitize( array_merge( Options::all(), array( 'form_page_id' => $id ) ) ) );
		}
		return $id;
	}
}
