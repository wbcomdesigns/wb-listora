<?php
/**
 * Listing Submission — Step: Photos & Media upload.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-submission/step-media.php
 *
 * @package WBListora
 *
 * @var bool   $is_edit_mode      Whether we are editing an existing listing.
 * @var bool   $is_single_form    True in single-form layout — steps render stacked and must NOT emit `hidden`.
 * @var int    $edit_thumbnail_id  Featured image ID in edit mode.
 * @var string $edit_gallery_ids   Comma-separated gallery IDs in edit mode.
 * @var string $edit_video         Video URL in edit mode.
 * @var string $listing_type       Listing type of the form, or empty while the member chooses one.
 * @var array  $edit_gallery       Gallery image IDs array in edit mode.
 * @var array  $view_data          Full view data array (all variables).
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="listora-submission__step" data-step="media" <?php echo empty( $is_single_form ) ? 'hidden' : ''; ?>>
	<h2><?php esc_html_e( 'Photos & Media', 'wb-listora' ); ?></h2>

	<div class="listora-submission__field">
		<label class="listora-submission__label">
			<?php esc_html_e( 'Featured Image', 'wb-listora' ); ?>
			<?php if ( ! $is_edit_mode ) : ?>
			<span class="required" aria-hidden="true">*</span>
			<span class="screen-reader-text"><?php esc_html_e( '(required)', 'wb-listora' ); ?></span>
			<?php endif; ?>
		</label>
		<?php
		$edit_thumb_url = ( $is_edit_mode && $edit_thumbnail_id ) ? wp_get_attachment_image_url( $edit_thumbnail_id, 'medium' ) : '';
		?>
		<?php
		/*
		 * The trigger is a real <button>, not a clickable <div>: the featured
		 * image is required, so it must be keyboard reachable for the form to
		 * be completable without a mouse. The remove control is a SIBLING of
		 * the trigger, never a child: a button inside a button is invalid, and
		 * the JS preview path (`zone.textContent = ''`) would wipe it out.
		 */
		?>
		<div class="listora-submission__upload-zone">
			<button type="button" class="listora-submission__upload-trigger"
				data-wp-on--click="actions.openMediaUpload"
				data-wp-context='{"uploadTarget":"featured_image"}'>
				<?php if ( $edit_thumb_url ) : ?>
				<img src="<?php echo esc_url( $edit_thumb_url ); ?>" alt="<?php esc_attr_e( 'Featured image preview', 'wb-listora' ); ?>" class="listora-submission__media-preview" />
				<?php else : ?>
				<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
					<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/>
					<path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>
				</svg>
				<span><?php esc_html_e( 'Click to upload or drag & drop', 'wb-listora' ); ?></span>
				<span class="listora-submission__upload-hint"><?php
				/* translators: %s: the server's upload limit, e.g. "64 MB" */
				echo esc_html( sprintf( __( 'Up to %s, JPG/PNG/WebP', 'wb-listora' ), ( size_format( wp_max_upload_size() ) ?: '' ) ) );
				?></span>
				<?php endif; ?>
			</button>
			<?php
			/*
			 * Replace and Remove, always in the markup and shown once there is
			 * a photo, so a freshly uploaded image can be taken off the form.
			 */
			?>
			<div class="listora-submission__media-actions" data-listora-media-actions="featured_image" <?php echo $edit_thumb_url ? '' : 'hidden'; ?>>
				<button type="button" class="listora-btn listora-btn--secondary listora-btn--sm" data-listora-replace-media="featured_image">
					<?php esc_html_e( 'Replace', 'wb-listora' ); ?>
				</button>
				<button type="button" class="listora-btn listora-btn--text listora-btn--sm listora-submission__media-remove-text" data-listora-remove-media="featured_image">
					<?php esc_html_e( 'Remove', 'wb-listora' ); ?>
				</button>
			</div>
		</div>
		<?php
		// Featured image is required on new submissions. The visible <span class="required">*</span>
		// above promises this — the hidden input must enforce it. We use a custom data flag
		// because validateStep() correctly skips DOM-hidden inputs (the form is single-page
		// with conditional sections) but a hidden+required-by-design field needs to be
		// validated against its visible upload trigger. View.js handles this contract.
		?>
		<input type="hidden" name="featured_image"
			value="<?php echo esc_attr( $is_edit_mode ? $edit_thumbnail_id : '' ); ?>"
			<?php echo $is_edit_mode ? '' : 'aria-required="true" data-listora-required="featured_image"'; ?> />
		<p class="listora-submission__field-error listora-submission__field-error--featured-image" role="alert" hidden></p>
	</div>

	<div class="listora-submission__field">
		<label class="listora-submission__label">
			<?php
			printf(
				/* translators: %d: max gallery images */
				esc_html( _n( 'Gallery (up to %d photo)', 'Gallery (up to %d photos)', (int) wb_listora_get_setting( 'max_gallery_images', 20 ), 'wb-listora' ) ),
				(int) wb_listora_get_setting( 'max_gallery_images', 20 )
			);
			?>
		</label>
		<div class="listora-submission__gallery-upload">
			<div class="listora-submission__gallery-thumbs" id="listora-gallery-thumbs">
				<?php
				// Pre-render existing gallery thumbnails in edit mode.
				if ( $is_edit_mode && ! empty( $edit_gallery ) && is_array( $edit_gallery ) ) {
					foreach ( $edit_gallery as $gal_id ) {
						$gal_id  = absint( $gal_id );
						$gal_url = wp_get_attachment_image_url( $gal_id, 'thumbnail' );
						if ( $gal_url ) {
							$gal_alt = get_post_meta( $gal_id, '_wp_attachment_image_alt', true );
							echo '<div class="listora-submission__gallery-thumb" data-attachment-id="' . esc_attr( (string) $gal_id ) . '">';
							echo '<img src="' . esc_url( $gal_url ) . '" alt="' . esc_attr( $gal_alt ?: __( 'Gallery image', 'wb-listora' ) ) . '" />';
							echo '<button type="button" class="listora-submission__media-remove" data-listora-remove-gallery="' . esc_attr( (string) $gal_id ) . '" aria-label="' . esc_attr__( 'Remove gallery image', 'wb-listora' ) . '"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>';
							// Reorder controls, mirrored by addGalleryThumb() in view.js.
							echo '<span class="listora-submission__gallery-reorder">';
							echo '<button type="button" class="listora-submission__gallery-move" data-listora-gallery-move="-1" aria-label="' . esc_attr__( 'Move photo earlier', 'wb-listora' ) . '"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg></button>';
							echo '<button type="button" class="listora-submission__gallery-move" data-listora-gallery-move="1" aria-label="' . esc_attr__( 'Move photo later', 'wb-listora' ) . '"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg></button>';
							echo '</span>';
							echo '</div>';
						}
					}
				}
				?>
			</div>
			<button type="button" class="listora-btn listora-btn--secondary listora-submission__add-photos"
				data-wp-on--click="actions.openMediaUpload" data-wp-context='{"uploadTarget":"gallery"}'>
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
				<?php esc_html_e( 'Add Photos', 'wb-listora' ); ?>
			</button>
		</div>
		<input type="hidden" name="gallery" value="<?php echo esc_attr( $is_edit_mode ? $edit_gallery_ids : '' ); ?>" />
	</div>

	<?php
	// A type whose owner deleted its video field does not ask for one. While no type is chosen yet,
	// mountTypeFields() in view.js shows or hides the box for the chosen one.
	$registry    = \WBListora\Core\Listing_Type_Registry::instance();
	$video_types = array();
	foreach ( empty( $listing_type ) ? $registry->get_active() : array_filter( array( $registry->get( $listing_type ) ) ) as $video_type ) {
		if ( $video_type->get_field( 'video' ) ) {
			$video_types[] = $video_type->get_slug();
		}
	}
	if ( $video_types ) :
		?>
	<div class="listora-submission__field" data-listora-video-types="<?php echo esc_attr( implode( ' ', $video_types ) ); ?>">
		<label for="listora-video" class="listora-submission__label"><?php esc_html_e( 'Video URL (optional)', 'wb-listora' ); ?></label>
		<input type="url" id="listora-video" name="video" class="listora-input"
			placeholder="<?php esc_attr_e( 'https://youtube.com/watch?v=...', 'wb-listora' ); ?>"
			value="<?php echo esc_url( $is_edit_mode ? $edit_video : '' ); ?>" />
	</div>
	<?php endif; ?>
</div>
