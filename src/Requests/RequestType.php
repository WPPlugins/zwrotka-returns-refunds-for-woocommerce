<?php
/**
 * Request types.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Type keys (exchange and repair logic arrives later).
 */
final class RequestType {

	const WITHDRAWAL   = 'withdrawal';
	const COMPLAINT    = 'complaint';
	const CANCELLATION = 'cancellation';
	const REPAIR       = 'repair';
	const EXCHANGE     = 'exchange';

	/**
	 * All type keys.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		$types = array( self::WITHDRAWAL, self::COMPLAINT, self::CANCELLATION, self::REPAIR, self::EXCHANGE );
		/**
		 * Filters the request types.
		 *
		 * @param string[] $types Type keys.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( Prefix::hook( 'request_types' ), $types ) ) );
	}

	/**
	 * Human labels (unknown keys fall back to the key).
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		$labels = array(
			self::WITHDRAWAL   => __( 'Withdrawal', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::COMPLAINT    => __( 'Complaint', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::CANCELLATION => __( 'Cancellation', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::REPAIR       => __( 'Repair', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::EXCHANGE     => __( 'Exchange', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		foreach ( self::all() as $key ) {
			$labels[ $key ] = $labels[ $key ] ?? $key;
		}
		return $labels;
	}
}
