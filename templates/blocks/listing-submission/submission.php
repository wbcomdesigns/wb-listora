<?php
/**
 * Listing Submission — Main wrapper template.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-submission/submission.php
 *
 * @package WBListora
 *
 * @var string $wrapper_attrs      Block wrapper attributes string.
 * @var string $block_css          Rendered Block_CSS output.
 * @var array  $steps              Step definitions array.
 * @var int    $total_steps        Total number of steps.
 * @var string $listing_type       Pre-selected listing type slug (empty if dynamic).
 * @var bool   $show_type_step     Whether to show the type selection step.
 * @var bool   $show_terms         Whether to show terms checkbox.
 * @var bool   $is_edit_mode       Whether we are editing an existing listing.
 * @var int    $edit_listing_id    Listing ID being edited (0 if creating).
 * @var bool   $is_guest           Whether the current user is a guest.
 * @var bool   $guest_submission_enabled Whether guest submission is enabled.
 * @var array  $types              Submission-enabled listing type objects (filtered in render.php).
 * @var object $registry           Listing_Type_Registry instance.
 * @var array  $type_categories    Categories for the pre-selected type.
 * @var array  $prefill_meta       Existing meta values for edit mode pre-fill.
 * @var object|null $edit_listing_data  The listing post object in edit mode.
 * @var int    $edit_category_id   Category ID in edit mode.
 * @var string $edit_tags_string   Comma-separated tags in edit mode.
 * @var int    $edit_thumbnail_id  Featured image ID in edit mode.
 * @var string $edit_gallery_ids   Comma-separated gallery IDs in edit mode.
 * @var string $edit_video         Video URL in edit mode.
 * @var array  $view_data          Full view data array (all variables).
 */

defined( 'ABSPATH' ) || exit;
?>

