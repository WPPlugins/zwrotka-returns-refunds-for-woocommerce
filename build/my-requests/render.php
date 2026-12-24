<?php
/**
 * Server-side render of the block (works without the editor JS).
 *
 * @package Zwrotka
 * @var array $attributes Block attributes.
 */

defined( 'ABSPATH' ) || exit;

$wa_html = \WebAsedi\Zwrotka\Frontend\Shortcodes::requests( $attributes );
if ( '' !== $wa_html ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the renderer templates escape at output.
	printf( '<div %s>%s</div>', get_block_wrapper_attributes(), $wa_html );
}
