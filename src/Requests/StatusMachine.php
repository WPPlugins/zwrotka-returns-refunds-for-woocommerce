<?php
/**
 * Status transitions.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Compliance\EvidenceLog;
use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and applies status changes.
 */
final class StatusMachine {

	/**
	 * Repository.
	 *
	 * @var RequestRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $repository Repository.
	 */
	public function __construct( ?RequestRepository $repository = null ) {
		$this->repository = $repository ?? new RequestRepository();
	}

	/**
	 * Statuses that close a request (the guest status link then expires after 30 days).
	 */
	const CLOSING = array( RequestStatus::COMPLETED, RequestStatus::REJECTED, RequestStatus::CANCELLED );

	/**
	 * Move a request to a new status.
	 *
	 * @param Request $request Request.
	 * @param string  $to      Target status key.
	 * @param array   $context reason (late|excluded_art38|not_found) and text for rejections; author (customer|admin);
	 *                         reason customer_request and text when the shop cancels a withdrawal the customer revoked.
	 * @throws \InvalidArgumentException When the transition or its context is invalid.
	 * @throws \RuntimeException When the request cannot be saved.
	 */
	public function transition( Request $request, string $to, array $context = array() ): void {
		$from = $request->status();
		if ( ! in_array( $to, RequestStatus::allowed_transitions( $request->type() )[ $from ] ?? array(), true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Transition %s -> %s is not allowed.', esc_html( $from ), esc_html( $to ) ) );
		}
		$reason = isset( $context['reason'] ) ? sanitize_key( $context['reason'] ) : '';
		$text   = isset( $context['text'] ) ? sanitize_textarea_field( $context['text'] ) : '';
		if ( RequestStatus::REJECTED === $to && RequestType::WITHDRAWAL === $request->type()
			&& ( ! in_array( $reason, array( 'late', 'excluded_art38', 'not_found' ), true ) || '' === $text ) ) {
			throw new \InvalidArgumentException( 'Rejecting a withdrawal requires a formal reason and text.' );
		}
		$revoked = RequestStatus::CANCELLED === $to && RequestType::WITHDRAWAL === $request->type() && 'customer' !== ( $context['author'] ?? '' );
		if ( $revoked && ( 'customer_request' !== $reason || '' === $text ) ) {
			// Only the customer can take back a withdrawal; the shop can only record that they did (or formally reject).
			throw new \InvalidArgumentException( 'Cancelling a withdrawal requires the customer\'s request (reason customer_request) and a text.' );
		}
		$previous = array(
			'rejection_reason' => $request->rejection_reason(),
			'rejection_text'   => $request->rejection_text(),
		);
		if ( RequestStatus::REJECTED === $to ) {
			$request->set( 'rejection_reason', $reason );
			$request->set( 'rejection_text', $text );
		}
		$request->set( 'status', $to );
		try {
			$this->repository->save( $request );
		} catch ( \RuntimeException $e ) {
			// Keep the object in step with the stored state.
			$request->set( 'status', $from );
			$request->set( 'rejection_reason', $previous['rejection_reason'] );
			$request->set( 'rejection_text', $previous['rejection_text'] );
			throw $e;
		}

		if ( RequestStatus::CANCELLED === $to && 'customer' === ( $context['author'] ?? '' ) ) {
			update_post_meta( $request->id(), Prefix::meta( 'cancelled_by' ), 'customer' );
		}
		if ( $revoked ) {
			update_post_meta( $request->id(), Prefix::meta( 'cancelled_by' ), 'customer_request' );
			EvidenceLog::record( $request, 'withdrawal_revoked', array( 'text' => $text ) );
		}
		if ( in_array( $to, self::CLOSING, true ) ) {
			update_post_meta( $request->id(), Prefix::meta( 'closed_at' ), time() );
		}

		$order = wc_get_order( $request->order_id() );
		if ( $order ) {
			$labels = RequestStatus::labels();
			$order->add_order_note(
				sprintf(
					/* translators: 1: request number, 2: old status, 3: new status */
					__( 'Request %1$s: %2$s → %3$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
					$request->number(),
					$labels[ $from ] ?? $from,
					$labels[ $to ] ?? $to
				) . ( 'customer' === ( $context['author'] ?? '' ) ? ' ' . __( '(by the customer)', 'zwrotka-returns-refunds-for-woocommerce' ) : '' )
			);
		}

		/**
		 * Fires after a request changes status.
		 *
		 * @param Request $request Request.
		 * @param string  $from    Old status key.
		 * @param string  $to      New status key.
		 */
		do_action( Prefix::hook( 'request_status_changed' ), $request, $from, $to );
		do_action( Prefix::hook( 'request_status_' . $from . '_to_' . $to ), $request, $from, $to );
	}

	/**
	 * Accept part of a request: the accepted quantities stay on it (releasing the rest), the remainder is rejected with a reason.
	 *
	 * @param Request $request        Request.
	 * @param array   $accepted_items Item ID => accepted quantity (not above the requested one).
	 * @param string  $text           Explanation for the customer.
	 * @throws \InvalidArgumentException For withdrawals, nothing accepted, bad quantities or a status that cannot be accepted.
	 * @throws \Throwable Whatever a status listener throws (the items are restored first).
	 */
	public function partially_accept( Request $request, array $accepted_items, string $text ): void {
		$text = sanitize_textarea_field( $text );
		if ( RequestType::WITHDRAWAL === $request->type() ) {
			throw new \InvalidArgumentException( 'A withdrawal cannot be partially accepted.' );
		}
		$requested = $request->items();
		$accepted  = array();
		foreach ( $accepted_items as $item_id => $qty ) {
			if ( (int) $qty < 0 || (int) $qty > ( $requested[ (int) $item_id ] ?? 0 ) ) {
				throw new \InvalidArgumentException( 'Invalid accepted quantity.' );
			}
			if ( (int) $qty > 0 ) {
				$accepted[ (int) $item_id ] = (int) $qty;
			}
		}
		if ( ! $accepted ) {
			throw new \InvalidArgumentException( 'Nothing accepted; reject the request instead.' );
		}
		$rejected = array();
		foreach ( $requested as $item_id => $qty ) {
			if ( $qty > ( $accepted[ $item_id ] ?? 0 ) ) {
				$rejected[ $item_id ] = $qty - ( $accepted[ $item_id ] ?? 0 );
			}
		}
		if ( $rejected && '' === $text ) {
			throw new \InvalidArgumentException( 'Explain why the remaining items are rejected.' );
		}
		if ( ! in_array( RequestStatus::ACCEPTED, RequestStatus::allowed_transitions( $request->type() )[ $request->status() ] ?? array(), true ) ) {
			throw new \InvalidArgumentException( 'This request cannot be accepted in its current status.' );
		}
		$keys = array( 'requested_items', 'rejected_items', 'partial_text' );
		$old  = array();
		foreach ( $keys as $key ) {
			$old[ $key ] = get_post_meta( $request->id(), Prefix::meta( $key ), true );
		}
		// Written first so listeners of the status change (e-mails) see them.
		update_post_meta( $request->id(), Prefix::meta( 'requested_items' ), $requested );
		update_post_meta( $request->id(), Prefix::meta( 'rejected_items' ), $rejected );
		update_post_meta( $request->id(), Prefix::meta( 'partial_text' ), wp_slash( $text ) );
		$request->set( 'items', $accepted );
		try {
			$this->transition( $request, RequestStatus::ACCEPTED );
		} catch ( \Throwable $e ) {
			$request->set( 'items', $requested );
			foreach ( $keys as $key ) {
				'' === $old[ $key ] ? delete_post_meta( $request->id(), Prefix::meta( $key ) ) : update_post_meta( $request->id(), Prefix::meta( $key ), wp_slash( $old[ $key ] ) );
			}
			throw $e;
		}
		if ( '' !== $text ) {
			( new MessageRepository() )->add( $request->id(), 'shop', $text );
		}
	}
}
