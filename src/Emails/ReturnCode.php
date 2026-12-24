<?php
/**
 * The carrier's return code or label, when no other e-mail carries it.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Requests\Request;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer.
 */
final class ReturnCode extends RequestEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->setup(
			'return_code',
			__( 'Return code', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Sent to the customer with the InPost return code or label.', 'zwrotka-returns-refunds-for-woocommerce' ),
			true
		);
	}

	/**
	 * Default editable body.
	 *
	 * @return string
	 */
	protected function default_body(): string {
		return __( 'You can now send the goods back for request {request_number} (order #{order_number}).', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Your return code', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Send the goods back', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Send.
	 *
	 * @param Request $request Request.
	 */
	public function trigger( Request $request ): void {
		$this->dispatch( $request, $request->customer_email() );
	}
}
