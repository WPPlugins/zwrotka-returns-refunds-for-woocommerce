<?php
/**
 * Elementor integration loader.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Integrations\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the widget. The widget class extends an Elementor class, so it is only autoloaded inside the hook.
 */
final class Loader {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widgets' ) );
	}

	/**
	 * Register the widget when Elementor is loaded.
	 *
	 * @param \Elementor\Widgets_Manager $manager Widgets manager.
	 */
	public static function register_widgets( $manager ): void {
		if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		$manager->register( new ReturnFormWidget() );
	}
}
