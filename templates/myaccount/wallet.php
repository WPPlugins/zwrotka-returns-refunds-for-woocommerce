<?php
/**
 * The customer's store credit. Override in yourtheme/zwrotka/myaccount/wallet.php.
 *
 * @package Zwrotka
 * @var float $balance Current balance.
 * @var array $history Ledger rows (newest first): amount, type, created_at.
 */

defined( 'ABSPATH' ) || exit;
$wa_class = \WebAsedi\Zwrotka\Prefix::css( 'wallet' );
$wa_types = array(
	'credit'   => __( 'Credit', 'zwrotka-returns-refunds-for-woocommerce' ),
	'debit'    => __( 'Used in an order', 'zwrotka-returns-refunds-for-woocommerce' ),
	'reversal' => __( 'Returned from an order', 'zwrotka-returns-refunds-for-woocommerce' ),
);
?>
<section class="<?php echo esc_attr( $wa_class ); ?>">
	<h3><?php esc_html_e( 'Store credit', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h3>
	<p>
		<?php esc_html_e( 'Balance:', 'zwrotka-returns-refunds-for-woocommerce' ); ?>
		<strong><?php echo wp_kses_post( wc_price( $balance ) ); ?></strong>
	</p>
	<table class="shop_table <?php echo esc_attr( $wa_class ); ?>__history">
		<tbody>
		<?php foreach ( $history as $wa_row ) : ?>
			<tr>
				<td><?php echo esc_html( wp_date( (string) get_option( 'date_format' ), (int) strtotime( $wa_row['created_at'] . ' UTC' ) ) ); ?></td>
				<td><?php echo esc_html( $wa_types[ $wa_row['type'] ] ?? $wa_row['type'] ); ?></td>
				<td><?php echo wp_kses_post( wc_price( $wa_row['amount'] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
