<?php
/**
 * Status change e-mail to the customer.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Customer is told about every status change except the initial registration.
 */
final class RequestStatusChanged extends RequestEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->setup(
			'status_changed',
			__( 'Request status changed', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Sent to the customer when the status of a request changes.', 'zwrotka-returns-refunds-for-woocommerce' ),
			true
		);
	}

	/**
	 * Default editable body.
	 *
	 * @return string
	 */
	protected function default_body(): string {
		return __( "The status of request {request_number} (order #{order_number}) is now: {status}.\n\nDetails: {status_link}", 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'The status of your request has changed', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Request status update', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Send.
	 *
	 * @param Request $request Request.
	 * @param string  $from    Old status.
	 * @param string  $to      New status.
	 */
	public function trigger( Request $request, string $from, string $to ): void {
		// Creation is covered by the withdrawal confirmation; a custom status may be silent.
		if ( RequestStatus::REGISTERED === $to || ! RequestStatus::notifies( $to ) ) {
			return;
		}
		$labels = RequestStatus::labels();
		$this->dispatch( $request, $request->customer_email(), array( 'status_label' => $labels[ $to ] ?? $to ) );
	}
}
