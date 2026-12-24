<?php
/**
 * Registers the WooCommerce e-mails and wires them to plugin actions.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * E-mail wiring.
 */
final class Emails {

	const CLASSES = array(
		WithdrawalConfirmation::class,
		RequestStatusChanged::class,
		AdminNewRequest::class,
		NewMessage::class,
		DeadlineDigest::class,
		ReturnCode::class,
	);

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'add_classes' ) );
		add_action( Prefix::hook( 'withdrawal_confirmed' ), self::forward( WithdrawalConfirmation::class ), 10, 1 );
		add_action( Prefix::hook( 'request_created' ), self::forward( AdminNewRequest::class ), 10, 1 );
		add_action( Prefix::hook( 'request_status_changed' ), self::forward( RequestStatusChanged::class ), 10, 3 );
		add_action( Prefix::hook( 'return_code_ready' ), self::forward( ReturnCode::class ), 10, 1 );
		add_action( Prefix::hook( 'daily' ), self::forward( DeadlineDigest::class ), 20, 0 );
		add_action( Prefix::hook( 'message_added' ), self::forward( NewMessage::class ), 10, 4 );
	}

	/**
	 * Add the e-mail classes to WooCommerce.
	 *
	 * @param array $emails Registered e-mails.
	 * @return array
	 */
	public static function add_classes( $emails ): array {
		foreach ( self::CLASSES as $class_name ) {
			$emails[ $class_name ] = new $class_name();
		}
		return $emails;
	}

	/**
	 * Callback that calls trigger() on the shared e-mail instance.
	 *
	 * @param string $email_class E-mail class.
	 * @return callable
	 */
	private static function forward( string $email_class ): callable {
		return static function ( ...$args ) use ( $email_class ) {
			$emails = \WC()->mailer()->get_emails();
			if ( isset( $emails[ $email_class ] ) ) {
				$emails[ $email_class ]->trigger( ...$args );
			}
		};
	}
}
