<?php
/**
 * User Dashboard - Leads tab: messages the member's listings received.
 *
 * Override: yourtheme/wb-listora/blocks/user-dashboard/tab-leads.php
 *
 * @package WBListora
 *
 * @var string    $tab_id      Tab id ('leads').
 * @var array[]   $leads       Leads on this page (Core\Leads::query() rows).
 * @var int       $total       Leads matching the filter.
 * @var int       $page        Current page; $total_pages pages.
 * @var int       $listing_id  Listing filter, 0 for all.
 * @var WP_Post[] $listings    Listings that received leads, for the filter.
 */

defined( 'ABSPATH' ) || exit;
?>
<div role="tabpanel" id="dash-panel-<?php echo esc_attr( $tab_id ); ?>" aria-labelledby="dash-tab-<?php echo esc_attr( $tab_id ); ?>" class="listora-dashboard__panel listora-dashboard__leads" hidden>

	<?php if ( count( $listings ) > 1 ) : ?>
	<form class="listora-dashboard__filters" method="get" action="<?php echo esc_url( wb_listora_get_dashboard_url() ); ?>" role="search">
		<?php wb_listora_url_query_fields( wb_listora_get_dashboard_url() ); ?>
		<input type="hidden" name="tab" value="<?php echo esc_attr( $tab_id ); ?>" />
		<label for="listora-lead-listing" class="listora-sr-only"><?php esc_html_e( 'Listing', 'wb-listora' ); ?></label>
		<select id="listora-lead-listing" name="lead_listing" class="listora-input listora-dashboard__filter-select">
			<option value="0"><?php esc_html_e( 'All listings', 'wb-listora' ); ?></option>
			<?php foreach ( $listings as $listora_lead_listing ) : ?>
			<option value="<?php echo esc_attr( (string) $listora_lead_listing->ID ); ?>" <?php selected( $listing_id, $listora_lead_listing->ID ); ?>><?php echo esc_html( get_the_title( $listora_lead_listing ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="submit" class="listora-btn listora-btn--secondary listora-btn--sm"><?php esc_html_e( 'Apply', 'wb-listora' ); ?></button>
		<?php if ( $listing_id ) : ?>
		<a href="<?php echo esc_url( add_query_arg( 'tab', $tab_id, wb_listora_get_dashboard_url() ) ); ?>" class="listora-btn listora-btn--text listora-btn--sm"><?php esc_html_e( 'Clear', 'wb-listora' ); ?></a>
		<?php endif; ?>
	</form>
	<?php endif; ?>

	<?php if ( empty( $leads ) ) : ?>
		<?php
		wb_listora_render_empty_state(
			array(
				'icon'        => 'message-square',
				'title'       => $listing_id ? __( 'No messages for this listing yet', 'wb-listora' ) : __( 'No messages yet', 'wb-listora' ),
				'description' => __( 'When someone uses the contact form on your listing, their message lands here and in your inbox.', 'wb-listora' ),
				'cta'         => array(
					'label' => __( 'View my listings', 'wb-listora' ),
					'url'   => add_query_arg( 'tab', 'listings', wb_listora_get_dashboard_url() ),
				),
			)
		);
		?>
	<?php else : ?>
	<ul class="listora-dashboard__leads-list">
		<?php
		$listora_rest_nonce = wp_create_nonce( 'wp_rest' );
		foreach ( $leads as $listora_lead_index => $lead ) :
			?>
		<li class="listora-dashboard__lead-row" data-listora-lead="<?php echo esc_attr( (string) $lead['id'] ); ?>">
			<div class="listora-dashboard__lead-main">
				<div class="listora-dashboard__lead-head">
					<h3 class="listora-dashboard__lead-title"><?php echo esc_html( $lead['name'] ); ?></h3>
					<?php if ( '' === $lead['replied_at'] ) : ?>
					<span class="listora-badge listora-badge--warning" data-listora-lead-status><?php esc_html_e( 'Awaiting your reply', 'wb-listora' ); ?></span>
					<?php else : ?>
					<span class="listora-badge listora-badge--success" data-listora-lead-status><?php /* translators: %s: date the reply was sent. */ echo esc_html( sprintf( __( 'Replied %s', 'wb-listora' ), wb_listora_date_label( (string) $lead['replied_at'] ) ) ); ?></span>
					<?php endif; ?>
				</div>
				<a class="listora-dashboard__lead-listing" href="<?php echo esc_url( (string) get_permalink( $lead['listing_id'] ) ); ?>"><?php echo esc_html( $lead['listing_title'] ); ?></a>
				<div class="listora-dashboard__lead-meta">
					<span class="listora-dashboard__lead-date"><?php echo esc_html( wb_listora_date_label( (string) $lead['created_at'], '', wb_listora_datetime_format() ) ); ?></span>
					<?php if ( '' !== $lead['phone'] ) : ?>
					<a class="listora-dashboard__lead-phone" dir="ltr" href="<?php echo esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $lead['phone'] ) ); ?>"><?php echo esc_html( $lead['phone'] ); ?></a>
					<?php endif; ?>
				</div>
				<p class="listora-dashboard__lead-message"><?php echo esc_html( $lead['message'] ); ?></p>

				<div class="listora-dashboard__lead-sent" data-listora-lead-sent <?php echo '' === $lead['reply'] ? 'hidden' : ''; ?>>
					<span class="listora-dashboard__lead-sent-label"><?php echo esc_html( $lead['replied_by'] && get_current_user_id() !== $lead['replied_by'] ? __( 'Reply from the site team', 'wb-listora' ) : __( 'Your reply', 'wb-listora' ) ); ?></span>
					<p class="listora-dashboard__lead-message" data-listora-lead-sent-text><?php echo esc_html( $lead['reply'] ); ?></p>
				</div>

				<?php if ( '' !== $lead['email'] ) : // A deleted account has no address to answer. ?>
				<details class="listora-dashboard__lead-reply" <?php echo '' === $lead['replied_at'] && 0 === $listora_lead_index ? 'open' : ''; ?>>
					<summary class="listora-btn listora-btn--primary listora-btn--sm" data-again-text="<?php esc_attr_e( 'Reply again', 'wb-listora' ); ?>"><?php echo esc_html( '' === $lead['reply'] ? __( 'Reply', 'wb-listora' ) : __( 'Reply again', 'wb-listora' ) ); ?></summary>
					<form class="listora-dashboard__lead-reply-form" data-rest-url="<?php echo esc_url( rest_url( WB_LISTORA_REST_NAMESPACE . '/leads/' . $lead['id'] . '/reply' ) ); ?>" data-rest-nonce="<?php echo esc_attr( $listora_rest_nonce ); ?>" data-sent-text="<?php /* translators: %s: date the reply was sent. */ echo esc_attr( sprintf( __( 'Replied %s', 'wb-listora' ), wb_listora_date_label( time() ) ) ); ?>">
						<label class="listora-dashboard__lead-sent-label" for="listora-lead-reply-<?php echo esc_attr( (string) $lead['id'] ); ?>"><?php esc_html_e( 'Your reply', 'wb-listora' ); ?></label>
						<?php /* translators: %s: visitor name. */ ?>
						<textarea id="listora-lead-reply-<?php echo esc_attr( (string) $lead['id'] ); ?>" name="reply" class="listora-input" rows="5" required maxlength="<?php echo esc_attr( (string) \WBListora\Core\Leads::MAX_REPLY ); ?>" placeholder="<?php echo esc_attr( sprintf( __( 'Write your reply. %s gets it by email.', 'wb-listora' ), $lead['name'] ) ); ?>"></textarea>
						<p class="listora-dashboard__lead-error" role="alert" hidden></p>
						<div class="listora-dashboard__lead-actions">
							<button type="submit" class="listora-btn listora-btn--primary listora-btn--sm"><?php esc_html_e( 'Send reply', 'wb-listora' ); ?></button>
							<a class="listora-btn listora-btn--text listora-btn--sm" href="<?php echo esc_url( 'mailto:' . $lead['email'] . '?subject=' . rawurlencode( sprintf( /* translators: %s: listing title */ __( 'Re: %s', 'wb-listora' ), $lead['listing_title'] ) ) ); ?>"><?php esc_html_e( 'Or reply from your own email', 'wb-listora' ); ?></a>
						</div>
						<?php /* translators: %s: visitor name. */ ?>
						<p class="listora-dashboard__lead-note"><?php echo esc_html( sprintf( __( 'Their answer comes straight to your email, so %s will see your email address.', 'wb-listora' ), $lead['name'] ) ); ?></p>
					</form>
				</details>
				<?php endif; ?>
			</div>
		</li>
		<?php endforeach; ?>
	</ul>
		<?php
		wb_listora_render_pagination(
			array(
				'tab'         => $tab_id,
				'page_arg'    => 'leads_page',
				'page'        => $page,
				'total_pages' => $total_pages,
				'total'       => $total,
				'label'       => __( 'Leads pages', 'wb-listora' ),
				'args'        => $listing_id ? array( 'lead_listing' => (string) $listing_id ) : array(),
			)
		);
		?>
	<?php endif; ?>
</div>
