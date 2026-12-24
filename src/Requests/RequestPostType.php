<?php
/**
 * Request post type, statuses and capability.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Prefix;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the CPT, the custom post statuses and the management capability.
 */
final class RequestPostType {

	const POST_TYPE = Prefix::UNDERSCORE . 'request';

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_types' ) );
		add_action( 'init', array( __CLASS__, 'grant_capability' ) );
		// A saved custom status is visible to the loader and registered at once.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . Prefix::option( 'custom_statuses' ), array( RequestStatus::class, 'forget' ), 5 );
			add_action( $hook . Prefix::option( 'custom_statuses' ), array( __CLASS__, 'register_statuses' ), 10 );
		}
		// Activation hooks do not run on updates.
	}

	/**
	 * Register CPT and statuses.
	 */
	public static function register_types(): void {
		$cap = Prefix::capability();
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'Returns and complaints', 'zwrotka-returns-refunds-for-woocommerce' ),
					'singular_name' => __( 'Request', 'zwrotka-returns-refunds-for-woocommerce' ),
					'edit_item'     => __( 'Request', 'zwrotka-returns-refunds-for-woocommerce' ),
					'menu_name'     => __( 'Returns', 'zwrotka-returns-refunds-for-woocommerce' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => Prefix::DASH,
				'show_in_rest'    => false,
				// Read-only data: no title, editor or publish box. An empty array would bring WordPress's default title and editor back.
				'supports'        => false,
				// All caps are one primitive; mapping it as a meta cap makes current_user_can() fail without a post ID.
				'map_meta_cap'    => false,
				'capability_type' => 'post',
				'capabilities'    => array(
					'edit_post'              => $cap,
					'read_post'              => $cap,
					'delete_post'            => $cap,
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'delete_posts'           => $cap,
					'delete_others_posts'    => $cap,
					'publish_posts'          => $cap,
					'read_private_posts'     => $cap,
					'edit_private_posts'     => $cap,
					'edit_published_posts'   => $cap,
					'delete_private_posts'   => $cap,
					'delete_published_posts' => $cap,
					'create_posts'           => 'do_not_allow',
			// Requests come from customers, not the "add new" screen.
				),
			)
		);
		self::register_statuses();
	}

	/**
	 * Register a post status for every request status, the shop-defined ones included.
	 */
	public static function register_statuses(): void {
		foreach ( RequestStatus::labels() as $key => $label ) {
			register_post_status(
				RequestStatus::to_post_status( $key ),
				array(
					'label'                     => $label,
					'public'                    => false,
					// Protected statuses are what the admin "All" list queries; without it that list stays empty.
					'protected'                 => true,
					'internal'                  => false,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					// Same array as _n_noop() builds; the label is already translated, and a variable there would only add a bogus string to the POT.
					'label_count'               => array(
						$label . ' <span class="count">(%s)</span>',
						$label . ' <span class="count">(%s)</span>',
						'singular' => $label . ' <span class="count">(%s)</span>',
						'plural'   => $label . ' <span class="count">(%s)</span>',
						'context'  => null,
						'domain'   => null,
					),
				)
			);
		}//end foreach
	}

	/**
	 * Give administrators and shop managers the capability (activation + lazily).
	 */
	public static function grant_capability(): void {
		foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role && ! $role->has_cap( Prefix::capability() ) ) {
				$role->add_cap( Prefix::capability() );
			}
		}
	}
}
