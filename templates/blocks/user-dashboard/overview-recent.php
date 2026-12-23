<?php
/**
 * User Dashboard — Overview: the member's latest listings and the latest reviews on them.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/user-dashboard/overview-recent.php
 *
 * @package WBListora
 *
 * @var array $recent_listings WP_Post objects, newest first.
 * @var array $recent_reviews  Review rows on the member's listings, newest first.
 * @var array $status_map      Status label/class map.
 */

defined( 'ABSPATH' ) || exit;

if ( $recent_listings ) :
	?>
<section class="listora-dashboard__recent" aria-labelledby="listora-recent-listings">
	<div class="listora-dashboard__recent-head">
		<h2 id="listora-recent-listings" class="listora-dashboard__section-title"><?php esc_html_e( 'Your listings', 'wb-listora' ); ?></h2>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'listings', wb_listora_get_dashboard_url() ) ); ?>"><?php esc_html_e( 'View all', 'wb-listora' ); ?></a>
	</div>
	<div class="listora-dashboard__listing-list">
		<?php
		foreach ( $recent_listings as $listing ) :
			$status_info = $status_map[ $listing->post_status ] ?? array(
				'label' => $listing->post_status,
				'class' => 'listora-dashboard__status--draft',
			);
			$thumb_url   = get_the_post_thumbnail_url( $listing->ID, 'thumbnail' );
			$type        = \WBListora\Core\Listing_Type_Registry::instance()->get_for_post( $listing->ID );
			$expires     = \WBListora\Workflow\Status_Manager::expiry_timestamp( $listing->ID );
			$rating      = \WBListora\Core\Listing_Data::get_review_distribution( $listing->ID );
			?>
		<div class="listora-dashboard__listing-row">
			<div class="listora-dashboard__listing-thumb">
				<?php if ( $thumb_url ) : ?>
				<img src="<?php echo esc_url( $thumb_url ); ?>" alt="" loading="lazy" />
				<?php else : ?>
				<div class="listora-dashboard__listing-thumb-placeholder">
					<?php if ( $type ) : ?>
						<?php echo \WBListora\Core\Lucide_Icons::render( $type->get_icon(), 32 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render returns a fixed SVG from a whitelist. ?>
					<?php endif; ?>
				</div>
				<?php endif; ?>
			</div>
			<div class="listora-dashboard__listing-info">
				<h3 class="listora-dashboard__listing-title">
					<a href="<?php echo esc_url( get_permalink( $listing->ID ) ); ?>"><?php echo esc_html( $listing->post_title ); ?></a>
				</h3>
				<div class="listora-dashboard__listing-meta">
					<span class="listora-dashboard__status <?php echo esc_attr( $status_info['class'] ); ?>"><?php echo esc_html( $status_info['label'] ); ?></span>
					<?php if ( $type ) : ?>
					<span class="listora-dashboard__type-tag"><?php echo esc_html( $type->get_name() ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $rating['total'] ) ) : ?>
					<span class="listora-dashboard__listing-expires">
						<?php
						/* translators: 1: average rating, 2: number of reviews */
						printf( esc_html( _n( '★ %1$s (%2$s review)', '★ %1$s (%2$s reviews)', (int) $rating['total'], 'wb-listora' ) ), esc_html( number_format_i18n( (float) $rating['avg'], 1 ) ), esc_html( number_format_i18n( (int) $rating['total'] ) ) );
						?>
					</span>
					<?php endif; ?>
					<?php if ( $expires > 0 && 'publish' === $listing->post_status ) : ?>
					<span class="listora-dashboard__listing-expires">
						<?php
						/* translators: %s: expiration date */
						printf( esc_html__( 'Expires %s', 'wb-listora' ), esc_html( wb_listora_date_label( (int) $expires, '' ) ) );
						?>
					</span>
					<?php endif; ?>
				</div>
			</div>
			<div class="listora-dashboard__listing-actions">
				<a href="<?php echo esc_url( wb_listora_get_dashboard_edit_url( $listing->ID ) ); ?>" class="listora-btn listora-btn--secondary listora-btn--sm listora-dashboard__row-action">
					<?php echo \WBListora\Core\Lucide_Icons::render( 'pencil-line', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
					<?php esc_html_e( 'Edit', 'wb-listora' ); ?>
				</a>
				<?php if ( 'publish' === $listing->post_status ) : ?>
				<a href="<?php echo esc_url( get_permalink( $listing->ID ) ); ?>" class="listora-btn listora-btn--ghost listora-btn--sm listora-dashboard__row-action">
					<?php echo \WBListora\Core\Lucide_Icons::render( 'eye', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
					<?php esc_html_e( 'View', 'wb-listora' ); ?>
				</a>
				<?php endif; ?>
			</div>
		</div>
		<?php endforeach; ?>
	</div>
</section>
	<?php
endif;

if ( $recent_reviews ) :
	?>
<section class="listora-dashboard__recent" aria-labelledby="listora-recent-reviews">
	<div class="listora-dashboard__recent-head">
		<h2 id="listora-recent-reviews" class="listora-dashboard__section-title"><?php esc_html_e( 'Latest reviews', 'wb-listora' ); ?></h2>
		<a href="<?php echo esc_url( add_query_arg( 'tab', 'reviews', wb_listora_get_dashboard_url() ) ); ?>"><?php esc_html_e( 'View all', 'wb-listora' ); ?></a>
	</div>
	<div class="listora-dashboard__review-list">
		<?php foreach ( $recent_reviews as $review ) : ?>
		<div class="listora-dashboard__review-row">
			<div class="listora-dashboard__review-header">
				<div class="listora-dashboard__review-meta">
					<strong class="listora-dashboard__review-author"><?php echo esc_html( $review['user_name'] ); ?></strong>
					<?php wb_listora_render_stars( (int) $review['overall_rating'] ); ?>
					<span class="listora-dashboard__review-listing">
						<a class="listora-dashboard__review-listing-link" href="<?php echo esc_url( get_permalink( (int) $review['listing_id'] ) ); ?>"><?php echo esc_html( $review['listing_title'] ); ?></a>
					</span>
					<span class="listora-dashboard__review-date"><?php echo esc_html( wb_listora_date_label( (string) $review['created_at'], '' ) ); ?></span>
				</div>
				<?php if ( wb_listora_review_replies_enabled() && empty( $review['owner_reply'] ) ) : ?>
					<?php
					// Lands on this review with its reply box open.
					$reply_url = add_query_arg(
						array(
							'tab'   => 'reviews',
							'reply' => (int) $review['id'],
						),
						wb_listora_get_dashboard_url()
					) . '#listora-review-' . (int) $review['id'];
					?>
				<a class="listora-btn listora-btn--text listora-btn--sm" href="<?php echo esc_url( $reply_url ); ?>"><?php esc_html_e( 'Reply', 'wb-listora' ); ?></a>
				<?php endif; ?>
			</div>
			<p class="listora-dashboard__review-content"><?php echo esc_html( wp_trim_words( $review['content'], 30 ) ); ?></p>
		</div>
		<?php endforeach; ?>
	</div>
</section>
	<?php
endif;