<?php echo $block_css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block_CSS::render builds the style tag and strips '<' from it. ?>
<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() escapes its output. ?>>

	<?php $listora_reject_reason = $is_edit_mode && $edit_listing_data instanceof \WP_Post ? \WBListora\Workflow\Status_Manager::rejection_reason( $edit_listing_data ) : ''; ?>
	<?php if ( '' !== $listora_reject_reason ) : ?>
	<p class="listora-submission__reason" role="note">
		<strong><?php esc_html_e( 'This listing needs changes:', 'wb-listora' ); ?></strong>
		<?php echo esc_html( $listora_reject_reason ); ?>
	</p>
	<?php endif; ?>

	<?php $listora_reject_note = $is_edit_mode && $edit_listing_data instanceof \WP_Post ? \WBListora\Workflow\Status_Manager::rejection_note( (int) $edit_listing_data->ID ) : ''; ?>
	<?php if ( '' !== $listora_reject_note ) : ?>
	<p class="listora-submission__reason" role="note"><?php echo esc_html( $listora_reject_note ); ?></p>
	<?php endif; ?>

	<?php wb_listora_get_template( 'blocks/listing-submission/stepper.php', $view_data ); ?>

	<?php
	/*
	 * `novalidate`: the block validates every required field itself (per step
	 * in the wizard, every step on submit) and shows its own messages. Left to
	 * the browser, an unpicked required radio group (the Pro plan step) blocked
	 * the submit before the handler ran, with its bubble anchored on an
	 * invisible 0x0 radio - "Update Listing" simply did nothing (card
	 * 10337191976).
	 */
	?>
	<form class="listora-submission__form" novalidate data-wp-on--submit="actions.handleSubmission">

		<?php wp_nonce_field( 'listora_submit_listing', 'listora_nonce' ); ?>
		<input type="hidden" name="listing_type" value="<?php echo esc_attr( $listing_type ); ?>" />
		<?php if ( $is_edit_mode ) : ?>
		<input type="hidden" name="listing_id" value="<?php echo esc_attr( $edit_listing_id ); ?>" />
		<?php endif; ?>

		<?php // Honeypot anti-spam field. ?>
		<?php // Off screen for people, absent for assistive tech: the input carries aria-hidden itself, not only its wrapper. ?>
		<div class="listora-honeypot" aria-hidden="true">
			<input type="text" name="listora_hp_field" value="" tabindex="-1" autocomplete="off" aria-hidden="true" />
		</div>

		<?php wb_listora_get_template( 'blocks/listing-submission/step-type.php', $view_data ); ?>

		<?php wb_listora_get_template( 'blocks/listing-submission/step-basic.php', $view_data ); ?>

		<?php wb_listora_get_template( 'blocks/listing-submission/step-details.php', $view_data ); ?>

		<?php wb_listora_get_template( 'blocks/listing-submission/step-media.php', $view_data ); ?>

		<?php
		/**
		 * Fires inside the submission form after the Media step, before the Preview step.
		 *
		 * Pro (and other extensions) can hook here to inject additional steps such as
		 * plan / pricing selection. Each hooked callback receives the pre-selected
		 * listing type string (empty when type is chosen dynamically in the form).
		 *
		 * @since 1.0.0
		 * @since 1.4.0 Added `$is_single_form`. A hooked step MUST NOT emit the
		 *              `hidden` attribute when this is true — single-form shows
		 *              every step at once. Free's own steps stopped relying on a
		 *              CSS override for this; an extension's step needs the same
		 *              information to do the same, so it is passed here.
		 *              Existing one-argument listeners are unaffected.
		 * @since 1.8.0 Added `$edit_listing_id`. Editing a live listing needs
		 *              no plan, so Pro renders no Plan step for it.
		 *
		 * @param string $listing_type    The pre-configured listing type slug, or empty string.
		 * @param bool   $is_single_form  Whether the form renders every step on one page.
		 * @param int    $edit_listing_id Listing being edited, 0 for a new one.
		 */
		do_action( 'wb_listora_submission_plan_step', $listing_type, ! empty( $view_data['is_single_form'] ), (int) ( $view_data['edit_listing_id'] ?? 0 ) );
		?>

		<?php wb_listora_get_template( 'blocks/listing-submission/step-preview.php', $view_data ); ?>

		<?php wb_listora_get_template( 'blocks/listing-submission/navigation.php', $view_data ); ?>

	</form>

	<?php // ─── Success Message ─── ?>
	<?php // Lives OUTSIDE the form: handleSubmission() hides the form on success, ?>
	<?php // so the success card must be a sibling to remain visible. ?>
	<div class="listora-submission__success" hidden>
		<svg class="listora-submission__success-icon" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
			<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>
		</svg>
		<?php if ( $is_edit_mode ) : ?>
		<h2 data-listora-submitted-title="<?php esc_attr_e( 'Listing Submitted!', 'wb-listora' ); ?>"><?php esc_html_e( 'Listing Updated!', 'wb-listora' ); ?></h2>
		<p><?php esc_html_e( 'Your listing has been updated successfully.', 'wb-listora' ); ?></p>
		<div class="listora-submission__success-actions">
			<a href="<?php echo esc_url( wb_listora_get_dashboard_url() ); ?>" class="listora-btn listora-btn--primary">
				<?php esc_html_e( 'Go to Dashboard', 'wb-listora' ); ?>
			</a>
			<a href="<?php echo esc_url( get_permalink( $edit_listing_id ) ); ?>" class="listora-btn listora-btn--secondary">
				<?php esc_html_e( 'View Listing', 'wb-listora' ); ?>
			</a>
		</div>
		<?php else : ?>
		<h2><?php esc_html_e( 'Listing Submitted!', 'wb-listora' ); ?></h2>
		<p><?php esc_html_e( 'Your listing has been submitted and is pending review. We\'ll notify you once it\'s approved.', 'wb-listora' ); ?></p>
		<div class="listora-submission__success-actions">
			<a href="<?php echo esc_url( wb_listora_get_dashboard_url() ); ?>" class="listora-btn listora-btn--primary">
				<?php esc_html_e( 'Go to Dashboard', 'wb-listora' ); ?>
			</a>
			<a href="<?php echo esc_url( get_permalink() ); ?>" class="listora-btn listora-btn--secondary">
				<?php esc_html_e( 'Add Another Listing', 'wb-listora' ); ?>
			</a>
		</div>
		<?php endif; ?>
	</div>

	<?php // ─── Error Message ─── ?>
	<div class="listora-submission__error" role="alert" hidden>
		<p></p>
	</div>

	<?php
	// Duplicate-review step lives OUTSIDE the form so its inputs (the inline
	// confirm + explanation fields rendered in this template) are not posted
	// alongside the main submission. view.js reads their values, copies them
	// into hidden inputs on the form, then re-submits.
	wb_listora_get_template( 'blocks/listing-submission/step-duplicate-review.php', $view_data );
	?>
</div>
