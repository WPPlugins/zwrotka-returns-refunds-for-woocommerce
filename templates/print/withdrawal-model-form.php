<?php
/**
 * Model withdrawal form (Directive 2011/83/EU, Annex I(B)). Override in yourtheme/zwrotka/print/withdrawal-model-form.php.
 *
 * @package Zwrotka
 * @var string   $shop    Trader name.
 * @var string[] $address Trader address lines.
 * @var string   $email   Trader e-mail.
 * @var string   $styles  Print stylesheet handle.
 */

defined( 'ABSPATH' ) || exit;

$wa_trader = implode( ', ', array_filter( array_merge( array( $shop ), $address, array( $email ) ) ) );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex,nofollow">
<title>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act (Załącznik nr 2 do ustawy o prawach konsumenta). */
esc_html_e( 'Model withdrawal form', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</title>
<?php wp_print_styles( $styles ); ?>
</head>
<body>
<h1><?php esc_html_e( 'Model withdrawal form', 'zwrotka-returns-refunds-for-woocommerce' ); ?></h1>
<p class="zw-note">
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( '(complete and return this form only if you wish to withdraw from the contract)', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<p class="zw-no-print"><button type="button" onclick="window.print()"><?php esc_html_e( 'Print', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button></p>

<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'To:', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<address><?php echo esc_html( $wa_trader ); ?></address>

<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'I/We (*) hereby give notice that I/We (*) withdraw from my/our (*) contract of sale of the following goods (*) / for the provision of the following service (*),', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<div class="zw-line"></div>
<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'Ordered on (*) / received on (*),', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<div class="zw-line"></div>
<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'Name of consumer(s),', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<div class="zw-line"></div>
<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'Address of consumer(s),', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<div class="zw-line"></div>
<div class="zw-line"></div>
<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'Signature of consumer(s) (only if this form is notified on paper),', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<div class="zw-line"></div>
<p>
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( 'Date', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
<div class="zw-line"></div>
<p class="zw-note">
<?php
/* translators: Polish: must match the statutory wording of Appendix 2 to the Consumer Rights Act. */
esc_html_e( '(*) Delete as appropriate.', 'zwrotka-returns-refunds-for-woocommerce' );
?>
</p>
</body>
</html>
