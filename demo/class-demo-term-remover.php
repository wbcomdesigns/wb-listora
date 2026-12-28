<?php
/**
 * Removes the categories, tags, features, locations and types the demo content created.
 *
 * @package WBListora
 */

namespace WBListora\Demo;

defined( 'ABSPATH' ) || exit;

/**
 * Used by Demo_Seeder::remove_all().
 */
class Demo_Term_Remover {

	/**
	 * Delete the terms seeding created, once nothing uses them.
	 *
	 * Only terms stamped by Demo_Seeder::track_created_terms() are candidates, and only when
	 * empty and childless, so an owner's own categories, and any demo term an
	 * owner has since used, stay. Repeats so a location hierarchy empties
	 * leaf-first. Removes demo-created listing types the same way.
	 *
	 * @return int Terms deleted.
	 */
	public static function remove(): int {
		$deleted    = 0;
		$taxonomies = array_values( array_filter( get_taxonomies(), static fn( $tax ) => 0 === strpos( $tax, 'listora_' ) ) );

		do {
			$round = 0;
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'hide_empty' => false,
					'meta_key'   => '_listora_demo_content', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- demo cleanup, admin-only.
					'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- demo cleanup, admin-only.
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term->count > 0 || get_term_children( $term->term_id, $term->taxonomy ) ) {
					continue;
				}
				if ( true === wp_delete_term( $term->term_id, $term->taxonomy ) ) {
					++$round;
				}
			}
			$deleted += $round;
		} while ( $round > 0 );

		self::restore_allow_lists();
		\WBListora\Core\Listing_Type_Registry::instance()->flush();

		return $deleted;
	}

	/**
	 * Undo Demo_Seeder::allow_terms(): take removed terms out of the types' lists.
	 *
	 * A list that then names every feature there is goes back to "every feature", or one the
	 * owner adds later would not be offered.
	 */
	private static function restore_allow_lists(): void {
		$types = get_terms(
			array(
				'taxonomy'   => 'listora_listing_type',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		foreach ( array( 'listora_listing_cat' => '_listora_allowed_categories', 'listora_listing_feature' => '_listora_allowed_features' ) as $taxonomy => $meta_key ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- two pairs.
			$all = array_map(
				'intval',
				(array) get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				)
			);
			foreach ( is_array( $types ) ? $types : array() as $type_id ) {
				$have = array_filter( array_map( 'intval', (array) get_term_meta( (int) $type_id, $meta_key, true ) ) );
				$left = array_values( array_intersect( $have, $all ) );
				if ( ! $have || ! $left ) {
					continue;
				}
				if ( '_listora_allowed_features' === $meta_key && ! array_diff( $all, $left ) ) {
					$left = array();
				}
				if ( count( $left ) !== count( $have ) ) {
					update_term_meta( (int) $type_id, $meta_key, $left );
				}
			}
		}
	}
}
