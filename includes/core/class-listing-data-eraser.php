<?php
/**
 * Listing data eraser: cascades a permanent listing delete across every
 * Free-owned listing-scoped custom table.
 *
 * - Runs ONLY on `before_delete_post`; trash keeps everything so restore works
 *   (Search_Indexer handles index tables on trash).
 * - Deletes ONLY Free-owned tables; Pro cleans its own on the
 *   `wb_listora_listing_data_deleted` action fired here.
 * - `payments` is RETAINED for accounting/tax (GDPR Art. 17(3)(b)), as
 *   Privacy_Eraser does. Post IDs are never reused, so the pointer is inert.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes all Free-owned listing-scoped rows when a listing is hard-deleted.
 */
class Listing_Data_Eraser {

	/**
	 * Attachment meta marking a file Listora uploaded for a listing.
	 */
	const UPLOAD_META = '_listora_listing_upload';

	/**
	 * Free-owned tables (without the listora_ prefix) that carry a
	 * listing_id column and hold listing DATA (not index rows).
	 *
	 * The four index tables (search_index, field_index, geo, hours) are
	 * owned by Search_Indexer, which already cascades them on both trash
	 * and delete.
	 *
	 * @var string[]
	 */
	private const DATA_TABLES = array(
		'reviews',
		'favorites',
		'claims',
		'services',
		'analytics',
		'leads', // Messages sent to the listing: other people's details, gone with it.
	);

	/**
	 * Hook up the cascade.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'before_delete_post', array( $this, 'erase' ), 10, 2 );

		// The cascade above only covers deletes that happen from 1.4.1 onward.
		// Every listing hard-deleted BEFORE it shipped left its rows behind, and
		// a stale search_index row still carries status 'publish' — Search_Engine
		// selects candidates from that table with no join to wp_posts, so those
		// rows keep inflating result totals and pagination. purge_orphans() was
		// reachable only from `wp listora cleanup`, a command site owners have no
		// reason to run, so the backfill never happened on real sites.
		add_action( 'wb_listora_daily_cleanup', array( $this, 'purge_orphans_cron' ) );
	}

	/**
	 * Delete every Free-owned listing-scoped row for a hard-deleted listing.
	 *
	 * @param int           $post_id Post ID being deleted.
	 * @param \WP_Post|null $post    Post object (WP >= 5.5 passes it).
	 * @return void
	 */
	public function erase( $post_id, $post = null ) {
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );

		if ( ! $post || 'listora_listing' !== $post->post_type ) {
			return;
		}

		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;

