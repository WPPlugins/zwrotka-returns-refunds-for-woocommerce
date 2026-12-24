<?php
/**
 * Statutory deadlines: complaint answers and withdrawal refunds. Daily check, admin notice, menu bubble.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Compliance;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * A complaint not answered within the deadline (14 days) is deemed accepted, and a withdrawal must be refunded within 14 days
 * (Art. 13 CRD), so open ones are flagged 3 days ahead.
 */
final class DeadlineGuard {

	/**
	 * Days before the deadline at which a complaint counts as due soon.
	 */
	const WARN_DAYS = 3;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( Prefix::hook( 'daily' ), array( __CLASS__, 'refresh' ) );
		add_action( Prefix::hook( 'request_created' ), array( __CLASS__, 'forget' ) );
		add_action( Prefix::hook( 'request_status_changed' ), array( __CLASS__, 'forget' ) );
		add_action( Prefix::hook( 'refund_issued' ), array( __CLASS__, 'forget' ) );
		add_action( Prefix::hook( 'coupon_issued' ), array( __CLASS__, 'forget' ) );
		add_action( Prefix::hook( 'wallet_credited' ), array( __CLASS__, 'forget' ) );
		add_action( Prefix::hook( 'wallet_returned' ), array( __CLASS__, 'forget' ) );
		add_action( 'update_option_' . Prefix::option( 'settings' ), array( __CLASS__, 'forget' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu_bubble' ), 99 );
		add_action( 'admin_post_' . Prefix::hook( 'dismiss_deadlines' ), array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * Schedule the daily job (Action Scheduler when available, else WP-Cron).
	 */
	public static function schedule(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
			// No scheduler queries on front-end requests.
		}
		$hook = Prefix::hook( 'daily' );
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( $hook ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, $hook );
			}
		} elseif ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
		}
	}

	/**
	 * Remove the schedule (deactivation).
	 */
	public static function unschedule(): void {
		$hook = Prefix::hook( 'daily' );
		wp_clear_scheduled_hook( $hook );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Days the shop has to answer.
	 *
	 * @return int
	 */
	private static function days(): int {
		/**
		 * Filters the complaint response period in days.
		 *
		 * @param int $days Days (setting, default 14).
		 */
		$days = (int) apply_filters( Prefix::hook( 'complaint_response_days' ), (int) Options::get( 'complaint_response_days' ) );
		return $days > 0 ? $days : 14;
	}

	/**
	 * Response deadline of a request.
	 *
	 * @param Request $request Request.
	 * @return \DateTimeImmutable
	 */
	public static function deadline( Request $request ): \DateTimeImmutable {
		return $request->submitted_at()->modify( '+' . self::days() . ' days' );
	}

	/**
	 * Statuses in which a complaint still awaits the shop's answer.
	 *
	 * @return string[]
	 */
	public static function open_statuses(): array {
		return array( RequestStatus::NEW, RequestStatus::IN_REVIEW );
	}

	/**
	 * Whether the shop may still hold back the refund of a withdrawal (Art. 13(3) CRD): no goods received or sent yet.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function is_withheld( Request $request ): bool {
		return RequestType::WITHDRAWAL === $request->type() && Options::get( 'refund_after_receipt' ) && ! self::is_closed( $request )
			&& null === self::goods_moment( $request ) && self::is_outstanding( $request );
	}

	/**
	 * When the goods were sent back or received (first such moment), null when neither happened.
	 *
	 * @param Request $request Request.
	 * @return int|null
	 */
	private static function goods_moment( Request $request ): ?int {
		// The tracking number is only set at creation, so it stands in for the dispatch time.
		if ( '' !== $request->tracking_number() ) {
			return $request->submitted_at()->getTimestamp();
		}
		$goods = array( RequestStatus::IN_TRANSIT, RequestStatus::RECEIVED );
		foreach ( RequestStatus::custom() as $key => $row ) {
			if ( $row['goods_received'] ) {
				$goods[] = $key;
			}
		}
		foreach ( EvidenceLog::entries( $request ) as $entry ) {
			if ( 'status_changed' === $entry['event'] && in_array( $entry['data']['to'] ?? '', $goods, true ) ) {
				return (int) strtotime( $entry['t'] );
			}
		}
		// No log entry (older request): the last change is the best guess.
		return in_array( $request->status(), $goods, true ) ? (int) get_post_modified_time( 'U', true, $request->id() ) : null;
	}

	/**
	 * Whether the request was finished by the shop (completed, or cancelled by someone other than the customer).
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	private static function is_closed( Request $request ): bool {
		return in_array( $request->status(), array( RequestStatus::COMPLETED, RequestStatus::CANCELLED ), true );
	}

	/**
	 * Whether the shop still owes money for a withdrawal. Nothing is owed after a rejection, after the customer cancelled
	 * (themselves, or by phone / e-mail as recorded by the shop), or when the amount is zero; completed or admin-cancelled requests owe until paid >= the refund limit.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	private static function is_outstanding( Request $request ): bool {
		if ( RequestStatus::REJECTED === $request->status()
			|| ( RequestStatus::CANCELLED === $request->status() && in_array( get_post_meta( $request->id(), Prefix::meta( 'cancelled_by' ), true ), array( 'customer', 'customer_request' ), true ) ) ) {
			return false;
		}
		return ( new RefundService() )->due( $request ) > 0;
	}

	/**
	 * Whether a withdrawal was closed although the refund is not fully paid out.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function closed_without_full_refund( Request $request ): bool {
		return RequestType::WITHDRAWAL === $request->type() && self::is_closed( $request ) && self::is_outstanding( $request );
	}
	/**
	 * Statutory due time of a request: complaints must be answered, withdrawals refunded. Null when nothing is due
	 * (answered, refunded, closed or withheld).
	 *
	 * @param Request $request Request.
	 * @return int|null Timestamp.
	 */
	public static function due_at( Request $request ): ?int {
		if ( RequestType::COMPLAINT === $request->type() ) {
			return in_array( $request->status(), self::open_statuses(), true ) ? self::deadline( $request )->getTimestamp() : null;
		}
		if ( RequestType::WITHDRAWAL !== $request->type() || ! self::is_outstanding( $request ) ) {
			return null;
		}
		$due = $request->submitted_at()->getTimestamp() + 14 * DAY_IN_SECONDS;
		if ( ! Options::get( 'refund_after_receipt' ) ) {
			return $due;
		}
		$moment = self::goods_moment( $request );
		if ( null === $moment ) {
			// Closed without the refund: nothing can be withheld any more.
			return self::is_closed( $request ) ? $due : null;
		}
		return max( $due, $moment );
	}

	/**
	 * Requests due within $days_ahead days, or overdue.
	 *
	 * @param int $days_ahead Look-ahead in days.
	 * @return Request[] Soonest first.
	 */
	public static function due( int $days_ahead = self::WARN_DAYS ): array {
		$repo  = new RequestRepository();
		$limit = time() + max( 0, $days_ahead ) * DAY_IN_SECONDS;
		$ids   = get_posts(
			array(
				'post_type'      => RequestPostType::POST_TYPE,
				'post_status'    => array_map( array( RequestStatus::class, 'to_post_status' ), array_diff( RequestStatus::all(), array( RequestStatus::REJECTED ) ) ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Prefix::meta( 'type' ),
						'value'   => array( RequestType::COMPLAINT, RequestType::WITHDRAWAL ),
						'compare' => 'IN',
					),
				),
			)
		);
		$due   = array();
		foreach ( $ids as $id ) {
			$request = $repo->find( (int) $id );
			$at      = $request ? self::due_at( $request ) : null;
			if ( null !== $at && $at <= $limit ) {
				$due[ $at . '-' . $request->id() ] = array( $at, $request );
			}
		}
		uasort(
			$due,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		return array_values( array_column( $due, 1 ) );
	}

	/**
	 * Daily job: store the IDs of requests due within WARN_DAYS or overdue.
	 *
	 * @return int[]
	 */
	public static function refresh(): array {
		$due = array_map(
			static function ( $request ) {
				return $request->id();
			},
			self::due( self::WARN_DAYS )
		);
		set_transient( Prefix::hook( 'due_complaints' ), $due, 2 * DAY_IN_SECONDS );
		return $due;
	}

	/**
	 * IDs of requests past their statutory time.
	 *
	 * @return int[]
	 */
	public static function overdue_ids(): array {
		$repo = new RequestRepository();
		$out  = array();
		foreach ( self::due_ids() as $id ) {
			$request = $repo->find( $id );
			$at      = $request ? self::due_at( $request ) : null;
			if ( null !== $at && $at < time() ) {
				$out[] = $id;
			}
		}
		return $out;
	}
	/**
	 * Drop the stored list (a request changed); it is rebuilt on next use.
	 */
	public static function forget(): void {
		delete_transient( Prefix::hook( 'due_complaints' ) );
	}

	/**
	 * Due complaint IDs, soonest deadline first.
	 *
	 * @return int[]
	 */
	public static function due_ids(): array {
		$ids = get_transient( Prefix::hook( 'due_complaints' ) );
		return array_map( 'intval', is_array( $ids ) ? $ids : self::refresh() );
	}

	/**
	 * Notice on WooCommerce / Zwrotka screens, dismissible for 24 hours per user.
	 */
	public static function render_notice(): void {
		$screen = get_current_screen();
		if ( ! current_user_can( Prefix::capability() ) || ! $screen
			|| ! ( RequestPostType::POST_TYPE === $screen->post_type || false !== strpos( $screen->id, 'woocommerce' ) || false !== strpos( $screen->id, 'wc-' ) || 'shop_order' === $screen->post_type ) ) {
			return;
		}
		$dismissed = (int) get_user_meta( get_current_user_id(), Prefix::meta( 'deadlines_dismissed' ), true );
		$ids       = self::due_ids();
		if ( ! $ids || time() - $dismissed < DAY_IN_SECONDS ) {
			return;
		}
		$repo  = new RequestRepository();
		$items = '';
		foreach ( $ids as $id ) {
			$request = $repo->find( $id );
			$at      = $request ? self::due_at( $request ) : null;
			if ( null === $at ) {
				continue;
			}
			$items .= sprintf(
				'<li><a href="%s">%s</a> &ndash; %s%s</li>',
				esc_url( admin_url( 'post.php?post=' . $id . '&action=edit' ) ),
				esc_html( $request->number() ),
				esc_html( wp_date( get_option( 'date_format' ), $at ) ),
				$at < time() ? ' <strong>' . esc_html__( '(overdue)', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong>' : ''
			);
		}
		$overdue = count( self::overdue_ids() );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'dismiss_deadlines' ) ), Prefix::hook( 'dismiss_deadlines' ) );
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p><ul>%s</ul><p><a href="%s">%s</a> | <a href="%s">%s</a></p></div>',
			esc_html__( 'Requests close to their statutory deadline.', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html(
				sprintf(
					/* translators: 1: number of requests, 2: number overdue, 3: days */
					_n( '%1$d request, %2$d overdue. A complaint left unanswered for %3$d days is deemed accepted; a withdrawal must be refunded within 14 days. Deadlines:', '%1$d requests, %2$d overdue. A complaint left unanswered for %3$d days is deemed accepted; a withdrawal must be refunded within 14 days. Deadlines:', count( $ids ), 'zwrotka-returns-refunds-for-woocommerce' ),
					count( $ids ),
					$overdue,
					self::days()
				)
			),
			$items, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			esc_url( admin_url( 'edit.php?post_type=' . RequestPostType::POST_TYPE . '&' . Prefix::hook( 'overdue' ) . '=1' ) ),
			esc_html__( 'Show overdue requests', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_url( $dismiss ),
			esc_html__( 'Hide for 24 hours', 'zwrotka-returns-refunds-for-woocommerce' )
		);
	}

	/**
	 * Hide the notice for 24 hours.
	 */
	public static function dismiss(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'dismiss_deadlines' ) );
		update_user_meta( get_current_user_id(), Prefix::meta( 'deadlines_dismissed' ), time() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Count bubble on the Returns submenu entry.
	 */
	public static function menu_bubble(): void {
		global $submenu;
		if ( ! current_user_can( Prefix::capability() ) || empty( $submenu['woocommerce'] ) ) {
			return;
		}
		$count = count( self::due_ids() );
		if ( ! $count ) {
			return;
		}
		foreach ( $submenu['woocommerce'] as $i => $entry ) {
			if ( 'edit.php?post_type=' . RequestPostType::POST_TYPE === $entry[2] ) {
				$submenu['woocommerce'][ $i ][0] .= ' <span class="awaiting-mod">' . (int) $count . '</span>'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			}
		}
	}
}
