<?php
/**
 * GDPR personal data exporter, eraser and privacy policy text.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Privacy;

use WebAsedi\Zwrotka\Compliance\AbuseSignal;
use WebAsedi\Zwrotka\Compliance\EvidenceLog;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\MessageRepository;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Wallet\WalletLedger;

defined( 'ABSPATH' ) || exit;

/**
 * Exporter and eraser for the requests of one e-mail address, 50 requests per page.
 */
final class Privacy {

	const PER_PAGE = 50;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'add_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function add_exporter( $exporters ): array {
		$exporters                 = (array) $exporters;
		$exporters[ Prefix::DASH ] = array(
			'exporter_friendly_name' => __( 'Zwrotka returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function add_eraser( $erasers ): array {
		$erasers                 = (array) $erasers;
		$erasers[ Prefix::DASH ] = array(
			'eraser_friendly_name' => __( 'Zwrotka returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exporter callback.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page, 1-based.
	 * @return array{data:array,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$page     = max( 1, (int) $page );
		$repo     = new RequestRepository();
		$messages = new MessageRepository();
		$requests = $repo->for_email( (string) $email, self::PER_PAGE, $page );
		$data     = array();
		foreach ( $requests as $request ) {
			$data[] = array(
				'group_id'    => Prefix::css( 'request' ),
				'group_label' => __( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' ),
				'item_id'     => 'request-' . $request->id(),
				'data'        => self::request_rows( $request, $messages ),
			);
			foreach ( EvidenceLog::entries( $request ) as $i => $entry ) {
				$data[] = array(
					'group_id'    => Prefix::css( 'evidence' ),
					'group_label' => __( 'Withdrawal evidence log', 'zwrotka-returns-refunds-for-woocommerce' ),
					'item_id'     => 'evidence-' . $request->id() . '-' . $i,
					'data'        => array(
						self::row( __( 'Request number', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ),
						self::row( __( 'Time (UTC)', 'zwrotka-returns-refunds-for-woocommerce' ), $entry['t'] ),
						self::row( __( 'Event', 'zwrotka-returns-refunds-for-woocommerce' ), $entry['event'] ),
						self::row( __( 'Data', 'zwrotka-returns-refunds-for-woocommerce' ), wp_json_encode( $entry['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ),
					),
				);
			}
		}//end foreach
		if ( 1 === $page ) {
			$user = get_user_by( 'email', (string) $email );
			foreach ( $user ? WalletLedger::history( (int) $user->ID, 1000 ) : array() as $entry ) {
				$data[] = array(
					'group_id'    => Prefix::css( 'wallet' ),
					'group_label' => __( 'Store credit', 'zwrotka-returns-refunds-for-woocommerce' ),
					'item_id'     => 'wallet-' . $entry['id'],
					'data'        => array(
						self::row( __( 'Date', 'zwrotka-returns-refunds-for-woocommerce' ), $entry['created_at'] ),
						self::row( __( 'Type', 'zwrotka-returns-refunds-for-woocommerce' ), $entry['type'] ),
						self::row( __( 'Amount', 'zwrotka-returns-refunds-for-woocommerce' ), number_format( $entry['amount'], 4, '.', '' ) ),
						self::row( __( 'Order', 'zwrotka-returns-refunds-for-woocommerce' ), (string) $entry['order_id'] ),
					),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => count( $requests ) < self::PER_PAGE,
		);
	}

	/**
	 * Name/value rows of one request.
	 *
	 * @param Request           $request  Request.
	 * @param MessageRepository $messages Messages.
	 * @return array
	 */
	private static function request_rows( Request $request, MessageRepository $messages ): array {
		$order = wc_get_order( $request->order_id() );
		$items = array();
		foreach ( $request->items() as $item_id => $qty ) {
			$item    = $order ? $order->get_item( (int) $item_id ) : null;
			$items[] = ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . $qty;
		}
		$texts = array();
		foreach ( $messages->list( $request->id(), false ) as $message ) {
			$texts[] = $message['date_gmt'] . ' (' . $message['author_type'] . '): ' . $message['text'];
		}
		$files = array();
		foreach ( self::attachment_ids( $request ) as $id ) {
			$files[] = (string) wp_get_attachment_url( $id );
		}
		$answers = array();
		foreach ( $request->fields() as $key => $value ) {
			$answers[] = $key . ': ' . implode( ', ', array_map( 'strval', (array) $value ) );
		}
		$labels = RequestType::labels() + RequestStatus::labels();
		return array(
			self::row( __( 'Request number', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ),
			self::row( __( 'Order', 'zwrotka-returns-refunds-for-woocommerce' ), $order ? $order->get_order_number() : (string) $request->order_id() ),
			self::row( __( 'Type', 'zwrotka-returns-refunds-for-woocommerce' ), $labels[ $request->type() ] ?? $request->type() ),
			self::row( __( 'Status', 'zwrotka-returns-refunds-for-woocommerce' ), $labels[ $request->status() ] ?? $request->status() ),
			self::row( __( 'Submitted', 'zwrotka-returns-refunds-for-woocommerce' ), $request->submitted_at()->format( 'Y-m-d H:i:s' ) . ' UTC' ),
			self::row( __( 'Name', 'zwrotka-returns-refunds-for-woocommerce' ), $request->customer_name() ),
			self::row( __( 'E-mail', 'zwrotka-returns-refunds-for-woocommerce' ), $request->customer_email() ),
			self::row( __( 'Items', 'zwrotka-returns-refunds-for-woocommerce' ), implode( "\n", $items ) ),
			self::row( __( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' ), $request->reason() ),
			self::row( __( 'Comment', 'zwrotka-returns-refunds-for-woocommerce' ), $request->comment() ),
			self::row( __( 'Withdrawal statement', 'zwrotka-returns-refunds-for-woocommerce' ), $request->statement() ),
			self::row( __( 'Bank account', 'zwrotka-returns-refunds-for-woocommerce' ), $request->bank_account() ),
			self::row( __( 'Form answers', 'zwrotka-returns-refunds-for-woocommerce' ), implode( "\n", $answers ) ),
			self::row( __( 'Messages', 'zwrotka-returns-refunds-for-woocommerce' ), implode( "\n", $texts ) ),
			self::row( __( 'Attachments', 'zwrotka-returns-refunds-for-woocommerce' ), implode( "\n", $files ) ),
		);
	}

	/**
	 * One export row.
	 *
	 * @param string $name  Label.
	 * @param mixed  $value Value.
	 * @return array{name:string,value:string}
	 */
	private static function row( string $name, $value ): array {
		return array(
			'name'  => $name,
			'value' => (string) $value,
		);
	}

	/**
	 * Attachments of a request: the stored IDs, the file answers of the form builder, and children of the request post.
	 *
	 * @param Request $request Request.
	 * @return int[]
	 */
	private static function attachment_ids( Request $request ): array {
		$ids = $request->attachment_ids();
		foreach ( $request->fields() as $value ) {
			foreach ( is_array( $value ) ? $value : array() as $id ) {
				$ids[] = $id;
			}
		}
		$ids = array_merge(
			$ids,
			get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'any',
					'post_parent'    => $request->id(),
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
		$out = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 && 'attachment' === get_post_type( $id ) && get_post_meta( $id, Prefix::meta( 'upload' ), true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Eraser callback. Processed requests no longer match the e-mail, so every call takes the first page again.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page (unused, see above).
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		$repo     = new RequestRepository();
		$messages = new MessageRepository();
		$requests = $repo->for_email( (string) $email, self::PER_PAGE, 1 );
		$result   = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $requests ) < self::PER_PAGE,
		);
		foreach ( $requests as $request ) {
			foreach ( self::attachment_ids( $request ) as $id ) {
				wp_delete_attachment( $id, true );
			}
			$needles = self::needles( $request );
			$messages->anonymize( $request->id(), $needles );
			AbuseSignal::forget( $request );
			// A withdrawal is anonymized, not deleted: the contact data goes, the request stays as evidence.
			if ( RequestType::WITHDRAWAL === $request->type() ) {
				EvidenceLog::anonymize( $request, $needles );
				$result['items_retained'] = true;
			}
			$repo->anonymize( $request, $needles );
			$result['items_removed'] = true;
		}
		AbuseSignal::forget_email( (string) $email );
		if ( $result['items_retained'] ) {
			$result['messages'][] = __( 'Withdrawal requests and their evidence log were kept with the personal contact data replaced by "[deleted]": the shop must be able to prove the withdrawal and defend against claims (GDPR art. 17(3)(b) and (e)).', 'zwrotka-returns-refunds-for-woocommerce' );
		}
		$user = get_user_by( 'email', (string) $email );
		if ( $result['done'] && $user && WalletLedger::history( (int) $user->ID, 1 ) ) {
			$result['items_retained'] = true;
			$result['messages'][]     = __( 'The store credit ledger was kept for accounting: it holds amounts and the user ID only.', 'zwrotka-returns-refunds-for-woocommerce' );
		}
		return $result;
	}

	/**
	 * Personal strings of a request (and of its order's billing data) to blank wherever they occur in kept texts.
	 * Built before the request is anonymized; shorter than 3 characters would blank ordinary words.
	 *
	 * @param Request $request Request.
	 * @return string[] Longest first.
	 */
	private static function needles( Request $request ): array {
		$list = array( $request->customer_name(), $request->customer_email(), $request->comment() );
		foreach ( $request->fields() as $answer ) {
			$list = array_merge( $list, array_filter( (array) $answer, 'is_string' ) );
		}
		$order = wc_get_order( $request->order_id() );
		if ( $order ) {
			$list = array_merge(
				$list,
				array(
					$order->get_billing_first_name(),
					$order->get_billing_last_name(),
					trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					$order->get_billing_address_1(),
					$order->get_billing_address_2(),
					$order->get_billing_city(),
					$order->get_billing_postcode(),
					$order->get_billing_phone(),
					$order->get_billing_email(),
				)
			);
		}
		$list = array_unique(
			array_filter(
				array_map( 'trim', array_map( 'strval', $list ) ),
				static function ( $s ) {
					return strlen( $s ) >= 3;
				}
			)
		);
		usort(
			$list,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return $list;
	}

	/**
	 * Blank personal strings inside a text, case-insensitively in any script ("ŁUKASZ" matches "Łukasz"). Needles are
	 * applied in the given order (longest first, see needles()).
	 *
	 * @param string   $text    Text.
	 * @param string[] $needles Strings to blank.
	 * @return string
	 */
	public static function redact( string $text, array $needles ): string {
		$gone     = wp_privacy_anonymize_data( 'text', '' );
		$patterns = array_map(
			static function ( $n ) {
				return '/' . preg_quote( (string) $n, '/' ) . '/iu';
			},
			array_values( $needles )
		);
		$out      = $patterns ? preg_replace( $patterns, $gone, $text ) : $text;
		// Invalid UTF-8 makes /u fail: fall back to byte-wise matching rather than keep the data.
		return null === $out ? str_ireplace( $needles, $gone, $text ) : $out;
	}

	/**
	 * Suggested privacy policy text (Settings > Privacy > Policy Guide).
	 */
	public static function add_policy_content(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'Zwrotka', wp_kses_post( wpautop( self::policy_text() ) ) );
		}
	}

	/**
	 * Policy text.
	 *
	 * @return string
	 */
	public static function policy_text(): string {
		return implode(
			"\n\n",
			array(
				'<strong class="privacy-policy-tutorial">' . __( 'Suggested text:', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong>',
				'<h3>' . __( 'Returns, withdrawals and complaints', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h3>',
				__( 'When you withdraw from a contract, return goods or file a complaint, we store your name, e-mail address, the order, the products and reasons you choose, your messages and photos or documents you attach, and, if you ask for a bank transfer, your bank account number. We use this data only to handle your request and to meet our legal duties.', 'zwrotka-returns-refunds-for-woocommerce' ),
				'<h3>' . __( 'How long we keep it', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h3>',
				__( 'We keep the data of a request for as long as it is needed to handle it and for the period in which claims may be made. Attachments are stored in a protected folder and are removed on your request.', 'zwrotka-returns-refunds-for-woocommerce' ),
				'<h3>' . __( 'Evidence of the withdrawal', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h3>',
				__( 'We keep a record of your withdrawal statement, the time it was received and the confirmation we sent you. When you ask us to erase your data, we replace your contact data in this record with "[deleted]" but keep the record itself: we have a legal obligation to be able to prove that the withdrawal was received and handled, and we need it to establish, exercise or defend legal claims (GDPR art. 17(3)(b) and (e)).', 'zwrotka-returns-refunds-for-woocommerce' ),
				'<h3>' . __( 'Return rate', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h3>',
				__( 'The shop calculates the share of your orders of the last 12 months that have a return request. This figure is shown to shop staff only, never to you or to other customers, and no automated decision is based on it.', 'zwrotka-returns-refunds-for-woocommerce' ),
				'<h3>' . __( 'Who receives the data', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h3>',
				__( 'If the shop uses InPost returns, your first and last name, e-mail address, phone number and request number are sent to InPost to create the return shipment. Otherwise the data is not sent to third parties by this plugin. It stays in our own store database and in the e-mails WooCommerce sends to you and to us.', 'zwrotka-returns-refunds-for-woocommerce' ),
			)
		);
	}
}
