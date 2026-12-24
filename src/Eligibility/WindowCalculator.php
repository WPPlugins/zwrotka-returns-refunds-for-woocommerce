<?php
/**
 * Withdrawal / complaint window.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Eligibility;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Settings\ProductFields;

defined( 'ABSPATH' ) || exit;

/**
 * Computes when the window starts and ends.
 */
final class WindowCalculator {

	/**
	 * Window start per the withdrawal_start setting; null when not known yet.
	 *
	 * The delivered_at order meta is a UTC Unix timestamp (written by courier integrations).
	 *
	 * @param \WC_Order $order Order.
	 * @return \DateTimeImmutable|null
	 */
	public function start_date( \WC_Order $order ): ?\DateTimeImmutable {
		$mode = Options::get( 'withdrawal_start' );
		$ts   = null;
		if ( 'delivered' === $mode ) {
			$meta = $order->get_meta( Prefix::meta( 'delivered_at' ) );
			$ts   = is_numeric( $meta ) && $meta > 0 ? (int) $meta : null;
		}
		if ( null === $ts && 'order_date' !== $mode ) {
			$ts = $order->get_date_completed() ? $order->get_date_completed()->getTimestamp() : null;
		}
		if ( 'order_date' === $mode ) {
			$ts = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : null;
		}
		$date = null === $ts ? null : ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );

