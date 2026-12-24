<?php
/**
 * Request statuses.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Logical status keys and their (max 20 chars) post_status slugs.
 */
final class RequestStatus {

	const REGISTERED        = 'registered';
	const NEW               = 'new';
	const IN_REVIEW         = 'in_review';
	const ACCEPTED          = 'accepted';
	const AWAITING_SHIPMENT = 'awaiting_shipment';
	const IN_TRANSIT        = 'in_transit';
	const RECEIVED          = 'received';
	const COMPLETED         = 'completed';
	const REJECTED          = 'rejected';
	const CANCELLED         = 'cancelled';
	const IN_REPAIR         = 'in_repair';
	const REPAIRED          = 'repaired';

	/** Key prefix of shop-defined statuses. */
	const CUSTOM_PREFIX = 'c_';

	/**
	 * Shop-defined statuses by key (one load per request, reset when the option changes).
	 *
	 * @var array<string,array>|null
	 */
	private static $custom = null;

	/**
	 * Longest custom slug: post_status holds 20 characters in total, prefix and 'c_' included.
	 *
	 * @return int
	 */
	public static function max_slug_length(): int {
		return 20 - strlen( Prefix::STATUS ) - strlen( self::CUSTOM_PREFIX );
	}

	/**
	 * Forget the loaded custom statuses.
	 */
	public static function forget(): void {
		self::$custom = null;
	}

	/**
	 * Shop-defined statuses: key => slug, label, color, notify_customer, after, to, types, goods_received.
	 *
	 * @return array<string,array>
	 */
	public static function custom(): array {
		if ( null === self::$custom ) {
			self::$custom = array();
			$stored       = get_option( Prefix::option( 'custom_statuses' ), array() );
			foreach ( is_array( $stored ) ? $stored : array() as $row ) {
				if ( ! is_array( $row ) || empty( $row['slug'] ) || ! is_string( $row['slug'] ) ) {
					continue;
				}
				$key                  = self::CUSTOM_PREFIX . $row['slug'];
				self::$custom[ $key ] = array(
					'slug'            => $row['slug'],
					'label'           => (string) ( $row['label'] ?? $row['slug'] ),
					'color'           => (string) sanitize_hex_color( (string) ( $row['color'] ?? '' ) ),
					'notify_customer' => ! empty( $row['notify_customer'] ),
					'after'           => array_values( array_map( 'strval', (array) ( $row['after'] ?? array() ) ) ),
					'to'              => array_values( array_map( 'strval', (array) ( $row['to'] ?? array() ) ) ),
					'types'           => array_values( array_map( 'strval', (array) ( $row['types'] ?? array() ) ) ),
					'goods_received'  => ! empty( $row['goods_received'] ),
				);
			}
		}
		return self::$custom;
	}

	/**
	 * Whether the key is a shop-defined status.
	 *
	 * @param string $key Status key.
	 * @return bool
	 */
	public static function is_custom( string $key ): bool {
		return isset( self::custom()[ $key ] );
	}

	/**
	 * Whether the customer is e-mailed when a request enters the status (always, for built-in ones).
	 *
	 * @param string $key Status key.
	 * @return bool
	 */
	public static function notifies( string $key ): bool {
		return ! self::is_custom( $key ) || self::custom()[ $key ]['notify_customer'];
	}

	/**
	 * Label with the colour of a custom status as a badge (plain escaped label for built-in ones). Escaped.
	 *
	 * @param string $key Status key.
	 * @return string
	 */
	public static function badge( string $key ): string {
		$label = esc_html( self::labels()[ $key ] ?? $key );
		$color = self::custom()[ $key ]['color'] ?? '';
		if ( '' === $color ) {
			return $label;
		}
		$hex  = ltrim( strlen( $color ) === 4 ? preg_replace( '/(.)/', '$1$1', substr( $color, 1 ) ) : $color, '#' );
		$luma = 0.299 * hexdec( substr( $hex, 0, 2 ) ) + 0.587 * hexdec( substr( $hex, 2, 2 ) ) + 0.114 * hexdec( substr( $hex, 4, 2 ) );
		return sprintf(
			'<span style="background:%s;color:%s;padding:2px 8px;border-radius:3px;display:inline-block">%s</span>',
			esc_attr( $color ),
			$luma > 150 ? '#1d2327' : '#ffffff',
			$label
		);
	}

	/**
	 * Short post_status code per key (Prefix::STATUS + code must be <= 20 chars).
	 *
	 * @return array<string,string>
	 */
	private static function codes(): array {
		$custom = array_combine( array_keys( self::custom() ), array_keys( self::custom() ) );
		return $custom + array(
			self::REGISTERED        => 'registered',
			self::NEW               => 'new',
			self::IN_REVIEW         => 'review',
			self::ACCEPTED          => 'accepted',
			self::AWAITING_SHIPMENT => 'await-ship',
			self::IN_TRANSIT        => 'transit',
			self::RECEIVED          => 'received',
			self::COMPLETED         => 'completed',
			self::REJECTED          => 'rejected',
			self::CANCELLED         => 'cancelled',
			self::IN_REPAIR         => 'in-repair',
			self::REPAIRED          => 'repaired',
		);
	}

	/**
	 * Status keys.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::codes() );
	}

	/**
	 * Key to post_status.
	 *
	 * @param string $key Status key.
	 * @return string
	 */
	public static function to_post_status( string $key ): string {
		return Prefix::STATUS . ( self::codes()[ $key ] ?? $key );
	}

