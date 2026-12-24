<?php
/**
 * Printable return slip. Override in yourtheme/zwrotka/print/return-slip.php.
 *
 * @package Zwrotka
 * @var string   $shop         Shop name.
 * @var string[] $address      Return address lines.
 * @var string   $number       Request number.
 * @var string   $order_number Order number.
 * @var string[] $items        Items with quantities.
 * @var string   $styles       Print stylesheet handle.
 * @var string   $scripts      Script handle (printed with its dependencies).
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html( sprintf( /* translators: %s: request number */ __( 'Return slip %s', 'zwrotka-returns-refunds-for-woocommerce' ), $number ) ); ?></title>
<?php wp_print_styles( $styles ); ?>
</head>
<body>
<h1><?php esc_html_e( 'Return slip', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h1>
<p><?php esc_html_e( 'Print this page and put it in the parcel.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
<p class="zw-no-print"><button type="button" onclick="window.print()"><?php esc_html_e( 'Print', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button></p>

<h2><?php esc_html_e( 'Send the parcel to', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h2>
<address><?php echo esc_html( implode( "\n", array_merge( array( $shop ), $address ) ) ); ?></address>

<h2><?php esc_html_e( 'Request number', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h2>
<p class="zw-number"><?php echo esc_html( $number ); ?></p>
<div class="zw-qr" data-qr="<?php echo esc_attr( $number ); ?>"></div>
<p><?php echo esc_html( sprintf( /* translators: %s: order number */ __( 'Order %s', 'zwrotka-returns-refunds-for-woocommerce' ), $order_number ) ); ?></p>

<h2><?php esc_html_e( 'Items', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h2>
<ul>
<?php foreach ( $items as $wa_item ) : ?>
	<li><?php echo esc_html( $wa_item ); ?></li>
<?php endforeach; ?>
</ul>
<?php wp_print_scripts( $scripts ); ?>
</body>
</html>
