<?php
/**
 * The Listora page header on screens WordPress draws itself: the Listings and Pricing Plans lists and the
 * taxonomy screens.
 *
 * Every other Listora screen opens with `wb_listora_render_admin_header()`; these are core list tables, so
 * the same header is printed above them on `in_admin_header` and core's own title and "Add New" are hidden
 * by CSS. The screens stay WordPress list tables, so Quick Edit and bulk actions keep working.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * List_Screen_Header
 */
class List_Screen_Header {

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		// Below core's Screen Options strip (printed after in_admin_header, where the hub tabs sit) and
		// above the notices, so Screen Options keeps its place above the title instead of the search row.
		add_action( 'all_admin_notices', array( self::class, 'render' ), 0 );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
	}

	/**
	 * The screens and what their header says, keyed by screen id: title, Lucide icon, description,
	 * action label, action URL. Pricing Plans keeps the description Pro prints under its title.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	private static function screens(): array {
		return array(
			'edit-listora_listing'          => array( __( 'Listings', 'wb-listora' ), 'map-pin', __( 'Every listing in your directory: review, edit, feature or remove.', 'wb-listora' ), __( 'Add Listing', 'wb-listora' ), admin_url( 'post-new.php?post_type=listora_listing' ) ),
			'edit-listora_plan'             => array( __( 'Pricing Plans', 'wb-listora' ), 'layers', '', __( 'Add Plan', 'wb-listora' ), admin_url( 'post-new.php?post_type=listora_plan' ) ),
			'edit-listora_listing_cat'      => array( __( 'Categories', 'wb-listora' ), 'tags', __( 'Group listings so visitors can browse and filter them.', 'wb-listora' ), __( 'Add Category', 'wb-listora' ), '#tag-name' ),
			'edit-listora_listing_location' => array( __( 'Locations', 'wb-listora' ), 'map', __( 'The places your listings are in, for browsing and filtering.', 'wb-listora' ), __( 'Add Location', 'wb-listora' ), '#tag-name' ),
			'edit-listora_listing_feature'  => array( __( 'Features', 'wb-listora' ), 'list-checks', __( 'Amenities a listing can offer, such as parking or Wi-Fi.', 'wb-listora' ), __( 'Add Feature', 'wb-listora' ), '#tag-name' ),
			'edit-listora_listing_tag'      => array( __( 'Tags', 'wb-listora' ), 'tag', __( 'Free-form labels visitors can search and filter by.', 'wb-listora' ), __( 'Add Tag', 'wb-listora' ), '#tag-name' ),
			'edit-listora_service_cat'      => array( __( 'Service Categories', 'wb-listora' ), 'folders', __( 'Group the services a listing offers.', 'wb-listora' ), __( 'Add Service Category', 'wb-listora' ), '#tag-name' ),
		);
	}

	/**
	 * The header definition for the current screen, or null on any other screen.
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string, 4: string}|null
	 */
	private static function current(): ?array {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return null;
		}
		$screens = self::screens();
		return $screens[ $screen->id ] ?? null;
	}

	/**
	 * Mark the body so the stylesheet can scope the WordPress controls on these screens.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public static function body_class( $classes ): string {
		return self::current() ? $classes . ' listora-admin-screen' : (string) $classes;
	}

	/**
	 * Print the header.
	 *
	 * @return void
	 */
	public static function render(): void {
		$def = self::current();
		if ( ! $def ) {
			return;
		}
		list( $title, $icon, $description, $action, $url ) = $def;

		echo '<div class="wb-listora-admin listora-list-screen-header">';
		wb_listora_render_admin_header(
			array(
				'title'       => $title,
				'icon'        => $icon,
				'description' => $description,
				// Core's list screen prints its own marker; a second one makes core copy every notice.
				'header_end'  => false,
				'actions'     => static function () use ( $action, $url ) {
					echo '<a class="listora-btn listora-btn--primary" href="' . esc_url( $url ) . '">' . esc_html( $action ) . '</a>';
				},
			)
		);
		echo '</div>';
	}
}
