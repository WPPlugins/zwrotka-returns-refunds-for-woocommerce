<?php
/**
 * Admin promo banner for WebAsedi store care and custom WooCommerce development.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Shown dismissibly on the WordPress dashboard (X snoozes for 20 days, plus a permanent
 * "Don't show again" option per WordPress.org Guideline 11) and permanently on the Zwrotka settings screen.
 */
final class PromoBanner {

	const SNOOZE_DAYS = 20;
	const URL_EN      = 'https://webasedi.com/';
	const URL_PL      = 'https://webasedi.com/pl/uslugi/opieka-nad-stronami-wordpress-woocommerce/';

	/**
	 * Register admin hooks.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ), 10, 0 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 10, 0 );
		add_action( 'admin_post_' . Prefix::hook( 'promo_dismiss' ), array( __CLASS__, 'handle_dismiss' ), 10, 0 );
	}

	/**
	 * Display mode for a given screen: 'dashboard', 'plugin', or ''.
	 *
	 * @param \WP_Screen|null $screen Screen to inspect; defaults to the current screen.
	 * @return string
	 */
	public static function mode( ?\WP_Screen $screen = null ): string {
		$screen = $screen ? $screen : ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
		if ( ! $screen || empty( $screen->id ) ) {
			return '';
		}
		if ( 'dashboard' === $screen->id ) {
			return 'dashboard';
		}
		$settings_suffix = '_page_' . Prefix::css( 'settings' );
		if ( substr( $screen->id, -strlen( $settings_suffix ) ) === $settings_suffix ) {
			return 'plugin';
		}
		return '';
	}

	/**
	 * Whether the dashboard banner is currently hidden for a user.
	 *
	 * @param int      $user_id User ID.
	 * @param int|null $now     Optional Unix timestamp for testing.
	 * @return bool
	 */
	public static function is_hidden_for_user( int $user_id, ?int $now = null ): bool {
		if ( $user_id < 1 ) {
			return true;
		}
		if ( get_user_meta( $user_id, Prefix::meta( 'promo_dismissed' ), true ) ) {
			return true;
		}
		$until = (int) get_user_meta( $user_id, Prefix::meta( 'promo_snoozed_until' ), true );
		return $until > ( null !== $now ? $now : time() );
	}

	/**
	 * Whether the banner should be rendered for the current request.
	 *
	 * @param \WP_Screen|null $screen  Optional screen override.
	 * @param int|null        $user_id Optional user ID override.
	 * @param int|null        $now     Optional timestamp override.
	 * @return bool
	 */
	public static function should_render( ?\WP_Screen $screen = null, ?int $user_id = null, ?int $now = null ): bool {
		if ( ! current_user_can( Prefix::capability() ) ) {
			return false;
		}
		$mode = self::mode( $screen );
		if ( '' === $mode ) {
			return false;
		}
		if ( 'dashboard' === $mode ) {
			return ! self::is_hidden_for_user( null !== $user_id ? $user_id : get_current_user_id(), $now );
		}
		return true;
	}

	/**
	 * Destination URL (Polish landing page for Polish locales, English otherwise).
	 *
	 * @return string
	 */
	public static function url(): string {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$url    = 0 === strpos( (string) $locale, 'pl' ) ? self::URL_PL : self::URL_EN;
		/**
		 * Filters the WebAsedi promo banner target URL.
		 *
		 * @param string $url Destination URL.
		 */
		return (string) apply_filters( Prefix::hook( 'promo_url' ), $url );
	}

