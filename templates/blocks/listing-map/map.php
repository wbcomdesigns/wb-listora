<?php
/**
 * Listing Map block — main map wrapper template.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-map/map.php
 *
 * @package WBListora
 *
 * @var string $wrapper_attrs   Block wrapper attributes string.
 * @var string $height          Map container height CSS value.
 * @var int    $markers_count   Number of initial markers.
 * @var int    $map_total       Number of mappable results (markers_count is capped by Max markers).
 * @var string $map_element_id  Unique DOM ID for the map container.
 * @var bool   $show_near_me    Whether to show the "Near Me" button.
 * @var bool   $search_on_drag  Whether to show the "Search this area" button.
 * @var bool   $editor_preview  Whether this is the block editor's preview, which runs no script.
 * @var array  $view_data       Full view data array (all variables).
 */

defined( 'ABSPATH' ) || exit;
?>

<?php if ( ! empty( $start_closed ) ) : ?>
	<?php // view.js moves this onto the Filters row (or the result count row), so it takes no row of its own. ?>
<button
	type="button"
	class="listora-btn listora-btn--secondary listora-map-toggle"
	aria-expanded="false"
	aria-controls="<?php echo esc_attr( $map_element_id ); ?>"
	data-show="<?php esc_attr_e( 'Show map', 'wb-listora' ); ?>"
	data-hide="<?php esc_attr_e( 'Hide map', 'wb-listora' ); ?>"
>
	<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
		<polygon points="3 6 9 3 15 6 21 3 21 18 15 21 9 18 3 21"></polygon><path d="M9 3v15M15 6v15"></path>
	</svg>
	<span class="listora-map-toggle__label"><?php esc_html_e( 'Show map', 'wb-listora' ); ?></span>
</button>
<?php endif; ?>

<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() escapes its output. ?>>
	<a href="#listora-after-map" class="listora-sr-only listora-sr-only--focusable">
		<?php esc_html_e( 'Skip map, go to listing results', 'wb-listora' ); ?>
	</a>

	<div
		class="listora-map"
		id="<?php echo esc_attr( $map_element_id ); ?>"
		role="application"
		aria-label="
		<?php
		echo esc_attr(
			sprintf(
			/* translators: %d: number of markers */
				_n( 'Map showing %d listing location', 'Map showing %d listing locations', (int) $markers_count, 'wb-listora' ),
				$markers_count
			)
		);
		?>
		"
		style="height: <?php echo esc_attr( $height ); ?>;"
		data-wp-init="callbacks.onMapInit"
	>
	<?php if ( ! empty( $editor_preview ) ) : ?>
		<p class="listora-map__preview"><?php esc_html_e( 'The map with your listings shows here on the published page.', 'wb-listora' ); ?></p>
	<?php endif; ?>
	</div>

	<?php // --- Top-right control cluster — Near Me. --- ?>
	<?php // Search-this-area is rendered OUTSIDE this cluster so its ?>
	<?php // position:absolute anchors to .listora-map-wrapper (top center) ?>
	<?php // instead of the tiny top-right .listora-map__controls box. ?>
	<?php // Inside the cluster its `left:50%` would resolve against the cluster ?>
	<?php // and stack it on top of the other button. ?>
	<?php // Keep the two buttons in separate containers. ?>
	<?php if ( $show_near_me ) : ?>
	<div class="listora-map__controls">
		<button
			type="button"
			class="listora-btn listora-btn--secondary listora-map__near-me-btn"
			data-wp-on--click="actions.nearMe"
			aria-label="<?php esc_attr_e( 'Find listings near your location', 'wb-listora' ); ?>"
		>
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
				<polygon points="3 11 22 2 13 21 11 13 3 11"></polygon>
			</svg>
			<?php esc_html_e( 'Near Me', 'wb-listora' ); ?>
		</button>
	</div>
	<?php endif; ?>

	<?php if ( $search_on_drag ) : ?>
	<button
		type="button"
		class="listora-btn listora-btn--secondary listora-map__search-area-btn"
		data-wp-on--click="actions.searchMapArea"
		style="display: none;"
		aria-label="<?php esc_attr_e( 'Search listings in this map area', 'wb-listora' ); ?>"
	>
		<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
			<circle cx="11" cy="11" r="8"></circle><path d="m21 21-4.3-4.3"></path>
		</svg>
		<?php esc_html_e( 'Search this area', 'wb-listora' ); ?>
	</button>
	<?php endif; ?>

	<?php
	// Max markers caps what is drawn; say so only when the cap hides listings.
	// view.js keeps the numbers current after a client search.
	/* translators: 1: markers drawn, 2: listings found */
	$listora_map_notice = _x( 'Showing %1$s of %2$s on the map, zoom in to see more', 'map marker cap notice', 'wb-listora' );
	$listora_map_capped = $markers_count < $map_total;
	?>
	<p
		class="listora-map__notice"
		role="status"
		data-template="<?php echo esc_attr( $listora_map_notice ); ?>"
		<?php echo $listora_map_capped ? '' : 'hidden'; ?>
	><?php echo $listora_map_capped ? esc_html( sprintf( $listora_map_notice, number_format_i18n( $markers_count ), number_format_i18n( $map_total ) ) ) : ''; ?></p>

	<span id="listora-after-map"></span>
</div>
