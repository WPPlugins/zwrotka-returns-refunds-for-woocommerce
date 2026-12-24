<?php
/**
 * Reports screen.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Reports;

use WebAsedi\Zwrotka\Export\CsvExporter;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Returns > Reports: date range form, numbers, summary tiles and bar tables.
 */
final class ReportsPage {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Menu slug.
	 *
	 * @return string
	 */
	private static function slug(): string {
		return Prefix::css( 'reports' );
	}

	/**
	 * Submenu under WooCommerce, next to the Returns list.
	 */
	public static function menu(): void {
		add_submenu_page( Prefix::DASH, __( 'Returns reports', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Returns reports', 'zwrotka-returns-refunds-for-woocommerce' ), Prefix::capability(), self::slug(), array( __CLASS__, 'render' ) );
	}

	/**
	 * Styles, on this screen only.
	 */
	public static function enqueue(): void {
		if ( isset( $_GET['page'] ) && self::slug() === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			wp_enqueue_style( Prefix::css( 'admin' ), WA_ZWROTKA_URL . 'assets/css/admin.css', array(), WA_ZWROTKA_VERSION );
		}
	}

	/**
	 * Screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		// Read-only GET filters, sanitized and validated as dates.
		$to                = isset( $_GET['to'] ) ? CsvExporter::date( sanitize_text_field( wp_unslash( $_GET['to'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from              = isset( $_GET['from'] ) ? CsvExporter::date( sanitize_text_field( wp_unslash( $_GET['from'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$to                = '' !== $to ? $to : wp_date( 'Y-m-d' );
		$from              = '' !== $from ? $from : ( new \DateTimeImmutable( $to, wp_timezone() ) )->modify( '-29 days' )->format( 'Y-m-d' );
		list( $from, $to ) = ReportQuery::range( $from, $to );
		$data              = ( new ReportQuery() )->summary( new \DateTimeImmutable( $from, wp_timezone() ), new \DateTimeImmutable( $to, wp_timezone() ) );

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Returns reports', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h1>';
		SettingsPage::form_button();
		echo '<hr class="wp-header-end">';

		echo '<div class="' . esc_attr( Prefix::css( 'card' ) . ' ' . Prefix::css( 'filters' ) ) . '"><p>';
		$today = wp_date( 'Y-m-d' );
		foreach ( array( 30, 90, 365 ) as $days ) {
			$start = ( new \DateTimeImmutable( $today, wp_timezone() ) )->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
			$url   = add_query_arg(
				array(
					'page' => self::slug(),
					'from' => $start,
					'to'   => $today,
				),
				admin_url( 'admin.php' )
			);
			/* translators: %d: number of days. */
			printf( '<a class="button%s" href="%s">%s</a> ', $start === $from && $today === $to ? ' button-primary' : '', esc_url( $url ), esc_html( sprintf( __( 'Last %d days', 'zwrotka-returns-refunds-for-woocommerce' ), $days ) ) );
		}
		echo '</p>';
		printf(
			'<form method="get"><input type="hidden" name="page" value="%1$s"><label>%2$s <input type="date" name="from" value="%3$s"></label> <label>%4$s <input type="date" name="to" value="%5$s"></label> <button class="button">%6$s</button> <a class="button" href="%7$s">%8$s</a></form></div>',
			esc_attr( self::slug() ),
			esc_html__( 'From', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_attr( $from ),
			esc_html__( 'To', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_attr( $to ),
			esc_html__( 'Show', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_url(
				CsvExporter::url(
					array(
						'from' => $from,
						'to'   => $to,
					)
				)
			),
			esc_html__( 'Export CSV', 'zwrotka-returns-refunds-for-woocommerce' )
		);

		$tiles = array(
			__( 'Requests', 'zwrotka-returns-refunds-for-woocommerce' ) => number_format_i18n( $data['total'] ),
			__( 'Refunded', 'zwrotka-returns-refunds-for-woocommerce' ) => wp_strip_all_tags( wc_price( $data['refund_value'] ) ),
			__( 'Average handling time (days)', 'zwrotka-returns-refunds-for-woocommerce' ) => null === $data['avg_handling_days'] ? '—' : number_format_i18n( $data['avg_handling_days'], 1 ),
		);
		echo '<div class="' . esc_attr( Prefix::css( 'tiles' ) ) . '">';
		foreach ( $tiles as $label => $value ) {
			// wc_price() returns entities; esc_html() keeps them as they are.
			echo '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong></div>';
		}
		echo '</div>';

		if ( ! $data['total'] ) {
			echo '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '"><p>' . esc_html__( 'No requests in this period. Charts appear when customers start filing them.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div></div>';
			return;
		}

		$types = array();
		foreach ( $data['by_type'] as $key => $count ) {
			$types[ RequestType::labels()[ $key ] ?? $key ] = $count;
		}
		$statuses = array();
		foreach ( $data['by_status'] as $key => $count ) {
			$statuses[ RequestStatus::labels()[ $key ] ?? $key ] = $count;
		}
		$reasons = array();
		foreach ( $data['reasons'] as $row ) {
			$reasons[ $row['reason'] ] = $row['count'];
		}
		$products = array();
		foreach ( $data['products'] as $row ) {
			$products[ $row['name'] . ' (' . $row['requested'] . '/' . $row['sold'] . ')' ] = round( $row['rate'] * 100, 1 );
		}
		/* translators: %d: minimum number of units sold. */
		$note = sprintf( __( 'Products with at least %d units sold in this period.', 'zwrotka-returns-refunds-for-woocommerce' ), ReportQuery::MIN_SOLD );
		echo '<div class="' . esc_attr( Prefix::css( 'grid' ) ) . '">';
		// Every value is escaped inside chart().
		echo self::chart( __( 'Requests by type', 'zwrotka-returns-refunds-for-woocommerce' ), array_filter( $types ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::chart( __( 'Requests by status', 'zwrotka-returns-refunds-for-woocommerce' ), array_filter( $statuses ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::chart( __( 'Top reasons', 'zwrotka-returns-refunds-for-woocommerce' ), $reasons ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::chart( __( 'Return rate by product (%)', 'zwrotka-returns-refunds-for-woocommerce' ), $products, $note ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div></div>';
	}

	/**
	 * Card with horizontal bars. It is one table, so the numbers are readable without the bars.
	 *
	 * @param string              $title Title.
	 * @param array<string,mixed> $rows  Label => value.
	 * @param string              $note  Short explanation under the title.
	 * @return string Escaped HTML.
	 */
	public static function chart( string $title, array $rows, string $note = '' ): string {
		$html = '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '"><h2>' . esc_html( $title ) . '</h2>';
		if ( '' !== $note ) {
			$html .= '<p class="description">' . esc_html( $note ) . '</p>';
		}
		if ( ! $rows ) {
			return $html . '<p>' . esc_html__( 'No data in this range.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
		}
		$max   = max( 1, max( array_map( 'floatval', $rows ) ) );
		$html .= '<table class="' . esc_attr( Prefix::css( 'bars' ) ) . '"><tbody>';
		foreach ( $rows as $label => $value ) {
			$html .= sprintf(
				'<tr><th scope="row">%1$s</th><td aria-hidden="true"><span style="width:%2$d%%"></span></td><td>%3$s</td></tr>',
				esc_html( (string) $label ),
				(int) round( 100 * (float) $value / $max ),
				esc_html( (string) $value )
			);
		}
		return $html . '</tbody></table></div>';
	}
}
