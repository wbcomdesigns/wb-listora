<?php
/**
 * User Dashboard — "Get more reviews" card on the Reviews tab.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/user-dashboard/review-share.php
 *
 * @package WBListora
 *
 * @var array $review_share Review_Share::card_data(): listing ID => title, url, qr, print, stats.
 */

defined( 'ABSPATH' ) || exit;

$listora_share_first = reset( $review_share );
$listora_share_ctx   = array(
	'shareUrl'   => $listora_share_first['url'],
	'shareQr'    => $listora_share_first['qr'],
	'sharePrint' => $listora_share_first['print'],
	'shareStats' => $listora_share_first['stats'],
);
?>
<section class="listora-review-share" aria-labelledby="listora-review-share-title" data-wp-context="<?php echo esc_attr( wp_json_encode( $listora_share_ctx ) ); ?>">
	<div class="listora-review-share__main">
		<h3 id="listora-review-share-title" class="listora-dashboard__section-title"><?php esc_html_e( 'Get more reviews', 'wb-listora' ); ?></h3>
		<p class="listora-review-share__intro"><?php esc_html_e( 'Share this link with customers who have visited. It opens the review form for your listing; they sign in or create an account to post.', 'wb-listora' ); ?></p>

		<?php if ( count( $review_share ) > 1 ) : ?>
			<label class="listora-review-share__label" for="listora-review-share-listing"><?php esc_html_e( 'Listing', 'wb-listora' ); ?></label>
			<select id="listora-review-share-listing" class="listora-input" data-wp-on--change="actions.chooseReviewShareListing">
				<?php foreach ( $review_share as $listora_share_id => $listora_share ) : ?>
					<option value="<?php echo esc_attr( (string) $listora_share_id ); ?>" data-url="<?php echo esc_url( $listora_share['url'] ); ?>" data-qr="<?php echo esc_url( $listora_share['qr'] ); ?>" data-print="<?php echo esc_url( $listora_share['print'] ); ?>" data-stats="<?php echo esc_attr( $listora_share['stats'] ); ?>"><?php echo esc_html( $listora_share['title'] ); ?></option>
				<?php endforeach; ?>
			</select>
		<?php endif; ?>

		<label class="listora-review-share__label" for="listora-review-share-link"><?php esc_html_e( 'Your review link', 'wb-listora' ); ?></label>
		<div class="listora-review-share__row">
			<input id="listora-review-share-link" class="listora-input" type="text" readonly value="<?php echo esc_url( $listora_share_first['url'] ); ?>" data-wp-bind--value="context.shareUrl" />
			<button type="button" class="listora-btn listora-btn--primary" data-wp-on--click="actions.copyReviewShareLink"><?php esc_html_e( 'Copy link', 'wb-listora' ); ?></button>
		</div>
		<p class="listora-review-share__note">
			<?php esc_html_e( 'Put the QR code on a table card, a receipt or your counter.', 'wb-listora' ); ?>
			<span data-wp-text="context.shareStats"><?php echo esc_html( $listora_share_first['stats'] ); ?></span>
		</p>
	</div>
	<div class="listora-review-share__qr">
		<img src="<?php echo esc_url( $listora_share_first['qr'] ); ?>" data-wp-bind--src="context.shareQr" width="180" height="180" alt="<?php esc_attr_e( 'QR code that opens the review form', 'wb-listora' ); ?>" />
		<a class="listora-btn listora-btn--secondary" href="<?php echo esc_url( $listora_share_first['print'] ); ?>" data-wp-bind--href="context.sharePrint" target="_blank" rel="noopener"><?php esc_html_e( 'Print QR card', 'wb-listora' ); ?></a>
	</div>
</section>
