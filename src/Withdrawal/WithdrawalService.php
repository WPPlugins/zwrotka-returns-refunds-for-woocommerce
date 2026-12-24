<?php
/**
 * Submission of withdrawals and other requests.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Withdrawal;

use WebAsedi\Zwrotka\Compliance\EvidenceLog;
use WebAsedi\Zwrotka\Admin\ManualRequestPage;
use WebAsedi\Zwrotka\Eligibility\EligibilityChecker;
use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Support\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and stores a request. A withdrawal (Directive 2023/2673, art. 11a) needs only name and e-mail.
 */
final class WithdrawalService {

	/**
	 * Cancel the order once a cancellation request is accepted.
	 */
	public static function register(): void {
		add_action( Prefix::hook( 'request_status_changed' ), array( __CLASS__, 'on_status_changed' ), 10, 3 );
	}

	/**
	 * Status listener.
	 *
	 * @param Request $request Request.
	 * @param string  $from    Old status.
	 * @param string  $to      New status.
	 */
	public static function on_status_changed( Request $request, string $from, string $to ): void {
		unset( $from );
		if ( RequestStatus::ACCEPTED !== $to || RequestType::CANCELLATION !== $request->type() ) {
			return;
		}
		$order = wc_get_order( $request->order_id() );
		if ( ! $order || 'cancelled' === $order->get_status() ) {
			return;
		}
		if ( in_array( $order->get_status(), (array) Options::get( 'cancellation_statuses' ), true ) ) {
			/* translators: %s: request number */
			$order->update_status( 'cancelled', sprintf( __( 'Cancelled after request %s was accepted.', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ) );
		} else {
			/* translators: %s: request number */
			$order->add_order_note( sprintf( __( 'Request %s was accepted but the order could no longer be cancelled automatically. Please handle it manually.', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ) );
		}
	}

	/**
	 * Submit a request.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  Request type.
	 * @param array     $data  customer_name, customer_email, items, reason, comment, refund_method, bank_account, attachment_ids, tracking_number, fields (form-builder answers), basis (complaints: non_conformity|warranty), refund_shipping (customer asks for the delivery cost back).
	 * @return Request|\WP_Error
	 */
	public function submit( \WC_Order $order, string $type, array $data ) {
		if ( ! in_array( $type, RequestType::all(), true )
			|| ( RequestType::WITHDRAWAL !== $type && ! in_array( $type, (array) Options::get( 'enabled_types' ), true ) ) ) {
			return new \WP_Error( 'invalid_type', __( 'This request type is not available.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$name  = sanitize_text_field( (string) ( $data['customer_name'] ?? '' ) );
		$email = sanitize_email( (string) ( $data['customer_email'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'name_required', __( 'Please enter your name.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Please enter a valid e-mail address.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$requested = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $item_id => $qty ) {
			if ( (int) $qty > 0 ) {
				$requested[ (int) $item_id ] = (int) $qty;
			}
		}
		if ( ! empty( $data['items'] ) && ! $requested ) {
			return new \WP_Error( 'invalid_items', __( 'Select valid items to return.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		ksort( $requested );
		$hash    = md5( wp_json_encode( $requested ) );
		$created = false;
		$request = Lock::with(
			'submit:' . $order->get_id(),
			function () use ( $order, $type, $data, $name, $email, $requested, $hash, &$created ) {
				return $this->create_locked( $order, $type, $data, $name, $email, $requested, $hash, $created );
			}
		);
		if ( $created && RequestType::WITHDRAWAL === $type ) {
			/**
			 * Fires once per new withdrawal; sends the durable-medium confirmation.
			 *
			 * @param Request $request Request.
			 */
			do_action( Prefix::hook( 'withdrawal_confirmed' ), $request );
		}
		return $request;
	}

	/**
	 * A request the shop enters for a customer who wrote, called or came in. Deadlines and exclusions do not block it
	 * (the shop decides about the request afterwards); the quantities still do.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  Request type.
	 * @param array     $data  items (item ID => quantity), customer_name, customer_email, reason, comment, refund_method, bank_account, received (Y-m-d), channel, confirm (e-mail the confirmation of a withdrawal).
	 * @return Request|\WP_Error
	 */
	public function record( \WC_Order $order, string $type, array $data ) {
		if ( ! in_array( $type, RequestType::all(), true ) ) {
			return new \WP_Error( 'invalid_type', __( 'This request type is not available.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$name  = sanitize_text_field( (string) ( $data['customer_name'] ?? '' ) );
		$email = sanitize_email( (string) ( $data['customer_email'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'name_required', __( 'Please enter your name.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Please enter a valid e-mail address.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$bank = preg_replace( '/[\s-]+/', '', strtoupper( (string) ( $data['bank_account'] ?? '' ) ) );
		if ( '' !== $bank && ! self::valid_bank_account( $bank ) ) {
			return new \WP_Error( 'invalid_iban', __( 'Please enter a valid bank account number.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$now      = time();
		$received = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', ( $data['received'] ?? '' ) . ' 12:00', wp_timezone() );
		$received = $received ? min( $received->getTimestamp(), $now ) : $now;
		// Today keeps the real time; an earlier day is taken at noon.
		$submitted = wp_date( 'Y-m-d', $received ) === wp_date( 'Y-m-d', $now ) ? $now : $received;
		$channel   = sanitize_key( (string) ( $data['channel'] ?? 'other' ) );

		$request = Lock::with(
			'submit:' . $order->get_id(),
			function () use ( $order, $type, $data, $name, $email, $bank, $submitted, $channel ) {
				$checker = new EligibilityChecker();
				$items   = array();
				foreach ( (array) ( $data['items'] ?? array() ) as $item_id => $qty ) {
					if ( (int) $qty < 1 ) {
						continue;
					}
					$item = $order->get_item( (int) $item_id );
					if ( ! $item instanceof \WC_Order_Item_Product || (int) $qty > $checker->available_qty( $item ) ) {
						return new \WP_Error( 'invalid_items', __( 'The quantity exceeds what is still available.', 'zwrotka-returns-refunds-for-woocommerce' ) );
					}
					$items[ (int) $item_id ] = (int) $qty;
				}
				if ( ! $items ) {
					return new \WP_Error( 'invalid_items', __( 'Select valid items to return.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				// The shop knows about it already.
				$quiet = 'woocommerce_email_enabled_' . Prefix::UNDERSCORE . 'admin_new_request';
				add_filter( $quiet, '__return_false' );
				$request = ( new RequestRepository() )->create(
					array(
						'order_id'       => $order->get_id(),
						'type'           => $type,
						'items'          => $items,
						'customer_name'  => $name,
						'customer_email' => $email,
						'reason'         => (string) ( $data['reason'] ?? '' ),
						'comment'        => (string) ( $data['comment'] ?? '' ),
						'refund_method'  => $this->refund_method( $order, (string) ( $data['refund_method'] ?? '' ) ),
						'bank_account'   => $bank,
						'basis'          => 'non_conformity',
						'statement'      => RequestType::WITHDRAWAL === $type ? $this->received_statement( $order, $items, $name, $submitted, $channel ) : '',
						'submitted_at'   => $submitted,
					)
				);
				remove_filter( $quiet, '__return_false' );
				EvidenceLog::record(
					$request,
					'entered_manually',
					array(
						'channel'  => $channel,
						'received' => wp_date( 'Y-m-d', $submitted ),
					)
				);
				/* translators: %s: request number */
				$order->add_order_note( sprintf( __( 'Request %s added by the shop.', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ), 0, true );
				return $request;
			}
		);
		if ( $request instanceof Request && RequestType::WITHDRAWAL === $type && ! empty( $data['confirm'] ) ) {
			do_action( Prefix::hook( 'withdrawal_confirmed' ), $request );
		}
		return $request;
	}

	/**
	 * Statement of a withdrawal received outside the form.
	 *
	 * @param \WC_Order $order     Order.
	 * @param array     $items     Item ID => quantity.
	 * @param string    $name      Customer name.
	 * @param int       $submitted Timestamp.
	 * @param string    $channel   Channel key.
	 * @return string
	 */
	private function received_statement( \WC_Order $order, array $items, string $name, int $submitted, string $channel ): string {
		$lines = array();
		foreach ( $items as $item_id => $qty ) {
			$item    = $order->get_item( $item_id );
			$lines[] = ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . $qty;
		}
		$channels = ManualRequestPage::channels();
		return sprintf(
			/* translators: 1: customer name, 2: order number, 3: date received, 4: channel, 5: goods list */
			__( 'Withdrawal of %1$s from order #%2$s, received on %3$s (%4$s) and entered by the shop. Goods: %5$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
			$name,
			$order->get_order_number(),
			wp_date( get_option( 'date_format' ), $submitted ),
			$channels[ $channel ] ?? $channels['other'],
			implode( ', ', $lines )
		);
	}

	/**
	 * Duplicate check, eligibility (quantities held by other requests) and creation, under the order's submit lock so two
	 * parallel submits cannot both pass the checks.
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $type      Type.
	 * @param array     $data      Submitted data.
	 * @param string    $name      Customer name.
	 * @param string    $email     E-mail.
	 * @param array     $requested Item ID => quantity.
	 * @param string    $hash      Hash of $requested.
	 * @param bool      $created   Set to true when a new request was stored (not a duplicate).
	 * @return Request|\WP_Error
	 */
	private function create_locked( \WC_Order $order, string $type, array $data, string $name, string $email, array $requested, string $hash, bool &$created ) {
		$repository = new RequestRepository();
		// Before eligibility: the first submit already holds the quantities.
		foreach ( $repository->for_order( $order->get_id() ) as $existing ) {
			if ( $existing->type() === $type && $existing->customer_email() === strtolower( $email )
				&& time() - $existing->submitted_at()->getTimestamp() <= 60
				&& get_post_meta( $existing->id(), Prefix::meta( 'items_hash' ), true ) === $hash ) {
				return $existing;
			}
		}

		if ( RequestType::WITHDRAWAL !== $type && Options::get( 'single_active_request' ) ) {
			foreach ( $repository->for_order( $order->get_id() ) as $existing ) {
				if ( ! in_array( $existing->status(), array_merge( RequestStatus::inactive(), array( RequestStatus::COMPLETED ) ), true ) ) {
					return new \WP_Error( 'active_request_exists', __( 'There is already an open request for this order. Please wait until it is resolved.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
			}
		}
		if ( RequestType::WITHDRAWAL !== $type ) {
			$error = $this->validate_other( $order, $type, $data );
			if ( $error ) {
				return $error;
			}
		}
		$bank = preg_replace( '/[\s-]+/', '', strtoupper( (string) ( $data['bank_account'] ?? '' ) ) );
		if ( '' !== $bank && ! self::valid_bank_account( $bank ) ) {
			return new \WP_Error( 'invalid_iban', __( 'Please enter a valid bank account number.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}

		$basis    = RequestType::COMPLAINT === $type && 'warranty' === ( $data['basis'] ?? '' ) ? 'warranty' : 'non_conformity';
		$resolved = $this->resolve_items( $order, $type, $requested, $basis );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$items = $resolved['items'];

		$submitted = time();
		$request   = $repository->create(
			array(
				'order_id'        => $order->get_id(),
				'type'            => $type,
				'items'           => $items,
				'customer_name'   => $name,
				'customer_email'  => $email,
				'reason'          => (string) ( $data['reason'] ?? '' ),
				'comment'         => (string) ( $data['comment'] ?? '' ),
				'refund_method'   => $this->refund_method( $order, (string) ( $data['refund_method'] ?? '' ) ),
				'bank_account'    => $bank,
				'attachment_ids'  => (array) ( $data['attachment_ids'] ?? array() ),
				'tracking_number' => (string) ( $data['tracking_number'] ?? '' ),
				'fields'          => (array) ( $data['fields'] ?? array() ),
				'basis'           => $basis,
				'refund_shipping' => ! empty( $data['refund_shipping'] ),
				'statement'       => RequestType::WITHDRAWAL === $type ? $this->statement( $order, $items, $name, $submitted, $resolved['skipped'] ) : '',
				'submitted_at'    => $submitted,
			)
		);
		update_post_meta( $request->id(), Prefix::meta( 'items_hash' ), $hash );
		$created = true;
		return $request;
	}

	/**
	 * Reimbursement method the customer chose, limited to the enabled ones (CRD art. 13(1): the original means of payment
	 * unless the customer expressly agrees otherwise). Store credit needs the customer's own account.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $method Submitted method.
	 * @return string
	 */
	private function refund_method( \WC_Order $order, string $method ): string {
		$method = sanitize_key( $method );
		if ( ! in_array( $method, (array) Options::get( 'refund_methods' ), true ) ) {
			return 'original';
		}
		if ( 'wallet' === $method && ( ! is_user_logged_in() || get_current_user_id() !== $order->get_customer_id() ) ) {
			return 'original';
		}
		return $method;
	}

	/**
	 * Rules for types other than withdrawal: reason for complaints and the validation filter.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  Type.
	 * @param array     $data  Data.
	 * @return \WP_Error|null
	 */
	private function validate_other( \WC_Order $order, string $type, array $data ): ?\WP_Error {
		$errors       = new \WP_Error();
		$reason_field = array_filter(
			FormConfig::active_fields( $type ),
			static function ( $field ) {
				return 'reason' === $field['id'] && $field['required'];
			}
		);
		if ( RequestType::COMPLAINT === $type && $reason_field && '' === trim( (string) ( $data['reason'] ?? '' ) ) ) {
			$errors->add( 'reason_required', __( 'Please describe the reason.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		/**
		 * Filters validation errors. Ignored for withdrawals (art. 11a: no extra required fields).
		 *
		 * @param \WP_Error $errors Errors.
		 * @param string    $type   Type.
		 * @param array     $data   Submitted data.
		 * @param \WC_Order $order  Order.
		 */
		$errors = apply_filters( Prefix::hook( 'validate_request' ), $errors, $type, $data, $order );
		return $errors instanceof \WP_Error && $errors->has_errors() ? $errors : null;
	}

	/**
	 * Check eligibility and quantities; empty input means the whole order.
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $type      Type.
	 * @param array     $requested Item ID => quantity.
	 * @param string    $basis     Complaint basis.
	 * @return array|\WP_Error items (item ID => quantity) and skipped (reason => names, whole-order requests only).
	 */
	private function resolve_items( \WC_Order $order, string $type, array $requested, string $basis = 'non_conformity' ) {
		$checker = new EligibilityChecker();
		$verdict = $checker->check_order( $order, $type, null, $basis );
		if ( ! $verdict->eligible ) {
			return $this->reject( $type, $verdict->reason );
		}
		$all   = array();
		$lines = $order->get_items();
		foreach ( $lines as $item_id => $item ) {
			$all[ (int) $item_id ] = $item;
		}
		$whole = ! $requested;
		if ( $whole ) {
			$requested = array_fill_keys( array_keys( $all ), PHP_INT_MAX );
		}
		$items    = array();
		$excluded = array();
		$skipped  = array(
			'excluded_art38' => array(),
			'fully_returned' => array(),
			'late'           => array(),
		);
		$first    = '';
		foreach ( $requested as $item_id => $qty ) {
			$item = $all[ (int) $item_id ] ?? null;
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				return new \WP_Error( 'invalid_items', __( 'Select valid items to return.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
			$result = $checker->check_item( $item, $type, null, $basis );
			if ( ! $result->eligible && $whole ) {
				$first                        = $first ? $first : $result->reason;
				$skipped[ $result->reason ][] = $item->get_name();
			} elseif ( 'excluded_art38' === $result->reason ) {
				$excluded[] = $item->get_name();
			} elseif ( ! $result->eligible ) {
				return $this->reject( $type, $result->reason );
			} else {
				if ( ! $whole && (int) $qty > $checker->available_qty( $item ) ) {
					return new \WP_Error( 'invalid_items', __( 'The quantity exceeds what is still available.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				$items[ (int) $item_id ] = $whole ? $checker->available_qty( $item ) : (int) $qty;
			}
		}
		if ( $excluded ) {
			return new \WP_Error(
				'excluded_art38',
				/* translators: %s: product names */
				sprintf( __( 'These items are excluded from withdrawal: %s. Submit again without them.', 'zwrotka-returns-refunds-for-woocommerce' ), implode( ', ', $excluded ) ),
				array( 'items' => $excluded )
			);
		}
		if ( ! $items ) {
			return $this->reject( $type, $first ? $first : 'fully_returned' );
		}
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	/**
	 * Map an eligibility reason to an error.
	 *
	 * @param string $type   Type.
	 * @param string $reason Reason.
	 * @return \WP_Error
	 */
	private function reject( string $type, string $reason ): \WP_Error {
		$code     = RequestType::WITHDRAWAL === $type && 'status' === $reason ? 'not_found' : ( $reason ? $reason : 'not_eligible' );
		$messages = array(
			'late'        => RequestType::COMPLAINT === $type
				? __( 'The complaint period for this item has passed.', 'zwrotka-returns-refunds-for-woocommerce' )
				: __( 'The withdrawal period for this order has passed.', 'zwrotka-returns-refunds-for-woocommerce' ),
			'no_warranty' => __( 'There is no warranty for these items. Choose a complaint under statutory non-conformity instead.', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		$message  = $messages[ $reason ] ?? __( 'This request cannot be submitted for this order.', 'zwrotka-returns-refunds-for-woocommerce' );
		return new \WP_Error( $code, $message );
	}

	/**
	 * Withdrawal statement stored as proof of what the customer declared.
	 *
	 * @param \WC_Order $order     Order.
	 * @param array     $items     Item ID => quantity.
	 * @param string    $name      Customer name.
	 * @param int       $submitted Timestamp.
	 * @param array     $skipped   Reason => names of items left out of a whole-order request.
	 * @return string
	 */
	private function statement( \WC_Order $order, array $items, string $name, int $submitted, array $skipped = array() ): string {
		$lines = array();
		foreach ( $items as $item_id => $qty ) {
			$item    = $order->get_item( $item_id );
			$lines[] = ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . $qty;
		}
		$created   = $order->get_date_created();
		$statement = sprintf(
			/* translators: 1: goods list, 2: order number, 3: order date, 4: customer name, 5: submission date and time */
			__( 'I hereby withdraw from the contract of sale of the following goods: %1$s. Order #%2$s dated %3$s. Name: %4$s. Date and time of submission: %5$s.', 'zwrotka-returns-refunds-for-woocommerce' ),
			implode( ', ', $lines ),
			$order->get_order_number(),
			$created ? wp_date( get_option( 'date_format' ), $created->getTimestamp() ) : '',
			$name,
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $submitted ) . ' (' . wp_timezone_string() . ')'
		);
		$notes = array(
			/* translators: %s: product names */
			'excluded_art38' => __( 'Excluded from withdrawal (art. 38): %s.', 'zwrotka-returns-refunds-for-woocommerce' ),
			/* translators: %s: product names */
			'fully_returned' => __( 'Already returned: %s.', 'zwrotka-returns-refunds-for-woocommerce' ),
			/* translators: %s: product names */
			'late'           => __( 'Outside the withdrawal period: %s.', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		foreach ( $notes as $reason => $template ) {
			if ( ! empty( $skipped[ $reason ] ) ) {
				$statement .= ' ' . sprintf( $template, implode( ', ', $skipped[ $reason ] ) );
			}
		}
		return $statement;
	}

	/**
	 * IBAN, or a 26-digit Polish account number, with a correct checksum.
	 *
	 * @param string $number Account number; spaces and dashes are ignored.
	 * @return bool
	 */
	public static function valid_bank_account( string $number ): bool {
		$number = preg_replace( '/[\s-]+/', '', strtoupper( $number ) );
		$iban   = preg_match( '/^\d{26}$/', $number ) ? 'PL' . $number : $number;
		$valid  = (bool) preg_match( '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban );
		if ( $valid ) {
			$rest = 0;
			foreach ( str_split( substr( $iban, 4 ) . substr( $iban, 0, 4 ) ) as $char ) {
				// Letters count as 10..35 (ISO 7064 mod 97).
				$digits = ctype_digit( $char ) ? $char : (string) ( ord( $char ) - 55 );
				$rest   = (int) ( $rest . $digits ) % 97;
			}
			$valid = 1 === $rest;
		}
		/**
		 * Filters the bank account check, e.g. for countries without IBAN.
		 *
		 * @param bool   $valid  Result.
		 * @param string $number Number without spaces.
		 */
		return (bool) apply_filters( Prefix::hook( 'valid_bank_account' ), $valid, $number );
	}
}