		/**
		 * Filters the window start date.
		 *
		 * @param \DateTimeImmutable|null $date  Start or null.
		 * @param \WC_Order               $order Order.
		 */
		$date = apply_filters( Prefix::hook( 'window_start_date' ), $date, $order );
		return $date instanceof \DateTimeInterface ? ( new \DateTimeImmutable( '@' . $date->getTimestamp() ) )->setTimezone( wp_timezone() ) : null;
	}

	/**
	 * Last moment (23:59:59, store timezone) to file the request; null when the clock does not run.
	 *
	 * Without $item the latest item deadline counts. Per-product/category days apply to withdrawal only.
	 * Cancellation has no deadline.
	 *
	 * @param \WC_Order                   $order Order.
	 * @param string                      $type  withdrawal|complaint|cancellation.
	 * @param \WC_Order_Item_Product|null $item  Line item.
	 * @param string                      $basis Complaint basis: non_conformity|warranty (warranty: start + the product's warranty months, no legal floor; null without a warranty).
	 * @return \DateTimeImmutable|null
	 */
	public function deadline( \WC_Order $order, string $type, ?\WC_Order_Item_Product $item = null, string $basis = 'non_conformity' ): ?\DateTimeImmutable {
		$start = $this->start_date( $order );
		if ( null !== $start && 'complaint' === $type && 'warranty' === $basis ) {
			$ends = array();
			foreach ( $item ? array( $item ) : array_values( $order->get_items() ) as $one ) {
				$months = $this->warranty_months( $one );
				if ( $months > 0 ) {
					$ends[] = $this->add( $start, $months, 'months' )->setTime( 23, 59, 59 );
				}
			}
			return $ends ? max( $ends ) : null;
		}
		$avail = $this->availability( $type );
		if ( null === $start || ( ! $avail && ! in_array( $type, array( 'withdrawal', 'complaint', 'repair' ), true ) ) ) {
			return null;
		}
		$items = $item ? array( $item ) : array_values( $order->get_items() );
		$ends  = array();
		foreach ( $items ? $items : array( null ) as $one ) {
			// A per-product withdrawal override beats the per-type availability.
			$own   = $avail && 'withdrawal' === $type && $one && null !== $this->override( $one );
			$count = $avail && ! $own ? $avail[1] : $this->days( $order, $type, $one );
			$unit  = $avail && ! $own ? $avail[0] : 'days';
			$end   = $this->add( $start, (int) $count, $unit );
			// Day-based windows run to the end of the last day; hours are exact.
			$ends[] = 'hours' === $unit ? $end : $end->setTime( 23, 59, 59 );
		}
		$end = max( $ends );
		// Legal minimum survives availability settings.
		if ( in_array( $type, array( 'complaint', 'repair' ), true ) ) {
			/**
			 * Filters the minimum complaint period in days (consumer conformity period, 2 years).
			 *
			 * @param int       $days  Days.
			 * @param \WC_Order $order Order.
			 */
			$floor = max( 0, (int) apply_filters( Prefix::hook( 'complaint_min_days' ), 730, $order ) );
			return max( $end, $start->modify( '+' . $floor . ' days' )->setTime( 23, 59, 59 ) );
		}
		if ( 'withdrawal' !== $type ) {
			return $end;
		}
		// Availability settings cannot cut into the period set in the rules (14 days unless the shop lowered it).
		$min   = min( 14, $this->days( $order, $type, $item ) );
		$floor = $start->modify( '+' . $min . ' days' )->setTime( 23, 59, 59 );
		if ( 'order_date' === Options::get( 'withdrawal_start' ) ) {
			// Counting from the order date may lengthen the period, never end it sooner after the goods arrived.
			$goods = $this->goods_date( $order );
			if ( null === $goods ) {
				return null;
			}
			$floor = max( $floor, $goods->modify( '+' . $min . ' days' )->setTime( 23, 59, 59 ) );
		}
		return max( $end, $floor );
	}

	/**
	 * When the goods reached the customer: courier delivery (delivered_at meta), else order completion; null when neither.
	 *
	 * @param \WC_Order $order Order.
	 * @return \DateTimeImmutable|null
	 */
	private function goods_date( \WC_Order $order ): ?\DateTimeImmutable {
		$meta = $order->get_meta( Prefix::meta( 'delivered_at' ) );
		$ts   = is_numeric( $meta ) && $meta > 0 ? (int) $meta : null;
		if ( null === $ts && $order->get_date_completed() ) {
			$ts = $order->get_date_completed()->getTimestamp();
		}
		$date = null === $ts ? null : ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );
		/** This filter is documented in start_date(). */
		$date = apply_filters( Prefix::hook( 'window_start_date' ), $date, $order );
		return $date instanceof \DateTimeInterface ? ( new \DateTimeImmutable( '@' . $date->getTimestamp() ) )->setTimezone( wp_timezone() ) : null;
	}

	/**
	 * Warranty months of an item: product value, else the highest category value (ancestors included), else 0.
	 *
	 * @param \WC_Order_Item_Product $item Item.
	 * @return int
	 */
	public function warranty_months( \WC_Order_Item_Product $item ): int {
		$product = wc_get_product( $item->get_product_id() );
		if ( ! $product ) {
			return 0;
		}
		$own = ProductFields::warranty_months( $product );
		if ( null !== $own ) {
			return $own;
		}
		$values = array( 0 );
		foreach ( CategoryResolver::ids( $product ) as $term_id ) {
			$v = get_term_meta( $term_id, Prefix::meta( 'warranty_months' ), true );
			if ( is_numeric( $v ) ) {
				$values[] = max( 0, (int) $v );
			}
		}
		return max( $values );
	}

	/**
	 * Add a period; months and years stop at the end of the target month (Jan 31 + 1 month = Feb 28).
	 *
	 * @param \DateTimeImmutable $start Start.
	 * @param int                $count Count.
	 * @param string             $unit  hours|days|weeks|months|years.
	 * @return \DateTimeImmutable
	 */
	private function add( \DateTimeImmutable $start, int $count, string $unit ): \DateTimeImmutable {
		if ( ! in_array( $unit, array( 'months', 'years' ), true ) ) {
			return $start->modify( '+' . $count . ' ' . $unit );
		}
		$first = $start->modify( 'first day of this month' )->modify( '+' . ( 'years' === $unit ? $count * 12 : $count ) . ' months' );
		return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), min( (int) $start->format( 'j' ), (int) $first->format( 't' ) ) );
	}

	/**
	 * Configured availability of a type: array( unit, value ), or null when the days setting applies.
	 *
	 * @param string $type Request type.
	 * @return array|null
	 */
	private function availability( string $type ): ?array {
		$value = (int) ( ( (array) Options::get( 'availability_value' ) )[ $type ] ?? 0 );
		$unit  = (string) ( ( (array) Options::get( 'availability_unit' ) )[ $type ] ?? 'days' );
		return $value > 0 ? array( $unit, $value ) : null;
	}

	/**
	 * Days for one item (or the global value when null).
	 *
	 * @param \WC_Order                   $order Order.
	 * @param string                      $type  Request type.
	 * @param \WC_Order_Item_Product|null $item  Item.
	 * @return int
	 */
	private function days( \WC_Order $order, string $type, ?\WC_Order_Item_Product $item ): int {
		if ( in_array( $type, array( 'complaint', 'repair' ), true ) ) {
			$days = (int) Options::get( 'complaint_days' );
		} else {
			$days = max( 1, (int) Options::get( 'withdrawal_days' ) );
			$own  = $item ? $this->override( $item ) : null;
			if ( null !== $own ) {
				$days = max( 1, $own );
			}
		}
		/**
		 * Filters the number of days.
		 *
		 * @param int                         $days  Days.
		 * @param \WC_Order                   $order Order.
		 * @param \WC_Order_Item_Product|null $item  Item.
		 */
		$days = (int) apply_filters( Prefix::hook( $type . '_days' ), $days, $order, $item );
		return 'withdrawal' === $type ? max( 1, $days ) : $days;
	}

	/**
	 * Product override, else the highest category override, else null.
	 *
	 * @param \WC_Order_Item_Product $item Item.
	 * @return int|null
	 */
	private function override( \WC_Order_Item_Product $item ): ?int {
		$product = wc_get_product( $item->get_product_id() );
		if ( ! $product ) {
			return null;
		}
		$own = ProductFields::days( $product );
		if ( null !== $own ) {
			return $own;
		}
		$values = array();
		foreach ( CategoryResolver::ids( $product ) as $term_id ) {
			$v = get_term_meta( $term_id, Prefix::meta( 'days' ), true );
			if ( is_numeric( $v ) ) {
				$values[] = (int) $v;
			}
		}
		return $values ? max( $values ) : null;
	}
}