	/**
	 * Signed admin-post URL for snoozing or permanently dismissing the dashboard banner.
	 *
	 * @param string $kind 'snooze' or 'forever'.
	 * @return string
	 */
	public static function dismiss_url( string $kind ): string {
		$kind = 'forever' === $kind ? 'forever' : 'snooze';
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => Prefix::hook( 'promo_dismiss' ),
					'mode'   => $kind,
				),
				admin_url( 'admin-post.php' )
			),
			Prefix::hook( 'promo_dismiss' )
		);
	}

	/**
	 * Enqueue plugin admin stylesheet when the banner will be shown.
	 */
	public static function enqueue(): void {
		if ( self::should_render() ) {
			$file = WA_ZWROTKA_PATH . 'assets/css/admin.css';
			$ver  = file_exists( $file ) ? WA_ZWROTKA_VERSION . '.' . filemtime( $file ) : WA_ZWROTKA_VERSION;
			wp_enqueue_style( Prefix::css( 'admin' ), WA_ZWROTKA_URL . 'assets/css/admin.css', array(), $ver );
		}
	}

	/**
	 * Save snooze (20 days) or permanent dismissal for the current user.
	 */
	public static function handle_dismiss(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'promo_dismiss' ) );
		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'snooze';
		$uid  = get_current_user_id();
		if ( 'forever' === $mode ) {
			update_user_meta( $uid, Prefix::meta( 'promo_dismissed' ), '1' );
			delete_user_meta( $uid, Prefix::meta( 'promo_snoozed_until' ) );
		} else {
			update_user_meta( $uid, Prefix::meta( 'promo_snoozed_until' ), time() + ( self::SNOOZE_DAYS * DAY_IN_SECONDS ) );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Render the banner markup.
	 *
	 * @param \WP_Screen|mixed $screen Optional screen override (tests).
	 */
	public static function render( $screen = null ): void {
		$screen = $screen instanceof \WP_Screen ? $screen : null;
		if ( ! self::should_render( $screen ) ) {
			return;
		}
		$mode = self::mode( $screen );
		$base = Prefix::css( 'promo' );
		printf(
			'<div class="notice %1$s %1$s--%2$s" role="region" aria-label="%3$s">',
			esc_attr( $base ),
			esc_attr( $mode ),
			esc_attr__( 'WebAsedi WooCommerce services', 'zwrotka-returns-refunds-for-woocommerce' )
		);
		echo '<div class="' . esc_attr( $base . '__body' ) . '">';
		printf(
			'<img class="%1$s" src="%2$s" alt="WebAsedi" width="114" height="15" decoding="async" />',
			esc_attr( $base . '__logo' ),
			esc_url( WA_ZWROTKA_URL . 'assets/img/webasedi-logo-light.svg' )
		);
		echo '<strong class="' . esc_attr( $base . '__title' ) . '">' . esc_html__( 'WooCommerce store care & custom development', 'zwrotka-returns-refunds-for-woocommerce' ) . '</strong>';
		echo '<p class="' . esc_attr( $base . '__text' ) . '">' . esc_html__( 'Zwrotka is 100% free and maintained by WebAsedi. Need reliable ongoing care for your online store or custom solutions built to grow your sales?', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		$features = array(
			__( 'Antivirus protection', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Continuous monitoring', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Fast response', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Proactive care', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Quick store changes', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		echo '<ul class="' . esc_attr( $base . '__list' ) . '">';
		foreach ( $features as $feature ) {
			echo '<li>' . esc_html( $feature ) . '</li>';
		}
		echo '</ul>';
		echo '<div class="' . esc_attr( $base . '__footer' ) . '">';
		echo '<div class="' . esc_attr( $base . '__cta-wrap' ) . '">';
		printf(
			'<a class="%1$s" href="%2$s" target="_blank" rel="noopener noreferrer">%3$s <span aria-hidden="true">&#8599;</span></a>',
			esc_attr( $base . '__cta' ),
			esc_url( self::url() ),
			esc_html__( 'Explore WebAsedi', 'zwrotka-returns-refunds-for-woocommerce' )
		);
		echo '<span class="' . esc_attr( $base . '__price' ) . '">' . esc_html__( 'Starting from $100 / mo', 'zwrotka-returns-refunds-for-woocommerce' ) . '</span>';
		echo '</div>';
		if ( 'dashboard' === $mode ) {
			echo '<div class="' . esc_attr( $base . '__dismiss' ) . '">';
			printf(
				'<a class="%1$s" href="%2$s">%3$s</a>',
				esc_attr( $base . '__never' ),
				esc_url( self::dismiss_url( 'forever' ) ),
				esc_html__( "Don't show again", 'zwrotka-returns-refunds-for-woocommerce' )
			);
			printf(
				'<a class="%1$s" href="%2$s" aria-label="%3$s" title="%3$s">&times;</a>',
				esc_attr( $base . '__close' ),
				esc_url( self::dismiss_url( 'snooze' ) ),
				esc_attr__( 'Hide for 20 days', 'zwrotka-returns-refunds-for-woocommerce' )
			);
			echo '</div>';
		}
		echo '</div>';
		echo '</div>';
		echo '</div>';
	}
}
