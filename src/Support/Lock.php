<?php
/**
 * Named MySQL locks.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Support;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Serializes critical sections with GET_LOCK: atomic, held by the connection (so it works inside a transaction too)
 * and released by MySQL when the connection dies, so a crashed request can never leave a stale lock behind.
 */
final class Lock {

	/**
	 * Locks held by this request.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Whether the server keeps several named locks per connection (MySQL 5.7+, MariaDB 10.0.2+); older servers release
	 * the held lock when GET_LOCK is called again.
	 *
	 * @param string $version Version from wpdb::db_version().
	 * @param string $info    Server info from wpdb::db_server_info().
	 * @return bool
	 */
	public static function nesting_supported( string $version, string $info ): bool {
		if ( false !== stripos( $info, 'mariadb' ) ) {
			preg_match( '/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $info, $m );
			return version_compare( $m[1] ?? $version, '10.0.2', '>=' );
		}
		return version_compare( $version, '5.7', '>=' );
	}

	/**
	 * Lock name (MySQL allows 64 characters): hash of the site table prefix, the plugin prefix and the key.
	 *
	 * @param string $key Key, e.g. "refund:12".
	 * @return string
	 */
	public static function name( string $key ): string {
		return md5( Prefix::table( $key ) );
	}

	/**
	 * Run $callback while holding the lock; the lock is released in every case.
	 *
	 * @param string   $key     Key.
	 * @param callable $callback Critical section.
	 * @param int      $timeout Seconds to wait for a parallel holder.
	 * @return mixed|\WP_Error What $callback returns, or a "busy" error when the lock could not be taken.
	 */
	public static function with( string $key, callable $callback, int $timeout = 5 ) {
		global $wpdb;
		/**
		 * Filters how many seconds a locked operation waits for a parallel one.
		 *
		 * @param int    $timeout Seconds.
		 * @param string $key     Lock key.
		 */
		$timeout        = max( 0, (int) apply_filters( Prefix::hook( 'lock_timeout' ), $timeout, $key ) );
		static $nesting = null;
		if ( null === $nesting ) {
			$nesting = self::nesting_supported( (string) $wpdb->db_version(), method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '' );
		}
		if ( self::$depth > 0 && ! $nesting ) {
			// Old server: depth 0 already acquired the single global lock for this connection, serializing all nested sections.
			return $callback();
		}
		$name = $nesting ? self::name( $key ) : self::name( 'global' );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named MySQL advisory lock.
			return new \WP_Error( 'busy', __( 'This is being processed right now. Please try again in a moment.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		++self::$depth;
		try {
			return $callback();
		} finally {
			--self::$depth;
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named MySQL advisory lock.
		}
	}
}
