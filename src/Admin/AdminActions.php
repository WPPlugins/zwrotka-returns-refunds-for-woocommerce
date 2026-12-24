<?php
/**
 * Admin actions on a request (status, refund, coupon, message).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Exchanges\ExchangeService;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\MessageRepository;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\StatusMachine;
use WebAsedi\Zwrotka\Wallet\WalletLedger;

defined( 'ABSPATH' ) || exit;

/**
 * Testable action methods plus thin admin-post handlers (capability, nonce, PRG redirect with a notice).
 */
final class AdminActions {

	const ACTIONS = array( 'status', 'refund', 'coupon', 'wallet', 'message', 'exchange', 'partial' );

	/**
	 * Hooks.
	 */
	public static function register(): void {
		foreach ( self::ACTIONS as $name ) {
			add_action( 'admin_post_' . self::action( $name ), array( __CLASS__, 'handle_' . $name ) );
		}
		add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );
	}

	/**
	 * Admin-post action name.
	 *
	 * @param string $name status|refund|coupon|message.
	 * @return string
	 */
	public static function action( string $name ): string {
		return Prefix::hook( 'do_' . $name );
	}

	/**
	 * Change the status.
	 *
	 * @param int    $id      Request ID.
	 * @param string $to      Target status key.
	 * @param array  $context reason and text (formal rejection of a withdrawal).
	 * @return true|\WP_Error
	 */
	public static function change_status( int $id, string $to, array $context = array() ) {
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			( new StatusMachine() )->transition( $request, $to, $context );
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'invalid_transition', $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'save_failed', $e->getMessage() );
		}
		return true;
	}

	/**
	 * Refund money.
	 *
	 * @param int   $id      Request ID.
	 * @param float $amount  Amount.
	 * @param bool  $gateway Refund through the payment gateway.
	 * @return true|\WP_Error
	 */
	public static function refund( int $id, float $amount, bool $gateway ) {
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			$service = new RefundService();
			// Amount 0: give back only the store-credit part of a withdrawal (e.g. an order paid wholly with store credit).
			$result = $amount <= 0 && $service->wallet_share( $request ) > 0 ? $service->return_share( $request ) : $service->refund( $request, $amount, $gateway );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'refund_failed', $e->getMessage() );
		}
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Issue a store-credit coupon.
	 *
	 * @param int   $id     Request ID.
	 * @param float $amount Amount.
	 * @return \WC_Coupon|\WP_Error
	 */
	public static function coupon( int $id, float $amount ) {
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			return ( new RefundService() )->issue_coupon( $request, $amount );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'coupon_refused', $e->getMessage() );
		}
	}

	/**
	 * Credit the customer's store-credit wallet.
	 *
	 * @param int   $id     Request ID.
	 * @param float $amount Amount.
	 * @return int|\WP_Error Ledger row ID.
	 */
	public static function wallet( int $id, float $amount ) {
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( WalletLedger::request_credit_id( $id, 'refund' ) ) {
			return new \WP_Error( 'already_credited', __( 'Store credit was already added for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			return ( new RefundService() )->refund_to_wallet( $request, $amount );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'wallet_refused', 'guest_no_wallet' === $e->getMessage() ? __( 'Guest orders have no store-credit wallet.', 'zwrotka-returns-refunds-for-woocommerce' ) : $e->getMessage() );
		}
	}

	/**
	 * Add a message to the customer or an internal note.
	 *
	 * @param int    $id       Request ID.
	 * @param string $text     Text.
	 * @param bool   $internal Internal note.
	 * @return true|\WP_Error
	 */
	public static function message( int $id, string $text, bool $internal ) {
		if ( ! ( new RequestRepository() )->find( $id ) ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			( new MessageRepository() )->add( $id, $internal ? 'internal' : 'shop', $text );
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'invalid_message', __( 'The message cannot be empty.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'save_failed', $e->getMessage() );
		}
		return true;
	}

	/**
	 * Create the replacement order of an exchange.
	 *
	 * @param int   $id          Request ID.
	 * @param array $replacement Item ID => array( product ID, variation ID, quantity ).
	 * @param bool  $gateway     Refund a shortfall through the gateway.
	 * @return \WC_Order|\WP_Error
	 */
	public static function exchange( int $id, array $replacement, bool $gateway ) {
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			return ( new ExchangeService() )->create_replacement_order( $request, $replacement, $gateway );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'exchange_failed', $e->getMessage() );
		}
	}

	/**
	 * Notice for a finished exchange: a warning while the shortfall refund is still outstanding.
	 *
	 * @param int $id Request ID.
	 * @return array{0:string,1:string} Type and text.
	 */
	public static function exchange_notice( int $id ): array {
		$failed = get_post_meta( $id, Prefix::meta( 'exchange_refund_failed' ), true );
		if ( '' === $failed ) {
			return array( 'success', __( 'Replacement order created.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		/* translators: %s: error */
		return array( 'warning', sprintf( __( 'Replacement order created, but refunding the difference failed: %s. Use the Refund box to retry.', 'zwrotka-returns-refunds-for-woocommerce' ), $failed ) );
	}

	/**
	 * Accept part of a request.
	 *
	 * @param int    $id       Request ID.
	 * @param array  $accepted Item ID => accepted quantity.
	 * @param string $text     Explanation for the customer.
	 * @return true|\WP_Error
	 */
	public static function partial( int $id, array $accepted, string $text ) {
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			( new StatusMachine() )->partially_accept( $request, $accepted, $text );
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'invalid_partial', $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'save_failed', $e->getMessage() );
		}
		return true;
	}

	/**
	 * Replacement order form handler.
	 */
	public static function handle_exchange(): void {
		$id   = self::authorize( 'exchange' );
		$rows = array();
		foreach ( isset( $_POST['repl'] ) && is_array( $_POST['repl'] ) ? wp_unslash( $_POST['repl'] ) : array() as $item_id => $row ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ints below.
			$row = (array) $row;
			if ( absint( $row['product'] ?? 0 ) > 0 ) {
				$rows[ absint( $item_id ) ] = array( absint( $row['product'] ), absint( $row['variation'] ?? 0 ), absint( $row['qty'] ?? 1 ) );
			}
		}
		$result = self::confirmed( 'do_exchange' ) ? self::exchange( $id, $rows, ! empty( $_POST['via_gateway'] ) ) : self::not_confirmed(); // phpcs:ignore WordPress.Security.NonceVerification
		$notice = self::exchange_notice( $id );
		if ( ! is_wp_error( $result ) && 'warning' === $notice[0] ) {
			self::add_notice( 'warning', $notice[1] );
			wp_safe_redirect( admin_url( 'post.php?post=' . $id . '&action=edit' ) );
			exit;
		}
		self::finish( $id, $result, $notice[1] );
	}

	/**
	 * Partial approval form handler.
	 */
	public static function handle_partial(): void {
		$id       = self::authorize( 'partial' );
		$accepted = isset( $_POST['accept'] ) && is_array( $_POST['accept'] ) ? array_map( 'absint', wp_unslash( $_POST['accept'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$result   = self::partial( $id, $accepted, isset( $_POST['partial_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['partial_text'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		self::finish( $id, $result, __( 'Request partially accepted.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Status form handler.
	 */
	public static function handle_status(): void {
		$id     = self::authorize( 'status' );
		$to     = isset( $_POST['status_to'] ) ? sanitize_key( wp_unslash( $_POST['status_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$field  = RequestStatus::CANCELLED === $to ? 'cancel' : 'rejection';
		$result = self::change_status(
			$id,
			$to,
			array(
				'reason' => isset( $_POST[ $field . '_reason' ] ) ? sanitize_key( wp_unslash( $_POST[ $field . '_reason' ] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
				'text'   => isset( $_POST[ $field . '_text' ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $field . '_text' ] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			)
		);
		self::finish( $id, $result, __( 'Status changed.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Refund form handler.
	 */
	public static function handle_refund(): void {
		$id     = self::authorize( 'refund' );
		$result = self::confirmed( 'do_refund' ) ? self::refund( $id, self::amount(), ! empty( $_POST['via_gateway'] ) ) : self::not_confirmed(); // phpcs:ignore WordPress.Security.NonceVerification
		self::finish( $id, $result, __( 'Refund issued.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Coupon form handler.
	 */
	public static function handle_coupon(): void {
		$id     = self::authorize( 'coupon' );
		$result = self::confirmed( 'do_coupon' ) ? self::coupon( $id, self::amount() ) : self::not_confirmed();
		self::finish(
			$id,
			$result,
			is_wp_error( $result ) ? '' : sprintf(
				/* translators: %s: coupon code */
				__( 'Coupon %s issued.', 'zwrotka-returns-refunds-for-woocommerce' ),
				$result->get_code()
			)
		);
	}

	/**
	 * Store-credit form handler.
	 */
	public static function handle_wallet(): void {
		$id     = self::authorize( 'wallet' );
		$result = self::confirmed( 'do_wallet' ) ? self::wallet( $id, self::amount() ) : self::not_confirmed();
		self::finish( $id, $result, __( 'Store credit added.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Message form handler.
	 */
	public static function handle_message(): void {
		$id     = self::authorize( 'message' );
		$result = self::message(
			$id,
			isset( $_POST['message_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message_text'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			! empty( $_POST['message_internal'] ) // phpcs:ignore WordPress.Security.NonceVerification
		);
		self::finish( $id, $result, __( 'Message saved.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Whether the real submit button was used (Enter in a field must never pay out).
	 *
	 * @param string $field Button name.
	 * @return bool
	 */
	private static function confirmed( string $field ): bool {
		return ! empty( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Error for a payout form submitted without its button.
	 *
	 * @return \WP_Error
	 */
	private static function not_confirmed(): \WP_Error {
		return new \WP_Error( 'not_confirmed', __( 'Nothing was done: use the button to confirm the action.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Amount field as a decimal.
	 *
	 * @return float
	 */
	private static function amount(): float {
		return (float) wc_format_decimal( isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '0' ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Capability and nonce check; returns the request ID.
	 *
	 * @param string $name Action name.
	 * @return int
	 */
	private static function authorize( string $name ): int {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$id = isset( $_POST['request_id'] ) ? absint( $_POST['request_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( Prefix::hook( $name . '_' . $id ), '_wpnonce_' . $name );
		return $id;
	}

	/**
	 * Store a notice and redirect back to the request (post-redirect-get).
	 *
	 * @param int                  $id      Request ID.
	 * @param true|\WP_Error|mixed $result  Result.
	 * @param string               $success Success message.
	 */
	private static function finish( int $id, $result, string $success ): void {
		if ( is_wp_error( $result ) ) {
			self::add_notice( 'error', $result->get_error_message() );
		} else {
			self::add_notice( 'success', $success );
		}
		wp_safe_redirect( admin_url( 'post.php?post=' . $id . '&action=edit' ) );
		exit;
	}

	/**
	 * Queue a notice for the current user.
	 *
	 * @param string $type success|error|warning|info.
	 * @param string $text Plain text.
	 */
	public static function add_notice( string $type, string $text ): void {
		$key     = Prefix::hook( 'notices_' . get_current_user_id() );
		$items   = (array) get_transient( $key );
		$items[] = array( $type, $text );
		set_transient( $key, array_filter( $items ), HOUR_IN_SECONDS );
	}

	/**
	 * Print and clear the queued notices.
	 */
	public static function render_notices(): void {
		$key   = Prefix::hook( 'notices_' . get_current_user_id() );
		$items = get_transient( $key );
		if ( ! $items ) {
			return;
		}
		delete_transient( $key );
		foreach ( (array) $items as $item ) {
			$type = in_array( $item[0], array( 'success', 'error', 'warning', 'info' ), true ) ? $item[0] : 'info';
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $item[1] ) );
		}
	}
}
