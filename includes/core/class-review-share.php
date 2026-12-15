<?php
/**
 * "Get more reviews": a listing's review link, its QR code and a printable card.
 *
 * Shown to listing owners on the dashboard Reviews tab. Nothing is emailed on
 * the owner's behalf: the link is the normal review form, so the usual review
 * rules (one per member, moderation, no self-reviews) still apply.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Review_Share class.
 */
class Review_Share {

	const ACTION = 'wb_listora_review_qr';

	/**
	 * Listings offered in the picker.
	 *
	 * Ponytail: an owner with more published listings sees the newest 100;
	 * add a search box when owners that large show up.
	 */
	const MAX_LISTINGS = 100;

	/**
	 * Register the QR / printable card route.
	 */
	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'serve' ) );
	}

	/**
	 * The link a customer opens to review the listing.
	 *
	 * @param int $listing_id Listing ID.
	 * @return string
	 */
	public static function review_url( int $listing_id ): string {
		return get_permalink( $listing_id ) . '#reviews';
	}

	/**
	 * URL of the QR image, or of the printable card when $printable is true.
	 *
	 * @param int  $listing_id Listing ID.
	 * @param bool $printable  Printable card instead of the bare SVG.
	 * @return string
	 */
	public static function qr_url( int $listing_id, bool $printable = false ): string {
		$args = array(
			'action'  => self::ACTION,
			'listing' => $listing_id,
		);
		if ( $printable ) {
			$args['print'] = 1;
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Everything the dashboard card needs, one entry per published listing.
	 *
	 * @param int                  $user_id   Owner.
	 * @param array<string, mixed> $type_args Query args of a dashboard pinned to one listing type.
	 * @return array<int, array{title: string, url: string, qr: string, print: string, stats: string}> Empty when reviews are off or the member owns no published listing.
	 */
	public static function card_data( int $user_id, array $type_args = array() ): array {
		if ( ! $user_id || ! wb_listora_feature_enabled( 'reviews' ) ) {
			return array();
		}
		$posts = get_posts(
			$type_args + array(
				'post_type'              => 'listora_listing',
				'post_status'            => 'publish',
				'author'                 => $user_id,
				'posts_per_page'         => self::MAX_LISTINGS,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		$ids   = array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );
		if ( ! $ids ) {
			return array();
		}
		$ratings = Listing_Data::get_rating_summaries( $ids );
		$out     = array();
		foreach ( $ids as $id ) {
			$count = $ratings[ $id ]['review_count'];
			$stats = $count
				/* translators: 1: number of reviews, 2: average rating, e.g. 4.5. */
				? sprintf( _n( 'Your listing has %1$s review, average %2$s.', 'Your listing has %1$s reviews, average %2$s.', $count, 'wb-listora' ), number_format_i18n( $count ), number_format_i18n( $ratings[ $id ]['avg_rating'], 1 ) )
				: __( 'No reviews yet. Share the link to get your first one.', 'wb-listora' );
			$out[ $id ] = array(
				'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES ), // decode-ok: plain text; the template prints it with esc_html().
				'url'   => self::review_url( $id ),
				'qr'    => self::qr_url( $id ),
				'print' => self::qr_url( $id, true ),
				'stats' => $stats,
			);
		}
		return $out;
	}

	/**
	 * A QR code as SVG markup (numbers only, safe to print as is).
	 *
	 * @param string $data Text to encode.
	 * @return string Empty when the library is missing.
	 */
	public static function qr_svg( string $data ): string {
		if ( ! class_exists( '\QRCode' ) ) {
			$lib = WB_LISTORA_PLUGIN_DIR . 'libs/qrcode/qrcode.php';
			if ( ! file_exists( $lib ) ) {
				return '';
			}
			require_once $lib;
		}
		$qr     = \QRCode::getMinimumQRCode( $data, \QR_ERROR_CORRECT_LEVEL_M );
		$count  = $qr->getModuleCount();
		$margin = 2;
		$dim    = $count + 2 * $margin;
		$rects  = '';
		for ( $row = 0; $row < $count; $row++ ) {
			for ( $col = 0; $col < $count; $col++ ) {
				if ( $qr->isDark( $row, $col ) ) {
					$rects .= '<rect x="' . ( $col + $margin ) . '" y="' . ( $row + $margin ) . '" width="1" height="1"/>';
				}
			}
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" shape-rendering="crispEdges">'
			. '<rect width="' . $dim . '" height="' . $dim . '" fill="#ffffff"/><g fill="#000000">' . $rects . '</g></svg>';
	}

	/**
	 * Serve the QR SVG, or the printable card, to the listing's owner.
	 */
	public static function serve(): void {
		$listing_id = isset( $_GET['listing'] ) ? absint( wp_unslash( $_GET['listing'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, owner-gated below.
		$post       = $listing_id ? get_post( $listing_id ) : null;
		if ( ! $post || 'listora_listing' !== $post->post_type || 'publish' !== $post->post_status ) {
			wp_die( esc_html__( 'This listing is not published.', 'wb-listora' ), '', array( 'response' => 404 ) );
		}
		if ( (int) $post->post_author !== get_current_user_id() && ! current_user_can( 'edit_post', $listing_id ) ) {
			wp_die( esc_html__( 'Only the listing owner can print its review card.', 'wb-listora' ), '', array( 'response' => 403 ) );
		}

		$url = self::review_url( $listing_id );
		$svg = self::qr_svg( $url );

		if ( empty( $_GET['print'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
			header( 'Content-Type: image/svg+xml; charset=utf-8' );
			header( 'Cache-Control: private, no-store' );
			echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from integers in qr_svg().
			exit;
		}

		$title = get_the_title( $listing_id );
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $title ); ?></title>
		<?php
		// A page of its own with no theme around it: print just this card's styles through core.
		wp_register_style( 'listora-review-card', false, array(), WB_LISTORA_VERSION );
		wp_add_inline_style( 'listora-review-card', 'body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1e1e1e; } .card { max-width: 360px; margin: 32px auto; padding: 28px; border: 2px solid #1e1e1e; border-radius: 16px; text-align: center; } .card h1 { margin: 0 0 4px; font-size: 22px; } .card p { margin: 0 0 16px; font-size: 16px; } .card svg { width: 240px; height: 240px; } .card small { display: block; margin-top: 12px; font-size: 11px; word-break: break-all; color: #50575e; } @media print { .card { margin-top: 0; } }' );
		wp_print_styles( 'listora-review-card' );
		?>
</head>
<body>
<div class="card">
	<h1><?php echo esc_html( $title ); ?></h1>
	<p><?php esc_html_e( 'Enjoyed your visit? Scan to leave a review.', 'wb-listora' ); ?></p>
		<?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from integers in qr_svg(). ?>
	<small><?php echo esc_html( $url ); ?></small>
</div>
		<?php wp_print_inline_script_tag( "window.addEventListener( 'load', function () { window.print(); } );" ); ?>
</body>
</html>
		<?php
		exit;
	}
}
