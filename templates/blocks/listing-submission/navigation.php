<?php
/**
 * Listing Submission — Navigation buttons (back / save draft / continue / submit).
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-submission/navigation.php
 *
 * @package WBListora
 *
 * @var bool $is_edit_mode Whether we are editing an existing listing.
 * @var bool $can_save_draft Whether the listing is new or still a draft.
 * @var array $view_data   Full view data array (all variables).
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="listora-submission__nav">
	<button type="button" class="listora-btn listora-btn--secondary listora-submission__back is-hidden" data-wp-on--click="actions.prevSubmissionStep" hidden>
		<?php echo \WBListora\Core\Lucide_Icons::render( 'arrow-left', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
		<?php esc_html_e( 'Back', 'wb-listora' ); ?>
	</button>

	<div class="listora-submission__nav-right">
		<?php if ( $can_save_draft ?? true ) : ?>
		<button type="button" class="listora-btn listora-btn--text listora-submission__save-draft" data-wp-on--click="actions.saveDraft">
			<?php esc_html_e( 'Save Draft', 'wb-listora' ); ?>
		</button>

		<span class="listora-submission__autosave" aria-live="polite"></span>
		<?php endif; ?>

		<button type="button" class="listora-btn listora-btn--primary listora-submission__next" data-wp-on--click="actions.nextSubmissionStep">
			<?php esc_html_e( 'Continue', 'wb-listora' ); ?>
			<?php echo \WBListora\Core\Lucide_Icons::render( 'arrow-right', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
		</button>

		<button type="submit" class="listora-btn listora-btn--primary listora-submission__submit-btn is-hidden" hidden>
			<?php echo \WBListora\Core\Lucide_Icons::render( 'check', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
			<?php
			$listora_edit_status = $is_edit_mode ? get_post_status( (int) ( $edit_listing_id ?? 0 ) ) : 'draft';
			// A saved draft is still being submitted, and a rejected listing goes back to review.
			if ( 'listora_rejected' === $listora_edit_status && ! current_user_can( 'edit_others_listora_listings' ) ) {
				esc_html_e( 'Submit for Review', 'wb-listora' );
			} elseif ( 'draft' !== $listora_edit_status ) {
				esc_html_e( 'Update Listing', 'wb-listora' );
			} else {
				esc_html_e( 'Submit Listing', 'wb-listora' );
			}
			?>
		</button>
	</div>
</div>
