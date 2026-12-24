<?php
/**
 * Guest status page: the request behind a signed link.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Shows one request (status, items, shop messages, label) and lets the guest cancel it while that is still allowed.
 */
final class StatusPage {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_shortcode( Prefix::hook( 'status' ), array( __CLASS__, 'render' ) );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ) );
		add_action( 'admin_post_' . self::cancel_action(), array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_nopriv_' . self::cancel_action(), array( __CLASS__, 'handle_cancel' ) );
	}

	/**
	 * Admin-post action of the guest cancel form.
	 *
	 * @return string
	 */
	public static function cancel_action(): string {
		return Prefix::hook( 'status_cancel' );
	}

	/**
	 * Keep the status page out of page caches.
	 */
	public static function no_cache(): void {
		$page = (int) Options::get( 'status_page_id' );
		if ( $page && is_page( $page ) ) {
			self::send_no_cache();
		}
	}

	/**
	 * DONOTCACHEPAGE and no-cache headers.
	 */
	private static function send_no_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- cache-plugin convention.
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Shortcode output. An invalid or expired link shows a generic message and no data.
	 *
	 * @return string
	 */
	public static function render(): string {
		// The shortcode may sit on any page.
		self::send_no_cache();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signature is the credential of a read-only view.
		$id        = isset( $_GET[ Prefix::css( 'request' ) ] ) ? absint( $_GET[ Prefix::css( 'request' ) ] ) : 0;
		$signature = isset( $_GET[ Prefix::css( 'sig' ) ] ) ? sanitize_text_field( wp_unslash( $_GET[ Prefix::css( 'sig' ) ] ) ) : '';
		// phpcs:enable
		$request = ( new GuestAccess() )->verify_status( $id, $signature );
		if ( ! $request ) {
			return '<p class="' . esc_attr( Prefix::css( 'requests' ) ) . '">' . esc_html__( 'This link is not valid or has expired.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		}
		$row = MyAccount::row( $request );
		// Downloads need the order owner's session.
		$row['files']         = array();
		$row['cancel_action'] = self::cancel_action();
		$row['cancel_nonce']  = Prefix::hook( 'status_cancel_' . $request->id() );
		$row['cancel_extra']  = array( 'sig' => $signature );
		ob_start();
		echo MyAccount::result_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in result_notice().
		Template::get(
			'myaccount/requests.php',
			array(
				'logged_in' => true,
				'rows'      => array( $row ),
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Cancel through a status link: the signature is proof of access.
	 *
	 * @param int    $id        Request ID.
	 * @param string $signature Signature from the link.
	 * @return true|\WP_Error
	 */
	public static function cancel( int $id, string $signature ) {
		if ( ! ( new GuestAccess() )->verify_status( $id, $signature ) ) {
			return new \WP_Error( 'forbidden', __( 'This link is not valid or has expired.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return MyAccount::cancel_request( $id, true );
	}

	/**
	 * Cancel form handler: nonce bound to the request, then the signature is checked again.
	 */
	public static function handle_cancel(): void {
		$id = isset( $_POST['request_id'] ) ? absint( $_POST['request_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( Prefix::hook( 'status_cancel_' . $id ) );
		$signature = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : '';
		$result    = self::cancel( $id, $signature );
		MyAccount::redirect_with_result( $result );
	}
}
