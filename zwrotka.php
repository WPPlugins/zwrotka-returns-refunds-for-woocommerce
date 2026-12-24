<?php
/**
 * Plugin Name:       Zwrotka – Returns & Refunds for WooCommerce
 * Description:       Withdrawals, returns, complaints and courier labels for WooCommerce stores.
 * Version:           1.0.1
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:   woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   10.9
 * Author:            WebAsedi
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zwrotka-returns-refunds-for-woocommerce
 *
 * @package Zwrotka
 */

defined( 'ABSPATH' ) || exit;

define( 'WA_ZWROTKA_VERSION', '1.0.1' );
define( 'WA_ZWROTKA_FILE', __FILE__ );
define( 'WA_ZWROTKA_PATH', plugin_dir_path( __FILE__ ) );
define( 'WA_ZWROTKA_URL', plugin_dir_url( __FILE__ ) );

if ( ! is_readable( WA_ZWROTKA_PATH . 'vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Zwrotka cannot start: vendor/autoload.php is missing. Reinstall the plugin from a release package or run "composer install".', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></div>';
		}
	);
	return;
}
require_once WA_ZWROTKA_PATH . 'vendor/autoload.php';

register_activation_hook( __FILE__, array( \WebAsedi\Zwrotka\Requests\RequestPostType::class, 'grant_capability' ) );
register_activation_hook( __FILE__, array( \WebAsedi\Zwrotka\Frontend\MyAccount::class, 'activate' ) );
register_activation_hook( __FILE__, array( \WebAsedi\Zwrotka\Admin\PagesSetup::class, 'create_all' ) );
register_activation_hook( __FILE__, array( \WebAsedi\Zwrotka\Wallet\WalletLedger::class, 'install' ) );
register_activation_hook( __FILE__, array( \WebAsedi\Zwrotka\Settings\SettingsPage::class, 'flag_wizard' ) );
register_deactivation_hook( __FILE__, array( \WebAsedi\Zwrotka\Frontend\UploadHandler::class, 'unschedule' ) );
register_deactivation_hook( __FILE__, array( \WebAsedi\Zwrotka\Compliance\DeadlineGuard::class, 'unschedule' ) );
add_action( 'before_woocommerce_init', array( \WebAsedi\Zwrotka\Compat::class, 'declare_compat' ) );
add_action( 'plugins_loaded', array( \WebAsedi\Zwrotka\Plugin::instance(), 'boot' ), 20 );
