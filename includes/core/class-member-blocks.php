<?php
/**
 * Member-to-member blocking (App Store Guideline 1.2 requires it alongside reporting).
 *
 * Not suspension: {@see Member_Suspension} is the owner stopping someone
 * posting; this is one member hiding another from their own view.
 * - Covers reviews, review replies and direct contact; NOT listings, which
 *   are businesses, so hiding them would only cost the blocker real results.
 * - Mutual: `is_blocked_pair()` is symmetric, since one-way blocking lets the
 *   blocked party keep following the blocker. Read sites use it.
 * - Admin and moderator views are never filtered.
 *
 * @package WBListora\Core
 * @since   1.5.0
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Member-to-member blocking.
 */
class Member_Blocks {

	/**
	 * User meta holding the blocker's list of blocked user IDs.
	 *
	 * Stored on the BLOCKER so the common read — "who has this viewer blocked?"
	 * — is a single user-meta hit that WordPress has already primed with the
	 * session. The reverse question is answered by the symmetric helper rather
	 * than by a second list that could drift out of step with this one.
	 *
	 * @var string
	 */
	const META_BLOCKED = '_listora_blocked_members';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'deleted_user', array( $this, 'purge_deleted_user' ), 10, 1 );
	}

	/**
	 * The IDs a member has blocked.
	 *
	 * @param int $user_id Blocker. Defaults to the current user.
	 * @return int[]
	 */
	public static function blocked_by( int $user_id = 0 ): array {
		$user_id = $user_id ? $user_id : get_current_user_id();

		if ( $user_id <= 0 ) {
			return array();
		}

		$ids = self::stored( $user_id );

		/**
		 * Filters the list of members a given member has blocked.
		 *
		 * For reading only: what a listener adds is hidden, never saved as the member's own block.
		 *
		 * @since 1.5.0
		 *
		 * @param int[] $ids     Blocked user IDs.
		 * @param int   $user_id The blocker.
		 */
		return array_values( array_unique( array_filter( (array) apply_filters( 'wb_listora_blocked_members', $ids, $user_id ) ) ) );
	}

	/**
	 * The list as saved, without the filter. Every write starts from this one.
	 *
	 * @param int $user_id Blocker.
	 * @return int[]
	 */
	private static function stored( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::META_BLOCKED, true );

		return is_array( $raw ) ? array_map( 'intval', $raw ) : array();
	}

	/**
	 * Whether these two members are blocked from each other, in EITHER direction.
	 *
	 * Symmetric on purpose — see the class docblock. Every display decision uses
	 * this, never `blocked_by()` alone.
	 *
	 * @param int $viewer Person doing the looking.
	 * @param int $author Person whose content it is.
	 * @return bool
	 */
	public static function is_blocked_pair( int $viewer, int $author ): bool {
		if ( $viewer <= 0 || $author <= 0 || $viewer === $author ) {
			return false;
		}

		return in_array( $author, self::blocked_by( $viewer ), true )
			|| in_array( $viewer, self::blocked_by( $author ), true );
	}

	/**
	 * Every ID to hide from this viewer: people they blocked, plus people who
	 * blocked them.
	 *
	 * The second half needs a meta query, so the result is memoised per request —
	 * a listing page asks this once per review otherwise.
	 *
	 * @param int $viewer Viewer. Defaults to the current user.
	 * @return int[]
	 */
	public static function hidden_from( int $viewer = 0 ): array {
		$cache = &self::memo();

		$viewer = $viewer ? $viewer : get_current_user_id();

		if ( $viewer <= 0 ) {
			return array();
		}

		if ( isset( $cache[ $viewer ] ) ) {
			return $cache[ $viewer ];
		}

		global $wpdb;

		$outgoing = self::blocked_by( $viewer );

		// Who has blocked this viewer. Serialised meta means a LIKE, which is
		// why this is memoised; the alternative is a join table, and a member's
		// block list is small enough that a table is not worth the migration.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LIKE scan of user meta keys has no WP API
		$incoming = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
				self::META_BLOCKED,
				'%' . $wpdb->esc_like( ':' . $viewer . ';' ) . '%'
			)
		);

		// The LIKE is a coarse pre-filter — `i:5;` also matches an ARRAY INDEX
		// of 5, not just the value — so every candidate is confirmed against the
		// real list before it counts.
		$confirmed = array();
		foreach ( array_map( 'intval', $incoming ) as $candidate ) {
			if ( in_array( $viewer, self::blocked_by( $candidate ), true ) ) {
				$confirmed[] = $candidate;
			}
		}

		$cache[ $viewer ] = array_values( array_unique( array_merge( $outgoing, $confirmed ) ) );

		return $cache[ $viewer ];
	}

	/**
	 * Per-request memo for {@see self::hidden_from()}.
	 *
	 * A by-reference static rather than a local one, so {@see self::flush()} can
	 * clear it. Without that, blocking and then reading in the SAME request
	 * returns the pre-block list — the read is served from a memo populated
	 * before the block existed. Rare in production, where the block and the next
	 * page load are different requests, but it is still a wrong answer and it
	 * makes the behaviour untestable.
	 *
	 * @return array<int,int[]>
	 */
	private static function &memo(): array {
		static $cache = array();

		return $cache;
	}

	/**
	 * Drop the memoised hidden-from lists.
	 *
	 * Called whenever the block graph changes.
	 *
	 * @return void
	 */
	public static function flush(): void {
		$cache = &self::memo();
		$cache = array();
	}

	/**
	 * Block a member.
	 *
	 * @param int $user_id Blocker.
	 * @param int $target  Person being blocked.
	 * @return true|\WP_Error
	 */
	public static function block( int $user_id, int $target ) {
		if ( $user_id <= 0 || $target <= 0 ) {
			return new \WP_Error( 'listora_invalid_block', __( 'Invalid member.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		if ( $user_id === $target ) {
			return new \WP_Error( 'listora_block_self', __( 'You cannot block yourself.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		if ( ! get_user_by( 'id', $target ) ) {
			return new \WP_Error( 'listora_block_no_user', __( 'That member no longer exists.', 'wb-listora' ), array( 'status' => 404 ) );
		}

		$ids = self::stored( $user_id );

		if ( ! in_array( $target, $ids, true ) ) {
			$ids[] = $target;
			update_user_meta( $user_id, self::META_BLOCKED, array_values( $ids ) );
		}

		self::flush();

		/**
		 * Fires after one member blocks another.
		 *
		 * @since 1.5.0
		 *
		 * @param int $user_id Blocker.
		 * @param int $target  Blocked member.
		 */
		do_action( 'wb_listora_member_blocked', $user_id, $target );

		return true;
	}

	/**
	 * Unblock a member.
	 *
	 * @param int $user_id Blocker.
	 * @param int $target  Person being unblocked.
	 * @return true|\WP_Error
	 */
	public static function unblock( int $user_id, int $target ) {
		if ( $user_id <= 0 || $target <= 0 ) {
			return new \WP_Error( 'listora_invalid_block', __( 'Invalid member.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		$ids  = self::stored( $user_id );
		$next = array_values( array_diff( $ids, array( $target ) ) );

		if ( $next ) {
			update_user_meta( $user_id, self::META_BLOCKED, $next );
		} else {
			delete_user_meta( $user_id, self::META_BLOCKED );
		}

		self::flush();

		/**
		 * Fires after one member unblocks another.
		 *
		 * @since 1.5.0
		 *
		 * @param int $user_id Blocker.
		 * @param int $target  Unblocked member.
		 */
		do_action( 'wb_listora_member_unblocked', $user_id, $target );

		return true;
	}

	/**
	 * Whether the viewer may contact this member.
	 *
	 * Used by the contact and lead forms. A block has to stop the message as
	 * well as the content, or the person you blocked can still reach your inbox.
	 *
	 * @param int $viewer Sender.
	 * @param int $target Recipient.
	 * @return bool
	 */
	public static function can_contact( int $viewer, int $target ): bool {
		return ! self::is_blocked_pair( $viewer, $target );
	}

	/**
	 * Drop a deleted user from everyone's block list.
	 *
	 * Without this the meta keeps a dangling id forever, and — because ids are
	 * reused by some hosts on restore — a future member could inherit a block
	 * they never earned.
	 *
	 * @param int $user_id Deleted user.
	 * @return void
	 */
	public function purge_deleted_user( $user_id ): void {
		global $wpdb;

		$user_id = (int) $user_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LIKE scan of user meta keys has no WP API
		$holders = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
				self::META_BLOCKED,
				'%' . $wpdb->esc_like( ':' . $user_id . ';' ) . '%'
			)
		);

		foreach ( array_map( 'intval', $holders ) as $holder ) {
			if ( in_array( $user_id, self::stored( $holder ), true ) ) {
				self::unblock( $holder, $user_id );
			}
		}

		delete_user_meta( $user_id, self::META_BLOCKED );
	}
}
