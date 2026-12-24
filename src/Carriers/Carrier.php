<?php
/**
 * A courier the shop can use for returns.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Carriers;

defined( 'ABSPATH' ) || exit;

/**
 * A new courier is a class implementing this, added through the carriers filter.
 */
interface Carrier {

	/**
	 * Stable key.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Name shown to people.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Whether the data needed to connect is filled in.
	 *
	 * @return bool
	 */
	public function is_available(): bool;

	/**
	 * Cheap authenticated call proving the data still works.
	 *
	 * @return true|\WP_Error
	 */
	public function health_check();
}
