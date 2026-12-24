<?php
/**
 * Store-credit ledger.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Wallet;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Support\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only ledger: credit (+), debit (-), reversal (+). The balance is always the sum of the rows.
 *
 * Writes for one user are serialized with a named MySQL lock (GET_LOCK), which is held by the connection and
 * therefore works the same inside and outside a transaction; the balance is read with a locking read so it is
 * never a stale snapshot.
 */
final class WalletLedger {

	const DB_VERSION = '1';

	/**
	 * Create or update the table.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = Prefix::table( 'wallet' );
		dbDelta(
			"CREATE TABLE {$table} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	user_id bigint(20) unsigned NOT NULL,
	amount decimal(19,4) NOT NULL,
	type varchar(20) NOT NULL,
	source varchar(40) NOT NULL DEFAULT '',
	request_id bigint(20) unsigned NULL,
	order_id bigint(20) unsigned NULL,
	note text NULL,
	created_at datetime NOT NULL,
	PRIMARY KEY  (id),
	KEY user_id (user_id),
	KEY order_id (order_id),
	KEY request_id (request_id)
) {$wpdb->get_charset_collate()};"
		);
		update_option( Prefix::option( 'wallet_db' ), self::DB_VERSION );
	}

	/**
	 * Install when the stored schema version differs (plugins_loaded).
	 */
	public static function maybe_install(): void {
		if ( get_option( Prefix::option( 'wallet_db' ) ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Decimals of the amounts.
	 *
	 * @return int
	 */
	private static function dec(): int {
		return wc_get_price_decimals();
	}

	/**
	 * Name of the user's write lock.
	 *
	 * @param int $user_id User.
	 * @return string
	 */
	public static function lock_name( int $user_id ): string {
		return Lock::name( 'wallet:' . $user_id );
	}

	/**
	 * Run a callback while holding the user's lock.
	 *
	 * @param int      $user_id User.
	 * @param callable $callback Callback.
	 * @return mixed|\WP_Error Callback result, or wallet_busy.
	 */
	private static function locked( int $user_id, callable $callback ) {
		/**
		 * Filters how many seconds a wallet write waits for a parallel one.
		 *
		 * @param int $seconds Seconds.
		 */
		$wait   = max( 0, (int) apply_filters( Prefix::hook( 'wallet_lock_timeout' ), 5 ) );
		$result = Lock::with( 'wallet:' . $user_id, $callback, $wait );
		if ( is_wp_error( $result ) && 'busy' === $result->get_error_code() ) {
			return new \WP_Error( 'wallet_busy', __( 'The store credit is being used right now. Please try again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return $result;
	}

	/**
	 * Sum of the user's rows (locking read: current data, never a snapshot).
	 *
	 * @param int  $user_id User.
	 * @param bool $lock    Use FOR UPDATE.
	 * @return float
	 */
	private static function sum( int $user_id, bool $lock ): float {
		global $wpdb;
		$table = Prefix::table( 'wallet' );
		if ( $lock ) {
			$val = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount), 0) FROM %i WHERE user_id = %d FOR UPDATE', $table, $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$val = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount), 0) FROM %i WHERE user_id = %d', $table, $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		return round( (float) $val, self::dec() );
	}

	/**
	 * Current balance.
	 *
	 * @param int $user_id User.
	 * @return float
	 */
	public static function balance( int $user_id ): float {
		return $user_id > 0 ? self::sum( $user_id, false ) : 0.0;
	}

	/**
	 * Insert a row; must be called under the user's lock.
	 *
	 * @param array $row Columns.
	 * @return int Row ID, 0 on failure.
	 */
	private static function insert( array $row ): int {
		global $wpdb;
		$row['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$row['amount']     = number_format( round( (float) $row['amount'], self::dec() ), 4, '.', '' );
		$ok                = $wpdb->insert( Prefix::table( 'wallet' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Add credit, once per (request, source).
	 *
	 * @param int    $user_id    User.
	 * @param float  $amount     Positive amount.
	 * @param string $source     Source slug.
	 * @param int    $request_id Request (0 = none).
	 * @param int    $order_id   Order the credit comes from (0 = none).
	 * @return int Row ID, 0 when refused or on failure.
	 */
	public static function credit( int $user_id, float $amount, string $source, int $request_id, int $order_id = 0 ): int {
		global $wpdb;
		$amount = round( $amount, self::dec() );
		if ( $user_id < 1 || $amount <= 0 ) {
			return 0;
		}
		$id = self::locked(
			$user_id,
			static function () use ( $wpdb, $user_id, $amount, $source, $request_id, $order_id ) {
				if ( $request_id > 0 ) {
					$existing = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->prepare(
							"SELECT id FROM %i WHERE type = 'credit' AND user_id = %d AND source = %s AND request_id = %d ORDER BY id LIMIT 1",
							Prefix::table( 'wallet' ),
							$user_id,
							$source,
							$request_id
						)
					);
					if ( $existing ) {
						return $existing;
					}
				}
				return self::insert(
					array(
						'user_id'    => $user_id,
						'amount'     => $amount,
						'type'       => 'credit',
						'source'     => $source,
						'request_id' => $request_id > 0 ? $request_id : null,
						'order_id'   => $order_id > 0 ? $order_id : null,
					)
				);
			}
		);
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	/**
	 * Spend credit on an order, once per order.
	 *
	 * @param int   $user_id  User.
	 * @param float $amount   Positive amount.
	 * @param int   $order_id Order.
	 * @return int|\WP_Error Row ID.
	 */
	public static function debit( int $user_id, float $amount, int $order_id ) {
		global $wpdb;
		$amount = round( $amount, self::dec() );
		if ( $user_id < 1 || $amount <= 0 ) {
			return new \WP_Error( 'invalid_amount', __( 'The amount must be greater than zero.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return self::locked(
			$user_id,
			static function () use ( $user_id, $amount, $order_id ) {
				$active = self::active_debit( $order_id );
				if ( $active ) {
					return $active['id'];
				}
				if ( self::sum( $user_id, true ) < $amount ) {
					return new \WP_Error( 'insufficient_balance', __( 'The store credit balance is too low.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				$id = self::insert(
					array(
						'user_id'  => $user_id,
						'amount'   => -$amount,
						'type'     => 'debit',
						'source'   => 'order',
						'order_id' => $order_id,
					)
				);
				return $id ? $id : new \WP_Error( 'wallet_db', __( 'The store credit could not be saved.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
		);
	}

	/**
	 * The order's debit that has not been given back yet (a debit is cancelled by the next reversal).
	 *
	 * @param int $order_id Order.
	 * @return array{id:int,user_id:int,amount:float}|null Amount is positive.
	 */
	public static function active_debit( int $order_id ) {
		global $wpdb;
		$table  = Prefix::table( 'wallet' );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, type, amount FROM %i WHERE order_id = %d AND type IN ('debit', 'reversal') ORDER BY id", $table, $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$active = array();
		foreach ( (array) $rows as $row ) {
			if ( 'debit' === $row->type ) {
				$active[] = array(
					'id'      => (int) $row->id,
					'user_id' => (int) $row->user_id,
					'amount'  => abs( (float) $row->amount ),
				);
			} else {
				array_pop( $active );
			}
		}
		return $active ? end( $active ) : null;
	}

	/**
	 * Part of the order's active debit not given back yet by withdrawal returns (order_return credits after the debit).
	 *
	 * @param int $order_id Order.
	 * @return float
	 */
	public static function unreturned( int $order_id ): float {
		global $wpdb;
		$debit = self::active_debit( $order_id );
		if ( ! $debit ) {
			return 0.0;
		}
		$table    = Prefix::table( 'wallet' );
		$returned = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE type = 'credit' AND source = 'order_return' AND order_id = %d AND id > %d", $table, $order_id, $debit['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return max( 0.0, round( $debit['amount'] - $returned, self::dec() ) );
	}

	/**
	 * Give back what an order spent and was not returned yet, once per debit (a zero reversal still closes the debit).
	 *
	 * @param int $order_id Order.
	 * @return int Reversal row ID, 0 when there was nothing to give back.
	 */
	public static function reverse_order( int $order_id ): int {
		$debit = self::active_debit( $order_id );
		if ( ! $debit ) {
			return 0;
		}
		$id = self::locked(
			$debit['user_id'],
			static function () use ( $order_id ) {
				$debit = self::active_debit( $order_id );
				if ( ! $debit ) {
					return 0;
				}
				return self::insert(
					array(
						'user_id'  => $debit['user_id'],
						'amount'   => self::unreturned( $order_id ),
						'type'     => 'reversal',
						'source'   => 'order',
						'order_id' => $order_id,
					)
				);
			}
		);
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	/**
	 * Row of the credit given for a request and source, 0 when none.
	 *
	 * @param int    $request_id Request.
	 * @param string $source     Source slug.
	 * @return int
	 */
	public static function request_credit_id( int $request_id, string $source ): int {
		global $wpdb;
		$table = Prefix::table( 'wallet' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE type = 'credit' AND source = %s AND request_id = %d ORDER BY id LIMIT 1", $table, $source, $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Credit already given for a request (counts as paid out).
	 *
	 * @param int    $request_id Request.
	 * @param string $source     Only this source ('' = all).
	 * @return float
	 */
	public static function credited_for_request( int $request_id, string $source = '' ): float {
		global $wpdb;
		$table = Prefix::table( 'wallet' );
		if ( '' !== $source ) {
			$val = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE type = 'credit' AND request_id = %d AND source = %s", $table, $request_id, $source ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$val = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE type = 'credit' AND request_id = %d", $table, $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		return round( (float) $val, self::dec() );
	}

	/**
	 * Rows of a user, newest first.
	 *
	 * @param int $user_id User.
	 * @param int $limit   Max rows.
	 * @return array<int,array{id:int,amount:float,type:string,source:string,request_id:int,order_id:int,created_at:string}>
	 */
	public static function history( int $user_id, int $limit = 50 ): array {
		global $wpdb;
		$table = Prefix::table( 'wallet' );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, amount, type, source, request_id, order_id, created_at FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d', $table, $user_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array_map(
			static function ( $row ) {
				return array(
					'id'         => (int) $row['id'],
					'amount'     => (float) $row['amount'],
					'type'       => (string) $row['type'],
					'source'     => (string) $row['source'],
					'request_id' => (int) $row['request_id'],
					'order_id'   => (int) $row['order_id'],
					'created_at' => (string) $row['created_at'],
				);
			},
			(array) $rows
		);
	}
}
