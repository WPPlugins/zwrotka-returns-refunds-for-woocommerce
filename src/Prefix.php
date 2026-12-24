<?php
/**
 * Single source of the plugin prefix.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka;

defined( 'ABSPATH' ) || exit;

/**
 * Prefix helpers. Change the prefix with bin/rename-prefix.php.
 */
final class Prefix {

	const UNDERSCORE = 'wa_zwrotka_';
	const DASH       = 'wa-zwrotka';
	const META       = '_wa_zwrotka_';
	/** Post status prefix (max 20 chars per status). */
	const STATUS = 'wa-zw-';

	/**
	 * Capability that manages requests.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return 'manage_' . rtrim( self::UNDERSCORE, '_' );
	}

	/**
	 * Hook, transient or capability name.
	 *
	 * @param string $name Suffix.
	 * @return string
	 */
	public static function hook( string $name ): string {
		return self::UNDERSCORE . $name;
	}

	/**
	 * Option name.
	 *
	 * @param string $name Suffix.
	 * @return string
	 */
	public static function option( string $name ): string {
		return self::UNDERSCORE . $name;
	}

	/**
	 * Meta key.
	 *
	 * @param string $name Suffix.
	 * @return string
	 */
	public static function meta( string $name ): string {
		return self::META . $name;
	}

	/**
	 * CSS class / handle / block namespace part.
	 *
	 * @param string $name Suffix.
	 * @return string
	 */
	public static function css( string $name ): string {
		return self::DASH . '-' . $name;
	}

	/**
	 * Custom table name including the wpdb prefix.
	 *
	 * @param string $name Table suffix.
	 * @return string
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . self::UNDERSCORE . $name;
	}
}
