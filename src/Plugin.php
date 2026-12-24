<?php
/**
 * Plugin bootstrap.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka;

defined( 'ABSPATH' ) || exit;

/**
 * Registers modules once WooCommerce is available.
 */
final class Plugin {

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot modules (plugins_loaded, priority 20).
	 */
	public function boot(): void {
		/**
		 * Filters whether WooCommerce is active.
		 *
		 * @param bool $active Whether the WooCommerce class exists.
		 */
		if ( ! apply_filters( Prefix::hook( 'woocommerce_active' ), class_exists( 'WooCommerce' ) ) ) {
			add_action( 'admin_notices', array( $this, 'missing_woocommerce_notice' ) );
			return;
		}

		Settings\SettingsPage::register();
		Settings\ProductFields::register();
		Requests\RequestPostType::register();
		Requests\RequestRepository::register();
		Requests\MessageRepository::register();
		Emails\Emails::register();
		Withdrawal\WithdrawalService::register();
		Frontend\FormRenderer::register();
		Frontend\Shortcodes::register();
		Frontend\MyAccount::register();
		Frontend\StatusPage::register();
		Frontend\ReturnSlip::register();
		Integrations\Elementor\Loader::register();
		Blocks\Blocks::register();
		Frontend\FormHandler::register();
		Frontend\UploadHandler::register();
		Refunds\RefundService::register();
		Wallet\WalletLedger::maybe_install();
		Wallet\WalletCheckout::register();
		Wallet\WalletBlocksIntegration::register();
		Compliance\DeadlineGuard::register();
		Carriers\Registry::register();
		Compliance\EvidenceLog::register();
		Compliance\AbuseSignal::register();
		Privacy\Privacy::register();
		Admin\PagesSetup::register();
		Reports\ReportQuery::register();
		Rest\RequestsController::register();
		if ( is_admin() ) {
			Admin\AdminActions::register();
			Admin\RequestListTable::register();
			Admin\RequestMetaBox::register();
			Admin\OrderMetaBox::register();
			Admin\ManualRequestPage::register();
			Admin\FormBuilderPage::register();
			Admin\CustomStatusesPage::register();
			Admin\PromoBanner::register();
			Reports\ReportsPage::register();
			Export\CsvExporter::register();
		}

		/**
		 * Fires after all plugin modules are registered.
		 */
		do_action( Prefix::hook( 'loaded' ) );
	}

	/**
	 * Admin notice shown when WooCommerce is missing.
	 */
	public function missing_woocommerce_notice(): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Zwrotka requires WooCommerce 8.0 or newer. Install and activate WooCommerce, then reactivate Zwrotka.', 'zwrotka-returns-refunds-for-woocommerce' )
		);
	}
}
