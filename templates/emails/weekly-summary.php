<?php
/**
 * Email template: weekly summary for a listing owner.
 *
 * Variables available:
 *   $owner_name      (string) Owner's display name.
 *   $listing_title   (string) Listing title when the owner has one listing, else ''.
 *   $listing_count   (int)    Published listings summarised.
 *   $period_label    (string) "Nov 24 to Nov 30, 2026".
 *   $views, $clicks, $leads (int[]) [this week, last week].
 *   $waiting_count   (int)    Leads this week still waiting for a reply.
 *   $waiting_name    (string) Newest waiting lead's name ('' when none).
 *   $waiting_message (string) Its message, trimmed.
 *   $review_count    (int)    New approved reviews this week.
 *   $review_avg      (float)  Their average rating.
 *   $photos          (int|null) Photos on the listing (single listing only).
 *   $dashboard_url   (string) Dashboard (Leads tab when a lead is waiting).
 *   $site_name, $site_url, $colors, $variant, $is_marketing, $unsubscribe_url, $logo_url, $footer_text
 *
 * Override via: {theme}/wb-listora/emails/weekly-summary.php
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit;

/* translators: %s: site name. */
$header_title = sprintf( __( 'Your week on %s', 'wb-listora' ), $site_name );

$listora_change = static function ( array $pair ): string {
	$diff = (int) $pair[0] - (int) $pair[1];
	if ( 0 === $diff ) {
		return __( 'same as last week', 'wb-listora' );
	}
	/* translators: %s: how many more or fewer than last week. */
	return $diff > 0 ? sprintf( __( 'up %s', 'wb-listora' ), number_format_i18n( $diff ) ) : sprintf( __( 'down %s', 'wb-listora' ), number_format_i18n( abs( $diff ) ) );
};

$listora_tiles = array(
	array(
		(int) $views[0],
		/* translators: %s: change against last week, e.g. "up 12". */
		sprintf( _n( 'View, %s', 'Views, %s', (int) $views[0], 'wb-listora' ), $listora_change( $views ) ),
	),
);
// Contact clicks are recorded by Pro; a site without them never shows a stuck zero.
if ( (int) $clicks[0] + (int) $clicks[1] > 0 ) {
	$listora_tiles[] = array(
		(int) $clicks[0],
		/* translators: %s: change against last week. */
		sprintf( _n( 'Contact click, %s', 'Contact clicks, %s', (int) $clicks[0], 'wb-listora' ), $listora_change( $clicks ) ),
	);
}
$listora_tiles[] = array(
	(int) $leads[0],
	$waiting_count
		/* translators: %s: number of leads waiting for a reply. */
		? sprintf( _n( 'Leads, %s waiting for a reply', 'Leads, %s waiting for a reply', $waiting_count, 'wb-listora' ), number_format_i18n( $waiting_count ) )
		/* translators: %s: change against last week. */
		: sprintf( _n( 'Lead, %s', 'Leads, %s', (int) $leads[0], 'wb-listora' ), $listora_change( $leads ) ),
);
$listora_tiles[] = array(
	(int) $review_count,
	$review_count
		/* translators: %s: average star rating, e.g. 4.5. */
		? sprintf( _n( 'New review, %s stars', 'New reviews, %s stars on average', $review_count, 'wb-listora' ), number_format_i18n( $review_avg, 1 ) )
		: __( 'New reviews', 'wb-listora' ),
);

