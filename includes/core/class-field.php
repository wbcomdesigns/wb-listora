<?php
/**
 * Field definition class.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Represents a single field definition for a listing type.
 */
class Field {

	/**
	 * Field properties.
	 *
	 * @var array
	 */
	private $props;

	/**
	 * Default field properties.
	 *
	 * @var array
	 */
	private static $defaults = array(
		'key'            => '',
		'label'          => '',
		'type'           => 'text',
		'description'    => '',
		'placeholder'    => '',
		'default_value'  => '',
		'options'        => array(),
		'required'       => false,
		'searchable'     => false,
		'filterable'     => false,
		'show_in_card'   => false,
		'show_in_detail' => true,
		'show_in_rest'   => true,
		'show_in_admin'  => true,
		'schema_prop'    => '',
		'filter_type'    => '',
		'css_class'      => '',
		'width'          => '100',
		'pro_only'       => false,
		'conditional'    => null,
		'order'          => 0,
		'min'            => null,
		'max'            => null,
		'step'           => null,
		'currency'       => false, // Number fields: display in the site currency.
		'range_end'      => '', // Key of the field that closes this range (min -> max).
		'range_start'    => '', // Key of the field that opens this range (max -> min).
		'range_label'    => '', // Label for the joined range, e.g. "Salary".
	);

	/**
	 * Constructor.
	 *
	 * @param array $props Field properties.
	 */
	public function __construct( array $props ) {
		$this->props            = wp_parse_args( $props, self::$defaults );
		$this->props['options'] = self::normalize_options( $this->props['options'] );
	}

	/**
	 * Normalize field options to the canonical { value, label } shape.
	 *
	 * The admin Type Editor (pre-1.4.1) persisted owner-added options as plain
	 * strings inside `_listora_field_groups` term meta. Readers assume the
	 * array shape and fatal on PHP 8 ("Cannot access offset of type string on
	 * string"). Normalizing here heals every already-affected site on read —
	 * no data migration needed — and keeps third-party REST writers safe.
	 *
	 * @since 1.4.1
	 *
	 * @param mixed $options Raw options as stored.
	 * @return array<int, array{value: string, label: string}>
	 */
	public static function normalize_options( $options ) {
		if ( ! is_array( $options ) ) {
			return array();
		}

		$normalized = array();

		foreach ( $options as $opt ) {
			if ( is_array( $opt ) ) {
				$label = isset( $opt['label'] ) ? (string) $opt['label'] : '';
				$value = isset( $opt['value'] ) ? (string) $opt['value'] : '';
				if ( '' === $value && '' === $label ) {
					continue;
				}
				$value = '' === $value ? self::option_value( $label ) : self::decode_option_value( $value );
				if ( '' === $label ) {
					$label = $value;
				}
				$normalized[] = array(
					'value' => $value,
					'label' => $label,
				);
				continue;
			}

			if ( is_scalar( $opt ) ) {
				$label = trim( (string) $opt );
				if ( '' === $label ) {
					continue;
				}
				// Matches the Type Editor's toSlug() so values line up with
				// entries the editor already saved in object shape.
				$normalized[] = array(
					'value' => self::option_value( $label ),
					'label' => $label,
				);
			}
		}

		return $normalized;
	}

	/**
	 * The stored value for an option typed as a label.
	 *
	 * sanitize_title() percent-encodes non-Latin text ("%ed%95%9c..."), and sanitize_text_field()
	 * then strips those octets from a submitted value, so a Korean, Arabic or Cyrillic option
	 * saved as empty. Decoded, the value is the readable slug and survives both.
	 *
	 * @param string $label Option label.
	 * @return string
	 */
	private static function option_value( string $label ): string {
		return self::decode_option_value( sanitize_title( $label ) );
	}

	/**
	 * Undo percent-encoding that an older save left in an option value.
	 *
	 * @param string $value Stored option value.
	 * @return string
	 */
	private static function decode_option_value( string $value ): string {
		if ( ! preg_match( '/%[0-9a-f]{2}/i', $value ) ) {
			return $value;
		}
		$decoded = rawurldecode( $value );

		return mb_check_encoding( $decoded, 'UTF-8' ) ? $decoded : $value;
	}

