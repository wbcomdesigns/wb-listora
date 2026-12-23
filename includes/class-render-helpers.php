<?php
/**
 * Frontend render helpers for canonical primitive markup.
 *
 * These functions emit canonical primitive HTML so blocks don't have to
 * remember the exact ARIA wiring or class names. Every block that needs
 * an empty state or a tabs widget calls one of these helpers instead of
 * inlining the markup.
 *
 * @package WBListora
 *
 * @since 1.0.5
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * What a member reads when credits cannot be bought. The dashboard Credits
 * tab and the Buy Credits page both print this, so they cannot disagree.
 *
 * @param string $state Monetization state.
 * @return array{title: string, description: string}
 */
function wb_listora_credits_unavailable_text( string $state ): array {
	if ( 'needs_gateway' === $state ) {
		return array(
			'title'       => __( 'Checkout is unavailable right now', 'wb-listora' ),
			'description' => __( 'Credits cannot be purchased at the moment. Please try again later.', 'wb-listora' ),
		);
	}
	if ( 'no_packs' === $state || 'ready' === $state ) {
		return array(
			'title'       => __( 'Credits are not on sale yet', 'wb-listora' ),
			'description' => __( 'This site has not put any credit packs on sale. Check back soon.', 'wb-listora' ),
		);
	}
	return array(
		'title'       => __( 'Credits are not available', 'wb-listora' ),
		'description' => __( 'This site does not sell credits.', 'wb-listora' ),
	);
}

