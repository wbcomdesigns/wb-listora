<?php
/**
 * Leads: every message sent to a listing owner through the contact form.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The one store for contact-form leads. The form saves here and emails the
 * owner; the owner's dashboard, the admin Leads screen and REST read here.
 */
class Leads {

	/**
	 * Table name without the site and plugin prefixes.
	 */
	const TABLE = 'leads';

	/**
	 * Option holding how many months leads are kept (0 = until deleted).
	 */
	const RETENTION_OPTION = 'wb_listora_lead_retention_months';

	/**
	 * Default retention, in months.
	 */
	const DEFAULT_RETENTION = 12;

	/**
	 * Register cleanup and privacy hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action(
			'wb_listora_daily_cleanup',
			static function (): void {
				self::prune();
			}
		);
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		// A claim or an author change hands the listing's leads to the new owner.
		add_action( 'post_updated', array( __CLASS__, 'follow_owner' ), 10, 3 );
	}

	/**
	 * Move a listing's leads to its new author.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $after   Post after the update.
	 * @param \WP_Post $before  Post before the update.
	 * @return void
	 */
	public static function follow_owner( $post_id, $after, $before ): void {
		if ( 'listora_listing' !== $after->post_type || (int) $after->post_author === (int) $before->post_author ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table write.
		$wpdb->update( self::table(), array( 'owner_id' => (int) $after->post_author ), array( 'listing_id' => (int) $post_id ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . self::TABLE;
	}

	/**
	 * Create or update the table (activation and upgrade).
	 *
	 * @return void
	 */
	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id          bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			listing_id  bigint(20) unsigned NOT NULL,
			owner_id    bigint(20) unsigned NOT NULL,
			sender_id   bigint(20) unsigned NOT NULL DEFAULT 0,
			name        varchar(191) NOT NULL DEFAULT '',
			email       varchar(191) NOT NULL DEFAULT '',
			phone       varchar(50) NOT NULL DEFAULT '',
			message     text NOT NULL,
			created_at  datetime NOT NULL,
			reply       text DEFAULT NULL,
			replied_at  datetime DEFAULT NULL,
			replied_by  bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY idx_owner_created (owner_id, created_at),
			KEY idx_listing_created (listing_id, created_at),
			KEY idx_created (created_at),
			KEY idx_email (email)
		) ENGINE=InnoDB {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Save a lead.
	 *
	 * @param int                  $listing_id Listing ID.
	 * @param array<string, mixed> $lead       name, email, phone, message.
	 * @return int Lead ID, 0 when it could not be saved.
	 */
	public static function record( int $listing_id, array $lead ): int {
		global $wpdb;
		$post = get_post( $listing_id );
		if ( ! $post ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table write.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'listing_id' => $listing_id,
				'owner_id'   => (int) $post->post_author,
				'sender_id'  => get_current_user_id(),
				'name'       => mb_substr( sanitize_text_field( (string) ( $lead['name'] ?? '' ) ), 0, 191 ),
				'email'      => mb_substr( sanitize_email( (string) ( $lead['email'] ?? '' ) ), 0, 191 ),
				'phone'      => mb_substr( sanitize_text_field( (string) ( $lead['phone'] ?? '' ) ), 0, 50 ),
				'message'    => wb_listora_clean_text( $lead['message'] ?? '' ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * One page of leads with the total, newest first by default.
	 *
	 * @param array<string, mixed> $args owner_id, listing_id, search, after, before
	 *                                   (UTC 'Y-m-d H:i:s'), order (ASC|DESC), limit, offset.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$values = array();
		foreach ( array( 'owner_id', 'listing_id' ) as $column ) {
			if ( ! empty( $args[ $column ] ) ) {
				$where[]  = "{$column} = %d";
				$values[] = (int) $args[ $column ];
			}
		}
		if ( ! empty( $args['after'] ) ) {
			$where[]  = 'created_at >= %s';
			$values[] = (string) $args['after'];
		}
		if ( ! empty( $args['before'] ) ) {
			$where[]  = 'created_at < %s';
			$values[] = (string) $args['before'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '( name LIKE %s OR email LIKE %s OR message LIKE %s )';
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
		}
		$where_sql = implode( ' AND ', $where );
		$order     = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$limit     = max( 1, min( 100, (int) ( $args['limit'] ?? 20 ) ) );
		$offset    = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$table     = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where_sql holds only placeholders; table and order are fixed.
		$total = (int) $wpdb->get_var( $values ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $values ) : "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY created_at {$order}, id {$order} LIMIT %d OFFSET %d", array_merge( $values, array( $limit, $offset ) ) ),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'rows'  => array_map( array( __CLASS__, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Listings that received leads for an owner, for the filter.
	 *
	 * @param int $owner_id Owner user ID.
	 * @return int[]
	 */
	public static function listing_ids_for_owner( int $owner_id ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, idx_owner_created.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT listing_id FROM {$table} WHERE owner_id = %d LIMIT 200", $owner_id ) ) );
	}

	/**
	 * One lead by ID.
	 *
	 * @param int $id Lead ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table read.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Delete one lead.
	 *
	 * @param int $id Lead ID.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table write.
		return (bool) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * An owner's unanswered leads since a time: how many, and the newest one.
	 *
	 * @param int    $owner_id Owner user ID.
	 * @param string $after    UTC 'Y-m-d H:i:s', inclusive.
	 * @param string $before   UTC 'Y-m-d H:i:s', exclusive.
	 * @return array{count: int, latest: array<string, mixed>|null}
	 */
	public static function waiting( int $owner_id, string $after, string $before ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, idx_owner_created.
		$count  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE owner_id = %d AND created_at >= %s AND created_at < %s AND replied_at IS NULL", $owner_id, $after, $before ) );
		$latest = $count ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE owner_id = %d AND created_at >= %s AND created_at < %s AND replied_at IS NULL ORDER BY created_at DESC LIMIT 1", $owner_id, $after, $before ), ARRAY_A ) : null;
		// phpcs:enable
		return array(
			'count'  => $count,
			'latest' => $latest ? self::shape( $latest ) : null,
		);
	}

	/**
	 * Longest reply accepted, in characters.
	 */
	const MAX_REPLY = 5000;

	/**
	 * Email a reply to the person who sent the lead, and keep it on the lead.
	 *
	 * The one path for every surface: the admin Leads drawer, the member
	 * dashboard and POST /leads/{id}/reply.
	 *
	 * @param int    $id      Lead ID.
	 * @param string $reply   Reply text.
	 * @param int    $user_id Who is replying.
	 * @return array<string, mixed>|\WP_Error The updated lead.
	 */
	public static function reply( int $id, string $reply, int $user_id ) {
		global $wpdb;
		$lead = self::get( $id );
		if ( ! $lead ) {
			return new \WP_Error( 'listora_lead_not_found', __( 'This lead no longer exists.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		if ( ! self::user_can_manage( $lead, $user_id ) ) {
			return new \WP_Error( 'listora_lead_forbidden', __( 'Only the listing owner can reply to this lead.', 'wb-listora' ), array( 'status' => 403 ) );
		}
		$reply = trim( wb_listora_clean_text( $reply ) );
		if ( '' === $reply ) {
			return new \WP_Error( 'listora_lead_reply_empty', __( 'Write a reply first.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $reply ) > self::MAX_REPLY ) {
			/* translators: %s: maximum number of characters. */
			return new \WP_Error( 'listora_lead_reply_long', sprintf( _n( 'Keep the reply under %s character.', 'Keep the reply under %s characters.', self::MAX_REPLY, 'wb-listora' ), number_format_i18n( self::MAX_REPLY ) ), array( 'status' => 400 ) );
		}
		if ( ! is_email( (string) $lead['email'] ) ) {
			return new \WP_Error( 'listora_lead_no_email', __( 'This lead has no valid email address to reply to.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		// A reply is email from this site to an address a visitor typed. Site managers are trusted.
		if ( ! user_can( $user_id, 'manage_listora_settings' ) ) {
			// Writing to yourself through your own listing is not a conversation.
			if ( (int) ( $lead['sender_id'] ?? 0 ) === $user_id ) {
				return new \WP_Error( 'listora_lead_reply_own', __( 'This message was sent from your own account, so it cannot be replied to here.', 'wb-listora' ), array( 'status' => 403 ) );
			}
			$spam = \WBListora\Anti_Spam::check_member_text( 'lead_reply', '', $reply );
			if ( is_wp_error( $spam ) ) {
				return $spam;
			}

			$limit = \WBListora\Rate_Limiter::check_target( 'lead_reply_address', (string) $lead['email'], $user_id );
			$limit = is_wp_error( $limit ) ? $limit : \WBListora\Rate_Limiter::check( 'lead_reply', $user_id );
			if ( is_wp_error( $limit ) ) {
				return new \WP_Error( 'listora_lead_reply_limit', __( 'You have sent too many replies for now. Try again tomorrow, or reply from your own email.', 'wb-listora' ), (array) $limit->get_error_data() );
			}
		}

		/**
		 * Send a lead reply. Free's Notifications sends it; return true once sent.
		 *
		 * @since 2.1.3
		 *
		 * @param bool                 $sent    Whether it was sent. Default false.
		 * @param array<string, mixed> $lead    Lead.
		 * @param string               $reply   Reply text.
		 * @param int                  $user_id Who replied.
		 */
		if ( ! apply_filters( 'wb_listora_send_lead_reply', false, $lead, $reply, $user_id ) ) {
			return new \WP_Error( 'listora_lead_reply_not_sent', __( 'The reply could not be sent. Check Tools > Email Log, or reply from your own email.', 'wb-listora' ), array( 'status' => 502 ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table write.
		$wpdb->update(
			self::table(),
			array(
				'reply'      => $reply,
				'replied_at' => current_time( 'mysql', true ),
				'replied_by' => $user_id,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d' ),
			array( '%d' )
		);

		/**
		 * After a reply to a lead was sent and saved.
		 *
		 * @since 2.1.3
		 *
		 * @param int    $id      Lead ID.
		 * @param string $reply   Reply text.
		 * @param int    $user_id Who replied.
		 */
		do_action( 'wb_listora_lead_replied', $id, $reply, $user_id );

		return self::get( $id ) ?? $lead;
	}

	/**
	 * Whether a user may read or delete a lead: its listing's owner, or a site manager.
	 *
	 * @param array<string, mixed> $lead    Lead.
	 * @param int                  $user_id User ID.
	 * @return bool
	 */
	public static function user_can_manage( array $lead, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		// The listing's current author, not the one stored when it was sent.
		$post = get_post( (int) $lead['listing_id'] );
		return ( $post && (int) $post->post_author === $user_id ) || user_can( $user_id, 'manage_listora_settings' );
	}

	/**
	 * Retention in months; 0 keeps leads until they are deleted.
	 *
	 * @return int
	 */
	public static function retention_months(): int {
		$months = (int) get_option( self::RETENTION_OPTION, self::DEFAULT_RETENTION );
		return array_key_exists( $months, self::retention_choices() ) ? $months : self::DEFAULT_RETENTION;
	}

	/**
	 * Keep leads this long from now on, and delete the older ones. The screen and the API share it.
	 *
	 * @since 2.3.0
	 *
	 * @param int $months One of retention_choices().
	 * @return void
	 */
	public static function set_retention( int $months ): void {
		update_option( self::RETENTION_OPTION, $months, false );
		self::prune();
	}

	/**
	 * Retention choices for the Leads screen.
	 *
	 * @return array<int, string> Months => label.
	 */
	public static function retention_choices(): array {
		return array(
			3  => __( '3 months', 'wb-listora' ),
			6  => __( '6 months', 'wb-listora' ),
			12 => __( '12 months', 'wb-listora' ),
			24 => __( '24 months', 'wb-listora' ),
			0  => __( 'Until deleted', 'wb-listora' ),
		);
	}

	/**
	 * Delete leads older than the retention period (daily cron).
	 *
	 * @return int Rows deleted.
	 */
	public static function prune(): int {
		$months = self::retention_months();
		if ( $months <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', (int) strtotime( "-{$months} months" ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, idx_created.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Register the privacy exporter: leads a person sent, by their email.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( $exporters ) {
		$exporters['wb-listora-leads'] = array(
			'exporter_friendly_name' => sprintf( /* translators: %s: product name */ __( '%s contact messages', 'wb-listora' ), wb_listora_brand_name() ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the privacy eraser for the same messages.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( $erasers ) {
		$erasers['wb-listora-leads'] = array(
			'eraser_friendly_name' => sprintf( /* translators: %s: product name */ __( '%s contact messages', 'wb-listora' ), wb_listora_brand_name() ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export one page (100) of messages sent from an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$table  = self::table();
		$sender = self::sender_id( (string) $email );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, idx_email.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s OR ( sender_id > 0 AND sender_id = %d ) ORDER BY id ASC LIMIT 100 OFFSET %d", (string) $email, $sender, ( max( 1, (int) $page ) - 1 ) * 100 ), ARRAY_A );
		$data = array();
		foreach ( (array) $rows as $row ) {
			$reply  = empty( $row['replied_at'] ) ? array() : array(
				array(
					'name'  => __( 'Reply sent to you', 'wb-listora' ),
					'value' => (string) $row['reply'],
				),
				array(
					'name'  => __( 'Replied', 'wb-listora' ),
					'value' => wb_listora_date_label( (string) $row['replied_at'], '', 'Y-m-d H:i:s' ),
				),
			);
			$data[] = array(
				'group_id'    => 'wb-listora-leads',
				'group_label' => sprintf( /* translators: %s: product name */ __( '%s contact messages', 'wb-listora' ), wb_listora_brand_name() ),
				'item_id'     => 'wb-listora-lead-' . (int) $row['id'],
				'data'        => array_merge(
					array(
						array(
							'name'  => __( 'Listing', 'wb-listora' ),
							'value' => get_the_title( (int) $row['listing_id'] ),
						),
						array(
							'name'  => __( 'Name', 'wb-listora' ),
							'value' => $row['name'],
						),
						array(
							'name'  => __( 'Phone', 'wb-listora' ),
							'value' => $row['phone'],
						),
						array(
							'name'  => __( 'Message', 'wb-listora' ),
							'value' => $row['message'],
						),
						array(
							'name'  => __( 'Sent', 'wb-listora' ),
							'value' => wb_listora_date_label( (string) $row['created_at'], '', 'Y-m-d H:i:s' ),
						),
					),
					$reply
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( (array) $rows ) < 100,
		);
	}

	/**
	 * Erase the sender's details from every message sent from an email address. The messages stay with the listing
	 * owner, from "Deleted account", the same as when the account is deleted.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Unused; everything goes in one pass.
	 * @return array{items_removed: int, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page );
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table write.
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET sender_id = 0, name = '', email = '', phone = '' WHERE email = %s OR ( sender_id > 0 AND sender_id = %d )", (string) $email, self::sender_id( (string) $email ) ) );
		return array(
			'items_removed'  => $changed,
			'items_retained' => $changed > 0,
			'messages'       => $changed ? array( __( 'Messages sent to listing owners stay with them, from a deleted account, without the name, email or phone.', 'wb-listora' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * The member account behind an email, so messages sent while signed in
	 * under another address are found too.
	 *
	 * @param string $email Email.
	 * @return int User ID, 0 when none.
	 */
	private static function sender_id( string $email ): int {
		$user = get_user_by( 'email', $email );
		return $user ? (int) $user->ID : 0;
	}

	/**
	 * One page of the messages a departing member sent, signed in or not (matched by their email): they stay with the
	 * listing owner, from "Deleted account" (no name, email, phone or user id).
	 *
	 * @since 2.3.1
	 *
	 * @param int    $user_id The member.
	 * @param int    $limit   Rows.
	 * @param string $email   The member's email, for messages sent while signed out.
	 * @return int Rows changed.
	 */
	public static function anonymize_sender( int $user_id, int $limit, string $email = '' ): int {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET sender_id = 0, name = '', email = '', phone = '' WHERE ( sender_id > 0 AND sender_id = %d ) OR ( %s <> '' AND email = %s ) LIMIT %d", $user_id, $email, $email, $limit ) );
	}

	/**
	 * Whether a member, or their email, sent a message that still carries their details.
	 *
	 * @since 2.3.1
	 *
	 * @param int    $user_id The member.
	 * @param string $email   Their email.
	 * @return bool
	 */
	public static function has_sender( int $user_id, string $email ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, idx_email.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE ( sender_id > 0 AND sender_id = %d ) OR ( %s <> '' AND email = %s ) LIMIT 1", $user_id, $email, $email ) );
	}

	/**
	 * Typed lead row with the listing title and local time.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		// A sender who deleted their account: the message stays in the owner's inbox, from "Deleted account".
		if ( '' === (string) $row['name'] && '' === (string) $row['email'] ) {
			$row['name'] = __( 'Deleted account', 'wb-listora' );
		}
		return array(
			'id'            => (int) $row['id'],
			'listing_id'    => (int) $row['listing_id'],
			'listing_title' => wp_specialchars_decode( get_the_title( (int) $row['listing_id'] ), ENT_QUOTES ), // decode-ok: plain text for email and REST; admin prints it with esc_html().
			'owner_id'      => (int) $row['owner_id'],
			'sender_id'     => (int) $row['sender_id'],
			'name'          => (string) $row['name'],
			'email'         => (string) $row['email'],
			'phone'         => (string) $row['phone'],
			'message'       => (string) $row['message'],
			'created_at'    => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['created_at'] . ' UTC' ) ),
			'created_local' => wb_listora_date_label( (string) $row['created_at'], '', 'Y-m-d H:i:s' ),
			// The latest reply sent from the site; every send is also in the Email Log.
			'reply'         => (string) ( $row['reply'] ?? '' ),
			'replied_at'    => empty( $row['replied_at'] ) ? '' : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['replied_at'] . ' UTC' ) ),
			'replied_by'    => (int) ( $row['replied_by'] ?? 0 ),
		);
	}
}