	/**
	 * Create from array.
	 *
	 * @param array $data Raw field data.
	 * @return self
	 */
	public static function from_array( array $data ) {
		return new self( $data );
	}

	/**
	 * Get a property.
	 *
	 * @param string $key Property name.
	 * @return mixed
	 */
	public function get( $key ) {
		if ( ! isset( $this->props[ $key ] ) ) {
			return null;
		}
		if ( 'options' === $key ) {
			return Default_Text::walk( $this->props['options'] );
		}
		return in_array( $key, Default_Text::TEXT_KEYS, true ) ? Default_Text::translate( $this->props[ $key ] ) : $this->props[ $key ];
	}

	/**
	 * Magic getter.
	 *
	 * @param string $key Property name.
	 * @return mixed
	 */
	public function __get( $key ) {
		return $this->get( $key );
	}

	/**
	 * Get the field key.
	 *
	 * @return string
	 */
	public function get_key() {
		return $this->props['key'];
	}

	/**
	 * Get the meta key with plugin prefix.
	 *
	 * @return string
	 */
	public function get_meta_key() {
		return WB_LISTORA_META_PREFIX . $this->props['key'];
	}

	/**
	 * Get the field label.
	 *
	 * @return string
	 */
	public function get_label() {
		return Default_Text::translate( $this->props['label'] );
	}

	/**
	 * Get the field type.
	 *
	 * @return string
	 */
	public function get_type() {
		return $this->props['type'];
	}

	/**
	 * Check if field is required.
	 *
	 * @return bool
	 */
	public function is_required() {
		return (bool) $this->props['required'];
	}

	/**
	 * Check if field is searchable (included in FULLTEXT index).
	 *
	 * @return bool
	 */
	public function is_searchable() {
		return (bool) $this->props['searchable'];
	}

	/**
	 * Check if field is filterable (appears as search filter).
	 *
	 * @return bool
	 */
	public function is_filterable() {
		return (bool) $this->props['filterable'];
	}

	/**
	 * Check if field should show on listing card.
	 *
	 * @return bool
	 */
	public function show_in_card() {
		return (bool) $this->props['show_in_card'];
	}

	/**
	 * The condition source that means "the listing's category" rather than a field. Field keys are
	 * [a-z0-9_] typed by the owner; a leading underscore is never generated from a label.
	 */
	const CATEGORY_SOURCE = '_category';

	/**
	 * Field types a condition can watch: they have answers to pick from.
	 */
	const CONDITION_SOURCE_TYPES = array( 'select', 'radio', 'multiselect', 'checkbox' );

	/**
	 * Set when the stored condition can no longer be answered; the field then always shows.
	 *
	 * @var bool
	 */
	private $condition_broken = false;

	/**
	 * Whether a condition can still be answered: the category exists, or the watched field has
	 * answers to pick from and the answer is one of them. One rule for saving and for showing.
	 *
	 * @since 2.1.3
	 *
	 * @param array<string,mixed>      $condition { field, operator, value }.
	 * @param array<string,mixed>|null $source    Props of the watched field, or null when there is none.
	 * @return bool
	 */
	public static function condition_is_answerable( array $condition, ?array $source ): bool {
		$value = $condition['value'] ?? '';
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		if ( self::CATEGORY_SOURCE === ( $condition['field'] ?? '' ) ) {
			return (bool) term_exists( (int) $value, 'listora_listing_cat' );
		}
		$type = (string) ( $source['type'] ?? '' );
		if ( ! in_array( $type, self::CONDITION_SOURCE_TYPES, true ) ) {
			return false;
		}
		if ( 'checkbox' === $type || in_array( $condition['operator'] ?? 'equals', array( 'empty', 'not_empty' ), true ) ) {
			return true;
		}
		return in_array( (string) $value, array_column( self::normalize_options( $source['options'] ?? array() ), 'value' ), true );
	}

	/**
	 * Stop applying the stored condition. The stored value is kept so the editor can show it.
	 *
	 * @since 2.1.3
	 */
	public function ignore_condition(): void {
		$this->condition_broken = true;
	}