		// review_votes has no listing_id of its own — it is keyed on
		// review_id, so it must go BEFORE its parent reviews rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listing-scoped custom tables, prefix is constant-built.
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are constant-built.
				"DELETE rv FROM {$prefix}review_votes rv INNER JOIN {$prefix}reviews r ON rv.review_id = r.id WHERE r.listing_id = %d",
				$post_id
			)
		);

		// Who reported the listing and its reviews, and what they wrote, are options
		// keyed by id: they go with the listing.
		delete_option( '_listora_listing_reports_' . $post_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listing-scoped custom table, prefix is constant-built.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$prefix}reviews WHERE listing_id = %d", $post_id ) ) as $review_id ) {
			delete_option( Reviews_Model::REPORTS_OPTION_PREFIX . (int) $review_id );
			\WBListora\Workflow\Suite_Notifications::announce_removed( 'review', (int) $review_id );
		}

		// Review photos before their rows: photos uploaded before 2.0.0 have no
		// post_parent, so delete_listing_media() below would not find them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listing-scoped custom table, prefix is constant-built.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, photos FROM {$prefix}reviews WHERE listing_id = %d AND photos IS NOT NULL AND photos <> ''", $post_id ) ) as $review ) {
			self::delete_review_photos( $review->photos, (int) $review->user_id );
		}

		// Claim proof documents have no post_parent either.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listing-scoped custom table, prefix is constant-built.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, proof_files FROM {$prefix}claims WHERE listing_id = %d", $post_id ) ) as $claim ) {
			Claim_Proofs::delete_files( (string) $claim->proof_files );
			\WBListora\Workflow\Suite_Notifications::announce_removed( 'claim', (int) $claim->id );
		}

		foreach ( self::DATA_TABLES as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listing-scoped custom tables, prefix is constant-built.
			$wpdb->delete( "{$prefix}{$table}", array( 'listing_id' => $post_id ), array( '%d' ) );
		}

		self::delete_listing_media( $post_id );

		/**
		 * Fires after Free has deleted every Free-owned listing-scoped row
		 * for a permanently deleted listing.
		 *
		 * Pro (and any extension owning a listing-scoped table) listens here
		 * to cascade its own tables — INV-6 forbids Free touching them.
		 *
		 * @since 1.4.1
		 *
		 * @param int      $post_id Listing post ID that was hard-deleted.
		 * @param \WP_Post $post    The listing post object (pre-delete).
		 */
		do_action( 'wb_listora_listing_data_deleted', $post_id, $post );
	}

	/**
	 * Delete the photos attached to a review whose row is going away.
	 *
	 * The reviews table keeps photo attachment IDs as JSON. Review delete, listing
	 * delete and the privacy eraser all call this, so no path leaves the media
	 * behind. Only review photos the reviewer uploaded go; any other ID in the
	 * list (someone else's file, the reviewer's own listing image) stays.
	 *
	 * @since 2.0.0
	 *
	 * @param string|null $photos  The row's `photos` JSON.
	 * @param int         $user_id The reviewer.
	 * @return int Attachments deleted.
	 */
	public static function delete_review_photos( $photos, int $user_id ): int {
		$ids     = json_decode( (string) $photos, true );
		$deleted = 0;
		foreach ( is_array( $ids ) ? array_map( 'absint', $ids ) : array() as $id ) {
			$attachment = $id ? get_post( $id ) : null;
			// Only files uploaded as review photos (Pro marks them): a listing's own
			// image that ended up in the list stays.
			if ( $attachment && 'attachment' === $attachment->post_type && $user_id > 0 && (int) $attachment->post_author === $user_id && '' !== (string) get_post_meta( $id, '_listora_review_photo', true ) && wp_delete_attachment( $id, true ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Void adapter for the daily-cleanup action.
	 *
	 * `purge_orphans()` returns per-table counts because `wp listora cleanup`
	 * reports them. An action callback must return nothing, so the cron path
	 * goes through here instead of hooking the counting method directly.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function purge_orphans_cron(): void {
		$this->purge_orphans();
	}

	/**
	 * Purge rows whose listing no longer exists (backfill for sites that
	 * hard-deleted listings before 1.4.1 shipped this cascade).
	 *
	 * Post IDs are never reused, so any listing_id without a wp_posts row is
	 * a permanent orphan. Called from `wp listora cleanup`.
	 *
	 * @return array<string, int> Table (unprefixed) => rows deleted.
	 */
	public function purge_orphans() {
		global $wpdb;
		$prefix  = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$deleted = array();

		// Orphaned vote rows first (parent review's listing is gone), then
		// votes whose review row itself is gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- backfill over constant-built custom tables.
		$deleted['review_votes'] = (int) $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
			"DELETE rv FROM {$prefix}review_votes rv
			 LEFT JOIN {$prefix}reviews r ON rv.review_id = r.id
			 LEFT JOIN {$wpdb->posts} p ON r.listing_id = p.ID
			 WHERE r.id IS NULL OR p.ID IS NULL"
		);

		foreach ( self::DATA_TABLES as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
			$deleted[ $table ] = (int) $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"DELETE t FROM {$prefix}{$table} t LEFT JOIN {$wpdb->posts} p ON t.listing_id = p.ID WHERE p.ID IS NULL"
			);
		}

		/**
		 * Fires after Free has purged orphaned listing-scoped rows.
		 *
		 * Pro listens here to purge orphans from its own listing-scoped
		 * tables during the same `wp listora cleanup` run.
		 *
		 * @since 1.4.1
		 */
		do_action( 'wb_listora_purge_orphaned_listing_data' );

		return $deleted;
	}

	/**
	 * Delete the images a permanently-deleted listing owned.
	 *
	 * wp_delete_post() leaves attachments (rows and files) behind, so uploads
	 * would grow forever. Runs on permanent delete only. The listing's own
	 * images are its featured image, gallery meta and anything parented to it,
	 * read before the delete removes the meta. An image another listing still
	 * uses is never deleted.
	 *
	 * @since 1.7.0
	 *
	 * @param int $post_id Listing being permanently deleted.
	 * @return void
	 */
	private static function delete_listing_media( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id < 1 ) {
			return;
		}

		/**
		 * Filter whether a listing's images are deleted along with it.
		 *
		 * Return false to keep them — they become unattached Media Library
		 * items, which is exactly the behaviour before 1.7.0.
		 *
		 * @since 1.7.0
		 *
		 * @param bool $delete  Whether to delete the listing's images.
		 * @param int  $post_id Listing being permanently deleted.
		 */
		if ( ! apply_filters( 'wb_listora_delete_listing_media', true, $post_id ) ) {
			return;
		}

		$ids = array();

		$featured = (int) get_post_thumbnail_id( $post_id );
		if ( $featured > 0 ) {
			$ids[] = $featured;
		}

		$gallery = Meta_Handler::get_value( $post_id, 'gallery' );
		if ( is_array( $gallery ) ) {
			foreach ( $gallery as $gallery_id ) {
				$ids[] = absint( $gallery_id );
			}
		}

		// Anything parented to the listing — custom image fields included,
		// which are in neither the thumbnail nor the gallery.
		$children = get_children(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'attachment',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);
		if ( is_array( $children ) ) {
			foreach ( $children as $child ) {
				// 'fields' => 'ids' yields ints, but get_children()'s return shape
				// follows that argument. Reading ->ID when handed objects keeps a
				// later change to 'fields' from turning absint() loose on a
				// WP_Post -- in code whose next step is deleting what it collects.
				$ids[] = absint( is_object( $child ) ? $child->ID : $child );
			}
		}

		// Custom image/file fields the listing TYPE defines — a Company Logo, a
		// brochure, a second gallery. These live in neither _thumbnail_id nor
		// the built-in gallery meta.
		//
		// Read from the field definitions rather than leaning on post_parent,
		// and that is the whole point: parenting only starts at a listing's
		// next save, so on every install upgrading to 1.7.0 the existing
		// listings have post_parent 0. get_children() finds nothing for them.
		// Without this the feature would work on new listings and silently do
		// nothing on the entire back catalogue of every live site — and it
		// would have needed a data migration to fix, which this avoids.
		$type_terms = wp_get_object_terms( $post_id, 'listora_listing_type', array( 'fields' => 'slugs' ) );
		$type_slug  = ( ! is_wp_error( $type_terms ) && ! empty( $type_terms ) ) ? $type_terms[0] : '';

		if ( '' !== $type_slug ) {
			$listing_type = Listing_Type_Registry::instance()->get( $type_slug );

			if ( $listing_type ) {
				foreach ( $listing_type->get_all_fields() as $field ) {
					if ( ! in_array( $field->get_type(), array( 'file', 'image', 'gallery' ), true ) ) {
						continue;
					}

					// file is a scalar id, gallery an array — (array) covers both.
					foreach ( (array) Meta_Handler::get_value( $post_id, $field->get_key() ) as $field_value ) {
						$ids[] = absint( $field_value );
					}
				}
			}
		}

		$ids = array_filter( array_unique( $ids ) );
		if ( empty( $ids ) ) {
			return;
		}

		$deleted = array();

		$owner = (int) get_post_field( 'post_author', $post_id );

		foreach ( $ids as $attachment_id ) {
			// When in doubt, keep the file: a leftover can be removed by hand, a deleted one is gone.
			if ( ! self::uploaded_for_listing( $attachment_id, $post_id, $owner ) || self::attachment_used_elsewhere( $attachment_id, $post_id ) ) {
				continue;
			}

			if ( wp_delete_attachment( $attachment_id, true ) ) {
				$deleted[] = $attachment_id;
			}
		}

		/**
		 * Fires after a deleted listing's images have been removed.
		 *
		 * @since 1.7.0
		 *
		 * @param int   $post_id    Listing that was deleted.
		 * @param array $deleted    Attachment IDs actually deleted.
		 * @param array $considered Every attachment ID considered.
		 */
		do_action( 'wb_listora_listing_media_deleted', $post_id, $deleted, $ids );
	}

	/**
	 * Whether a file was uploaded for this listing, so it may go with it.
	 *
	 * The listing's owner must have uploaded it, and either Listora took the
	 * upload (the member uploader or an import, marked UPLOAD_META) or the owner
	 * has no Media Library of their own and the file belongs to no other post.
	 * A file picked from the Media Library is never deleted.
	 *
	 * @since 2.1.3
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $post_id       Listing being deleted.
	 * @param int $owner         Listing author.
	 * @return bool
	 */
	private static function uploaded_for_listing( int $attachment_id, int $post_id, int $owner ): bool {
		$file = get_post( $attachment_id );
		if ( ! $file || 'attachment' !== $file->post_type || $owner <= 0 || (int) $file->post_author !== $owner ) {
			return false;
		}
		if ( $file->post_parent && (int) $file->post_parent !== $post_id ) {
			return false;
		}
		$ours = '' !== (string) get_post_meta( $attachment_id, self::UPLOAD_META, true )
			// Member uploads have carried this since 2.1.2.
			|| '' !== (string) get_post_meta( $attachment_id, \WBListora\Plugin::MEMBER_MEDIA_META, true );
		return $ours || ! user_can( $owner, 'upload_files' );
	}

	/**
	 * Whether a Listora table row under another listing holds the file: a service image or gallery, a review photo,
	 * a claim proof. List columns hold JSON or comma lists of ids; spaces, brackets and quotes are stripped before
	 * the match.
	 *
	 * Ponytail: the list columns scan their table; it runs only for files about to be deleted.
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $exclude_id    The listing being deleted (0: none).
	 * @return bool
	 */
	private static function used_in_tables( int $attachment_id, int $exclude_id ): bool {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$needle = '%,' . $attachment_id . ',%';
		$list   = static fn( string $col ): string => "CONCAT( ',', REPLACE( REPLACE( REPLACE( REPLACE( {$col}, '[', '' ), ']', '' ), ' ', '' ), '\"', '' ), ',' ) LIKE %s";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- plugin tables; $list is a fixed fragment with its own placeholder.
		return (bool) ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$prefix}services WHERE listing_id <> %d AND ( image_id = %d OR ( gallery <> '' AND {$list( 'gallery' )} ) ) LIMIT 1", $exclude_id, $attachment_id, $needle ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$prefix}reviews WHERE listing_id <> %d AND photos <> '' AND {$list( 'photos' )} LIMIT 1", $exclude_id, $needle ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$prefix}claims WHERE listing_id <> %d AND proof_files <> '' AND {$list( 'proof_files' )} LIMIT 1", $exclude_id, $needle ) ) );
		// phpcs:enable
	}

	/**
	 * Is this attachment used by anything other than the listing going away?
	 *
	 * Checks post, user and term meta, content and options; any match keeps the file.
	 *
	 * Ponytail: the content and meta searches scan; they run only for files that
	 * passed uploaded_for_listing(), on permanent delete.
	 *
	 * @since 1.7.0
	 *
	 * @param int $attachment_id Attachment being considered for deletion.
	 * @param int $exclude_id    The listing being deleted.
	 * @return bool
	 */
	public static function attachment_used_elsewhere( $attachment_id, $exclude_id ) {
		global $wpdb;

		$id     = (string) (int) $attachment_id;
		$serial = '%' . $wpdb->esc_like( 'i:' . $id . ';' ) . '%';
		$quoted = '%' . $wpdb->esc_like( '"' . $id . '"' ) . '%';
		$list   = 'FIND_IN_SET( %s, meta_value ) > 0 OR meta_value LIKE %s OR meta_value LIKE %s';

		// The file's path without its extension also matches every resized copy.
		$path  = (string) get_post_meta( (int) $attachment_id, '_wp_attached_file', true );
		$stem  = '' !== $path ? '%' . $wpdb->esc_like( preg_replace( '/\.[^.\/]+$/', '', $path ) ) . '%' : '';
		$class = '%' . $wpdb->esc_like( 'wp-image-' . $id . '"' ) . '%';
		$next  = '%' . $wpdb->esc_like( 'wp-image-' . $id . ' ' ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is a fixed fragment with its own placeholders.
		$used = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE post_id NOT IN ( %d, %d ) AND meta_key NOT IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_edit_last', '_edit_lock' ) AND ( {$list} ) LIMIT 1", $exclude_id, $attachment_id, $id, $serial, $quoted ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->usermeta} WHERE {$list} LIMIT 1", $id, $serial, $quoted ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->termmeta} WHERE meta_key NOT IN ( '_listora_allowed_features', '_listora_allowed_categories' ) AND ( {$list} ) LIMIT 1", $id, $serial, $quoted ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE ID <> %d AND ( %d = 0 OR post_parent <> %d ) AND post_type NOT IN ( 'revision', 'attachment' ) AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) LIMIT 1", $exclude_id, $exclude_id, $exclude_id, $class, $next, '' !== $stem ? $stem : $class ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE ( option_name IN ( 'site_icon', 'site_logo' ) AND option_value = %s ) OR ( option_name LIKE %s AND option_value LIKE %s ) LIMIT 1", $id, $wpdb->esc_like( 'widget_' ) . '%', '' !== $stem ? $stem : $class ) )
			|| (int) get_theme_mod( 'custom_logo' ) === (int) $attachment_id
			|| self::used_in_tables( (int) $attachment_id, (int) $exclude_id );
		// phpcs:enable

		/**
		 * Whether a file about to be deleted with a listing is in use somewhere
		 * Listora cannot see, such as a plugin's own table. Return true to keep it.
		 *
		 * @since 2.1.3
		 *
		 * @param bool $used          Whether Listora found a use.
		 * @param int  $attachment_id Attachment.
		 * @param int  $exclude_id    Listing being deleted.
		 */
		return (bool) apply_filters( 'wb_listora_attachment_in_use', $used, (int) $attachment_id, (int) $exclude_id );
	}
}
