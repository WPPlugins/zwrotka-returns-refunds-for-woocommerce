<?php
/**
 * Withdrawal confirmation e-mail (durable medium, Directive 2023/2673).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Requests\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Always sent to the customer.
 */
final class WithdrawalConfirmation extends RequestEmail {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->setup(
			'withdrawal_confirmation',
			__( 'Withdrawal confirmation', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Sent to the customer after a withdrawal statement is submitted. It cannot be disabled.', 'zwrotka-returns-refunds-for-woocommerce' ),
			true
		);
	}

	/**
	 * Cannot be switched off.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return true;
	}

	/**
	 * No "enabled" setting.
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		unset( $this->form_fields['enabled'] );
	}

	/**
	 * Default editable body.
	 *
	 * @return string
	 */
	protected function default_body(): string {
		return __( "We confirm receiving your statement of withdrawal from the contract for order #{order_number} (request {request_number}). It was submitted electronically; keep this message as proof.\n\nYou can check the status of your request here: {status_link}", 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Confirmation of your withdrawal statement', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'We received your withdrawal statement', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Send.
	 *
	 * @param Request $request Request.
	 */
	public function trigger( Request $request ): void {
		$this->dispatch(
			$request,
			$request->customer_email(),
			array(
				'submitted' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $request->submitted_at()->getTimestamp() ) . ' (' . wp_timezone_string() . ')',
			)
		);
	}
}
