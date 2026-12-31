<?php
/**
 * Listora > Tools > Account deletions: members waiting for their own account deletion, with Cancel.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

defined( 'ABSPATH' ) || exit;

use WBListora\Privacy\Account_Deletion;

/**
 * Admin Account deletions screen. Cancel goes through Account_Deletion::handle_cancel_post(), the same door as the
 * member's own account page and the app.
 */
class Account_Deletions_Page {

	/**
	 * Screen slug.
	 */
	const SLUG = 'listora-account-deletions';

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
		$state    = $table->request( 'account_deletions', array(), array(), 'date' );
		$result   = Account_Deletion::paused_members( $state['offset'], $state['per_page'] );
		if ( wb_listora_clamp_paged( $state, $result['total'] ) ) {
			$result = Account_Deletion::paused_members( $state['offset'], $state['per_page'] );
		}
		// One query for the page's members.
		$users = $result['ids'] ? get_users(
			array(
				'include' => $result['ids'],
				'orderby' => 'include',
			)
		) : array();

		$rows = array();
		foreach ( $users as $user ) {
			$deletion = Account_Deletion::deletion_status( (int) $user->ID );
			$after    = $deletion['delete_after'];
			$date     = $after > time() ? wb_listora_date_label( $after ) : __( 'Starts soon', 'wb-listora' );
			$rows[]   = array(
				'id'      => (int) $user->ID,
				'label'   => $user->display_name,
				'cells'   => array(
					'member' => '<a href="' . esc_url( get_edit_user_link( (int) $user->ID ) ) . '">' . esc_html( $user->display_name ) . '</a>',
					'email'  => esc_html( $user->user_email ),
					'date'   => esc_html( $deletion['can_cancel'] ? $date : __( 'Being deleted now', 'wb-listora' ) ),
				),
				'actions' => $deletion['can_cancel'] ? array(
					array(
						'label'   => __( 'Cancel deletion', 'wb-listora' ),
						'url'     => Account_Deletion::cancel_url( (int) $user->ID ),
						'primary' => true,
						'confirm' => __( 'The account is unpaused and everything the member posted comes back. They can ask again from the app.', 'wb-listora' ),
					),
				) : array(),
			);
		}
		?>
		<div class="wrap wb-listora-admin">
			<?php
			wb_listora_render_admin_header(
				array(
					'title'       => __( 'Account deletions', 'wb-listora' ),
					'icon'        => 'user-x',
					'description' => __( 'Members who asked to delete their account and confirmed it. Their account is paused until the date shown, then everything they posted is deleted. Requests not confirmed yet are in Tools > Erase Personal Data.', 'wb-listora' ),
				)
			);
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag from our own redirect.
			$notice = isset( $_GET['listora_deletion'] ) ? sanitize_key( wp_unslash( $_GET['listora_deletion'] ) ) : '';
			if ( 'cancelled' === $notice ) {
				printf( '<div class="notice notice-success listora-notice is-dismissible"><p>%s</p></div>', esc_html__( 'Deletion cancelled. The account is back to normal.', 'wb-listora' ) );
			} elseif ( 'not_cancelled' === $notice ) {
				printf( '<div class="notice notice-error listora-notice is-dismissible"><p>%s</p></div>', esc_html__( 'That deletion has already started or was already cancelled.', 'wb-listora' ) );
			}
			$table->render(
				array(
					'id'         => 'account-deletions',
					'base_url'   => $base_url,
					'state'      => $state,
					'total'      => $result['total'],
					/* translators: %s: number of members. */
					'count_text' => sprintf( _n( '%s member waiting', '%s members waiting', $result['total'], 'wb-listora' ), number_format_i18n( $result['total'] ) ),
					'columns'    => array(
						'member' => array( 'label' => __( 'Member', 'wb-listora' ) ),
						'email'  => array(
							'label'    => __( 'Email', 'wb-listora' ),
							'priority' => 2,
						),
						'date'   => array( 'label' => __( 'Deleted on', 'wb-listora' ) ),
					),
					'rows'       => $rows,
					'empty'      => array(
						'title' => __( 'No account is waiting to be deleted', 'wb-listora' ),
						'text'  => __( 'When a member confirms Delete my account, they appear here until the wait ends.', 'wb-listora' ),
						'icon'  => 'user-check',
					),
				)
			);
			?>
		</div>
		<?php
	}
}
