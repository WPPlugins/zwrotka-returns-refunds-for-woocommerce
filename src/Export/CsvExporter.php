<?php
/**
 * CSV export of requests.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Export;

use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Reports\ReportQuery;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the requests as a CSV Excel opens correctly (BOM, semicolon).
 */
final class CsvExporter {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::action(), array( __CLASS__, 'handle' ) );
	}

	/**
	 * Admin-post action (also the nonce action).
	 *
	 * @return string
	 */
	public static function action(): string {
		return Prefix::hook( 'export_csv' );
	}

	/**
	 * Filter name to query parameter: type, status and overdue use the same prefixed names as the request list.
	 *
	 * @param string $name type|status|overdue|from|to.
	 * @return string
	 */
	public static function param( string $name ): string {
		return in_array( $name, array( 'from', 'to' ), true ) ? $name : Prefix::hook( $name );
	}

	/**
	 * Download link with a nonce.
	 *
	 * @param array $filters type, status, from, to, overdue.
	 * @return string
	 */
	public static function url( array $filters ): string {
		$query = array( 'action' => self::action() );
		foreach ( array_filter( $filters ) as $name => $value ) {
			$query[ self::param( (string) $name ) ] = $value;
		}
		return wp_nonce_url( add_query_arg( $query, admin_url( 'admin-post.php' ) ), self::action() );
	}

	/**
	 * Admin-post handler: capability, nonce, then the download.
	 */
	public static function handle(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::action() );
		self::stream( self::filters_from_query( wp_unslash( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce checked above, sanitized in filters_from_query().
	}

	/**
	 * Filters from query parameters (the request list's prefixed names).
	 *
	 * @param array $query Parameters.
	 * @return array
	 */
	public static function filters_from_query( array $query ): array {
		$get     = static function ( string $name ) use ( $query ): string {
			return isset( $query[ self::param( $name ) ] ) ? sanitize_text_field( (string) $query[ self::param( $name ) ] ) : '';
		};
		$filters = array(
			'type'    => sanitize_key( $get( 'type' ) ),
			'status'  => sanitize_key( $get( 'status' ) ),
			'from'    => self::date( $get( 'from' ) ),
			'to'      => self::date( $get( 'to' ) ),
			'overdue' => '' !== $get( 'overdue' ),
		);
		if ( '' !== $filters['from'] && '' !== $filters['to'] ) {
			list( $filters['from'], $filters['to'] ) = ReportQuery::range( $filters['from'], $filters['to'] );
		}
		return $filters;
	}

	/**
	 * A Y-m-d date or an empty string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function date( $value ): string {
		$value = sanitize_text_field( (string) $value );
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return $date && $date->format( 'Y-m-d' ) === $value ? $value : '';
	}

	/**
	 * Write the CSV. Without a handle it is a download: headers, php://output and exit.
	 *
	 * @param array         $filters type, status, from, to (Y-m-d), overdue.
	 * @param resource|null $handle  Target stream (tests).
	 */
	public static function stream( array $filters, $handle = null ): void {
		$download = null === $handle;
		if ( $download ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'zwrotka-requests-' . wp_date( 'Y-m-d' ) . '.csv' ) . '"' );
			$handle = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		}
		/**
		 * Filters the CSV delimiter (Excel in Polish locales expects a semicolon).
		 *
		 * @param string $delimiter Delimiter.
		 */
		$delimiter = (string) apply_filters( Prefix::hook( 'csv_delimiter' ), ';' );
		$delimiter = '' === $delimiter ? ';' : $delimiter[0];
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fputcsv(
			$handle,
			array(
				__( 'Number', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Order', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Type', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Status', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Submitted', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Customer', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'E-mail', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Items', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Refund paid', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Deadline', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
			$delimiter,
			'"',
			''
		);
		$refunds = new RefundService();
		foreach ( ReportQuery::requests( $filters ) as $request ) {
			fputcsv( $handle, self::row( $request, $refunds ), $delimiter, '"', '' );
		}
		if ( $download ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			exit;
		}
	}

	/**
	 * One guarded row.
	 *
	 * @param Request       $request Request.
	 * @param RefundService $refunds Refund service.
	 * @return string[]
	 */
	private static function row( Request $request, RefundService $refunds ): array {
		$order = wc_get_order( $request->order_id() );
		$items = array();
		foreach ( $request->items() as $item_id => $qty ) {
			$item    = $order ? $order->get_item( (int) $item_id ) : false;
			$items[] = ( $item ? $item->get_name() : '#' . $item_id ) . ' × ' . $qty;
		}
		$due = DeadlineGuard::due_at( $request );
		return array_map(
			array( __CLASS__, 'guard' ),
			array(
				$request->number(),
				$order ? $order->get_order_number() : (string) $request->order_id(),
				RequestType::labels()[ $request->type() ] ?? $request->type(),
				RequestStatus::labels()[ $request->status() ] ?? $request->status(),
				wp_date( 'Y-m-d H:i', $request->submitted_at()->getTimestamp() ),
				$request->customer_name(),
				$request->customer_email(),
				implode( '; ', $items ),
				$request->reason(),
				number_format( $refunds->paid( $request ), 2, '.', '' ),
				null === $due ? '' : wp_date( 'Y-m-d', $due ),
			)
		);
	}

	/**
	 * CSV-injection guard: a cell Excel would read as a formula gets a leading apostrophe.
	 *
	 * @param string $cell Cell.
	 * @return string
	 */
	public static function guard( $cell ): string {
		$cell = (string) $cell;
		return '' !== $cell && false !== strpos( "=+-@\t\r", $cell[0] ) ? "'" . $cell : $cell;
	}
}
