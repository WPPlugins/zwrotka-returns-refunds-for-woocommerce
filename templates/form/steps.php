<?php
/**
 * Step indicator. Override in yourtheme/zwrotka/form/steps.php.
 *
 * @package Zwrotka
 * @var string[] $steps      Titles.
 * @var int      $current    Index of the current step.
 * @var string   $form_class
 */

defined( 'ABSPATH' ) || exit;
?>
<ol class="<?php echo esc_attr( $form_class ); ?>__progress" data-progress>
	<?php foreach ( $steps as $wa_i => $wa_title ) : ?>
		<li<?php echo $wa_i === $current ? ' aria-current="step"' : ''; ?><?php echo $wa_i < $current ? ' data-done' : ''; ?>><?php echo esc_html( $wa_title ); ?></li>
	<?php endforeach; ?>
</ol>
