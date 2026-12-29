<?php
/**
 * Email template: Member Reported.
 *
 * Goes to administrators and moderators only. It names no one: the link opens the
 * reported member's profile, where the reports (and who filed them) are shown.
 *
 * Variables available:
 *   $site_name, $site_url, $admin_review_url (profile URL), $report_reason (label), $report_count (int)
 *   $colors (array), $variant ('danger'), $is_marketing, $unsubscribe_url, $logo_url, $footer_text
 *
 * Override via: {theme}/wb-listora/emails/member-reported.php
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit;

$header_title    = __( 'A member was reported', 'wb-listora' );
$reported_count  = isset( $report_count ) ? (int) $report_count : 1;
$reported_reason = isset( $report_reason ) ? (string) $report_reason : '';

wb_listora_get_template( 'emails/parts/header.php', compact( 'colors', 'variant', 'header_title', 'logo_url', 'site_name' ) );
?>
<tr>
	<td style="padding:2rem;">
		<p style="margin:0 0 1.5rem;font-size:0.95rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;line-height:1.6;">
			<?php esc_html_e( 'A member reported another member from the app. Nobody else has been told.', 'wb-listora' ); ?>
		</p>
		<?php if ( '' !== $reported_reason ) : ?>
		<p style="margin:0 0 0.4rem;font-size:0.85rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;">
			<strong style="color:<?php echo esc_attr( $colors['text'] ); ?>;"><?php esc_html_e( 'Reason given:', 'wb-listora' ); ?></strong>
			<?php echo esc_html( $reported_reason ); ?>
		</p>
		<?php endif; ?>
		<p style="margin:0 0 1.5rem;font-size:0.85rem;color:<?php echo esc_attr( $colors['text_muted'] ); ?>;">
			<strong style="color:<?php echo esc_attr( $colors['text'] ); ?>;"><?php esc_html_e( 'Reports on this member:', 'wb-listora' ); ?></strong>
			<?php echo esc_html( number_format_i18n( $reported_count ) ); ?>
		</p>
		<p style="margin:0;">
			<a href="<?php echo esc_url( $admin_review_url ); ?>"
				style="display:inline-block;padding:0.7rem 1.5rem;background:<?php echo esc_attr( $colors['primary'] ); ?>;color:<?php echo esc_attr( $colors['white'] ); ?>;text-decoration:none;border-radius:4px;font-weight:600;font-size:0.9rem;">
				<?php esc_html_e( 'Review this member', 'wb-listora' ); ?>
			</a>
		</p>
	</td>
</tr>
<?php
wb_listora_get_template( 'emails/parts/footer.php', compact( 'colors', 'site_name', 'site_url', 'is_marketing', 'unsubscribe_url', 'footer_text' ) );
