<?php
/**
 * Offer to put a Listora destination page into the site's menu.
 *
 * A created and mapped page that nothing links to gets no visitors, and no
 * admin screen shows that gap. So this prompts, once, and offers to add it;
 * it never edits the owner's menu unasked.
 *
 * Only DESTINATION pages are offered. Compare Listings and Buy Credits are
 * reached from in-page buttons, so they are not `menu_candidate`.
 *
 * @package WBListora\Admin
 * @since 1.7.0
 */

namespace WBListora\Admin;

use WBListora\Core\Page_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Prompts to add Listora destination pages to a nav menu.
 */
class Menu_Prompt {

	/**
	 * The one screen this prompt belongs on.
	 *
	 * `listora` (the parent menu slug) + `_page_` + the submenu slug, which is
	 * how WordPress builds a submenu screen id.
	 */
	const SETTINGS_SCREEN_ID = 'listora_page_listora-settings';

	/**
	 * Per-user dismissal.
	 */
	const META_DISMISSED = 'wb_listora_menu_prompt_dismissed';

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_wb_listora_add_pages_to_menu', array( __CLASS__, 'add_to_menu' ) );
		add_action( 'admin_post_wb_listora_dismiss_menu_prompt', array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * The menus these pages belong in.
	 *
	 * Not "the primary menu": BuddyX and Reign assign logged-in and logged-out
	 * menus to different locations, so the primary one hides the page from
	 * anonymous visitors. Instead, whichever menus already hold Listora's other
	 * destination pages are used. Falls back to a conventional primary
	 * location only when nothing is placed yet.
	 *
	 * @return int[] Menu term IDs.
	 */
	public static function target_menu_ids(): array {
		$locations = get_nav_menu_locations();
		if ( empty( $locations ) || ! is_array( $locations ) ) {
			return array();
		}

		$known = self::known_page_ids();
		$targets = array();

		foreach ( $locations as $menu_id ) {
			$menu_id = (int) $menu_id;
			if ( $menu_id <= 0 || isset( $targets[ $menu_id ] ) ) {
				continue;
			}

			foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
				if ( 'page' === $item->object && isset( $known[ (int) $item->object_id ] ) ) {
					$targets[ $menu_id ] = true;
					break;
				}
			}
		}

		if ( ! empty( $targets ) ) {
			return array_map( 'intval', array_keys( $targets ) );
		}

		foreach ( array( 'primary', 'menu-1', 'main' ) as $preferred ) {
			if ( ! empty( $locations[ $preferred ] ) ) {
				return array( (int) $locations[ $preferred ] );
			}
		}

		foreach ( $locations as $menu_id ) {
			if ( ! empty( $menu_id ) ) {
				return array( (int) $menu_id );
			}
		}

		return array();
	}

	/**
	 * Every registered destination page on the site, mapped or not.
	 *
	 * @return array<int, true> Page ID => true.
	 */
	private static function known_page_ids(): array {
		$ids = array();

		foreach ( Page_Registry::keys() as $key ) {
			$config = Page_Registry::get_config( $key );
			if ( empty( $config['menu_candidate'] ) ) {
				continue;
			}

			$page_id = Page_Registry::get_id( $key );
			if ( $page_id > 0 ) {
				$ids[ $page_id ] = true;
			}
		}

		return $ids;
	}

