<?php
/**
 * InPost "Szybkie zwroty": the Returns API v1 (drop-off code or label).
 *
 * @package Zwrotka
 * @see https://developers.inpost-group.com/openapi/returns-v1.json
 */

namespace WebAsedi\Zwrotka\Carriers;

use WebAsedi\Zwrotka\Frontend\GuestAccess;
use WebAsedi\Zwrotka\Frontend\ReturnSlip;
use WebAsedi\Zwrotka\Frontend\Template;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Requests\StatusMachine;
use WebAsedi\Zwrotka\Settings\Options;
use WebAsedi\Zwrotka\Support\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * The shop's own API keys; one return shipment per request. The API has no cancel call.
 */
final class InPostReturns implements Carrier {

	/**
	 * Locker sizes: height in cm; every one is 38 x 64 and takes up to 25 kg.
	 */
	const SIZES = array(
		'a' => 8,
		'b' => 19,
		'c' => 41,
	);

	/**
	 * Hooks.
	 */
	public static function register(): void {
		// Before the e-mails (priority 10), so they already carry the code.
		add_action( Prefix::hook( 'request_created' ), array( __CLASS__, 'on_created' ), 5 );
		add_action( Prefix::hook( 'request_status_changed' ), array( __CLASS__, 'on_status_changed' ), 5 );
		foreach ( array( 'admin_post_', 'admin_post_nopriv_' ) as $prefix ) {
			add_action( $prefix . Prefix::hook( 'inpost_label' ), array( __CLASS__, 'handle_label' ) );
		}
		add_action( 'admin_post_' . Prefix::hook( 'inpost_generate' ), array( __CLASS__, 'handle_generate' ) );
		add_action( 'admin_post_' . Prefix::hook( 'inpost_send' ), array( __CLASS__, 'handle_send' ) );
		add_action( 'admin_post_' . Prefix::hook( 'inpost_size' ), array( __CLASS__, 'handle_size' ) );
		add_action( 'admin_footer', array( __CLASS__, 'footer_form' ) );
		add_action( 'add_meta_boxes_' . RequestPostType::POST_TYPE, array( __CLASS__, 'add_box' ) );
	}

	/**
	 * Size key => name with dimensions.
	 *
	 * @return array<string,string>
	 */
	public static function sizes(): array {
		$out = array();
		foreach ( self::SIZES as $key => $height ) {
			$out[ $key ] = sprintf( '%s (%d × 38 × 64 cm)', strtoupper( $key ), $height );
		}
		return $out;
	}

	/**
	 * Key.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'inpost_returns';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'InPost Szybkie zwroty (API)', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * Keys are filled in.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return self::configured();
	}

	/**
	 * Ask for a fresh token: proves the client ID and secret.
	 *
	 * @return true|\WP_Error
	 */
	public function health_check() {
		$token = self::token( true );
		return is_wp_error( $token ) ? $token : true;
	}

	/**
	 * Client ID, secret and organization ID are all there.
	 *
	 * @return bool
	 */
	public static function configured(): bool {
		return '' !== Options::get( 'inpost_api_client_id' ) && '' !== Options::get( 'inpost_api_secret' ) && '' !== Options::get( 'inpost_api_org' );
	}

	/**
	 * Whether a return can be made for this request now.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function eligible( Request $request ): bool {
		if ( ! self::configured() || ! self::open( $request ) ) {
			return false;
		}
		$order   = wc_get_order( $request->order_id() );
		$country = $order ? ( $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country() ) : '';
		// shortcut: returns from Poland only; other origins need their own rules (GB a subdivision code).
		return $order && in_array( $country, array( '', 'PL' ), true );
	}

	/**
	 * Goods of a shipping class the shop excluded from parcel lockers.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function skipped( Request $request ): bool {
		$skip  = (array) Options::get( 'inpost_return_skip_classes' );
		$order = $skip ? wc_get_order( $request->order_id() ) : null;
		if ( ! $order ) {
			return false;
		}
		foreach ( array_keys( $request->items() ) as $item_id ) {
			$item    = $order->get_item( (int) $item_id );
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product && in_array( (int) $product->get_shipping_class_id(), $skip, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stored return of a request: id, tracking, code, expires, sandbox. Empty array when none.
	 *
	 * @param Request $request Request.
	 * @return array
	 */
	public static function record( Request $request ): array {
		$record = get_post_meta( $request->id(), Prefix::meta( 'inpost_return' ), true );
		return is_array( $record ) ? $record : array();
	}