	/**
	 * The condition that applies to this field, or null when there is none to apply.
	 *
	 * @since 2.1.3
	 *
	 * @return array<string,mixed>|null
	 */
	public function get_condition(): ?array {
		$condition = $this->props['conditional'];
		return ( ! $this->condition_broken && ! empty( $condition ) && is_array( $condition ) ) ? $condition : null;
	}

	/**
	 * A listing's categories as a condition reads them: each category id and every parent above it,
	 * as strings, so "Category includes Restaurants" also holds for a listing in Restaurants > Italian.
	 *
	 * @since 2.1.3
	 *
	 * @param int[] $term_ids Category term ids.
	 * @return string[]
	 */
	public static function category_condition_values( array $term_ids ): array {
		$out = array();
		foreach ( array_filter( array_map( 'intval', $term_ids ) ) as $id ) {
			$out[] = (string) $id;
			foreach ( get_ancestors( $id, 'listora_listing_cat', 'taxonomy' ) as $parent ) {
				$out[] = (string) $parent;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Category condition values for a stored listing.
	 *
	 * @since 2.1.3
	 *
	 * @param int $post_id Listing id.
	 * @return string[]
	 */
	public static function category_condition_values_for( int $post_id ): array {
		$ids = wp_get_object_terms( $post_id, 'listora_listing_cat', array( 'fields' => 'ids' ) );
		return is_wp_error( $ids ) ? array() : self::category_condition_values( $ids );
	}

	/**
	 * Does this field belong to the category a visitor searches in? Conditions on other fields do not
	 * count here: a visitor has not answered those.
	 *
	 * @since 2.3.1
	 *
	 * @param string[] $category_ids category_condition_values() of the chosen category; empty for all categories.
	 * @return bool
	 */
	public function applies_to_category( array $category_ids ): bool {
		$condition = $this->get_condition();
		return self::CATEGORY_SOURCE !== ( $condition['field'] ?? '' ) || $this->check_conditional( array( self::CATEGORY_SOURCE => $category_ids ) );
	}

	/**
	 * Check if condition is met for rendering.
	 *
	 * @param array $values All field values for the listing.
	 * @return bool
	 */
	public function check_conditional( array $values ) {
		$condition = $this->get_condition();

		if ( null === $condition ) {
			return true;
		}

		$field_key = $condition['field'] ?? '';
		$operator  = $condition['operator'] ?? 'equals';
		$target    = $condition['value'] ?? '';
		$actual    = $values[ $field_key ] ?? '';

		switch ( $operator ) {
			case 'equals':
				return $actual === $target;
			case 'not_equals':
				return $actual !== $target;
			case 'contains':
				if ( is_array( $actual ) ) {
					return in_array( (string) $target, array_map( 'strval', $actual ), true );
				}
				return false !== strpos( (string) $actual, (string) $target );
			case 'not_contains':
				if ( is_array( $actual ) ) {
					return ! in_array( (string) $target, array_map( 'strval', $actual ), true );
				}
				return false === strpos( (string) $actual, (string) $target );
			case 'not_empty':
				return ! empty( $actual );
			case 'empty':
				return empty( $actual );
			case 'greater_than':
				return (float) $actual > (float) $target;
			case 'less_than':
				return (float) $actual < (float) $target;
			default:
				return true;
		}
	}

	/**
	 * Get the sanitize callback for this field type.
	 *
	 * @return callable
	 */
	public function get_sanitize_callback() {
		$type = $this->props['type'];

		$callbacks = array(
			'text'           => 'wb_listora_clean_line',
			'textarea'       => 'wb_listora_clean_text',
			'wysiwyg'        => 'wp_kses_post',
			'number'         => array( $this, 'sanitize_number' ),
			'url'            => 'esc_url_raw',
			'email'          => 'sanitize_email',
			'phone'          => 'sanitize_text_field',
			'select'         => 'sanitize_text_field',
			'multiselect'    => array( $this, 'sanitize_array' ),
			'checkbox'       => array( $this, 'sanitize_checkbox' ),
			'radio'          => 'sanitize_text_field',
			'date'           => 'sanitize_text_field',
			'time'           => 'sanitize_text_field',
			'datetime'       => 'sanitize_text_field',
			'price'          => array( $this, 'sanitize_price' ),
			'gallery'        => array( $this, 'sanitize_id_array' ),
			'file'           => array( $this, 'sanitize_attachment_id' ),
			'video'          => 'esc_url_raw',
			'map_location'   => array( $this, 'sanitize_map_location' ),
			'business_hours' => array( $this, 'sanitize_business_hours' ),
			'social_links'   => array( $this, 'sanitize_social_links' ),
			'rating'         => array( $this, 'sanitize_rating' ),
			'color'          => 'sanitize_hex_color',
		);

		/**
		 * Filter sanitize callbacks for field types.
		 *
		 * @param array $callbacks Type => callback map.
		 */
		$callbacks = apply_filters( 'wb_listora_field_sanitize_callbacks', $callbacks );

		$callback = $callbacks[ $type ] ?? 'sanitize_text_field';

		// These core functions crash on a list, which an import or an API call can send.
		if ( in_array( $callback, array( 'esc_url_raw', 'sanitize_email', 'wp_kses_post', 'sanitize_hex_color' ), true ) ) {
			return static fn( $value ) => $callback( is_scalar( $value ) ? (string) $value : '' );
		}
		return $callback;
	}

	/**
	 * Get REST schema for this field.
	 *
	 * @return array
	 */
	public function get_rest_schema() {
		$type = $this->props['type'];

		$schemas = array(
			'text'           => array( 'type' => 'string' ),
			'textarea'       => array( 'type' => 'string' ),
			'wysiwyg'        => array( 'type' => 'string' ),
			'number'         => array( 'type' => 'number' ),
			'url'            => array(
				'type'   => 'string',
				'format' => 'uri',
			),
			'email'          => array(
				'type'   => 'string',
				'format' => 'email',
			),
			'phone'          => array( 'type' => 'string' ),
			'select'         => $this->get_select_schema(),
			'multiselect'    => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'checkbox'       => array( 'type' => 'boolean' ),
			'radio'          => $this->get_select_schema(),
			'date'           => array(
				'type'   => 'string',
				'format' => 'date',
			),
			'time'           => array( 'type' => 'string' ),
			'datetime'       => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'price'          => array(
				'type'       => 'object',
				'properties' => array(
					'amount'   => array( 'type' => 'number' ),
					'currency' => array( 'type' => 'string' ),
				),
			),
			'gallery'        => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
			'file'           => array( 'type' => 'integer' ),
			'video'          => array(
				'type'   => 'string',
				'format' => 'uri',
			),
			'map_location'   => array(
				'type'       => 'object',
				'properties' => array(
					'address'     => array( 'type' => 'string' ),
					'lat'         => array( 'type' => 'number' ),
					'lng'         => array( 'type' => 'number' ),
					'city'        => array( 'type' => 'string' ),
					'state'       => array( 'type' => 'string' ),
					'country'     => array( 'type' => 'string' ),
					'postal_code' => array( 'type' => 'string' ),
				),
			),
			'business_hours' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'social_links'   => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'rating'         => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 5,
			),
			'color'          => array( 'type' => 'string' ),
		);

		return isset( $schemas[ $type ] ) ? $schemas[ $type ] : array( 'type' => 'string' );
	}

	/**
	 * Get WP meta type string for register_post_meta.
	 *
	 * @return string
	 */
	public function get_meta_type() {
		$type = $this->props['type'];

		$map = array(
			'number'      => 'number',
			'checkbox'    => 'boolean',
			'file'        => 'integer',
			'rating'      => 'integer',
			'gallery'     => 'array',
			'multiselect' => 'array',
		);

		// Complex JSON types stored as string.
		$json_types = array( 'price', 'map_location', 'business_hours', 'social_links' );
		if ( in_array( $type, $json_types, true ) ) {
			return 'object';
		}

		return isset( $map[ $type ] ) ? $map[ $type ] : 'string';
	}

	/**
	 * Convert to array.
	 *
	 * @return array
	 */
	public function to_array() {
		$props = Default_Text::walk( $this->props );
		if ( $this->condition_broken ) {
			$props['conditional_broken'] = true; // Apps reading the type must show this field.
		}
		return $props;
	}

	// ─── Sanitize helpers ───

	/**
	 * A blank optional number stays blank; an explicit 0 stays 0.
	 *
	 * @param mixed $value Number value.
	 * @return float|string Float, or '' when nothing (or nothing numeric) was entered.
	 */
	public function sanitize_number( $value ) {
		return is_numeric( $value ) ? floatval( $value ) : '';
	}

	/**
	 * @param mixed $value Array value.
	 * @return array
	 */
	public function sanitize_array( $value ) {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		return is_array( $value ) ? array_map( 'sanitize_text_field', $value ) : array();
	}

	/**
	 * Read what a person or a file wrote as this field's options: by value or by label, in any case.
	 *
	 * A multi-select written as text is a list parted by commas, semicolons, bars or lines. A
	 * multi-select without options takes any text.
	 *
	 * @since 2.3.4
	 *
	 * @param mixed $value Text, JSON list or array.
	 * @return array{0: string[], 1: string[]} Option values, and the entries no option matches.
	 */
	public function match_options( $value ): array {
		$list  = is_string( $value ) ? json_decode( $value, true ) : $value;
		$list  = array_map( static fn( $entry ) => trim( (string) $entry ), array_filter( is_array( $list ) ? $list : array( $value ), 'is_scalar' ) );
		$multi = 'multiselect' === $this->get_type();
		$exact = array();
		$loose = array();
		// Stored values go first, so a label that equals another option's value never takes its place.
		foreach ( array( 'value', 'label' ) as $part ) {
			foreach ( array_merge( (array) $this->get( 'options' ), $this->props['options'] ) as $option ) {
				$text = (string) $option[ $part ];

				$exact[ trim( $text ) ]               ??= (string) $option['value'];
				$loose[ self::option_value( $text ) ] ??= (string) $option['value'];
			}
		}
		unset( $loose[''] ); // "$$" has no slug: it only matches as written.
		$find  = static fn( string $text ) => $exact[ $text ] ?? $loose[ self::option_value( $text ) ] ?? null;
		$split = static function ( array $entries, string $marks ) use ( $find ): array {
			$out = array();
			foreach ( $entries as $entry ) {
				// A label may hold a comma itself, so the whole entry is tried first.
				$out = array_merge( $out, null === $find( $entry ) ? array_map( static fn( $part ) => trim( (string) $part ), (array) preg_split( $marks, $entry ) ) : array( $entry ) );
			}
			return $out;
		};
		if ( $multi ) {
			$list = $split( $split( $list, '/[|;\r\n]+/' ), '/,/' );
		}

		$found  = array();
		$others = array();
		foreach ( array_filter( $list, static fn( string $entry ): bool => '' !== $entry ) as $entry ) {
			$stored = $exact ? $find( $entry ) : sanitize_text_field( $entry );
			if ( null === $stored ) {
				$others[] = $entry;
			} else {
				$found[] = $stored;
			}
		}
		return array( array_values( array_unique( $found ) ), $others );
	}

	/**
	 * @param mixed $value Checkbox value.
	 * @return bool
	 */
	public function sanitize_checkbox( $value ) {
		return (bool) $value;
	}

	/**
	 * Sanitize a `price` field into the canonical `[ amount, currency ]` shape.
	 *
	 * Forms post a bare scalar ("275"), which is promoted to the object shape.
	 * Arrays with an `amount` pass as-is; anything else becomes an empty array
	 * (no price).
	 *
	 * @param mixed $value Raw price value (scalar amount or `[ amount, currency ]`).
	 * @return array<string,mixed> Canonical price array, or empty array when cleared.
	 */
	public function sanitize_price( $value ) {
		// A JSON-encoded object from a REST client — decode before inspecting.
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				$value = $decoded;
			}
		}

		if ( is_array( $value ) ) {
			if ( ! isset( $value['amount'] ) || ! is_numeric( $value['amount'] ) ) {
				return array();
			}

			return array(
				'amount'   => (float) $value['amount'],
				'currency' => isset( $value['currency'] )
					? sanitize_text_field( (string) $value['currency'] )
					: (string) wb_listora_get_setting( 'currency', 'USD' ),
			);
		}

		// Bare amount from the number input. Non-numeric (including the empty
		// string the form posts when the user clears the field) means no price.
		if ( ! is_numeric( $value ) ) {
			return is_string( $value ) ? self::price_from_text( $value ) : array();
		}

		return array(
			'amount'   => (float) $value,
			'currency' => (string) wb_listora_get_setting( 'currency', 'USD' ),
		);
	}

