<?php
/**
 * Elementor widget: the return form.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Integrations\Elementor;

use WebAsedi\Zwrotka\Frontend\FormRenderer;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Same attributes as the return-form block.
 */
final class ReturnFormWidget extends \Elementor\Widget_Base {

	/**
	 * Widget ID.
	 *
	 * @return string
	 */
	public function get_name() {
		return Prefix::hook( 'return_form' );
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Returns and complaints form', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-form-horizontal';
	}

	/**
	 * Panel categories.
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Controls (the block attributes).
	 */
	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Form', 'zwrotka-returns-refunds-for-woocommerce' ) ) );
		$this->add_control(
			'types',
			array(
				'label'       => __( 'Request types', 'zwrotka-returns-refunds-for-woocommerce' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'multiple'    => true,
				'options'     => RequestType::labels(),
				'description' => __( 'Empty = the types enabled in the settings.', 'zwrotka-returns-refunds-for-woocommerce' ),
			)
		);
		$this->add_control(
			'show_items',
			array(
				'label'   => __( 'Let customers choose items', 'zwrotka-returns-refunds-for-woocommerce' ),
				'type'    => \Elementor\Controls_Manager::SWITCHER,
				'default' => Options::get( 'allow_item_selection' ) ? 'yes' : '',
			)
		);
		foreach ( array(
			'title'         => array( __( 'Title', 'zwrotka-returns-refunds-for-woocommerce' ), \Elementor\Controls_Manager::TEXT ),
			'intro'         => array( __( 'Introduction', 'zwrotka-returns-refunds-for-woocommerce' ), \Elementor\Controls_Manager::TEXTAREA ),
			'button_label'  => array( __( 'Button label', 'zwrotka-returns-refunds-for-woocommerce' ), \Elementor\Controls_Manager::TEXT ),
			'confirm_label' => array( __( 'Confirm button label', 'zwrotka-returns-refunds-for-woocommerce' ), \Elementor\Controls_Manager::TEXT ),
		) as $id => $control ) {
			$this->add_control(
				$id,
				array(
					'label'   => $control[0],
					'type'    => $control[1],
					'default' => '',
				)
			);
		}
		$this->end_controls_section();
	}

	/**
	 * Front-end output.
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		$atts     = array(
			'types'      => implode( ',', (array) $settings['types'] ),
			'show_items' => 'yes' === $settings['show_items'],
		);
		foreach ( array( 'title', 'intro', 'button_label', 'confirm_label' ) as $key ) {
			$atts[ $key ] = (string) $settings[ $key ];
		}
		echo ( new FormRenderer() )->render( $atts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the renderer templates escape at output.
	}
}
