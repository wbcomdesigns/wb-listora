<?php
/**
 * Listing Card — Content section (title, meta, rating).
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-card/card-content.php
 *
 * @package WBListora
 *
 * @var int    $id              Listing post ID.
 * @var string $title           Listing title.
 * @var string $link            Listing permalink.
 * @var string $excerpt         Listing excerpt.
 * @var string $layout          Card layout ('standard' or 'horizontal').
 * @var bool   $show_type       Whether to show the card's badge.
 * @var string $card_badge      What the badge names: type, category or both.
 * @var string $category_name   The listing's most specific category, '' for none.
 * @var string $type_name       Listing type name.
 * @var bool   $show_features   Whether to show features.
 * @var string $location        Location string.
 * @var array  $meta            All listing meta values.
 * @var array  $card_fields     Card field data array.
 * @var int    $max_meta        Maximum number of meta fields to display.
 * @var array  $features        Features array with 'name' and 'icon'.
 * @var array  $card_tags       Tag rows with 'name' and 'slug'. Empty when untagged.
 * @var array  $listing         Full listing data array.
 * @var array  $view_data       Full view data array.
 * @var string $owner_name      Public owner name, '' when nothing to show.
 * @var string $owner_url       URL the owner name links to, '' for plain text.
 */

defined( 'ABSPATH' ) || exit;

$view_data = $view_data ?? get_defined_vars();

