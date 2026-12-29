<?php
/**
 * Suite notification bridge.
 *
 * Fires `wb_listora_notification_created` whenever Listora produces a
 * user-facing notification, with what an external aggregator (e.g. BuddyNext)
 * needs to render it standalone: recipient, message, deep link. Dashboard
 * notifications are derived at read time with no stored row, so this listens
 * to the same lifecycle events and runs alongside, not instead.
 *
 * @package WBListora\Workflow
 */

namespace WBListora\Workflow;

use WBListora\Core\Claims_Model;
use WBListora\Core\Member_Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Fans Listora lifecycle events into the wb_listora_notification_created action.
 */
class Suite_Notifications {

	/**
	 * Wire the lifecycle listeners.
	 */
	public function __construct() {
		add_action( 'wb_listora_listing_status_changed', array( $this, 'on_listing_status_changed' ), 20, 3 );
		add_action( 'wb_listora_review_submitted', array( $this, 'on_review_visible' ), 20, 1 );
		add_action( 'wb_listora_review_status_changed', array( $this, 'on_review_visible' ), 20, 1 );
		add_action( 'wb_listora_review_reply', array( $this, 'on_review_reply' ), 20, 1 );
		add_action( 'wb_listora_after_submit_claim', array( $this, 'on_claim_submitted' ), 20, 2 );
		add_action( 'wb_listora_after_update_claim', array( $this, 'on_claim_updated' ), 20, 2 );

		// What a community inbox (BuddyNext) asks: which types exist, what a member may still see, what is gone.
		add_filter( 'wb_listora_community_notification_types', array( $this, 'declare_types' ) );
		add_filter( 'wb_listora_community_notification_visible', array( $this, 'filter_visible' ), 10, 3 );
		add_action( 'wb_listora_after_delete_review', static fn( $id ) => self::announce_removed( 'review', (int) $id ) );
		add_action( 'wb_listora_after_delete_claim', static fn( $id ) => self::announce_removed( 'claim', (int) $id ) );
		add_action( 'wb_listora_listing_data_deleted', static fn( $id ) => self::announce_removed( 'listing', (int) $id ) );
	}

	/**
	 * Listing approved / rejected / expired — notify the listing owner.
	 *
	 * Mirrors the status branching in Workflow\Notifications::on_listing_status_changed
	 * and the messages in Dashboard_Controller::get_notifications().
	 *
	 * @param int    $post_id Listing post ID.
	 * @param string $new     New post status.
	 * @param string $old     Previous post status.
	 */
	public function on_listing_status_changed( $post_id, $new, $old ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post || 'listora_listing' !== $post->post_type ) {
			return;
		}

		if ( get_post_meta( $post->ID, '_listora_demo_content', true ) ) {
			return; // Sample content is no news to anyone.
		}

		$recipient = (int) $post->post_author;
		$title     = $post->post_title;

		switch ( $new ) {
			case 'publish':
				// Only a genuine approval transition, not a re-save of an
				// already-published listing.
				if ( ! in_array( $old, array( 'pending', 'listora_rejected', 'listora_expired', 'draft', 'listora_payment' ), true ) ) {
					return;
				}
				/* translators: %s: listing title */
				$message = static fn() => sprintf( __( 'Your listing "%s" was approved', 'wb-listora' ), $title );
				$type    = 'listing_approved';
				break;

			case 'listora_rejected':
				/* translators: %s: listing title */
				$message = static fn() => sprintf( __( 'Your listing "%s" was rejected', 'wb-listora' ), $title );
				$type    = 'listing_rejected';
				break;

			case 'listora_expired':
				/* translators: %s: listing title */
				$message = static fn() => sprintf( __( 'Your listing "%s" has expired', 'wb-listora' ), $title );
				$type    = 'listing_expired';
				break;

			default:
				return;
		}

