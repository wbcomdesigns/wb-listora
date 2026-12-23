<?php
/**
 * Meta Handler — registers post meta for all listing type fields.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Handles registration of all listing meta fields with WordPress and REST API.
 */
class Meta_Handler {

	/**
	 * Register meta for all listing type fields.
	 *
	 * Called on init after Listing_Type_Registry has populated types.
	 */
	public function register_meta() {
		$registry = Listing_Type_Registry::instance();
		$types    = $registry->get_all();

		// Track registered meta keys to avoid duplicates (shared keys across types).
		$registered = array();

		foreach ( $types as $type ) {
			$field_groups = $type->get_field_groups();

			foreach ( $field_groups as $group ) {
				foreach ( $group->get_fields() as $field ) {
					$meta_key = $field->get_meta_key();

					// Skip if already registered (shared key across types).
					if ( isset( $registered[ $meta_key ] ) ) {
						continue;
					}

					$this->register_field_meta( $field );
					$registered[ $meta_key ] = true;
				}
			}
		}

		// Register common meta fields that exist on all listings.
		$this->register_common_meta();

		add_action( 'added_post_meta', array( __CLASS__, 'sync_location_terms' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'sync_location_terms' ), 10, 4 );
	}

	/**
	 * Keep a listing's Country > State > City terms in step with its address.
	 *
	 * Hooked on the meta write so every surface that saves an address is
	 * covered. Fires only when the stored address changes, so a location an
	 * admin picked by hand survives saves that leave the address alone.
	 *
	 * @since 1.8.0
	 *
	 * @param int    $meta_id    Meta row ID (unused).
	 * @param int    $post_id    Object ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value.
	 * @return void
	 */
	public static function sync_location_terms( $meta_id, $post_id, $meta_key, $meta_value ): void {
		if ( WB_LISTORA_META_PREFIX . 'address' !== $meta_key || 'listora_listing' !== get_post_type( (int) $post_id ) ) {
			return;
		}

		$address = maybe_unserialize( $meta_value );
		if ( is_array( $address ) && function_exists( 'wb_listora_set_location_terms' ) ) {
			wb_listora_set_location_terms( (int) $post_id, $address );
		}
	}

	/**
	 * Register a single field as post meta.
	 *
	 * @param Field $field The field definition.
	 */
	private function register_field_meta( Field $field ) {
		$meta_key    = $field->get_meta_key();
		$meta_type   = $field->get_meta_type();
		$rest_schema = $field->get_rest_schema();
		// The API shows what the listing page shows: a field hidden from the page is hidden here too.
		$in_rest = $field->get( 'show_in_rest' ) && $field->get( 'show_in_detail' );

		$args = array(
			'type'              => $meta_type,
			'single'            => true,
			'sanitize_callback' => $field->get_sanitize_callback(),
			'auth_callback'     => function () {
				return current_user_can( 'edit_listora_listings' );
			},
			'show_in_rest'      => $in_rest,
		);

		// For complex types (object, array), provide REST schema.
		if ( in_array( $meta_type, array( 'object', 'array' ), true ) && $in_rest ) {
			$args['show_in_rest'] = array(
				'schema' => $rest_schema,
			);

			// Objects need prepare_callback for proper serialization.
			if ( 'object' === $meta_type ) {
				$args['show_in_rest']['prepare_callback'] = function ( $value ) {
					if ( is_string( $value ) ) {
						$decoded = json_decode( $value, true );
						return is_array( $decoded ) ? $decoded : $value;
					}
					return $value;
				};
			}
		}

		// For array types (gallery, multiselect).
		if ( 'array' === $meta_type && $in_rest ) {
			$args['show_in_rest'] = array(
				'schema' => $rest_schema,
			);
		}

		register_post_meta( 'listora_listing', $meta_key, $args );
	}

