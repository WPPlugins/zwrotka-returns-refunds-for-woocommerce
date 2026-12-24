<?php
/**
 * New request e-mail to the shop.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Requests\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notification.
 */
final class AdminNewRequest extends RequestEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->setup(
			'admin_new_request',
			__( 'New request (admin)', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Sent to the shop when a customer submits a request.', 'zwrotka-returns-refunds-for-woocommerce' ),
			false
		);
	}

	/**
	 * Default editable body.
	 *
	 * @return string
	 */
	protected function default_body(): string {
		return __( 'New request {request_number} for order #{order_number} from {customer_name}.', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: New return request', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'New return request', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Send.
	 *
	 * @param Request $request Request.
	 */
	public function trigger( Request $request ): void {
		$this->dispatch( $request, $this->admin_recipient(), array( 'edit_url' => admin_url( 'post.php?post=' . $request->id() . '&action=edit' ) ) );
	}
}