		$this->fire( $recipient, $type, $message, (int) $post_id, 0, (int) $post_id );
	}

	/**
	 * New review on a listing — notify the listing owner once it is approved, like the email.
	 *
	 * @param int $review_id Review ID.
	 */
	public function on_review_visible( $review_id ): void {
		$review = self::rows( 'reviews', array( (int) $review_id ) )[ (int) $review_id ] ?? null;
		if ( ! $review || 'approved' !== $review->status ) {
			return;
		}

		$owner = (int) get_post_field( 'post_author', (int) $review->listing_id );
		if ( $owner <= 0 || $owner === (int) $review->user_id ) {
			// No owner, or the owner reviewed their own listing — nothing to notify.
			return;
		}

		/* translators: %s: listing title */
		$message = static fn() => sprintf( __( 'New review on "%s"', 'wb-listora' ), get_the_title( (int) $review->listing_id ) );

		$this->fire( $owner, 'review_received', $message, (int) $review->listing_id, (int) $review->user_id, (int) $review_id );
	}

	/**
	 * Owner replied to a review — notify the reviewer.
	 *
	 * @since 2.2.0
	 *
	 * @param int $review_id Review ID.
	 */
	public function on_review_reply( $review_id ): void {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, listing_id, owner_reply FROM {$prefix}reviews WHERE id = %d", $review_id ) );
		if ( ! $review || '' === (string) $review->owner_reply ) {
			return;
		}

		$reviewer = (int) $review->user_id;
		$owner    = (int) get_post_field( 'post_author', (int) $review->listing_id );
		if ( $owner === $reviewer ) {
			return;
		}

		/* translators: %s: listing title */
		$message = static fn() => sprintf( __( 'The owner replied to your review of "%s"', 'wb-listora' ), get_the_title( (int) $review->listing_id ) );

		$this->fire( $reviewer, 'review_reply', $message, (int) $review->listing_id, $owner, (int) $review_id, '#review-' . (int) $review_id );
	}

	/**
	 * Claim submitted — notify the claimant that it is pending review.
	 *
	 * @param int $claim_id   Claim ID.
	 * @param int $listing_id Listing the claim targets.
	 */
	public function on_claim_submitted( $claim_id, $listing_id ): void {
		$claim = Claims_Model::get( (int) $claim_id );
		if ( ! $claim ) {
			return;
		}

		/* translators: %s: listing title */
		$message = static fn() => sprintf( __( 'Your claim for "%s" is pending review', 'wb-listora' ), get_the_title( (int) $listing_id ) );

		$this->fire( (int) $claim['user_id'], 'claim_submitted', $message, (int) $listing_id, 0, (int) $claim_id );
	}

	/**
	 * Claim approved / rejected — notify the claimant.
	 *
	 * @param int    $claim_id   Claim ID.
	 * @param string $new_status New claim status (approved|rejected).
	 */
	public function on_claim_updated( $claim_id, $new_status ): void {
		$claim = Claims_Model::get( (int) $claim_id );
		if ( ! $claim ) {
			return;
		}

		$listing_id = (int) $claim['listing_id'];
		$title      = get_the_title( $listing_id );

		switch ( $new_status ) {
			case 'approved':
				/* translators: %s: listing title */
				$message = static fn() => sprintf( __( 'Your claim for "%s" was approved', 'wb-listora' ), $title );
				$type    = 'claim_approved';
				break;

			case 'rejected':
				/* translators: %s: listing title */
				$message = static fn() => sprintf( __( 'Your claim for "%s" was rejected', 'wb-listora' ), $title );
				$type    = 'claim_rejected';
				break;

			default:
				return;
		}

		$this->fire( (int) $claim['user_id'], $type, $message, (int) $listing_id, 0, (int) $claim_id );
	}

	/**
	 * Every type fire() sends, for the member's notification settings in the community.
	 *
	 * No `email`: Listora sends its own.
	 *
	 * @since 2.2.0
	 *
	 * @param array<string, array<string, mixed>> $types Types so far.
	 * @return array<string, array<string, mixed>>
	 */
	public function declare_types( $types ): array {
		$ours = array(
			'listing_approved' => array( __( 'Listing approved', 'wb-listora' ), __( 'Your listing was approved and is live.', 'wb-listora' ) ),
			'listing_rejected' => array( __( 'Listing rejected', 'wb-listora' ), __( 'Your listing was not approved.', 'wb-listora' ) ),
			'listing_expired'  => array( __( 'Listing expired', 'wb-listora' ), __( 'Your listing has expired.', 'wb-listora' ) ),
			'review_received'  => array( __( 'New review', 'wb-listora' ), __( 'Someone reviewed your listing.', 'wb-listora' ) ),
			'review_reply'     => array( __( 'Reply to your review', 'wb-listora' ), __( 'The owner replied to your review.', 'wb-listora' ) ),
			'claim_submitted'  => array( __( 'Claim received', 'wb-listora' ), __( 'Your claim is waiting for review.', 'wb-listora' ) ),
			'claim_approved'   => array( __( 'Claim approved', 'wb-listora' ), __( 'Your claim was approved.', 'wb-listora' ) ),
			'claim_rejected'   => array( __( 'Claim rejected', 'wb-listora' ), __( 'Your claim was not approved.', 'wb-listora' ) ),
		);
		foreach ( $ours as $type => list( $label, $description ) ) {
			$types[ $type ] = array(
				'label'       => $label,
				'description' => $description,
				'default_on'  => true,
			);
		}
		return $types;
	}

	/**
	 * Which rows of a member's inbox page they may still see.
	 *
	 * @since 2.2.0
	 *
	 * @param array<int|string, bool>                 $visible   Row key => visible.
	 * @param int                                     $viewer_id Member the inbox belongs to.
	 * @param array<int|string, array<string, mixed>> $targets   Row key => object_type, object_id.
	 * @return array<int|string, bool>
	 */
	public function filter_visible( $visible, $viewer_id, $targets ): array {
		$viewer_id = (int) $viewer_id;
		$ids       = array(
			'listing' => array(),
			'review'  => array(),
			'claim'   => array(),
		);
		foreach ( $targets as $target ) {
			$ids[ (string) ( $target['object_type'] ?? '' ) ][] = (int) ( $target['object_id'] ?? 0 );
		}
		$reviews = self::rows( 'reviews', $ids['review'] );
		$claims  = self::rows( 'claims', $ids['claim'] );
		_prime_post_caches( array_map( 'intval', array_merge( $ids['listing'], array_column( $reviews, 'listing_id' ), array_column( $claims, 'listing_id' ) ) ), false, false );
		$walled = wb_listora_content_walled( $viewer_id );

		foreach ( $targets as $key => $target ) {
			$id = (int) ( $target['object_id'] ?? 0 );
			switch ( $target['object_type'] ?? '' ) {
				case 'listing':
					$visible[ $key ] = ! $walled && self::can_see_listing( $id, $viewer_id );
					break;

				case 'review':
					$review = $reviews[ $id ] ?? null;
					if ( ! $review || $walled || 'approved' !== $review->status || ! self::can_see_listing( (int) $review->listing_id, $viewer_id ) ) {
						$visible[ $key ] = false;
						break;
					}
					$other           = (int) $review->user_id === $viewer_id ? (int) get_post_field( 'post_author', (int) $review->listing_id ) : (int) $review->user_id;
					$visible[ $key ] = ! Member_Blocks::is_blocked_pair( $viewer_id, $other );
					break;

				case 'claim':
					$claim           = $claims[ $id ] ?? null;
					$visible[ $key ] = $claim && ! $walled && (int) $claim->user_id === $viewer_id && self::can_see_listing( (int) $claim->listing_id, $viewer_id );
					break;
			}
		}
		return $visible;
	}

	/**
	 * A live listing, or the member's own in any state but the trash.
	 *
	 * @param int $listing_id Listing ID.
	 * @param int $viewer_id  Member.
	 * @return bool
	 */
	private static function can_see_listing( int $listing_id, int $viewer_id ): bool {
		$post = get_post( $listing_id );
		return $post && 'listora_listing' === $post->post_type
			&& ( 'publish' === $post->post_status || ( (int) $post->post_author === $viewer_id && 'trash' !== $post->post_status ) );
	}

	/**
	 * Reviews or claims by id, in one query.
	 *
	 * @param string $table reviews or claims.
	 * @param int[]  $ids   Row IDs.
	 * @return array<int, object{listing_id: string, user_id: string, status: string}>
	 */
	private static function rows( string $table, array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API; the ids are integers
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, listing_id, user_id, status FROM %i WHERE id IN ({$in})", $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $table ), OBJECT_K );
	}

	/**
	 * Say that a listing, review or claim is gone for good, so its inbox rows go too.
	 *
	 * @since 2.2.0
	 *
	 * @param string $object_type listing, review or claim.
	 * @param int    $object_id   Its ID.
	 */
	public static function announce_removed( string $object_type, int $object_id ): void {
		/**
		 * Fires when something a community notification is about was permanently deleted.
		 *
		 * @since 2.2.0
		 *
		 * @param string $object_type listing, review or claim.
		 * @param int    $object_id   Its ID.
		 */
		do_action( 'wb_listora_community_notification_removed', $object_type, $object_id );
	}

	/**
	 * Absolute URL to the listing, falling back to the site home.
	 *
	 * @param int $listing_id Listing post ID.
	 * @return string
	 */
	private function listing_link( $listing_id ): string {
		$link = get_permalink( (int) $listing_id );

		return $link ? $link : home_url( '/' );
	}

	/**
	 * Fire the canonical notification action.
	 *
	 * @param int               $recipient_id WP user ID of the notified member.
	 * @param string            $type         Notification type (listing_approved, review_received, claim_approved, …).
	 * @param callable(): string $message     Builds the sentence, so it is written in the recipient's language.
	 * @param int               $listing_id   Listing the notification is about.
	 * @param int               $actor_id     User who triggered the event (0 when system/admin).
	 * @param int               $object_id    Listing / review / claim ID the notification is about.
	 * @param string            $anchor       Optional place on the listing page, with its #.
	 */
	private function fire( $recipient_id, $type, callable $message, $listing_id, $actor_id, $object_id, $anchor = '' ): void {
		$recipient_id = (int) $recipient_id;
		// A member paused for deletion is told nothing (bell, push) until they cancel.
		if ( $recipient_id <= 0 || \WBListora\Privacy\Account_Deletion::is_paused( $recipient_id ) ) {
			return;
		}

		$link     = $this->listing_link( $listing_id ) . $anchor;
		$switched = switch_to_user_locale( $recipient_id );
		// Titles arrive as HTML; the sentence is plain text.
		$sentence = html_entity_decode( wp_strip_all_tags( $message() ), ENT_QUOTES, 'UTF-8' ); // decode-ok: plain text for a phone or another plugin's list; BuddyNext strips tags and prints it with esc_html().
		if ( $switched ) {
			restore_previous_locale();
		}

		/**
		 * Fires whenever Listora produces a user-facing notification.
		 *
		 * Carries everything an external notification aggregator needs to render
		 * the notification standalone, so it never has to re-derive Listora's
		 * display logic. Fired alongside Listora's own dashboard notification
		 * system, not in place of it.
		 *
		 * @param int    $recipient_id WP user ID of the notified member.
		 * @param string $type         Notification type slug.
		 * @param array  $data         {
		 *     The shared notification payload (docs/standards/integration.md, section 4).
		 *
		 *     @type int    $recipient_id Same as the first argument. Since 2.2.0.
		 *     @type string $type         Same as the second argument. Since 2.2.0.
		 *     @type string $object_type  listing, review or claim: what object_id is. Since 2.2.0.
		 *     @type string $url          Same as link. Since 2.2.0.
		 *     @type string $message    Ready-to-display plain sentence, in the member's language.
		 *     @type string $link       Absolute URL to the relevant Listora page.
		 *     @type int    $actor_id   User who triggered the event (0 when system/admin).
		 *     @type int    $object_id  Listing / review / claim ID.
		 *     @type int    $listing_id Listing the notification is about. Since 2.2.0.
		 *     @type array  $context    The same listing as type, id and label (its plain title), so a
		 *                              review or claim row can open it. Since 2.2.0.
		 * }
		 */
		do_action(
			'wb_listora_notification_created',
			$recipient_id,
			$type,
			array(
				'recipient_id' => $recipient_id,
				'type'         => $type,
				'message'      => $sentence,
				'link'         => $link,
				'url'          => $link,
				'actor_id'     => (int) $actor_id,
				'object_type'  => strtok( $type, '_' ), // Every type starts with its object.
				'object_id'    => (int) $object_id,
				'listing_id'   => (int) $listing_id,
				'context'      => array(
					'type'  => 'listing',
					'id'    => (int) $listing_id,
					'label' => html_entity_decode( wp_strip_all_tags( get_post( (int) $listing_id )->post_title ?? '' ), ENT_QUOTES, 'UTF-8' ), // decode-ok: plain text; BuddyNext runs sanitize_text_field() on it.
				),
			)
		);
	}
}
