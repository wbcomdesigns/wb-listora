<?php
/**
 * Listora > Listings > Leads: every contact-form message on the site.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

defined( 'ABSPATH' ) || exit;

use WBListora\Core\Leads;

/**
 * Admin Leads screen and its admin-post actions.
 */
class Leads_Page {

	/**
	 * Screen slug.
	 */
	const SLUG = 'listora-leads';

	/**
	 * Period views => days.
	 */
	const PERIODS = array(
		'7d'  => 7,
		'30d' => 30,
		'90d' => 90,
	);

	/**
	 * Delete a lead or save retention (admin-post, nonce + capability).
	 *
	 * @return void
	 */
	public static function handle_action(): void {
		if ( ! current_user_can( 'manage_listora_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage leads.', 'wb-listora' ), 403 );
		}
		check_admin_referer( 'wb_listora_leads' );
		$do     = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$notice = '';
		if ( 'delete' === $do && isset( $_REQUEST['id'] ) ) {
			$notice = Leads::delete( absint( $_REQUEST['id'] ) ) ? 'deleted' : '';
		} elseif ( 'reply' === $do && isset( $_POST['id'], $_POST['reply'] ) ) {
			$result = Leads::reply( absint( $_POST['id'] ), (string) wp_unslash( $_POST['reply'] ), get_current_user_id() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Leads::reply() sanitizes.
			if ( is_wp_error( $result ) ) {
				set_transient( 'wb_listora_lead_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
				$notice = 'reply_error';
			} else {
				$notice = 'replied';
			}
		} elseif ( 'retention' === $do && isset( $_POST['retention_months'] ) ) {
			$months = (int) $_POST['retention_months'];
			if ( array_key_exists( $months, Leads::retention_choices() ) ) {
				update_option( Leads::RETENTION_OPTION, $months, false );
				Leads::prune();
				$notice = 'retention';
			}
		}
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=' . self::SLUG );
		wp_safe_redirect( add_query_arg( 'lead_notice', $notice, remove_query_arg( array( 'lead_notice' ), $back ) ) );
		exit;
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_listora_settings' ) ) {
			return;
		}

		$table    = new Admin_Table();
		$base_url = admin_url( 'admin.php?page=' . self::SLUG );
		$state    = $table->request( 'leads', array( 'listing' ), array( 'date' ), 'date' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		$view = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : 'all';
		$view = isset( self::PERIODS[ $view ] ) ? $view : 'all';

		$args   = array(
			'listing_id' => self::listing_filter( $state['filters']['listing'] ),
			'search'     => $state['s'],
			'after'      => 'all' === $view ? '' : gmdate( 'Y-m-d H:i:s', time() - self::PERIODS[ $view ] * DAY_IN_SECONDS ),
			'order'      => $state['order'],
			'limit'      => $state['per_page'],
			'offset'     => $state['offset'],
		);
		$result = Leads::query( $args );
		if ( wb_listora_clamp_paged( $state, (int) $result['total'] ) ) {
			$args['offset'] = $state['offset'];
			$result         = Leads::query( $args );
		}

		$action    = admin_url( 'admin-post.php' );
		$nonce     = wp_create_nonce( 'wb_listora_leads' );
		$retention = Leads::retention_months();
		?>
		<div class="wrap wb-listora-admin">
			<?php
			wb_listora_render_admin_header(
				array(
					'title'       => __( 'Leads', 'wb-listora' ),
					'icon'        => 'message-square',
					'description' => __( 'Every message visitors sent to listing owners through the contact form. Owners see their own under My Dashboard > Leads.', 'wb-listora' ),
				)
			);
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag from our own redirect.
			$notice  = isset( $_GET['lead_notice'] ) ? sanitize_key( wp_unslash( $_GET['lead_notice'] ) ) : '';
			$notices = array(
				'deleted'   => __( 'Lead deleted.', 'wb-listora' ),
				'retention' => __( 'Retention saved. Older leads were removed.', 'wb-listora' ),
				'replied'   => __( 'Reply sent. It is saved on the lead and in Tools > Email Log.', 'wb-listora' ),
			);
			if ( isset( $notices[ $notice ] ) ) {
				printf( '<div class="notice notice-success listora-notice is-dismissible"><p>%s</p></div>', esc_html( $notices[ $notice ] ) );
			} elseif ( 'reply_error' === $notice ) {
				$error = (string) get_transient( 'wb_listora_lead_error_' . get_current_user_id() );
				delete_transient( 'wb_listora_lead_error_' . get_current_user_id() );
				printf( '<div class="notice notice-error listora-notice is-dismissible"><p>%s</p></div>', esc_html( '' !== $error ? $error : __( 'The reply could not be sent.', 'wb-listora' ) ) );
			}
			?>
			<form class="listora-inline-form listora-inline-form--compact" method="post" action="<?php echo esc_url( $action ); ?>">
				<input type="hidden" name="action" value="wb_listora_leads"><input type="hidden" name="do" value="retention">
				<?php wp_nonce_field( 'wb_listora_leads' ); ?>
				<label for="listora-leads-retention"><?php esc_html_e( 'Keep leads for', 'wb-listora' ); ?></label>
				<select id="listora-leads-retention" name="retention_months" class="listora-filter-select">
					<?php foreach ( Leads::retention_choices() as $months => $label ) : ?>
						<option value="<?php echo esc_attr( (string) $months ); ?>" <?php selected( $retention, $months ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="listora-btn listora-btn--sm"><?php esc_html_e( 'Save', 'wb-listora' ); ?></button>
				<span class="listora-muted"><?php esc_html_e( 'Older leads are removed each day. A person can ask for theirs through Tools > Export / Erase Personal Data.', 'wb-listora' ); ?></span>
			</form>
			<?php
			$rows = array();
			foreach ( $result['rows'] as $lead ) {
				$rows[] = self::row( $lead, $action, $nonce );
			}
			$table->render(
				array(
					'id'         => 'leads',
					'base_url'   => $base_url,
					'state'      => $state,
					'total'      => $result['total'],
					/* translators: %s: number of leads. */
					'count_text' => sprintf( _n( '%s lead', '%s leads', $result['total'], 'wb-listora' ), number_format_i18n( $result['total'] ) ),
					'views'      => array(
						'all' => array( __( 'All', 'wb-listora' ), '' ),
						'7d'  => array( __( 'Last 7 days', 'wb-listora' ), '' ),
						'30d' => array( __( 'Last 30 days', 'wb-listora' ), '' ),
						'90d' => array( __( 'Last 90 days', 'wb-listora' ), '' ),
					),
					'view_arg'   => 'period',
					'view'       => $view,
					'search'     => __( 'Search names, emails and messages', 'wb-listora' ),
					'filters'    => array(
						array(
							'name'    => 'listing',
							'label'   => __( 'Listing ID or title', 'wb-listora' ),
							'options' => null,
						),
					),
					'columns'    => array(
						'date'    => array(
							'label'    => __( 'Received', 'wb-listora' ),
							'sortable' => true,
						),
						'from'    => array( 'label' => __( 'From', 'wb-listora' ) ),
						'listing' => array(
							'label'    => __( 'Listing', 'wb-listora' ),
							'priority' => 2,
						),
						'message' => array(
							'label'    => __( 'Message', 'wb-listora' ),
							'priority' => 3,
						),
						'status'  => array( 'label' => __( 'Status', 'wb-listora' ) ),
					),
					'rows'       => $rows,
					'empty'      => array(
						'title' => __( 'No leads yet', 'wb-listora' ),
						'text'  => __( 'Messages appear here when visitors use the contact form on a listing.', 'wb-listora' ),
						'icon'  => 'message-square',
					),
				)
			);
			?>
		</div>
		<?php
	}

	/**
	 * The listing filter as an ID: a number, or the first listing whose title matches.
	 *
	 * @param string $value Filter text.
	 * @return int 0 when empty; -1 when nothing matches, so the table shows none.
	 */
	private static function listing_filter( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'listora_listing',
				'post_status'    => 'any',
				's'              => $value,
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		return $ids ? (int) $ids[0] : -1;
	}

	/**
	 * One lead as an Admin_Table row.
	 *
	 * @param array<string, mixed> $lead   Lead.
	 * @param string               $action admin-post URL.
	 * @param string               $nonce  Action nonce.
	 * @return array<string, mixed>
	 */
	private static function row( array $lead, string $action, string $nonce ): array {
		$when = wb_listora_date_label( (string) $lead['created_at'], '', wb_listora_datetime_format() );
		$from = '<span class="listora-row-title">' . esc_html( $lead['name'] ) . '</span><br><a href="' . esc_url( 'mailto:' . $lead['email'] ) . '">' . esc_html( $lead['email'] ) . '</a>';
		if ( '' !== $lead['phone'] ) {
			$from .= '<br><span class="listora-muted">' . esc_html( $lead['phone'] ) . '</span>';
		}
		$edit = get_edit_post_link( $lead['listing_id'] );

		return array(
			'id'            => $lead['id'],
			'label'         => $lead['name'],
			/* translators: %s: visitor name. */
			'detail_title'  => sprintf( __( 'Message from %s', 'wb-listora' ), $lead['name'] ),
			'detail_action' => false,
			'cells'         => array(
				'date'    => esc_html( $when ),
				'from'    => $from,
				'listing' => $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $lead['listing_title'] ) . '</a>' : esc_html( $lead['listing_title'] ),
				'message' => '<span class="listora-clamp">' . esc_html( $lead['message'] ) . '</span>',
				'status'  => self::status_badge( $lead ),
			),
			'actions'       => array(
				array(
					'label'   => '' === $lead['replied_at'] ? __( 'Reply', 'wb-listora' ) : __( 'View', 'wb-listora' ),
					'drawer'  => 'leads-detail-' . $lead['id'],
					'primary' => true,
				),
				array(
					'label'   => __( 'Delete', 'wb-listora' ),
					'url'     => add_query_arg(
						array(
							'action'   => 'wb_listora_leads',
							'do'       => 'delete',
							'id'       => $lead['id'],
							'_wpnonce' => $nonce,
						),
						$action
					),
					'danger'  => true,
					'confirm' => __( 'This lead is deleted for good. The listing owner can no longer see it either.', 'wb-listora' ),
				),
			),
			'detail'        => self::detail( $lead, $when, $edit, $action ),
		);
	}

	/**
	 * "Awaiting reply" or "Replied {date}".
	 *
	 * @param array<string, mixed> $lead Lead.
	 * @return string Escaped HTML.
	 */
	private static function status_badge( array $lead ): string {
		if ( '' === $lead['replied_at'] ) {
			return '<span class="listora-badge listora-badge--warning">' . esc_html__( 'Awaiting reply', 'wb-listora' ) . '</span>';
		}
		/* translators: %s: date the reply was sent. */
		return '<span class="listora-badge listora-badge--success">' . esc_html( sprintf( __( 'Replied %s', 'wb-listora' ), wb_listora_date_label( (string) $lead['replied_at'] ) ) ) . '</span>';
	}

	/**
	 * The drawer: who wrote, what they wrote, any reply, and the reply box.
	 *
	 * @param array<string, mixed> $lead   Lead.
	 * @param string               $when   Formatted received time.
	 * @param string|null          $edit   Listing edit link.
	 * @param string               $action admin-post URL.
	 * @return string Escaped HTML.
	 */
	private static function detail( array $lead, string $when, $edit, string $action ): string {
		$listing = $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $lead['listing_title'] ) . '</a>' : esc_html( $lead['listing_title'] );
		$rows    = array(
			__( 'Email', 'wb-listora' )    => '<a href="' . esc_url( 'mailto:' . $lead['email'] ) . '">' . esc_html( $lead['email'] ) . '</a>',
			__( 'Phone', 'wb-listora' )    => '' !== $lead['phone'] ? '<a href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $lead['phone'] ) ) . '">' . esc_html( $lead['phone'] ) . '</a>' : '',
			__( 'Listing', 'wb-listora' )  => $listing,
			__( 'Received', 'wb-listora' ) => esc_html( $when ),
			__( 'Status', 'wb-listora' )   => self::status_badge( $lead ),
		);
		$html    = '<dl class="listora-lead-facts">';
		foreach ( array_filter( $rows ) as $label => $value ) {
			$html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd>';
		}
		$html .= '</dl><h3 class="listora-lead-heading">' . esc_html__( 'Message', 'wb-listora' ) . '</h3><blockquote class="listora-lead-quote">' . nl2br( esc_html( $lead['message'] ) ) . '</blockquote>';

		if ( '' !== $lead['reply'] ) {
			$by = get_userdata( (int) $lead['replied_by'] );
			/* translators: 1: who replied, 2: when. */
			$html .= '<h3 class="listora-lead-heading">' . esc_html( sprintf( __( 'Reply by %1$s, %2$s', 'wb-listora' ), $by ? $by->display_name : __( 'a former user', 'wb-listora' ), wb_listora_date_label( (string) $lead['replied_at'], '', wb_listora_datetime_format() ) ) ) . '</h3>'
				. '<blockquote class="listora-lead-quote listora-lead-quote--reply">' . nl2br( esc_html( $lead['reply'] ) ) . '</blockquote>';
		}

		$field = 'listora-lead-reply-' . (int) $lead['id'];
		$owner = get_userdata( (int) get_post_field( 'post_author', (int) $lead['listing_id'] ) );
		$html .= '<form class="listora-lead-reply" method="post" action="' . esc_url( $action ) . '">'
			. '<input type="hidden" name="action" value="wb_listora_leads"><input type="hidden" name="do" value="reply"><input type="hidden" name="id" value="' . esc_attr( (string) $lead['id'] ) . '">'
			. wp_nonce_field( 'wb_listora_leads', '_wpnonce', true, false )
			/* translators: %s: visitor name. */
			. '<label class="listora-lead-heading" for="' . esc_attr( $field ) . '">' . esc_html( sprintf( '' === $lead['reply'] ? __( 'Reply to %s', 'wb-listora' ) : __( 'Send another reply to %s', 'wb-listora' ), $lead['name'] ) ) . '</label>'
			. '<textarea id="' . esc_attr( $field ) . '" name="reply" rows="6" required maxlength="' . esc_attr( (string) Leads::MAX_REPLY ) . '" class="large-text"></textarea>'
			. '<p class="description">'
			/* translators: 1: listing title, 2: site name, 3: visitor name. */
			. esc_html( sprintf( __( 'Sent from your site as "%1$s via %2$s". When %3$s answers, it goes to the listing owner\'s email.', 'wb-listora' ), $lead['listing_title'], wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $lead['name'] ) )
			. ( $owner ? '' : ' ' . esc_html__( 'This listing has no owner account, so answers come back to the site address.', 'wb-listora' ) )
			. '</p><p><button type="submit" class="listora-btn listora-btn--primary">' . esc_html__( 'Send reply', 'wb-listora' ) . '</button></p></form>';

		return $html;
	}
}
