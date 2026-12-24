<?php
/**
 * Form builder screen (Zwrotka > Settings > Form > Add your own fields).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Forms\FieldTypes;
use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Per-type tabs with the field list, visibility rules and availability. The controls sit inside WooCommerce's settings
 * form, so they point at their own form with the form attribute (forms cannot nest) and save through admin-post.
 * Order is a numeric position per field; drag and drop (jquery-ui-sortable) only rewrites those numbers.
 */
final class FormBuilderPage {

	const SECTION = 'forms';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( Prefix::hook( 'settings_sections' ), array( __CLASS__, 'add_section' ) );
		add_action( Prefix::hook( 'render_section' ), array( __CLASS__, 'render' ) );
		add_action( 'admin_post_' . Prefix::hook( 'save_forms' ), array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Add the section.
	 *
	 * @param array $sections Sections.
	 * @return array
	 */
	public static function add_section( $sections ): array {
		$sections = (array) $sections;
		$after    = (int) array_search( 'form', array_keys( $sections ), true ) + 1;
		return array_slice( $sections, 0, $after, true )
			+ array( self::SECTION => __( 'Form builder', 'zwrotka-returns-refunds-for-woocommerce' ) )
			+ $sections;
	}

	/**
	 * Settings URL of the builder.
	 *
	 * @param string $type Request type.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	private static function url( string $type, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'ztype' => $type ), $args ), SettingsPage::url( self::SECTION ) );
	}

	/**
	 * Selected type tab.
	 *
	 * @return string
	 */
	private static function current_type(): string {
		$type = isset( $_GET['ztype'] ) ? sanitize_key( wp_unslash( $_GET['ztype'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		return in_array( $type, RequestType::all(), true ) ? $type : RequestType::WITHDRAWAL;
	}

	/**
	 * Load the sorting script on the builder screen only.
	 */
	public static function enqueue(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$on_screen = isset( $_GET['page'], $_GET['section'] ) && Prefix::css( 'settings' ) === $_GET['page'] && self::SECTION === $_GET['section'];
		// phpcs:enable
		if ( $on_screen ) {
			wp_enqueue_script( Prefix::css( 'form-builder' ), WA_ZWROTKA_URL . 'assets/js/form-builder.js', array( 'jquery-ui-sortable' ), WA_ZWROTKA_VERSION, true );
		}
	}

	/**
	 * HTML id of the save form.
	 *
	 * @return string
	 */
	private static function form_id(): string {
		return Prefix::css( 'builder-form' );
	}

	/**
	 * One escaped control bound to the save form.
	 *
	 * @param string $kind  text|number|textarea|checkbox|select.
	 * @param string $name  Name inside forms[].
	 * @param mixed  $value Current value.
	 * @param array  $opts  options (value => label) for select, class for the element.
	 * @return string
	 */
	private static function control( string $kind, string $name, $value, array $opts = array() ): string {
		$attr = sprintf( ' form="%s" name="forms[%s]"', esc_attr( self::form_id() ), esc_attr( $name ) );
		$cls  = isset( $opts['class'] ) ? ' class="' . esc_attr( $opts['class'] ) . '"' : '';
		switch ( $kind ) {
			case 'textarea':
				return sprintf( '<textarea%s%s rows="4" class="large-text">%s</textarea>', $attr, $cls, esc_textarea( is_array( $value ) ? implode( "\n", $value ) : (string) $value ) );
			case 'checkbox':
				return sprintf( '<input type="checkbox"%s value="1" %s>', $attr, checked( (bool) $value, true, false ) );
			case 'select':
				$html = '<select' . $attr . $cls . '>';
				foreach ( (array) ( $opts['options'] ?? array() ) as $key => $label ) {
					$html .= sprintf( '<option value="%s" %s>%s</option>', esc_attr( (string) $key ), selected( (string) $value, (string) $key, false ), esc_html( $label ) );
				}
				return $html . '</select>';
			case 'page':
				// wp_dropdown_pages cannot set the form attribute, so it is added to its output.
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes the dropdown; echo is false.
				$select = (string) wp_dropdown_pages(
					array(
						'name'              => 'forms[' . $name . ']',
						'selected'          => (int) $value,
						'show_option_none'  => esc_html__( '— None —', 'zwrotka-returns-refunds-for-woocommerce' ),
						'option_none_value' => '0',
						'echo'              => false,
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
				return str_replace( '<select ', '<select form="' . esc_attr( self::form_id() ) . '" ', $select );
			case 'checks':
				$html = '<div class="' . esc_attr( Prefix::css( 'checks' ) ) . '">';
				foreach ( (array) ( $opts['options'] ?? array() ) as $key => $label ) {
					$html .= sprintf( '<label><input type="checkbox" form="%s" name="forms[%s][]" value="%s" %s> %s</label>', esc_attr( self::form_id() ), esc_attr( $name ), esc_attr( (string) $key ), checked( in_array( (string) $key, array_map( 'strval', (array) $value ), true ), true, false ), esc_html( $label ) );
				}
				return $html . '</div>';
			default:
				return sprintf( '<input type="%s"%s%s value="%s" class="%s">', 'number' === $kind ? 'number' : 'text', $attr, 'number' === $kind ? ' min="0"' : '', esc_attr( is_array( $value ) ? implode( ', ', $value ) : (string) $value ), esc_attr( $opts['class'] ?? ( 'number' === $kind ? 'small-text' : 'regular-text' ) ) );
		}//end switch
	}

	/**
	 * Render the section.
	 *
	 * @param string $section Section id.
	 */
	public static function render( $section ): void {
		if ( self::SECTION !== $section ) {
			return;
		}
		$type    = self::current_type();
		$config  = FormConfig::for_type( $type );
		$labels  = RequestType::labels();
		$enabled = (array) Options::get( 'enabled_types' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['zw_saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Form saved.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
		}
		echo '<p class="' . esc_attr( Prefix::css( 'pills' ) ) . '">';
		foreach ( RequestType::all() as $key ) {
			// Switched-off types have nothing to configure.
			if ( $key === $type || in_array( $key, $enabled, true ) ) {
				printf( '<a href="%s" class="button%s">%s</a> ', esc_url( self::url( $key ) ), $key === $type ? ' button-primary' : '', esc_html( $labels[ $key ] ?? $key ) );
			}
		}
		echo '</p>';
		printf( '<form id="%s" method="post" action="%s">', esc_attr( self::form_id() ), esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="type" value="%s">', esc_attr( Prefix::hook( 'save_forms' ) ), esc_attr( $type ) );
		wp_nonce_field( Prefix::hook( 'save_forms' ) );
		echo '</form>';

		echo '<div class="' . esc_attr( Prefix::css( 'layout' ) ) . '"><div class="' . esc_attr( Prefix::css( 'column' ) ) . '">';
		if ( RequestType::WITHDRAWAL === $type ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The statutory withdrawal needs only name, e-mail and order. Extra fields and consents here are optional for the customer.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
		}

		$card = '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '">';
		echo $card . '<h2>' . esc_html__( 'Fields', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built above.
		echo '<p class="description">' . esc_html__( 'Drag to reorder. Click a field to change its settings.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		echo '<ul data-sortable>';
		$fields   = $config['fields'];
		$fields[] = array(
			'id'          => '',
			'type'        => 'text',
			'label'       => '',
			'description' => '',
			'help'        => '',
			'required'    => false,
			'options'     => array(),
			'css_class'   => '',
			'min_length'  => 0,
			'max_length'  => 0,
			'max_files'   => 5,
		);
		foreach ( $fields as $i => $field ) {
			self::field_row( $i, $field, count( $fields ) - 1 === $i, $type );
		}
		echo '</ul>';
		echo '<p><button type="button" class="button" data-zw-add hidden>' . esc_html__( 'Add a field', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button></p></div>';

		echo $card . '<h2>' . esc_html__( 'Texts and pages', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2><table class="form-table" role="presentation">'; // phpcs:ignore WordPress.Security.EscapeOutput -- built above.
		$rows = array(
			__( 'Form title', 'zwrotka-returns-refunds-for-woocommerce' )             => self::control( 'text', 'title', $config['title'] ) . '<p class="description">' . esc_html__( 'Heading above the form. Empty = no heading.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>',
			__( 'Button label', 'zwrotka-returns-refunds-for-woocommerce' )           => self::control( 'text', 'button_label', $config['button_label'] ) . '<p class="description">' . esc_html__( 'Text on the send button. Empty = the default.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>',
			__( 'Form page', 'zwrotka-returns-refunds-for-woocommerce' )              => self::control( 'page', 'page_id', $config['page_id'] ),
			__( 'Policy page', 'zwrotka-returns-refunds-for-woocommerce' )            => self::control( 'page', 'policy_page_id', $config['policy_page_id'] ) . '<p class="description">' . esc_html__( 'Linked from consent fields.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>',
			__( 'Reasons (one per line)', 'zwrotka-returns-refunds-for-woocommerce' ) => self::control( 'textarea', 'reasons', $config['reasons'] ) . '<p class="description">' . esc_html__( 'Empty = the global list from the Form section.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>',
			__( 'Available for', 'zwrotka-returns-refunds-for-woocommerce' )          => self::availability( $type ),
		);
		foreach ( $rows as $label => $html ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- controls are escaped in control().
		}
		echo '</table></div>';

		echo $card . '<h2>' . esc_html__( 'Steps', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2><table class="form-table" role="presentation">'; // phpcs:ignore WordPress.Security.EscapeOutput -- built above.
		// The hidden value is what an unticked box posts.
		echo '<tr><th scope="row">' . esc_html__( 'Form in steps', 'zwrotka-returns-refunds-for-woocommerce' ) . '</th><td><input type="hidden" form="' . esc_attr( self::form_id() ) . '" name="forms[multistep]" value="0">' . self::control( 'checkbox', 'multistep', Options::get( 'multistep' ) ) . '<p class="description">' . esc_html__( 'The customer sees one step at a time, with a progress bar. Applies to all request types.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- controls are escaped in control().
		$own      = (array) Options::get( 'step_titles' );
		$defaults = \WebAsedi\Zwrotka\Frontend\FormRenderer::step_titles();
		if ( Options::get( 'step_titles' ) !== array( '', '', '' ) ) {
			$defaults = array( __( 'Products', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Details', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Check and send', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		foreach ( $defaults as $i => $default ) {
			/* translators: %d: step number. */
			echo '<tr data-zw-step><th scope="row">' . esc_html( sprintf( __( 'Name of step %d', 'zwrotka-returns-refunds-for-woocommerce' ), $i + 1 ) ) . '</th><td><input type="text" class="regular-text" form="' . esc_attr( self::form_id() ) . '" name="forms[step_titles][' . (int) $i . ']" value="' . esc_attr( (string) ( $own[ $i ] ?? '' ) ) . '" placeholder="' . esc_attr( $default ) . '"></td></tr>';
		}
		echo '</table></div>';

		echo $card . '<details><summary><strong>' . esc_html__( 'Visibility rules', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong> — ' . esc_html__( 'show this form only to some customers or orders', 'zwrotka-returns-refunds-for-woocommerce' ) . '</summary>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built above.
		echo '<p class="description">' . esc_html__( 'Empty = no restriction. Roles, statuses and payment methods all have to match when set. For withdrawal the rules only hide the button in My Account.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		self::visibility_table( $config['visibility'] );
		echo '</details></div>';
		echo '<p><button type="submit" class="button button-primary button-hero" form="' . esc_attr( self::form_id() ) . '">' . esc_html__( 'Save form', 'zwrotka-returns-refunds-for-woocommerce' ) . '</button></p>';
		echo '</div>';
		self::preview( $type, $config );
		echo '</div>';
	}

	/**
	 * Live picture of the form; assets/js/form-builder.js redraws the fields from the inputs.
	 *
	 * @param string $type   Type.
	 * @param array  $config Form config.
	 */
	private static function preview( string $type, array $config ): void {
		$labels = RequestType::labels();
		$send   = __( 'Send', 'zwrotka-returns-refunds-for-woocommerce' );
		echo '<aside class="' . esc_attr( Prefix::css( 'preview' ) ) . '" data-zw-preview data-reasons="' . esc_attr( implode( "\n", (array) Options::get( 'reasons' ) ) ) . '" data-title="' . esc_attr( $labels[ $type ] ?? $type ) . '" data-send="' . esc_attr( $send ) . '">';
		echo '<p class="description">' . esc_html__( 'This is what the customer gets', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		echo '<h3 data-zw="title">' . esc_html( '' !== $config['title'] ? $config['title'] : ( $labels[ $type ] ?? $type ) ) . '</h3>';
		echo '<p><span class="' . esc_attr( Prefix::css( 'fake' ) ) . '">' . esc_html__( 'Name', 'zwrotka-returns-refunds-for-woocommerce' ) . '</span><span class="' . esc_attr( Prefix::css( 'fake' ) ) . '">' . esc_html__( 'E-mail address', 'zwrotka-returns-refunds-for-woocommerce' ) . '</span><span class="' . esc_attr( Prefix::css( 'fake' ) ) . '">' . esc_html__( 'Order number', 'zwrotka-returns-refunds-for-woocommerce' ) . '</span></p>';
		if ( Options::get( 'allow_item_selection' ) ) {
			echo '<p><label><input type="checkbox" disabled checked> ' . esc_html__( 'Product from the order', 'zwrotka-returns-refunds-for-woocommerce' ) . ' × 1</label></p>';
		}
		echo '<div data-zw="fields"></div>';
		echo '<p><span class="button button-primary" data-zw="send">' . esc_html( '' !== $config['button_label'] ? $config['button_label'] : $send ) . '</span></p></aside>';
	}

	/**
	 * Availability controls.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	private static function availability( string $type ): string {
		$units = array(
			'hours'  => __( 'hours', 'zwrotka-returns-refunds-for-woocommerce' ),
			'days'   => __( 'days', 'zwrotka-returns-refunds-for-woocommerce' ),
			'weeks'  => __( 'weeks', 'zwrotka-returns-refunds-for-woocommerce' ),
			'months' => __( 'months', 'zwrotka-returns-refunds-for-woocommerce' ),
			'years'  => __( 'years', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		$unit  = (string) ( ( (array) Options::get( 'availability_unit' ) )[ $type ] ?? 'days' );
		$value = (int) ( ( (array) Options::get( 'availability_value' ) )[ $type ] ?? 0 );
		return self::control( 'number', 'availability_value', $value )
			. ' ' . self::control(
				'select',
				'availability_unit',
				$unit,
				array(
					'options' => $units,
					'class'   => '',
				)
			)
			. '<p class="description">' . esc_html__( '0 = use the period from the Rules section. Counted from the same start date. Withdrawal never ends before the period from the Rules section, up to 14 days.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
	}

	/**
	 * One field row.
	 *
	 * @param int    $i     Row index.
	 * @param array  $field Field.
	 * @param bool   $blank Whether it is the empty row for a new field.
	 * @param string $type  Request type.
	 */
	private static function field_row( int $i, array $field, bool $blank, string $type ): void {
		$p     = 'fields][' . $i . '][';
		$types = FieldTypes::labels();
		$name  = '' !== $field['label'] ? $field['label'] : __( 'New field', 'zwrotka-returns-refunds-for-woocommerce' );
		echo '<li class="' . esc_attr( Prefix::css( 'field' ) ) . '"' . ( $blank ? ' data-zw-blank' : '' ) . '><details' . ( $blank ? ' open' : '' ) . '>';
		echo '<summary><span data-handle class="dashicons dashicons-menu" aria-hidden="true"></span> <strong data-zw-name>' . esc_html( $name ) . '</strong> <em data-zw-kind>' . esc_html( $types[ $field['type'] ] ?? '' ) . '</em></summary>';
		echo '<table class="form-table" role="presentation">';
		$rows = array(
			array( __( 'Label', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'text', $p . 'label', $field['label'] ), '' ),
			array( __( 'Type', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'select', $p . 'type', $field['type'], array( 'options' => $types ) ), '' ),
		);
		// Art. 11a: nothing on a withdrawal form can be required or limited.
		if ( RequestType::WITHDRAWAL !== $type ) {
			$rows[] = array( __( 'Required', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'checkbox', $p . 'required', $field['required'] ), 'text,textarea,select,multiselect,radio,checkbox,consent,upload' );
			$rows[] = array( __( 'Min / max length', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'number', $p . 'min_length', $field['min_length'] ) . ' ' . self::control( 'number', $p . 'max_length', $field['max_length'] ), 'text,textarea' );
		}
		$rows[] = array( __( 'Options (one per line)', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'textarea', $p . 'options', $field['options'] ), 'select,multiselect,radio' );
		$rows[] = array( __( 'Max files (uploads)', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'number', $p . 'max_files', $field['max_files'] ), 'upload' );
		$rows[] = array( __( 'Description / HTML content', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'textarea', $p . 'description', $field['description'] ), '' );
		$rows[] = array( __( 'Help text', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'text', $p . 'help', $field['help'] ), '' );
		$rows[] = array( __( 'ID', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'text', $p . 'id', $field['id'], array( 'class' => 'regular-text' ) ) . '<p class="description">' . esc_html__( 'Technical name. Leave the built-in reason, comment and attachments as they are.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>', '' );
		$rows[] = array( __( 'CSS class', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'text', $p . 'css_class', $field['css_class'] ), '' );
		$rows[] = array( __( 'Position', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'number', $p . 'position', $i + 1, array( 'class' => 'small-text' ) ), '' );
		if ( ! $blank ) {
			$rows[] = array( __( 'Remove', 'zwrotka-returns-refunds-for-woocommerce' ), self::control( 'checkbox', $p . 'remove', false ), '' );
		}
		foreach ( $rows as $row ) {
			list( $label, $html, $for ) = $row;
			$attr                       = '' === $for ? '' : ' data-zw-types="' . esc_attr( $for ) . '"' . ( in_array( $field['type'], explode( ',', $for ), true ) ? '' : ' hidden' );
			echo '<tr' . $attr . '><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- controls are escaped in control().
		}
		echo '</table></details></li>';
	}

	/**
	 * Visibility rule controls.
	 *
	 * @param array $rules Current rules.
	 */
	private static function visibility_table( array $rules ): void {
		$roles = wp_roles()->get_names();
		$roles = array( 'guest' => __( 'Guest', 'zwrotka-returns-refunds-for-woocommerce' ) ) + $roles;
		$stat  = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$stat[ preg_replace( '/^wc-/', '', $slug ) ] = $label;
		}
		$pay = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$pay[ $id ] = $gateway->get_method_title();
		}
		$cats = array();
		foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) ) as $term ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			$cats[ $term->term_id ] = $term->name;
		}
		$rows = array(
			__( 'User roles', 'zwrotka-returns-refunds-for-woocommerce' )                  => self::control( 'checks', 'visibility][roles', $rules['roles'], array( 'options' => $roles ) ),
			__( 'Order statuses', 'zwrotka-returns-refunds-for-woocommerce' )              => self::control( 'checks', 'visibility][statuses', $rules['statuses'], array( 'options' => $stat ) ),
			__( 'Payment methods', 'zwrotka-returns-refunds-for-woocommerce' )             => self::control( 'checks', 'visibility][payment_methods', $rules['payment_methods'], array( 'options' => $pay ) ),
			__( 'Product IDs', 'zwrotka-returns-refunds-for-woocommerce' )                 => self::control( 'text', 'visibility][products', $rules['products'] ),
			__( 'Product categories', 'zwrotka-returns-refunds-for-woocommerce' )          => self::control( 'checks', 'visibility][categories', $rules['categories'], array( 'options' => $cats ) ),
			__( 'Products / categories match', 'zwrotka-returns-refunds-for-woocommerce' ) => self::control(
				'select',
				'visibility][mode',
				$rules['mode'],
				array(
					'options' => array(
						'any' => __( 'Any of the listed', 'zwrotka-returns-refunds-for-woocommerce' ),
						'all' => __( 'Every one of the listed', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
					'class'   => '',
				)
			),
		);
		echo '<table class="form-table" role="presentation">';
		foreach ( $rows as $label => $html ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- controls are escaped in control().
		}
		echo '</table>';
	}

	/**
	 * Save one type (admin-post), then redirect back.
	 */
	public static function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'save_forms' ) );
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		if ( in_array( $type, RequestType::all(), true ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- FormConfig::save_type() and Options::sanitize() clean every value.
			$raw = isset( $_POST['forms'] ) ? (array) wp_unslash( $_POST['forms'] ) : array();
			self::store( $type, $raw );
		}
		wp_safe_redirect( self::url( in_array( $type, RequestType::all(), true ) ? $type : RequestType::WITHDRAWAL, array( 'zw_saved' => 1 ) ) );
		exit;
	}

	/**
	 * Store the posted form of one type and its availability.
	 *
	 * @param string $type Request type.
	 * @param array  $raw  Unslashed forms[] input.
	 */
	public static function store( string $type, array $raw ): void {
		$fields = array();
		foreach ( (array) ( $raw['fields'] ?? array() ) as $row ) {
			if ( is_array( $row ) && empty( $row['remove'] ) ) {
				$fields[] = $row;
			}
		}
		$raw['fields']     = $fields;
		$raw['visibility'] = (array) ( $raw['visibility'] ?? array() );
		FormConfig::save_type( $type, $raw );
		if ( isset( $raw['multistep'] ) ) {
			$settings                = Options::all();
			$settings['multistep']   = $raw['multistep'];
			$settings['step_titles'] = (array) ( $raw['step_titles'] ?? array() );
			update_option( Prefix::option( 'settings' ), Options::sanitize( $settings ) );
		}
		if ( isset( $raw['availability_unit'], $raw['availability_value'] ) ) {
			$settings                                = Options::all();
			$settings['availability_unit'][ $type ]  = $raw['availability_unit'];
			$settings['availability_value'][ $type ] = $raw['availability_value'];
			update_option( Prefix::option( 'settings' ), Options::sanitize( $settings ) );
		}
	}
}
