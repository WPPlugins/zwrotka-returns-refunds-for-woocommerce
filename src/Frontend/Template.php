<?php
/**
 * Template loader with theme override.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Loads templates/{name} from the plugin, overridable in {theme}/zwrotka/{name}.
 */
final class Template {

	/**
	 * Locate a template file.
	 *
	 * @param string $name Relative name, e.g. form/form.php.
	 * @return string
	 */
	public static function locate( string $name ): string {
		$name = ltrim( str_replace( '..', '', $name ), '/' );
		$path = trailingslashit( get_stylesheet_directory() ) . 'zwrotka/' . $name;
		if ( ! file_exists( $path ) ) {
			$path = WA_ZWROTKA_PATH . 'templates/' . $name;
		}
		/**
		 * Filters the template path.
		 *
		 * @param string $path Path.
		 * @param string $name Template name.
		 */
		return (string) apply_filters( Prefix::hook( 'template_path' ), $path, $name );
	}

	/**
	 * Output a template. Templates escape at output.
	 *
	 * @param string $name Relative name.
	 * @param array  $args Variables for the template.
	 */
	public static function get( string $name, array $args = array() ): void {
		$path = self::locate( $name );
		if ( ! is_readable( $path ) ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- template variables.
		extract( $args, EXTR_SKIP );
		include $path;
	}
}
