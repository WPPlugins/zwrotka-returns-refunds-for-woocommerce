<?php
/**
 * Front-end form submission (lookup, review, confirm).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Forms\FieldValidator;
use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Withdrawal\WithdrawalService;

defined( 'ABSPATH' ) || exit;

/**
 * Steps: lookup (guest finds the order), review (summary, nothing stored), confirm (calls WithdrawalService::submit).
 * Nonce and access are checked on every step; posted data is never trusted.
 */
final class FormHandler {

	const RESULT_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . Prefix::hook( 'submit' ), array( __CLASS__, 'dispatch' ) );
		add_action( 'admin_post_nopriv_' . Prefix::hook( 'submit' ), array( __CLASS__, 'dispatch' ) );
	}

	/**
	 * Callback for admin-post: handle, store the result, redirect (PRG).
	 */
	public static function dispatch(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, Prefix::hook( 'submit' ) ) ) {
			$result = ( new self() )->error( 'nonce', __( 'The form has expired. Please reload the page and try again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		} else {
			// Individual fields are sanitized in handle() and FieldValidator.
			$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$extra = array();
			foreach ( FormConfig::active_fields( sanitize_key( (string) ( $post['type'] ?? 'withdrawal' ) ), true ) as $field ) {
				if ( 'upload' === $field['type'] && 'attachments' !== $field['id'] ) {
					$extra[ $field['id'] ] = self::files( 'zfile_' . $field['id'] );
				}
			}
			$result = ( new self() )->handle( $post, self::files(), $extra );
		}
		$url = wp_get_referer();
		$url = $url ? $url : home_url( '/' );
		wp_safe_redirect( add_query_arg( Prefix::css( 'result' ), self::store_result( $result ), remove_query_arg( Prefix::css( 'result' ), $url ) ) );
		exit;
	}

	/**
	 * Uploaded files of one input as a flat list.
	 *
	 * @param string $key Input name.
	 * @return array
	 */
	private static function files( string $key = 'attachments' ): array {
		$out = array();
		$raw = $_FILES[ $key ] ?? array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( array( 'name', 'type', 'tmp_name', 'error', 'size' ) as $field ) {
			if ( ! is_array( $raw[ $field ] ?? null ) ) {
				return array();
			}
		}
		foreach ( $raw['name'] as $i => $name ) {
			if ( ! is_string( $name ) || '' === $name || ! isset( $raw['type'][ $i ], $raw['tmp_name'][ $i ], $raw['error'][ $i ], $raw['size'][ $i ] ) ) {
				continue;
			}
			$out[] = array(
				'name'     => $name,
				'type'     => $raw['type'][ $i ],
				'tmp_name' => $raw['tmp_name'][ $i ],
				'error'    => $raw['error'][ $i ],
				'size'     => $raw['size'][ $i ],
			);
		}
		return $out;
	}

	/**
	 * Keep a result for the redirected page.
	 *
	 * @param array $result Result.
	 * @return string Random ID.
	 */
	public static function store_result( array $result ): string {
		$id = wp_generate_password( 20, false );
		set_transient( Prefix::hook( 'result_' . $id ), $result, self::RESULT_TTL );
		return $id;
	}

	/**
	 * Fetch a stored result.
	 *
	 * @param string $id ID from store_result().
	 * @return array|null
	 */
	public static function fetch_result( string $id ): ?array {
		$result = get_transient( Prefix::hook( 'result_' . sanitize_key( $id ) ) );
		return is_array( $result ) ? $result : null;
	}

	/**
	 * Error result.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param array  $extra   Extra keys.
	 * @return array
	 */
	private function error( string $code, string $message, array $extra = array() ): array {
		return array_merge(
			array(
				'status'  => 'error',
				'code'    => $code,
				'message' => $message,
			),
			$extra
		);
	}

	/**
	 * Process a submission.
	 *
	 * @param array $post        Unslashed POST data.
	 * @param array $files       Flat list of $_FILES-style entries (the "attachments" upload field).
	 * @param array $field_files Field id => flat list of entries, for other upload fields.
	 * @return array status (error|lookup_ok|summary|success) plus details.
	 */
	public function handle( array $post, array $files = array(), array $field_files = array() ): array {
		if ( ! wp_verify_nonce( sanitize_text_field( (string) ( $post['_wpnonce'] ?? '' ) ), Prefix::hook( 'submit' ) ) ) {
			return $this->error( 'nonce', __( 'The form has expired. Please reload the page and try again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$step = sanitize_key( (string) ( $post['step'] ?? 'review' ) );
		if ( 'lookup' === $step ) {
			return $this->lookup( $post );
		}
		$order = wc_get_order( absint( $post['order_id'] ?? 0 ) );
		if ( ! $order instanceof \WC_Order || ! ( new GuestAccess() )->can_access( $order ) ) {
			return $this->error( 'access', __( 'We could not verify access to this order. Please look it up again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$type = sanitize_key( (string) ( $post['type'] ?? 'withdrawal' ) );
		$zf   = isset( $post['zf'][ $type ] ) && is_array( $post['zf'][ $type ] ) ? $post['zf'][ $type ] : array();
		$base = array(
			'order_id' => $order->get_id(),
			'type'     => $type,
			'data'     => $this->collect( $post, $zf ),
		);
		$base = array_merge( $base, $this->valid_refs( $post, FormConfig::active_fields( $type, true ) ) );
		return 'confirm' === $step ? $this->confirm( $order, $type, $zf, $base ) : $this->review( $order, $zf, $files, $field_files, $base );
	}

	/**
	 * Guest lookup by number and e-mail.
	 *
	 * @param array $post Post.
	 * @return array
	 */
	private function lookup( array $post ): array {
		$access = new GuestAccess();
		$email  = sanitize_email( (string) ( $post['customer_email'] ?? '' ) );
		$number = sanitize_text_field( (string) ( $post['order_number'] ?? '' ) );
		if ( $access->is_limited( $email, $number ) ) {
			return $this->error( 'rate_limited', __( 'Too many attempts, try again in 15 minutes.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$order = $access->find_order( $number, $email );
		if ( ! $order ) {
			return $access->is_limited( $email, $number )
				? $this->error( 'rate_limited', __( 'Too many attempts, try again in 15 minutes.', 'zwrotka-returns-refunds-for-woocommerce' ) )
				: $this->error( 'not_found', __( 'We could not find an order with these details.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$access->grant( $order );
		return array(
			'status'   => 'lookup_ok',
			'order_id' => $order->get_id(),
		);
	}

	/**
	 * Sanitized form input.
	 *
	 * @param array $post Post.
	 * @param array $zf   Form-builder input of the chosen type (field id => value).
	 * @return array
	 */
	private function collect( array $post, array $zf ): array {
		$items = array();
		foreach ( (array) ( $post['items'] ?? array() ) as $item_id => $qty ) {
			if ( absint( $qty ) > 0 ) {
				// The checkbox posts everything bought; the quantity list narrows it.
				$chosen                      = absint( $post['qty'][ $item_id ] ?? 0 );
				$items[ absint( $item_id ) ] = $chosen ? $chosen : absint( $qty );
			}
		}
		return array(
			'customer_name'   => sanitize_text_field( (string) ( $post['customer_name'] ?? '' ) ),
			'customer_email'  => sanitize_email( (string) ( $post['customer_email'] ?? '' ) ),
			'items'           => $items,
			'reason'          => sanitize_text_field( (string) ( is_scalar( $zf['reason'] ?? null ) ? $zf['reason'] : ( $post['reason'] ?? '' ) ) ),
			'comment'         => sanitize_textarea_field( (string) ( is_scalar( $zf['comment'] ?? null ) ? $zf['comment'] : ( $post['comment'] ?? '' ) ) ),
			'fields'          => array(),
			'refund_method'   => sanitize_key( (string) ( $post['refund_method'] ?? '' ) ),
			'bank_account'    => sanitize_text_field( (string) ( $post['bank_account'] ?? '' ) ),
			'basis'           => 'warranty' === ( $post['basis'] ?? '' ) ? 'warranty' : 'non_conformity',
			'refund_shipping' => ! empty( $post['refund_shipping'] ) ? '1' : '',
		);
	}

	/**
	 * Still-valid upload references posted back, limited per upload field.
	 *
	 * @param array $post   Post.
	 * @param array $fields Active fields of the type.
	 * @return array refs (the "attachments" field) and field_refs (other upload fields: id => refs).
	 */
	private function valid_refs( array $post, array $fields ): array {
		$out = array(
			'refs'       => array(),
			'field_refs' => array(),
		);
		foreach ( $fields as $field ) {
			if ( 'upload' !== $field['type'] ) {
				continue;
			}
			$posted = 'attachments' === $field['id'] ? ( $post['attachment_refs'] ?? array() ) : ( $post['zf_refs'][ $field['id'] ] ?? array() );
			$refs   = array();
			foreach ( array_slice( (array) $posted, 0, (int) $field['max_files'] ) as $ref ) {
				$ref = is_string( $ref ) ? sanitize_text_field( $ref ) : '';
				if ( UploadHandler::claimable( $ref ) ) {
					$refs[] = $ref;
				}
			}
			if ( 'attachments' === $field['id'] ) {
				$out['refs'] = $refs;
			} else {
				$out['field_refs'][ $field['id'] ] = $refs;
			}
		}
		return $out;
	}

	/**
	 * Attachment IDs of upload references.
	 *
	 * @param string[] $refs References.
	 * @return int[]
	 */
	private static function ref_ids( array $refs ): array {
		return array_map( 'intval', array_map( 'strtok', $refs, array_fill( 0, count( $refs ), '.' ) ) );
	}

	/**
	 * Validate the form-builder fields; the sanitized values land in the base data.
	 *
	 * @param string $type Type.
	 * @param array  $zf   Posted field values.
	 * @param array  $base Result base.
	 * @return array Base on success, error result (with field_errors) otherwise.
	 */
	private function validated( string $type, array $zf, array $base ): array {
		$fields = FormConfig::active_fields( $type, true );
		$input  = $zf;
		// The summary round-trips the core fields as top-level inputs; collect() already merged them.
		foreach ( array( 'reason', 'comment' ) as $core ) {
			if ( ! isset( $input[ $core ] ) ) {
				$input[ $core ] = $base['data'][ $core ] ?? '';
			}
		}
		foreach ( $fields as $field ) {
			if ( 'upload' === $field['type'] ) {
				$input[ $field['id'] ] = self::ref_ids( 'attachments' === $field['id'] ? $base['refs'] : (array) ( $base['field_refs'][ $field['id'] ] ?? array() ) );
			}
		}
		$values = FieldValidator::validate( $fields, $input, $type );
		$clean  = is_wp_error( $values ) ? FieldValidator::sanitize( $fields, $input ) : $values;
		foreach ( array( 'reason', 'comment' ) as $core ) {
			if ( isset( $clean[ $core ] ) ) {
				$base['data'][ $core ] = (string) $clean[ $core ];
			}
		}
		$base['data']['fields'] = array_diff_key( $clean, FormConfig::RESERVED );
		if ( is_wp_error( $values ) ) {
			return $this->error( 'fields', $values->get_error_message(), array_merge( $base, array( 'field_errors' => (array) $values->get_error_data() ) ) );
		}
		// A number typed for another refund method is not needed, so it is not kept.
		if ( ! in_array( $base['data']['refund_method'], array( '', 'bank_transfer' ), true ) ) {
			$base['data']['bank_account'] = '';
		} elseif ( '' !== $base['data']['bank_account'] && ! WithdrawalService::valid_bank_account( $base['data']['bank_account'] ) ) {
			$message = __( 'Please enter a valid bank account number.', 'zwrotka-returns-refunds-for-woocommerce' );
			return $this->error( 'fields', $message, array_merge( $base, array( 'field_errors' => array( 'bank_account' => $message ) ) ) );
		}
		return $base;
	}

	/**
	 * Step 1: upload files and build the summary. Nothing is registered yet.
	 *
	 * @param \WC_Order $order       Order.
	 * @param array     $zf          Posted field values.
	 * @param array     $files       Files of the "attachments" field.
	 * @param array     $field_files Files of other upload fields (id => files).
	 * @param array     $base        Result base.
	 * @return array
	 */
	private function review( \WC_Order $order, array $zf, array $files, array $field_files, array $base ): array {
		( new GuestAccess() )->renew( $order );
		$type = $base['type'];
		foreach ( FormConfig::active_fields( $type, true ) as $field ) {
			if ( 'upload' !== $field['type'] ) {
				continue;
			}
			$own        = 'attachments' === $field['id'] ? $files : (array) ( $field_files[ $field['id'] ] ?? array() );
			$withdrawal = RequestType::WITHDRAWAL === $type;
			if ( $withdrawal ) {
				// Art. 11a: upload problems never block a withdrawal; surplus files are dropped.
				$own = array_slice( $own, 0, (int) $field['max_files'] );
			}
			if ( count( $own ) > (int) $field['max_files'] ) {
				/* translators: %d: number of files */
				return $this->error( 'upload_count', sprintf( __( 'You can attach up to %d files.', 'zwrotka-returns-refunds-for-woocommerce' ), (int) $field['max_files'] ), $base );
			}
			foreach ( $own as $file ) {
				$id = ( new UploadHandler() )->store( $file, 0 );
				if ( is_wp_error( $id ) ) {
					if ( $withdrawal ) {
						continue;
					}
					return $this->error( $id->get_error_code(), $id->get_error_message(), $base );
				}
				if ( 'attachments' === $field['id'] ) {
					$base['refs'][] = UploadHandler::ref( $id );
				} else {
					$base['field_refs'][ $field['id'] ][] = UploadHandler::ref( $id );
				}
			}
		}//end foreach
		$base = $this->validated( $type, $zf, $base );
		if ( 'error' === ( $base['status'] ?? '' ) ) {
			return $base;
		}
		$lines = array();
		$own   = $order->get_items();
		// Only this order's lines; posted IDs are not trusted.
		foreach ( $base['data']['items'] as $item_id => $qty ) {
			$item = $own[ $item_id ] ?? null;
			if ( $item ) {
				$lines[] = $item->get_name() . ' × ' . $qty;
			}
		}
		return array_merge(
			$base,
			array(
				'status' => 'summary',
				'lines'  => $lines,
			)
		);
	}

	/**
	 * Step 2: validate again and register the request through the service.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  Type.
	 * @param array     $zf    Posted field values.
	 * @param array     $base  Result base.
	 * @return array
	 */
	private function confirm( \WC_Order $order, string $type, array $zf, array $base ): array {
		$base = $this->validated( $type, $zf, $base );
		if ( 'error' === ( $base['status'] ?? '' ) ) {
			return $base;
		}
		$refs = $base['refs'];
		foreach ( $base['field_refs'] as $field_refs ) {
			$refs = array_merge( $refs, $field_refs );
		}
		$ids     = array_values( array_unique( self::ref_ids( $refs ) ) );
		$request = ( new WithdrawalService() )->submit( $order, $type, array_merge( $base['data'], array( 'attachment_ids' => $ids ) ) );
		if ( is_wp_error( $request ) ) {
			return $this->error( (string) $request->get_error_code(), $request->get_error_message(), $base );
		}
		UploadHandler::claim( $ids, $request->id() );
		return array(
			'status'     => 'success',
			'type'       => $type,
			'order_id'   => $order->get_id(),
			'request_id' => $request->id(),
		);
	}
}