if ( ! function_exists( 'wb_listora_render_empty_state' ) ) {
	/**
	 * Render the shared empty-state card (used when a block has no results).
	 *
	 * @param array{
	 *     icon?:        string,   // Lucide icon name
	 *     title?:       string,   // Heading text
	 *     description?: string,   // Supporting paragraph
	 *     cta?: array{label: string, url: string, class?: string, variant?: string}, secondary_cta?: array{label: string, url: string},
	 *     actions?: callable,           // Echoes escaped buttons instead of cta/secondary_cta
	 *     class?: string, attrs?: string, // Extra classes; extra escaped attributes (role, data-wp-*)
	 *     wrapper_attributes?: string,  // Escaped block wrapper attributes; replaces class
	 *     heading?: string,             // 'h1', 'h2' or 'h3' (default) - h1 when the card is the page's only content
	 * } $args Empty-state configuration.
	 * @return void
	 */
	function wb_listora_render_empty_state( array $args ): void {
		$icon          = (string) ( $args['icon'] ?? '' );
		$title         = (string) ( $args['title'] ?? __( 'No results found', 'wb-listora' ) );
		$description   = (string) ( $args['description'] ?? '' );
		$cta           = isset( $args['cta'] ) && is_array( $args['cta'] ) ? $args['cta'] : null;
		$secondary_cta = isset( $args['secondary_cta'] ) && is_array( $args['secondary_cta'] ) ? $args['secondary_cta'] : null;
		$extra_class   = (string) ( $args['class'] ?? '' );
		$actions       = $args['actions'] ?? null;
		$heading       = in_array( $args['heading'] ?? '', array( 'h1', 'h2', 'h3' ), true ) ? $args['heading'] : 'h3';

		$wrapper = isset( $args['wrapper_attributes'] )
			? (string) $args['wrapper_attributes']
			: 'class="' . esc_attr( trim( 'listora-card listora-card--empty ' . $extra_class ) ) . '"';
		$wrapper = trim( $wrapper . ' ' . (string) ( $args['attrs'] ?? '' ) );
		?>
		<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from esc_attr() or passed in pre-escaped, as documented. ?>>
			<div class="listora-empty">
				<?php if ( '' !== $icon && class_exists( '\WBListora\Core\Lucide_Icons' ) ) : ?>
					<div class="listora-empty__icon" aria-hidden="true">
						<?php
						// Lucide_Icons::render returns inline SVG; safe to echo.
						echo \WBListora\Core\Lucide_Icons::render( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render returns a fixed SVG from a whitelist.
						?>
					</div>
				<?php endif; ?>

				<<?php echo tag_escape( $heading ); ?> class="listora-empty__title"><?php echo esc_html( $title ); ?></<?php echo tag_escape( $heading ); ?>>

				<?php if ( '' !== $description ) : ?>
					<p class="listora-empty__desc"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>

				<?php if ( is_callable( $actions ) ) : ?>
					<div class="listora-empty__actions">
						<?php $actions(); ?>
					</div>
				<?php elseif ( null !== $cta || null !== $secondary_cta ) : ?>
					<div class="listora-empty__actions">
						<?php
						if ( null !== $cta ) :
							$cta_class = trim( 'listora-btn listora-btn--' . ( 'secondary' === ( $cta['variant'] ?? '' ) ? 'secondary' : 'primary' ) . ' ' . (string) ( $cta['class'] ?? '' ) );
							?>
							<a class="<?php echo esc_attr( $cta_class ); ?>"
								href="<?php echo esc_url( (string) ( $cta['url'] ?? '' ) ); ?>">
								<?php echo esc_html( (string) ( $cta['label'] ?? '' ) ); ?>
							</a>
						<?php endif; ?>

						<?php if ( null !== $secondary_cta ) : ?>
							<a class="listora-btn wp-element-button listora-btn--ghost"
								href="<?php echo esc_url( (string) ( $secondary_cta['url'] ?? '' ) ); ?>">
								<?php echo esc_html( (string) ( $secondary_cta['label'] ?? '' ) ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}

/**
 * Render the one "log in to continue" card every guest-gated block shows.
 *
 * Built on the empty-state card: a user icon, the title as the page's h1 (the card is the
 * page's only content), one sentence, Log In, and Create Account while registration is open.
 *
 * @since 2.1.4
 *
 * @param array{
 *     title:               string, // What the visitor came to do, e.g. "Add Your Listing"
 *     description:         string, // One sentence
 *     return_url?:         string, // Where login returns to (default: this page)
 * } $args Prompt configuration.
 * @return void
 */
function wb_listora_render_login_prompt( array $args ): void {
	$return_url   = (string) ( $args['return_url'] ?? get_permalink() );
	$register_url = get_option( 'users_can_register' ) ? wp_registration_url() : '';

	/**
	 * Filters the Create Account link on the guest login prompt. Return '' to hide it, or a
	 * URL to show one when core registration is off (an invite or membership signup page).
	 *
	 * @since 1.0.5 Add Listing only; every login prompt since 2.1.4.
	 *
	 * @param string $register_url Registration URL, '' while registration is closed.
	 * @param string $return_url   Page the visitor returns to after logging in.
	 */
	$register_url = (string) apply_filters( 'wb_listora_submission_register_url', $register_url, $return_url );

	$prompt = array(
		'icon'        => 'user',
		'heading'     => 'h1',
		'title'       => (string) ( $args['title'] ?? '' ),
		'description' => (string) ( $args['description'] ?? '' ),
		'class'       => 'listora-login-prompt',
		'cta'         => array(
			'label' => __( 'Log In', 'wb-listora' ),
			'url'   => wp_login_url( $return_url ),
		),
	);
	if ( '' !== $register_url ) {
		$prompt['secondary_cta'] = array(
			'label' => __( 'Create Account', 'wb-listora' ),
			'url'   => $register_url,
		);
	}
	wb_listora_render_empty_state( $prompt );
}

if ( ! function_exists( 'wb_listora_render_tabs' ) ) {
	/**
	 * Render a .listora-tabs widget with full WAI-ARIA tab wiring.
	 *
	 * @param array{
	 *     tabs:  array<string, array{label: string, count?: int, disabled?: bool}>, // count = badge
	 *     active:        string,     // Key of the initially-active tab
	 *     panels?:       array<string, string>,   // Pre-rendered panel HTML, keyed by tab key
	 *     variant?:      string,     // '' (default) | 'pill' | 'vertical'
	 *     id_prefix?:    string,     // For unique IDs when multiple tab widgets on a page
	 *     class?:        string,     // Extra wrapper classes
	 *     orientation?:  string,     // 'horizontal' (default) | 'vertical'
	 * } $args Tabs configuration.
	 * @return void
	 */
	function wb_listora_render_tabs( array $args ): void {
		$tabs        = (array) ( $args['tabs'] ?? array() );
		$active      = (string) ( $args['active'] ?? '' );
		$panels      = (array) ( $args['panels'] ?? array() );
		$variant     = (string) ( $args['variant'] ?? '' );
		$id_prefix   = (string) ( $args['id_prefix'] ?? wp_unique_id( 'listora-tabs-' ) );
		$extra_class = (string) ( $args['class'] ?? '' );
		$orientation = (string) ( $args['orientation'] ?? 'horizontal' );

		if ( empty( $tabs ) ) {
			return;
		}

		// Default active to the first tab key when not specified or invalid.
		if ( '' === $active || ! isset( $tabs[ $active ] ) ) {
			$active = (string) array_key_first( $tabs );
		}

		$wrap_class = trim(
			'listora-tabs'
			. ( '' !== $variant ? ' listora-tabs--' . $variant : '' )
			. ' ' . $extra_class
		);
		?>
		<div class="<?php echo esc_attr( $wrap_class ); ?>">
			<div class="listora-tabs__list" role="tablist" aria-orientation="<?php echo esc_attr( $orientation ); ?>">
				<?php
				foreach ( $tabs as $key => $tab ) :
					$is_active   = ( $key === $active );
					$is_disabled = ! empty( $tab['disabled'] );
					$tab_id      = $id_prefix . '-tab-' . sanitize_html_class( $key );
					$panel_id    = $id_prefix . '-panel-' . sanitize_html_class( $key );
					?>
					<button class="listora-tabs__tab wp-element-button"
							type="button"
							role="tab"
							id="<?php echo esc_attr( $tab_id ); ?>"
							aria-selected="<?php echo $is_active ? 'true' : 'false'; ?>"
							aria-controls="<?php echo esc_attr( $panel_id ); ?>"
							tabindex="<?php echo $is_active ? '0' : '-1'; ?>"
							<?php disabled( $is_disabled ); ?>
							data-tab-key="<?php echo esc_attr( $key ); ?>">
						<span class="listora-tabs__tab-label"><?php echo esc_html( (string) ( $tab['label'] ?? $key ) ); ?></span>
						<?php if ( isset( $tab['count'] ) && (int) $tab['count'] > 0 ) : ?>
							<span class="listora-tabs__count"><?php echo esc_html( (string) (int) $tab['count'] ); ?></span>
						<?php endif; ?>
					</button>
				<?php endforeach; ?>
			</div>

			<?php if ( ! empty( $panels ) ) : ?>
				<div class="listora-tabs__panels">
					<?php
					foreach ( $tabs as $key => $tab ) :
						$is_active  = ( $key === $active );
						$tab_id     = $id_prefix . '-tab-' . sanitize_html_class( $key );
						$panel_id   = $id_prefix . '-panel-' . sanitize_html_class( $key );
						$panel_html = isset( $panels[ $key ] ) ? (string) $panels[ $key ] : '';
						?>
						<div class="listora-tabs__panel"
							role="tabpanel"
							id="<?php echo esc_attr( $panel_id ); ?>"
							aria-labelledby="<?php echo esc_attr( $tab_id ); ?>"
							<?php echo $is_active ? '' : 'hidden'; ?>>
							<?php
							// Caller is responsible for escaping inside panel HTML.
							echo $panel_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- panel HTML is built and escaped by the caller.
							?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}

/**
 * Print a read-only five-star rating.
 *
 * One markup for every rating Listora shows, so the label screen readers
 * hear and the star shape cannot drift. Whole stars: the rating is rounded.
 *
 * @since 1.9.1
 *
 * @param float|int $rating Rating out of 5.
 * @param int       $size   Star size in pixels.
 * @param string    $class  Extra classes for the wrapper.
 * @return void
 */
function wb_listora_render_stars( $rating, int $size = 14, string $class = '' ): void {
	$filled = (int) round( max( 0, min( 5, (float) $rating ) ) );
	/* translators: %s: average rating, out of 5. */
	$label = sprintf( __( 'Rated %s out of 5', 'wb-listora' ), number_format_i18n( (float) $rating, 0.0 === fmod( (float) $rating, 1.0 ) ? 0 : 1 ) );

	echo '<span class="' . esc_attr( trim( 'listora-rating ' . $class ) ) . '" role="img" aria-label="' . esc_attr( $label ) . '">';
	for ( $s = 1; $s <= 5; $s++ ) {
		echo '<svg class="listora-rating__star' . ( $s > $filled ? ' listora-rating__star--empty' : '' ) . '" viewBox="0 0 24 24" width="' . (int) $size . '" height="' . (int) $size . '" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>';
	}
	echo '</span>';
}

if ( ! function_exists( 'wb_listora_render_admin_header' ) ) {
	/**
	 * Print the page header every Listora admin screen opens with.
	 *
	 * One shared `.listora-page-header` block, so Free and Pro screens cannot
	 * drift. The Lucide icon is decorative (`listora-icon--sm`, `aria-hidden`).
	 * Ends with WordPress's `wp-header-end` marker, so admin notices sit below
	 * the header instead of inside the h1. Callers do not print their own.
	 *
	 * @param array{title: string, icon?: string, description?: string, actions?: callable} $args
	 *     `title` (required, nothing prints when empty), `icon` (Lucide name),
	 *     `description` (optional line under the title), `actions` (optional
	 *     callback that echoes already-escaped action buttons).
	 *     Pass `header_end` false on a core screen that prints its own `wp-header-end` marker.
	 * @return void
	 */
	function wb_listora_render_admin_header( array $args ): void {
		$title       = (string) ( $args['title'] ?? '' );
		$icon        = (string) ( $args['icon'] ?? '' );
		$description = (string) ( $args['description'] ?? '' );
		$actions     = $args['actions'] ?? null;

		if ( '' === $title ) {
			return;
		}
		?>
		<div class="listora-page-header">
			<div class="listora-page-header__left">
				<h1 class="listora-page-header__title"><i data-lucide="<?php echo esc_attr( $icon ); ?>" class="listora-icon--sm" aria-hidden="true"></i> <?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $description ) : ?>
					<p class="listora-page-header__desc"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( is_callable( $actions ) ) : ?>
				<div class="listora-page-header__actions">
					<?php $actions(); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php if ( $args['header_end'] ?? true ) : ?>
		<hr class="wp-header-end">
		<?php endif; ?>
		<?php
	}
}

/**
 * Print the empty state of a wp-admin screen or table.
 *
 * The admin counterpart of wb_listora_render_empty_state(): a compact block
 * that sits inside a table or card, with the Lucide icon wp-admin loads.
 *
 * @since 1.9.1
 *
 * @param array{title: string, icon?: string, description?: string, action?: array{label: string, url: string, button?: bool}, compact?: bool} $args
 *     `action` prints a link, or a primary button when `button` is true.
 * @return void
 */
function wb_listora_render_admin_empty_state( array $args ): void {
	$action = isset( $args['action'] ) && is_array( $args['action'] ) ? $args['action'] : null;
	echo '<div class="listora-empty-state' . ( empty( $args['compact'] ) ? '' : ' listora-empty-state--compact' ) . '">';
	echo '<div class="listora-empty-state__icon" aria-hidden="true"><i data-lucide="' . esc_attr( (string) ( $args['icon'] ?? 'inbox' ) ) . '"></i></div>';
	echo '<p class="listora-empty-state__title">' . esc_html( (string) ( $args['title'] ?? '' ) ) . '</p>';
	if ( ! empty( $args['description'] ) ) {
		echo '<p class="listora-empty-state__desc">' . esc_html( (string) $args['description'] ) . '</p>';
	}
	if ( $action ) {
		$class = empty( $action['button'] ) ? '' : ' class="listora-btn listora-btn--primary"';
		echo '<p class="listora-empty-state__desc"><a' . $class . ' href="' . esc_url( (string) $action['url'] ) . '">' . esc_html( (string) $action['label'] ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class is a fixed literal.
	}
	echo '</div>';
}

if ( ! function_exists( 'wb_listora_render_settings_card_open' ) ) {
	/**
	 * Render the opening + heading of a settings card (Pass 3 F6 — Jetonomy Pattern A).
	 *
	 * Caller emits the form-table or content body and then closes with
	 * `</div>` (one closing tag — the helper opens `<div class="listora-settings-card">`
	 * + the head block, but does not auto-close so caller controls the body).
	 *
	 * @param array{
	 *     title:        string,
	 *     description?: string,
	 *     class?:       string,        // Extra modifier classes (e.g. '--auto')
	 * } $args Card configuration.
	 *
	 * @return void
	 */
	function wb_listora_render_settings_card_open( array $args ): void {
		$title       = (string) ( $args['title'] ?? '' );
		$description = (string) ( $args['description'] ?? '' );
		$class       = (string) ( $args['class'] ?? '' );

		$classes = trim( 'listora-settings-card ' . $class );
		?>
		<div class="<?php echo esc_attr( $classes ); ?>">
			<?php if ( '' !== $title || '' !== $description ) : ?>
				<div class="listora-settings-card__head">
					<?php if ( '' !== $title ) : ?>
						<p class="listora-settings-card__title"><?php echo esc_html( $title ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $description ) : ?>
						<p class="listora-settings-card__desc"><?php echo esc_html( $description ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		<?php
	}
}

if ( ! function_exists( 'wb_listora_render_settings_card_close' ) ) {
	/**
	 * Close a settings card opened by `wb_listora_render_settings_card_open()`.
	 *
	 * @return void
	 */
	function wb_listora_render_settings_card_close(): void {
		?>
		</div>
		<?php
	}
}

if ( ! function_exists( 'wb_listora_render_pagination' ) ) {
	/**
	 * Render the shared server-rendered pager (works without JS). Dashboard tabs pass `tab`, other screens `base_url`.
	 *
	 * @param array{
	 *     tab?:       string,  // Dashboard tab slug, becomes ?tab=
	 *     base_url?:  string,  // Page the links point at (default: the member dashboard)
	 *     class?:     string,  // Extra class on the <nav>
	 *     page_arg:   string,  // Query arg carrying the page
	 *     page:       int,     // Current page (1-based)
	 *     total_pages:int,     // Nothing renders below 2
	 *     label:      string,  // Accessible name for the <nav>
	 *     args?:      array<string, string>, // Extra query args every link keeps
	 *     total?:     int,     // Total items, shown beside the page count
	 * } $args Pager configuration.
	 */
	function wb_listora_render_pagination( array $args ): void {
		$tab         = (string) ( $args['tab'] ?? '' );
		$page_arg    = (string) ( $args['page_arg'] ?? '' );
		$page        = max( 1, (int) ( $args['page'] ?? 1 ) );
		$total_pages = (int) ( $args['total_pages'] ?? 0 );
		$label       = (string) ( $args['label'] ?? __( 'Pagination', 'wb-listora' ) );
		$total_items = (int) ( $args['total'] ?? 0 );

		// A single page needs no controls — and an empty tab must not sprout a
		// pager that goes nowhere.
		if ( $total_pages < 2 || '' === $page_arg ) {
			return;
		}

		$base     = isset( $args['base_url'] ) ? remove_query_arg( $page_arg, (string) $args['base_url'] ) : wb_listora_get_dashboard_url();
		$base     = $tab ? add_query_arg( 'tab', $tab, $base ) : $base;
		$base     = ! empty( $args['args'] ) && is_array( $args['args'] ) ? add_query_arg( array_map( 'rawurlencode', $args['args'] ), $base ) : $base;
		$has_prev = $page > 1;
		$has_next = $page < $total_pages;
		$prev_url = add_query_arg( $page_arg, max( 1, $page - 1 ), $base );
		$next_url = add_query_arg( $page_arg, min( $total_pages, $page + 1 ), $base );

		// Numbered links: first, last, and two either side of the current page,
		// with an ellipsis over each gap.
		$numbers = array( 1, $total_pages );
		for ( $n = max( 1, $page - 2 ); $n <= min( $total_pages, $page + 2 ); $n++ ) {
			$numbers[] = $n;
		}
		$numbers = array_unique( $numbers );
		sort( $numbers );
		?>
		<nav class="<?php echo esc_attr( trim( 'listora-pagination ' . ( isset( $args['base_url'] ) ? '' : 'listora-dashboard__pagination ' ) . ( $args['class'] ?? '' ) ) ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
			<?php if ( $has_prev ) : ?>
			<a href="<?php echo esc_url( $prev_url ); ?>" class="listora-btn listora-btn--icon listora-pagination__prev" rel="prev" aria-label="<?php esc_attr_e( 'Previous page', 'wb-listora' ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg></a>
			<?php else : ?>
			<button type="button" disabled class="listora-btn listora-btn--icon listora-pagination__prev" aria-label="<?php esc_attr_e( 'Previous page', 'wb-listora' ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg></button>
			<?php endif; ?>

			<span class="listora-pagination__pages">
				<?php
				$previous_number = 0;
				foreach ( $numbers as $n ) :
					if ( $previous_number && $n - $previous_number > 1 ) :
						?>
				<span class="listora-pagination__gap" aria-hidden="true">&hellip;</span>
						<?php
					endif;
					$previous_number = $n;
					if ( $n === $page ) :
						?>
				<span class="listora-pagination__page is-current" aria-current="page"><?php echo esc_html( number_format_i18n( $n ) ); ?></span>
					<?php else : ?>
				<a href="<?php echo esc_url( add_query_arg( $page_arg, $n, $base ) ); ?>" class="listora-pagination__page<?php echo abs( $n - $page ) > 1 ? ' is-far' : ''; ?>"
					aria-label="<?php echo esc_attr( sprintf( /* translators: %s: page number */ __( 'Page %s', 'wb-listora' ), number_format_i18n( $n ) ) ); ?>"><?php echo esc_html( number_format_i18n( $n ) ); ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</span>

			<span class="listora-pagination__status" aria-live="polite">
				<?php
				if ( $total_items > 0 ) {
					printf(
						/* translators: 1: current page number, 2: total page count, 3: total item count */
						esc_html( _n( 'Page %1$s of %2$s (%3$s item)', 'Page %1$s of %2$s (%3$s items)', (int) $total_items, 'wb-listora' ) ),
						esc_html( number_format_i18n( $page ) ),
						esc_html( number_format_i18n( $total_pages ) ),
						esc_html( number_format_i18n( $total_items ) )
					);
				} else {
					printf(
						/* translators: 1: current page number, 2: total page count */
						esc_html__( 'Page %1$s of %2$s', 'wb-listora' ),
						esc_html( number_format_i18n( $page ) ),
						esc_html( number_format_i18n( $total_pages ) )
					);
				}
				?>
			</span>

			<?php if ( $has_next ) : ?>
			<a href="<?php echo esc_url( $next_url ); ?>" class="listora-btn listora-btn--icon listora-pagination__next" rel="next" aria-label="<?php esc_attr_e( 'Next page', 'wb-listora' ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"></path></svg></a>
			<?php else : ?>
			<button type="button" disabled class="listora-btn listora-btn--icon listora-pagination__next" aria-label="<?php esc_attr_e( 'Next page', 'wb-listora' ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"></path></svg></button>
			<?php endif; ?>
		</nav>
		<?php
	}
}

/**
 * A listing's description as plain text for the frontend form's textarea.
 *
 * Content written in the block editor is stored with block comments and
 * paragraph tags, which a plain textarea would show (and then save back) as
 * raw markup. Paragraphs become blank-line breaks, everything else is dropped.
 *
 * @since 2.1.0
 *
 * @param string $content Stored post content.
 * @return string
 */
function wb_listora_description_for_textarea( string $content ): string {
	$content = preg_replace( '/<!--\s*\/?wp:.*?-->/s', '', $content );
	$content = preg_replace( '/<\/(p|h[1-6]|li|blockquote)>|<br\s*\/?>/i', "\n\n", (string) $content );

	return trim( preg_replace( "/\n{3,}/", "\n\n", wb_listora_decode_text( wp_strip_all_tags( (string) $content ) ) ) );
}

/**
 * Id suffix for the listing detail block's tab and panel ids.
 *
 * The first block on a page keeps the plain ids (deep links such as #reviews
 * rely on them); a second one gets -2, a third -3, so no id repeats.
 *
 * @since 2.1.0
 *
 * @return string
 */
function wb_listora_detail_id_suffix(): string {
	static $count = 0;
	++$count;

	return 1 === $count ? '' : '-' . $count;
}

/**
 * Removed in 2.1.2: guests are sent to the site's login page (`wb_listora_login_url()`).
 *
 * Kept so a theme or mu-plugin that still calls it does not fatal.
 *
 * @since 2.1.0
 * @deprecated 2.1.2 Use wb_listora_login_url().
 *
 * @param int    $listing_id Unused.
 * @param string $return_url Unused.
 * @return void
 */
function wb_listora_render_login_modal( int $listing_id = 0, string $return_url = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- kept for signature compatibility.
	_deprecated_function( __FUNCTION__, '2.1.2', 'wb_listora_login_url()' );
}

/**
 * The listing grid's result count: "Showing 1-10 of 24 listings", or "0 results".
 *
 * One sentence so the noun follows the total in every language; the grid's
 * interactivity state (gridCountText) and the store getter of the same name
 * print the same strings.
 *
 * @since 2.1.4
 *
 * @param int $from  First listing on the page.
 * @param int $to    Last listing on the page.
 * @param int $total Matching listings.
 * @return string Plain text.
 */
function wb_listora_grid_count_text( int $from, int $to, int $total ): string {
	if ( $total > 0 ) {
		/* translators: 1: first result number, 2: last result number, 3: total results */
		$text = sprintf( _n( 'Showing %1$s&ndash;%2$s of %3$s listing', 'Showing %1$s&ndash;%2$s of %3$s listings', $total, 'wb-listora' ), number_format_i18n( $from ), number_format_i18n( $to ), number_format_i18n( $total ) );
	} else {
		/* translators: %s: number of results */
		$text = sprintf( _n( '%s result', '%s results', $total, 'wb-listora' ), number_format_i18n( $total ) );
	}
	return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ); // decode-ok: translated text with numbers; printed with esc_html() and data-wp-text.
}
