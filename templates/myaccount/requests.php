<?php
/**
 * The customer's requests. Override in yourtheme/zwrotka/myaccount/requests.php.
 *
 * @package Zwrotka
 * @var bool  $logged_in Whether a customer is logged in.
 * @var array $rows      Requests: id, number, type, status, date, order, items, messages, files, label_url, slip_url, cancel_action, cancel_nonce, cancel_extra.
 */

defined( 'ABSPATH' ) || exit;
$wa_class = \WebAsedi\Zwrotka\Prefix::css( 'requests' );
?>
<div class="<?php echo esc_attr( $wa_class ); ?>">
<?php if ( ! $logged_in ) : ?>
	<p><a href="<?php echo esc_url( wp_login_url( (string) get_permalink() ) ); ?>"><?php esc_html_e( 'Log in to see your requests.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
<?php elseif ( ! $rows ) : ?>
	<p><?php esc_html_e( 'You have not submitted any requests yet.', 'zwrotka-returns-refunds-for-woocommerce' ); ?></p>
<?php else : ?>
	<?php foreach ( $rows as $wa_row ) : ?>
		<section class="<?php echo esc_attr( $wa_class ); ?>__item">
			<h3>
				<?php
				/* translators: 1: request number, 2: request type */
				echo esc_html( sprintf( __( '%1$s – %2$s', 'zwrotka-returns-refunds-for-woocommerce' ), $wa_row['number'], $wa_row['type'] ) );
				?>
			</h3>
			<p>
				<strong><?php echo esc_html( $wa_row['status'] ); ?></strong>
				&middot; <?php echo esc_html( $wa_row['date'] ); ?>
				<?php if ( '' !== $wa_row['order'] ) : ?>
					&middot;
					<?php
					/* translators: %s: order number */
					echo esc_html( sprintf( __( 'Order %s', 'zwrotka-returns-refunds-for-woocommerce' ), $wa_row['order'] ) );
					?>
				<?php endif; ?>
			</p>
			<?php if ( $wa_row['items'] ) : ?>
				<ul>
					<?php foreach ( $wa_row['items'] as $wa_item ) : ?>
						<li><?php echo esc_html( $wa_item ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php foreach ( $wa_row['messages'] as $wa_msg ) : ?>
				<p class="<?php echo esc_attr( $wa_class ); ?>__message">
					<em><?php echo esc_html( $wa_msg['mine'] ? __( 'You', 'zwrotka-returns-refunds-for-woocommerce' ) : __( 'Shop', 'zwrotka-returns-refunds-for-woocommerce' ) ); ?>, <?php echo esc_html( $wa_msg['date'] ); ?>:</em>
					<?php echo esc_html( $wa_msg['text'] ); ?>
				</p>
			<?php endforeach; ?>
			<?php if ( ! empty( $wa_row['can_cancel'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( $wa_row['cancel_action'] ); ?>">
					<input type="hidden" name="request_id" value="<?php echo (int) $wa_row['id']; ?>">
					<?php foreach ( $wa_row['cancel_extra'] as $wa_name => $wa_value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $wa_name ); ?>" value="<?php echo esc_attr( $wa_value ); ?>">
					<?php endforeach; ?>
					<?php wp_nonce_field( $wa_row['cancel_nonce'] ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Cancel request', 'zwrotka-returns-refunds-for-woocommerce' ); ?></button>
				</form>
			<?php endif; ?>
			<?php
			if ( ! empty( $wa_row['inpost_return'] ) ) {
				\WebAsedi\Zwrotka\Carriers\InPostReturns::render( $wa_row['inpost_return'] );
			}
			?>
			<?php if ( '' !== $wa_row['slip_url'] ) : ?>
				<p><a href="<?php echo esc_url( $wa_row['slip_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Print return slip', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
			<?php endif; ?>
			<?php if ( '' !== $wa_row['label_url'] ) : ?>
				<p><a href="<?php echo esc_url( $wa_row['label_url'] ); ?>"><?php esc_html_e( 'Return label', 'zwrotka-returns-refunds-for-woocommerce' ); ?></a></p>
			<?php endif; ?>
			<?php if ( $wa_row['files'] ) : ?>
				<p>
					<?php foreach ( $wa_row['files'] as $wa_file ) : ?>
						<a href="<?php echo esc_url( $wa_file['url'] ); ?>"><?php echo esc_html( $wa_file['name'] ); ?></a>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
<?php endif; ?>
</div>
