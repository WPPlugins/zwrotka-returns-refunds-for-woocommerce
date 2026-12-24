<?php
/**
 * Request list (the CPT's edit.php screen): columns, filters, bulk status change.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Compliance\AbuseSignal;
use WebAsedi\Zwrotka\Export\CsvExporter;
use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Customises the standard post list of the request post type.
 */
final class RequestListTable {

	const BULK_PREFIX = 'zw_status_';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		$type = RequestPostType::POST_TYPE;
		add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'column' ), 10, 2 );
		add_filter( "manage_edit-{$type}_sortable_columns", array( __CLASS__, 'sortable' ) );
		add_filter( 'list_table_primary_column', array( __CLASS__, 'primary_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_filters' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_query' ) );
		add_action( 'manage_posts_extra_tablenav', array( __CLASS__, 'export_button' ) );
		add_filter( 'posts_search', array( __CLASS__, 'search_number' ), 10, 2 );
		add_filter( "bulk_actions-edit-{$type}", array( __CLASS__, 'bulk_actions' ) );
		add_filter( "handle_bulk_actions-edit-{$type}", array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_filter( "views_edit-{$type}", array( __CLASS__, 'views' ) );
	}

	/**
	 * Column id.
	 *
	 * @param string $name Column.
	 * @return string
	 */
	private static function col( string $name ): string {
		return Prefix::hook( $name );
	}

	/**
	 * Replace the default columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ): array {
		$new = isset( $columns['cb'] ) ? array( 'cb' => $columns['cb'] ) : array();
		return $new + array(
			self::col( 'number' )    => __( 'No.', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'order' )     => __( 'Order', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'type' )      => __( 'Type', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'status' )    => __( 'Status', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'customer' )  => __( 'Customer', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'submitted' ) => __( 'Date', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'deadline' )  => __( 'Statutory deadline', 'zwrotka-returns-refunds-for-woocommerce' ),
			self::col( 'rate' )      => __( 'Return rate', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * Sortable date.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public static function sortable( $columns ): array {
		$columns[ self::col( 'submitted' ) ] = array( 'date', true );
		return $columns;
	}

	/**
	 * The number column carries the row actions.
	 *
	 * @param string $column    Default column.
	 * @param string $screen_id Screen ID.
	 * @return string
	 */
	public static function primary_column( $column, $screen_id ): string {
		return 'edit-' . RequestPostType::POST_TYPE === $screen_id ? self::col( 'number' ) : (string) $column;
	}

	/**
	 * Drop quick edit (there is nothing to edit inline).
	 *
	 * @param array    $actions Actions.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public static function row_actions( $actions, $post ): array {
		if ( RequestPostType::POST_TYPE === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'], $actions['trash'] );
		}
		return (array) $actions;
	}

	/**
	 * Cell content.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Request ID.
	 */
	public static function column( $column, $post_id ): void {
		$request = ( new RequestRepository() )->find( (int) $post_id );
		if ( ! $request ) {
			return;
		}
		switch ( $column ) {
			case self::col( 'number' ):
				printf( '<a href="%s"><strong>%s</strong></a>', esc_url( (string) get_edit_post_link( $request->id() ) ), esc_html( $request->number() ) );
				break;
			case self::col( 'order' ):
				$order = wc_get_order( $request->order_id() );
				if ( $order ) {
					printf( '<a href="%s">#%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) );
				}
				break;
			case self::col( 'type' ):
				echo esc_html( RequestType::labels()[ $request->type() ] ?? $request->type() );
				break;
			case self::col( 'status' ):
				echo RequestStatus::badge( $request->status() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge().
				break;
			case self::col( 'customer' ):
				echo esc_html( $request->customer_name() ) . '<br>' . esc_html( $request->customer_email() );
				break;
			case self::col( 'submitted' ):
				echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $request->submitted_at()->getTimestamp() ) );
				break;
			case self::col( 'deadline' ):
				$ts = DeadlineGuard::due_at( $request );
				if ( null === $ts ) {
					echo DeadlineGuard::is_withheld( $request ) ? esc_html__( 'Refund withheld until the goods arrive', 'zwrotka-returns-refunds-for-woocommerce' ) : '&mdash;';
					break;
				}
				printf( '<span%s>%s</span>', $ts < time() ? ' style="color:#b32d2e;font-weight:600"' : '', esc_html( wp_date( get_option( 'date_format' ), $ts ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- static string.
				break;
			case self::col( 'rate' ):
				$badge = AbuseSignal::request_badge( $request );
				echo '' === $badge ? '&mdash;' : '<span style="color:#996800;font-weight:600">' . esc_html( $badge ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped.
				break;
		}//end switch
	}

	/**
	 * Admin search also matches the stored request number.
	 *
	 * @param string    $search SQL search clause.
	 * @param \WP_Query $query  Query.
	 * @return string
	 */
	public static function search_number( $search, $query ): string {
		global $wpdb;
		$term = $query instanceof \WP_Query ? trim( (string) $query->get( 's' ) ) : '';
		if ( '' === $term || ! is_admin() || ! $query->is_main_query() || RequestPostType::POST_TYPE !== $query->get( 'post_type' ) ) {
			return (string) $search;
		}
		$by_number = $wpdb->prepare(
			"{$wpdb->posts}.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s)",
			Prefix::meta( 'number' ),
			'%' . $wpdb->esc_like( $term ) . '%'
		);
		return '' === trim( (string) $search ) ? ' AND ' . $by_number : ' AND ( ' . $by_number . ' OR ( 1=1 ' . $search . ' ) )';
	}

	/**
	 * Type and status filters above the list.
	 *
	 * @param string $post_type Post type.
	 */
	public static function render_filters( $post_type ): void {
		if ( RequestPostType::POST_TYPE !== $post_type ) {
			return;
		}
		$selects = array(
			'type'   => array( __( 'All types', 'zwrotka-returns-refunds-for-woocommerce' ), RequestType::labels() ),
			'status' => array( __( 'All statuses', 'zwrotka-returns-refunds-for-woocommerce' ), RequestStatus::labels() ),
		);
		foreach ( $selects as $name => $def ) {
			$current = isset( $_GET[ self::col( $name ) ] ) ? sanitize_key( wp_unslash( $_GET[ self::col( $name ) ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			printf( '<select name="%s"><option value="">%s</option>', esc_attr( self::col( $name ) ), esc_html( $def[0] ) );
			foreach ( $def[1] as $key => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $current, $key, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- selected() is safe.
			}
			echo '</select>';
		}
	}

	/**
	 * "Export CSV" next to the filters, carrying the current ones.
	 *
	 * @param string $which top|bottom.
	 */
	public static function export_button( $which ): void {
		$screen = get_current_screen();
		if ( 'top' !== $which || ! $screen || 'edit-' . RequestPostType::POST_TYPE !== $screen->id || ! current_user_can( Prefix::capability() ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$filters = array();
		foreach ( array( 'type', 'status', 'overdue' ) as $name ) {
			$filters[ $name ] = isset( $_GET[ self::col( $name ) ] ) ? sanitize_key( wp_unslash( $_GET[ self::col( $name ) ] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification
		printf( '<a class="button button-primary" href="%s">%s</a> ', esc_url( ManualRequestPage::url() ), esc_html__( 'Add return', 'zwrotka-returns-refunds-for-woocommerce' ) );
		printf( '<a class="button" href="%s">%s</a>', esc_url( CsvExporter::url( $filters ) ), esc_html__( 'Export CSV', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Apply the filters to the main list query.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_query( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || RequestPostType::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$type   = isset( $_GET[ self::col( 'type' ) ] ) ? sanitize_key( wp_unslash( $_GET[ self::col( 'type' ) ] ) ) : '';
		$status = isset( $_GET[ self::col( 'status' ) ] ) ? sanitize_key( wp_unslash( $_GET[ self::col( 'status' ) ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		if ( in_array( $type, RequestType::all(), true ) ) {
			$meta   = $query->get( 'meta_query' );
			$meta   = is_array( $meta ) ? $meta : array();
			$meta[] = array(
				'key'   => Prefix::meta( 'type' ),
				'value' => $type,
			);
			$query->set( 'meta_query', $meta );
		}
		if ( in_array( $status, RequestStatus::all(), true ) ) {
			$query->set( 'post_status', RequestStatus::to_post_status( $status ) );
		}
		if ( ! empty( $_GET[ self::col( 'overdue' ) ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$overdue = DeadlineGuard::overdue_ids();
			$query->set( 'post__in', $overdue ? $overdue : array( 0 ) );
		}
	}

	/**
	 * "Overdue" view next to All / Published: complaints and withdrawals past their statutory time.
	 *
	 * @param array $views Views.
	 * @return array
	 */
	public static function views( $views ): array {
		$views                           = (array) $views;
		$count                           = count( DeadlineGuard::overdue_ids() );
		$current                         = ! empty( $_GET[ self::col( 'overdue' ) ] ); // phpcs:ignore WordPress.Security.NonceVerification
		$views[ self::col( 'overdue' ) ] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( admin_url( 'edit.php?post_type=' . RequestPostType::POST_TYPE . '&' . self::col( 'overdue' ) . '=1' ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Overdue', 'zwrotka-returns-refunds-for-woocommerce' ),
			$count
		);
		return $views;
	}

	/**
	 * Bulk "Change status to…" entries. Rejection needs a formal reason, so it is never bulk; nor are statuses nothing leads to,
	 * nor cancelling withdrawals (only the customer can revoke one; the status machine skips them in a mixed list).
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ): array {
		// Bulk edit would write post_status around the status machine; deletion goes through erasure.
		unset( $actions['edit'], $actions['trash'] );
		$type    = isset( $_GET[ self::col( 'type' ) ] ) ? sanitize_key( wp_unslash( $_GET[ self::col( 'type' ) ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$targets = array_unique( array_merge( array(), ...array_values( RequestStatus::allowed_transitions( $type ? $type : 'other' ) ) ) );
		foreach ( RequestStatus::labels() as $key => $label ) {
			if ( RequestStatus::REJECTED !== $key && in_array( $key, $targets, true ) && ! ( RequestStatus::CANCELLED === $key && RequestType::WITHDRAWAL === $type ) ) {
				/* translators: %s: status */
				$actions[ self::BULK_PREFIX . $key ] = sprintf( __( 'Change status to %s', 'zwrotka-returns-refunds-for-woocommerce' ), $label );
			}
		}
		return $actions;
	}

	/**
	 * Apply a bulk status change where the transition is allowed.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action.
	 * @param array  $ids      Post IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ): string {
		if ( 0 !== strpos( (string) $action, self::BULK_PREFIX ) ) {
			return (string) $redirect;
		}
		$to = substr( $action, strlen( self::BULK_PREFIX ) );
		if ( ! current_user_can( Prefix::capability() ) || RequestStatus::REJECTED === $to || ! in_array( $to, RequestStatus::all(), true ) ) {
			return (string) $redirect;
		}
		$changed = 0;
		foreach ( (array) $ids as $id ) {
			if ( true === AdminActions::change_status( (int) $id, $to, array() ) ) {
				++$changed;
			}
		}
		return add_query_arg(
			array(
				self::col( 'changed' ) => $changed,
				self::col( 'skipped' ) => count( (array) $ids ) - $changed,
			),
			$redirect
		);
	}

	/**
	 * "N changed, M skipped" after a bulk change.
	 */
	public static function bulk_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-' . RequestPostType::POST_TYPE !== $screen->id || ! isset( $_GET[ self::col( 'changed' ) ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number changed, 2: number skipped */
					__( '%1$d changed, %2$d skipped (transition not allowed).', 'zwrotka-returns-refunds-for-woocommerce' ),
					absint( wp_unslash( $_GET[ self::col( 'changed' ) ] ) ), // phpcs:ignore WordPress.Security.NonceVerification
					isset( $_GET[ self::col( 'skipped' ) ] ) ? absint( wp_unslash( $_GET[ self::col( 'skipped' ) ] ) ) : 0 // phpcs:ignore WordPress.Security.NonceVerification
				)
			)
		);
	}
}
