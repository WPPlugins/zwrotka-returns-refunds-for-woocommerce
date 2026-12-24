<?php
/**
 * Start checklist and the "this is what the customer gets" boxes of the settings tab.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Settings;

use WebAsedi\Zwrotka\Admin\PagesSetup;
use WebAsedi\Zwrotka\Blocks\Blocks;
use WebAsedi\Zwrotka\Frontend\MyAccount;
use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Display only; assets/js/settings.js keeps the previews in step with the inputs.
 */
final class SettingsPreview {

	/**
	 * Setup checklist.
	 */
	public static function start(): void {
		$page  = Blocks::form_page_url();
		$menu  = '' !== $page && PagesSetup::linked_in_menu();
		$fix   = wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'recreate_form_page' ) ), Prefix::hook( 'recreate_form_page' ) );
		$steps = array(
			array(
				'' !== $page,
				__( 'Returns page is published', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'The page with the form that customers use.', 'zwrotka-returns-refunds-for-woocommerce' ),
				'' !== $page ? $page : $fix,
				'' !== $page ? __( 'View the page', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Create the page', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
			array(
				$menu,
				__( 'Returns page is in your menu or footer', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'The law requires an easy to find withdrawal function. Check on your shop that the link is really visible.', 'zwrotka-returns-refunds-for-woocommerce' ),
				admin_url( wp_is_block_theme() ? 'site-editor.php?p=%2Fnavigation' : 'nav-menus.php' ),
				__( 'Edit menus', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
			array(
				null,
				__( 'Check the return rules', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Period, exclusions and complaint deadlines.', 'zwrotka-returns-refunds-for-woocommerce' ),
				SettingsPage::url( 'rules' ),
				__( 'Open', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
			array(
				null,
				__( 'Match the button to your shop', 'zwrotka-returns-refunds-for-woocommerce' ),
				__( 'Label, colour and corners.', 'zwrotka-returns-refunds-for-woocommerce' ),
				SettingsPage::url( 'appearance' ),
				__( 'Open', 'zwrotka-returns-refunds-for-woocommerce' ),
			),
		);

		echo '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '"><h2>' . esc_html__( 'Get started', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2><ul class="' . esc_attr( Prefix::css( 'steps' ) ) . '">';
		foreach ( $steps as $step ) {
			list( $done, $title, $text, $url, $action ) = $step;
			$state                                      = null === $done ? '' : ( $done ? __( 'done', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'to do', 'zwrotka-returns-refunds-for-woocommerce' ) );
			printf(
				'<li class="%s"><span class="dashicons dashicons-%s" aria-hidden="true"></span><span><strong>%s</strong><br>%s</span><a class="button" href="%s">%s</a></li>',
				esc_attr( null === $done ? '' : ( $done ? 'is-done' : 'is-todo' ) ),
				esc_attr( null === $done ? 'arrow-right-alt2' : ( $done ? 'yes-alt' : 'warning' ) ),
				esc_html( '' === $state ? $title : $title . ' — ' . $state ),
				esc_html( $text ),
				esc_url( $url ),
				esc_html( $action )
			);
		}
		echo '</ul>';
		printf( '<p><a class="button-link" href="%s">%s</a></p>', esc_url( SettingsPage::url( 'wizard' ) ), esc_html__( 'Run the setup wizard', 'zwrotka-returns-refunds-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'You can also put the form on any page with the "Return form" block or this shortcode:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' <code>[' . esc_html( Prefix::hook( 'form' ) ) . ']</code></p></div>';
	}

	/**
	 * Preview column of a section; sections without one print nothing.
	 *
	 * @param string $section Section id.
	 * @param array  $values  Settings.
	 */
	public static function aside( string $section, array $values ): void {
		if ( ! in_array( $section, array( 'rules', 'form', 'appearance' ), true ) ) {
			return;
		}
		echo '<aside class="' . esc_attr( Prefix::css( 'preview' ) ) . '"><p class="description">' . esc_html__( 'This is what the customer gets', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		if ( 'rules' === $section ) {
			echo '<p>' . esc_html__( 'A parcel delivered today can be withdrawn from until:', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			printf( '<p><strong data-zw="deadline">%s</strong></p>', esc_html( wp_date( 'd.m.Y', time() + (int) $values['withdrawal_days'] * DAY_IN_SECONDS ) ) );
		} elseif ( 'appearance' === $section ) {
			$style = (array) $values['style'];
			printf(
				'<p><span data-zw="button" style="display:inline-block;padding:10px 18px;color:#fff;background:%s;border-radius:%s">%s</span></p>',
				esc_attr( $style['primary'] ),
				esc_attr( $style['radius'] ),
				esc_html( MyAccount::label() )
			);
		} else {
			echo '<p data-zw="items"' . ( $values['allow_item_selection'] ? '' : ' hidden' ) . '><label><input type="checkbox" disabled checked> ' . esc_html__( 'Product from the order', 'zwrotka-returns-refunds-for-woocommerce' ) . ' × 1</label></p>';
			echo '<p><label>' . esc_html__( 'Reason', 'zwrotka-returns-refunds-for-woocommerce' ) . '<br><select data-zw="reasons">';
			foreach ( (array) $values['reasons'] as $reason ) {
				echo '<option>' . esc_html( $reason ) . '</option>';
			}
			echo '</select></label></p>';
			echo '<p data-zw="uploads"' . ( $values['uploads_enabled'] ? '' : ' hidden' ) . '><button type="button" class="button" disabled>' . esc_html__( 'Attach a photo', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button></p>';
			echo '<p><span class="button button-primary">' . esc_html__( 'Send', 'zwrotka-returns-refunds-for-woocommerce' ) . '</span></p>';
		}//end if
		echo '</aside>';
	}
}