	/**
	 * Read one price written with its currency or with thousands separators: "$20", "1,250.50 EUR", "1.250,50 €".
	 *
	 * @param string $text Price text, such as a cell of an import file.
	 * @return array<string,mixed> Canonical price array, or empty array when it is not one plain price.
	 */
	private static function price_from_text( string $text ): array {
		if ( ! preg_match( '/^([^\d.,\s-]*)\s*(\d[\d.,]*)\s*([^\d.,\s-]*)$/u', trim( $text ), $m ) || ( '' !== $m[1] && '' !== $m[3] ) ) {
			return array();
		}

		$currency = (string) wb_listora_get_setting( 'currency', 'USD' );
		$mark     = $m[1] . $m[3];
		$known    = wb_listora_get_currencies();
		if ( '' !== $mark && strtoupper( $mark ) !== $currency && ( $known[ $currency ] ?? '' ) !== $mark ) {
			$currency = isset( $known[ strtoupper( $mark ) ] ) ? strtoupper( $mark ) : array_search( $mark, $known, true );
			if ( false === $currency ) {
				return array();
			}
		}

		// The last separator is the decimal one, unless it only groups thousands ("1,250").
		$grouped = '/^\d{1,3}(?:%1$s\d{3})+(?:%2$s\d+)?$/';
		$number  = $m[2];
		if ( preg_match( sprintf( $grouped, ',', '\.' ), $number ) ) {
			$number = str_replace( ',', '', $number );
		} elseif ( preg_match( sprintf( $grouped, '\.', ',' ), $number ) && ( str_contains( $number, ',' ) || substr_count( $number, '.' ) > 1 ) ) {
			$number = str_replace( array( '.', ',' ), array( '', '.' ), $number );
		} elseif ( preg_match( '/^\d+,\d{1,2}$/', $number ) ) {
			$number = str_replace( ',', '.', $number );
		}

		// "1.250" may be a thousand or one and a quarter.
		return is_numeric( $number ) && ! preg_match( '/^\d{1,3}\.\d{3}$/', $m[2] ) ? array(
			'amount'   => (float) $number,
			'currency' => $currency,
		) : array();
	}

