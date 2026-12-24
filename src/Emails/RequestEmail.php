<?php
/**
 * Shared base of the plugin e-mails.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Emails;

use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Frontend\GuestAccess;
use WebAsedi\Zwrotka\Frontend\ReturnSlip;
use WebAsedi\Zwrotka\Carriers\InPostReturns;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * WC_Email with plugin templates and the recipients filter.
 */
abstract class RequestEmail extends \WC_Email {

	/**
	 * Request being mailed.
	 *
	 * @var Request|null
	 */
	protected $request = null;

	/**
	 * Extra template arguments.
	 *
	 * @var array
	 */
	protected $extra = array();

	/**
	 * Default editable body (may use the placeholders).
	 *
	 * @return string
	 */
	abstract protected function default_body(): string;

	/**
	 * Set id, titles and templates, then let WooCommerce load the settings.
	 *
	 * @param string $slug        ID suffix, also the template name.
	 * @param string $title       Settings title.
	 * @param string $description Settings description.
	 * @param bool   $customer    Whether it goes to the customer.
	 */
	protected function setup( string $slug, string $title, string $description, bool $customer ): void {
		$this->id             = Prefix::UNDERSCORE . $slug;
		$this->customer_email = $customer;
		$this->title          = $title;
		$this->description    = $description;
		$this->template_html  = 'emails/' . str_replace( '_', '-', $slug ) . '.php';
		$this->template_plain = 'emails/plain/' . str_replace( '_', '-', $slug ) . '.php';
		$this->template_base  = WA_ZWROTKA_PATH . 'templates/';
		parent::__construct();
		if ( ! $customer ) {
			$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
		}
	}

	/**
	 * Request of the mail being sent.
	 *
	 * @return Request|null
	 */
	public function request(): ?Request {
		return $this->request;
	}

	/**
	 * Send to a recipient (after the recipients filter).
	 *
	 * @param Request $request   Request.
	 * @param string  $recipient Default recipient.
	 * @param array   $extra     Extra template arguments.
	 */
	protected function dispatch( Request $request, string $recipient, array $extra = array() ): void {
		// Erased customers keep a placeholder address; nobody gets mail there.
		if ( $this->is_customer_email() && wp_privacy_anonymize_data( 'email', '' ) === $recipient ) {
			return;
		}
		$this->request   = $request;
		$this->extra     = $extra;
		$this->object    = wc_get_order( $request->order_id() );
		$this->recipient = $recipient;
		// The subject may use them too (it is plain text).
		$this->fill_placeholders( true );
		/**
		 * Filters the e-mail recipients.
		 *
		 * @param string  $recipient Recipient(s).
		 * @param string  $email_id  E-mail ID.
		 * @param Request $request   Request.
		 */
		$this->recipient = (string) apply_filters( Prefix::hook( 'email_recipients' ), $recipient, $this->id, $request );
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
	}

