<?php
/**
 * Public pages: created on activation, replaceable in the settings.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * One page per enabled request type (return-form block) plus the status page.
 */
final class PagesSetup {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_post_' . Prefix::hook( 'create_pages' ), array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_' . Prefix::hook( 'dismiss_pages_notice' ), array( __CLASS__, 'dismiss' ) );
		foreach ( array( 'wp_update_nav_menu', 'wp_update_nav_menu_item', 'wp_delete_nav_menu', 'update_option_widget_nav_menu', 'update_option_theme_mods_' . get_option( 'stylesheet' ) ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget_menu_check' ) );
		}
	}

	/**
	 * Slots (type key or 'status') => default page title.
	 *
	 * @return array
	 */
	public static function slots(): array {
		$titles  = array(
			'withdrawal'   => __( 'Withdraw from the contract', 'zwrotka-returns-refunds-for-woocommerce' ),
			'complaint'    => __( 'Complaint', 'zwrotka-returns-refunds-for-woocommerce' ),
			'cancellation' => __( 'Cancel an order', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		$enabled = (array) Options::get( 'enabled_types' );
		$labels  = RequestType::labels();
		$slots   = array();
		foreach ( RequestType::all() as $type ) {
			if ( in_array( $type, $enabled, true ) ) {
				$slots[ $type ] = $titles[ $type ] ?? $labels[ $type ];
			}
		}
		$slots['status'] = __( 'Request status', 'zwrotka-returns-refunds-for-woocommerce' );
		return $slots;
	}

	/**
	 * Page stored in a slot (not checked for existence).
	 *
	 * @param string $slot Type key or 'status'.
	 * @return int
	 */
	public static function stored_id( string $slot ): int {
		if ( 'status' === $slot ) {
			return (int) Options::get( 'status_page_id' );
		}
		$id = (int) FormConfig::for_type( $slot )['page_id'];
		// The withdrawal button's page counts as the withdrawal page.
		return ! $id && 'withdrawal' === $slot ? (int) Options::get( 'form_page_id' ) : $id;
	}

	/**
	 * Whether an ID is an existing, non-trashed page.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function usable( int $id ): bool {
		$post = $id ? get_post( $id ) : null;
		return $post && 'page' === $post->post_type && 'trash' !== $post->post_status;
	}

	/**
	 * Remember a page in its slot.
	 *
	 * @param string $slot Slot.
	 * @param int    $id   Page ID.
	 */
	public static function store( string $slot, int $id ): void {
		if ( 'status' === $slot ) {
			update_option( Prefix::option( 'settings' ), Options::sanitize( array_merge( Options::all(), array( 'status_page_id' => $id ) ) ) );
			return;
		}
		FormConfig::save_type( $slot, array( 'page_id' => $id ) );
		// The mandatory withdrawal button always leads to the chosen withdrawal page.
		if ( 'withdrawal' === $slot && self::usable( $id ) ) {
			update_option( Prefix::option( 'settings' ), Options::sanitize( array_merge( Options::all(), array( 'form_page_id' => $id ) ) ) );
		}
	}

	/**
	 * Create the missing pages (activation and the settings button).
	 *
	 * @return array Slot => page ID.
	 */
	public static function create_all(): array {
		self::load_translations();
		$ids = array();
		foreach ( self::slots() as $slot => $title ) {
			$id = self::stored_id( $slot );
			if ( ! self::usable( $id ) ) {
				$content = 'status' === $slot
					? '<!-- wp:shortcode -->[' . Prefix::hook( 'status' ) . ']<!-- /wp:shortcode -->'
					: '<!-- wp:' . Prefix::DASH . '/return-form ' . wp_json_encode( array( 'types' => $slot ) ) . ' /-->';
				$id      = (int) wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_title'   => $title,
						'post_content' => $content,
					)
				);
				if ( $id ) {
					self::store( $slot, $id );
				}
			}
			$ids[ $slot ] = $id;
		}
		delete_transient( Prefix::hook( 'pages_in_menu' ) );
		return $ids;
	}

	/**
	 * Activation runs before the plugin boots, so the page titles and the defaults saved with them would be English.
	 */
	private static function load_translations(): void {
		$mo = WA_ZWROTKA_PATH . 'languages/zwrotka-returns-refunds-for-woocommerce-' . determine_locale() . '.mo';
		if ( is_readable( $mo ) && ! is_textdomain_loaded( 'zwrotka-returns-refunds-for-woocommerce' ) ) {
			load_textdomain( 'zwrotka-returns-refunds-for-woocommerce', $mo );
		}
	}

	/**
	 * Whether a menu links one of the pages. Always false on block themes.
	 *
	 * @return bool
	 */
	public static function linked_in_menu(): bool {
		$ids = array();
		foreach ( array_keys( self::slots() ) as $slot ) {
			if ( self::usable( self::stored_id( $slot ) ) ) {
				$ids[] = self::stored_id( $slot );
			}
		}
		return $ids && self::in_menu( $ids );
	}

	/**
	 * Settings section: one page picker per slot and the create button.
	 */
	public static function render_settings(): void {
		echo '<table class="form-table">';
		foreach ( self::slots() as $slot => $title ) {
			echo '<tr><th scope="row">' . esc_html( $title ) . '</th><td>';
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes the dropdown; the arguments are not output.
			$select = wp_dropdown_pages(
				array(
					'name'              => Prefix::option( 'pages' ) . '[' . $slot . ']',
					'selected'          => self::stored_id( $slot ),
					'show_option_none'  => esc_html__( '— None —', 'zwrotka-returns-refunds-for-woocommerce' ),
					'option_none_value' => '0',
					'echo'              => false,
				)
			);
			echo $select;
			// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</td></tr>';
		}
		echo '</table>';
		printf(
			'<p><a class="button" href="%s">%s</a> <span class="description">%s</span></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'create_pages' ) ), Prefix::hook( 'create_pages' ) ) ),
			esc_html__( 'Create pages', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html__( 'Creates the pages that are still missing; existing ones are left alone.', 'zwrotka-returns-refunds-for-woocommerce' )
		);
	}

	/**
	 * Save the pickers (WooCommerce has verified nonce and capability).
	 */
	public static function save_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- verified by WooCommerce; absint() below.
		$posted = isset( $_POST[ Prefix::option( 'pages' ) ] ) ? (array) wp_unslash( $_POST[ Prefix::option( 'pages' ) ] ) : array();
		foreach ( array_keys( self::slots() ) as $slot ) {
			if ( ! isset( $posted[ $slot ] ) ) {
				continue;
			}
			$id = absint( is_scalar( $posted[ $slot ] ) ? $posted[ $slot ] : 0 );
			if ( 'withdrawal' === $slot && ! self::usable( $id ) ) {
				// The withdrawal button is mandatory: keep the previous page.
				if ( function_exists( 'add_settings_error' ) ) {
					add_settings_error( Prefix::hook( 'settings' ), 'page', __( 'The withdrawal page cannot be empty; the previous page was kept.', 'zwrotka-returns-refunds-for-woocommerce' ) );
				}
				continue;
			}
			self::store( $slot, $id );
		}
		delete_transient( Prefix::hook( 'pages_in_menu' ) );
	}

	/**
	 * "Create pages" button.
	 */
	public static function handle_create(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'create_pages' ) );
		self::create_all();
		wp_safe_redirect( \WebAsedi\Zwrotka\Settings\SettingsPage::url( 'form' ) );
		exit;
	}

	/**
	 * Drop the cached "a page is in a menu" answer.
	 */
	public static function forget_menu_check(): void {
		delete_transient( Prefix::hook( 'pages_in_menu' ) );
	}

	/**
	 * Whether a classic menu links one of the pages. Block themes keep their navigation in blocks, which is too
	 * uncertain to inspect: there the notice stays until it is dismissed.
	 *
	 * @param int[] $ids Page IDs.
	 * @return bool
	 */
	private static function in_menu( array $ids ): bool {
		if ( wp_is_block_theme() ) {
			return false;
		}
		$cache = get_transient( Prefix::hook( 'pages_in_menu' ) );
		if ( is_array( $cache ) && $cache['ids'] === $ids ) {
			return (bool) $cache['in'];
		}
		$found = false;
		// A menu nobody displays does not count: only theme locations and menu widgets.
		$shown = array_merge( array_values( get_nav_menu_locations() ), array_column( array_filter( (array) get_option( 'widget_nav_menu' ), 'is_array' ), 'nav_menu' ) );
		foreach ( array_unique( array_filter( array_map( 'intval', $shown ) ) ) as $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
				if ( 'page' === $item->object && in_array( (int) $item->object_id, $ids, true ) ) {
					$found = true;
					break 2;
				}
			}
		}
		set_transient(
			Prefix::hook( 'pages_in_menu' ),
			array(
				'ids' => $ids,
				'in'  => $found,
			),
			DAY_IN_SECONDS
		);
		return $found;
	}

	/**
	 * Whether the "add the page to your menu" notice applies: pages exist, none is in a menu, not dismissed by this user.
	 *
	 * @return bool
	 */
	public static function notice_visible(): bool {
		if ( get_user_meta( get_current_user_id(), Prefix::meta( 'pages_notice_dismissed' ), true ) ) {
			return false;
		}
		$ids = array();
		foreach ( array_keys( self::slots() ) as $slot ) {
			if ( self::usable( self::stored_id( $slot ) ) ) {
				$ids[] = self::stored_id( $slot );
			}
		}
		return $ids && ! self::in_menu( $ids );
	}

	/**
	 * Dismissible admin notice.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( Prefix::capability() ) || ! self::notice_visible() ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'dismiss_pages_notice' ) ), Prefix::hook( 'dismiss_pages_notice' ) );
		printf(
			'<div class="notice notice-info"><p><strong>%s</strong> %s <a href="%s">%s</a> &middot; <a href="%s">%s</a></p></div>',
			esc_html__( 'Add the returns page to your menu or footer.', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_html__( 'Customers need a visible way to reach the withdrawal form.', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_url( admin_url( wp_is_block_theme() ? 'site-editor.php?p=%2Fnavigation' : 'nav-menus.php' ) ),
			esc_html__( 'Edit menus', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'zwrotka-returns-refunds-for-woocommerce' )
		);
	}

	/**
	 * Hide the notice for this user.
	 */
	public static function dismiss(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'dismiss_pages_notice' ) );
		update_user_meta( get_current_user_id(), Prefix::meta( 'pages_notice_dismissed' ), 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
