<?php
/**
 * Uninstall: capability, transients and options always; requests and the wallet table only when the user opted in.
 *
 * @package Zwrotka
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
	\WebAsedi\Zwrotka\Uninstaller::run();
}
