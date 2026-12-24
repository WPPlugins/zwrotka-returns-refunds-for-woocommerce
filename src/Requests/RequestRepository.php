<?php
/**
 * Request persistence.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Privacy\Privacy;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Stores requests as CPT posts with meta; links them from the order (HPOS-safe).
 */
final class RequestRepository {

	/**
	 * Meta-backed fields and their defaults.
	 */
	const FIELDS = array(
		'order_id'         => 0,
		'type'             => '',
		'items'            => array(),
		'customer_name'    => '',
		'customer_email'   => '',
		'reason'           => '',
		'comment'          => '',
		'refund_method'    => '',
		'bank_account'     => '',
		'attachment_ids'   => array(),
		'statement'        => '',
		'submitted_at'     => 0,
		'rejection_reason' => '',
		'rejection_text'   => '',
		'tracking_number'  => '',
		'fields'           => array(),
		'basis'            => '',
		'refund_shipping'  => '',
		'number'           => '',
	);

	/**
	 * Hook the available quantity filter.
	 */
	public static function register(): void {
		add_filter( Prefix::hook( 'available_qty' ), array( __CLASS__, 'subtract_active' ), 10, 2 );
	}

	/**
	 * Subtract quantities held by active requests of the item's order. Units a request already refunded through its own
	 * WooCommerce refunds are subtracted by WooCommerce, so the request only holds the rest.
	 *
	 * @param int                    $qty  Quantity.
	 * @param \WC_Order_Item_Product $item Item.
	 * @return int
	 */
	public static function subtract_active( $qty, $item ): int {
		$qty = (int) $qty;
		foreach ( ( new self() )->for_order( (int) $item->get_order_id() ) as $request ) {
			if ( ! in_array( $request->status(), RequestStatus::inactive(), true ) ) {
				$held = (int) ( $request->items()[ $item->get_id() ] ?? 0 );
				$qty -= $held > 0 ? max( 0, $held - self::refunded_qty( $request, $item->get_id() ) ) : 0;
			}
		}
		return $qty;
	}

	/**
	 * Units of an item refunded by the request's own refunds (refund_ids meta).
	 *
	 * @param Request $request Request.
	 * @param int     $item_id Order item ID.
	 * @return int
	 */
	private static function refunded_qty( Request $request, int $item_id ): int {
		$qty = 0;
		foreach ( array_filter( (array) get_post_meta( $request->id(), Prefix::meta( 'refund_ids' ), true ) ) as $id ) {
			$refund = wc_get_order( (int) $id );
			if ( ! $refund instanceof \WC_Order_Refund ) {
				continue;
			}
			foreach ( $refund->get_items() as $line ) {
				if ( (int) $line->get_meta( '_refunded_item_id' ) === $item_id ) {
					$qty += abs( (int) $line->get_quantity() );
				}
			}
		}
		return $qty;
	}

