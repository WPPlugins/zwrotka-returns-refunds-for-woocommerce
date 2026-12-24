<?php
/**
 * "Add return": a request that came by e-mail, phone or in person, entered by the shop.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Eligibility\EligibilityChecker;
use WebAsedi\Zwrotka\Frontend\FormRenderer;
use WebAsedi\Zwrotka\Frontend\GuestAccess;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Withdrawal\WithdrawalService;

defined( 'ABSPATH' ) || exit;

/**
 * Two steps: find the order, then fill in what the customer sent.
 */
final class ManualRequestPage {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 10 );
		add_action( 'admin_post_' . Prefix::hook( 'manual_request' ), array( __CLASS__, 'handle' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu(): void {
		add_submenu_page( Prefix::DASH, __( 'Add return', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Add return', 'zwrotka-returns-refunds-for-woocommerce' ), Prefix::capability(), Prefix::css( 'add' ), array( __CLASS__, 'render' ) );
	}

	/**
	 * Page address, optionally for an order.
	 *
	 * @param string $number Order number.
	 * @return string
	 */
	public static function url( string $number = '' ): string {
		return admin_url( 'admin.php?page=' . Prefix::css( 'add' ) . ( '' === $number ? '' : '&number=' . rawurlencode( $number ) ) );
	}

	/**
	 * Where the statement can come from.
	 *
	 * @return array<string,string>
	 */
	public static function channels(): array {
		return array(
			'email'  => __( 'E-mail', 'zwrotka-returns-refunds-for-woocommerce' ),
			'phone'  => __( 'Phone', 'zwrotka-returns-refunds-for-woocommerce' ),
			'person' => __( 'In person', 'zwrotka-returns-refunds-for-woocommerce' ),
			'other'  => __( 'Other', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * The page.
	 */
	public static function render(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			return;
		}
		$number = isset( $_GET['number'] ) ? sanitize_text_field( wp_unslash( $_GET['number'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.
		$order  = '' === $number ? null : ( new GuestAccess() )->by_number( $number );
		echo '<div class="wrap"><h1>' . esc_html__( 'Add return', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h1>';
		$error = get_transient( self::error_key() );
		if ( $error ) {
			delete_transient( self::error_key() );
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'For a return or complaint the customer sent by e-mail, phone or in person.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( Prefix::css( 'add' ) ) . '">';
		echo '<p><label>' . esc_html__( 'Order number', 'zwrotka-returns-refunds-for-woocommerce' ) . ' <input type="text" name="number" value="' . esc_attr( $number ) . '" required></label> ';
		echo '<button class="button">' . esc_html__( 'Find order', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button></p></form>';
		if ( $order instanceof \WC_Order ) {
			self::form( $order );
		} elseif ( '' !== $number ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There is no order with this number.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * Step 2.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function form( \WC_Order $order ): void {
		$checker = new EligibilityChecker();
		$name    = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$created = $order->get_date_created();
		printf(
			'<h2><a href="%s">#%s</a> · %s · %s</h2>',
			esc_url( $order->get_edit_order_url() ),
			esc_html( $order->get_order_number() ),
			esc_html( $name ),
			esc_html( $created ? wp_date( (string) get_option( 'date_format' ), $created->getTimestamp() ) : '' )
		);
		if ( ! $checker->check_order( $order, RequestType::WITHDRAWAL )->eligible ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Under your rules it is too late today (or this order does not allow it) for a withdrawal. You can still record it: check when the customer sent it.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
		}
		$left = 0;
		foreach ( $order->get_items() as $item ) {
			$left += $checker->available_qty( $item );
		}
		if ( $left < 1 ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Nothing is left to return: every item is already in a request or refunded.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			foreach ( ( new RequestRepository() )->for_order( $order->get_id() ) as $request ) {
				printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'post.php?action=edit&post=' . $request->id() ) ), esc_html( $request->number() ) );
			}
			echo '</div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Prefix::hook( 'manual_request' ) ) . '"><input type="hidden" name="order_id" value="' . (int) $order->get_id() . '">';
		wp_nonce_field( Prefix::hook( 'manual_request_' . $order->get_id() ) );

		echo '<table class="widefat striped" style="max-width:760px"><thead><tr><th>' . esc_html__( 'Product', 'zwrotka-returns-refunds-for-woocommerce' ) . '</th><th>' . esc_html__( 'Available', 'zwrotka-returns-refunds-for-woocommerce' ) . '</th><th>' . esc_html__( 'Quantity', 'zwrotka-returns-refunds-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $order->get_items() as $item_id => $item ) {
			$free = $checker->available_qty( $item );
			printf( '<tr><td>%s</td><td>%d</td><td><input type="number" class="small-text" name="items[%d]" value="0" min="0" max="%d"%s></td></tr>', esc_html( $item->get_name() ), (int) $free, (int) $item_id, (int) $free, $free > 0 ? '' : ' disabled' );
		}
		echo '</tbody></table><table class="form-table" style="max-width:760px">';

		$labels = ( new FormRenderer() )->type_labels();
		$types  = array_values( array_unique( array_merge( array( RequestType::WITHDRAWAL ), (array) Options::get( 'enabled_types' ) ) ) );
		self::row( __( 'Type', 'zwrotka-returns-refunds-for-woocommerce' ), self::select( 'type', array_intersect_key( $labels, array_flip( $types ) ) ) );
		self::row( __( 'Received on', 'zwrotka-returns-refunds-for-woocommerce' ), '<input type="date" name="received" value="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" max="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" required><p class="description">' . esc_html__( 'The day the customer sent it. The legal deadlines count from this day.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>' );
		self::row( __( 'Received by', 'zwrotka-returns-refunds-for-woocommerce' ), self::select( 'channel', self::channels() ) );
		self::row( __( 'Customer name', 'zwrotka-returns-refunds-for-woocommerce' ), '<input type="text" class="regular-text" name="name" value="' . esc_attr( $name ) . '" required>' );
		self::row( __( 'Customer e-mail', 'zwrotka-returns-refunds-for-woocommerce' ), '<input type="email" class="regular-text" name="email" value="' . esc_attr( $order->get_billing_email() ) . '" required>' );
		self::row( __( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' ), '<input type="text" class="regular-text" name="reason">' );
		self::row( __( 'Comment or message text', 'zwrotka-returns-refunds-for-woocommerce' ), '<textarea name="comment" rows="4" class="large-text"></textarea>' );
		$methods = array_intersect_key(
			array(
				'original'      => __( 'Original payment method', 'zwrotka-returns-refunds-for-woocommerce' ),
				'bank_transfer' => __( 'Bank transfer', 'zwrotka-returns-refunds-for-woocommerce' ),
				'coupon'        => __( 'Store coupon', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
			array_flip( array_merge( array( 'original' ), (array) Options::get( 'refund_methods' ) ) )
		);
		self::row( __( 'Refund method', 'zwrotka-returns-refunds-for-woocommerce' ), self::select( 'refund_method', $methods ) );
		self::row( __( 'Bank account', 'zwrotka-returns-refunds-for-woocommerce' ), '<input type="text" class="regular-text" name="bank_account">' );
		self::row( __( 'Confirmation', 'zwrotka-returns-refunds-for-woocommerce' ), '<label><input type="checkbox" name="confirm" value="1" checked> ' . esc_html__( 'E-mail the customer a confirmation (withdrawals only)', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label>' );
		echo '</table><p><button class="button button-primary">' . esc_html__( 'Add return', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button></p></form>';
	}

	/**
	 * One row.
	 *
	 * @param string $label Label.
	 * @param string $html  Escaped control.
	 */
	private static function row( string $label, string $html ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the caller.
	}

	/**
	 * Select.
	 *
	 * @param string $name    Name.
	 * @param array  $options Value => label.
	 * @return string
	 */
	private static function select( string $name, array $options ): string {
		$html = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	/**
	 * Where a failed save leaves its message.
	 *
	 * @return string
	 */
	private static function error_key(): string {
		return Prefix::hook( 'manual_error_' . get_current_user_id() );
	}

	/**
	 * Save.
	 */
	public static function handle(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked below.
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'manual_request_' . $order_id ) );
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		$text   = static function ( string $key ): string {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		};
		$result = ( new WithdrawalService() )->record(
			$order,
			sanitize_key( $text( 'type' ) ),
			array(
				'items'          => isset( $_POST['items'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['items'] ) ) : array(),
				'customer_name'  => $text( 'name' ),
				'customer_email' => sanitize_email( $text( 'email' ) ),
				'reason'         => $text( 'reason' ),
				'comment'        => isset( $_POST['comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['comment'] ) ) : '',
				'refund_method'  => sanitize_key( $text( 'refund_method' ) ),
				'bank_account'   => $text( 'bank_account' ),
				'received'       => $text( 'received' ),
				'channel'        => sanitize_key( $text( 'channel' ) ),
				'confirm'        => ! empty( $_POST['confirm'] ),
			)
		);
		if ( is_wp_error( $result ) ) {
			set_transient( self::error_key(), $result->get_error_message(), MINUTE_IN_SECONDS );
			wp_safe_redirect( self::url( (string) $order->get_order_number() ) );
			exit;
		}
		wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $result->id() ) );
		exit;
	}
}
