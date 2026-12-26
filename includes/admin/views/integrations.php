<?php
/**
 * Integrations admin page - Listora companion plugins.
 *
 * The result of the last install, the third-party plugins connected now, then the shared Add-ons page.
 *
 * @package WBListora\Admin
 */

defined( 'ABSPATH' ) || exit;

use WBListora\Integrations\Product_Pages;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect-back status flags, no state change.
$listora_install_state = isset( $_GET['listora_install'] ) ? sanitize_key( wp_unslash( $_GET['listora_install'] ) ) : '';
$listora_install_msg   = isset( $_GET['listora_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['listora_msg'] ) ) : '';
// phpcs:enable WordPress.Security.NonceVerification.Recommended
// Rendered inside Settings > Integrations, which supplies the wrap and heading.
$listora_integrations_embedded = ! empty( $listora_integrations_embedded );
?>
<div class="<?php echo $listora_integrations_embedded ? 'listora-integrations-page' : 'wrap wb-listora-admin listora-integrations-page'; ?>">

	<?php if ( ! $listora_integrations_embedded ) : ?>
		<?php
		wb_listora_render_admin_header(
			array(
				'title'       => __( 'Integrations', 'wb-listora' ),
				'icon'        => 'blocks',
				'description' => __( 'Plugins Listora works with. Each one works on its own; Listora adds matching features while it is active.', 'wb-listora' ),
			)
		);
		?>
	<?php endif; ?>

	<?php if ( 'ok' === $listora_install_state ) : ?>
		<div class="notice listora-notice notice-success is-dismissible">
			<p><?php esc_html_e( 'Integration installed and activated.', 'wb-listora' ); ?></p>
		</div>
	<?php elseif ( 'error' === $listora_install_state && '' !== $listora_install_msg ) : ?>
		<div class="notice listora-notice notice-error is-dismissible">
			<p><?php echo esc_html( $listora_install_msg ); ?></p>
		</div>
	<?php endif; ?>

	<?php
	/**
	 * Filter the third-party plugins Listora is working with right now.
	 *
	 * The Integrations screen used to show only Wbcom plugins to install, so
	 * an owner could not see that, say, BuddyPress was already connected.
	 * Each entry is a plugin that is active AND that
	 * Listora integrates with; Pro adds BuddyPress and the payment plugins.
	 *
	 * @since 1.9.0
	 *
	 * @param array<int, array{label: string, description: string, url: string, status: string}> $integrations
	 *        status is 'connected', or 'available' when the plugin is active but
	 *        Listora's side is switched off; url is the setting that controls it.
	 */
	$listora_active = (array) apply_filters( 'wb_listora_active_integrations', array() );
	?>
	<?php if ( $listora_active ) : ?>
	<section class="listora-active-integrations" aria-labelledby="listora-active-integrations-title">
		<h2 id="listora-active-integrations-title" class="listora-active-integrations__title"><?php esc_html_e( 'Active integrations', 'wb-listora' ); ?></h2>
		<ul class="listora-active-integrations__list">
			<?php foreach ( $listora_active as $listora_item ) : ?>
				<?php $listora_connected = 'connected' === ( $listora_item['status'] ?? 'connected' ); ?>
			<li class="listora-active-integrations__item">
				<span class="listora-active-integrations__text">
					<span class="listora-row-title"><?php echo esc_html( (string) ( $listora_item['label'] ?? '' ) ); ?></span>
					<span class="listora-muted"><?php echo esc_html( (string) ( $listora_item['description'] ?? '' ) ); ?></span>
				</span>
				<span class="listora-status-badge <?php echo esc_attr( $listora_connected ? 'listora-status-badge--success' : 'listora-status-badge--warning' ); ?>">
					<?php echo esc_html( $listora_connected ? __( 'Connected', 'wb-listora' ) : __( 'Switched off', 'wb-listora' ) ); ?>
				</span>
				<?php if ( ! empty( $listora_item['url'] ) ) : ?>
				<a class="listora-action-link" href="<?php echo esc_url( (string) $listora_item['url'] ); ?>"><?php echo esc_html( $listora_connected ? __( 'Settings', 'wb-listora' ) : __( 'Turn on', 'wb-listora' ) ); ?></a>
				<?php endif; ?>
			</li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php endif; ?>

	<?php Product_Pages::render_addons(); ?>

</div>
