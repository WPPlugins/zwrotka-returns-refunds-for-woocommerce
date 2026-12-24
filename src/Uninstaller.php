<?php
/**
 * Plugin removal.
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka;

defined( 'ABSPATH' ) || exit;

/**
 * Called by uninstall.php for every site.
 */
final class Uninstaller {

	/**
	 * Run for the whole install: every site on multisite.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::run_site();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			self::run_site();
			restore_current_blog();
		}
	}

	/**
	 * Remove the capability, transients and options of the current site. Requests, their meta and the wallet table go
	 * only when the "delete all data" option was on.
	 */
	public static function run_site(): void {
		global $wpdb;
		$settings = get_option( Prefix::option( 'settings' ) );
		$purge    = is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );

		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( Prefix::capability() );
		}
		$like = $wpdb->esc_like( Prefix::UNDERSCORE ) . '%';
		if ( $purge ) {
			// Uploaded files first (posts and files), then the protected folder itself.
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", Prefix::meta( 'upload' ) ) ) as $attachment ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				wp_delete_attachment( (int) $attachment, true );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( WP_Filesystem() ) {
				global $wp_filesystem;
				$dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . Prefix::DASH;
				if ( $wp_filesystem->is_dir( $dir ) ) {
					$wp_filesystem->rmdir( $dir, true );
				}
			}
			// Direct query: the custom post statuses are not registered while uninstalling.
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", Requests\RequestPostType::POST_TYPE ) ) as $id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				wp_delete_post( (int) $id, true );
			}
			// Order and comment meta written by the plugin.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Prefix::META ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->commentmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Prefix::META ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->comments} WHERE comment_type = %s", Prefix::UNDERSCORE . 'message' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wc_orders_meta' ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE %s", $wpdb->esc_like( Prefix::META ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			}
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Prefix::table( 'wallet' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}//end if
		// Transients (and their timeouts) first, then the options themselves.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' ) . $like, $wpdb->esc_like( '_transient_timeout_' ) . $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Kept with the requests: the number counters, custom statuses and form definitions.
		$keep = array( Prefix::option( 'custom_statuses' ), Prefix::option( 'forms' ) );
		$sql  = $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $wpdb->get_col( $sql ) as $name ) { // phpcs:ignore WordPress.DB
			if ( ! $purge && ( 0 === strpos( $name, Prefix::option( 'counter_' ) ) || in_array( $name, $keep, true ) ) ) {
				continue;
			}
			delete_option( $name );
		}
		delete_metadata( 'user', 0, Prefix::meta( 'pages_notice_dismissed' ), '', true );
		delete_metadata( 'user', 0, Prefix::meta( 'deadlines_dismissed' ), '', true );
		delete_metadata( 'user', 0, Prefix::meta( 'carriers_dismissed' ), '', true );
		delete_metadata( 'user', 0, Prefix::meta( 'promo_dismissed' ), '', true );
		delete_metadata( 'user', 0, Prefix::meta( 'promo_snoozed_until' ), '', true );
		wp_cache_flush();
	}
}
