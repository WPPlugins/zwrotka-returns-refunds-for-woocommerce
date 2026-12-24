<?php
/**
 * Return-rate signal for the shop (never shown to the customer).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Compliance;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Share of a customer's orders of the last 12 months that have a request.
 */
final class AbuseSignal {

	/**
	 * Fewer orders than this never raise the flag (1 of 1 is not a pattern).
	 */
	const MIN_ORDERS = 3;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( Prefix::hook( 'request_created' ), array( __CLASS__, 'forget' ) );
	}

	/**
	 * Drop the cached rate of the request's customer.
	 *
	 * @param Request $request Request.
	 */
	public static function forget( Request $request ): void {
		$order = wc_get_order( $request->order_id() );
		foreach ( array_unique( array_filter( array( $request->customer_email(), $order ? strtolower( $order->get_billing_email() ) : '' ) ) ) as $email ) {
			self::forget_email( $email );
		}
	}

	/**
	 * Drop the cached rate of an e-mail (also used by the GDPR eraser).
	 *
	 * @param string $email E-mail.
	 */
	public static function forget_email( string $email ): void {
		delete_transient( self::key( $email ) );
	}

	/**
	 * Transient key.
	 *
	 * @param string $email E-mail.
	 * @return string
	 */
	private static function key( string $email ): string {
		return Prefix::hook( 'rr_' . md5( strtolower( trim( $email ) ) ) );
	}

	/**
	 * Rate and order count, cached for 12 hours.
	 *
	 * @param string $email Billing e-mail.
	 * @return array{rate:float,orders:int}
	 */
	private static function stats( string $email ): array {
		$email  = strtolower( trim( $email ) );
		$cached = get_transient( self::key( $email ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$stats = array(
			'rate'   => 0.0,
			'orders' => 0,
		);
		if ( is_email( $email ) ) {
			$ids = wc_get_orders(
				array(
					'billing_email' => $email,
					'date_created'  => '>' . ( time() - YEAR_IN_SECONDS ),
					'limit'         => -1,
					'return'        => 'ids',
					'type'          => 'shop_order',
					'status'        => array_merge( wc_get_is_paid_statuses(), array( 'refunded' ) ),
				// Unpaid and cancelled orders are no denominator.
				)
			);
			$repo    = new RequestRepository();
			$flagged = 0;
			foreach ( $ids as $order_id ) {
				foreach ( $repo->for_order( (int) $order_id ) as $request ) {
					if ( RequestType::CANCELLATION !== $request->type() ) {
						++$flagged;
						break;
					}
				}
			}
			$stats = array(
				'rate'   => $ids ? round( 100 * $flagged / count( $ids ), 1 ) : 0.0,
				'orders' => count( $ids ),
			);
		}//end if
		set_transient( self::key( $email ), $stats, 12 * HOUR_IN_SECONDS );
		return $stats;
	}

	/**
	 * Percentage (0-100) of the customer's orders of the last 12 months with a non-cancellation request.
	 *
	 * @param string $email Billing e-mail (case-insensitive).
	 * @return float
	 */
	public static function customer_return_rate( string $email ): float {
		/**
		 * Filters the return rate of a customer.
		 *
		 * @param float  $rate  Percentage 0-100.
		 * @param string $email Lowercase e-mail.
		 */
		return (float) apply_filters( Prefix::hook( 'return_rate' ), self::stats( $email )['rate'], strtolower( trim( $email ) ) );
	}

	/**
	 * Badge for a request's customer (billing e-mail of the order, else the request e-mail).
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function request_badge( Request $request ): string {
		$order = wc_get_order( $request->order_id() );
		$email = $order && '' !== $order->get_billing_email() ? $order->get_billing_email() : $request->customer_email();
		return self::badge( $email );
	}

	/**
	 * Neutral badge text for the shop, empty when the rate is not above the threshold or there are too few orders.
	 *
	 * @param string $email Billing e-mail.
	 * @return string
	 */
	public static function badge( string $email ): string {
		$rate = self::customer_return_rate( $email );
		if ( self::stats( $email )['orders'] < self::MIN_ORDERS || $rate <= (int) Options::get( 'abuse_threshold' ) ) {
			return '';
		}
		/* translators: %s: percentage */
		return sprintf( __( 'High return rate: %s%%', 'zwrotka-returns-refunds-for-woocommerce' ), (string) round( $rate, 1 ) );
	}
}