	/**
	 * Opening hours: the stored shapes stay as sent, and hours written as text ("Mon-Fri 9am to 5pm") are read.
	 *
	 * @param mixed $value Hours as an array, JSON or text.
	 * @return array<mixed>
	 */
	public function sanitize_business_hours( $value ) {
		$hours = $this->sanitize_json( $value );
		if ( wb_listora_normalize_hours( $hours ) ) {
			return $hours;
		}
		$read = \WBListora\ImportExport\Hours_Mapper::from_day_keyed( $hours );
		if ( count( array_unique( array_column( $read, 'day' ) ) ) !== count( $hours ) || ! $read ) {
			$text = is_string( $value ) && ! $hours ? $value : '';
			foreach ( $hours as $day => $line ) {
				$text .= is_string( $line ) ? ( is_int( $day ) ? '' : $day . ' ' ) . $line . '; ' : '';
			}
			$read = \WBListora\ImportExport\Hours_Mapper::from_text( $text );
		}
		return $read ? $read : $hours;
	}

	/**
	 * @param mixed $value JSON value.
	 * @return mixed
	 */
	public function sanitize_json( $value ) {
		// price / map_location / business_hours are all array-shaped. Never
		// persist a scalar: returning the raw string on decode failure (the
		// pre-1.4.1 behavior) planted exactly the stored-shape drift that
		// caused the field-options fatal, one meta key over.
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		// Shape kept as sent (readers normalise every stored format); every
		// text leaf loses markup, so no output path depends on escaping alone.
		return map_deep(
			$value,
			static function ( $leaf ) {
				return is_string( $leaf ) ? sanitize_text_field( $leaf ) : $leaf;
			}
		);
	}