	/**
	 * Admin e-mails: the configured recipient.
	 *
	 * @return string
	 */
	protected function admin_recipient(): string {
		return (string) $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	/**
	 * Admin e-mails get a recipient setting.
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		$at                = array_search( 'heading', array_keys( $this->form_fields ), true );
		$at                = false === $at ? 1 : $at + 1;
		$this->form_fields = array_merge(
			array_slice( $this->form_fields, 0, $at, true ),
			array(
				'body' => array(
					'title'       => __( 'E-mail body', 'zwrotka-returns-refunds-for-woocommerce' ),
					'type'        => 'textarea',
					'css'         => 'width:400px;height:130px;',
					/* translators: %s: list of placeholders */
					'description' => sprintf( __( 'Replaces the introduction of the e-mail. Placeholders: %s', 'zwrotka-returns-refunds-for-woocommerce' ), '{order_number}, {request_number}, {status}, {customer_name}, {policy_link}, {label_link}, {deadline}, {status_link}, {slip_link}' ),
					'default'     => $this->default_body(),
				),
			),
			array_slice( $this->form_fields, $at, null, true )
		);
		if ( ! $this->is_customer_email() ) {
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
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return $this->render( $this->template_html, false );
	}

	/**
	 * Plain body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return $this->render( $this->template_plain, true );
	}

	/**
	 * Render a template.
	 *
	 * @param string $template   Template.
	 * @param bool   $plain_text Plain text.
	 * @return string
	 */
	private function render( string $template, bool $plain_text ): string {
		// Before heading, additional content and body are formatted, so every one gets values escaped for its medium.
		$this->fill_placeholders( $plain_text );
		return wc_get_template_html(
			$template,
			array_merge(
				array(
					'request'            => $this->request,
					'order'              => $this->object,
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'body'               => $plain_text ? $this->body_plain() : $this->body_html(),
					'sent_to_admin'      => ! $this->is_customer_email(),
					'plain_text'         => $plain_text,
					'email'              => $this,
					'inpost_return'      => $this->request ? InPostReturns::view( $this->request ) : null,
				),
				$this->extra
			),
			'',
			$this->template_base
		);
	}

	/**
	 * Stored body, the default when empty.
	 *
	 * @return string
	 */
	private function raw_body(): string {
		$body = (string) $this->get_option( 'body', $this->default_body() );
		return '' === trim( $body ) ? $this->default_body() : $body;
	}

	/**
	 * Body for HTML mails: placeholders escaped, markup limited to post markup, paragraphs.
	 *
	 * @return string
	 */
	private function body_html(): string {
		$this->fill_placeholders( false );
		return wpautop( wp_kses_post( $this->format_string( $this->raw_body() ) ) );
	}

	/**
	 * Body for plain-text mails: no tags at all.
	 *
	 * @return string
	 */
	private function body_plain(): string {
		$this->fill_placeholders( true );
		$text = (string) preg_replace( '#<br\s*/?>|</p>#i', "\n", $this->format_string( $this->raw_body() ) );
		return trim( wp_strip_all_tags( $text ) );
	}

	/**
	 * Load the placeholder values of the current request into WC_Email::$placeholders.
	 *
	 * @param bool $plain Plain-text values (HTML mails get escaped values and anchors).
	 */
	private function fill_placeholders( bool $plain ): void {
		$request = $this->request;
		if ( ! $request ) {
			return;
		}
		$text = static function ( string $value ) use ( $plain ): string {
			return $plain ? $value : esc_html( $value );
		};
		$link = static function ( string $url, string $label ) use ( $plain ): string {
			if ( '' === $url ) {
				return '';
			}
			return $plain ? $url : sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $label ) );
		};

		$statuses = RequestStatus::labels();
		$name     = '' !== $request->customer_name() ? $request->customer_name() : $request->customer_email();
		$policy   = (int) FormConfig::for_type( $request->type() )['policy_page_id'];
		$policy   = $policy && 'publish' === get_post_status( $policy ) ? $policy : 0;
		$deadline = '';
		if ( RequestType::COMPLAINT === $request->type() && in_array( $request->status(), DeadlineGuard::open_statuses(), true ) ) {
			$deadline = wp_date( get_option( 'date_format' ), DeadlineGuard::deadline( $request )->getTimestamp() );
		}

		$placeholders = array(
			'{order_number}'   => $text( self::order_number( $request ) ),
			'{request_number}' => $text( $request->number() ),
			'{status}'         => $text( $statuses[ $request->status() ] ?? $request->status() ),
			'{customer_name}'  => $text( $name ),
			'{policy_link}'    => $policy ? $link( (string) get_permalink( $policy ), get_the_title( $policy ) ) : '',
			'{label_link}'     => $link( (string) get_post_meta( $request->id(), Prefix::meta( 'label_url' ), true ), __( 'Return label', 'zwrotka-returns-refunds-for-woocommerce' ) ),
			'{deadline}'       => $text( $deadline ),
			// The signed link only goes to the customer, never to the shop.
			'{status_link}'    => $this->is_customer_email() ? $link( ( new GuestAccess() )->status_link( $request ), __( 'Check the status of your request', 'zwrotka-returns-refunds-for-woocommerce' ) ) : '',
			'{slip_link}'      => $this->is_customer_email() && ReturnSlip::available( $request ) ? $link( ReturnSlip::url( $request ), __( 'Print the return slip', 'zwrotka-returns-refunds-for-woocommerce' ) ) : '',
		);
		/**
		 * Filters the e-mail placeholders ('{key}' => value). Values for HTML mails must be escaped by the filter.
		 *
		 * @param array         $placeholders Placeholders.
		 * @param Request       $request      Request.
		 * @param RequestEmail  $email        E-mail.
		 */
		$placeholders       = (array) apply_filters( Prefix::hook( 'email_placeholders' ), $placeholders, $request, $this );
		$this->placeholders = array_merge( $this->placeholders, array_map( 'strval', array_filter( $placeholders, 'is_scalar' ) ) );
	}

	/**
	 * Order number for display.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	public static function order_number( Request $request ): string {
		$order = wc_get_order( $request->order_id() );
		return $order ? $order->get_order_number() : (string) $request->order_id();
	}
}