	/**
	 * Destination pages that exist, work, and are in no menu at all.
	 *
	 * Checked against EVERY assigned menu, not just the target one: a page the
	 * owner deliberately put in a footer menu is findable, and nagging about it
	 * would be wrong.
	 *
	 * @return array<int, string> Page ID => title.
	 */
	public static function unlinked_pages(): array {
		$targets = self::target_menu_ids();

		// Absent from EVERY target, not from some. Requiring presence in all of
		// them looked more thorough and was wrong: on a theme with a logged-in
		// and a logged-out menu, My Listings sits in the first and deliberately
		// not the second, because a member dashboard is nothing for an
		// anonymous visitor to click. The stricter rule flagged it as missing
		// and would have offered to put it in front of the public — undoing a
		// deliberate choice, which is the whole thing this prompt exists not to
		// do. A page in one menu has been placed. A page in none has not.
		$in_a_menu = array();

		foreach ( $targets as $menu_id ) {
			foreach ( (array) wp_get_nav_menu_items( (int) $menu_id ) as $item ) {
				if ( 'page' === $item->object ) {
					$in_a_menu[ (int) $item->object_id ] = true;
				}
			}
		}

		$missing = array();

		foreach ( Page_Registry::keys() as $key ) {
			$config = Page_Registry::get_config( $key );

			if ( empty( $config['menu_candidate'] ) ) {
				continue;
			}

			if ( ! Page_Registry::is_available( $key ) ) {
				continue;
			}

			$page_id = Page_Registry::get_id( $key );

			if ( $page_id <= 0 || isset( $in_a_menu[ $page_id ] ) ) {
				continue;
			}

			// Only offer a page a visitor could actually open.
			if ( ! is_post_publicly_viewable( $page_id ) ) {
				continue;
			}

			$missing[ $page_id ] = (string) get_the_title( $page_id );
		}

		return $missing;
	}

