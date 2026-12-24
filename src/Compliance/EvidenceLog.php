<?php
/**
 * Append-only, hash-chained evidence log per request.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Compliance;

use WebAsedi\Zwrotka\Emails\WithdrawalConfirmation;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Privacy\Privacy;
use WebAsedi\Zwrotka\Support\Lock;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * One non-unique protected meta row per entry: JSON {t, event, data, user_id, hash}. hash = sha256( previous hash + entry JSON
 * without the hash ), so changing or removing an entry in the middle breaks verify(). The plugin never updates or deletes rows.
 * shortcut: dropping the last entry is not detectable, and if the short write lock cannot be taken the entry is appended
 * anyway (the chain could then fork); export the printed view when it matters.
 */
final class EvidenceLog {

	const PRINT_ACTION = 'evidence_print';

	/**
	 * Keys inside an entry's data that hold personal contact data.
	 */
	const PERSONAL_KEYS = array( 'customer_name', 'customer_email', 'name', 'email', 'address', 'recipient', 'comment', 'fields', 'bank_account' );

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( Prefix::hook( 'request_created' ), array( __CLASS__, 'on_created' ) );
		add_action( 'woocommerce_email_sent', array( __CLASS__, 'on_email_sent' ), 10, 3 );
		add_action( Prefix::hook( 'request_status_changed' ), array( __CLASS__, 'on_status_changed' ), 10, 3 );
		add_action( Prefix::hook( 'refund_issued' ), array( __CLASS__, 'on_refund' ), 10, 2 );
		add_action( Prefix::hook( 'coupon_issued' ), array( __CLASS__, 'on_coupon' ), 10, 2 );
		add_action( Prefix::hook( 'wallet_credited' ), array( __CLASS__, 'on_wallet' ), 10, 3 );
		add_action( Prefix::hook( 'wallet_returned' ), array( __CLASS__, 'on_wallet_returned' ), 10, 3 );
		add_action( 'admin_post_' . Prefix::hook( self::PRINT_ACTION ), array( __CLASS__, 'handle_print' ) );
	}

	/**
	 * Meta key.
	 *
	 * @return string
	 */
	private static function key(): string {
		return Prefix::meta( 'evidence' );
	}

	/**
	 * Append an entry.
	 *
	 * @param Request $request Request.
	 * @param string  $event   Event key.
	 * @param array   $data    Event data.
	 */
	public static function record( Request $request, string $event, array $data ): void {
		$done = Lock::with(
			'evidence:' . $request->id(),
			static function () use ( $request, $event, $data ) {
				self::append( $request, $event, $data );
				return true;
			}
		);
		if ( is_wp_error( $done ) ) {
			// Busy for seconds: a lost entry is worse than a rare fork in the chain (verify() reports it).
			self::append( $request, $event, $data );
		}
	}

	/**
	 * Chain and store one entry.
	 *
	 * @param Request $request Request.
	 * @param string  $event   Event key.
	 * @param array   $data    Event data.
	 */
	private static function append( Request $request, string $event, array $data ): void {
		$rows = get_post_meta( $request->id(), self::key(), false );
		$last = $rows ? json_decode( (string) end( $rows ), true ) : null;
		$prev = is_array( $last ) ? (string) ( $last['hash'] ?? '' ) : '';
		$json = (string) wp_json_encode(
			array(
				't'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'event'   => $event,
				'data'    => $data,
				'user_id' => get_current_user_id(),
			)
		);
		// The hash is always the last member, so the signed text is the stored text without it.
		$stored = substr( $json, 0, -1 ) . ',"hash":"' . hash( 'sha256', $prev . $json ) . '"}';
		add_post_meta( $request->id(), self::key(), wp_slash( $stored ) );
	}

	/**
	 * Decoded entries, oldest first.
	 *
	 * @param Request $request Request.
	 * @return array[]
	 */
	public static function entries( Request $request ): array {
		$out = array();
		foreach ( get_post_meta( $request->id(), self::key(), false ) as $raw ) {
			$entry = json_decode( (string) $raw, true );
			if ( is_array( $entry ) ) {
				$out[] = $entry + array(
					't'       => '',
					'event'   => '',
					'data'    => array(),
					'user_id' => 0,
					'hash'    => '',
				);
			}
		}
		return $out;
	}

	/**
	 * Whether every entry still matches its hash and the chain is unbroken. After a GDPR erasure the entries whose personal
	 * data was rewritten (listed in the "erased" marker) keep their old hash and are skipped: "verified up to erasure".
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function verify( Request $request ): bool {
		$rows    = get_post_meta( $request->id(), self::key(), false );
		$skipped = array();
		foreach ( $rows as $pos => $raw ) {
			$entry = json_decode( (string) $raw, true );
			if ( is_array( $entry ) && 'erased' === ( $entry['event'] ?? '' ) ) {
				foreach ( (array) ( $entry['data']['rewritten'] ?? array() ) as $listed => $hash ) {
					// A marker can only vouch for entries written before it.
					if ( (int) $listed >= $pos || ! is_string( $hash ) ) {
						return false;
					}
					$skipped[ (int) $listed ] = $hash;
				}
			}
		}
		$prev = '';
		foreach ( $rows as $i => $raw ) {
			$raw  = (string) $raw;
			$json = preg_replace( '/,"hash":"[0-9a-f]{64}"\}$/', '}', $raw, 1, $count );
			if ( 1 !== $count ) {
				return false;
			}
			$entry  = json_decode( $raw, true );
			$marker = is_array( $entry ) && 'erased' === ( $entry['event'] ?? '' );
			if ( isset( $skipped[ $i ] ) && ! $marker ) {
				// Rewritten by the eraser: the marker holds the hash of the text it left behind.
				if ( ! hash_equals( $skipped[ $i ], hash( 'sha256', $json ) ) ) {
					return false;
				}
			} elseif ( ! hash_equals( hash( 'sha256', $prev . $json ), substr( $raw, -66, 64 ) ) ) {
				return false;
			}
			$prev = substr( $raw, -66, 64 );
		}
		return true;
	}

	/**
	 * Time (UTC) of the last GDPR erasure marker, empty when none.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function erased_at( Request $request ): string {
		$at = '';
		foreach ( self::entries( $request ) as $entry ) {
			if ( 'erased' === $entry['event'] ) {
				$at = (string) $entry['t'];
			}
		}
		return $at;
	}

	/**
	 * GDPR erasure of a retained log: personal fields inside the entries' data become "[deleted]" (hashes are NOT recomputed),
	 * then a final "erased" entry lists the rewritten positions, so verify() reports the chain as verified up to erasure.
	 *
	 * @param Request  $request Request.
	 * @param string[] $needles Personal strings to blank wherever they occur in the entries.
	 * @return int Entries rewritten.
	 */
	public static function anonymize( Request $request, array $needles = array() ): int {
		global $wpdb;
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $request->id(), self::key() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rewritten = array();
		foreach ( (array) $rows as $i => $row ) {
			$entry = json_decode( (string) $row->meta_value, true );
			if ( ! is_array( $entry ) || 'erased' === ( $entry['event'] ?? '' ) ) {
				continue;
			}
			$data = (array) ( $entry['data'] ?? array() );
			$new  = self::scrub( $data, $needles );
			if ( $new === $data ) {
				continue;
			}
			$entry['data'] = $new;
			unset( $entry['hash'] );
			$json   = (string) wp_json_encode( $entry );
			$stored = substr( $json, 0, -1 ) . ',"hash":"' . substr( (string) $row->meta_value, -66, 64 ) . '"}';
			update_metadata_by_mid( 'post', (int) $row->meta_id, $stored );
			// Position => hash of the text left behind, so verify() can tell this rewrite from a later change.
			$rewritten[ $i ] = hash( 'sha256', $json );
		}
		self::record(
			$request,
			'erased',
			array(
				'rewritten' => $rewritten,
				'basis'     => 'GDPR art. 17(3)(b),(e)',
			)
		);
		return count( $rewritten );
	}

	/**
	 * Replace the personal values (recursively).
	 *
	 * @param array    $data    Entry data.
	 * @param string[] $needles Personal strings replaced inside every other text.
	 * @return array
	 */
	private static function scrub( array $data, array $needles = array() ): array {
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, self::PERSONAL_KEYS, true ) && ! empty( $value ) ) {
				$data[ $key ] = wp_privacy_anonymize_data( 'text', '' );
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::scrub( $value, $needles );
			} elseif ( is_string( $value ) && $needles ) {
				$data[ $key ] = Privacy::redact( $value, $needles );
			}
		}
		return $data;
	}

	/**
	 * Withdrawal statement: everything the customer submitted (no bank account; no IP, the plugin does not store one).
	 *
	 * @param Request $request Request.
	 */
	public static function on_created( Request $request ): void {
		if ( RequestType::WITHDRAWAL === $request->type() ) {
			$data = $request->to_array();
			unset( $data['bank_account'] );
			self::record( $request, 'statement_submitted', $data );
		}
	}

	/**
	 * Copy of the confirmation e-mail.
	 *
	 * @param bool           $sent  Whether wp_mail accepted it.
	 * @param string         $id    E-mail ID.
	 * @param \WC_Email|null $email E-mail.
	 */
	public static function on_email_sent( $sent, $id, $email = null ): void {
		if ( ! $email instanceof WithdrawalConfirmation || ! $email->request() ) {
			return;
		}
		self::record(
			$email->request(),
			'confirmation_sent',
			array(
				'sent'      => (bool) $sent,
				'recipient' => $email->get_recipient(),
				'subject'   => $email->get_subject(),
				'body'      => $email->get_content_plain(),
			)
		);
	}

	/**
	 * Status change.
	 *
	 * @param Request $request Request.
	 * @param string  $from    Old status.
	 * @param string  $to      New status.
	 */
	public static function on_status_changed( Request $request, string $from, string $to ): void {
		self::record(
			$request,
			'status_changed',
			array(
				'from' => $from,
				'to'   => $to,
			)
		);
	}

	/**
	 * Money refund.
	 *
	 * @param Request          $request Request.
	 * @param \WC_Order_Refund $refund  Refund.
	 */
	public static function on_refund( Request $request, $refund ): void {
		self::record(
			$request,
			'refund_issued',
			array(
				'method'    => 'refund',
				'amount'    => (float) $refund->get_amount(),
				'refund_id' => $refund->get_id(),
			)
		);
	}

	/**
	 * Store coupon.
	 *
	 * @param Request    $request Request.
	 * @param \WC_Coupon $coupon  Coupon.
	 */
	public static function on_coupon( Request $request, $coupon ): void {
		self::record(
			$request,
			'refund_issued',
			array(
				'method'    => 'coupon',
				'amount'    => (float) $coupon->get_amount(),
				'coupon_id' => $coupon->get_id(),
				'code'      => $coupon->get_code(),
			)
		);
	}

	/**
	 * Store credit.
	 *
	 * @param Request $request Request.
	 * @param int     $id      Ledger row.
	 * @param float   $amount  Amount.
	 */
	public static function on_wallet( Request $request, $id, $amount ): void {
		self::record(
			$request,
			'refund_issued',
			array(
				'method'    => 'wallet',
				'amount'    => (float) $amount,
				'ledger_id' => (int) $id,
			)
		);
	}

	/**
	 * Store credit of a wallet-paid order returned with a withdrawal refund.
	 *
	 * @param Request $request Request.
	 * @param int     $id      Ledger row.
	 * @param float   $amount  Amount.
	 */
	public static function on_wallet_returned( Request $request, $id, $amount ): void {
		self::record(
			$request,
			'refund_issued',
			array(
				'method'    => 'wallet_return',
				'amount'    => (float) $amount,
				'ledger_id' => (int) $id,
			)
		);
	}

	/**
	 * Print URL (nonce included).
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function print_url( Request $request ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( self::PRINT_ACTION ) . '&request_id=' . $request->id() ), Prefix::hook( self::PRINT_ACTION . '_' . $request->id() ) );
	}

	/**
	 * Admin-post handler: print view of one request's log.
	 */
	public static function handle_print(): void {
		$id = isset( $_GET['request_id'] ) ? absint( $_GET['request_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked below.
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( self::PRINT_ACTION . '_' . $id ) );
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			wp_die( esc_html__( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 404 ) );
		}
		echo self::render( $request ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in render().
		exit;
	}

	/**
	 * Standalone printable page.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function render( Request $request ): string {
		$ok     = self::verify( $request );
		$erased = self::erased_at( $request );
		$rows   = '';
		foreach ( self::entries( $request ) as $entry ) {
			$user  = $entry['user_id'] ? get_userdata( (int) $entry['user_id'] ) : false;
			$rows .= sprintf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><pre>%s</pre></td><td><code>%s</code></td></tr>',
				esc_html( (string) $entry['t'] ),
				esc_html( (string) $entry['event'] ),
				esc_html( $user ? $user->user_login : ( $entry['user_id'] ? '#' . $entry['user_id'] : '-' ) ),
				esc_html( (string) wp_json_encode( $entry['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ),
				esc_html( substr( (string) $entry['hash'], 0, 16 ) )
			);
		}
		$css = 'body{font:13px/1.4 sans-serif;margin:2em}table{border-collapse:collapse;width:100%}td,th{border:1px solid #999;padding:4px;vertical-align:top;text-align:left}pre{white-space:pre-wrap;margin:0}.bad{color:#b32d2e}@media print{.no-print{display:none}}';
		return sprintf(
			'<!DOCTYPE html><html><head><meta charset="utf-8"><title>%1$s</title><style>%2$s</style></head><body><h1>%1$s</h1><p>%3$s</p><p class="%4$s"><strong>%5$s</strong></p><table><thead><tr><th>UTC</th><th>%6$s</th><th>%7$s</th><th>%8$s</th><th>%9$s</th></tr></thead><tbody>%10$s</tbody></table><p class="no-print"><button onclick="window.print()">%11$s</button></p></body></html>',
			/* translators: %s: request number */
			esc_html( sprintf( __( 'Evidence log of request %s', 'zwrotka-returns-refunds-for-woocommerce' ), $request->number() ) ),
			$css,
			// Static.
			esc_html( $request->customer_name() . ' <' . $request->customer_email() . '>' ),
			$ok ? '' : 'bad',
			$ok ? esc_html(
				'' === $erased ? __( 'Chain of hashes verified: no entry was changed or removed.', 'zwrotka-returns-refunds-for-woocommerce' ) : sprintf(
				/* translators: %s: UTC time of the erasure */
					__( 'Chain of hashes verified up to the GDPR erasure of %s: personal data in some entries was replaced with [deleted].', 'zwrotka-returns-refunds-for-woocommerce' ),
					$erased
				)
			) : esc_html__( 'Chain of hashes NOT verified: the log was changed after it was written.', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html__( 'Event', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html__( 'User', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html__( 'Data', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html__( 'Hash', 'zwrotka-returns-refunds-for-woocommerce' ),
			$rows,
			// Escaped above.
			esc_html__( 'Print', 'zwrotka-returns-refunds-for-woocommerce' )
		);
	}
}
