<?php
/**
 * Email template: the listing owner's reply to a contact-form message.
 *
 * Sent from "{listing} via {site}"; Reply-To is the owner, so the visitor's
 * answer reaches them directly.
 *
 * Variables available:
 *   $site_name      (string) Site name.
 *   $site_url       (string) Site home URL.
 *   $listing_title  (string) Listing title.
 *   $listing_url    (string) Listing URL.
 *   $sender_name    (string) The visitor who wrote.
 *   $message        (string) What the visitor wrote.
 *   $reply_text     (string) The reply.
 *   $owner_name     (string) Listing owner's display name.
 *   $colors (array), $variant, $is_marketing, $unsubscribe_url, $logo_url, $footer_text
 *
 * Override via: {theme}/wb-listora/emails/lead-reply.php
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit;

/* translators: %s: listing title */
$header_title = sprintf( __( 'A reply from %s', 'wb-listora' ), $listing_title );

wb_listora_get_template( 'emails/parts/header.php', compact( 'colors', 'variant', 'header_title', 'logo_url', 'site_name' ) );
?>
<tr>
	<td style="padding:2rem;">
		<p style="margin:0 0 1rem;font-size:1rem;color:<?php echo esc_attr( $colors['text'] ); ?>;">
			<?php
			/* translators: %s: visitor name */
			printf( esc_html__( 'Hi %s,', 'wb-listora' ), esc_html( $sender_name ) );
			?>
		</p>
		<p style="margin:0 0 1.5rem;font-size:1rem;color:<?php echo esc_attr( $colors['text'] ); ?>;line-height:1.6;">
			<?php echo nl2br( esc_html( $reply_text ) ); ?>
		</p>
		<?php if ( '' !== $owner_name ) : ?>
		<p style="margin:0 0 1.5rem;font-size:0.95rem;color:<?php echo esc_attr( $colors['text'] ); ?>;">
			<?php echo esc_html( $owner_name ); ?><br><a href="<?php echo esc_url( $listing_url ); ?>" style="color:<?php echo esc_attr( $colors['primary'] ); ?>;"><?php echo esc_html( $listing_title ); ?></a>
		</p>
		<?php endif; ?>

		<table cellpadding="0" cellspacing="0" style="margin:0 0 1.5rem;background:<?php echo esc_attr( $colors['bg_alt'] ); ?>;border-radius:6px;padding:1.25rem;width:100%;">
			<tr>
				<td style="border-left:3px solid <?php echo esc_attr( $colors['primary'] ); ?>;padding-left:1rem;">
					<p style="margin:0 0 0.5rem;font-size:0.8rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;"><?php esc_html_e( 'Your message', 'wb-listora' ); ?></p>
					<p style="margin:0;font-size:0.875rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;line-height:1.6;">
						<?php echo nl2br( esc_html( $message ) ); ?>
					</p>
				</td>
			</tr>
		</table>

		<p style="margin:0;font-size:0.875rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;">
			<?php esc_html_e( 'Reply to this email to answer.', 'wb-listora' ); ?>
		</p>
	</td>
</tr>
<?php
wb_listora_get_template( 'emails/parts/footer.php', compact( 'colors', 'site_name', 'site_url', 'is_marketing', 'unsubscribe_url', 'footer_text' ) );