	/**
	 * Amount of the return shipment deducted from the refund (customer-paid withdrawals only).
	 *
	 * @param Request $request Request.
	 * @return float
	 */
	public static function deduction( Request $request ): float {
		$record = self::record( $request );
		return RequestType::WITHDRAWAL === $request->type() && 'customer' === ( $record['payer'] ?? '' ) ? (float) ( $record['cost'] ?? 0 ) : 0.0;
	}

	/**
	 * What the customer sees: the code or label, "on its way", or null.
	 *
	 * @param Request $request Request.
	 * @return array|null
	 */
	public static function view( Request $request ): ?array {
		$record = self::record( $request );
		if ( $record ) {
			if ( ! self::open( $request ) || self::expired( $record ) ) {
				return null;
			}
			return array(
				'pending'   => false,
				'code'      => $record['code'],
				'label_url' => '' === $record['code'] ? self::label_url( $request, true ) : '',
				'expires'   => $record['expires'] ? wp_date( (string) get_option( 'date_format' ), $record['expires'] ) : '',
				'cost'      => self::price( $request, self::deduction( $request ) ),
			);
		}
		return self::eligible( $request ) && ! self::skipped( $request ) ? array( 'pending' => true ) : null;
	}

	/**
	 * Plain-text price in the order's currency; empty for zero.
	 *
	 * @param Request $request Request.
	 * @param float   $amount  Amount.
	 * @return string
	 */
	public static function price( Request $request, float $amount ): string {
		$order = wc_get_order( $request->order_id() );
		return $amount > 0 && $order ? html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Print the block of view().
	 *
	 * @param array $view  View data.
	 * @param bool  $plain Plain text.
	 */
	public static function render( array $view, bool $plain = false ): void {
		Template::get( $plain ? 'inpost-return-plain.php' : 'inpost-return.php', array( 'view' => $view ) );
	}

	/**
	 * Create the return shipment, once per request. A failure is stored for the admin.
	 *
	 * @param Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function create( Request $request ) {
		return Lock::with(
			'inpost:' . $request->id(),
			static function () use ( $request ) {
				$record = self::record( $request );
				if ( $record && ! self::expired( $record ) ) {
					return true;
				}
				$result = self::send( $request );
				if ( is_wp_error( $result ) ) {
					update_post_meta( $request->id(), Prefix::meta( 'inpost_return_error' ), $result->get_error_message() );
					return $result;
				}
				update_post_meta( $request->id(), Prefix::meta( 'inpost_return' ), $result );
				delete_post_meta( $request->id(), Prefix::meta( 'inpost_return_error' ) );
				return true;
			}
		);
	}

	/**
	 * New request: an auto-accepted complaint, or a withdrawal the shop does not make wait, gets its code at once.
	 *
	 * @param Request $request Request.
	 */
	public static function on_created( Request $request ): void {
		// A withdrawal has its confirmation e-mail; anything else accepted at birth has no e-mail to carry the code.
		if ( self::auto( $request ) && RequestType::WITHDRAWAL !== $request->type() ) {
			self::announce( $request );
		}
	}

	/**
	 * Accepted by the shop: the status e-mail that follows carries the code.
	 *
	 * @param Request $request Request.
	 */
	public static function on_status_changed( Request $request ): void {
		self::auto( $request );
	}

	/**
	 * PDF of the label.
	 *
	 * @param Request $request Request.
	 * @return string|\WP_Error
	 */
	public static function label_pdf( Request $request ) {
		$record = self::record( $request );
		if ( ! $record || '' !== $record['code'] ) {
			return new \WP_Error( 'no_label', __( 'There is no label for this request.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$response = self::api( 'GET', '/shipments/' . rawurlencode( $record['tracking'] ) . '/label', array( 'headers' => array( 'Accept' => 'application/pdf;format=A4' ) ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = wp_remote_retrieve_body( $response );
		return 0 === strpos( $body, '%PDF' ) ? $body : new \WP_Error( 'no_label', __( 'InPost did not send the label.', 'zwrotka-returns-refunds-for-woocommerce' ) );
	}

	/**
	 * Label download for the customer or the shop.
	 */
	public static function handle_label(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signature or the session is the credential of a read-only view.
		$id        = isset( $_GET['request_id'] ) ? absint( $_GET['request_id'] ) : 0;
		$signature = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		// phpcs:enable
		$request = $id ? ( new RequestRepository() )->find( $id ) : null;
		if ( ! $request || ! ReturnSlip::can_view( $request, $signature ) ) {
			wp_die( esc_html__( 'This link is not valid or has expired.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$pdf = self::label_pdf( $request );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), '', array( 'response' => 502 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'inpost-' . $request->number() . '.pdf' ) . '"' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/**
	 * Admin: generate and e-mail the customer.
	 */
	public static function handle_generate(): void {
		$request = self::authorize( 'inpost_generate' );
		if ( self::eligible( $request ) && true === self::create( $request ) ) {
			self::announce( $request );
		}
		self::back( $request );
	}

	/**
	 * Admin: e-mail the existing code again.
	 */
	public static function handle_send(): void {
		$request = self::authorize( 'inpost_send' );
		if ( self::view( $request ) ) {
			self::announce( $request );
		}
		self::back( $request );
	}

	/**
	 * Side box on the request screen.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function add_box( $post ): void {
		$request = ( new RequestRepository() )->find( (int) $post->ID );
		if ( $request && RequestType::CANCELLATION !== $request->type() && ( self::configured() || self::record( $request ) ) ) {
			add_meta_box( Prefix::css( 'inpost' ), __( 'InPost return', 'zwrotka-returns-refunds-for-woocommerce' ), array( __CLASS__, 'render_box' ), RequestPostType::POST_TYPE, 'side', 'high' );
		}
	}

	/**
	 * Box content.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function render_box( $post ): void {
		$request = ( new RequestRepository() )->find( (int) $post->ID );
		if ( ! $request ) {
			return;
		}
		$record = self::record( $request );
		$error  = (string) get_post_meta( $request->id(), Prefix::meta( 'inpost_return_error' ), true );
		if ( $record ) {
			if ( '' !== $record['code'] ) {
				echo '<p>' . esc_html__( 'Drop-off code:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' <strong>' . esc_html( $record['code'] ) . '</strong></p>';
			} else {
				echo '<p><a class="button" href="' . esc_url( self::label_url( $request, false ) ) . '">' . esc_html__( 'Download label (PDF)', 'zwrotka-returns-refunds-for-woocommerce' ) . '</a></p>';
			}
			echo '<p>' . esc_html__( 'Tracking number:', 'zwrotka-returns-refunds-for-woocommerce' ) . ' ' . esc_html( $record['tracking'] ) . '</p>';
			$cost = self::price( $request, (float) ( $record['cost'] ?? 0 ) );
			if ( '' !== $cost ) {
				echo '<p>' . esc_html(
					'customer' === ( $record['payer'] ?? '' ) && RequestType::WITHDRAWAL === $request->type()
					/* translators: %s: amount */
					? sprintf( __( 'Return shipment cost: %s, deducted from the refund.', 'zwrotka-returns-refunds-for-woocommerce' ), $cost )
					/* translators: %s: amount */
					: sprintf( __( 'Return shipment cost: %s, paid by you.', 'zwrotka-returns-refunds-for-woocommerce' ), $cost )
				) . '</p>';
			}
			if ( $record['expires'] ) {
				/* translators: %s: date */
				echo '<p>' . esc_html( sprintf( self::expired( $record ) ? __( 'Expired on %s.', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Valid until %s.', 'zwrotka-returns-refunds-for-woocommerce' ), wp_date( (string) get_option( 'date_format' ), $record['expires'] ) ) ) . '</p>';
			}
			if ( $record['sandbox'] ) {
				echo '<p>' . esc_html__( 'Made in the test environment: it cannot be used to send a parcel.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			}
		}//end if
		if ( ! empty( $record['size'] ) ) {
			echo '<p>' . esc_html__( 'Parcel size', 'zwrotka-returns-refunds-for-woocommerce' ) . ': ' . esc_html( self::sizes()[ $record['size'] ] ?? $record['size'] ) . '</p>';
		}
		if ( ( ! $record || self::expired( $record ) ) && self::configured() && ! in_array( $request->status(), StatusMachine::CLOSING, true ) ) {
			self::size_field( $request );
		}
		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . '</p></div>';
		}
		if ( $record && ! self::expired( $record ) ) {
			if ( self::view( $request ) ) {
				self::button( $request, 'inpost_send', __( 'E-mail it to the customer again', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
		} elseif ( self::eligible( $request ) ) {
			if ( self::skipped( $request ) ) {
				echo '<p>' . esc_html__( 'These goods are in a shipping class excluded from automatic returns. Check that they fit in a parcel locker.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
			}
			self::button( $request, 'inpost_generate', __( 'Generate and e-mail the customer', 'zwrotka-returns-refunds-for-woocommerce' ) );
		} elseif ( ! $record ) {
			echo '<p>' . esc_html__( 'A return can be generated once the request is accepted, for a delivery address in Poland.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * Size of this request's parcel; saved as soon as it is picked, so accepting afterwards uses it.
	 *
	 * @param Request $request Request.
	 */
	private static function size_field( Request $request ): void {
		$default = self::sizes()[ Options::get( 'inpost_parcel_size' ) ] ?? __( 'Default from your InPost account', 'zwrotka-returns-refunds-for-woocommerce' );
		$chosen  = (string) get_post_meta( $request->id(), Prefix::meta( 'inpost_size' ), true );
		$id      = Prefix::css( 'inpost-size' );
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Parcel size', 'zwrotka-returns-refunds-for-woocommerce' ) . '</label><br><select id="' . esc_attr( $id ) . '" name="size" form="' . esc_attr( $id ) . '-form" onchange="this.form.submit()">';
		/* translators: %s: parcel size chosen in the settings */
		echo '<option value="">' . esc_html( sprintf( __( 'As in settings: %s', 'zwrotka-returns-refunds-for-woocommerce' ), $default ) ) . '</option>';
		foreach ( self::sizes() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $chosen, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * The size field's form, printed outside the post form (forms cannot nest).
	 */
	public static function footer_form(): void {
		$screen = get_current_screen();
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || RequestPostType::POST_TYPE !== $screen->post_type || ! $post ) {
			return;
		}
		printf( '<form id="%s" method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="request_id" value="%d">', esc_attr( Prefix::css( 'inpost-size' ) . '-form' ), esc_url( admin_url( 'admin-post.php' ) ), esc_attr( Prefix::hook( 'inpost_size' ) ), (int) $post->ID );
		wp_nonce_field( Prefix::hook( 'inpost_size_' . $post->ID ) );
		echo '</form>';
	}

	/**
	 * Admin: remember the size picked for one request.
	 */
	public static function handle_size(): void {
		$request = self::authorize( 'inpost_size' );
		$size    = isset( $_POST['size'] ) ? sanitize_key( wp_unslash( $_POST['size'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in authorize().
		if ( isset( self::SIZES[ $size ] ) ) {
			update_post_meta( $request->id(), Prefix::meta( 'inpost_size' ), $size );
		} else {
			delete_post_meta( $request->id(), Prefix::meta( 'inpost_size' ) );
		}
		self::back( $request );
	}

	/**
	 * Generate on acceptance; a new withdrawal too when the shop does not want to wait.
	 *
	 * @param Request $request Request.
	 * @return bool Whether a new return was made.
	 */
	private static function auto( Request $request ): bool {
		$accepted = in_array( $request->status(), array( RequestStatus::ACCEPTED, RequestStatus::AWAITING_SHIPMENT ), true );
		if ( ( ! $accepted && ! Options::get( 'inpost_return_instant' ) ) || self::record( $request ) || ! self::eligible( $request ) || self::skipped( $request ) ) {
			return false;
		}
		return true === self::create( $request );
	}

	/**
	 * Tell the customer (the e-mail hangs on this action).
	 *
	 * @param Request $request Request.
	 */
	private static function announce( Request $request ): void {
		do_action( Prefix::hook( 'return_code_ready' ), $request );
	}

	/**
	 * A withdrawal needs no approval; anything else waits for the shop to accept it.
	 *
	 * @param Request $request Request.
	 * @return bool
	 */
	public static function open( Request $request ): bool {
		if ( RequestType::CANCELLATION === $request->type() ) {
			return false;
		}
		$open = RequestType::WITHDRAWAL === $request->type()
			? array( RequestStatus::REGISTERED, RequestStatus::ACCEPTED, RequestStatus::AWAITING_SHIPMENT )
			: array( RequestStatus::ACCEPTED, RequestStatus::AWAITING_SHIPMENT );
		return in_array( $request->status(), $open, true );
	}

	/**
	 * Whether the code can no longer be used.
	 *
	 * @param array $record Record.
	 * @return bool
	 */
	private static function expired( array $record ): bool {
		return $record['expires'] && $record['expires'] < time();
	}

	/**
	 * The create call.
	 *
	 * @param Request $request Request.
	 * @return array|\WP_Error Record.
	 */
	private static function send( Request $request ) {
		$order = wc_get_order( $request->order_id() );
		if ( ! $order ) {
			return new \WP_Error( 'no_order', __( 'The order no longer exists.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$phone = self::phone( (string) $order->get_billing_phone() );
		if ( '' === $phone ) {
			return new \WP_Error( 'no_phone', __( 'InPost needs a mobile phone number. Add it to the order\'s billing details and generate again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$code = 'code' === Options::get( 'inpost_return_format' );
		$body = array(
			'sender'            => array_filter(
				array(
					'firstName' => (string) $order->get_billing_first_name(),
					'lastName'  => (string) $order->get_billing_last_name(),
					'email'     => $request->customer_email(),
					'phone'     => $phone,
				)
			),
			'origin'            => array( 'countryCode' => 'PL' ),
			'references'        => array( 'orderNumber' => $request->number() ),
			'enableDropOffCode' => $code,
		);
		$size = (string) get_post_meta( $request->id(), Prefix::meta( 'inpost_size' ), true );
		$size = '' !== $size ? $size : (string) Options::get( 'inpost_parcel_size' );
		// Without it InPost takes the size set on the shop's account.
		if ( isset( self::SIZES[ $size ] ) ) {
			$body['parcels'] = array(
				array(
					'dimensions' => array(
						'length' => '64',
						'width'  => '38',
						'height' => (string) self::SIZES[ $size ],
						'unit'   => 'CM',
					),
				),
			);
		}
		/**
		 * Filters the InPost return request, e.g. to add the parcel size or another recipient.
		 *
		 * @param array   $body    Body of POST .../shipments.
		 * @param Request $request Request.
		 */
		$body     = (array) apply_filters( Prefix::hook( 'inpost_return_body' ), $body, $request );
		$response = self::api(
			'POST',
			'/shipments',
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		$parcel = $data['parcels'][0] ?? array();
		$record = array(
			'id'       => sanitize_text_field( (string) ( $data['id'] ?? '' ) ),
			'tracking' => sanitize_text_field( (string) ( $parcel['trackingNumber'] ?? '' ) ),
			'code'     => $code ? sanitize_text_field( (string) ( $parcel['dropOffCode'] ?? '' ) ) : '',
			'expires'  => (int) strtotime( (string) ( $data['expirationDate'] ?? '' ) ),
			'sandbox'  => (bool) Options::get( 'inpost_api_sandbox' ),
			'size'     => isset( $body['parcels'] ) ? $size : '',
			// Frozen now: changing the settings later does not change what this customer was told.
			'payer'    => (string) Options::get( 'return_shipping_payer' ),
			'cost'     => (float) Options::get( 'return_shipping_cost' ),
		);
		if ( '' === $record['id'] || '' === $record['tracking'] || ( $code && '' === $record['code'] ) ) {
			return new \WP_Error( 'unexpected', __( 'InPost answered without a code. Check the InPost panel before generating again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		return $record;
	}

	/**
	 * E.164, a nine-digit number being Polish.
	 *
	 * @param string $raw Phone as typed.
	 * @return string Empty when unusable.
	 */
	public static function phone( string $raw ): string {
		$phone = preg_replace( '/[\s\-().]/', '', $raw );
		if ( 0 === strpos( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		} elseif ( preg_match( '/^\d{9}$/', $phone ) ) {
			$phone = '+48' . $phone;
		} elseif ( preg_match( '/^48\d{9}$/', $phone ) ) {
			$phone = '+' . $phone;
		}
		return preg_match( '/^\+[1-9]\d{7,14}$/', $phone ) ? $phone : '';
	}

	/**
	 * API host.
	 *
	 * @return string
	 */
	private static function host(): string {
		return Options::get( 'inpost_api_sandbox' ) ? 'https://stage-api.inpost-group.com' : 'https://api.inpost-group.com';
	}

	/**
	 * OAuth client credentials token, cached until shortly before it expires.
	 *
	 * @param bool $fresh Skip the cache.
	 * @return string|\WP_Error
	 */
	private static function token( bool $fresh = false ) {
		$key   = self::token_key();
		$token = $fresh ? false : get_transient( $key );
		if ( $token ) {
			return $token;
		}
		$response = wp_remote_post(
			self::host() . '/oauth2/token',
			array(
				'timeout' => 10,
				'body'    => array(
					'grant_type'    => 'client_credentials',
					'client_id'     => Options::get( 'inpost_api_client_id' ),
					'client_secret' => Options::get( 'inpost_api_secret' ),
					'scope'         => 'openid api:returns:read api:returns:write',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'unreachable', __( 'Could not reach InPost. Try again in a moment.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$token = is_array( $data ) && isset( $data['access_token'] ) && is_string( $data['access_token'] ) ? sanitize_text_field( $data['access_token'] ) : '';
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || '' === $token || preg_match( '/\s/', $token ) ) {
			return new \WP_Error( 'rejected', __( 'InPost rejected the client ID or secret of the Returns API.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$ttl = max( 30, min( DAY_IN_SECONDS, absint( $data['expires_in'] ?? 300 ) - 30 ) );
		set_transient( $key, $token, $ttl );
		return $token;
	}

	/**
	 * Cache key of the token: changes with the keys and the environment.
	 *
	 * @return string
	 */
	private static function token_key(): string {
		return Prefix::hook( 'inpost_token_' . md5( self::host() . Options::get( 'inpost_api_client_id' ) . Options::get( 'inpost_api_secret' ) ) );
	}

	/**
	 * Authorized call under the organization.
	 *
	 * @param string $method Method.
	 * @param string $path   Path below the organization.
	 * @param array  $args   Request arguments.
	 * @return array|\WP_Error Response with a 2xx status.
	 */
	private static function api( string $method, string $path, array $args ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args['method']                   = $method;
		$args['timeout']                  = 15;
		$args['headers']['Authorization'] = 'Bearer ' . $token;
		$response                         = wp_remote_request( self::host() . '/returns/v1/organizations/' . rawurlencode( (string) Options::get( 'inpost_api_org' ) ) . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'unreachable', __( 'No answer from InPost. Check the InPost panel before generating again.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return $response;
		}
		if ( 401 === $status ) {
			delete_transient( self::token_key() );
		}
		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$message = sanitize_text_field( (string) ( $data['message'] ?? '' ) );
		/* translators: 1: HTTP status code, 2: InPost's message */
		return new \WP_Error( 'inpost', trim( sprintf( __( 'InPost answered with error %1$d. %2$s', 'zwrotka-returns-refunds-for-woocommerce' ), $status, $message ) ) );
	}

	/**
	 * Label download address.
	 *
	 * @param Request $request Request.
	 * @param bool    $signed  Add the guest signature (leave it out for admin links).
	 * @return string
	 */
	private static function label_url( Request $request, bool $signed ): string {
		return add_query_arg(
			array_filter(
				array(
					'action'     => Prefix::hook( 'inpost_label' ),
					'request_id' => $request->id(),
					'sig'        => $signed ? GuestAccess::status_signature( $request ) : '',
				)
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Nonced admin button.
	 *
	 * @param Request $request Request.
	 * @param string  $action  Action.
	 * @param string  $label   Label.
	 */
	private static function button( Request $request, string $action, string $label ): void {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( $action ) . '&request_id=' . $request->id() ), Prefix::hook( $action . '_' . $request->id() ) );
		echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
	}

	/**
	 * Capability, nonce and request of an admin button.
	 *
	 * @param string $action Action.
	 * @return Request
	 */
	private static function authorize( string $action ): Request {
		$id = isset( $_REQUEST['request_id'] ) ? absint( $_REQUEST['request_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( $action . '_' . $id ) );
		$request = ( new RequestRepository() )->find( $id );
		if ( ! $request ) {
			wp_die( esc_html__( 'This link is not valid or has expired.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 404 ) );
		}
		return $request;
	}

	/**
	 * Return to the request screen.
	 *
	 * @param Request $request Request.
	 */
	private static function back( Request $request ): void {
		wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $request->id() ) );
		exit;
	}
}
