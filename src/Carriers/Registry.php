<?php
/**
 * Couriers: daily connection check and warnings.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Carriers;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point for everything about couriers.
 */
final class Registry {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		// Scheduled by DeadlineGuard.
		add_action( Prefix::hook( 'daily' ), array( __CLASS__, 'check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_post_' . Prefix::hook( 'check_carriers' ), array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_' . Prefix::hook( 'dismiss_carriers' ), array( __CLASS__, 'handle_dismiss' ) );
		InPostReturns::register();
		add_action( 'update_option_' . Prefix::option( 'settings' ), array( __CLASS__, 'forget_returns' ), 10, 2 );
	}

	/**
	 * All couriers.
	 *
	 * @return array<string,Carrier>
	 */
	public static function all(): array {
		/**
		 * Filters the couriers.
		 *
		 * @param Carrier[] $carriers Couriers.
		 */
		$carriers = (array) apply_filters( Prefix::hook( 'carriers' ), array( new InPostReturns() ) );
		$out      = array();
		foreach ( $carriers as $carrier ) {
			if ( $carrier instanceof Carrier ) {
				$out[ $carrier->id() ] = $carrier;
			}
		}
		return $out;
	}

	/**
	 * Result of the last check per courier: ok, message, time.
	 *
	 * @return array
	 */
	public static function status(): array {
		$status = get_option( Prefix::option( 'carrier_status' ), array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Check every courier that has its data filled in.
	 */
	public static function check(): void {
		$new = array();
		foreach ( self::all() as $id => $carrier ) {
			if ( ! $carrier->is_available() ) {
				continue;
			}
			$result     = $carrier->health_check();
			$new[ $id ] = array(
				'ok'      => true === $result,
				'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
				'time'    => time(),
			);
		}
		update_option( Prefix::option( 'carrier_status' ), $new, false );
	}

	/**
	 * New Returns API keys: the old verdict about them no longer says anything.
	 *
	 * @param mixed $old Old settings.
	 * @param mixed $settings New settings.
	 */
	public static function forget_returns( $old, $settings ): void {
		foreach ( array( 'inpost_api_client_id', 'inpost_api_secret', 'inpost_api_org', 'inpost_api_sandbox' ) as $key ) {
			if ( ( $old[ $key ] ?? null ) !== ( $settings[ $key ] ?? null ) ) {
				$status = self::status();
				unset( $status['inpost_returns'] );
				update_option( Prefix::option( 'carrier_status' ), $status, false );
				return;
			}
		}
	}

	/**
	 * Connection state on the settings screen.
	 */
	public static function render_status(): void {
		$status = self::status();
		echo '<h2>' . esc_html__( 'Courier connections', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h2><table class="widefat striped"><tbody>';
		foreach ( self::all() as $id => $carrier ) {
			$row = $status[ $id ] ?? null;
			if ( ! $carrier->is_available() ) {
				$text = __( 'Not set up. Enter the client ID, secret and organization ID above and save.', 'zwrotka-returns-refunds-for-woocommerce' );
			} elseif ( ! $row ) {
				$text = __( 'Found. Not checked yet.', 'zwrotka-returns-refunds-for-woocommerce' );
			} else {
				$when = wp_date( get_option( 'date_format' ) . ' H:i', (int) $row['time'] );
				$text = $row['ok']
					/* translators: %s: date and time */
					? sprintf( __( 'Connected. Last check: %s.', 'zwrotka-returns-refunds-for-woocommerce' ), $when )
					: $row['message'] . ' (' . $when . ')';
			}
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $carrier->label() ), esc_html( $text ) );
		}//end foreach
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'check_carriers' ) ), Prefix::hook( 'check_carriers' ) );
		echo '</tbody></table><p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Check now', 'zwrotka-returns-refunds-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * Warning while a courier connection is broken.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( Prefix::capability() )
			|| time() - (int) get_user_meta( get_current_user_id(), Prefix::meta( 'carriers_dismissed' ), true ) < DAY_IN_SECONDS ) {
			return;
		}
		$carriers = self::all();
		foreach ( self::status() as $id => $row ) {
			if ( ! empty( $row['ok'] ) || ! isset( $carriers[ $id ] ) ) {
				continue;
			}
			$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'dismiss_carriers' ) ), Prefix::hook( 'dismiss_carriers' ) );
			printf(
				'<div class="notice notice-error"><p><strong>Zwrotka – %s:</strong> %s <a href="%s">%s</a> | <a href="%s">%s</a></p></div>',
				esc_html( $carriers[ $id ]->label() ),
				esc_html( $row['message'] ),
				esc_url( SettingsPage::url( 'couriers' ) ),
				esc_html__( 'Courier settings', 'zwrotka-returns-refunds-for-woocommerce' ),
				esc_url( $dismiss ),
				esc_html__( 'Hide for a day', 'zwrotka-returns-refunds-for-woocommerce' )
			);
		}
	}

	/**
	 * "Check now".
	 */
	public static function handle_check(): void {
		self::authorize( 'check_carriers' );
		self::check();
		wp_safe_redirect( SettingsPage::url( 'couriers' ) );
		exit;
	}

	/**
	 * "Hide for a day".
	 */
	public static function handle_dismiss(): void {
		self::authorize( 'dismiss_carriers' );
		update_user_meta( get_current_user_id(), Prefix::meta( 'carriers_dismissed' ), time() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Capability and nonce of an admin-post link.
	 *
	 * @param string $action Action.
	 */
	private static function authorize( string $action ): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( $action ) );
	}
}
