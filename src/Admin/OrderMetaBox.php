<?php
/**
 * Requests of an order on the order screen, and linking a WooCommerce refund to one of them.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Wallet\WalletLedger;

defined( 'ABSPATH' ) || exit;

/**
 * Order screen box.
 */
final class OrderMetaBox {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		// After WooCommerce's own boxes (30), so this one lands under the order notes.
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ), 40, 2 );
		add_action( 'woocommerce_create_refund', array( __CLASS__, 'before_refund' ) );
		add_action( 'woocommerce_refund_created', array( __CLASS__, 'after_refund' ), 10, 2 );
	}

	/**
	 * Add the box to an order that has requests.
	 *
	 * @param string $screen Screen or post type.
	 * @param mixed  $post   Post or order.
	 */
	public static function add( $screen, $post = null ): void {
		if ( ! in_array( $screen, array( 'shop_order', wc_get_page_screen_id( 'shop-order' ) ), true ) || ! current_user_can( Prefix::capability() ) ) {
			return;
		}
		$order = $post instanceof \WC_Order ? $post : wc_get_order( $post->ID ?? 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$requests = ( new RequestRepository() )->for_order( $order->get_id() );
		add_meta_box(
			Prefix::css( 'order' ),
			__( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' ),
			static function () use ( $order, $requests ) {
				self::render( $order, $requests );
			},
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Box content.
	 *
	 * @param \WC_Order $order    Order.
	 * @param Request[] $requests Its requests.
	 */
	public static function render( \WC_Order $order, array $requests ): void {
		$service = new RefundService();
		$options = array();
		$price   = static function ( float $value ) use ( $order ): string {
			return wc_price( $value, array( 'currency' => $order->get_currency() ) );
		};
		printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( ManualRequestPage::url( (string) $order->get_order_number() ) ), esc_html__( 'Add return', 'zwrotka-returns-refunds-for-woocommerce' ) );
		foreach ( $requests as $request ) {
			$paid = $service->paid( $request );
			// Nothing is owed for a repair, a rejected or a cancelled request.
			$due = RequestType::REPAIR === $request->type() || in_array( $request->status(), RequestStatus::inactive(), true ) ? 0.0 : $service->due( $request );
			printf(
				'<p><a href="%s"><strong>%s</strong></a><br>%s %s',
				esc_url( (string) get_edit_post_link( $request->id() ) ),
				esc_html( $request->number() ),
				esc_html( RequestType::labels()[ $request->type() ] ?? $request->type() ),
				'· <strong>' . wp_kses_post( RequestStatus::badge( $request->status() ) ) . '</strong>'
			);
			$ship = \WebAsedi\Zwrotka\Carriers\InPostReturns::deduction( $request );
			if ( $ship > 0 ) {
				echo '<br>' . esc_html__( 'Return shipment deducted:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' <strong>-' . wp_kses_post( $price( $ship ) ) . '</strong>';
			}
			if ( $due > 0 ) {
				echo '<br>' . esc_html__( 'To refund:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' <strong>' . wp_kses_post( $price( $due ) ) . '</strong>';
				$options[ $request->id() ] = $request->number() . ' (' . wp_strip_all_tags( $price( $due ) ) . ')';
			}
			if ( $paid > 0 ) {
				echo '<br>' . esc_html__( 'Refunded:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' ' . wp_kses_post( $price( $paid ) );
			}
			echo '</p>';
		}//end foreach
		// Store-credit orders split every payout; that is only handled on the request page.
		if ( ! $options || WalletLedger::active_debit( $order->get_id() ) ) {
			return;
		}
		echo '<p class="description">' . esc_html__( 'Refunding the order? After "Refund" you can tick which request the money is for.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		echo '<template id="' . esc_attr( Prefix::css( 'order-link' ) ) . '"><div class="' . esc_attr( Prefix::css( 'order-link' ) ) . '" style="clear:both;text-align:right;padding:8px 0">';
		echo '<label><input type="checkbox"> ' . esc_html__( 'This refund is for the request:', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label> <select disabled>';
		foreach ( $options as $id => $label ) {
			printf( '<option value="%d">%s</option>', (int) $id, esc_html( $label ) );
		}
		echo '</select></div></template>';
		wp_enqueue_script( Prefix::css( 'order' ), WA_ZWROTKA_URL . 'assets/js/order.js', array( 'jquery' ), WA_ZWROTKA_VERSION, true );
		wp_localize_script(
			Prefix::css( 'order' ),
			'zwrotkaOrder',
			array(
				'template' => Prefix::css( 'order-link' ),
				'field'    => Prefix::hook( 'request' ),
			)
		);
	}

	/**
	 * The request picked in the refund panel of this AJAX refund, if it belongs to the order.
	 *
	 * @param int $order_id Order ID.
	 * @return Request|null
	 */
	private static function picked( int $order_id ): ?Request {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verified its refund nonce before creating the refund.
		if ( ! wp_doing_ajax() || 'woocommerce_refund_line_items' !== sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) ) || ! current_user_can( Prefix::capability() ) ) {
			return null;
		}
		$id = absint( $_POST[ Prefix::hook( 'request' ) ] ?? 0 );
		// phpcs:enable WordPress.Security.NonceVerification
		$request = $id ? ( new RequestRepository() )->find( $id ) : null;
		return $request && $request->order_id() === $order_id ? $request : null;
	}

	/**
	 * Fix the request's refund limit while the order still has the items to refund.
	 *
	 * @param \WC_Order_Refund $refund Unsaved refund.
	 */
	public static function before_refund( $refund ): void {
		$request = self::picked( (int) $refund->get_parent_id() );
		if ( $request ) {
			( new RefundService() )->cap( $request );
		}
	}

	/**
	 * Count the refund towards the picked request.
	 *
	 * @param int   $refund_id Refund ID.
	 * @param array $args      Arguments of wc_create_refund().
	 */
	public static function after_refund( $refund_id, $args ): void {
		$request = self::picked( (int) ( $args['order_id'] ?? 0 ) );
		$refund  = $request ? wc_get_order( $refund_id ) : false;
		if ( $refund instanceof \WC_Order_Refund ) {
			( new RefundService() )->attach( $request, $refund, ! empty( $args['restock_items'] ) && ! empty( $args['line_items'] ) );
		}
	}
}
