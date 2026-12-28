<?php
/**
 * Featured Listings block — main wrapper template.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-featured/featured.php
 *
 * @package WBListora
 *
 * @var string $wrapper_attrs          Block wrapper attributes string.
 * @var string $title                  Block heading text.
 * @var string $archive_link           "See all" URL for listing archive; empty when the link is switched off.
 * @var array  $ids                    Array of listing post IDs.
 * @var int    $columns                Number of columns for the carousel.
 * @var int    $dot_count              Number of carousel dot indicators.
 * @var array  $featured_block_attributes Original block attributes (before card loop).
 * @var array  $view_data              Full view data array (all variables).
 */

defined( 'ABSPATH' ) || exit;
?>

<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() escapes its output. ?>>

	<?php
	/*
	 * The block's own heading steps aside when it repeats the page title: a
	 * "Featured Listings" page does not need to say it twice. Set a different
	 * title in the block to keep both.
	 */
	$listora_page_title = is_singular() ? (string) get_the_title( get_queried_object_id() ) : '';
	if ( '' !== $title && 0 === strcasecmp( trim( $title ), trim( $listora_page_title ) ) ) {
		$title = '';
	}
	// The arrows only matter once there is more than one page to move between.
	$listora_show_arrows = $dot_count > 1;
	?>
	<?php if ( $title || $archive_link || $listora_show_arrows ) : ?>
	<div class="listora-featured__header">
		<?php if ( $title ) : ?>
		<h2 class="listora-featured__title"><?php echo esc_html( $title ); ?></h2>
		<?php endif; ?>

		<?php if ( $archive_link ) : ?>
		<a href="<?php echo esc_url( $archive_link ); ?>" class="listora-btn listora-btn--secondary listora-featured__see-all">
			<?php esc_html_e( 'See all', 'wb-listora' ); ?> <?php echo \WBListora\Core\Lucide_Icons::render( 'arrow-right', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
		</a>
		<?php endif; ?>

		<?php if ( $listora_show_arrows ) : ?>
		<div class="listora-featured__nav-arrows">
			<button
				type="button"
				class="listora-featured__arrow listora-featured__arrow--prev"
				data-wp-on--click="actions.scrollFeaturedPrev"
				aria-label="<?php esc_attr_e( 'Previous', 'wb-listora' ); ?>"
			>
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
					<path d="m15 18-6-6 6-6"></path>
				</svg>
			</button>
			<button
				type="button"
				class="listora-featured__arrow listora-featured__arrow--next"
				data-wp-on--click="actions.scrollFeaturedNext"
				aria-label="<?php esc_attr_e( 'Next', 'wb-listora' ); ?>"
			>
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
					<path d="m9 18 6-6-6-6"></path>
				</svg>
			</button>
		</div>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<div class="listora-featured__track" data-wp-key="featured-track" data-wp-on--scroll="actions.syncFeaturedDots">
		<?php
		foreach ( $ids as $card_index => $lid ) :
			$data = wb_listora_prepare_card_data( (int) $lid );
			if ( ! $data ) {
				continue;
			}
			$attributes_card = array(
				'listingId'     => (int) $lid,
				'layout'        => 'standard',
				'showRating'    => true,
				'showFavorite'  => true,
				'showType'      => false,
				'showFeatures'  => false,
				'maxMetaFields' => 3,
				'_listing_data' => $data,
				'_card_index'   => $card_index,
			);
			$attributes      = $attributes_card; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- template runs in function scope, so this is a local, not the global.
			include WB_LISTORA_PLUGIN_DIR . 'blocks/listing-card/render.php';
		endforeach;
		?>
	</div>

	<?php if ( $dot_count > 1 ) : ?>
	<div
		class="listora-featured__dots"
		role="group"
		aria-label="<?php esc_attr_e( 'Carousel navigation', 'wb-listora' ); ?>"
	>
		<?php for ( $i = 0; $i < $dot_count; $i++ ) : ?>
		<button
			type="button"
			class="listora-featured__dot<?php echo 0 === $i ? ' is-active' : ''; ?>"
			data-wp-on--click="actions.scrollFeaturedToPage"
			data-wp-context='<?php echo esc_attr( wp_json_encode( array( 'dotIndex' => $i ) ) ); ?>'
			aria-label="<?php echo esc_attr( sprintf( /* translators: %d: slide group number */ __( 'Go to slide group %d', 'wb-listora' ), $i + 1 ) ); ?>"
		></button>
		<?php endfor; ?>
	</div>
	<?php endif; ?>

</div>
