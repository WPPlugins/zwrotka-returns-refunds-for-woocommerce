<?php
/**
 * WooCommerce settings tab.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Settings;

use WebAsedi\Zwrotka\Carriers\InPostReturns;
use WebAsedi\Zwrotka\Carriers\Registry;
use WebAsedi\Zwrotka\Admin\FormBuilderPage;
use WebAsedi\Zwrotka\Admin\PagesSetup;
use WebAsedi\Zwrotka\Blocks\Blocks;
use WebAsedi\Zwrotka\Frontend\MyAccount;
use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Zwrotka > Settings, with sections extensible via a filter.
 */
final class SettingsPage {

	/**
	 * Rows shown only while another setting is on: key => controlling key and, for lists, the value it must contain.
	 */
	const SHOW_IF = array(
		'complaint_days'          => array( 'enabled_types', 'complaint' ),
		'complaint_response_days' => array( 'enabled_types', 'complaint' ),
		'auto_accept_complaints'  => array( 'enabled_types', 'complaint' ),
		'cancellation_statuses'   => array( 'enabled_types', 'cancellation' ),
		'uploads_max_files'       => array( 'uploads_enabled', '' ),
		'uploads_max_mb'          => array( 'uploads_enabled', '' ),
		'uploads_types'           => array( 'uploads_enabled', '' ),
		'coupon_expiry_days'      => array( 'refund_methods', 'coupon' ),
		'style'                   => array( 'load_css', '' ),
	);

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		// The parent must exist before the request list (priority 10) attaches to it.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_menu', array( __CLASS__, 'submenu' ), 11 );
		add_action( 'admin_post_' . Prefix::hook( 'save_settings' ), array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_' . Prefix::hook( 'recreate_form_page' ), array( __CLASS__, 'recreate_form_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'current_submenu' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_to_wizard' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WA_ZWROTKA_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Shortcuts next to Activate / Deactivate on the plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		if ( ! current_user_can( Prefix::capability() ) ) {
			return $links;
		}
		return array_merge(
			array(
				sprintf( '<a href="%s">%s</a>', esc_url( self::url( 'start' ) ), esc_html__( 'Settings', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				sprintf( '<a href="%s">%s</a>', esc_url( self::url( 'wizard' ) ), esc_html__( 'Setup wizard', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
			$links
		);
	}

	/**
	 * Slug of the top-level menu; the request list hangs under it.
	 *
	 * @return string
	 */
	public static function menu_slug(): string {
		return Prefix::DASH;
	}

	/**
	 * Top-level menu.
	 */
	public static function menu(): void {
		add_menu_page( 'Zwrotka', 'Zwrotka', Prefix::capability(), self::menu_slug(), '__return_null', 'dashicons-undo', 56 );
	}

	/**
	 * Settings entry; the automatic duplicate of the parent leads nowhere, so it is removed.
	 */
	public static function submenu(): void {
		add_submenu_page( self::menu_slug(), __( 'Zwrotka settings', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Settings', 'zwrotka-returns-refunds-for-woocommerce' ), Prefix::capability(), Prefix::css( 'settings' ), array( __CLASS__, 'page' ) );
		add_submenu_page( self::menu_slug(), __( 'Form builder', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Form builder', 'zwrotka-returns-refunds-for-woocommerce' ), Prefix::capability(), self::builder_slug() );
		$form = Blocks::form_page_url();
		if ( '' !== $form ) {
			// A plain link: the slug is the front-end address.
			add_submenu_page( self::menu_slug(), __( 'View the form', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'View the form', 'zwrotka-returns-refunds-for-woocommerce' ) . ' &#8599;', Prefix::capability(), esc_url( $form ) );
		}
		remove_submenu_page( self::menu_slug(), self::menu_slug() );
	}

	/**
	 * Menu entry pointing straight at the builder tab.
	 *
	 * @return string
	 */
	private static function builder_slug(): string {
		return 'admin.php?page=' . Prefix::css( 'settings' ) . '&section=' . FormBuilderPage::SECTION;
	}

	/**
	 * Highlight that entry, not "Settings", while the builder is open.
	 *
	 * @param string|null $file Current submenu.
	 * @return string|null
	 */
	public static function current_submenu( $file ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$on = isset( $_GET['page'] ) && Prefix::css( 'settings' ) === $_GET['page'] && FormBuilderPage::SECTION === self::section();
		return $on ? self::builder_slug() : $file;
	}

	/**
	 * Remember that the wizard should open after activation.
	 */
	public static function flag_wizard(): void {
		set_transient( Prefix::hook( 'wizard' ), 1, MINUTE_IN_SECONDS );
	}

	/**
	 * Open the wizard once, right after a single activation.
	 */
	public static function redirect_to_wizard(): void {
		if ( ! get_transient( Prefix::hook( 'wizard' ) ) || wp_doing_ajax() || ! current_user_can( Prefix::capability() ) ) {
			return;
		}
		delete_transient( Prefix::hook( 'wizard' ) );
		if ( ! isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core's bulk flag, read only.
			wp_safe_redirect( self::url( 'wizard' ) );
			exit;
		}
	}

	/**
	 * Sections (id => label). Other modules add theirs via the filter.
	 *
	 * @return array
	 */
	public static function sections(): array {
		$sections = array(
			'start'      => __( 'Start', 'zwrotka-returns-refunds-for-woocommerce' ),
			'rules'      => __( 'Return rules', 'zwrotka-returns-refunds-for-woocommerce' ),
			'form'       => __( 'Form', 'zwrotka-returns-refunds-for-woocommerce' ),
			'refunds'    => __( 'Money', 'zwrotka-returns-refunds-for-woocommerce' ),
			'appearance' => __( 'Appearance', 'zwrotka-returns-refunds-for-woocommerce' ),
			'couriers'   => __( 'Couriers', 'zwrotka-returns-refunds-for-woocommerce' ),
			'advanced'   => __( 'Advanced', 'zwrotka-returns-refunds-for-woocommerce' ),
		);

		/**
		 * Filters settings sections. Render/save them via the render_section / save_section actions.
		 *
		 * @param array $sections Section id => label.
		 */
		return apply_filters( Prefix::hook( 'settings_sections' ), $sections );
	}

	/**
	 * The settings screen.
	 */
	public static function page(): void {
		$section = self::section();
		echo '<div class="wrap' . ( 'wizard' === $section ? ' ' . esc_attr( Prefix::css( 'wizard' ) ) : '' ) . '"><h1 class="wp-heading-inline">' . esc_html( 'wizard' === $section ? __( 'Setup wizard', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Zwrotka settings', 'zwrotka-returns-refunds-for-woocommerce' ) ) . '</h1>';
		self::form_button();
		echo '<hr class="wp-header-end">';
		settings_errors();
		if ( 'wizard' !== $section ) {
			self::render_nav();
		}
		$form = 'wizard' === $section ? self::wizard_step() <= count( self::wizard_steps() ) : isset( self::fields()[ $section ] );
		if ( $form ) {
			$args = array(
				'action'  => Prefix::hook( 'save_settings' ),
				'section' => $section,
				'step'    => self::wizard_step(),
			);
			echo '<form method="post" action="' . esc_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ) ) . '">';
			wp_nonce_field( Prefix::hook( 'save_settings' ) );
		}
		self::render();
		if ( $form ) {
			if ( 'wizard' === $section ) {
				self::wizard_buttons();
			} else {
				submit_button();
			}
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * Button next to a screen title that opens the returns form in a new tab.
	 */
	public static function form_button(): void {
		$url = Blocks::form_page_url();
		if ( '' !== $url ) {
			printf( ' <a class="page-title-action" href="%s" target="_blank" rel="noopener">%s &#8599;</a>', esc_url( $url ), esc_html__( 'View the form', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
	}

	/**
	 * Section tabs.
	 */
	public static function render_nav(): void {
		$current = self::section();
		if ( 'start' !== $current ) {
			self::form_page_notice();
		}
		echo '<nav class="nav-tab-wrapper ' . esc_attr( Prefix::css( 'tabs' ) ) . '">';
		foreach ( self::sections() as $id => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $id ) ), $id === $current ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
	}

	/**
	 * Admin URL of a section.
	 *
	 * @param string $section Section id.
	 * @return string
	 */
	public static function url( string $section ): string {
		return admin_url( 'admin.php?page=' . Prefix::css( 'settings' ) . '&section=' . $section );
	}

	/**
	 * Styles and live previews, on this screen only.
	 */
	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! isset( $_GET['page'] ) || Prefix::css( 'settings' ) !== $_GET['page'] ) {
			return;
		}
		$admin_css = WA_ZWROTKA_PATH . 'assets/css/admin.css';
		$css_ver   = file_exists( $admin_css ) ? WA_ZWROTKA_VERSION . '.' . filemtime( $admin_css ) : WA_ZWROTKA_VERSION;
		wp_enqueue_style( Prefix::css( 'admin' ), WA_ZWROTKA_URL . 'assets/css/admin.css', array(), $css_ver );
		wp_enqueue_script( Prefix::css( 'settings' ), WA_ZWROTKA_URL . 'assets/js/settings.js', array(), WA_ZWROTKA_VERSION, true );
	}

	/**
	 * Wizard steps: title, short intro and the settings asked (none = the page pickers).
	 *
	 * @return array
	 */
	private static function wizard_steps(): array {
		return array(
			1 => array( __( 'Pages', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Where customers will find the returns form.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array() ),
			2 => array( __( 'Form', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'What customers can file and what they can attach.', 'zwrotka-returns-refunds-for-woocommerce' ), 'form', array( 'enabled_types', 'allow_item_selection', 'uploads_enabled', 'reasons' ) ),
			3 => array( __( 'Return rules', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'The defaults follow the law. Change them if your shop needs other periods.', 'zwrotka-returns-refunds-for-woocommerce' ), 'rules', array( 'withdrawal_days', 'withdrawal_start', 'complaint_days', 'complaint_response_days', 'auto_accept_complaints', 'refund_after_receipt', 'cancellation_statuses' ) ),
			4 => array( __( 'Exclusions', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Goods and customers that cannot return anything. Leave empty if everything can be returned.', 'zwrotka-returns-refunds-for-woocommerce' ), 'rules', array( 'excluded_categories', 'excluded_products', 'excluded_payment_methods', 'excluded_roles' ) ),
			5 => array( __( 'Money', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'How you give the money back.', 'zwrotka-returns-refunds-for-woocommerce' ), 'refunds', array( 'refund_methods', 'coupon_expiry_days', 'shipping_refund_mode', 'refund_fees', 'restock_on_received' ) ),
			6 => array( __( 'Couriers', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Connect InPost so the customer gets a return code or label without leaving your shop.', 'zwrotka-returns-refunds-for-woocommerce' ), 'couriers', array( 'inpost_api_client_id', 'inpost_api_secret', 'inpost_api_org', 'inpost_api_sandbox', 'inpost_return_format', 'return_shipping_payer', 'return_shipping_cost', 'inpost_parcel_size', 'inpost_return_instant', 'inpost_return_skip_classes' ) ),
			7 => array( __( 'Alerts', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Small helpers so no deadline slips by.', 'zwrotka-returns-refunds-for-woocommerce' ), 'rules', array( 'deadline_digest', 'model_form_in_order_email', 'single_active_request', 'abuse_threshold' ) ),
			8 => array( __( 'Appearance', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'The button your customers click.', 'zwrotka-returns-refunds-for-woocommerce' ), 'appearance', array( 'withdrawal_button_label', 'load_css', 'style' ) ),
		);
	}

	/**
	 * Current wizard step; one past the last is the summary.
	 *
	 * @return int
	 */
	private static function wizard_step(): int {
		$step = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		return max( 1, min( $step, count( self::wizard_steps() ) + 1 ) );
	}

	/**
	 * Wizard navigation under a step.
	 */
	private static function wizard_buttons(): void {
		$step = self::wizard_step();
		echo '<div class="' . esc_attr( Prefix::css( 'wizard-nav' ) ) . '">';
		if ( $step > 1 ) {
			printf( '<a class="button button-large" href="%s">%s</a>', esc_url( self::url( 'wizard' ) . '&step=' . ( $step - 1 ) ), esc_html__( 'Back', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		printf( '<span class="%s"><a href="%s">%s</a> <button type="submit" class="button button-primary button-hero">%s</button></span></div>', esc_attr( Prefix::css( 'wizard-next' ) ), esc_url( self::url( 'wizard' ) . '&step=' . ( $step + 1 ) ), esc_html__( 'Skip this step', 'zwrotka-returns-refunds-for-woocommerce' ), esc_html__( 'Save and continue', 'zwrotka-returns-refunds-for-woocommerce' ) );
		printf( '<p class="%s"><a href="%s">%s</a></p>', esc_attr( Prefix::css( 'wizard-close' ) ), esc_url( self::url( 'start' ) ), esc_html__( 'Close the wizard', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Warn when customers cannot reach the form (page unset, deleted or not published).
	 */
	public static function form_page_notice(): void {
		$id = (int) Options::get( 'form_page_id' );
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( "The returns form page is missing or not published — customers can't reach the withdrawal function.", 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'recreate_form_page' ) ), Prefix::hook( 'recreate_form_page' ) ) ),
			esc_html__( 'Create or publish the page', 'zwrotka-returns-refunds-for-woocommerce' )
		);
	}

	/**
	 * Publish the stored form page, or create a new one, then return to the settings.
	 */
	public static function recreate_form_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'recreate_form_page' ) );
		$id = Blocks::ensure_form_page();
		if ( $id && 'publish' !== get_post_status( $id ) ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
		}
		wp_safe_redirect( self::url( 'start' ) );
		exit;
	}

	/**
	 * Field definitions of the built-in sections: key => type, label, optional options/description.
	 *
	 * @return array
	 */
	private static function fields(): array {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$statuses[ preg_replace( '/^wc-/', '', $slug ) ] = $label;
		}
		$gateways = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gw ) {
			$gateways[ $id ] = $gw->get_method_title();
		}
		$cats = array();
		foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) ) as $term ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			$cats[ $term->term_id ] = $term->name;
		}

		return array(
			'rules'      => array(
				'withdrawal_days'           => array( 'number', __( 'Withdrawal period (days)', 'zwrotka-returns-refunds-for-woocommerce' ), array( 'min' => 1 ), __( 'How long the customer has to withdraw from the contract. EU law requires at least 14 days for consumers; go lower only if that does not apply to you.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'withdrawal_start'          => array(
					'select',
					__( 'Period starts from', 'zwrotka-returns-refunds-for-woocommerce' ),
					array(
						'delivered'  => __( 'Delivery (falls back to completion)', 'zwrotka-returns-refunds-for-woocommerce' ),
						'completed'  => __( 'Order completion', 'zwrotka-returns-refunds-for-woocommerce' ),
						'order_date' => __( 'Order date', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
					__( 'The law counts 14 days from delivery. With "Order date" the period still ends no earlier than the set number of days (up to 14) after delivery or completion, and does not run before the goods arrive.', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'complaint_days'            => array( 'number', __( 'Complaint period (days)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'How long after the purchase a complaint can be filed. 730 days is the statutory two years.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'complaint_response_days'   => array( 'number', __( 'Complaint response deadline (days)', 'zwrotka-returns-refunds-for-woocommerce' ), array( 'min' => 1 ), __( 'Time you have to answer. The law gives 14 days; no answer means the complaint is accepted.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'auto_accept_complaints'    => array( 'checkbox', __( 'Accept complaints automatically', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Every new complaint is accepted without your review. With InPost connected, the customer gets a return code right away, and you pay for it.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'refund_after_receipt'      => array( 'checkbox', __( 'Withhold the withdrawal refund until the goods are received or sent back (Art. 13(3) CRD)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Recommended: you do not pay before you have the goods or proof of posting.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'deadline_digest'           => array( 'checkbox', __( 'E-mail me a daily list of requests close to their statutory deadline', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Sent to the shop, so no deadline slips by.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'single_active_request'     => array( 'checkbox', __( 'One open request per order (withdrawals are never blocked)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'The customer cannot file a second request until the first one is closed.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'cancellation_statuses'     => array( 'multi', __( 'Statuses allowing cancellation', 'zwrotka-returns-refunds-for-woocommerce' ), $statuses, __( 'The customer can cancel an order only while it has one of these statuses.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'excluded_categories'       => array( 'multi', __( 'Excluded categories', 'zwrotka-returns-refunds-for-woocommerce' ), $cats, __( 'Products that cannot be returned, for example made to order.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'excluded_products'         => array( 'ids', __( 'Excluded product IDs', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Single products that cannot be returned. Comma-separated.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'excluded_payment_methods'  => array( 'multi', __( 'Excluded payment methods', 'zwrotka-returns-refunds-for-woocommerce' ), $gateways, __( 'Orders paid this way get no return button.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'excluded_roles'            => array( 'multi', __( 'Excluded user roles', 'zwrotka-returns-refunds-for-woocommerce' ), wp_roles()->get_names(), __( 'For example wholesale customers who buy as businesses.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'abuse_threshold'           => array( 'number', __( 'High return rate threshold (%)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Shown to the shop only, for customers with at least 3 orders in 12 months. 0-100.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'model_form_in_order_email' => array( 'checkbox', __( 'Link the model withdrawal form in customer order e-mails', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Helps to meet the duty to inform the customer about withdrawal.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
			'form'       => array(
				'enabled_types'        => array(
					'multi',
					__( 'Enabled request types', 'zwrotka-returns-refunds-for-woocommerce' ),
					array(
						'withdrawal'   => __( 'Withdrawal (always on)', 'zwrotka-returns-refunds-for-woocommerce' ),
						'complaint'    => __( 'Complaint', 'zwrotka-returns-refunds-for-woocommerce' ),
						'cancellation' => __( 'Order cancellation', 'zwrotka-returns-refunds-for-woocommerce' ),
						'repair'       => __( 'Repair', 'zwrotka-returns-refunds-for-woocommerce' ),
						'exchange'     => __( 'Exchange', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
					__( 'What the customer can choose in the form.', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'allow_item_selection' => array( 'checkbox', __( 'Let customers choose items and quantities', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Without it a request always covers the whole order.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'reasons'              => array( 'textarea', __( 'Reasons (one per line)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'The list the customer picks from. Giving a reason is never required for withdrawal.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'uploads_enabled'      => array( 'checkbox', __( 'Allow file uploads', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Photos of damage or a proof of purchase.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'uploads_max_files'    => array( 'number', __( 'Max files', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'uploads_max_mb'       => array( 'number', __( 'Max file size (MB)', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'uploads_types'        => array( 'text', __( 'Allowed extensions', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Comma-separated.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
			'refunds'    => array(
				'refund_methods'       => array(
					'multi',
					__( 'Refund methods offered', 'zwrotka-returns-refunds-for-woocommerce' ),
					array(
						'original'      => __( 'Original payment method', 'zwrotka-returns-refunds-for-woocommerce' ),
						'bank_transfer' => __( 'Bank transfer', 'zwrotka-returns-refunds-for-woocommerce' ),
						'coupon'        => __( 'Store coupon', 'zwrotka-returns-refunds-for-woocommerce' ),
						'wallet'        => __( 'Store credit', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
					__( 'The customer picks one of these. A coupon or store credit is paid only if the customer chose it.', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'coupon_expiry_days'   => array( 'number', __( 'Coupon validity (days)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( '0 = never expires.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'shipping_refund_mode' => array(
					'select',
					__( 'Refund of delivery costs', 'zwrotka-returns-refunds-for-woocommerce' ),
					array(
						'auto'     => __( 'Whenever the request covers the whole order', 'zwrotka-returns-refunds-for-woocommerce' ),
						'customer' => __( 'Only when the customer asks for it in the form', 'zwrotka-returns-refunds-for-woocommerce' ),
						'off'      => __( 'Never', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
					__( 'A withdrawal from the whole order always includes the cheapest standard delivery (EU Directive 2011/83, art. 13).', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'refund_fees'          => array( 'checkbox', __( 'Also refund extra fees when the whole order is returned', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'For example gift wrapping or a cash on delivery fee.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'restock_on_received'  => array( 'checkbox', __( 'Restock items when the return is received', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Returned goods go back into stock.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
			'appearance' => array(
				'withdrawal_button_label' => array( 'text', __( 'Withdrawal button label', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Must clearly state withdrawal (EU 2023/2673)', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'load_css'                => array( 'checkbox', __( 'Load the plugin stylesheet', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Turn off if your theme styles the form itself.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'style'                   => array( 'style', __( 'Button colour and corners', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Corners, for example 4px. 0px gives square corners.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
			'couriers'   => array(
				'inpost_api_client_id'       => array( 'text', __( 'InPost Returns API: client ID', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Ask your InPost account manager for Returns API keys (scopes api:returns:read and api:returns:write). With them the customer gets a code right away.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'inpost_api_secret'          => array( 'secret', __( 'InPost Returns API: client secret', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'inpost_api_org'             => array( 'text', __( 'InPost organization ID (UUID)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Sent by InPost with the keys. It is not the number from the InPost plugin.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'inpost_api_sandbox'         => array( 'checkbox', __( 'Test environment', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'For test keys. Test codes cannot be used to send a parcel.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'inpost_return_format'       => array(
					'select',
					__( 'What the customer gets', 'zwrotka-returns-refunds-for-woocommerce' ),
					array(
						'code'  => __( 'A code to enter at a Paczkomat', 'zwrotka-returns-refunds-for-woocommerce' ),
						'label' => __( 'A label to print (PDF)', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
				),
				'return_shipping_payer'      => array(
					'select',
					__( 'Who pays for the return shipment', 'zwrotka-returns-refunds-for-woocommerce' ),
					array(
						'shop'     => __( 'You (free return for the customer)', 'zwrotka-returns-refunds-for-woocommerce' ),
						'customer' => __( 'The customer (the cost is deducted from the refund)', 'zwrotka-returns-refunds-for-woocommerce' ),
					),
					__( 'Applies to withdrawals only: complaints, repairs and exchanges are always shipped at your cost. The customer can bear the cost only if you told them so before the purchase, for example in your terms. Otherwise you pay.', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'return_shipping_cost'       => array( 'money', __( 'Return shipment cost (gross)', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'InPost does not report its price, so enter what the shipment costs you. Used only when the customer pays: this amount is shown to the customer with the code and subtracted from the refund.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'inpost_parcel_size'         => array(
					'select',
					__( 'Parcel size', 'zwrotka-returns-refunds-for-woocommerce' ),
					array( '' => __( 'Default from your InPost account', 'zwrotka-returns-refunds-for-woocommerce' ) ) + InPostReturns::sizes(),
					__( 'You can change it for a single request before the code is generated. Up to 25 kg.', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'inpost_return_instant'      => array( 'checkbox', __( 'Generate the code without waiting for acceptance', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Off: the code is generated and e-mailed when the request is accepted, by you or automatically (complaints, see "Accept complaints automatically"). For a withdrawal that means "Awaiting shipment". On: a withdrawal gets the code right after it is submitted. You pay for every code and a generated return cannot be cancelled.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'inpost_return_skip_classes' => array( 'multi', __( 'No automatic code for these shipping classes', 'zwrotka-returns-refunds-for-woocommerce' ), self::shipping_classes(), __( 'For goods too big for a parcel locker.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
			'advanced'   => array(
				'number_format'            => array( 'text', __( 'Request number format', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Tokens: {Y} year, {y} short year, {m} month, {n:5} counter (zero-padded, restarts every year), {id} request ID. Needs {n} or {id}.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				'delete_data_on_uninstall' => array( 'checkbox', __( 'Delete all data when the plugin is uninstalled', 'zwrotka-returns-refunds-for-woocommerce' ), null, __( 'Leave off to keep requests and evidence after removing the plugin.', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			),
		);
	}

	/**
	 * Shipping classes: term ID => name.
	 *
	 * @return array
	 */
	private static function shipping_classes(): array {
		$out = array();
		foreach ( function_exists( 'WC' ) && WC()->shipping() ? WC()->shipping()->get_shipping_classes() : array() as $term ) {
			$out[ $term->term_id ] = $term->name;
		}
		return $out;
	}

	/**
	 * Current section id.
	 *
	 * @return string
	 */
	private static function section(): string {
		$s = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'start'; // phpcs:ignore WordPress.Security.NonceVerification
		return 'wizard' === $s || isset( self::sections()[ $s ] ) ? $s : 'start';
	}

	/**
	 * Render the current section.
	 */
	public static function render(): void {
		$section = self::section();
		if ( 'start' === $section ) {
			SettingsPreview::start();
			return;
		}
		if ( 'wizard' === $section ) {
			self::render_wizard();
			return;
		}
		$fields = self::fields();
		if ( ! isset( $fields[ $section ] ) ) {
			/**
			 * Renders a section added through the sections filter.
			 *
			 * @param string $section Section id.
			 */
			do_action( Prefix::hook( 'render_section' ), $section );
			return;
		}
		$values = self::values();

		echo '<div class="' . esc_attr( Prefix::css( 'layout' ) ) . '"><div class="' . esc_attr( Prefix::css( 'card' ) ) . '">';
		self::rows( $fields[ $section ], $values );
		if ( 'form' === $section ) {
			printf( '<p><a class="button" href="%s">%s</a> <span class="description">%s</span></p>', esc_url( self::url( FormBuilderPage::SECTION ) ), esc_html__( 'Add your own fields', 'zwrotka-returns-refunds-for-woocommerce' ), esc_html__( 'Extra fields, consents and visibility rules for each request type.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			echo '<h2>' . esc_html__( 'Pages', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2>';
			PagesSetup::render_settings();
		}
		if ( 'couriers' === $section ) {
			Registry::render_status();
		}
		if ( 'advanced' === $section ) {
			printf( '<p><a class="button" href="%s">%s</a> <a class="button" href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=' . Prefix::css( 'custom-statuses' ) ) ), esc_html__( 'Custom statuses', 'zwrotka-returns-refunds-for-woocommerce' ), esc_url( admin_url( 'admin.php?page=' . Prefix::css( 'reports' ) ) ), esc_html__( 'Returns reports', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		echo '</div>';
		SettingsPreview::aside( $section, $values );
		echo '</div>';
	}

	/**
	 * Settings as shown in the controls.
	 *
	 * @return array
	 */
	private static function values(): array {
		$values = Options::all();
		// The stored default is English so it stays translatable; show what the customer sees.
		$values['withdrawal_button_label'] = MyAccount::label();
		return $values;
	}

	/**
	 * Table of controls.
	 *
	 * @param array $fields Definitions.
	 * @param array $values Settings.
	 */
	private static function rows( array $fields, array $values ): void {
		echo '<table class="form-table">';
		foreach ( $fields as $key => $def ) {
			$name = Prefix::option( 'settings' ) . '[' . $key . ']';
			$if   = self::SHOW_IF[ $key ] ?? null;
			if ( $if ) {
				$on = '' === $if[1] ? ! empty( $values[ $if[0] ] ) : in_array( $if[1], (array) $values[ $if[0] ], true );
				// Hidden rows are still posted, so their values are kept.
				printf( '<tr data-zw-if="%s" data-zw-value="%s"%s>', esc_attr( $if[0] ), esc_attr( $if[1] ), $on ? '' : ' hidden' );
			} else {
				echo '<tr>';
			}
			echo '<th scope="row">' . esc_html( $def[1] ) . '</th><td>';
			self::control( $def[0], $name, $values[ $key ], $def[2] ?? array() );
			if ( ! empty( $def[3] ) ) {
				echo '<p class="description">' . esc_html( $def[3] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table>';
	}

	/**
	 * Current wizard step.
	 */
	private static function render_wizard(): void {
		$steps = self::wizard_steps();
		$step  = self::wizard_step();
		echo '<ol class="' . esc_attr( Prefix::css( 'progress' ) ) . '">';
		foreach ( $steps as $number => $data ) {
			printf( '<li class="%s"><a href="%s"><span class="num">%d</span><span class="name">%s</span></a></li>', esc_attr( $number < $step ? 'is-done' : ( $number === $step ? 'is-current' : '' ) ), esc_url( self::url( 'wizard' ) . '&step=' . $number ), (int) $number, esc_html( $data[0] ) );
		}
		echo '</ol>';
		if ( ! isset( $steps[ $step ] ) ) {
			echo '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '"><h2>' . esc_html__( 'All set!', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2><p>' . esc_html__( 'Here is what is left. You can change every answer later in the settings.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
			SettingsPreview::start();
			echo '<div class="' . esc_attr( Prefix::css( 'card' ) ) . '">';
			Registry::render_status();
			echo '</div>';
			printf( '<p><a class="button button-primary button-hero" href="%s">%s</a></p>', esc_url( self::url( 'start' ) ), esc_html__( 'Finish', 'zwrotka-returns-refunds-for-woocommerce' ) );
			return;
		}
		list( $title, $intro, $section, $keys ) = $steps[ $step ];
		$values                                 = self::values();
		echo '<div class="' . esc_attr( Prefix::css( 'layout' ) ) . '"><div class="' . esc_attr( Prefix::css( 'card' ) ) . '">';
		/* translators: 1: step number, 2: number of steps */
		echo '<p class="' . esc_attr( Prefix::css( 'kicker' ) ) . '">' . esc_html( sprintf( __( 'Step %1$d of %2$d', 'zwrotka-returns-refunds-for-woocommerce' ), $step, count( $steps ) ) ) . '</p>';
		echo '<h2>' . esc_html( $title ) . '</h2><p class="' . esc_attr( Prefix::css( 'lead' ) ) . '">' . esc_html( $intro ) . '</p>';
		if ( 'couriers' === $section ) {
			echo '<p class="notice notice-info inline"><span>' . esc_html__( 'No InPost keys yet? Skip this step. Everything else works without them and you can add the keys later. Ask your InPost account manager for Returns API keys (integracja@inpost.pl for test keys). Saving checks the connection.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</span></p>';
		}
		if ( '' === $section ) {
			PagesSetup::render_settings();
		} else {
			self::rows( self::pick( $section, $keys ), $values );
		}
		echo '</div>';
		if ( 'rules' !== $section || in_array( 'withdrawal_days', $keys, true ) ) {
			SettingsPreview::aside( $section, $values );
		}
		echo '</div>';
	}

	/**
	 * Chosen definitions of a section, in the given order.
	 *
	 * @param string $section Section id.
	 * @param array  $keys    Setting keys.
	 * @return array
	 */
	private static function pick( string $section, array $keys ): array {
		return array_replace( array_flip( $keys ), array_intersect_key( self::fields()[ $section ], array_flip( $keys ) ) );
	}

	/**
	 * Output one control.
	 *
	 * @param string $type  Control type.
	 * @param string $name  Input name.
	 * @param mixed  $value Current value.
	 * @param array  $opts  Options for select/multi.
	 */
	private static function control( string $type, string $name, $value, $opts ): void {
		switch ( $type ) {
			case 'checkbox':
				printf( '<input type="checkbox" name="%s" value="1" %s />', esc_attr( $name ), checked( $value, true, false ) );
				break;
			case 'number':
				printf( '<input type="number" min="%d" name="%s" value="%s" class="small-text" />', (int) ( $opts['min'] ?? 0 ), esc_attr( $name ), esc_attr( $value ) );
				break;
			case 'money':
				printf( '<input type="text" inputmode="decimal" name="%s" value="%s" class="small-text" /> %s', esc_attr( $name ), esc_attr( wc_format_localized_price( $value ) ), esc_html( get_woocommerce_currency_symbol() ) );
				break;
			case 'text':
			case 'ids':
				printf( '<input type="text" name="%s" value="%s" class="regular-text" />', esc_attr( $name ), esc_attr( is_array( $value ) ? implode( ', ', $value ) : $value ) );
				break;
			case 'secret':
				// Never printed back; an empty field keeps the stored value.
				printf( '<input type="password" name="%s" value="" class="regular-text" autocomplete="new-password" placeholder="%s" />', esc_attr( $name ), esc_attr( '' === $value ? '' : __( 'Saved. Type to replace.', 'zwrotka-returns-refunds-for-woocommerce' ) ) );
				break;
			case 'textarea':
				printf( '<textarea name="%s" rows="6" class="large-text">%s</textarea>', esc_attr( $name ), esc_textarea( implode( "\n", $value ) ) );
				break;
			case 'select':
				printf( '<select name="%s">', esc_attr( $name ) );
				foreach ( $opts as $k => $label ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $value, $k, false ), esc_html( $label ) );
				}
				echo '</select>';
				break;
			case 'multi':
				echo '<div class="' . esc_attr( Prefix::css( 'checks' ) ) . '">';
				foreach ( $opts as $k => $label ) {
					printf( '<label><input type="checkbox" name="%s[]" value="%s" %s /> %s</label>', esc_attr( $name ), esc_attr( $k ), checked( in_array( (string) $k, array_map( 'strval', $value ), true ), true, false ), esc_html( $label ) );
				}
				echo '</div>';
				break;
			case 'style':
				// The colour picker only takes the six-digit form.
				$color = preg_replace( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', '#$1$1$2$2$3$3', $value['primary'] );
				printf( '<input type="color" name="%1$s[primary]" value="%2$s" /> <input type="text" name="%1$s[radius]" value="%3$s" class="small-text" />', esc_attr( $name ), esc_attr( $color ), esc_attr( $value['radius'] ) );
				break;
		}//end switch
	}

	/**
	 * Save button of the settings screen and the wizard.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'save_settings' ) );
		self::save();
		$section = self::section();
		if ( 'wizard' === $section ) {
			$target = self::url( 'wizard' ) . '&step=' . ( self::wizard_step() + 1 );
			if ( 'couriers' === ( self::wizard_steps()[ self::wizard_step() ][2] ?? '' ) && Registry::all()['inpost_returns']->is_available() ) {
				Registry::check();
				$result = Registry::status()['inpost_returns'] ?? null;
				if ( $result && ! $result['ok'] ) {
					// Stay on the step so the keys can be corrected.
					add_settings_error( Prefix::hook( 'settings' ), 'inpost', __( 'InPost did not accept these keys:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' ' . $result['message'], 'error' );
					$target = self::url( 'wizard' ) . '&step=' . self::wizard_step();
				}
			}
		} else {
			if ( ! get_settings_errors() ) {
				add_settings_error( Prefix::hook( 'settings' ), 'saved', __( 'Settings saved.', 'zwrotka-returns-refunds-for-woocommerce' ), 'success' );
			}
			$target = add_query_arg( 'settings-updated', 'true', self::url( $section ) );
		}
		if ( get_settings_errors() ) {
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			$target = add_query_arg( 'settings-updated', 'true', $target );
		}
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Save the posted section or wizard step (nonce and capability are checked by the caller).
	 */
	public static function save(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			return;
		}
		$section = self::section();
		$pages   = 'form' === $section;
		if ( 'wizard' === $section ) {
			$step = self::wizard_steps()[ self::wizard_step() ] ?? null;
			if ( ! $step ) {
				return;
			}
			$pages  = '' === $step[2];
			$fields = $pages ? array() : self::pick( $step[2], $step[3] );
		} else {
			$all = self::fields();
			if ( ! isset( $all[ $section ] ) ) {
				if ( 'start' !== $section ) {
					/**
					 * Saves a section added through the sections filter.
					 *
					 * @param string $section Section id.
					 */
					do_action( Prefix::hook( 'save_section' ), $section );
				}
				return;
			}
			$fields = $all[ $section ];
		}//end if
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- verified by the caller; Options::sanitize() cleans every value.
		$posted = isset( $_POST[ Prefix::option( 'settings' ) ] ) ? (array) wp_unslash( $_POST[ Prefix::option( 'settings' ) ] ) : array();
		if ( $fields ) {
			$merged = Options::all();
			foreach ( $fields as $key => $def ) {
				if ( 'checkbox' === $def[0] ) {
					$merged[ $key ] = isset( $posted[ $key ] );
				} elseif ( 'multi' === $def[0] ) {
					$merged[ $key ] = isset( $posted[ $key ] ) ? (array) $posted[ $key ] : array();
				} elseif ( isset( $posted[ $key ] ) && ( 'secret' !== $def[0] || '' !== trim( (string) $posted[ $key ] ) ) ) {
					$merged[ $key ] = 'ids' === $def[0] ? explode( ',', (string) $posted[ $key ] ) : $posted[ $key ];
				}
			}
			update_option( Prefix::option( 'settings' ), Options::sanitize( $merged ) );
		}
		if ( $pages ) {
			PagesSetup::save_settings();
		}
	}
}