	/**
	 * Create a request. Withdrawals start as registered, the rest as new (complaints may auto-accept).
	 *
	 * @param array $data Fields from FIELDS (order_id and type required).
	 * @return Request
	 * @throws \InvalidArgumentException On a missing order or unknown type.
	 * @throws \RuntimeException When the post cannot be inserted.
	 */
	public function create( array $data ): Request {
		$data = $this->normalize( $data );
		if ( $data['order_id'] < 1 || ! in_array( $data['type'], RequestType::all(), true ) ) {
			throw new \InvalidArgumentException( 'A request needs an order and a known type.' );
		}
		$status = RequestType::WITHDRAWAL === $data['type'] ? RequestStatus::REGISTERED : RequestStatus::NEW;
		/**
		 * Filters whether a new complaint is accepted immediately.
		 *
		 * @param bool  $accept Setting value.
		 * @param array $data   Request data.
		 */
		if ( RequestType::COMPLAINT === $data['type'] && apply_filters( Prefix::hook( 'auto_accept' ), (bool) Options::get( 'auto_accept_complaints' ), $data ) ) {
			$status = RequestStatus::ACCEPTED;
		}
		$data['submitted_at'] = $data['submitted_at'] ? $data['submitted_at'] : time();
		$data['number']       = '';
		$id                   = wp_insert_post(
			array(
				'post_type'     => RequestPostType::POST_TYPE,
				'post_status'   => RequestStatus::to_post_status( $status ),
				'post_title'    => '#',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $data['submitted_at'] ),
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $data['submitted_at'] ) ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( esc_html( $id->get_error_message() ) );
		}
		$data['number'] = RequestNumber::generate( (int) $id, $data['submitted_at'] );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => $data['number'],
			)
		);
		$request = new Request(
			array_merge(
				$data,
				array(
					'id'     => $id,
					'status' => $status,
				)
			)
		);
		$this->save( $request );

		$order = wc_get_order( $data['order_id'] );
		if ( $order ) {
			$ids   = array_filter( (array) $order->get_meta( Prefix::meta( 'request_ids' ) ) );
			$ids[] = $id;
			$order->update_meta_data( Prefix::meta( 'request_ids' ), array_values( array_unique( array_map( 'intval', $ids ) ) ) );
			$order->save();
		}
		/**
		 * Fires after a request is created.
		 *
		 * @param Request $request Request.
		 */
		do_action( Prefix::hook( 'request_created' ), $request );
		return $request;
	}

	/**
	 * Find by ID.
	 *
	 * @param int $id Request ID.
	 * @return Request|null
	 */
	public function find( int $id ): ?Request {
		$post = get_post( $id );
		if ( ! $post || RequestPostType::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$data = array(
			'id'     => $post->ID,
			'status' => RequestStatus::from_post_status( $post->post_status ),
		);
		foreach ( self::FIELDS as $field => $default ) {
			$value          = get_post_meta( $post->ID, Prefix::meta( $field ), true );
			$data[ $field ] = '' === $value && is_array( $default ) ? $default : $value;
		}
		return new Request( $data );
	}

	/**
	 * Requests of an order, newest first.
	 *
	 * @param int $order_id Order ID.
	 * @return Request[]
	 */
	public function for_order( int $order_id ): array {
		return $this->query( 'order_id', $order_id );
	}

	/**
	 * Requests of a customer e-mail, newest first.
	 *
	 * @param string $email    E-mail.
	 * @param int    $per_page Page size, -1 for all.
	 * @param int    $page     Page (1-based).
	 * @return Request[]
	 */
	public function for_email( string $email, int $per_page = -1, int $page = 1 ): array {
		return $this->query( 'customer_email', strtolower( sanitize_email( $email ) ), $per_page, $page );
	}

	/**
	 * GDPR erasure of the personal fields (the request itself stays). Attachment files are deleted by the caller.
	 *
	 * @param Request  $request Request.
	 * @param string[] $needles Personal strings blanked inside the withdrawal statement.
	 */
	public function anonymize( Request $request, array $needles = array() ): void {
		$id = $request->id();
		if ( $needles && '' !== $request->statement() ) {
			update_post_meta( $id, Prefix::meta( 'statement' ), wp_slash( Privacy::redact( $request->statement(), $needles ) ) );
		}
		update_post_meta( $id, Prefix::meta( 'customer_email' ), wp_privacy_anonymize_data( 'email', $request->customer_email() ) );
		foreach ( array( 'customer_name', 'bank_account', 'comment' ) as $field ) {
			if ( '' !== (string) $request->to_array()[ $field ] ) {
				update_post_meta( $id, Prefix::meta( $field ), wp_privacy_anonymize_data( 'text', '' ) );
			}
		}
		// Form-builder answers (phone, address, ...): texts go, attachment IDs are removed by the caller.
		$fields = array();
		foreach ( $request->fields() as $key => $value ) {
			$fields[ $key ] = is_array( $value ) ? array() : wp_privacy_anonymize_data( 'text', '' );
		}
		update_post_meta( $id, Prefix::meta( 'fields' ), wp_slash( $fields ) );
		update_post_meta( $id, Prefix::meta( 'attachment_ids' ), array() );
	}

	/**
	 * Persist changes (status and all fields).
	 *
	 * @param Request $request Request.
	 * @throws \RuntimeException When the post cannot be updated.
	 */
	public function save( Request $request ): void {
		$data    = $request->to_array();
		$updated = wp_update_post(
			array(
				'ID'          => $request->id(),
				'post_status' => RequestStatus::to_post_status( $request->status() ),
			),
			true
		);
		if ( is_wp_error( $updated ) || ! $updated ) {
			throw new \RuntimeException( 'The request could not be saved.' );
		}
		foreach ( self::FIELDS as $field => $default ) {
			// The API unslashes its input.
			update_post_meta( $request->id(), Prefix::meta( $field ), wp_slash( $data[ $field ] ) );
		}
	}

	/**
	 * A request of the same order, type and e-mail submitted within the last N seconds (double-click guard).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $type     Type.
	 * @param string $email    E-mail.
	 * @param int    $seconds  Window.
	 * @return Request|null
	 */
	public function find_recent_duplicate( int $order_id, string $type, string $email, int $seconds = 60 ): ?Request {
		$email = strtolower( sanitize_email( $email ) );
		foreach ( $this->for_order( $order_id ) as $request ) {
			if ( $request->type() === $type && $request->customer_email() === $email
				&& time() - $request->submitted_at()->getTimestamp() <= $seconds ) {
				return $request;
			}
		}
		return null;
	}

	/**
	 * Requests by a meta field.
	 *
	 * @param string $field Field.
	 * @param mixed  $value    Value.
	 * @param int    $per_page Page size, -1 for all.
	 * @param int    $page     Page (1-based).
	 * @return Request[]
	 */
	private function query( string $field, $value, int $per_page = -1, int $page = 1 ): array {
		$ids = get_posts(
			array(
				'post_type'      => RequestPostType::POST_TYPE,
				'post_status'    => RequestStatus::post_statuses(),
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'meta_key'       => Prefix::meta( $field ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return array_values( array_filter( array_map( array( $this, 'find' ), $ids ) ) );
	}

	/**
	 * Sanitize incoming data.
	 *
	 * @param array $data Raw data.
	 * @return array
	 */
	private function normalize( array $data ): array {
		$data  = array_merge( self::FIELDS, array_intersect_key( $data, self::FIELDS ) );
		$items = array();
		foreach ( (array) $data['items'] as $item_id => $qty ) {
			if ( (int) $qty > 0 ) {
				$items[ (int) $item_id ] = (int) $qty;
			}
		}
		$data['items']           = $items;
		$data['order_id']        = (int) $data['order_id'];
		$data['submitted_at']    = (int) $data['submitted_at'];
		$data['attachment_ids']  = array_values( array_map( 'intval', (array) $data['attachment_ids'] ) );
		$data['fields']          = $this->clean_fields( (array) $data['fields'] );
		$data['refund_shipping'] = ! empty( $data['refund_shipping'] ) ? '1' : '';
		$data['customer_email']  = strtolower( sanitize_email( $data['customer_email'] ) );
		foreach ( array( 'type', 'customer_name', 'reason', 'refund_method', 'bank_account', 'tracking_number', 'rejection_reason' ) as $field ) {
			$data[ $field ] = sanitize_text_field( $data[ $field ] );
		}
		foreach ( array( 'comment', 'statement', 'rejection_text' ) as $field ) {
			$data[ $field ] = sanitize_textarea_field( $data[ $field ] );
		}
		$data['basis'] = RequestType::COMPLAINT === $data['type'] ? ( 'warranty' === $data['basis'] ? 'warranty' : 'non_conformity' ) : '';
		return $data;
	}

	/**
	 * Form-builder answers: field id => text, list of texts, or attachment IDs.
	 *
	 * @param array $fields Raw answers.
	 * @return array
	 */
	private function clean_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $id => $value ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id ) {
				continue;
			}
			$out[ $id ] = is_array( $value )
				? array_values(
					array_map(
						static function ( $v ) {
							return is_int( $v ) ? $v : sanitize_text_field( (string) $v );
						},
						$value
					)
				)
				: sanitize_textarea_field( (string) $value );
		}
		return $out;
	}
}
