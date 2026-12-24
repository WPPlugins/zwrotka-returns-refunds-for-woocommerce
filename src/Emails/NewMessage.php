<?php
/**
 * New message e-mail.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Requests\RequestRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Customer message goes to the shop, shop message goes to the customer, internal notes go nowhere.
 */
final class NewMessage extends RequestEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->setup(
			'new_message',
			__( 'New message', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Sent to the shop for customer messages and to the customer for shop replies.', 'zwrotka-returns-refunds-for-woocommerce' ),
			false
		);
	}

	/**
	 * Default editable body.
	 *
	 * @return string
	 */
	protected function default_body(): string {
		return __( 'New message about request {request_number} (order #{order_number}):', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: New message about a request', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'New message', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Hooked to message_added.
	 *
	 * @param int    $comment_id  Message ID.
	 * @param int    $request_id  Request ID.
	 * @param string $author_type customer|shop|internal.
	 * @param string $text        Text.
	 */
	public function trigger( int $comment_id, int $request_id, string $author_type, string $text ): void {
		$request = ( new RequestRepository() )->find( $request_id );
		if ( ! $request || ! in_array( $author_type, array( 'customer', 'shop' ), true ) ) {
			return;
		}
		$to_customer          = 'shop' === $author_type;
		$this->customer_email = $to_customer;
		$this->dispatch(
			$request,
			$to_customer ? $request->customer_email() : $this->admin_recipient(),
			array(
				'message'  => $text,
				'edit_url' => admin_url( 'post.php?post=' . $request->id() . '&action=edit' ),
			)
		);
	}
}
