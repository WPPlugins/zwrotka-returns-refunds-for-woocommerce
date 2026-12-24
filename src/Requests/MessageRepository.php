<?php
/**
 * Request messages (stored as comments of a private type).
 *
 * @package Zwrotka
 */

namespace WebAsedi\Zwrotka\Requests;

use WebAsedi\Zwrotka\Prefix;
use WebAsedi\Zwrotka\Privacy\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Customer / shop messages and internal notes.
 */
final class MessageRepository {

	const AUTHOR_TYPES = array( 'customer', 'shop', 'internal' );

	/**
	 * Comment type.
	 *
	 * @return string
	 */
	private static function type(): string {
		return Prefix::UNDERSCORE . 'message';
	}

	/**
	 * Keep messages out of the regular comment lists.
	 */
	public static function register(): void {
		add_action(
			'pre_get_comments',
			static function ( \WP_Comment_Query $query ) {
				if ( '' === $query->query_vars['type'] && empty( $query->query_vars['type__in'] ) ) {
					$query->query_vars['type__not_in'] = array_merge( (array) $query->query_vars['type__not_in'], array( self::type() ) );
				}
			}
		);
		add_filter( 'wp_count_comments', array( __CLASS__, 'count_comments' ), 20, 2 );
	}

	/**
	 * Comment counts without messages. Non-empty counts (WooCommerce builds them through get_comments(), which already
	 * skips messages) are returned unchanged; otherwise count everything but messages.
	 *
	 * @param object|array $stats   Counts, empty when not computed yet.
	 * @param int          $post_id Post ID, 0 for all.
	 * @return object|array
	 */
	public static function count_comments( $stats, $post_id ) {
		global $wpdb;
		if ( ! empty( $stats ) ) {
			return $stats;
		}
		$where = $wpdb->prepare( 'WHERE comment_type != %s', self::type() );
		if ( (int) $post_id > 0 ) {
			$where .= $wpdb->prepare( ' AND comment_post_ID = %d', (int) $post_id );
		}
		$rows   = $wpdb->get_results( "SELECT comment_approved, COUNT(*) AS num FROM {$wpdb->comments} {$where} GROUP BY comment_approved", ARRAY_A ); // phpcs:ignore WordPress.DB
		$map    = array(
			'0'            => 'moderated',
			'1'            => 'approved',
			'spam'         => 'spam',
			'trash'        => 'trash',
			'post-trashed' => 'post-trashed',
		);
		$counts = array_fill_keys( $map, 0 );
		foreach ( $rows as $row ) {
			if ( isset( $map[ $row['comment_approved'] ] ) ) {
				$counts[ $map[ $row['comment_approved'] ] ] = (int) $row['num'];
			}
		}
		$counts['all']            = $counts['approved'] + $counts['moderated'];
		$counts['total_comments'] = $counts['all'] + $counts['spam'] + $counts['trash'] + $counts['post-trashed'];
		return (object) $counts;
	}

	/**
	 * Add a message.
	 *
	 * @param int    $request_id  Request ID.
	 * @param string $author_type customer|shop|internal.
	 * @param string $text        Text.
	 * @return int Message ID.
	 * @throws \InvalidArgumentException On bad author type or empty text.
	 * @throws \RuntimeException When the message cannot be stored.
	 */
	public function add( int $request_id, string $author_type, string $text ): int {
		$text = sanitize_textarea_field( $text );
		if ( ! in_array( $author_type, self::AUTHOR_TYPES, true ) || '' === $text ) {
			throw new \InvalidArgumentException( 'Invalid message.' );
		}
		$id = wp_insert_comment(
			wp_slash(
			// The API unslashes its input.
				array(
					'comment_post_ID'  => $request_id,
					'comment_type'     => self::type(),
					'comment_content'  => $text,
					'comment_approved' => 1,
					'comment_meta'     => array( Prefix::meta( 'author_type' ) => $author_type ),
				)
			)
		);
		if ( ! $id ) {
			throw new \RuntimeException( 'The message could not be saved.' );
		}
		// WooCommerce increments its cached comment counts on every insert; drop them so they are recounted without messages.
		if ( is_callable( array( 'WC_Comments', 'delete_comments_count_cache' ) ) ) {
			\WC_Comments::delete_comments_count_cache();
		}
		/**
		 * Fires after a message is added.
		 *
		 * @param int    $id          Message ID.
		 * @param int    $request_id  Request ID.
		 * @param string $author_type Author type.
		 * @param string $text        Text.
		 */
		do_action( Prefix::hook( 'message_added' ), (int) $id, $request_id, $author_type, $text );
		return (int) $id;
	}

	/**
	 * GDPR erasure: the text of the customer's own messages becomes "[deleted]".
	 *
	 * @param int      $request_id Request ID.
	 * @param string[] $needles    Personal strings blanked inside the shop's own messages and notes.
	 * @return int Messages changed.
	 */
	public function anonymize( int $request_id, array $needles = array() ): int {
		$done = 0;
		$gone = wp_privacy_anonymize_data( 'text', '' );
		foreach ( $this->list( $request_id, true ) as $message ) {
			$text = 'customer' === $message['author_type'] ? $gone : Privacy::redact( $message['text'], $needles );
			// wp_update_comment() unslashes its input.
			if ( $text !== $message['text'] && wp_update_comment(
				array(
					'comment_ID'      => $message['id'],
					'comment_content' => wp_slash( $text ),
				)
			) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Messages of a request, oldest first.
	 *
	 * @param int  $request_id       Request ID.
	 * @param bool $include_internal Include internal notes.
	 * @return array<int,array{id:int,author_type:string,text:string,date_gmt:string}>
	 */
	public function list( int $request_id, bool $include_internal ): array {
		$comments = get_comments(
			array(
				'post_id' => $request_id,
				'type'    => self::type(),
				'orderby' => 'comment_ID',
				'order'   => 'ASC',
			)
		);
		$out      = array();
		foreach ( $comments as $c ) {
			$author = (string) get_comment_meta( (int) $c->comment_ID, Prefix::meta( 'author_type' ), true );
			if ( 'internal' === $author && ! $include_internal ) {
				continue;
			}
			$out[] = array(
				'id'          => (int) $c->comment_ID,
				'author_type' => $author,
				'text'        => $c->comment_content,
				'date_gmt'    => $c->comment_date_gmt,
			);
		}
		return $out;
	}
}