do_action( 'wb_listora_before_card_content', $view_data );
?>
<div class="listora-card__body">

	<?php
	$card_badge    = $card_badge ?? 'type';
	$category_name = $category_name ?? '';
	$badge_type    = $show_type && $type_name && 'category' !== $card_badge;
	$badge_cat     = $show_type && '' !== $category_name && 'type' !== $card_badge;
	?>
	<?php if ( $badge_type || $badge_cat ) : ?>
	<div class="listora-card__badges">
		<?php if ( $badge_type ) : ?>
		<span class="listora-badge listora-badge--type listora-card__type">
			<?php echo esc_html( $type_name ); ?>
		</span>
		<?php endif; ?>
		<?php if ( $badge_cat ) : ?>
		<span class="listora-badge listora-badge--neutral listora-card__category">
			<?php echo esc_html( $category_name ); ?>
		</span>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<h3 class="listora-card__title" itemprop="name">
		<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $title ); ?></a>
	</h3>

	<?php if ( $location ) : ?>
	<address class="listora-card__location" itemprop="address">
		<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
			<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"></path><circle cx="12" cy="10" r="3"></circle>
		</svg>
		<?php echo esc_html( $location ); ?>
	</address>
	<?php endif; ?>

	<?php
	// Same "Show Who Listed It" data the single-listing sidebar shows
	// (wb_listora_get_listing_owner_name(), gated on the Owner Name feature
	// toggle), carried to every card producer by wb_listora_prepare_card_data().
	$card_owner_name = isset( $owner_name ) ? (string) $owner_name : '';
	if ( '' !== $card_owner_name ) :
		$card_owner_url = isset( $owner_url ) ? (string) $owner_url : '';
		?>
	<p class="listora-card__owner">
		<?php
		printf(
			/* translators: %s: listing owner's display name */
			esc_html__( 'Listed by %s', 'wb-listora' ),
			'' !== $card_owner_url
				? '<a href="' . esc_url( $card_owner_url ) . '" rel="author">' . esc_html( $card_owner_name ) . '</a>'
				: esc_html( $card_owner_name ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		);
		?>
	</p>
	<?php endif; ?>

	<?php
	// Next occurrence for recurring events.
	$recurrence_type_val = $meta['recurrence_type'] ?? 'none';
	if ( ! empty( $recurrence_type_val ) && 'none' !== $recurrence_type_val ) :
		$next_date = \WBListora\Core\Recurrence::get_next_occurrence( $id );
		if ( $next_date ) :
			$formatted_next = wb_listora_wall_date( (string) $next_date );
			?>
	<span class="listora-card__next-occurrence">
		<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
			<path d="M17 2.1l4 4-4 4"/><path d="M3 12.2v-2a4 4 0 0 1 4-4h12.8M7 21.9l-4-4 4-4"/><path d="M21 11.8v2a4 4 0 0 1-4 4H4.2"/>
		</svg>
			<?php
			printf(
			/* translators: %s: formatted date of the next event occurrence */
				esc_html__( 'Next: %s', 'wb-listora' ),
				esc_html( $formatted_next )
			);
			?>
	</span>
			<?php
		endif;
	endif;
	?>

	<?php if ( ! empty( $card_fields ) ) : ?>
	<div class="listora-card__meta">
		<?php
		$shown = 0;
		foreach ( $card_fields as $field_data ) :
			if ( $shown >= $max_meta ) {
				break;
			}
			$value = $field_data['display_value'] ?? '';
			if ( '' === $value ) {
				continue;
			}
			// A number alone says nothing: it takes the unit in its label ("Area (sqft)"), or the label. The app's cards do the same.
			if ( 'phone' !== ( $field_data['key'] ?? '' ) && preg_match( '/^[\d.,]+$/', $value ) ) {
				if ( '0' === $value ) {
					continue;
				}
				$label = (string) ( $field_data['label'] ?? '' );
				$value = preg_match( '/\(([^)]+)\)$/', $label, $unit )
					? $value . ' ' . $unit[1]
					/* translators: 1: field label, such as Bedrooms. 2: a number. */
					: sprintf( __( '%1$s: %2$s', 'wb-listora' ), $label, $value );
			}
			?>
			<span class="listora-card__meta-item <?php echo ! empty( $field_data['badge_class'] ) ? esc_attr( $field_data['badge_class'] ) : ''; ?>">
				<?php if ( ! empty( $field_data['aria_label'] ) ) : ?>
					<span class="listora-sr-only"><?php echo esc_html( $field_data['aria_label'] ); ?></span>
					<span aria-hidden="true"><?php echo esc_html( $value ); ?></span>
				<?php else : ?>
					<?php // Digits alone, such as a phone number, change order on a right-to-left page. ?>
					<bdi<?php echo preg_match( '/\p{L}/u', $value ) ? '' : ' dir="ltr"'; ?>><?php echo esc_html( $value ); ?></bdi>
				<?php endif; ?>
			</span>
			<?php
			++$shown;
		endforeach;
		?>
	</div>
	<?php endif; ?>

	<?php if ( $show_features && ! empty( $features ) ) : ?>
	<div class="listora-card__features">
		<?php foreach ( array_slice( $features, 0, 3 ) as $feature ) : ?>
		<span class="listora-feature-badge" title="<?php echo esc_attr( $feature['name'] ); ?>">
			<?php if ( ! empty( $feature['icon'] ) ) : ?>
				<?php echo \WBListora\Core\Lucide_Icons::render( $feature['icon'], 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render returns a fixed SVG from a whitelist. ?>
			<?php endif; ?>
			<span><?php echo esc_html( $feature['name'] ); ?></span>
		</span>
		<?php endforeach; ?>
		<?php if ( count( $features ) > 3 ) : ?>
		<span class="listora-feature-badge listora-feature-badge--more">
			+<?php echo esc_html( count( $features ) - 3 ); ?>
		</span>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<?php if ( 'horizontal' === $layout && $excerpt ) : ?>
	<p class="listora-card__excerpt"><?php echo esc_html( wp_trim_words( $excerpt, 20 ) ); ?></p>
	<?php endif; ?>

	<?php if ( isset( $listing['distance'] ) ) : ?>
	<span class="listora-card__distance">
		<?php
		$distance_text = 'mi' === wb_listora_get_setting( 'distance_unit', 'km' )
			/* translators: %s: distance in miles */
			? __( '%s mi away', 'wb-listora' )
			/* translators: %s: distance in kilometres */
			: __( '%s km away', 'wb-listora' );
		echo esc_html( sprintf( $distance_text, number_format_i18n( (float) $listing['distance'], 1 ) ) );
		?>
	</span>
	<?php endif; ?>
<?php
do_action( 'wb_listora_after_card_content', $view_data );