	/**
	 * Show the prompt.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		// After Add: say what happened, on whichever screen the owner came back to.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only count from add_to_menu()'s redirect.
		if ( isset( $_GET['listora_menu_items_added'] ) ) {
			$added = absint( wp_unslash( $_GET['listora_menu_items_added'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same display-only count.
			printf(
				'<div class="notice listora-notice %1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $added ? 'notice-success' : 'notice-info' ),
				esc_html(
					$added
						/* translators: %d: number of pages added to the menu. */
						? sprintf( _n( '%d page added to your menu.', '%d pages added to your menu.', $added, 'wb-listora' ), $added )
						: __( 'Those pages were already in your menu.', 'wb-listora' )
				)
			);
		}

		if ( get_user_meta( get_current_user_id(), self::META_DISMISSED, true ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		/*
		 * The Settings screen ONLY, matched exactly (a "listora" substring would
		 * match every listing and taxonomy screen too). Settings holds the "Add
		 * to menu" / "Create" actions and the Pages table, so it is where the
		 * owner can act on the notice.
		 */
		if ( ! $screen || self::SETTINGS_SCREEN_ID !== $screen->id || ! wb_listora_is_settings_tab( 'general' ) ) {
			return;
		}

		$missing = self::unlinked_pages();
		if ( empty( $missing ) ) {
			return;
		}

		echo '<div class="notice notice-info listora-notice">';
		self::render_offer( $missing, 'settings' );
		echo '</div>';
	}

	/**
	 * The offer itself: which pages are unlinked, and Add / Choose a different menu / No thanks. Used by
	 * the Settings notice and by the last setup-wizard step, so both read and act the same.
	 *
	 * @since 2.1.3
	 *
	 * @param string[] $missing   Unlinked page titles keyed by id.
	 * @param string   $return_to 'settings' or 'dashboard': where Add and No thanks land.
	 * @return void
	 */
	public static function render_offer( array $missing, string $return_to ): void {
		$menu_ids = self::target_menu_ids();
		$names    = array();

		foreach ( $menu_ids as $menu_id ) {
			$menu = wp_get_nav_menu_object( $menu_id );
			if ( $menu ) {
				$names[] = $menu->name;
			}
		}

		$return    = 'dashboard' === $return_to ? 'dashboard' : 'settings';
		$add_url   = wp_nonce_url( admin_url( 'admin-post.php?action=wb_listora_add_pages_to_menu&return=' . $return ), 'wb_listora_add_pages_to_menu' );
		$dismiss   = wp_nonce_url( admin_url( 'admin-post.php?action=wb_listora_dismiss_menu_prompt&return=' . $return ), 'wb_listora_dismiss_menu_prompt' );
		$menus_url = admin_url( 'nav-menus.php' );

		?>
			<p>
				<strong><?php esc_html_e( 'These pages exist but nothing on your site links to them.', 'wb-listora' ); ?></strong>
			</p>
			<p>
				<?php echo esc_html( implode( ', ', $missing ) ); ?>
				&mdash;
				<?php esc_html_e( 'they work, but a visitor has no way to reach them until they are in a menu.', 'wb-listora' ); ?>
			</p>
			<p>
				<?php if ( ! empty( $names ) ) : ?>
					<a href="<?php echo esc_url( $add_url ); ?>" class="button button-primary">
						<?php
						// Each name quoted, then joined — building the list with
						// a quoted format string instead produced
						// `Add them to Listora Main", "Listora Logged Out`.
						$quoted = array_map(
							static function ( $name ) {
								return '"' . $name . '"';
							},
							$names
						);
						echo esc_html(
							sprintf(
								/* translators: %s: one or more quoted menu names, comma separated. */
								__( 'Add them to %s', 'wb-listora' ),
								implode( ', ', $quoted )
							)
						);
						?>
					</a>
					<a href="<?php echo esc_url( $menus_url ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Choose a different menu', 'wb-listora' ); ?>
					</a>
				<?php else : ?>
					<em><?php esc_html_e( 'This theme has no menu assigned yet, so there is nowhere to add them.', 'wb-listora' ); ?></em>
					<a href="<?php echo esc_url( $menus_url ); ?>" class="button button-primary">
						<?php esc_html_e( 'Set up a menu', 'wb-listora' ); ?>
					</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $dismiss ); ?>" class="button button-secondary">
					<?php esc_html_e( 'No thanks', 'wb-listora' ); ?>
				</a>
			</p>
		<?php
	}

	/**
	 * Where Add and No thanks send the owner back to.
	 *
	 * @return string
	 */
	private static function return_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read after check_admin_referer() in the callers.
		$return = isset( $_GET['return'] ) ? sanitize_key( wp_unslash( $_GET['return'] ) ) : 'settings';
		return 'dashboard' === $return
			? admin_url( 'admin.php?page=listora' )
			: admin_url( 'admin.php?page=listora-settings&tab=general' );
	}

	/**
	 * Append the unlinked pages to the target menu.
	 */
	public static function add_to_menu(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wb-listora' ) );
		}

		check_admin_referer( 'wb_listora_add_pages_to_menu' );

		$pages = self::unlinked_pages();
		$added = 0;

		foreach ( self::target_menu_ids() as $menu_id ) {
			// Skip a menu that already has it — pressing this twice, or a page
			// present in one half of a pair, must not produce duplicates.
			$present = array();
			foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
				if ( 'page' === $item->object ) {
					$present[ (int) $item->object_id ] = true;
				}
			}

			foreach ( $pages as $page_id => $title ) {
				if ( isset( $present[ $page_id ] ) ) {
					continue;
				}

				$item = wp_update_nav_menu_item(
					$menu_id,
					0,
					array(
						'menu-item-object-id' => $page_id,
						'menu-item-object'    => 'page',
						'menu-item-type'      => 'post_type',
						'menu-item-title'     => $title,
						'menu-item-status'    => 'publish',
					)
				);

				if ( $item && ! is_wp_error( $item ) ) {
					++$added;
				}
			}
		}

		wp_safe_redirect( add_query_arg( 'listora_menu_items_added', $added, self::return_url() ) );
		exit;
	}

	/**
	 * Stop offering.
	 */
	public static function dismiss(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wb-listora' ) );
		}

		check_admin_referer( 'wb_listora_dismiss_menu_prompt' );

		update_user_meta( get_current_user_id(), self::META_DISMISSED, 1 );

		wp_safe_redirect( self::return_url() );
		exit;
	}
}
