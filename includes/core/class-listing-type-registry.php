<?php
/**
 * Listing Type Registry.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

use WBListora\Contracts\Listing_Type_Registry_Interface;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of all listing types and their configurations.
 * Types are stored as taxonomy terms with config in term meta.
 *
 * Implements {@see Listing_Type_Registry_Interface} so Pro / extensions can
 * resolve the registry via wb_listora_service( 'listing_types' ) and consume
 * it via the contracts namespace.
 */
class Listing_Type_Registry implements Listing_Type_Registry_Interface {

	/**
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * @var Listing_Type[]
	 */
	private $types = array();

	/**
	 * @var bool
	 */
	private $initialized = false;

	/**
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Review criteria rows with one unique key each.
	 *
	 * The key names the star input on the review form, so two criteria with
	 * the same key shared one radio group and picking one cleared the other.
	 * A repeated key gets -2, -3... Applied on save and on read, so types saved
	 * before the check heal without a migration.
	 *
	 * @since 1.9.1
	 *
	 * @param mixed $rows Stored or submitted criteria ({key, label} arrays).
	 * @return array<int, array<string, mixed>>
	 */
	public static function unique_criteria( $rows ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// An existing key is kept as stored: stored ratings are keyed by it.
			$base = trim( (string) ( $row['key'] ?? '' ) );
			$base = '' !== $base ? $base : sanitize_key( sanitize_title( (string) ( $row['label'] ?? '' ) ) );
			if ( '' === $base ) {
				continue;
			}
			$key = $base;
			for ( $n = 2; isset( $seen[ $key ] ); $n++ ) {
				$key = $base . '-' . $n;
			}
			$seen[ $key ] = true;
			$row['key']   = $key;
			$out[]        = $row;
		}
		return $out;
	}

	/**
	 * A per-type choice stored as term meta: one of $choices, else 'global'.
	 *
	 * @param int      $term_id Term ID.
	 * @param string   $key     Meta key.
	 * @param string[] $choices Values that override the site setting.
	 * @return string
	 */
	private static function choice_meta( int $term_id, string $key, array $choices ): string {
		$value = (string) get_term_meta( $term_id, $key, true );
		return in_array( $value, $choices, true ) ? $value : 'global';
	}

	/**
	 * A boolean term meta with a default for "never saved".
	 *
	 * `get_term_meta()` returns '' when the key has never been written, and
	 * `(bool) ''` is false - so a flag added in a later release would read as
	 * OFF for every term created before it, silently turning a feature off on
	 * upgrade. This keeps absent and false apart.
	 *
	 * @since 1.8.0
	 *
	 * @param int    $term_id  Term.
	 * @param string $key      Meta key.
	 * @param bool   $fallback Value when the key has never been written.
	 * @return bool
	 */
	private static function bool_meta( $term_id, $key, $fallback = true ) {
		$raw = get_term_meta( (int) $term_id, $key, true );

		return '' === $raw ? (bool) $fallback : (bool) $raw;
	}

	/**
	 * Initialize — create defaults if needed, then load all types from taxonomy.
	 */
	public function init() {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		// On first activation, create default types.
		if ( get_option( 'wb_listora_needs_defaults' ) ) {
			$this->create_defaults_once();
		}

		// One-time migration: Dashicons → Lucide icon names.
		if ( ! get_option( 'wb_listora_icons_migrated' ) ) {
			self::migrate_dashicon_to_lucide();
			update_option( 'wb_listora_icons_migrated', true );
		}

		// Load types from cache or taxonomy.
		$this->load_types();

		/**
		 * Fires after listing types are loaded.
		 *
		 * @param Listing_Type_Registry $registry
		 */
		do_action( 'wb_listora_register_listing_types', $this );
	}

	/**
	 * Load all listing types from the taxonomy.
	 */
	private function load_types() {
		// Try object cache first.
		$cached = wp_cache_get( 'wb_listora_type_registry', 'wb_listora' );
		if ( false !== $cached && is_array( $cached ) ) {
			$this->types = $cached;
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'listora_listing_type',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return;
		}

		foreach ( $terms as $term ) {
			$props             = $this->get_type_props_from_term( $term );
			$field_groups_data = get_term_meta( $term->term_id, '_listora_field_groups', true );

			if ( ! is_array( $field_groups_data ) ) {
				$field_groups_data = array();
			}

			$this->types[ $term->slug ] = new Listing_Type( $term->slug, $props, $field_groups_data );
		}

		// While another request is still creating the defaults, this list is not complete.
		if ( ! get_option( 'wb_listora_needs_defaults' ) ) {
			wp_cache_set( 'wb_listora_type_registry', $this->types, 'wb_listora' );
		}
	}

	/**
	 * Extract type properties from a term and its meta.
	 *
	 * @param \WP_Term $term
	 * @return array
	 */
	private function get_type_props_from_term( $term ) {
		return array(
			'name'               => $term->name,
			'slug'               => $term->slug,
			// Absent meta (types saved before 1.9.0) reads as active.
			'status'             => 'draft' === get_term_meta( $term->term_id, '_listora_status', true ) ? 'draft' : 'active',
			'schema_type'        => get_term_meta( $term->term_id, '_listora_schema_type', true ) ?: 'LocalBusiness',
			'icon'               => get_term_meta( $term->term_id, '_listora_icon', true ) ?: 'map-pin',
			'color'              => get_term_meta( $term->term_id, '_listora_color', true ) ?: '#0073aa',
			'allowed_categories' => get_term_meta( $term->term_id, '_listora_allowed_categories', true ) ?: array(),
			'allowed_features'   => get_term_meta( $term->term_id, '_listora_allowed_features', true ) ?: array(),
			'card_fields'        => get_term_meta( $term->term_id, '_listora_card_fields', true ) ?: array(),
			'card_layout'        => get_term_meta( $term->term_id, '_listora_card_layout', true ) ?: 'standard',
			'detail_layout'      => get_term_meta( $term->term_id, '_listora_detail_layout', true ) ?: 'tabbed',
			'search_filters'     => get_term_meta( $term->term_id, '_listora_search_filters', true ) ?: array(),
			'map_enabled'        => (bool) get_term_meta( $term->term_id, '_listora_map_enabled', true ),
			'review_enabled'     => (bool) get_term_meta( $term->term_id, '_listora_review_enabled', true ),
			'reviews'            => self::choice_meta( $term->term_id, '_listora_reviews', array( 'on', 'off' ) ),
			// Absent meta (types saved before 1.8.0) must read as ON - a bare (bool)
			// cast of '' is false and would switch services off for every existing type.
			'services_enabled'   => self::bool_meta( $term->term_id, '_listora_services_enabled', true ),
			'review_criteria'    => self::unique_criteria( get_term_meta( $term->term_id, '_listora_review_criteria', true ) ),
			'submission_enabled' => (bool) get_term_meta( $term->term_id, '_listora_submission_enabled', true ),
			'moderation'         => self::choice_meta( $term->term_id, '_listora_moderation', array( 'manual', 'auto' ) ),
			'expiration_days'    => (int) get_term_meta( $term->term_id, '_listora_expiration_days', true ),
			'is_default'         => (bool) get_term_meta( $term->term_id, '_listora_is_default', true ),
		);
	}

	/**
	 * Create the defaults in one request only, however many arrive together after activation.
	 *
	 * A database lock, so nothing is stored and a request that dies lets go of it. The option goes last:
	 * after a half-finished run the next request creates what is missing.
	 */
	private function create_defaults_once(): void {
		global $wpdb;

		$lock = 'wb_listora_' . md5( $wpdb->dbname . $wpdb->prefix );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock, and an option that must be read past the cache.
		// '0': still busy elsewhere, a later request looks again. NULL: this database has no locks, go on without.
		if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
			return;
		}

		try {
			if ( $wpdb->get_var( "SELECT 1 FROM {$wpdb->options} WHERE option_name = 'wb_listora_needs_defaults'" ) ) {
				$this->create_defaults();
				delete_option( 'wb_listora_needs_defaults' );
			} else {
				wp_cache_delete( 'alloptions', 'options' ); // Loaded before the other request finished.
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock ) );
		}
		// phpcs:enable
	}

	/**
	 * Create all default listing types from Listing_Type_Defaults.
	 */
	private function create_defaults() {
		$defaults = Listing_Type_Defaults::get_all();

		foreach ( $defaults as $slug => $data ) {
			$this->create_type_from_data( $slug, $data );
		}

		// Create default features/amenities.
		$this->create_default_features();
	}

	/**
	 * Create a single listing type from definition data.
	 *
	 * @param string    $slug Type slug.
	 * @param array     $data Type definition from Listing_Type_Defaults.
	 * @param bool|null $is_default Whether this is a built-in (plugin-created) type;
	 *                              null keeps what an existing type has stored.
	 */
	private function create_type_from_data( $slug, array $data, $is_default = true ) {
		// An editor shows built-in text in the site language; store it as the English
		// source so the language the site is in later does not freeze into the database.
		$props         = Default_Text::walk( $data['props'], false );
		$data['props'] = $props;
		$field_groups  = Default_Text::walk( $data['field_groups'] ?? array(), false );
		$categories    = $data['categories'] ?? array();
		$features      = $data['features'] ?? array();

		// Refuse a bad condition before anything is written: a half-saved type is worse than a refused one.
		$condition_error = self::validate_conditions( $field_groups );
		if ( $condition_error ) {
			return $condition_error;
		}

		// Create or update the taxonomy term.
		$term       = term_exists( $slug, 'listora_listing_type' );
		$is_default = null !== $is_default ? $is_default : ( $term && (bool) get_term_meta( (int) ( is_array( $term ) ? $term['term_id'] : $term ), '_listora_is_default', true ) );
		if ( $term ) {
			wp_update_term(
				is_array( $term ) ? $term['term_id'] : $term,
				'listora_listing_type',
				array( 'name' => $props['name'] )
			);
		} else {
			$term = wp_insert_term( $props['name'], 'listora_listing_type', array( 'slug' => $slug ) );
		}

		if ( is_wp_error( $term ) ) {
			return $term;
		}

		$term_id = (int) ( is_array( $term ) ? $term['term_id'] : $term );

		// Save type meta.
		update_term_meta( $term_id, '_listora_status', 'draft' === ( $props['status'] ?? 'active' ) ? 'draft' : 'active' );
		update_term_meta( $term_id, '_listora_schema_type', $props['schema_type'] ?? 'LocalBusiness' );
		update_term_meta( $term_id, '_listora_icon', $props['icon'] ?? 'map-pin' );
		update_term_meta( $term_id, '_listora_color', $props['color'] ?? '#0073aa' );
		update_term_meta( $term_id, '_listora_is_default', $is_default );
		update_term_meta( $term_id, '_listora_map_enabled', $props['map_enabled'] ?? true );
		// 'reviews' is the setting; the legacy boolean is mapped when a caller
		// (an older REST client, the type defaults) still sends only that.
		$reviews = $props['reviews'] ?? ( isset( $props['review_enabled'] ) ? ( $props['review_enabled'] ? 'global' : 'off' ) : 'global' );
		$reviews = in_array( $reviews, array( 'global', 'on', 'off' ), true ) ? $reviews : 'global';
		update_term_meta( $term_id, '_listora_reviews', $reviews );
		update_term_meta( $term_id, '_listora_review_enabled', 'off' !== $reviews );
		// Stored as 1/0, never a bare bool: WordPress writes false as '', which
		// bool_meta() reads as "never saved", i.e. ON.
		update_term_meta( (int) $term_id, '_listora_services_enabled', ( $props['services_enabled'] ?? true ) ? 1 : 0 );
		update_term_meta( $term_id, '_listora_submission_enabled', $props['submission_enabled'] ?? true );
		$moderation = (string) ( $props['moderation'] ?? 'global' );
		$moderation = 'none' === $moderation ? 'auto' : $moderation;
		update_term_meta( $term_id, '_listora_moderation', in_array( $moderation, array( 'global', 'manual', 'auto' ), true ) ? $moderation : 'global' );
		// 0 = lifetime (realistic directory default). Time-bound types
		// (job, classified, event) override this in their Listing_Type_Defaults
		// config. See class-listing-type.php DEFAULT_PROPS comment.
		update_term_meta( $term_id, '_listora_expiration_days', $props['expiration_days'] ?? 0 );
		update_term_meta( $term_id, '_listora_card_layout', $props['card_layout'] ?? 'standard' );
		update_term_meta( $term_id, '_listora_detail_layout', $props['detail_layout'] ?? 'tabbed' );
		// review_criteria rows are {key,label} arrays — REST stores this
		// param without arg validation, so enforce the item shape here (same
		// rationale as the field-options normalization below).
		update_term_meta( $term_id, '_listora_review_criteria', self::unique_criteria( $props['review_criteria'] ?? array() ) );

		// Save field groups. Normalize every field's options to the canonical
		// { value, label } shape before persisting — the pre-1.4.1 Type Editor
		// (and any third-party REST writer) may send plain-string options,
		// which fatal PHP 8 readers. See Field::normalize_options().
		foreach ( $field_groups as $g_idx => $group ) {
			if ( empty( $group['fields'] ) || ! is_array( $group['fields'] ) ) {
				continue;
			}
			foreach ( $group['fields'] as $f_idx => $field ) {
				if ( isset( $field['options'] ) ) {
					$field_groups[ $g_idx ]['fields'][ $f_idx ]['options'] = Field::normalize_options( $field['options'] );
				}
			}
		}
		update_term_meta( $term_id, '_listora_field_groups', $field_groups );

		// Build search filters and card fields from field definitions.
		$search_filters = array();
		$card_fields    = array();

		foreach ( $field_groups as $group ) {
			if ( ! empty( $group['fields'] ) ) {
				foreach ( $group['fields'] as $field ) {
					if ( ! empty( $field['filterable'] ) ) {
						$search_filters[] = $field['key'];
					}
					if ( ! empty( $field['show_in_card'] ) ) {
						$card_fields[] = $field['key'];
					}
				}
			}
		}

		update_term_meta( $term_id, '_listora_search_filters', $search_filters );
		update_term_meta( $term_id, '_listora_card_fields', $card_fields );

		// Handle categories — accept both term IDs and names.
		$category_ids = array();
		foreach ( $categories as $cat ) {
			if ( is_int( $cat ) ) {
				$category_ids[] = $cat;
				continue;
			}
			// Decode HTML entities (`B&amp;B` from a CSV) so the term name is `B&B`.
			$cat = \WBListora\ImportExport\Term_Helper::normalize_name( (string) $cat );
			if ( '' === $cat ) {
				continue;
			}
			$cat_term = term_exists( $cat, 'listora_listing_cat' );
			if ( ! $cat_term ) {
				$cat_term = wp_insert_term( $cat, 'listora_listing_cat' );
			}
			if ( ! is_wp_error( $cat_term ) ) {
				$cat_id         = is_array( $cat_term ) ? $cat_term['term_id'] : $cat_term;
				$category_ids[] = (int) $cat_id;
			}
		}

		update_term_meta( $term_id, '_listora_allowed_categories', $category_ids );

		$feature_ids = array();
		foreach ( $features as $feat ) {
			if ( is_int( $feat ) || ( is_string( $feat ) && ctype_digit( $feat ) ) ) {
				$feature_ids[] = (int) $feat;
				continue;
			}
			$feat = \WBListora\ImportExport\Term_Helper::normalize_name( (string) $feat );
			if ( '' === $feat ) {
				continue;
			}
			$feat_term = term_exists( $feat, 'listora_listing_feature' );
			if ( ! $feat_term ) {
				$feat_term = wp_insert_term( $feat, 'listora_listing_feature' );
			}
			if ( ! is_wp_error( $feat_term ) ) {
				$feat_id       = is_array( $feat_term ) ? $feat_term['term_id'] : $feat_term;
				$feature_ids[] = (int) $feat_id;
			}
		}

		update_term_meta( $term_id, '_listora_allowed_features', $feature_ids );

		return (int) $term_id;
	}

	/**
	 * The plugin's generic features, slug => name and icon. Every open listing
	 * type offers them; the demo upgrade (Migrator 1.9.1.13) uses the slugs
	 * to tell them apart from features a demo pack made.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, array{name: string, icon: string}>
	 */
	public static function default_features(): array {
		return array(
			'wifi'         => array(
				'name' => __( 'WiFi', 'wb-listora' ),
				'icon' => 'wifi',
			),
			'parking'      => array(
				'name' => __( 'Parking', 'wb-listora' ),
				'icon' => 'car',
			),
			'wheelchair'   => array(
				'name' => __( 'Wheelchair Accessible', 'wb-listora' ),
				'icon' => 'accessibility',
			),
			'pet-friendly' => array(
				'name' => __( 'Pet Friendly', 'wb-listora' ),
				'icon' => 'paw-print',
			),
			'ac'           => array(
				'name' => __( 'Air Conditioning', 'wb-listora' ),
				'icon' => 'snowflake',
			),
			'pool'         => array(
				'name' => __( 'Swimming Pool', 'wb-listora' ),
				'icon' => 'waves',
			),
			'gym'          => array(
				'name' => __( 'Gym / Fitness', 'wb-listora' ),
				'icon' => 'heart-pulse',
			),
			'outdoor'      => array(
				'name' => __( 'Outdoor Seating', 'wb-listora' ),
				'icon' => 'trees',
			),
			'elevator'     => array(
				'name' => __( 'Elevator', 'wb-listora' ),
				'icon' => 'arrow-up',
			),
			'24-hour'      => array(
				'name' => __( '24 Hours', 'wb-listora' ),
				'icon' => 'clock',
			),
			'live-music'   => array(
				'name' => __( 'Live Music', 'wb-listora' ),
				'icon' => 'music',
			),
			'credit-cards' => array(
				'name' => __( 'Accepts Credit Cards', 'wb-listora' ),
				'icon' => 'credit-card',
			),
		);
	}

	/**
	 * Create default features/amenities.
	 */
	private function create_default_features() {
		foreach ( self::default_features() as $slug => $data ) {
			$term = term_exists( $slug, 'listora_listing_feature' );
			if ( ! $term ) {
				$term = wp_insert_term( $data['name'], 'listora_listing_feature', array( 'slug' => $slug ) );
			}
			if ( ! is_wp_error( $term ) ) {
				$tid = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				update_term_meta( $tid, '_listora_icon', $data['icon'] );
			}
		}
	}

	/**
	 * One-time migration: replace Dashicon names with Lucide equivalents in term meta.
	 *
	 * @note This map's KEYS are legacy Dashicon slugs, kept ONLY to migrate
	 *       existing customer data to Lucide. Never add new Dashicons here — new
	 *       icons MUST use Lucide names. (The ux-audit Rule 5 advisory that fires
	 *       on these string literals is expected; this is the sanctioned exception.)
	 */
	private static function migrate_dashicon_to_lucide() {
		// phpcs:ignore -- legacy Dashicon→Lucide migration map; keys are intentional legacy slugs (see @note).
		$icon_map = array(
			'dashicons-building'           => 'building-2',
			'dashicons-food'               => 'utensils',
			'dashicons-admin-home'         => 'home',
			'dashicons-store'              => 'bed',
			'dashicons-calendar-alt'       => 'calendar',
			'dashicons-businessman'        => 'briefcase',
			'dashicons-heart'              => 'heart-pulse',
			'dashicons-welcome-learn-more' => 'graduation-cap',
			'dashicons-location'           => 'map-pin',
			'dashicons-tag'                => 'tag',
			'dashicons-location-alt'       => 'map-pin',
			'dashicons-rss'                => 'wifi',
			'dashicons-car'                => 'car',
			'dashicons-universal-access'   => 'accessibility',
			'dashicons-pets'               => 'paw-print',
			'dashicons-cloud'              => 'snowflake',
			'dashicons-palmtree'           => 'waves',
			'dashicons-admin-site'         => 'trees',
			'dashicons-arrow-up-alt'       => 'arrow-up',
			'dashicons-clock'              => 'clock',
			'dashicons-format-audio'       => 'music',
			'dashicons-money-alt'          => 'credit-card',
		);

		$terms = get_terms(
			array(
				'taxonomy'   => 'listora_listing_type',
				'hide_empty' => false,
			)
		);

		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$icon = get_term_meta( $term->term_id, '_listora_icon', true );
				if ( isset( $icon_map[ $icon ] ) ) {
					update_term_meta( $term->term_id, '_listora_icon', $icon_map[ $icon ] );
				}
			}
		}

		$features = get_terms(
			array(
				'taxonomy'   => 'listora_listing_feature',
				'hide_empty' => false,
			)
		);

		if ( ! is_wp_error( $features ) ) {
			foreach ( $features as $term ) {
				$icon = get_term_meta( $term->term_id, '_listora_icon', true );
				if ( isset( $icon_map[ $icon ] ) ) {
					update_term_meta( $term->term_id, '_listora_icon', $icon_map[ $icon ] );
				}
			}
		}
	}

	// ─── Public API ───

	/**
	 * @return Listing_Type[]
	 */
	public function get_all() {
		return $this->types;
	}
	/**
	 * The types members can see and use: every type but drafts.
	 *
	 * Member-facing lists (submission wizard, search chips, public REST,
	 * Needs) read this; admin screens keep get_all().
	 *
	 * @since 1.9.0
	 *
	 * @return Listing_Type[] Map of slug => type.
	 */
	public function get_active() {
		return array_filter(
			$this->types,
			static function ( $type ) {
				return $type->is_active();
			}
		);
	}


	/**
	 * @param string $slug
	 * @return Listing_Type|null
	 */
	public function get( $slug ) {
		return $this->types[ $slug ] ?? null;
	}

	/**
	 * @param string       $slug
	 * @param Listing_Type $type
	 */
	public function register( $slug, Listing_Type $type ) {
		$this->types[ $slug ] = $type;
	}

	/**
	 * Get field groups for a specific type.
	 *
	 * @param string $slug Type slug.
	 * @return Field_Group[]
	 */
	public function get_field_groups( $slug ) {
		$type = $this->get( $slug );
		return $type ? $type->get_field_groups() : array();
	}

	/**
	 * Get filterable fields for a type.
	 *
	 * @param string $slug Type slug.
	 * @return Field[]
	 */
	public function get_search_filters( $slug ) {
		$type = $this->get( $slug );
		return $type ? $type->get_filterable_fields() : array();
	}

	/**
	 * Get the listing type for a specific post.
	 *
	 * @param int $post_id Post ID.
	 * @return Listing_Type|null
	 */
	public function get_for_post( $post_id ) {
		// get_the_terms() reads the primed term cache; callers run this per row.
		$terms = get_the_terms( $post_id, 'listora_listing_type' );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return null;
		}
		return $this->get( $terms[0]->slug );
	}

	/**
	 * Save (create or update) a listing type.
	 *
	 * @param string $slug Type slug.
	 * @param array  $data Type data with keys: props, field_groups, categories.
	 * @return int|\WP_Error Term ID on success.
	 */
	public function save_type( $slug, array $data ) {
		$result = $this->create_type_from_data( $slug, $data, null ); // An edit never changes whether the type is built in.

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->flush();

		return $result;
	}

	/**
	 * Check every field's "show only when" condition in a type being saved.
	 *
	 * One condition per field: another field of the same type, an operator Field::check_conditional()
	 * knows, and a plain value. A field that waits on itself, or two fields that wait on each other,
	 * could never be shown, so they are refused.
	 *
	 * @since 2.1.3
	 *
	 * @param array<int|string, mixed> $field_groups Field groups as sent by the editor or REST.
	 * @return \WP_Error|null
	 */
	public static function validate_conditions( array $field_groups ) {
		$operators = array( 'equals', 'not_equals', 'contains', 'not_contains', 'empty', 'not_empty', 'greater_than', 'less_than' );
		$fields    = array();
		$waits_on  = array();

		foreach ( $field_groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( isset( $field['key'] ) ) {
					$fields[ (string) $field['key'] ] = $field;
				}
			}
		}

		foreach ( $field_groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				$cond = $field['conditional'] ?? null;
				if ( empty( $cond ) ) {
					continue;
				}
				$key    = (string) ( $field['key'] ?? '' );
				$source = is_array( $cond ) ? (string) ( $cond['field'] ?? '' ) : '';
				$op     = is_array( $cond ) ? (string) ( $cond['operator'] ?? 'equals' ) : '';

				// Category: "includes" / "does not include"; otherwise another field with answers.
				$is_category = Field::CATEGORY_SOURCE === $source;
				$allowed     = $is_category ? array( 'contains', 'not_contains' ) : $operators;
				if ( '' === $source || $source === $key || ! in_array( $op, $allowed, true ) || ! Field::condition_is_answerable( $cond, $fields[ $source ] ?? null ) ) {
					return new \WP_Error(
						'listora_condition_invalid',
						/* translators: %s: field name */
						sprintf( __( 'The condition on the field "%s" is not valid: watch the category or another field with answers to choose from, and pick one of those answers.', 'wb-listora' ), $field['label'] ?? $key ),
						array( 'status' => 400 )
					);
				}
				if ( ! $is_category ) {
					$waits_on[ $key ] = $source;
				}
			}
		}

		// A loop of any length would leave every field in it hidden for good.
		foreach ( $waits_on as $key => $source ) {
			$seen = array();
			for ( $next = $source; null !== $next && ! isset( $seen[ $next ] ); $next = $waits_on[ $next ] ?? null ) {
				if ( (string) $next === (string) $key ) {
					return new \WP_Error(
						'listora_condition_loop',
						/* translators: 1,2: field names */
						sprintf( __( 'The fields "%1$s" and "%2$s" wait for each other, directly or through other fields, so neither could ever be shown.', 'wb-listora' ), $fields[ $key ]['label'] ?? $key, $fields[ $source ]['label'] ?? $source ),
						array( 'status' => 400 )
					);
				}
				$seen[ $next ] = true;
			}
		}

		return null;
	}

	/**
	 * Move every listing of one type to another.
	 *
	 * Two bulk updates rather than one write per listing, so thousands of
	 * listings move in one request. Field values stay on the listings.
	 *
	 * @since 1.9.0
	 *
	 * @param string $from_slug Type being emptied.
	 * @param string $to_slug   Type that receives the listings.
	 * @return int|\WP_Error Number of listings moved.
	 */
	public function reassign_listings( $from_slug, $to_slug ) {
		global $wpdb;
		$from = get_term_by( 'slug', $from_slug, 'listora_listing_type' );
		$to   = get_term_by( 'slug', $to_slug, 'listora_listing_type' );
		if ( ! $from || ! $to || (int) $from->term_id === (int) $to->term_id ) {
			return new \WP_Error( 'listora_type_reassign_invalid', __( 'Choose a different listing type to move the listings to.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk move; caches cleared below.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d", $from->term_taxonomy_id ) ) );
		if ( $ids ) {
			// IGNORE skips a listing that somehow already has the target type;
			// its leftover source row is removed next.
			$wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$wpdb->term_relationships} SET term_taxonomy_id = %d WHERE term_taxonomy_id = %d", $to->term_taxonomy_id, $from->term_taxonomy_id ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d", $from->term_taxonomy_id ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET listing_type = %s WHERE listing_type = %s', $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'search_index', $to->slug, $from->slug ) );
		}
		// phpcs:enable

		wp_update_term_count_now( array( (int) $from->term_taxonomy_id, (int) $to->term_taxonomy_id ), 'listora_listing_type' );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			clean_object_term_cache( $chunk, 'listora_listing' );
		}
		clean_term_cache( array( (int) $from->term_id, (int) $to->term_id ), 'listora_listing_type' );

		return count( $ids );
	}

	/**
	 * Delete a listing type.
	 *
	 * @param string $slug Type slug.
	 * @return true|\WP_Error True on success.
	 */
	public function delete_type( $slug ) {
		$term = get_term_by( 'slug', $slug, 'listora_listing_type' );

		if ( ! $term ) {
			return new \WP_Error(
				'listora_type_not_found',
				__( 'Listing type not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		$term_id = $term->term_id;

		// Delete all term meta.
		$meta_keys = array(
			'_listora_status',
			'_listora_schema_type',
			'_listora_icon',
			'_listora_color',
			'_listora_is_default',
			'_listora_map_enabled',
			'_listora_review_enabled',
			'_listora_reviews',
			'_listora_services_enabled',
			'_listora_review_criteria',
			'_listora_submission_enabled',
			'_listora_moderation',
			'_listora_expiration_days',
			'_listora_field_groups',
			'_listora_search_filters',
			'_listora_card_fields',
			'_listora_card_layout',
			'_listora_detail_layout',
			'_listora_allowed_categories',
			'_listora_allowed_features',
		);

		foreach ( $meta_keys as $key ) {
			delete_term_meta( $term_id, $key );
		}

		// Delete the term.
		$deleted = wp_delete_term( $term_id, 'listora_listing_type' );

		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		$this->flush();

		return true;
	}

	/**
	 * Make sure one of the plugin's default types exists and is usable.
	 *
	 * A missing type, or a bare term with no fields, is created from
	 * Listing_Type_Defaults. An existing type keeps the owner's setup; only
	 * choice options the defaults gained since are appended.
	 *
	 * @since 1.9.0
	 *
	 * @param string $slug Default type slug.
	 * @return int|false Term ID, or false when the slug is not a default type.
	 */
	public function install_default( $slug ) {
		$defaults = Listing_Type_Defaults::get_all();
		if ( ! isset( $defaults[ $slug ] ) ) {
			return false;
		}

		$term   = get_term_by( 'slug', $slug, 'listora_listing_type' );
		$groups = $term ? get_term_meta( $term->term_id, '_listora_field_groups', true ) : array();
		$fields = is_array( $groups ) ? array_merge( array(), ...array_map( static fn( $g ) => (array) ( $g['fields'] ?? array() ), array_values( $groups ) ) ) : array();

		if ( ! $term || ! $fields ) {
			$term_id = $this->create_type_from_data( $slug, $defaults[ $slug ] );
			$this->flush();
			return is_wp_error( $term_id ) ? false : (int) $term_id;
		}

		// Default options by field key.
		$default_options = array();
		foreach ( (array) ( $defaults[ $slug ]['field_groups'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( ! empty( $field['options'] ) ) {
					$default_options[ $field['key'] ] = Field::normalize_options( $field['options'] );
				}
			}
		}

		$changed = false;
		foreach ( $groups as $g_idx => $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $f_idx => $field ) {
				$key = (string) ( $field['key'] ?? '' );
				if ( ! isset( $default_options[ $key ] ) || ! isset( $field['options'] ) ) {
					continue;
				}
				$options = Field::normalize_options( $field['options'] );
				$have    = wp_list_pluck( $options, 'value' );
				$missing = array_values(
					array_filter(
						$default_options[ $key ],
						static fn( $option ) => ! in_array( $option['value'], $have, true )
					)
				);
				if ( ! $missing ) {
					continue;
				}
				// Stored as source text, like create_type_from_data(): the defaults here are in the visitor's language.
				$missing = Default_Text::walk( $missing, false );
				// Keep a trailing "Other" last.
				$other = array_search( 'other', $have, true );
				array_splice( $options, false === $other ? count( $options ) : (int) $other, 0, $missing );
				$groups[ $g_idx ]['fields'][ $f_idx ]['options'] = $options;
				$changed = true;
			}
		}

		if ( $changed ) {
			update_term_meta( $term->term_id, '_listora_field_groups', $groups );
			$this->flush();
		}

		return (int) $term->term_id;
	}

	/**
	 * Flush the cached registry and, if it was already loaded, load it again.
	 *
	 * Reloading here rather than leaving it to the caller: get() does not load
	 * on demand, so after a bare flush every read in the same request saw no
	 * types. The demo seeder (CLI and the setup wizard's import) indexed every
	 * listing with no type that way.
	 */
	public function flush() {
		$was_loaded        = $this->initialized;
		$this->types       = array();
		$this->initialized = false;
		wp_cache_delete( 'wb_listora_type_registry', 'wb_listora' );

		if ( $was_loaded ) {
			$this->init();
		}
	}
}