	/**
	 * Register common meta fields present on all listings regardless of type.
	 */
	private function register_common_meta() {
		// Featured flag (admin-set or plan-driven).
		register_post_meta(
			'listora_listing',
			'_listora_is_featured',
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'edit_others_listora_listings' );
				},
			)
		);

		// Featured expiration timestamp (0 / missing = permanent).
		register_post_meta(
			'listora_listing',
			'_listora_featured_until',
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'edit_others_listora_listings' );
				},
			)
		);

		// Verified flag.
		register_post_meta(
			'listora_listing',
			'_listora_is_verified',
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'manage_listora_claims' );
				},
			)
		);

		// Claimed flag.
		register_post_meta(
			'listora_listing',
			'_listora_is_claimed',
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'manage_listora_claims' );
				},
			)
		);

		// Expiration date.
		register_post_meta(
			'listora_listing',
			'_listora_expiration_date',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'edit_others_listora_listings' );
				},
			)
		);

		// Plan ID (Pro).
		register_post_meta(
			'listora_listing',
			'_listora_plan_id',
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'edit_listora_listings' );
				},
			)
		);

		// Rejection reason.
		register_post_meta(
			'listora_listing',
			'_listora_rejection_reason',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_textarea_field',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'edit_others_listora_listings' );
				},
			)
		);

		// Demo content marker.
		register_post_meta(
			'listora_listing',
			'_listora_demo_content',
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => false,
			)
		);

		// Timezone (for business hours / events).
		register_post_meta(
			'listora_listing',
			'_listora_timezone',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'auth_callback'     => function () {
					return current_user_can( 'edit_listora_listings' );
				},
			)
		);
	}

	/**
	 * Get the value of a listing meta field.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Field key (without prefix).
	 * @param mixed  $default_value Default value.
	 * @return mixed
	 */
	public static function get_value( $post_id, $key, $default_value = '' ) {
		$meta_key = WB_LISTORA_META_PREFIX . $key;
		$value    = get_post_meta( $post_id, $meta_key, true );
		return ( '' !== $value && false !== $value ) ? $value : $default_value;
	}

	/**
	 * Set the value of a listing meta field.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Field key (without prefix).
	 * @param mixed  $value   Value to set.
	 * @return bool
	 */
	public static function set_value( $post_id, $key, $value ) {
		$meta_key = WB_LISTORA_META_PREFIX . $key;

		// Let WordPress handle serialization natively.
		// Arrays and objects are stored via PHP serialize() by update_post_meta.
		// Do NOT json_encode — WordPress handles it.
		//
		// update_post_meta() runs the value through wp_unslash() before storing,
		// so any literal backslash in the value (e.g. a Windows path "C:\dir" or
		// an escaped sequence in free text) would be stripped on save. Slash the
		// value first so it round-trips intact. wp_slash() walks arrays/strings
		// recursively and passes non-strings through untouched, so gallery/array
		// meta is safe too. (Apostrophes are unaffected either way — wp_unslash()
		// only strips backslashes.)
		return update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
	}

	/**
	 * Get all meta values for a listing, keyed by field key (without prefix).
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function get_all_values( $post_id ) {
		$values = array();
		$prefix = WB_LISTORA_META_PREFIX;

		// Use get_post_meta with single=true for each known key.
		// This lets WordPress handle unserialization natively.
		$all_meta = get_post_meta( $post_id );

		foreach ( $all_meta as $meta_key => $meta_values ) {
			if ( 0 === strpos( $meta_key, $prefix ) ) {
				$key = substr( $meta_key, strlen( $prefix ) );
				// get_post_meta returns unserialized value when accessed with single=true.
				$values[ $key ] = get_post_meta( $post_id, $meta_key, true );
			}
		}

		return $values;
	}

	/**
	 * The address a viewer may see, or an empty array when it is hidden.
	 *
	 * The one rule for search, the map, distance and street search: a hidden
	 * address is indexed as no address. Index with 'detail', never 'rest':
	 * 'rest' returns every field to an editor, so a rebuild started by an
	 * admin would put hidden addresses back.
	 *
	 * @since 2.2.0
	 *
	 * @param int    $post_id Listing ID.
	 * @param string $context 'detail' or 'rest', see get_visible_values().
	 * @return array<string, mixed>
	 */
	public static function visible_address( int $post_id, string $context = 'detail' ): array {
		// A listing with no type has no switch, so nobody chose to hide its address.
		$address = Listing_Type_Registry::instance()->get_for_post( $post_id )
			? ( self::get_visible_values( $post_id, $context )['address'] ?? array() )
			: self::get_value( $post_id, 'address', array() );
		// Old directory data can hold a plain string.
		return is_array( $address ) ? $address : array_filter( array( 'address' => (string) $address ) );
	}

	/**
	 * Meta values a viewer may see: what the listing page shows.
	 *
	 * Drops fields switched off with "Show on listing page" (and, for the API,
	 * "Show in API") and non-field internal state, except the keys in
	 * `wb_listora_public_meta_keys`. Editors get every value through the API.
	 *
	 * @since 1.9.1
	 *
	 * @param int    $post_id Listing ID.
	 * @param string $context 'detail' for the listing page, 'rest' for API responses.
	 * @return array<string, mixed>
	 */
	public static function get_visible_values( $post_id, $context = 'detail' ) {
		$values = self::get_all_values( $post_id );

		if ( 'rest' !== $context || ! wb_listora_user_can_edit_listing( $post_id ) ) {
			$type    = Listing_Type_Registry::instance()->get_for_post( $post_id );
			$visible = array();
			foreach ( $type ? $type->get_all_fields() : array() as $field ) {
				$hidden = ! $field->get( 'show_in_detail' ) || ( 'rest' === $context && ! $field->get( 'show_in_rest' ) );
				if ( ! $hidden ) {
					$visible[ $field->get_key() ] = true;
				}
			}

			/**
			 * Filter: non-field listing meta keys that are public on the page and in the API.
			 *
			 * @since 2.0.0
			 *
			 * @param string[] $keys    Meta keys without the `_listora_` prefix.
			 * @param int      $post_id Listing ID.
			 */
			$public = (array) apply_filters( 'wb_listora_public_meta_keys', array( 'timezone', 'is_featured', 'is_verified', 'featured_until' ), $post_id );
			$values = array_intersect_key( $values, $visible + array_fill_keys( $public, true ) );
		}

		/**
		 * Filter: the meta values shown for a listing on the page or in the API.
		 *
		 * @since 1.9.1
		 *
		 * @param array  $values  Field key => value.
		 * @param int    $post_id Listing ID.
		 * @param string $context 'detail' or 'rest'.
		 */
		return (array) apply_filters( 'wb_listora_visible_meta', $values, $post_id, $context );
	}
}