wb_listora_get_template( 'emails/parts/header.php', compact( 'colors', 'variant', 'header_title', 'logo_url', 'site_name' ) );
?>
<tr>
	<td style="padding:2rem;">
		<p style="margin:0 0 0.25rem;font-size:1.15rem;font-weight:700;color:<?php echo esc_attr( $colors['text'] ); ?>;line-height:1.35;">
			<?php
			echo esc_html(
				'' !== $listing_title
					/* translators: 1: owner name, 2: listing title. */
					? sprintf( __( 'Hi %1$s, here is how %2$s did this week', 'wb-listora' ), $owner_name, $listing_title )
					/* translators: 1: owner name, 2: number of listings. */
					: sprintf( _n( 'Hi %1$s, here is how your %2$s listing did this week', 'Hi %1$s, here is how your %2$s listings did this week', $listing_count, 'wb-listora' ), $owner_name, number_format_i18n( $listing_count ) )
			);
			?>
		</p>
		<p style="margin:0 0 1.5rem;font-size:0.9rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;">
			<?php
			/* translators: %s: date range. */
			echo esc_html( sprintf( __( '%s, compared with the week before.', 'wb-listora' ), $period_label ) );
			?>
		</p>

		<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 1.5rem;border-collapse:separate;border-spacing:0 10px;">
			<?php foreach ( array_chunk( $listora_tiles, 2 ) as $listora_pair ) : ?>
			<tr>
				<?php foreach ( $listora_pair as $listora_i => $listora_tile ) : ?>
				<td style="width:50%;vertical-align:top;padding:14px 16px;border:1px solid <?php echo esc_attr( $colors['border'] ); ?>;border-radius:8px;">
					<div style="font-size:1.6rem;font-weight:700;color:<?php echo esc_attr( $colors['text'] ); ?>;line-height:1.2;"><?php echo esc_html( number_format_i18n( $listora_tile[0] ) ); ?></div>
					<div style="font-size:0.85rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;"><?php echo esc_html( $listora_tile[1] ); ?></div>
				</td>
					<?php if ( 0 === $listora_i ) : ?>
				<td style="width:10px;"></td>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php if ( 1 === count( $listora_pair ) ) : ?>
				<td style="width:50%;"></td>
				<?php endif; ?>
			</tr>
			<?php endforeach; ?>
		</table>

		<?php if ( '' !== $waiting_name ) : ?>
		<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 1.5rem;background:<?php echo esc_attr( $colors['bg_alt'] ); ?>;border-radius:8px;">
			<tr>
				<td style="padding:1rem 1.25rem;border-left:3px solid <?php echo esc_attr( $colors['primary'] ); ?>;">
					<p style="margin:0 0 0.35rem;font-size:0.95rem;font-weight:700;color:<?php echo esc_attr( $colors['text'] ); ?>;">
						<?php
						/* translators: %s: visitor name. */
						echo esc_html( sprintf( __( '%s is waiting for your reply', 'wb-listora' ), $waiting_name ) );
						?>
					</p>
					<p style="margin:0;font-size:0.9rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;line-height:1.5;">&ldquo;<?php echo esc_html( $waiting_message ); ?>&rdquo;</p>
				</td>
			</tr>
		</table>
		<?php endif; ?>

		<p style="margin:0 0 1.5rem;">
			<a href="<?php echo esc_url( $dashboard_url ); ?>" style="display:inline-block;padding:0.7rem 1.5rem;background:<?php echo esc_attr( $colors['primary'] ); ?>;color:<?php echo esc_attr( $colors['white'] ); ?>;text-decoration:none;border-radius:6px;font-weight:600;font-size:0.95rem;">
				<?php echo esc_html( '' !== $waiting_name ? __( 'Reply in my dashboard', 'wb-listora' ) : __( 'Open my dashboard', 'wb-listora' ) ); ?>
			</a>
		</p>

		<?php if ( null !== $photos && (int) $photos < 5 ) : ?>
		<p style="margin:0 0 1.25rem;font-size:0.9rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;">
			<?php
			/* translators: %s: number of photos on the listing. */
			echo esc_html( sprintf( _n( 'Tip: listings with 5 or more photos get more contact clicks. Yours has %s.', 'Tip: listings with 5 or more photos get more contact clicks. Yours has %s.', (int) $photos, 'wb-listora' ), number_format_i18n( (int) $photos ) ) );
			?>
		</p>
		<?php endif; ?>

		<p style="margin:0;font-size:0.8rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;line-height:1.5;">
			<?php
			/* translators: %s: site name. */
			echo esc_html( sprintf( __( 'You get this email because you own a listing on %s. It is sent only in weeks with activity.', 'wb-listora' ), $site_name ) );
			?>
			<?php if ( $unsubscribe_url ) : ?>
			<a href="<?php echo esc_url( $unsubscribe_url ); ?>" style="color:<?php echo esc_attr( $colors['primary'] ); ?>;"><?php esc_html_e( 'Stop weekly emails', 'wb-listora' ); ?></a>
			<?php endif; ?>
		</p>
	</td>
</tr>
<?php
wb_listora_get_template( 'emails/parts/footer.php', compact( 'colors', 'site_name', 'site_url', 'is_marketing', 'unsubscribe_url', 'footer_text' ) );
