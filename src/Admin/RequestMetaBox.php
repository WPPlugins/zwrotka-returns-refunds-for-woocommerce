<?php
/**
 * Request detail screen (meta boxes on post.php).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Compliance\AbuseSignal;
use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Compliance\EvidenceLog;
use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Frontend\FormRenderer;
use WebAsedi\Zwrotka\Frontend\ReturnSlip;
use WebAsedi\Zwrotka\Frontend\UploadHandler;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\MessageRepository;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only data plus action forms. The action forms are printed in the footer and the controls point at them with the
 * form attribute, because meta boxes sit inside the post form and forms cannot nest.
 */
final class RequestMetaBox {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . RequestPostType::POST_TYPE, array( __CLASS__, 'add' ) );
		add_action( 'admin_footer', array( __CLASS__, 'footer_forms' ) );
	}

	/**
	 * Replace the default boxes.
	 */
	public static function add(): void {
		$type = RequestPostType::POST_TYPE;
		remove_meta_box( 'submitdiv', $type, 'side' );
		add_meta_box( Prefix::css( 'details' ), __( 'Request details', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_details' ), $type, 'normal', 'high' );
		add_meta_box( Prefix::css( 'messages' ), __( 'Messages', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_messages' ), $type, 'normal', 'default' );
		add_meta_box( Prefix::css( 'status' ), __( 'Status', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_status' ), $type, 'side', 'high' );
		add_meta_box( Prefix::css( 'partial' ), __( 'Partial approval', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_partial' ), $type, 'side', 'default' );
		add_meta_box( Prefix::css( 'exchange' ), __( 'Replacement order', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_exchange' ), $type, 'side', 'default' );
		add_meta_box( Prefix::css( 'refund' ), __( 'Refund', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_refund' ), $type, 'side', 'default' );
	}

	/**
	 * HTML id of an action form.
	 *
	 * @param string $name Action name.
	 * @return string
	 */
	private static function form_id( string $name ): string {
		return Prefix::css( 'form-' . $name );
	}

	/**
	 * Empty action forms with their hidden fields (printed outside the post form).
	 */
	public static function footer_forms(): void {
		$screen = get_current_screen();
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || RequestPostType::POST_TYPE !== $screen->post_type || ! $post ) {
			return;
		}
		foreach ( AdminActions::ACTIONS as $name ) {
			printf( '<form id="%s" method="post" action="%s"><input type="hidden" name="request_id" value="%d">', esc_attr( self::form_id( $name ) ), esc_url( admin_url( 'admin-post.php' ) ), (int) $post->ID );
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( AdminActions::action( $name ) ) );
			wp_nonce_field( Prefix::hook( $name . '_' . $post->ID ), '_wpnonce_' . $name );
			echo '</form>';
		}
	}

	/**
	 * Request for the screen's post.
	 *
	 * @param \WP_Post $post Post.
	 * @return Request|null
	 */
	private static function request( $post ): ?Request {
		return ( new RequestRepository() )->find( (int) $post->ID );
	}

	/**
	 * Formal rejection reasons of a withdrawal.
	 *
	 * @return array<string,string>
	 */
	private static function rejection_reasons(): array {
		return array(
			'late'           => __( 'Withdrawal submitted after the deadline', 'zwrotka-returns-refunds-for-woocommerce' ),
			'excluded_art38' => __( 'Goods excluded from withdrawal (Art. 38 of the Consumer Rights Act)', 'zwrotka-returns-refunds-for-woocommerce' ),
			'not_found'      => __( 'Order or purchase not found', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * Label of a complaint basis.
	 *
	 * @param string $basis Basis key.
	 * @return string
	 */
	public static function basis_label( string $basis ): string {
		return 'warranty' === $basis ? __( 'Warranty', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Statutory non-conformity', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Details box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_details( $post ): void {
		$request = self::request( $post );
		if ( ! $request ) {
			return;
		}
		$order  = wc_get_order( $request->order_id() );
		$status = RequestStatus::badge( $request->status() );
		$rows   = array(
			__( 'Number', 'zwrotka-returns-refunds-for-woocommerce' )    => esc_html( $request->number() ),
			__( 'Type', 'zwrotka-returns-refunds-for-woocommerce' )      => esc_html( RequestType::labels()[ $request->type() ] ?? $request->type() ),
			__( 'Status', 'zwrotka-returns-refunds-for-woocommerce' )    => $status,
			__( 'Submitted', 'zwrotka-returns-refunds-for-woocommerce' ) => esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $request->submitted_at()->getTimestamp() ) ),
			__( 'Order', 'zwrotka-returns-refunds-for-woocommerce' )     => $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '&mdash;',
			__( 'Customer', 'zwrotka-returns-refunds-for-woocommerce' )  => esc_html( $request->customer_name() . ' <' . $request->customer_email() . '>' ),
			__( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' )    => esc_html( $request->reason() ),
		);
		if ( '' !== $request->basis() ) {
			$rows[ __( 'Complaint basis', 'zwrotka-returns-refunds-for-woocommerce' ) ] = esc_html( self::basis_label( $request->basis() ) );
		}
		if ( $request->refund_shipping() ) {
			$rows[ __( 'Delivery cost', 'zwrotka-returns-refunds-for-woocommerce' ) ] = esc_html__( 'The customer asked for a refund of the delivery cost', 'zwrotka-returns-refunds-for-woocommerce' );
		}
		$due = DeadlineGuard::due_at( $request );
		if ( null !== $due ) {
			$label          = RequestType::COMPLAINT === $request->type() ? __( 'Response deadline', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Refund deadline', 'zwrotka-returns-refunds-for-woocommerce' );
			$rows[ $label ] = esc_html( wp_date( get_option( 'date_format' ), $due ) ) . ( $due < time() ? ' <strong style="color:#b32d2e">' . esc_html__( '(overdue)', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong>' : '' );
		} elseif ( DeadlineGuard::closed_without_full_refund( $request ) ) {
			$rows[ __( 'Refund deadline', 'zwrotka-returns-refunds-for-woocommerce' ) ] = '<strong style="color:#b32d2e">' . esc_html__( 'Closed without full refund', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong>';
		} elseif ( DeadlineGuard::is_withheld( $request ) ) {
			$rows[ __( 'Refund deadline', 'zwrotka-returns-refunds-for-woocommerce' ) ] = esc_html__( 'Withheld until the goods are received or sent back', 'zwrotka-returns-refunds-for-woocommerce' );
		}
		$badge = AbuseSignal::request_badge( $request );
		if ( '' !== $badge ) {
			$rows[ __( 'Customer history', 'zwrotka-returns-refunds-for-woocommerce' ) ] = '<strong style="color:#996800">' . esc_html( $badge ) . '</strong>';
		}
		$rows[ __( 'Evidence log', 'zwrotka-returns-refunds-for-woocommerce' ) ] = '<a href="' . esc_url( EvidenceLog::print_url( $request ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open printable view', 'zwrotka-returns-refunds-for-woocommerce' ) . '</a>';
		$rows[ __( 'Return slip', 'zwrotka-returns-refunds-for-woocommerce' ) ]  = '<a href="' . esc_url( ReturnSlip::url( $request, false ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open printable slip', 'zwrotka-returns-refunds-for-woocommerce' ) . '</a>';
		if ( '' !== $request->refund_method() ) {
			$rows[ __( 'Refund method', 'zwrotka-returns-refunds-for-woocommerce' ) ] = esc_html( FormRenderer::refund_labels()[ $request->refund_method() ] ?? $request->refund_method() );
		}
		if ( '' !== $request->bank_account() ) {
			$rows[ __( 'Bank account', 'zwrotka-returns-refunds-for-woocommerce' ) ] = esc_html( $request->bank_account() );
		}
		if ( '' !== $request->rejection_reason() ) {
			$rows[ __( 'Rejection', 'zwrotka-returns-refunds-for-woocommerce' ) ] = esc_html( ( self::rejection_reasons()[ $request->rejection_reason() ] ?? $request->rejection_reason() ) . ' — ' . $request->rejection_text() );
		}
		echo '<table class="form-table" role="presentation">';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $value . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- values escaped above.
		}
		echo '</table>';

		echo '<h4>' . esc_html__( 'Items', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h4><ul>';
		foreach ( $request->items() as $item_id => $qty ) {
			$item = $order ? $order->get_item( (int) $item_id ) : null;
			echo '<li>' . esc_html( ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . $qty ) . '</li>';
		}
		echo '</ul>';

		if ( '' !== $request->comment() ) {
			echo '<h4>' . esc_html__( 'Customer comment', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h4><p>' . nl2br( esc_html( $request->comment() ) ) . '</p>';
		}
		self::render_fields( $request );
		if ( '' !== $request->statement() ) {
			echo '<h4>' . esc_html__( 'Withdrawal statement', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h4><blockquote>' . nl2br( esc_html( $request->statement() ) ) . '</blockquote>';
		}
		if ( $request->attachment_ids() ) {
			echo '<h4>' . esc_html__( 'Attachments', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h4><ul>';
			foreach ( $request->attachment_ids() as $attachment_id ) {
				$name = get_the_title( $attachment_id );
				echo '<li><a href="' . esc_url( UploadHandler::download_url( $attachment_id ) ) . '">' . esc_html( '' !== $name ? $name : '#' . $attachment_id ) . '</a></li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Answers to the form-builder fields: label and value (uploads as download links).
	 *
	 * @param Request $request Request.
	 */
	private static function render_fields( Request $request ): void {
		if ( ! $request->fields() ) {
			return;
		}
		$labels = array();
		foreach ( FormConfig::for_type( $request->type() )['fields'] as $field ) {
			$labels[ $field['id'] ] = $field;
		}
		echo '<h4>' . esc_html__( 'Additional information', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h4><table class="form-table" role="presentation">';
		foreach ( $request->fields() as $id => $value ) {
			$field = $labels[ $id ] ?? array(
				'label' => (string) $id,
				'type'  => 'text',
			);
			if ( 'upload' === $field['type'] ) {
				$links = array();
				foreach ( (array) $value as $attachment_id ) {
					$name    = get_the_title( (int) $attachment_id );
					$links[] = '<a href="' . esc_url( UploadHandler::download_url( (int) $attachment_id ) ) . '">' . esc_html( '' !== $name ? $name : '#' . (int) $attachment_id ) . '</a>';
				}
				$html = implode( ', ', $links );
			} elseif ( in_array( $field['type'], array( 'checkbox', 'consent' ), true ) ) {
				$html = esc_html( '1' === $value ? __( 'Yes', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'No', 'zwrotka-returns-refunds-for-woocommerce' ) );
			} else {
				$html = nl2br( esc_html( implode( ', ', (array) $value ) ) );
			}
			echo '<tr><th scope="row">' . esc_html( $field['label'] ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		echo '</table>';
	}

	/**
	 * Messages box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_messages( $post ): void {
		$labels = array(
			'customer' => __( 'Customer', 'zwrotka-returns-refunds-for-woocommerce' ),
			'shop'     => __( 'Shop', 'zwrotka-returns-refunds-for-woocommerce' ),
			'internal' => __( 'Internal note', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		foreach ( ( new MessageRepository() )->list( (int) $post->ID, true ) as $message ) {
			printf(
				'<div style="margin:0 0 1em;padding:.5em .75em;border-left:4px solid %s;background:#f6f7f7"><strong>%s</strong> <em>%s</em><br>%s</div>',
				'internal' === $message['author_type'] ? '#dba617' : '#2271b1',
				esc_html( $labels[ $message['author_type'] ] ?? $message['author_type'] ),
				esc_html( get_date_from_gmt( $message['date_gmt'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ),
				nl2br( esc_html( $message['text'] ) ) // phpcs:ignore WordPress.Security.EscapeOutput -- nl2br of escaped text.
			);
		}
		$form = esc_attr( self::form_id( 'message' ) );
		echo '<textarea name="message_text" rows="4" class="widefat" form="' . $form . '"></textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p><label><input type="checkbox" name="message_internal" value="1" form="' . $form . '"> ' . esc_html__( 'Internal note (not sent to the customer)', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<button type="submit" class="button button-primary" form="' . $form . '">' . esc_html__( 'Save message', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Status box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_status( $post ): void {
		$request = self::request( $post );
		if ( ! $request ) {
			return;
		}
		$labels  = RequestStatus::labels();
		$targets = RequestStatus::allowed_transitions( $request->type() )[ $request->status() ] ?? array();
		echo '<p><strong>' . RequestStatus::badge( $request->status() ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge().
		if ( ! $targets ) {
			echo '<p>' . esc_html__( 'No further status changes are possible.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			return;
		}
		$form = esc_attr( self::form_id( 'status' ) );
		echo '<p><select name="status_to" class="widefat" form="' . $form . '">'; // phpcs:ignore WordPress.Security.EscapeOutput
		foreach ( $targets as $key ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $labels[ $key ] ?? $key ) . '</option>';
		}
		echo '</select></p>';
		if ( RequestType::WITHDRAWAL === $request->type() && in_array( RequestStatus::REJECTED, $targets, true ) ) {
			echo '<p><em>' . esc_html__( 'Rejecting a withdrawal requires a formal reason and an explanation for the customer.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</em></p>';
			echo '<p><select name="rejection_reason" class="widefat" form="' . $form . '"><option value="">' . esc_html__( 'Rejection reason…', 'zwrotka-returns-refunds-for-woocommerce' ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput
			foreach ( self::rejection_reasons() as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
			}
			echo '</select></p><p><textarea name="rejection_text" rows="3" class="widefat" form="' . $form . '" placeholder="' . esc_attr__( 'Explanation for the customer', 'zwrotka-returns-refunds-for-woocommerce' ) . '"></textarea></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( RequestType::WITHDRAWAL === $request->type() && in_array( RequestStatus::CANCELLED, $targets, true ) ) {
			echo '<p><em>' . esc_html__( 'A withdrawal can only be cancelled when the customer revoked it (for example by phone or e-mail).', 'zwrotka-returns-refunds-for-woocommerce' ) . '</em></p>';
			echo '<p><label><input type="checkbox" name="cancel_reason" value="customer_request" form="' . $form . '"> ' . esc_html__( 'The customer revoked the withdrawal', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<p><textarea name="cancel_text" rows="3" class="widefat" form="' . $form . '" placeholder="' . esc_attr__( 'How and when the customer revoked it', 'zwrotka-returns-refunds-for-woocommerce' ) . '"></textarea></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<button type="submit" class="button button-primary" form="' . $form . '">' . esc_html__( 'Change status', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Partial approval box: accepted quantity per item and the reason for the rest.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_partial( $post ): void {
		$request = self::request( $post );
		$order   = $request ? wc_get_order( $request->order_id() ) : false;
		if ( ! $request || ! $order || RequestType::WITHDRAWAL === $request->type()
			|| ! in_array( RequestStatus::ACCEPTED, RequestStatus::allowed_transitions( $request->type() )[ $request->status() ] ?? array(), true ) ) {
			echo '<p>' . esc_html__( 'Not available for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			return;
		}
		$form = esc_attr( self::form_id( 'partial' ) );
		foreach ( $request->items() as $item_id => $qty ) {
			$item = $order->get_item( (int) $item_id );
			printf(
				'<p><label>%s (max %d)<br><input type="number" min="0" max="%d" name="accept[%d]" value="%d" class="small-text" form="%s"></label></p>',
				esc_html( $item ? $item->get_name() : '#' . $item_id ),
				(int) $qty,
				(int) $qty,
				(int) $item_id,
				(int) $qty,
				$form // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			);
		}
		echo '<p><textarea name="partial_text" rows="3" class="widefat" form="' . $form . '" placeholder="' . esc_attr__( 'Why the rest is rejected', 'zwrotka-returns-refunds-for-woocommerce' ) . '"></textarea></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<button type="submit" class="button" form="' . $form . '">' . esc_html__( 'Accept partially', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Replacement order box (exchange requests): product, variation and quantity per returned item.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_exchange( $post ): void {
		$request = self::request( $post );
		$order   = $request ? wc_get_order( $request->order_id() ) : false;
		if ( ! $request || ! $order || RequestType::EXCHANGE !== $request->type() ) {
			echo '<p>' . esc_html__( 'Only for exchange requests.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			return;
		}
		$existing = (int) get_post_meta( $request->id(), Prefix::meta( 'replacement_order' ), true );
		$new      = $existing ? wc_get_order( $existing ) : false;
		if ( $new ) {
			echo '<p><a href="' . esc_url( $new->get_edit_order_url() ) . '">#' . esc_html( $new->get_order_number() ) . '</a></p>';
			return;
		}
		$form = esc_attr( self::form_id( 'exchange' ) );
		foreach ( $request->items() as $item_id => $qty ) {
			$item = $order->get_item( (int) $item_id );
			echo '<p><strong>' . esc_html( ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . $qty ) . '</strong><br>';
			foreach ( array(
				'product'   => __( 'Product ID', 'zwrotka-returns-refunds-for-woocommerce' ),
				'variation' => __( 'Variation ID (optional)', 'zwrotka-returns-refunds-for-woocommerce' ),
				'qty'       => __( 'Quantity', 'zwrotka-returns-refunds-for-woocommerce' ),
			) as $field => $label ) {
				printf(
					'<label>%s <input type="number" min="%d" name="repl[%d][%s]" value="%s" class="small-text" form="%s"></label><br>',
					esc_html( $label ),
					'qty' === $field ? 1 : 0,
					(int) $item_id,
					esc_attr( $field ),
					'qty' === $field ? (int) $qty : '',
					$form // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
				);
			}
			echo '</p>';
		}
		echo '<p><label><input type="checkbox" name="via_gateway" value="1" form="' . $form . '"> ' . esc_html__( 'Refund any difference via payment gateway', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		printf( '<button type="submit" name="do_exchange" value="1" class="button" form="%s">%s</button>', $form, esc_html__( 'Create replacement order', 'zwrotka-returns-refunds-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Refund / coupon box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_refund( $post ): void {
		$request = self::request( $post );
		$order   = $request ? wc_get_order( $request->order_id() ) : false;
		if ( ! $request || ! $order ) {
			return;
		}
		$service = new RefundService();
		$cap     = get_post_meta( $request->id(), Prefix::meta( 'refund_cap' ), true );
		$gateway = wc_get_payment_gateway_by_order( $order );
		$can_gw  = $gateway && $gateway->supports( 'refunds' );
		$refund  = esc_attr( self::form_id( 'refund' ) );
		$coupon  = (int) get_post_meta( $request->id(), Prefix::meta( 'coupon_id' ), true );
		$price   = static function ( $value ) use ( $order ) {
			return wp_kses_post( wc_price( (float) $value, array( 'currency' => $order->get_currency() ) ) );
		};

		echo '<p>' . esc_html__( 'Already paid out:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' ' . $price( $service->paid( $request ) ) . '<br>'; // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses_post above.
		if ( '' !== $cap ) {
			echo esc_html__( 'Limit for this request:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' ' . $price( $cap ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</p>';
		$share = $service->wallet_share( $request );
		if ( $share > 0 ) {
			// The store-credit part goes back to the wallet with the first payout; amount 0 returns only that part.
			echo '<p>' . esc_html__( 'Paid with store credit (returned to the wallet with the refund; refund 0 to return only this part):', 'zwrotka-returns-refunds-for-woocommerce' ) . ' ' . $price( $share ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( $coupon ) {
			echo '<p>' . esc_html__( 'Coupon issued:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' <code>' . esc_html( ( new \WC_Coupon( $coupon ) )->get_code() ) . '</code></p>';
		}
		$amount  = esc_attr( wc_format_decimal( $service->suggested_amount( $request ) ) );
		$symbol  = html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ), ENT_QUOTES, 'UTF-8' );
		$ask     = array(
			/* translators: %s: amount with currency */
			'refund' => __( 'Refund %s to the customer? This cannot be undone.', 'zwrotka-returns-refunds-for-woocommerce' ),
			/* translators: %s: amount with currency */
			'coupon' => __( 'Issue a coupon worth %s? This cannot be undone.', 'zwrotka-returns-refunds-for-woocommerce' ),
			/* translators: %s: amount with currency */
			'wallet' => __( 'Add %s to the customer\'s store credit? This cannot be undone.', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		$buttons = array(
			'refund' => __( 'Refund', 'zwrotka-returns-refunds-for-woocommerce' ),
			'coupon' => __( 'Issue coupon', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		if ( $order->get_customer_id() ) {
			$buttons['wallet'] = __( 'Refund to store credit', 'zwrotka-returns-refunds-for-woocommerce' );
		}
		foreach ( $buttons as $name => $label ) {
			$form  = esc_attr( self::form_id( $name ) );
			$field = esc_attr( Prefix::css( 'amount-' . $name ) );
			echo '<hr>';
			printf(
				'<p><label>%s<br><input type="text" inputmode="decimal" id="%s" name="amount" class="widefat" value="%s" form="%s"></label></p>',
				esc_html__( 'Amount', 'zwrotka-returns-refunds-for-woocommerce' ),
				$field, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
				$amount, // phpcs:ignore WordPress.Security.EscapeOutput
				$form // phpcs:ignore WordPress.Security.EscapeOutput
			);
			if ( 'refund' === $name ) {
				printf(
					'<p><label><input type="checkbox" name="via_gateway" value="1" form="%s"%s> %s</label></p>',
					$form, // phpcs:ignore WordPress.Security.EscapeOutput
					$can_gw ? '' : ' disabled', // phpcs:ignore WordPress.Security.EscapeOutput
					esc_html__( 'Refund via payment gateway', 'zwrotka-returns-refunds-for-woocommerce' )
				);
				if ( ! $can_gw ) {
					echo '<p class="description">' . esc_html__( 'The payment method of this order does not support automatic refunds.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
				}
			}
			// The first submit control is a disabled no-op, so Enter in a field submits nothing; only the real button sends do_<action>.
			printf( '<button type="submit" name="noop" value="1" form="%s" hidden disabled></button>', $form ); // phpcs:ignore WordPress.Security.EscapeOutput
			printf(
				'<button type="submit" name="do_%s" value="1" class="button%s" form="%s" onclick="return confirm(%s.replace(\'%%s\', document.getElementById(\'%s\').value + \' %s\'))">%s</button>',
				esc_attr( $name ),
				'refund' === $name ? ' button-primary' : '',
				$form, // phpcs:ignore WordPress.Security.EscapeOutput
				esc_attr( wp_json_encode( $ask[ $name ] ) ),
				$field, // phpcs:ignore WordPress.Security.EscapeOutput
				esc_js( $symbol ),
				esc_html( $label )
			);
		}//end foreach
	}
}
