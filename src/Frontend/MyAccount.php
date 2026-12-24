<?php
/**
 * WooCommerce My Account integration.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Blocks\Blocks;
use WebAsedi\Zwrotka\Eligibility\EligibilityChecker;
use WebAsedi\Zwrotka\Carriers\InPostReturns;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\MessageRepository;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\StatusMachine;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Wallet\WalletLedger;

defined( 'ABSPATH' ) || exit;

/**
 * Order actions, order view and e-mail links, and the "Returns and complaints" endpoint.
 */
final class MyAccount {

	/**
	 * Endpoint slug.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		/**
		 * Filters the My Account endpoint slug.
		 *
		 * @param string $slug Slug.
		 */
		return sanitize_key( (string) apply_filters( Prefix::hook( 'endpoint' ), 'zwrotka' ) );
	}

	/**
	 * Hooks.
	 */
	public static function register(): void {
		$endpoint = self::endpoint();
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_items' ) );
		add_action( "woocommerce_account_{$endpoint}_endpoint", array( __CLASS__, 'render_endpoint' ) );
		add_filter( "woocommerce_endpoint_{$endpoint}_title", array( __CLASS__, 'title' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_view_link' ) );
		add_action( 'woocommerce_email_order_details', array( __CLASS__, 'email_link' ), 20, 4 );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_action( 'admin_post_' . self::cancel_action(), array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_nopriv_' . self::cancel_action(), array( __CLASS__, 'handle_cancel' ) );
	}

	/**
	 * Activation: ask for one rewrite flush on the next request.
	 */
	public static function activate(): void {
		update_option( Prefix::option( 'flush_rewrite' ), 1 );
	}

	/**
	 * Flush rewrite rules once after activation.
	 */
	public static function maybe_flush(): void {
		if ( get_option( Prefix::option( 'flush_rewrite' ) ) ) {
			delete_option( Prefix::option( 'flush_rewrite' ) );
			flush_rewrite_rules();
		}
	}

	/**
	 * Register the endpoint with WooCommerce.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function query_vars( $vars ): array {
		$vars                     = (array) $vars;
		$vars[ self::endpoint() ] = self::endpoint();
		return $vars;
	}

	/**
	 * Menu item before the logout link.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	public static function menu_items( $items ): array {
		$out = array();
		foreach ( (array) $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$out[ self::endpoint() ] = __( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::endpoint() ] ) ) {
			$out[ self::endpoint() ] = __( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Endpoint page title.
	 *
	 * @return string
	 */
	public static function title(): string {
		return __( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Button label (the setting; the default is translatable).
	 *
	 * @return string
	 */
	public static function label(): string {
		$label = (string) Options::get( 'withdrawal_button_label' );
		return 'Withdraw from contract here' === $label ? __( 'Withdraw from contract here', 'zwrotka-returns-refunds-for-woocommerce' ) : $label;
	}

	/**
	 * Form page URL with the order preselected; '' unless the withdrawal is open and shown.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function withdrawal_url( \WC_Order $order ): string {
		$base = Blocks::form_page_url();
		if ( '' === $base ) {
			return '';
		}
		$verdict = ( new EligibilityChecker() )->check_order( $order, 'withdrawal' );
		return $verdict->eligible && $verdict->visible ? add_query_arg( Prefix::css( 'order' ), $order->get_id(), $base ) : '';
	}

	/**
	 * "Withdraw from contract here" in the orders table.
	 *
	 * @param array     $actions Actions.
	 * @param \WC_Order $order   Order.
	 * @return array
	 */
	public static function order_actions( $actions, $order ): array {
		$actions = (array) $actions;
		$url     = self::withdrawal_url( $order );
		if ( '' !== $url ) {
			$actions[ Prefix::css( 'withdraw' ) ] = array(
				'url'  => $url,
				'name' => self::label(),
			);
		}
		return $actions;
	}

	/**
	 * Button under the order table on the order view.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function order_view_link( $order ): void {
		$url = self::withdrawal_url( $order );
		if ( '' !== $url ) {
			printf( '<p><a class="button %s" href="%s">%s</a></p>', esc_attr( Prefix::css( 'button' ) ), esc_url( $url ), esc_html( self::label() ) );
		}
	}

	/**
	 * Link in the "order completed" e-mail to the customer.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Admin e-mail.
	 * @param bool      $plain_text    Plain text variant.
	 * @param mixed     $email         E-mail object.
	 */
	public static function email_link( $order, $sent_to_admin, $plain_text, $email = null ): void {
		if ( $sent_to_admin || ! is_object( $email ) || 'customer_completed_order' !== $email->id ) {
			return;
		}
		$url = self::withdrawal_url( $order );
		if ( '' === $url ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( self::label() ) . ': ' . esc_url( $url ) . "\n";
			return;
		}
		printf( '<p><a href="%s">%s</a></p>', esc_url( $url ), esc_html( self::label() ) );
	}

	/**
	 * Admin-post action of the cancel form.
	 *
	 * @return string
	 */
	public static function cancel_action(): string {
		return Prefix::hook( 'cancel_request' );
	}

	/**
	 * Whether the customer may still cancel: early status, no shipment yet and nothing paid out.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function can_cancel( Request $request ): bool {
		return in_array( $request->status(), array( RequestStatus::REGISTERED, RequestStatus::NEW, RequestStatus::IN_REVIEW ), true )
			&& '' === $request->tracking_number() && round( ( new RefundService() )->paid( $request ), wc_get_price_decimals() ) <= 0;
	}

	/**
	 * Cancel a request on behalf of the current visitor (order owner or access-token holder).
	 *
	 * @param int  $id       Request ID.
	 * @param bool $verified The caller already proved access (a verified status link).
	 * @return true|\WP_Error
	 */
	public static function cancel_request( int $id, bool $verified = false ) {
		$request = ( new RequestRepository() )->find( $id );
		$order   = $request ? wc_get_order( $request->order_id() ) : false;
		if ( ! $request || ! $order || ! ( $verified || ( new GuestAccess() )->can_access( $order ) ) ) {
			return new \WP_Error( 'forbidden', __( 'You cannot cancel this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( ! self::can_cancel( $request ) ) {
			return new \WP_Error( 'not_cancellable', __( 'This request can no longer be cancelled.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		try {
			( new StatusMachine() )->transition( $request, RequestStatus::CANCELLED, array( 'author' => 'customer' ) );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'not_cancellable', __( 'This request can no longer be cancelled.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return true;
	}

	/**
	 * Cancel form handler (nonce bound to the request).
	 */
	public static function handle_cancel(): void {
		$id = isset( $_POST['request_id'] ) ? absint( $_POST['request_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( Prefix::hook( 'cancel_' . $id ) );
		$result = self::cancel_request( $id );
		self::redirect_with_result( $result );
	}

	/**
	 * Back to the referring page with the outcome in a query arg (admin-post has no WooCommerce session).
	 *
	 * @param true|\WP_Error $result Result of a cancellation.
	 */
	public static function redirect_with_result( $result ): void {
		$back = (string) wp_get_referer() ? (string) wp_get_referer() : home_url( '/' );
		wp_safe_redirect( add_query_arg( Prefix::css( 'notice' ), is_wp_error( $result ) ? 'error' : 'cancelled', $back ) );
		exit;
	}

	/**
	 * Notice for the outcome carried by the query arg ('' when there is none).
	 *
	 * @return string
	 */
	public static function result_notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, a fixed vocabulary.
		$code = isset( $_GET[ Prefix::css( 'notice' ) ] ) ? sanitize_key( wp_unslash( $_GET[ Prefix::css( 'notice' ) ] ) ) : '';
		if ( 'cancelled' === $code ) {
			return '<p class="' . esc_attr( Prefix::css( 'notice' ) ) . '">' . esc_html__( 'The request was cancelled.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		}
		return 'error' === $code ? '<p class="' . esc_attr( Prefix::css( 'notice' ) ) . '">' . esc_html__( 'The request could not be cancelled.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>' : '';
	}

	/**
	 * Display rows of the current user's requests (found through the orders they own).
	 *
	 * @return array
	 */
	private static function rows(): array {
		$repo     = new RequestRepository();
		$requests = array();
		foreach ( wc_get_orders(
			array(
				'customer_id' => get_current_user_id(),
				'limit'       => -1,
				'return'      => 'ids',
			)
		) as $order_id ) {
			$requests = array_merge( $requests, $repo->for_order( (int) $order_id ) );
		}
		usort(
			$requests,
			static function ( $a, $b ) {
				return $b->id() <=> $a->id();
			}
		);
		return array_map( array( __CLASS__, 'row' ), $requests );
	}

	/**
	 * Display row of one request (shared with the guest status page).
	 *
	 * @param Request $request Request.
	 * @return array
	 */
	public static function row( Request $request ): array {
		$messages = new MessageRepository();
		$types    = ( new FormRenderer() )->type_labels();
		$statuses = RequestStatus::labels();
		$order    = wc_get_order( $request->order_id() );
		$items    = array();
		foreach ( $request->items() as $item_id => $qty ) {
			$item    = $order ? $order->get_item( (int) $item_id ) : null;
			$items[] = ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . (int) $qty;
		}
		return array(
			'id'            => $request->id(),
			'number'        => $request->number(),
			'can_cancel'    => self::can_cancel( $request ),
			'cancel_action' => self::cancel_action(),
			'cancel_nonce'  => Prefix::hook( 'cancel_' . $request->id() ),
			'cancel_extra'  => array(),
			'label_url'     => (string) get_post_meta( $request->id(), Prefix::meta( 'label_url' ), true ),
			'slip_url'      => ReturnSlip::available( $request ) ? ReturnSlip::url( $request ) : '',
			'inpost_return' => InPostReturns::view( $request ),
			'type'          => $types[ $request->type() ] ?? $request->type(),
			'status'        => $statuses[ $request->status() ] ?? $request->status(),
			'date'          => wp_date( (string) get_option( 'date_format' ), $request->submitted_at()->getTimestamp() ),
			'order'         => $order ? $order->get_order_number() : '',
			'items'         => $items,
			'messages'      => array_map(
				static function ( $m ) {
					return array(
						'mine' => 'customer' === $m['author_type'],
						'text' => $m['text'],
						'date' => wp_date( (string) get_option( 'date_format' ), (int) strtotime( $m['date_gmt'] . ' UTC' ) ),
					);
				},
				$messages->list( $request->id(), false )
			),
			'files'         => array_map(
				static function ( $id ) {
					return array(
						'name' => get_the_title( $id ) ? get_the_title( $id ) : '#' . $id,
						'url'  => UploadHandler::download_url( (int) $id ),
					);
				},
				$request->attachment_ids()
			),
		);
	}

	/**
	 * Output the list (endpoint, block and shortcode).
	 */
	public static function render_endpoint(): void {
		echo self::result_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in result_notice().
		$user = get_current_user_id();
		if ( $user && WalletLedger::history( $user, 1 ) ) {
			Template::get(
				'myaccount/wallet.php',
				array(
					'balance' => WalletLedger::balance( $user ),
					'history' => WalletLedger::history( $user ),
				)
			);
		}
		Template::get(
			'myaccount/requests.php',
			array(
				'logged_in' => is_user_logged_in(),
				'rows'      => is_user_logged_in() ? self::rows() : array(),
			)
		);
	}
}