	/**
	 * Sanitize map_location: composite {address, lat, lng, city, state, country, postal_code}.
	 *
	 * Every writer (submission, admin metabox, WP-CLI, REST) goes through this
	 * field callback so none re-spells the nested shape. All seven keys are
	 * always returned; absent values are ''.
	 *
	 * @param mixed $value Raw value (nested array or JSON string).
	 * @return array<string,mixed>
	 */
	public function sanitize_map_location( $value ) {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			// Plain text ("12 Harbour Road, Dublin" from a CSV cell) is the street address; turning it
			// into an empty location dropped every imported address.
			$value = is_array( $decoded ) ? $decoded : ( '' !== trim( $value ) ? array( 'address' => $value ) : array() );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();

		foreach ( array( 'address', 'city', 'state', 'country', 'postal_code' ) as $text_key ) {
			$raw                = $value[ $text_key ] ?? '';
			$clean[ $text_key ] = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		}

		// The geocoder's ISO country code, so location terms do not depend on
		// the language the country name came back in.
		$raw_code              = $value['country_code'] ?? '';
		$raw_code              = is_scalar( $raw_code ) ? strtoupper( (string) $raw_code ) : '';
		$clean['country_code'] = preg_match( '/^[A-Z]{2}$/', $raw_code ) ? $raw_code : '';

		// Coordinates are numbers in the REST schema. Keep the empty string
		// when unset rather than coercing to 0.0 — 0,0 is a real point in the
		// Atlantic and would place unlocated listings there on the map.
		foreach ( array( 'lat', 'lng' ) as $coord_key ) {
			$raw                 = $value[ $coord_key ] ?? '';
			$clean[ $coord_key ] = ( is_scalar( $raw ) && '' !== $raw && is_numeric( $raw ) ) ? (float) $raw : '';
		}

		return $clean;
	}

