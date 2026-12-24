<?php
/**
 * Secure customer uploads.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Frontend;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestRepository;
use WebAsedi\Zwrotka\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Stores uploads in a protected folder as private attachments; download goes through admin-post.
 */
final class UploadHandler {

	/**
	 * Never allowed, whatever the settings say.
	 */
	const FORBIDDEN = array( 'php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'html', 'htm', 'svg', 'js', 'xhtml', 'shtml' );

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( Prefix::hook( 'cleanup_uploads' ), array( __CLASS__, 'cleanup' ) );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'hide_from_media' ) );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'hide_from_media' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'hide_from_media_list' ) );
		add_action( 'admin_post_' . Prefix::hook( 'file' ), array( __CLASS__, 'serve' ) );
		add_action( 'admin_post_nopriv_' . Prefix::hook( 'file' ), array( __CLASS__, 'serve' ) );
	}

	/**
	 * Schedule the daily orphan cleanup (Action Scheduler when available, else WP-Cron).
	 */
	public static function schedule(): void {
		$hook = Prefix::hook( 'cleanup_uploads' );
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( $hook ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, $hook );
			}
		} elseif ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
		}
	}

	/**
	 * Remove the schedule (deactivation).
	 */
	public static function unschedule(): void {
		$hook = Prefix::hook( 'cleanup_uploads' );
		wp_clear_scheduled_hook( $hook );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Delete uploads never attached to a request (abandoned summaries) after 24 hours.
	 */
	public static function cleanup(): void {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'post_parent'    => 0,
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'date_query'     => array(
					array(
						'before' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
						'column' => 'post_date_gmt',
					),
				),
				'meta_key'       => Prefix::meta( 'upload' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_attachment( (int) $id, true );
		}
	}

	/**
	 * Keep request uploads out of the Media Library and REST media for non-managers.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public static function hide_from_media( $args ) {
		$args = (array) $args;
		if ( current_user_can( Prefix::capability() ) ) {
			return $args;
		}
		$args['meta_query'] = array_merge( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			(array) ( $args['meta_query'] ?? array() ),
			array(
				array(
					'key'     => Prefix::meta( 'upload' ),
					'compare' => 'NOT EXISTS',
				),
			)
		);
		return $args;
	}

	/**
	 * The same exclusion for the media library list mode (upload.php?mode=list), which runs the main query.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function hide_from_media_list( $query ): void {
		global $pagenow;
		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return;
		}
		$args = self::hide_from_media( array( 'meta_query' => $query->get( 'meta_query' ) ? $query->get( 'meta_query' ) : array() ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query->set( 'meta_query', $args['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	}

	/**
	 * Allowed extension => mime: settings whitelist, limited to what WordPress allows, minus FORBIDDEN.
	 *
	 * @return array
	 */
	public function allowed_mimes(): array {
		$wanted = array_map( 'strtolower', (array) Options::get( 'uploads_types' ) );
		/**
		 * Filters the allowed upload extensions.
		 *
		 * @param string[] $types Extensions.
		 */
		$wanted = array_diff( array_map( 'strtolower', (array) apply_filters( Prefix::hook( 'allowed_upload_types' ), $wanted ) ), self::FORBIDDEN );
		$mimes  = array();
		foreach ( get_allowed_mime_types() as $exts => $mime ) {
			foreach ( explode( '|', $exts ) as $ext ) {
				if ( in_array( $ext, $wanted, true ) ) {
					$mimes[ $ext ] = $mime;
				}
			}
		}
		return $mimes;
	}

	/**
	 * Protected base folder (.htaccess and index.php are created on demand).
	 *
	 * @return string
	 */
	private function base_dir(): string {
		$base = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . Prefix::DASH;
		if ( wp_mkdir_p( $base ) ) {
			// Apache only; on nginx deny this location in the server config.
			if ( ! file_exists( $base . '/.htaccess' ) ) {
				file_put_contents( $base . '/.htaccess', "Deny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			if ( ! file_exists( $base . '/index.php' ) ) {
				file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		return $base;
	}

	/**
	 * Validate and store one uploaded file.
	 *
	 * @param array $file       $_FILES entry.
	 * @param int   $request_id Parent request (0 until the request exists).
	 * @return int|\WP_Error Attachment ID.
	 */
	public function store( array $file, int $request_id ) {
		if ( ! Options::get( 'uploads_enabled' ) ) {
			return new \WP_Error( 'uploads_disabled', __( 'File uploads are disabled.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( (int) ( $file['error'] ?? 1 ) !== UPLOAD_ERR_OK || empty( $file['tmp_name'] ) ) {
			return new \WP_Error( 'upload_failed', __( 'The file could not be uploaded.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$size = file_exists( $file['tmp_name'] ) ? (int) filesize( $file['tmp_name'] ) : (int) ( $file['size'] ?? 0 );
		if ( max( $size, (int) ( $file['size'] ?? 0 ) ) > (int) Options::get( 'uploads_max_mb' ) * MB_IN_BYTES ) {
			/* translators: %d: megabytes */
			return new \WP_Error( 'upload_too_big', sprintf( __( 'The file is larger than %d MB.', 'zwrotka-returns-refunds-for-woocommerce' ), (int) Options::get( 'uploads_max_mb' ) ) );
		}
		$mimes = $this->allowed_mimes();
		$check = wp_check_filetype_and_ext( $file['tmp_name'], (string) $file['name'], $mimes );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) || ! isset( $mimes[ strtolower( $check['ext'] ) ] ) ) {
			return new \WP_Error( 'upload_type', __( 'This file type is not allowed.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$title        = sanitize_text_field( pathinfo( (string) $file['name'], PATHINFO_FILENAME ) );
		$file['name'] = wp_generate_password( 20, false ) . '.' . strtolower( $check['ext'] );

		$dir_filter = function ( $dirs ) {
			$sub = '/' . Prefix::DASH . '/' . gmdate( 'Y' ) . '/' . gmdate( 'm' );
			return array_merge(
				$dirs,
				array(
					'subdir' => $sub,
					'path'   => $dirs['basedir'] . $sub,
					'url'    => $dirs['baseurl'] . $sub,
				)
			);
		};
		$this->base_dir();
		/**
		 * Filters the WordPress upload function (tests swap in wp_handle_sideload for non-HTTP files).
		 *
		 * @param string $action wp_handle_upload|wp_handle_sideload.
		 */
		$action = apply_filters( Prefix::hook( 'upload_action' ), 'wp_handle_upload' );
		$action = 'wp_handle_sideload' === $action ? 'wp_handle_sideload' : 'wp_handle_upload';
		add_filter( 'upload_dir', $dir_filter );
		try {
			$moved = $action(
				$file,
				array(
					'test_form' => false,
					'mimes'     => $mimes,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $dir_filter );
		}
		if ( ! empty( $moved['error'] ) ) {
			return new \WP_Error( 'upload_failed', __( 'The file could not be uploaded.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$id = wp_insert_attachment(
			array(
				'post_title'     => $title,
				'post_mime_type' => $moved['type'],
				'post_status'    => 'private',
				'post_parent'    => $request_id,
			),
			$moved['file'],
			$request_id,
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $moved['file'] );
			return $id;
		}
		update_post_meta( $id, Prefix::meta( 'upload' ), '1' );
		return (int) $id;
	}

	/**
	 * Signed reference for carrying an unclaimed upload through the confirmation step.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function ref( int $id ): string {
		return $id . '.' . wp_hash( 'upload|' . $id );
	}

	/**
	 * Attachment ID of a valid, still unclaimed upload reference.
	 *
	 * @param string $ref Reference from ref().
	 * @return int 0 when invalid.
	 */
	public static function claimable( string $ref ): int {
		list( $id, $mac ) = array_pad( explode( '.', $ref, 2 ), 2, '' );
		$id               = (int) $id;
		if ( $id < 1 || ! hash_equals( wp_hash( 'upload|' . $id ), $mac ) || ! get_post_meta( $id, Prefix::meta( 'upload' ), true ) ) {
			return 0;
		}
		return 0 === (int) get_post_field( 'post_parent', $id ) ? $id : 0;
	}

	/**
	 * Attach unclaimed uploads to a request.
	 *
	 * @param int[] $ids        Attachment IDs.
	 * @param int   $request_id Request.
	 */
	public static function claim( array $ids, int $request_id ): void {
		foreach ( $ids as $id ) {
			wp_update_post(
				array(
					'ID'          => (int) $id,
					'post_parent' => $request_id,
				)
			);
		}
	}

	/**
	 * Download URL (admin-post, nonce protected).
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function download_url( int $id ): string {
		return add_query_arg(
			array(
				'action'   => Prefix::hook( 'file' ),
				'id'       => $id,
				'_wpnonce' => wp_create_nonce( Prefix::hook( 'file_' . $id ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Managers, or the owner / token holder of the request the file belongs to.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function can_download( int $id ): bool {
		if ( ! get_post_meta( $id, Prefix::meta( 'upload' ), true ) ) {
			return false;
		}
		if ( current_user_can( Prefix::capability() ) ) {
			return true;
		}
		$request = ( new RequestRepository() )->find( (int) get_post_field( 'post_parent', $id ) );
		$order   = $request ? wc_get_order( $request->order_id() ) : null;
		return $order instanceof \WC_Order && ( new GuestAccess() )->can_access( $order );
	}

	/**
	 * Stream the file (admin-post).
	 */
	public static function serve(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		if ( ! $id || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), Prefix::hook( 'file_' . $id ) ) || ! self::can_download( $id ) ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$path = get_attached_file( $id );
		if ( ! $path || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: ' . get_post_mime_type( $id ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( basename( $path ) ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