	/**
	 * Post status to key (empty when unknown).
	 *
	 * @param string $post_status post_status.
	 * @return string
	 */
	public static function from_post_status( string $post_status ): string {
		$key = array_search( substr( $post_status, strlen( Prefix::STATUS ) ), self::codes(), true );
		return 0 === strpos( $post_status, Prefix::STATUS ) && false !== $key ? $key : '';
	}

	/**
	 * Every post_status of the plugin.
	 *
	 * @return string[]
	 */
	public static function post_statuses(): array {
		return array_map( array( self::class, 'to_post_status' ), self::all() );
	}

	/**
	 * Statuses that do not reserve quantity.
	 *
	 * @return string[]
	 */
	public static function inactive(): array {
		return array( self::REJECTED, self::CANCELLED );
	}

	/**
	 * Human labels.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		$custom = array();
		// Read again each time so a translated option value follows the current locale; only the structure is cached.
		$stored = get_option( Prefix::option( 'custom_statuses' ), array() );
		$fresh  = is_array( $stored ) ? array_column( array_filter( $stored, 'is_array' ), 'label', 'slug' ) : array();
		foreach ( self::custom() as $key => $row ) {
			$custom[ $key ] = (string) ( $fresh[ $row['slug'] ] ?? $row['label'] );
		}
		return array(
			self::REGISTERED        => __( 'Registered', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::NEW               => __( 'New', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::IN_REVIEW         => __( 'In review', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::ACCEPTED          => __( 'Accepted', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::AWAITING_SHIPMENT => __( 'Awaiting shipment', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::IN_TRANSIT        => __( 'In transit', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::RECEIVED          => __( 'Received', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::COMPLETED         => __( 'Completed', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::REJECTED          => __( 'Rejected', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::CANCELLED         => __( 'Cancelled', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::IN_REPAIR         => __( 'In repair', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::REPAIRED          => __( 'Repaired', 'zwrotka-returns-refunds-for-woocommerce' ),
		) + $custom;
	}

	/**
	 * Allowed transitions: from => to[]. With a type, the repair statuses are dropped for every type but repair.
	 *
	 * @param string $type Request type ('' = unfiltered).
	 * @return array<string,string[]>
	 */
	public static function allowed_transitions( string $type = '' ): array {
		$map = array(
			self::REGISTERED        => array( self::AWAITING_SHIPMENT, self::RECEIVED, self::COMPLETED, self::REJECTED, self::CANCELLED ),
			self::NEW               => array( self::IN_REVIEW, self::ACCEPTED, self::REJECTED, self::CANCELLED ),
			self::IN_REVIEW         => array( self::ACCEPTED, self::REJECTED, self::CANCELLED ),
			self::ACCEPTED          => array( self::AWAITING_SHIPMENT, self::RECEIVED, self::IN_REPAIR, self::COMPLETED, self::CANCELLED ),
			self::AWAITING_SHIPMENT => array( self::IN_TRANSIT, self::RECEIVED, self::CANCELLED ),
			self::IN_TRANSIT        => array( self::RECEIVED ),
			self::RECEIVED          => array( self::IN_REPAIR, self::COMPLETED ),
			self::IN_REPAIR         => array( self::REPAIRED, self::CANCELLED ),
			self::REPAIRED          => array( self::COMPLETED ),
		);
		/**
		 * Filters the status transition map.
		 *
		 * @param array<string,string[]> $map Transitions.
		 */
		$filtered = apply_filters( Prefix::hook( 'statuses' ), $map );
		$filtered = self::with_custom( is_array( $filtered ) ? $filtered : $map, $type );
		if ( '' === $type || 'repair' === $type ) {
			return $filtered;
		}
		foreach ( $filtered as $from => $targets ) {
			$filtered[ $from ] = array_values( array_diff( $targets, array( self::IN_REPAIR, self::REPAIRED ) ) );
		}
		return $filtered;
	}

	/**
	 * Add the shop-defined statuses to a transition map: edges in from "after", edges out to "to". With a type, only the
	 * statuses open to it. They are always intermediate: nothing is added out of a closing status.
	 *
	 * @param array<string,string[]> $map  Transitions.
	 * @param string                 $type Request type ('' = every custom status).
	 * @return array<string,string[]>
	 */
	private static function with_custom( array $map, string $type ): array {
		$open = array();
		foreach ( self::custom() as $key => $row ) {
			if ( '' === $type || ! $row['types'] || in_array( $type, $row['types'], true ) ) {
				$open[] = $key;
			}
		}
		// A custom status closed to the type is neither an entry nor an exit for it.
		$usable = array_diff( array_keys( self::codes() ), array_diff( array_keys( self::custom() ), $open ) );
		$closed = array( self::COMPLETED, self::REJECTED, self::CANCELLED );
		foreach ( $open as $key ) {
			$row = self::custom()[ $key ];
			foreach ( array_diff( array_intersect( $row['after'], $usable ), $closed, array( $key ) ) as $from ) {
				$map[ $from ] = array_values( array_unique( array_merge( $map[ $from ] ?? array(), array( $key ) ) ) );
			}
			// Rejection is never reachable from a custom status.
			$map[ $key ] = array_values( array_unique( array_merge( $map[ $key ] ?? array(), array_diff( array_intersect( $row['to'], $usable ), array( $key, self::REJECTED ) ) ) ) );
		}
		return $map;
	}
}
