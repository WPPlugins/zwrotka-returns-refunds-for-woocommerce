<?php
/**
 * Human-readable request numbers.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Formats numbers from the number_format setting; the counter restarts every year.
 */
final class RequestNumber {

	/**
	 * Number for a new request.
	 *
	 * @param int $request_id Post ID.
	 * @param int $timestamp  Submission time.
	 * @return string
	 */
	public static function generate( int $request_id, int $timestamp ): string {
		$year   = (int) wp_date( 'Y', $timestamp );
		$count  = self::next_counter( $year );
		$number = (string) preg_replace_callback(
			'/\{(Y|y|m|id|n(?::(\d{1,2}))?)\}/',
			static function ( $m ) use ( $request_id, $timestamp, $count ) {
				switch ( $m[1][0] ) {
					case 'Y':
					case 'y':
					case 'm':
						return wp_date( $m[1], $timestamp );
					case 'i':
						return (string) $request_id;
					default:
						return str_pad( (string) $count, isset( $m[2] ) ? (int) $m[2] : 0, '0', STR_PAD_LEFT );
				}
			},
			(string) Options::get( 'number_format' )
		);
		// A failed counter must not pass for a regular number: use the visibly distinct, unique #ID.
		if ( ! $count ) {
			$number = '#' . $request_id;
		}
		/**
		 * Filters the request number.
		 *
		 * @param string $number     Number.
		 * @param int    $request_id Request ID.
		 * @param int    $timestamp  Submission time.
		 */
		return sanitize_text_field( (string) apply_filters( Prefix::hook( 'request_number' ), $number, $request_id, $timestamp ) );
	}

	/**
	 * Atomically take the next counter value of a year: one UPDATE reads and writes the row under its lock,
	 * LAST_INSERT_ID() hands the new value back on the same connection.
	 *
	 * @param int $year Year.
	 * @return int 0 when the counter could not be incremented.
	 */
	public static function next_counter( int $year ): int {
		global $wpdb;
		$name = Prefix::option( 'counter_' . $year );
		// INSERT IGNORE, not add_option(): a stale options cache must never reset a live counter.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows  = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$value = 1 === $rows ? (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- LAST_INSERT_ID() of this very connection.
		// Read from the connection that ran the UPDATE.
		wp_cache_delete( $name, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
		return $value;
	}
}
