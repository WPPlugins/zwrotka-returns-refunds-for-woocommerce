<?php
/**
 * Shop-defined request statuses (Returns > Custom statuses).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Admin;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Requests\RequestPostType;
use WebAsedi\Zwrotka\Requests\RequestStatus;
use WebAsedi\Zwrotka\Requests\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the custom statuses in one autoloaded option and edits them. Built-in statuses are never touched; a custom one
 * is always intermediate (never closing, never rejected) and needs at least one exit, so no request gets stuck.
 */
final class CustomStatusesPage {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_post_' . Prefix::hook( 'save_status' ), array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_' . Prefix::hook( 'delete_status' ), array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * Menu slug.
	 *
	 * @return string
	 */
	private static function slug(): string {
		return Prefix::css( 'custom-statuses' );
	}

	/**
	 * Submenu next to the Returns list.
	 */
	public static function menu(): void {
		add_submenu_page( Prefix::DASH, __( 'Custom request statuses', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Custom statuses', 'zwrotka-returns-refunds-for-woocommerce' ), Prefix::capability(), self::slug(), array( __CLASS__, 'render' ) );
	}

	/**
	 * Statuses that close a request and so have nothing leading out of them.
	 *
	 * @return string[]
	 */
	private static function closing(): array {
		return array( RequestStatus::COMPLETED, RequestStatus::REJECTED, RequestStatus::CANCELLED );
	}

	/**
	 * Identifier as stored: lowercase letters, digits and underscores.
	 *
	 * @param string $raw Typed text.
	 * @return string
	 */
	public static function normalize_slug( string $raw ): string {
		return str_replace( '-', '_', sanitize_key( remove_accents( $raw ) ) );
	}

	/**
	 * Create a status, or edit one (the slug stays as it was).
	 *
	 * @param array  $input   label, slug, color, notify, after[], to[], types[].
	 * @param string $editing Slug of the status being edited ('' = create).
	 * @return true|\WP_Error
	 */
	public static function save( array $input, string $editing = '' ) {
		$stored = get_option( Prefix::option( 'custom_statuses' ), array() );
		$stored = is_array( $stored ) ? array_values( $stored ) : array();
		$label  = sanitize_text_field( (string) ( $input['label'] ?? '' ) );
		if ( '' === $label ) {
			return new \WP_Error( 'label', __( 'Enter a name for the status.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( '' !== $editing ) {
			$slug = $editing;
			if ( ! RequestStatus::is_custom( RequestStatus::CUSTOM_PREFIX . $slug ) ) {
				return new \WP_Error( 'unknown', __( 'This status does not exist.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
		} else {
			$raw  = '' !== trim( (string) ( $input['slug'] ?? '' ) ) ? (string) $input['slug'] : $label;
			$slug = self::normalize_slug( $raw );
			// Typed slugs that are too long are refused; one made from the name is shortened.
			if ( '' === trim( (string) ( $input['slug'] ?? '' ) ) ) {
				$slug = substr( $slug, 0, RequestStatus::max_slug_length() );
			}
			if ( '' === $slug ) {
				return new \WP_Error( 'slug', __( 'The identifier may only contain letters, digits and underscores.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
			if ( strlen( $slug ) > RequestStatus::max_slug_length() ) {
				/* translators: %d: maximum number of characters */
				return new \WP_Error( 'slug_length', sprintf( __( 'The identifier is too long (at most %d characters).', 'zwrotka-returns-refunds-for-woocommerce' ), RequestStatus::max_slug_length() ) );
			}
			if ( RequestStatus::is_custom( RequestStatus::CUSTOM_PREFIX . $slug ) ) {
				return new \WP_Error( 'slug_duplicate', __( 'A status with this identifier already exists.', 'zwrotka-returns-refunds-for-woocommerce' ) );
			}
		}//end if
		$key   = RequestStatus::CUSTOM_PREFIX . $slug;
		$color = '' === trim( (string) ( $input['color'] ?? '' ) ) ? '#6b7280' : sanitize_hex_color( (string) $input['color'] );
		if ( ! $color ) {
			return new \WP_Error( 'color', __( 'Enter the colour as a hex value, for example #336699.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$known = array_diff( RequestStatus::all(), array( $key ) );
		$after = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $input['after'] ?? array() ) ), $known ) );
		$to    = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $input['to'] ?? array() ) ), $known ) );
		if ( array_intersect( $after, self::closing() ) ) {
			return new \WP_Error( 'after_closing', __( 'A closed request cannot move on to another status.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( in_array( RequestStatus::REJECTED, $to, true ) ) {
			return new \WP_Error( 'to_rejected', __( 'A custom status cannot lead to rejection; acceptance is final.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( ! $to ) {
			return new \WP_Error( 'to', __( 'Choose at least one status this one can lead to, or requests would get stuck in it.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$types     = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $input['types'] ?? array() ) ), RequestType::all() ) );
		$row       = array(
			'slug'            => $slug,
			'label'           => $label,
			'color'           => $color,
			'notify_customer' => ! empty( $input['notify'] ),
			'after'           => $after,
			'to'              => $to,
			'types'           => count( $types ) === count( RequestType::all() ) ? array() : $types,
			'goods_received'  => ! empty( $input['goods_received'] ),
		);
		$old_types = RequestStatus::custom()[ $key ]['types'] ?? array();
		foreach ( array_diff( $old_types ? $old_types : RequestType::all(), $row['types'] ? $row['types'] : RequestType::all() ) as $dropped ) {
			if ( self::usage( $key, $dropped ) > 0 ) {
				/* translators: %s: request type */
				return new \WP_Error( 'type_in_use', sprintf( __( 'Requests of type "%s" are in this status, so it cannot be taken away from that type.', 'zwrotka-returns-refunds-for-woocommerce' ), RequestType::labels()[ $dropped ] ?? $dropped ) );
			}
		}
		$found = false;
		foreach ( $stored as $i => $existing ) {
			if ( is_array( $existing ) && ( $existing['slug'] ?? '' ) === $slug ) {
				$stored[ $i ] = $row;
				$found        = true;
			}
		}
		if ( ! $found ) {
			$stored[] = $row;
		}
		return self::store( $stored );
	}

	/**
	 * Save the list, undoing it when some custom status would be left without an exit for a type it is open to.
	 *
	 * @param array $rows Rows to store.
	 * @return true|\WP_Error
	 */
	private static function store( array $rows ) {
		$name     = Prefix::option( 'custom_statuses' );
		$previous = get_option( $name, null );
		update_option( $name, $rows, true );
		foreach ( RequestStatus::custom() as $key => $row ) {
			foreach ( $row['types'] ? $row['types'] : RequestType::all() as $type ) {
				if ( ! ( RequestStatus::allowed_transitions( $type )[ $key ] ?? array() ) ) {
					null === $previous ? delete_option( $name ) : update_option( $name, $previous, true );
					return new \WP_Error(
						'no_exit',
						/* translators: 1: status, 2: request type */
						sprintf( __( 'Requests of type "%2$s" would get stuck in "%1$s": no status it leads to is available for that type.', 'zwrotka-returns-refunds-for-woocommerce' ), $row['label'], RequestType::labels()[ $type ] ?? $type )
					);
				}
			}
		}
		return true;
	}

	/**
	 * Requests in a status, whatever their post status (trash included).
	 *
	 * @param string $key  Status key.
	 * @param string $type Only requests of this type ('' = any).
	 * @return int
	 */
	public static function usage( string $key, string $type = '' ): int {
		global $wpdb;
		$status = RequestStatus::to_post_status( $key );
		$of     = '' === $type ? '' : $wpdb->prepare( " AND ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s )", Prefix::meta( 'type' ), $type ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- exact count, trashed posts keep the old status in meta.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND ( post_status = %s OR ( post_status = 'trash' AND ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_trash_meta_status' AND meta_value = %s ) ) )" . $of, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				RequestPostType::POST_TYPE,
				$status,
				$status
			)
		);
		// phpcs:enable
	}

	/**
	 * Delete a custom status when no request uses it; other statuses stop pointing at it.
	 *
	 * @param string $key Status key.
	 * @return true|\WP_Error
	 */
	public static function delete( string $key ) {
		if ( ! RequestStatus::is_custom( $key ) ) {
			return new \WP_Error( 'builtin', __( 'Built-in statuses cannot be deleted.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		if ( self::usage( $key ) > 0 ) {
			return new \WP_Error( 'in_use', __( 'Requests are still in this status.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		}
		$kept = array();
		foreach ( RequestStatus::custom() as $other_key => $row ) {
			if ( $other_key === $key ) {
				continue;
			}
			$row['after'] = array_values( array_diff( $row['after'], array( $key ) ) );
			$row['to']    = array_values( array_diff( $row['to'], array( $key ) ) );
			$kept[]       = $row;
		}
		return self::store( $kept );
	}

	/**
	 * Remember a one-off notice for the next screen.
	 *
	 * @param true|\WP_Error $result Result.
	 * @param string         $done   Message on success.
	 */
	private static function flash( $result, string $done ): void {
		set_transient(
			Prefix::hook( 'notice_' . get_current_user_id() ),
			array(
				'type' => is_wp_error( $result ) ? 'error' : 'success',
				'text' => is_wp_error( $result ) ? $result->get_error_message() : $done,
			),
			60
		);
	}

	/**
	 * Back to the screen.
	 *
	 * @param string $edit Slug to keep in the form (after an error).
	 */
	private static function back( string $edit = '' ): void {
		wp_safe_redirect( add_query_arg( array_filter( array( 'edit' => $edit ) ), admin_url( 'admin.php?page=' . self::slug() ) ) );
		exit;
	}

	/**
	 * Form post: create or edit.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Prefix::hook( 'save_status' ) );
		// Each value is sanitized in save().
		$input   = array_map( 'wp_unslash', $_POST ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$editing = isset( $input['editing'] ) ? sanitize_key( $input['editing'] ) : '';
		$result  = self::save( $input, $editing );
		$typed   = isset( $input['slug'] ) ? trim( (string) $input['slug'] ) : '';
		$final   = self::normalize_slug( $typed );
		$done    = '' === $editing && '' !== $typed && $final !== $typed
			/* translators: %s: identifier */
			? sprintf( __( 'Status saved. The identifier was changed to "%s".', 'zwrotka-returns-refunds-for-woocommerce' ), $final )
			: __( 'Status saved.', 'zwrotka-returns-refunds-for-woocommerce' );
		self::flash( $result, $done );
		self::back( is_wp_error( $result ) ? $editing : '' );
	}

	/**
	 * Link post: delete.
	 */
	public static function handle_delete(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$key = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked below.
		check_admin_referer( Prefix::hook( 'delete_status' ) . $key );
		self::flash( self::delete( $key ), __( 'Status deleted.', 'zwrotka-returns-refunds-for-woocommerce' ) );
		self::back();
	}

	/**
	 * Screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Prefix::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'zwrotka-returns-refunds-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$labels = RequestStatus::labels();
		$notice = get_transient( Prefix::hook( 'notice_' . get_current_user_id() ) );
		delete_transient( Prefix::hook( 'notice_' . get_current_user_id() ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Custom request statuses', 'zwrotka-returns-refunds-for-woocommerce' ) . '</h1>';
		if ( is_array( $notice ) ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', 'error' === $notice['type'] ? 'error' : 'success', esc_html( (string) $notice['text'] ) );
		}
		echo '<p>' . esc_html__( 'Add steps of your own to the return process. A custom status never closes a request and always leads on to another status.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p>';

		$custom = RequestStatus::custom();
		if ( $custom ) {
			echo '<table class="widefat striped" style="max-width:960px"><thead><tr>';
			foreach ( array( __( 'Status', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Customer e-mail', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'After', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Leads to', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Types', 'zwrotka-returns-refunds-for-woocommerce' ), __( 'Requests', 'zwrotka-returns-refunds-for-woocommerce' ), '' ) as $head ) {
				echo '<th>' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $custom as $key => $row ) {
				$names = static function ( array $keys ) use ( $labels ): string {
					return esc_html( implode( ', ', array_map( static fn( $k ) => $labels[ $k ] ?? $k, $keys ) ) );
				};
				$types = $row['types'] ? implode( ', ', array_map( static fn( $t ) => RequestType::labels()[ $t ] ?? $t, $row['types'] ) ) : __( 'All', 'zwrotka-returns-refunds-for-woocommerce' );
				$count = self::usage( $key );
				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$d</td><td><a href="%7$s">%8$s</a>',
					RequestStatus::badge( $key ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge().
					esc_html( $row['notify_customer'] ? __( 'Yes', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'No', 'zwrotka-returns-refunds-for-woocommerce' ) ),
					$names( $row['after'] ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped.
					$names( $row['to'] ), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped.
					esc_html( $types ),
					(int) $count,
					esc_url( add_query_arg( 'edit', $row['slug'], admin_url( 'admin.php?page=' . self::slug() ) ) ),
					esc_html__( 'Edit', 'zwrotka-returns-refunds-for-woocommerce' )
				);
				if ( 0 === $count ) {
					printf(
						' | <a href="%s" onclick="return confirm(\'%s\')">%s</a>',
						esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . Prefix::hook( 'delete_status' ) . '&status=' . $key ), Prefix::hook( 'delete_status' ) . $key ) ),
						esc_js( __( 'Delete this status?', 'zwrotka-returns-refunds-for-woocommerce' ) ),
						esc_html__( 'Delete', 'zwrotka-returns-refunds-for-woocommerce' )
					);
				}
				echo '</td></tr>';
			}//end foreach
			echo '</tbody></table>';
		}//end if
		self::render_form( $labels );
		echo '</div>';
	}

	/**
	 * Add / edit form.
	 *
	 * @param array<string,string> $labels Status labels.
	 */
	private static function render_form( array $labels ): void {
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		$key  = RequestStatus::CUSTOM_PREFIX . $edit;
		$row  = RequestStatus::custom()[ $key ] ?? array(
			'slug'            => '',
			'label'           => '',
			'color'           => '#6b7280',
			'notify_customer' => true,
			'after'           => array(),
			'to'              => array(),
			'types'           => array(),
			'goods_received'  => false,
		);
		$edit = RequestStatus::is_custom( $key ) ? $edit : '';
		echo '<h2>' . esc_html( $edit ? __( 'Edit status', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Add a status', 'zwrotka-returns-refunds-for-woocommerce' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( Prefix::hook( 'save_status' ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( Prefix::hook( 'save_status' ) ) . '"><input type="hidden" name="editing" value="' . esc_attr( $edit ) . '">';
		echo '<table class="form-table" role="presentation">';
		printf( '<tr><th><label for="zs-label">%s</label></th><td><input type="text" id="zs-label" name="label" class="regular-text" value="%s" required></td></tr>', esc_html__( 'Status name', 'zwrotka-returns-refunds-for-woocommerce' ), esc_attr( $row['label'] ) );
		printf(
			'<tr><th><label for="zs-slug">%s</label></th><td><input type="text" id="zs-slug" name="slug" value="%s" maxlength="%d" pattern="[a-z0-9_]*"%s><p class="description">%s</p></td></tr>',
			esc_html__( 'Identifier', 'zwrotka-returns-refunds-for-woocommerce' ),
			esc_attr( $row['slug'] ),
			(int) RequestStatus::max_slug_length(),
			$edit ? ' readonly' : '',
			esc_html__( 'Lowercase letters, digits and underscores. Made from the name when left empty; cannot be changed later.', 'zwrotka-returns-refunds-for-woocommerce' )
		);
		printf( '<tr><th><label for="zs-color">%s</label></th><td><input type="color" id="zs-color" name="color" value="%s"></td></tr>', esc_html__( 'Colour', 'zwrotka-returns-refunds-for-woocommerce' ), esc_attr( $row['color'] ? $row['color'] : '#6b7280' ) );
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="notify" value="1"%s> %s</label></td></tr>', esc_html__( 'Customer e-mail', 'zwrotka-returns-refunds-for-woocommerce' ), checked( $row['notify_customer'], true, false ), esc_html__( 'E-mail the customer when a request enters this status', 'zwrotka-returns-refunds-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- checked() is safe.
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="goods_received" value="1"%s> %s</label></td></tr>', esc_html__( 'Goods', 'zwrotka-returns-refunds-for-woocommerce' ), checked( $row['goods_received'], true, false ), esc_html__( 'Entering this status means the returned goods arrived (the withdrawal refund is due from then on)', 'zwrotka-returns-refunds-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- checked() is safe.
		$closing = self::closing();
		foreach ( array(
			'after' => array( __( 'Comes after', 'zwrotka-returns-refunds-for-woocommerce' ), array_diff_key( $labels, array_flip( $closing ), array( $key => 1 ) ) ),
			'to'    => array(
				__( 'Can lead to', 'zwrotka-returns-refunds-for-woocommerce' ),
				array_diff_key(
					$labels,
					array(
						$key                    => 1,
						RequestStatus::REJECTED => 1,
					)
				),
			),
		) as $name => $def ) {
			printf( '<tr><th><label for="zs-%1$s">%2$s</label></th><td><select id="zs-%1$s" name="%1$s[]" multiple size="8">', esc_attr( $name ), esc_html( $def[0] ) );
			foreach ( $def[1] as $status_key => $status_label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $status_key ), selected( in_array( $status_key, $row[ $name ], true ), true, false ), esc_html( $status_label ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- selected() is safe.
			}
			echo '</select></td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Request types', 'zwrotka-returns-refunds-for-woocommerce' ) . '</th><td>';
		foreach ( RequestType::labels() as $type => $type_label ) {
			printf( '<label style="margin-right:12px"><input type="checkbox" name="types[]" value="%s"%s> %s</label>', esc_attr( $type ), checked( in_array( $type, $row['types'], true ), true, false ), esc_html( $type_label ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- checked() is safe.
		}
		echo '<p class="description">' . esc_html__( 'None ticked means every type.', 'zwrotka-returns-refunds-for-woocommerce' ) . '</p></td></tr></table>';
		submit_button( $edit ? __( 'Save status', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Add status', 'zwrotka-returns-refunds-for-woocommerce' ) );
		echo '</form>';
	}
}
