<?php
/**
 * REST API of requests.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Rest;

use WebAsedi\Zwrotka\Admin\AdminActions;
use WebAsedi\Zwrotka\Compliance\DeadlineGuard;
use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Refunds\RefundService;
use WebAsedi\Zwrotka\Requests\MessageRepository;
use WebAsedi\Zwrotka\Requests\Request;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;
use WebAsedi\Zwrotka\Requests\StatusMachine;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under the plugin namespace (v1), all for the management capability.
 * The bank account, the customer comment and uploads are not exposed.
 */
final class RequestsController {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Permission check shared by every route (401 for guests, 403 for users without the capability).
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( Prefix::capability() );
	}

	/**
	 * Register the routes.
	 */
	public static function routes(): void {
		$ns = Prefix::DASH . '/v1';
		$id = array(
			'type'              => 'integer',
			'required'          => true,
			'sanitize_callback' => 'absint',
		);
		register_rest_route(
			$ns,
			'/requests',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'index' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
					'type'     => array(
						'type' => 'string',
						'enum' => RequestType::all(),
					),
					'status'   => array(
						'type' => 'string',
						'enum' => RequestStatus::all(),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/requests/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'show' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array( 'id' => $id ),
			)
		);
		register_rest_route(
			$ns,
			'/requests/(?P<id>\d+)/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'change_status' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'id'     => $id,
					'status' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => RequestStatus::all(),
					),
					'reason' => array(
						'type'              => 'string',
						'enum'              => array( 'late', 'excluded_art38', 'not_found', 'customer_request' ),
						'sanitize_callback' => 'sanitize_key',
					),
					'text'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/requests/(?P<id>\d+)/messages',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'add_message' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'id'         => $id,
					'text'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
						'validate_callback' => static function ( $value ) {
							return '' !== trim( (string) $value );
						},
					),
					'visibility' => array(
						'type'    => 'string',
						'enum'    => array( 'customer', 'internal' ),
						'default' => 'customer',
					),
				),
			)
		);
	}

	/**
	 * GET /requests
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public static function index( \WP_REST_Request $req ): \WP_REST_Response {
		$args = array(
			'post_type'      => RequestPostType::POST_TYPE,
			'post_status'    => $req['status'] ? RequestStatus::to_post_status( $req['status'] ) : RequestStatus::post_statuses(),
			'posts_per_page' => (int) $req['per_page'],
			'paged'          => (int) $req['page'],
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'DESC',
		);
		if ( $req['type'] ) {
			$args['meta_key']   = Prefix::meta( 'type' ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['meta_value'] = $req['type']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}
		$query = new \WP_Query( $args );
		$repo  = new RequestRepository();
		$out   = array();
		foreach ( $query->posts as $id ) {
			$request = $repo->find( (int) $id );
			$out[]   = $request ? self::present( $request, $req ) : null;
		}
		$response = new \WP_REST_Response( array_values( array_filter( $out ) ) );
		$response->header( 'X-WP-Total', (string) (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (string) (int) $query->max_num_pages );
		return $response;
	}

	/**
	 * GET /requests/{id}
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function show( \WP_REST_Request $req ) {
		$request = ( new RequestRepository() )->find( (int) $req['id'] );
		return $request ? new \WP_REST_Response( self::present( $request, $req ) ) : self::not_found();
	}

	/**
	 * POST /requests/{id}/status: 409 for a transition the status machine does not allow, 400 for a rejection without its reason or text.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function change_status( \WP_REST_Request $req ) {
		$request = ( new RequestRepository() )->find( (int) $req['id'] );
		if ( ! $request ) {
			return self::not_found();
		}
		$to = (string) $req['status'];
		if ( ! in_array( $to, RequestStatus::allowed_transitions( $request->type() )[ $request->status() ] ?? array(), true ) ) {
			return new \WP_Error( 'invalid_transition', __( 'This status change is not allowed.', 'zwrotka-returns-refunds-for-woocommerce' ), array( 'status' => 409 ) );
		}
		try {
			// The author is always the shop: the customer-cancel marker cannot be set from here.
			( new StatusMachine() )->transition(
				$request,
				$to,
				array(
					'reason' => (string) $req['reason'],
					'text'   => (string) $req['text'],
					'author' => 'admin',
				)
			);
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'invalid_context', $e->getMessage(), array( 'status' => 400 ) );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'save_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
		return new \WP_REST_Response( self::present( $request, $req ) );
	}

	/**
	 * POST /requests/{id}/messages (the customer e-mail goes out through the message_added hook).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function add_message( \WP_REST_Request $req ) {
		$request = ( new RequestRepository() )->find( (int) $req['id'] );
		if ( ! $request ) {
			return self::not_found();
		}
		$result = AdminActions::message( $request->id(), (string) $req['text'], 'internal' === $req['visibility'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'invalid_message' === $result->get_error_code() ? 400 : 500 ) );
			return $result;
		}
		$response = new \WP_REST_Response( self::present( $request, $req ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * 404.
	 *
	 * @return \WP_Error
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'not_found', __( 'Request not found.', 'zwrotka-returns-refunds-for-woocommerce' ), array( 'status' => 404 ) );
	}

	/**
	 * JSON shape of a request.
	 *
	 * @param Request          $request Request.
	 * @param \WP_REST_Request $req     REST request.
	 * @return array
	 */
	private static function present( Request $request, \WP_REST_Request $req ): array {
		$order = wc_get_order( $request->order_id() );
		$items = array();
		foreach ( $request->items() as $item_id => $qty ) {
			$item    = $order ? $order->get_item( (int) $item_id ) : false;
			$items[] = array(
				'item_id'  => (int) $item_id,
				'name'     => $item ? $item->get_name() : '',
				'quantity' => (int) $qty,
			);
		}
		$refunds = new RefundService();
		$cap     = get_post_meta( $request->id(), Prefix::meta( 'refund_cap' ), true );
		$due     = DeadlineGuard::due_at( $request );
		$data    = array(
			'id'           => $request->id(),
			'number'       => $request->number(),
			'order_id'     => $request->order_id(),
			'order_number' => $order ? (string) $order->get_order_number() : '',
			'type'         => $request->type(),
			'status'       => $request->status(),
			'submitted_at' => $request->submitted_at()->format( DATE_ATOM ),
			'customer'     => array(
				'name'  => $request->customer_name(),
				'email' => $request->customer_email(),
			),
			'reason'       => $request->reason(),
			'items'        => $items,
			'amounts'      => array(
				'suggested' => $refunds->suggested_amount( $request ),
				// Fixed on the first payout; null until then.
				'cap'       => '' === $cap ? null : (float) $cap,
				'paid'      => $refunds->paid( $request ),
			),
			'deadline'     => null === $due ? null : gmdate( DATE_ATOM, $due ),
			'messages'     => array_map(
				static function ( $m ) {
					return array(
						'id'       => $m['id'],
						'author'   => $m['author_type'],
						'text'     => $m['text'],
						'date_gmt' => $m['date_gmt'],
					);
				},
				( new MessageRepository() )->list( $request->id(), true )
			),
		);
		/**
		 * Filters the REST representation of a request.
		 *
		 * @param array            $data    Response data.
		 * @param Request          $request Request.
		 * @param \WP_REST_Request $req     REST request.
		 */
		return (array) apply_filters( Prefix::hook( 'rest_request_response' ), $data, $request, $req );
	}
}
