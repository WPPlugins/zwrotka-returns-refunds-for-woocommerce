<?php
/**
 * Front-end form renderer (shortcode).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Eligibility\EligibilityChecker;
use WebAsedi\Zwrotka\Eligibility\WindowCalculator;
use WebAsedi\Zwrotka\Forms\FormConfig;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Renders lookup, form, summary and success views.
 */
final class FormRenderer {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ) );
	}

	/**
	 * Keep pages with order data (access cookie, result or order argument) out of page caches.
	 */
	public static function no_cache(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only.
		if ( ! isset( $_COOKIE[ Prefix::hook( 'access' ) ] ) && ! isset( $_GET[ Prefix::css( 'result' ) ] ) && ! isset( $_GET[ Prefix::css( 'order' ) ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- cache-plugin convention.
		}
		nocache_headers();
	}

	/**
	 * Load the stylesheet (once) unless disabled in settings.
	 */
	private function enqueue(): void {
		if ( ! Options::get( 'load_css' ) ) {
			return;
		}
		$handle = Prefix::css( 'frontend' );
		wp_enqueue_style( $handle, WA_ZWROTKA_URL . 'assets/css/frontend.css', array(), WA_ZWROTKA_VERSION );
		$style = (array) Options::get( 'style' );
		wp_add_inline_style(
			$handle,
			sprintf(
				':root{--%1$s:%2$s;--%3$s:%4$s;}',
				Prefix::css( 'primary' ),
				sanitize_hex_color( (string) ( $style['primary'] ?? '' ) ) ? $style['primary'] : '#1e1e1e',
				Prefix::css( 'radius' ),
				preg_match( '/^\d{1,2}(px|rem)$/', (string) ( $style['radius'] ?? '' ) ) ? $style['radius'] : '4px'
			)
		);
	}

	/**
	 * Labels of request types.
	 *
	 * @return array
	 */
	public function type_labels(): array {
		return array(
			RequestType::WITHDRAWAL   => __( 'Withdrawal from the contract', 'zwrotka-returns-refunds-for-woocommerce' ),
			RequestType::COMPLAINT    => __( 'Complaint', 'zwrotka-returns-refunds-for-woocommerce' ),
			RequestType::CANCELLATION => __( 'Cancel the order', 'zwrotka-returns-refunds-for-woocommerce' ),
			RequestType::REPAIR       => __( 'Repair', 'zwrotka-returns-refunds-for-woocommerce' ),
			RequestType::EXCHANGE     => __( 'Exchange', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * Names of the three steps: the shop's own, else the defaults.
	 *
	 * @param bool $items Whether step one lists the products.
	 * @return string[]
	 */
	public static function step_titles( bool $items = true ): array {
		$own      = (array) Options::get( 'step_titles' );
		$defaults = array(
			$items ? __( 'Products', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Request type', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Details', 'zwrotka-returns-refunds-for-woocommerce' ),
			__( 'Check and send', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
		foreach ( $defaults as $i => $title ) {
			if ( ! empty( $own[ $i ] ) ) {
				$defaults[ $i ] = (string) $own[ $i ];
			}
		}
		return $defaults;
	}

	/**
	 * Render the current view.
	 *
	 * @param array $atts types (csv), show_items, title, intro, button_label, confirm_label.
	 * @return string
	 */
	public function render( array $atts ): string {
		$this->enqueue();
		// Steps, per-type fields and the busy state; without the script the form still works.
		wp_enqueue_script( Prefix::css( 'form' ), WA_ZWROTKA_URL . 'assets/js/form.js', array(), WA_ZWROTKA_VERSION, true );
		$atts = array_merge(
			array(
				'types'         => '',
				'show_items'    => Options::get( 'allow_item_selection' ),
				'title'         => '',
				'intro'         => '',
				'button_label'  => '',
				'confirm_label' => '',
			),
			$atts
		);
		$user = wp_get_current_user();
		$key  = Prefix::css( 'result' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; the result is a random bearer ID.
		$result = isset( $_GET[ $key ] ) ? FormHandler::fetch_result( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) : null;
		$access = new GuestAccess();

		ob_start();
		if ( $result && 'success' === $result['status'] ) {
			$found = ( new RequestRepository() )->find( (int) $result['request_id'] );
			Template::get(
				'form/success.php',
				array(
					'request_id' => (int) $result['request_id'],
					'number'     => $found ? $found->number() : '#' . (int) $result['request_id'],
					'inpost'     => $found ? \WebAsedi\Zwrotka\Carriers\InPostReturns::view( $found ) : null,
				)
			);
			return (string) ob_get_clean();
		}
		$order = $this->current_order( $result, $access );
		$error = $result && 'error' === $result['status'] ? (string) $result['message'] : '';
		$args  = array(
			'title'      => (string) $atts['title'],
			'intro'      => (string) $atts['intro'],
			'error'      => $error,
			'form_class' => Prefix::css( 'form' ),
			'action'     => admin_url( 'admin-post.php' ),
			'action_key' => Prefix::hook( 'submit' ),
			'email'      => $user->exists() ? $user->user_email : '',
		);
		if ( ! $order ) {
			Template::get( 'form/lookup.php', $args );
			return (string) ob_get_clean();
		}
		$types = $this->types( $order, (string) $atts['types'] );
		$type  = $result['type'] ?? (string) key( $types );
		$args  = array_merge(
			$args,
			array(
				'order'         => $order,
				'types'         => $types,
				'type'          => $type,
				'refs'          => (array) ( $result['refs'] ?? array() ),
				'values'        => $result['data'] ?? array(
					'customer_name'  => $order->get_formatted_billing_full_name(),
					'customer_email' => $order->get_billing_email(),
				),
				'multistep'     => (bool) Options::get( 'multistep' ),
				'steps'         => self::step_titles( filter_var( $atts['show_items'], FILTER_VALIDATE_BOOLEAN ) ),
				'new_url'       => add_query_arg( Prefix::css( 'new' ), '1', remove_query_arg( $key ) ),
				'confirm_label' => $this->confirm_label( (string) $type, (string) $atts['confirm_label'] ),
			)
		);
		if ( $result && 'summary' === $result['status'] ) {
			Template::get(
				'form/summary.php',
				array_merge(
					$args,
					array(
						'lines' => (array) $result['lines'],
						'refs'  => (array) $result['refs'],
						'label' => $types[ $type ] ?? '',
						'back'  => remove_query_arg( $key ),
					),
					$this->summary_fields( (string) $type, (array) $args['values'], $result )
				)
			);
			return (string) ob_get_clean();
		}
		$only_withdrawal = array( RequestType::WITHDRAWAL ) === array_keys( $types );
		$config          = FormConfig::for_type( (string) $type );
		$button          = '' !== (string) $atts['button_label'] ? (string) $atts['button_label'] : (string) $config['button_label'];
		$args['title']   = '' !== $args['title'] ? $args['title'] : (string) $config['title'];
		/**
		 * Filters the form fields shown (key => bool). The statutory withdrawal needs only name, e-mail and order.
		 *
		 * @param array $fields Flags: items, reason, comment, refund, bank, uploads.
		 */
		$fields = (array) apply_filters(
			Prefix::hook( 'form_fields' ),
			array(
				'items'   => filter_var( $atts['show_items'], FILTER_VALIDATE_BOOLEAN ),
				'reason'  => true,
				'comment' => true,
				'refund'  => true,
				'bank'    => true,
				'uploads' => (bool) Options::get( 'uploads_enabled' ),
			)
		);
		$groups = array();
		foreach ( array_keys( $types ) as $group_type ) {
			$group_config          = FormConfig::for_type( $group_type );
			$policy                = (int) $group_config['policy_page_id'];
			$groups[ $group_type ] = array(
				'fields'       => FormConfig::active_fields( $group_type ),
				'policy_url'   => $policy && 'publish' === get_post_status( $policy ) ? (string) get_permalink( $policy ) : '',
				'policy_title' => $policy ? get_the_title( $policy ) : '',
			);
		}
		Template::get(
			'form/form.php',
			array_merge(
				$args,
				array(
					'fields'         => $fields,
					'show_basis'     => isset( $types[ RequestType::COMPLAINT ] ) && $this->has_warranty( $order ),
					'show_shipping'  => 'customer' === Options::get( 'shipping_refund_mode' ),
					'rows'           => $this->rows( $order, (string) $type ),
					'reasons'        => FormConfig::reasons( (string) $type ),
					'groups'         => $groups,
					'field_errors'   => (array) ( $result['field_errors'] ?? array() ),
					'field_refs'     => (array) ( $result['field_refs'] ?? array() ),
					'refund_methods' => array_values( array_diff( (array) Options::get( 'refund_methods' ), is_user_logged_in() ? array() : array( 'wallet' ) ) ),
					'refund_labels'  => self::refund_labels(),
					'max_files'      => (int) Options::get( 'uploads_max_files' ),
					'accept'         => '.' . implode( ',.', array_keys( ( new UploadHandler() )->allowed_mimes() ) ),
					'button_label'   => '' !== $button ? $button : ( $only_withdrawal ? (string) Options::get( 'withdrawal_button_label' ) : __( 'Continue', 'zwrotka-returns-refunds-for-woocommerce' ) ),
				)
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Refund method labels.
	 *
	 * @return array<string,string>
	 */
	public static function refund_labels(): array {
		return array(
			'original'      => __( 'Original payment method', 'zwrotka-returns-refunds-for-woocommerce' ),
			'bank_transfer' => __( 'Bank transfer', 'zwrotka-returns-refunds-for-woocommerce' ),
			'coupon'        => __( 'Store coupon', 'zwrotka-returns-refunds-for-woocommerce' ),
			'wallet'        => __( 'Store credit', 'zwrotka-returns-refunds-for-woocommerce' ),
		);
	}

	/**
	 * Whether any item of the order carries a warranty (the complaint basis choice is pointless otherwise).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function has_warranty( \WC_Order $order ): bool {
		$calc = new WindowCalculator();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && $calc->warranty_months( $item ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Summary rows and hidden inputs for the form-builder answers (reason, comment and the attachments field are handled by the template).
	 *
	 * @param string $type   Type.
	 * @param array  $values Stored form values.
	 * @param array  $result Stored result.
	 * @return array field_rows (label => text) and field_hidden (list of name, value).
	 */
	private function summary_fields( string $type, array $values, array $result ): array {
		$rows   = array();
		$hidden = array();
		foreach ( FormConfig::active_fields( $type, true ) as $field ) {
			$id = $field['id'];
			if ( 'html' === $field['type'] || isset( FormConfig::RESERVED[ $id ] ) ) {
				continue;
			}
			$value = $values['fields'][ $id ] ?? '';
			if ( 'upload' === $field['type'] ) {
				$refs = (array) ( $result['field_refs'][ $id ] ?? array() );
				foreach ( $refs as $ref ) {
					$hidden[] = array( 'zf_refs[' . $id . '][]', $ref );
				}
				$display = $refs ? (string) count( $refs ) : '';
			} elseif ( is_array( $value ) ) {
				foreach ( $value as $one ) {
					$hidden[] = array( 'zf[' . $type . '][' . $id . '][]', (string) $one );
				}
				$display = implode( ', ', array_map( 'strval', $value ) );
			} else {
				$hidden[] = array( 'zf[' . $type . '][' . $id . ']', (string) $value );
				$display  = in_array( $field['type'], array( 'checkbox', 'consent' ), true ) ? ( '1' === $value ? __( 'Yes', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'No', 'zwrotka-returns-refunds-for-woocommerce' ) ) : (string) $value;
			}
			if ( '' !== $display ) {
				$rows[ $field['label'] ] = $display;
			}
		}//end foreach
		return array(
			'field_rows'   => $rows,
			'field_hidden' => $hidden,
		);
	}

	/**
	 * Label of the step-two button.
	 *
	 * @param string $type     Type.
	 * @param string $override Shortcode override.
	 * @return string
	 */
	private function confirm_label( string $type, string $override ): string {
		if ( '' !== $override ) {
			return $override;
		}
		return RequestType::WITHDRAWAL === $type ? __( 'Confirm withdrawal', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Confirm request', 'zwrotka-returns-refunds-for-woocommerce' );
	}

	/**
	 * The order the visitor may act on: from the result, ?order= or the access cookie.
	 *
	 * @param array|null  $result Stored result.
	 * @param GuestAccess $access Access.
	 * @return \WC_Order|null
	 */
	private function current_order( ?array $result, GuestAccess $access ): ?\WC_Order {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET[ Prefix::css( 'new' ) ] ) && ! $result ) {
			return null;
		}
		$candidates = array_filter(
			array(
				(int) ( $result['order_id'] ?? 0 ),
				isset( $_GET[ Prefix::css( 'order' ) ] ) ? absint( $_GET[ Prefix::css( 'order' ) ] ) : 0,
				$access->token_order_id(),
			)
		);
		// phpcs:enable
		foreach ( $candidates as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order && $access->can_access( $order ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Types offered for the order (key => label). Withdrawal needs only eligibility, never visibility.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $csv   Shortcode types.
	 * @return array
	 */
	private function types( \WC_Order $order, string $csv ): array {
		$wanted  = '' === $csv ? (array) Options::get( 'enabled_types' ) : array_filter( array_map( 'sanitize_key', explode( ',', $csv ) ) );
		$wanted  = array_intersect( $wanted, (array) Options::get( 'enabled_types' ) );
		$labels  = $this->type_labels();
		$checker = new EligibilityChecker();
		$types   = array();
		foreach ( RequestType::all() as $type ) {
			if ( ! in_array( $type, $wanted, true ) ) {
				continue;
			}
			$verdict = $checker->check_order( $order, $type );
			if ( RequestType::COMPLAINT === $type && ! $verdict->eligible ) {
				// A warranty can outlive the statutory window; the chosen basis is checked again on submit.
				$verdict = $checker->check_order( $order, $type, null, 'warranty' );
			}
			if ( $verdict->eligible && ( RequestType::WITHDRAWAL === $type || $verdict->visible ) ) {
				$types[ $type ] = $labels[ $type ] ?? $type;
			}
		}
		return $types;
	}

	/**
	 * Item rows for the optional selection.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  Type.
	 * @return array
	 */
	private function rows( \WC_Order $order, string $type ): array {
		$checker = new EligibilityChecker();
		$rows    = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$verdict = $checker->check_item( $item, $type );
			if ( RequestType::COMPLAINT === $type && ! $verdict->eligible ) {
				$verdict = $checker->check_item( $item, $type, null, 'warranty' );
			}
			$product = $item->get_product();
			$rows[]  = array(
				'id'      => (int) $item_id,
				'name'    => $item->get_name(),
				'max'     => $verdict->eligible ? $checker->available_qty( $item ) : 0,
				'image'   => $product ? $product->get_image( 'woocommerce_thumbnail' ) : wc_placeholder_img( 'woocommerce_thumbnail' ),
				'price'   => $order->get_formatted_line_subtotal( $item ),
				'bought'  => (int) $item->get_quantity(),
				// Only the item meta the customer already sees on the order (hidden keys are skipped by WooCommerce).
				'details' => (string) wc_display_item_meta( $item, array( 'echo' => false ) ),
			);
		}
		return $rows;
	}
}
