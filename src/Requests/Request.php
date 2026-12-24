<?php
/**
 * Request value object.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * A withdrawal / complaint / cancellation request. Persisted by RequestRepository.
 */
final class Request {

	/**
	 * Fields (see RequestRepository::FIELDS) plus id.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Constructor.
	 *
	 * @param array $data Normalized data.
	 */
	public function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Request ID (post ID).
	 *
	 * @return int
	 */
	public function id(): int {
		return (int) $this->data['id'];
	}

	/**
	 * Request number for people (stored; legacy requests fall back to #ID).
	 *
	 * @return string
	 */
	public function number(): string {
		$number = (string) ( $this->data['number'] ?? '' );
		return '' !== $number ? $number : '#' . $this->id();
	}

	/**
	 * Complaint basis: non_conformity|warranty ('' for other types).
	 *
	 * @return string
	 */
	public function basis(): string {
		return (string) ( $this->data['basis'] ?? '' );
	}

	/**
	 * Whether the customer asked for the delivery cost to be refunded.
	 *
	 * @return bool
	 */
	public function refund_shipping(): bool {
		return '1' === (string) ( $this->data['refund_shipping'] ?? '' );
	}

	/**
	 * Order ID.
	 *
	 * @return int
	 */
	public function order_id(): int {
		return (int) $this->data['order_id'];
	}

	/**
	 * Type key.
	 *
	 * @return string
	 */
	public function type(): string {
		return (string) $this->data['type'];
	}

	/**
	 * Logical status key.
	 *
	 * @return string
	 */
	public function status(): string {
		return (string) $this->data['status'];
	}

	/**
	 * Order item ID => quantity.
	 *
	 * @return array<int,int>
	 */
	public function items(): array {
		return (array) $this->data['items'];
	}

	/**
	 * Customer name.
	 *
	 * @return string
	 */
	public function customer_name(): string {
		return (string) $this->data['customer_name'];
	}

	/**
	 * Customer e-mail (lowercase).
	 *
	 * @return string
	 */
	public function customer_email(): string {
		return (string) $this->data['customer_email'];
	}

	/**
	 * Reason.
	 *
	 * @return string
	 */
	public function reason(): string {
		return (string) $this->data['reason'];
	}

	/**
	 * Customer comment.
	 *
	 * @return string
	 */
	public function comment(): string {
		return (string) $this->data['comment'];
	}

	/**
	 * Refund method.
	 *
	 * @return string
	 */
	public function refund_method(): string {
		return (string) $this->data['refund_method'];
	}

	/**
	 * Bank account for the refund.
	 *
	 * @return string
	 */
	public function bank_account(): string {
		return (string) $this->data['bank_account'];
	}

	/**
	 * Attachment IDs.
	 *
	 * @return int[]
	 */
	public function attachment_ids(): array {
		return (array) $this->data['attachment_ids'];
	}

	/**
	 * Withdrawal statement text.
	 *
	 * @return string
	 */
	public function statement(): string {
		return (string) $this->data['statement'];
	}

	/**
	 * Submission time (UTC).
	 *
	 * @return \DateTimeImmutable
	 */
	public function submitted_at(): \DateTimeImmutable {
		return ( new \DateTimeImmutable( '@' . (int) $this->data['submitted_at'] ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Formal rejection reason (late|excluded_art38|not_found for withdrawals).
	 *
	 * @return string
	 */
	public function rejection_reason(): string {
		return (string) $this->data['rejection_reason'];
	}

	/**
	 * Rejection text shown to the customer.
	 *
	 * @return string
	 */
	public function rejection_text(): string {
		return (string) $this->data['rejection_text'];
	}

	/**
	 * Return tracking number.
	 *
	 * @return string
	 */
	public function tracking_number(): string {
		return (string) $this->data['tracking_number'];
	}

	/**
	 * Form-builder answers: field id => text, list of texts, or attachment IDs.
	 *
	 * @return array
	 */
	public function fields(): array {
		return (array) ( $this->data['fields'] ?? array() );
	}

	/**
	 * Raw data for the repository.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Change a mutable field (status, tracking_number, rejection_reason, rejection_text, items); call RequestRepository::save() after.
	 *
	 * @param string       $field Field.
	 * @param string|array $value Value (items: item ID => quantity).
	 */
	public function set( string $field, $value ): void {
		if ( in_array( $field, array( 'status', 'tracking_number', 'rejection_reason', 'rejection_text', 'items' ), true ) ) {
			$this->data[ $field ] = $value;
		}
	}
}
