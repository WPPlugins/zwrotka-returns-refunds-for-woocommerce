<?php
/**
 * Guest order lookup and access token.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\StatusMachine;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Finds an order by number + e-mail (rate limited) and proves access with a signed cookie.
 */
final class GuestAccess {

	const TOKEN_TTL = HOUR_IN_SECONDS;
	const WINDOW    = 15 * MINUTE_IN_SECONDS;
	const LINK_TTL  = 30 * DAY_IN_SECONDS;

	/**
	 * Link to the request: the My Account view for a registered customer, else the status page with a signed link.
	 *
	 * @param Request $request Request.
	 * @return string '' when there is no status page.
	 */
	public function status_link( Request $request ): string {
		$order = wc_get_order( $request->order_id() );
		if ( $order && $order->get_customer_id() ) {
			return wc_get_account_endpoint_url( MyAccount::endpoint() );
		}
		$page = (int) Options::get( 'status_page_id' );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return '';
		}
		return add_query_arg(
			array(
				Prefix::css( 'request' ) => $request->id(),
				Prefix::css( 'sig' )     => self::status_signature( $request ),
			),
			(string) get_permalink( $page )
		);
	}

	/**
	 * Signature over request ID, e-mail and creation time.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function status_signature( Request $request ): string {
		return hash_hmac( 'sha256', $request->id() . '|' . $request->customer_email() . '|' . $request->submitted_at()->getTimestamp(), wp_salt( 'auth' ) );
	}

	/**
	 * The request a status link opens: signature genuine and, once the request is closed, younger than 30 days.
	 *
	 * @param int    $id        Request ID.
	 * @param string $signature Signature from the link.
	 * @return Request|null
	 */
	public function verify_status( int $id, string $signature ): ?Request {
		$request = $id > 0 ? ( new RequestRepository() )->find( $id ) : null;
		if ( ! $request || ! hash_equals( self::status_signature( $request ), $signature ) ) {
			return null;
		}
		if ( in_array( $request->status(), StatusMachine::CLOSING, true ) ) {
			$closed = (int) get_post_meta( $id, Prefix::meta( 'closed_at' ), true );
			// Requests closed before the timestamp was stored: last modification.
			$closed = $closed ? $closed : (int) get_post_modified_time( 'U', true, $id );
			if ( time() > $closed + self::LINK_TTL ) {
				return null;
			}
		}
		return $request;
	}

	/**
	 * Client IP. REMOTE_ADDR only: forwarded headers are client controlled.
	 *
	 * @return string
	 */
	private function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Filters the client IP used for rate limiting (e.g. behind a trusted proxy).
		 *
		 * @param string $ip IP.
		 */
		return (string) apply_filters( Prefix::hook( 'client_ip' ), $ip );
	}

	/**
	 * Transient key of the per-IP + e-mail failure counter.
	 *
	 * @param string $email E-mail entered.
	 * @return string
	 */
	private function key( string $email ): string {
		return Prefix::hook( 'rl_' . md5( $this->ip() . '|' . strtolower( trim( $email ) ) ) );
	}

	/**
	 * Transient key of the per-IP + order-number failure counter (stops varying e-mail guesses for one order).
	 *
	 * @param string $number Order number entered.
	 * @return string
	 */
	private function order_key( string $number ): string {
		return Prefix::hook( 'rlo_' . md5( $this->ip() . '|' . strtolower( trim( $number ) ) ) );
	}

	/**
	 * Transient key of the overall per-IP failure counter.
	 *
	 * @return string
	 */
	private function ip_key(): string {
		return Prefix::hook( 'rli_' . md5( $this->ip() ) );
	}

	/**
	 * Whether this IP used up its failed attempts for the e-mail, the order number, or overall.
	 *
	 * @param string $email  E-mail entered.
	 * @param string $number Optional order number entered.
	 * @return bool
	 */
	public function is_limited( string $email, string $number = '' ): bool {
		/**
		 * Filters the number of failed lookups allowed per 15 minutes per IP + e-mail or IP + order number.
		 *
		 * @param int $limit Limit.
		 */
		$limit = (int) apply_filters( Prefix::hook( 'guest_rate_limit' ), 5 );
		if ( (int) get_transient( $this->key( $email ) ) >= $limit ) {
			return true;
		}
		if ( '' !== trim( $number ) && (int) get_transient( $this->order_key( $number ) ) >= $limit ) {
			return true;
		}
		/**
		 * Filters the overall number of failed guest lookups allowed per 15 minutes from one IP.
		 *
		 * @param int $limit Limit.
		 */
		$ip_limit = (int) apply_filters( Prefix::hook( 'guest_ip_rate_limit' ), 20 );
		return (int) get_transient( $this->ip_key() ) >= $ip_limit;
	}

	/**
	 * Find an order by number and billing e-mail. Only failures count towards the limits.
	 *
	 * @param string $number Order number or ID.
	 * @param string $email  Billing e-mail.
	 * @return \WC_Order|null
	 */
	public function find_order( string $number, string $email ): ?\WC_Order {
		$number = trim( $number );
		if ( $this->is_limited( $email, $number ) ) {
			return null;
		}
		$order = $this->by_number( $number );
		if ( $order && '' !== $email && strtolower( trim( $email ) ) === strtolower( trim( $order->get_billing_email() ) ) ) {
			return $order;
		}
		// Each bucket window restarts on a failure.
		$buckets = array( $this->key( $email ), $this->ip_key() );
		if ( '' !== $number ) {
			$buckets[] = $this->order_key( $number );
		}
		foreach ( $buckets as $bucket ) {
			set_transient( $bucket, (int) get_transient( $bucket ) + 1, self::WINDOW );
		}
		return null;
	}

	/**
	 * Resolve a number to an order (filter first, then ID, then _order_number meta).
	 *
	 * @param string $number Number.
	 * @return \WC_Order|null
	 */
	public function by_number( string $number ): ?\WC_Order {
		if ( '' === $number ) {
			return null;
		}
		/**
		 * Filters the order found for a number (for order-number plugins). Return an order to short-circuit.
		 *
		 * @param \WC_Order|null $order  Order.
		 * @param string         $number Number typed by the customer.
		 */
		$order = apply_filters( Prefix::hook( 'find_order_by_number' ), null, $number );
		if ( $order instanceof \WC_Order ) {
			return $order;
		}
		if ( ctype_digit( $number ) ) {
			$order = wc_get_order( (int) $number );
			if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
				return $order;
			}
		}
		$query = array(
			'limit'  => 1,
			'return' => 'objects',
		);
		// HPOS takes meta_query, the post-based store takes meta_key/meta_value.
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$query['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => '_order_number',
					'value' => $number,
				),
			);
		} else {
			$query['meta_key']   = '_order_number'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$query['meta_value'] = $number; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}
		$found = wc_get_orders( $query );
		return $found ? $found[0] : null;
	}

	/**
	 * Signed access token for an order.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $expires Expiry timestamp.
	 * @return string order_id|exp|hmac
	 */
	public static function token( \WC_Order $order, int $expires ): string {
		return $order->get_id() . '|' . $expires . '|' . self::mac( $order, $expires );
	}

	/**
	 * HMAC over order ID, billing e-mail and expiry.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $expires Expiry.
	 * @return string
	 */
	private static function mac( \WC_Order $order, int $expires ): string {
		return hash_hmac( 'sha256', $order->get_id() . '|' . strtolower( trim( $order->get_billing_email() ) ) . '|' . $expires, wp_salt( 'auth' ) );
	}

	/**
	 * Remember the order for an hour (cookie + current request).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function grant( \WC_Order $order ): void {
		$expires = time() + self::TOKEN_TTL;
		$value   = self::token( $order, $expires );
		$name    = Prefix::hook( 'access' );
		if ( ! headers_sent() ) {
			setcookie(
				$name,
				$value,
				array(
					'expires'  => $expires,
					'path'     => COOKIEPATH,
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		$_COOKIE[ $name ] = $value;
	}

	/**
	 * Extend a still valid grant (each form step), so a slow summary step does not expire before the confirmation.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function renew( \WC_Order $order ): void {
		if ( $order->get_id() === $this->token_order_id() && $this->token_valid( $order ) ) {
			$this->grant( $order );
		}
	}

	/**
	 * Whether the visitor may act on this order: its logged-in owner or a valid token holder.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public function can_access( \WC_Order $order ): bool {
		if ( get_current_user_id() && (int) $order->get_customer_id() === get_current_user_id() ) {
			return true;
		}
		return $order->get_id() === $this->token_order_id() && $this->token_valid( $order );
	}

	/**
	 * Order ID named by the cookie (not yet verified).
	 *
	 * @return int
	 */
	public function token_order_id(): int {
		$cookie = isset( $_COOKIE[ Prefix::hook( 'access' ) ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ Prefix::hook( 'access' ) ] ) ) : '';
		return (int) explode( '|', $cookie )[0];
	}

	/**
	 * Verify the cookie for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function token_valid( \WC_Order $order ): bool {
		$cookie = isset( $_COOKIE[ Prefix::hook( 'access' ) ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ Prefix::hook( 'access' ) ] ) ) : '';
		$parts  = explode( '|', $cookie );
		if ( 3 !== count( $parts ) || (int) $parts[1] < time() ) {
			return false;
		}
		return hash_equals( self::mac( $order, (int) $parts[1] ), $parts[2] );
	}
}