	/**
	 * Sanitize social_links: flat associative array of {platform_slug => url}.
	 *
	 * Accepts a whitelist of common platforms, each value sanitized via
	 * esc_url_raw, empty entries stripped. Unknown keys are dropped so
	 * users can't save arbitrary key/value pairs as listing meta.
	 *
	 * @param mixed $value Raw value (array or JSON string).
	 * @return array<string,string>
	 */
	public function sanitize_social_links( $value ) {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : self::social_links_from_text( $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$platforms = self::social_link_platforms();
		$out       = array();
		foreach ( $platforms as $slug => $_label ) {
			if ( empty( $value[ $slug ] ) || ! is_string( $value[ $slug ] ) ) {
				continue;
			}
			$url = esc_url_raw( trim( $value[ $slug ] ) );
			if ( '' !== $url ) {
				$out[ $slug ] = $url;
			}
		}

		return $out;
	}

	/**
	 * Sort web addresses written as text into their platforms, by the site each one points to.
	 *
	 * @param string $text One or more addresses, with a comma, semicolon, "|" or space between them.
	 * @return array<string,string> slug => address, the first one for each platform.
	 */
	private static function social_links_from_text( string $text ): array {
		$found = array();
		foreach ( (array) preg_split( '/[\s,;|]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) as $link ) {
			$link = preg_match( '#^https?://#i', (string) $link ) ? (string) $link : 'https://' . $link;
			$site = preg_replace( '/^(?:www|m|mobile|[a-z]{2})\./', '', strtolower( (string) wp_parse_url( $link, PHP_URL_HOST ) ) );
			$slug = array(
				'x.com'    => 'twitter',
				'youtu.be' => 'youtube',
				'fb.com'   => 'facebook',
			)[ $site ] ?? explode( '.', (string) $site )[0];
			if ( str_contains( (string) $site, '.' ) && isset( self::social_link_platforms_all()[ $slug ] ) ) {
				$found += array( $slug => $link );
			}
		}
		return $found;
	}

	/**
	 * Every social platform the code offers, before the owner's selection.
	 *
	 * This is the CATALOGUE. The settings screen renders checkboxes from it, so
	 * it must keep listing platforms the owner has switched off — otherwise
	 * disabling TikTok would remove its own checkbox and there would be no way
	 * back. Use social_link_platforms() for anything that renders to a visitor.
	 *
	 * @since 1.5.0
	 *
	 * @return array<string,string> slug => label
	 */
	public static function social_link_platforms_all() {
		$platforms = array(
			'facebook'  => __( 'Facebook', 'wb-listora' ),
			'twitter'   => __( 'Twitter / X', 'wb-listora' ),
			'instagram' => __( 'Instagram', 'wb-listora' ),
			'linkedin'  => __( 'LinkedIn', 'wb-listora' ),
			'youtube'   => __( 'YouTube', 'wb-listora' ),
			'tiktok'    => __( 'TikTok', 'wb-listora' ),
			'pinterest' => __( 'Pinterest', 'wb-listora' ),
		);

		/**
		 * Filters the social platforms offered on the Social Links field.
		 *
		 * This list drives the submission form, the detail sidebar, the dashboard
		 * profile tab, the schema.org `sameAs` output, and the sanitizer whitelist,
		 * so removing a platform here retires it everywhere at once. Values already
		 * stored for a removed platform stop rendering but are not deleted.
		 *
		 * Applied to the catalogue, so a platform added here is also offered to
		 * the site owner as a checkbox rather than being force-enabled.
		 *
		 * @since 1.4.2
		 *
		 * @param array<string,string> $platforms Map of platform slug => display label.
		 */
		$platforms = apply_filters( 'wb_listora_social_link_platforms', $platforms );

		return is_array( $platforms ) ? $platforms : array();
	}

	/**
	 * Social platforms actually shown to visitors, after the owner's selection.
	 *
	 * Single source for the sanitizer, submission renderer, detail sidebar,
	 * dashboard profile tab and schema.org `sameAs`. The `social_platforms`
	 * setting has three distinct states: absent = every platform, empty array =
	 * none (the owner unticked all), populated = exactly those in catalogue
	 * order. Unknown slugs are dropped.
	 *
	 * @return array<string,string> slug => label
	 */
	public static function social_link_platforms() {
		$platforms = self::social_link_platforms_all();

		$enabled = function_exists( 'wb_listora_get_setting' )
			? wb_listora_get_setting( 'social_platforms', null )
			: null;

		if ( is_array( $enabled ) ) {
			$platforms = array_intersect_key( $platforms, array_flip( $enabled ) );
		}

		return $platforms;
	}

	/**
	 * @param mixed $value Array of IDs.
	 * @return array
	 */
	public function sanitize_id_array( $value ) {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );

			/*
			 * Galleries arrive as comma-separated attachment IDs (the submission
			 * template and admin meta box) or JSON. JSON is tried first; the test
			 * is is_array() because json_decode( '7215' ) returns an int.
			 */
			$value = is_array( $decoded )
				? $decoded
				: array_map( 'trim', explode( ',', $value ) );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		// absint alone made this "any integer is an attachment ID I may store",
		// so a type-builder gallery field could hold another member's private
		// upload. `/submit` has filtered attachments by ownership since 1.7.0;
		// this is a second write path into the same meta and it was not.
		if ( function_exists( 'wb_listora_filter_attachable_ids' ) ) {
			return wb_listora_filter_attachable_ids( $value );
		}

		return array_map( 'absint', $value );
	}

	/**
	 * A single attachment ID the current user is entitled to attach.
	 *
	 * Drops rather than errors, because a sanitiser has no way to refuse — the
	 * REST routes reject outright, which is where a caller can be told. Storing
	 * 0 is the safe outcome either way: a missing file is recoverable, someone
	 * else's ID document showing on a listing is not.
	 *
	 * @since 1.7.0
	 *
	 * @param mixed $value Attachment ID.
	 * @return int
	 */
	public function sanitize_attachment_id( $value ) {
		$id = absint( $value );

		if ( $id <= 0 ) {
			return 0;
		}

		if ( function_exists( 'wb_listora_user_can_attach' ) && ! wb_listora_user_can_attach( $id ) ) {
			return 0;
		}

		return $id;
	}

	/**
	 * @param mixed $value Rating value.
	 * @return int
	 */
	public function sanitize_rating( $value ) {
		$value = absint( $value );
		return min( 5, max( 1, $value ) );
	}

	/**
	 * Get schema for select/radio fields with enum.
	 *
	 * @return array
	 */
	private function get_select_schema() {
		$options = $this->props['options'];
		if ( ! empty( $options ) ) {
			$enum = wp_list_pluck( $options, 'value' );
			return array(
				'type' => 'string',
				'enum' => $enum,
			);
		}
		return array( 'type' => 'string' );
	}
}
