<?php
/**
 * Daily digest of requests close to their statutory deadline (admin).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Sent at most once a day, only when something is due or overdue, and only when the deadline_digest setting is on.
 */
final class DeadlineDigest extends \WC_Email {

	/**
	 * Requests listed in the mail: number, edit URL, due timestamp, type label.
	 *
	 * @var array
	 */
	private $items = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = Prefix::UNDERSCORE . 'deadline_digest';
		$this->customer_email = false;
		$this->title          = __( 'Deadline digest (admin)', 'zwrotka-returns-refunds-for-woocommerce' );
		$this->description    = __( 'Daily list of requests due within 3 days or overdue. Switched on in the Zwrotka settings; not sent when the list is empty.', 'zwrotka-returns-refunds-for-woocommerce' );
		$this->template_html  = 'emails/deadline-digest.php';
		$this->template_plain = 'emails/plain/deadline-digest.php';
		$this->template_base  = WA_ZWROTKA_PATH . 'templates/';
		parent::__construct();
		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '[{site_title}]: Return deadlines approaching', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Return deadlines approaching', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Recipient setting.
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		$this->form_fields = array_merge(
			array_slice( $this->form_fields, 0, 1, true ),
			array(
				'recipient' => array(
					'title'       => __( 'Recipient(s)', 'zwrotka-returns-refunds-for-woocommerce' ),
					'type'        => 'text',
					'description' => __( 'Comma-separated e-mail addresses.', 'zwrotka-returns-refunds-for-woocommerce' ),
					'default'     => get_option( 'admin_email' ),
					'desc_tip'    => true,
				),
			),
			array_slice( $this->form_fields, 1, null, true )
		);
	}

	/**
	 * Send the digest.
	 */
	public function trigger(): void {
		$today = gmdate( 'Y-m-d' );
		if ( ! Options::get( 'deadline_digest' ) || ! $this->is_enabled() || get_option( Prefix::option( 'digest_last' ) ) === $today ) {
			return;
		}
		$this->items = array();
		foreach ( DeadlineGuard::due( DeadlineGuard::WARN_DAYS ) as $request ) {
			$this->items[] = array(
				'number'   => $request->number(),
				'url'      => admin_url( 'post.php?post=' . $request->id() . '&action=edit' ),
				'due'      => (int) DeadlineGuard::due_at( $request ),
				'type'     => RequestType::labels()[ $request->type() ] ?? $request->type(),
				'customer' => $request->customer_name(),
			);
		}
		if ( ! $this->items || ! $this->get_recipient() ) {
			return;
		}
		update_option( Prefix::option( 'digest_last' ), $today, false );
		$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	/**
	 * Template arguments.
	 *
	 * @param bool $plain_text Plain text.
	 * @return array
	 */
	private function args( bool $plain_text ): array {
		return array(
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'items'              => $this->items,
			'sent_to_admin'      => true,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->args( false ), '', $this->template_base );
	}

	/**
	 * Plain body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->args( true ), '', $this->template_base );
	}
}
