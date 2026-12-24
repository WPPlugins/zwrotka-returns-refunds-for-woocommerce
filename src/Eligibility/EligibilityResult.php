<?php
/**
 * Eligibility verdict.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Eligibility;

defined( 'ABSPATH' ) || exit;

/**
 * Value object. Reason: '', 'late', 'excluded_art38', 'excluded', 'status', 'fully_returned'.
 */
final class EligibilityResult {

	/**
	 * Whether the request may be filed.
	 *
	 * @var bool
	 */
	public bool $eligible;

	/**
	 * Why not (empty when eligible).
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * False when settings hide the option in the UI while the statutory path stays open.
	 *
	 * @var bool
	 */
	public bool $visible = true;

	/**
	 * Constructor.
	 *
	 * @param bool   $eligible Eligible.
	 * @param string $reason   Reason code.
	 */
	public function __construct( bool $eligible = true, string $reason = '' ) {
		$this->eligible = $eligible;
		$this->reason   = $reason;
	}
}
