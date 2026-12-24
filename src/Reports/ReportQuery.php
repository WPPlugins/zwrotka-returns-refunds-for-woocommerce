<?php
/**
 * Report numbers.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Reports;

use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Aggregates requests of a date range (by their submission time, in the site time zone).
 */
final class ReportQuery {

	/**
	 * Products need at least this many units sold to get a return rate.
	 */
	const MIN_SOLD = 5;

	/**
	 * Cache lifetime.
	 */
	const TTL = HOUR_IN_SECONDS;

	/**
	 * Longest report range in days.
	 */
	const MAX_DAYS = 366;

	/**
	 * Hooks: any change of the data drops the cached summaries.
	 */
	public static function register(): void {
		foreach ( array( 'request_created', 'request_status_changed', 'refund_issued', 'coupon_issued', 'wallet_credited', 'wallet_returned' ) as $hook ) {
			add_action( Prefix::hook( $hook ), array( __CLASS__, 'forget' ) );
		}
	}

	/**
	 * Invalidate every cached summary (the generation is part of the transient key; old ones expire by themselves).
	 */
	public static function forget(): void {
		update_option( Prefix::option( 'report_generation' ), (int) get_option( Prefix::option( 'report_generation' ), 0 ) + 1, false );
	}

	/**
	 * Y-m-d of a moment in the site time zone.
	 *
	 * @param \DateTimeInterface $date Moment.
	 * @return string
	 */
	private static function day( \DateTimeInterface $date ): string {
		return ( new \DateTimeImmutable( '@' . $date->getTimestamp() ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Requests matching the filters, newest first. Shared by the report and the CSV export.
	 *
	 * @param array $filters type, status, from and to (Y-m-d, site time zone, inclusive), overdue (bool).
	 * @return Request[]
	 */
	public static function requests( array $filters ): array {
		$args = array(
			'post_type'      => RequestPostType::POST_TYPE,
			'post_status'    => RequestStatus::post_statuses(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		);
		$meta = array();
		if ( ! empty( $filters['type'] ) ) {
			$meta[] = array(
				'key'   => Prefix::meta( 'type' ),
				'value' => (string) $filters['type'],
			);
		}
		if ( ! empty( $filters['status'] ) && in_array( $filters['status'], RequestStatus::all(), true ) ) {
			$args['post_status'] = RequestStatus::to_post_status( $filters['status'] );
		}
		$tz = wp_timezone();
		if ( ! empty( $filters['from'] ) || ! empty( $filters['to'] ) ) {
			$from   = ! empty( $filters['from'] ) ? ( new \DateTimeImmutable( $filters['from'] . ' 00:00:00', $tz ) )->getTimestamp() : 0;
			$to     = ! empty( $filters['to'] ) ? ( new \DateTimeImmutable( $filters['to'] . ' 23:59:59', $tz ) )->getTimestamp() : PHP_INT_MAX;
			$meta[] = array(
				'key'     => Prefix::meta( 'submitted_at' ),
				'value'   => array( $from, $to ),
				'compare' => 'BETWEEN',
				'type'    => 'NUMERIC',
			);
		}
		if ( $meta ) {
			$args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}
		if ( ! empty( $filters['overdue'] ) ) {
			$overdue          = DeadlineGuard::overdue_ids();
			$args['post__in'] = $overdue ? $overdue : array( 0 );
		}
		// shortcut: posts_per_page -1 (the list is bounded by the date range for reports; an unfiltered CSV loads everything), page it if a shop has tens of thousands of requests.
		$repo = new RequestRepository();
		return array_values( array_filter( array_map( array( $repo, 'find' ), get_posts( $args ) ) ) );
	}

	/**
	 * Summary of the range (inclusive, whole days of the site time zone). Cached for an hour.
	 *
	 * @param \DateTimeInterface $from First day.
	 * @param \DateTimeInterface $to   Last day.
	 * @return array total, by_type, by_status, refund_value, reasons (top 10), products (top 20 by rate), avg_handling_days (null without closed requests).
	 */
	public function summary( \DateTimeInterface $from, \DateTimeInterface $to ): array {
		list( $from_day, $to_day ) = self::range( self::day( $from ), self::day( $to ) );
		$key                       = Prefix::hook( 'report_' . md5( (int) get_option( Prefix::option( 'report_generation' ), 0 ) . $from_day . $to_day ) );
		$cached                    = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$requests = self::requests(
			array(
				'from' => $from_day,
				'to'   => $to_day,
			)
		);
		$refunds  = new RefundService();
		$summary  = array(
			'total'             => count( $requests ),
			'by_type'           => array_fill_keys( RequestType::all(), 0 ),
			'by_status'         => array_fill_keys( RequestStatus::all(), 0 ),
			'refund_value'      => 0.0,
			'reasons'           => array(),
			'products'          => array(),
			'avg_handling_days' => null,
		);
		$reasons  = array();
		$days     = array();
		foreach ( $requests as $request ) {
			$summary['by_type'][ $request->type() ]     = ( $summary['by_type'][ $request->type() ] ?? 0 ) + 1;
			$summary['by_status'][ $request->status() ] = ( $summary['by_status'][ $request->status() ] ?? 0 ) + 1;
			$summary['refund_value']                   += $refunds->paid( $request );
			if ( '' !== $request->reason() ) {
				$reasons[ $request->reason() ] = ( $reasons[ $request->reason() ] ?? 0 ) + 1;
			}
			$closed = (int) get_post_meta( $request->id(), Prefix::meta( 'closed_at' ), true );
			if ( $closed > 0 ) {
				$days[] = max( 0, $closed - $request->submitted_at()->getTimestamp() ) / DAY_IN_SECONDS;
			}
		}
		arsort( $reasons );
		foreach ( array_slice( $reasons, 0, 10, true ) as $reason => $count ) {
			$summary['reasons'][] = array(
				'reason' => (string) $reason,
				'count'  => $count,
			);
		}
		$summary['avg_handling_days'] = $days ? round( array_sum( $days ) / count( $days ), 1 ) : null;
		$summary['products']          = $this->products( $requests, $from_day, $to_day );
		set_transient( $key, $summary, self::TTL );
		return $summary;
	}

	/**
	 * Swap reversed dates and clamp the start so the range is at most MAX_DAYS long.
	 *
	 * @param string $from First day (Y-m-d).
	 * @param string $to   Last day (Y-m-d).
	 * @return string[] from, to.
	 */
	public static function range( string $from, string $to ): array {
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$min = ( new \DateTimeImmutable( $to, wp_timezone() ) )->modify( '-' . ( self::MAX_DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		return array( max( $from, $min ), $to );
	}

	/**
	 * Return rate per parent product: units requested (not rejected or cancelled) / units sold in paid or refunded orders of the range.
	 * Units sold come from one aggregate query on the order item tables (HPOS or legacy posts); variations store the parent as _product_id.
	 * shortcut: the lookup table is not used (it fills asynchronously); the requested side still loads each request's order, bounded by the range cap.
	 *
	 * @param Request[] $requests Requests of the range.
	 * @param string    $from_day First day.
	 * @param string    $to_day   Last day.
	 * @return array[] product_id, name, requested, sold, rate; top 20.
	 */
	private function products( array $requests, string $from_day, string $to_day ): array {
		global $wpdb;
		$tz           = wp_timezone();
		$hpos         = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$orders       = \Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders();
		$cols         = $hpos ? array( 'id', 'status', 'date_created_gmt', 'type' ) : array( 'ID', 'post_status', 'post_date_gmt', 'post_type' );
		$states       = array_map(
			static function ( $s ) {
				return 'wc-' . $s;
			},
			array_merge( wc_get_is_paid_statuses(), array( 'refunded' ) )
		);
		$args         = array_merge(
			array( $orders, $cols[0], $cols[3], 'shop_order', $cols[1] ),
			$states,
			array(
				$cols[2],
				gmdate( 'Y-m-d H:i:s', ( new \DateTimeImmutable( $from_day . ' 00:00:00', $tz ) )->getTimestamp() ),
				gmdate( 'Y-m-d H:i:s', ( new \DateTimeImmutable( $to_day . ' 23:59:59', $tz ) )->getTimestamp() ),
			)
		);
		$placeholders = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$sold         = array();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers use %i; $placeholders contains only %s tokens.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS product_id, SUM(CAST(qm.meta_value AS UNSIGNED)) AS sold
				FROM {$wpdb->prefix}woocommerce_order_items i
				JOIN {$wpdb->prefix}woocommerce_order_itemmeta pm ON pm.order_item_id = i.order_item_id AND pm.meta_key = '_product_id'
				JOIN {$wpdb->prefix}woocommerce_order_itemmeta qm ON qm.order_item_id = i.order_item_id AND qm.meta_key = '_qty'
				JOIN %i o ON o.%i = i.order_id
				WHERE i.order_item_type = 'line_item' AND o.%i = %s AND o.%i IN ({$placeholders})
				AND o.%i BETWEEN %s AND %s
				GROUP BY pm.meta_value",
				$args
			)
		);
		// phpcs:enable
		foreach ( (array) $results as $row ) {
			$sold[ (int) $row->product_id ] = (int) $row->sold;
		}
		$requested = array();
		foreach ( $requests as $request ) {
			$order = in_array( $request->status(), RequestStatus::inactive(), true ) ? false : wc_get_order( $request->order_id() );
			foreach ( $order ? $request->items() : array() as $item_id => $qty ) {
				$item = $order->get_item( (int) $item_id );
				if ( $item instanceof \WC_Order_Item_Product ) {
					$requested[ $item->get_product_id() ] = ( $requested[ $item->get_product_id() ] ?? 0 ) + (int) $qty;
				}
			}
		}
		$rows = array();
		foreach ( $requested as $product_id => $qty ) {
			if ( ( $sold[ $product_id ] ?? 0 ) >= self::MIN_SOLD ) {
				$title  = get_the_title( $product_id );
				$rows[] = array(
					'product_id' => (int) $product_id,
					'name'       => '' !== $title ? $title : '#' . $product_id,
					'requested'  => $qty,
					'sold'       => $sold[ $product_id ],
					'rate'       => $qty / $sold[ $product_id ],
				);
			}
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['rate'] <=> $a['rate'];
			}
		);
		return array_slice( $rows, 0, 20 );
	}
}
