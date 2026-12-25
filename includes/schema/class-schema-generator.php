<?php
/**
 * Schema.org Generator — factory that returns the correct schema for each listing type.
 *
 * Also handles breadcrumbs, Open Graph, Twitter Cards, and canonical URLs.
 *
 * @package WBListora\Schema
 */

namespace WBListora\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Generates JSON-LD structured data, OG tags, and SEO meta.
 */
class Schema_Generator {

	/**
	 * Generate schema data for a listing.
	 *
	 * @param int $post_id Post ID.
	 * @return self|null
	 */
	public static function for_listing( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'listora_listing' !== $post->post_type ) {
			return null;
		}

		$registry = \WBListora\Core\Listing_Type_Registry::instance();
		$type     = $registry->get_for_post( $post_id );

		if ( ! $type ) {
			return null;
		}

		$instance              = new self();
		$instance->post_id     = $post_id;
		$instance->post        = $post;
		$instance->type        = $type;
		$instance->schema_type = $type->get_schema_type();
		$instance->meta        = self::normalize_meta_for_schema( \WBListora\Core\Meta_Handler::get_visible_values( $post_id ) );

		return $instance;
	}

	/**
	 * Defensive coercion for meta keys the schema generator treats as arrays.
	 *
	 * A string reaching a `$arr[] = $x` appender (filter callbacks, corrupt
	 * meta) would fatal. JSON strings are decoded; anything else becomes an
	 * empty array, so the section is skipped rather than fataling.
	 *
	 * @param array<string,mixed> $meta Raw meta values keyed by field slug.
	 * @return array<string,mixed> Normalized meta with the array-typed fields guaranteed array.
	 */
	private static function normalize_meta_for_schema( $meta ) {
		if ( ! is_array( $meta ) ) {
			return array();
		}
		$array_keys = array( 'address', 'social_links', 'business_hours', 'gallery', 'features', 'price', 'map_location' );
		foreach ( $array_keys as $k ) {
			if ( ! isset( $meta[ $k ] ) ) {
				continue;
			}
			if ( is_array( $meta[ $k ] ) ) {
				continue;
			}
			if ( is_string( $meta[ $k ] ) && '' !== $meta[ $k ] ) {
				$decoded    = json_decode( $meta[ $k ], true );
				$meta[ $k ] = is_array( $decoded ) ? $decoded : array();
				continue;
			}
			$meta[ $k ] = array();
		}
		return $meta;
	}

	/** @var int */
	private $post_id;

	/** @var \WP_Post */
	private $post;

	/** @var \WBListora\Core\Listing_Type */
	private $type;

	/** @var string */
	private $schema_type;

	/** @var array */
	private $meta;

	/**
	 * Get the complete JSON-LD data array.
	 *
	 * @return array
	 */
	public function get_data() {
		$data = array(
			'@context' => 'https://schema.org',
			'@type'    => $this->schema_type,
			'name'     => wb_listora_decode_text( $this->post->post_title ),
			'url'      => get_permalink( $this->post_id ),
		);

		// Google's job results require `title` and `datePosted`; `name` does not
		// stand in for title.
		if ( 'JobPosting' === $this->schema_type ) {
			$data['title']      = wb_listora_decode_text( $this->post->post_title );
			$data['datePosted'] = get_post_time( 'c', true, $this->post );
		}

		// Description — built from this listing's own content. We deliberately
		// avoid get_the_excerpt(): with no manual excerpt it calls
		// wp_trim_excerpt(), which reads the global $post (the adjacent
		// listing in the REST query loop, since setup_postdata() never ran)
		// to append a "Continue reading &lt;other listing&gt;" link — leaking
		// a different listing's name into this one's schema.description.
		$excerpt = has_excerpt( $this->post )
			? $this->post->post_excerpt
			: wp_trim_words( wp_strip_all_tags( strip_shortcodes( $this->post->post_content ) ), 55, '' );
		if ( $excerpt ) {
			$data['description'] = wb_listora_decode_text( \WBListora\Core\Entitlements::excerpt( (int) $this->post->ID, wp_strip_all_tags( $excerpt ) ) );
		}

		// Image.
		$thumb_url = get_the_post_thumbnail_url( $this->post_id, 'large' );
		if ( $thumb_url ) {
			$data['image'] = $thumb_url;
		}

		// Address.
		$address = $this->meta['address'] ?? array();
		if ( is_array( $address ) && ! empty( $address['address'] ) ) {
			$data['address'] = self::postal_address( $address );

			if ( wb_listora_has_place( $address['lat'] ?? null, $address['lng'] ?? null ) ) {
				$data['geo'] = array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => (float) $address['lat'],
					'longitude' => (float) $address['lng'],
				);
			}
		}

		// Phone.
		$phone = $this->meta['phone'] ?? '';
		if ( $phone ) {
			$data['telephone'] = $phone;
		}

		// Website.
		$website = $this->meta['website'] ?? '';
		if ( $website ) {
			$data['url']    = $website;
			$data['sameAs'] = array( get_permalink( $this->post_id ) );
		}

		// Rating: the same public figure the page and the API show.
		$rating = \WBListora\Core\Listing_Data::get_rating_summary( (int) $this->post_id );

		// Only emit AggregateRating when the Reviews feature is on — same
		// feature gate as opengraph/breadcrumbs below.
		$reviews_enabled = wb_listora_listing_reviews_enabled( (int) $this->post_id );
		if ( $reviews_enabled && $rating['avg_rating'] > 0 ) {
			$data['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => number_format( (float) $rating['avg_rating'], 1 ),
				'bestRating'  => '5',
				'worstRating' => '1',
				'ratingCount' => (int) $rating['review_count'],
			);
		}

		// Type-specific properties.
		$data = $this->add_type_properties( $data );
		if ( 'JobPosting' === $this->schema_type ) {
			$data = self::shape_job_posting( $data );
		}

		// Social links — flat associative array {platform_slug => url} per
		// WBListora\Core\Field::social_link_platforms(). Emitted as schema.org
		// sameAs. Sanitizer guarantees string values only.
		$social = $this->meta['social_links'] ?? array();
		if ( is_array( $social ) && ! empty( $social ) ) {
			$same_as = $data['sameAs'] ?? array();
			foreach ( $social as $url ) {
				if ( is_string( $url ) && '' !== $url ) {
					$same_as[] = $url;
				}
			}
			if ( ! empty( $same_as ) ) {
				$data['sameAs'] = $same_as;
			}
		}

		/**
		 * Filter schema data for a listing.
		 *
		 * @param array $data    Schema data.
		 * @param int   $post_id Post ID.
		 */
		return apply_filters( 'wb_listora_schema_data', $data, $this->post_id );
	}

	/**
	 * Add type-specific Schema.org properties.
	 *
	 * @param array $data Base schema data.
	 * @return array
	 */
	private function add_type_properties( $data ) {
		$fields = $this->type->get_all_fields();

		foreach ( $fields as $field ) {
			$schema_prop = $field->get( 'schema_prop' );
			if ( ! $schema_prop ) {
				continue;
			}

			$key   = $field->get_key();
			$value = $this->meta[ $key ] ?? '';

			if ( '' === $value || ( is_array( $value ) && empty( $value ) ) ) {
				continue;
			}

			// Handle nested properties (e.g., "hiringOrganization.name").
			if ( false !== strpos( $schema_prop, '.' ) ) {
				$parts  = explode( '.', $schema_prop, 2 );
				$parent = $parts[0];
				$child  = $parts[1];

				if ( ! isset( $data[ $parent ] ) ) {
					$data[ $parent ] = array();
				}
				if ( is_array( $data[ $parent ] ) ) {
					$data[ $parent ][ $child ] = $this->format_schema_value( $field, $value );
				}
				continue;
			}

			// Skip properties already set (address, telephone, url).
			if ( isset( $data[ $schema_prop ] ) ) {
				continue;
			}

			$data[ $schema_prop ] = $this->format_schema_value( $field, $value );
		}

		// Add @type for nested objects.
		$nested_types = array(
			'hiringOrganization' => 'Organization',
			'location'           => 'Place',
			'offers'             => 'Offer',
			'provider'           => 'Organization',
			'seller'             => 'Person',
			'baseSalary'         => 'MonetaryAmount',
		);

		foreach ( $nested_types as $prop => $schema_type ) {
			if ( isset( $data[ $prop ] ) && is_array( $data[ $prop ] ) && ! isset( $data[ $prop ]['@type'] ) ) {
				$data[ $prop ]['@type'] = $schema_type;
			}
		}

		// A price means nothing to a search engine without its currency.
		$offer = $this->offer();
		if ( $offer && isset( $data['offers'] ) && is_array( $data['offers'] ) ) {
			$data['offers'] = array_merge( $data['offers'], $offer );
		}

		// A product's condition and availability are schema.org terms, and availability belongs to the offer.
		if ( 'Product' === $this->schema_type ) {
			unset( $data['availability'], $data['itemCondition'] );
			$condition = $this->schema_term( 'itemCondition' );
			if ( $condition && ! $offer ) {
				$data['itemCondition'] = $condition;
			}
		}

		/*
		 * Business hours, through the one shape interpretation.
		 *
		 * format_hours_schema() skips any entry without a `day` key, and the
		 * day-keyed dict the submission form posts has none — so every listing
		 * whose hours were entered by a member published ZERO
		 * openingHoursSpecification. Silent: the hours displayed correctly on
		 * the page, and the only symptom was Google never showing opening
		 * hours for those listings.
		 */
		$hours = wb_listora_normalize_hours( $this->meta['business_hours'] ?? array() );
		if ( ! empty( $hours ) ) {
			$data['openingHoursSpecification'] = $this->format_hours_schema( $hours );
		}

		// Services — OfferCatalog with Service items.
		$services = \WBListora\Core\Services::get_services( $this->post_id );
		if ( ! empty( $services ) ) {
			$service_items = array();
			// Listora's currency, not WooCommerce's. Structured data has to
			// agree with the page: the price beside it is rendered with
			// wb_listora_format_currency(), which follows Settings > General.
			// Reading WooCommerce's option meant a site set to JPY showed ¥ to
			// visitors and told search engines USD — and it invented a currency
			// on the many directories that have no WooCommerce at all.
			$currency = function_exists( 'wb_listora_get_currency_format' )
				? wb_listora_get_currency_format()['code']
				: (string) get_option( 'woocommerce_currency', 'USD' );

			foreach ( $services as $svc ) {
				$service_item = array(
					'@type'       => 'Offer',
					'itemOffered' => array(
						'@type'       => 'Service',
						'name'        => wb_listora_decode_text( $svc['title'] ),
						'description' => wb_listora_decode_text( $svc['description'] ),
					),
				);

				// Service image.
				if ( ! empty( $svc['image_id'] ) ) {
					$svc_img_url = wp_get_attachment_image_url( (int) $svc['image_id'], 'large' );
					if ( $svc_img_url ) {
						$service_item['itemOffered']['image'] = $svc_img_url;
					}
				}

				// Price.
				if ( null !== $svc['price'] && 'free' !== $svc['price_type'] && 'contact' !== $svc['price_type'] ) {
					$service_item['itemOffered']['offers'] = array(
						'@type'         => 'Offer',
						'price'         => number_format( (float) $svc['price'], 2, '.', '' ),
						'priceCurrency' => $currency,
					);
				}

				$service_items[] = $service_item;
			}

			$data['hasOfferCatalog'] = array(
				'@type'           => 'OfferCatalog',
				'name'            => __( 'Services', 'wb-listora' ),
				'itemListElement' => $service_items,
			);
		}

		return $data;
	}

	/**
	 * The offer of a product listing, for the card's microdata.
	 *
	 * @since 2.1.3
	 *
	 * @param int $post_id Listing ID.
	 * @return array<string, mixed>|null Null when the listing is not a product; empty when it has no price.
	 */
	public static function product_offer( $post_id ): ?array {
		$schema = self::for_listing( $post_id );
		return $schema && 'Product' === $schema->schema_type ? $schema->offer() : null;
	}

	/**
	 * The listing's price as a schema.org Offer, or empty when it has no numeric price.
	 *
	 * @return array<string, mixed>
	 */
	private function offer(): array {
		$field = $this->field_for( 'offers.price' );
		$value = $field ? ( $this->meta[ $field->get_key() ] ?? '' ) : '';
		$price = is_array( $value ) ? ( $value['amount'] ?? '' ) : $value;
		if ( ! is_numeric( $price ) ) {
			return array();
		}

		$offer = array(
			'@type'         => 'Offer',
			'price'         => (float) $price,
			'priceCurrency' => wb_listora_get_currency_format( is_array( $value ) ? (string) ( $value['currency'] ?? '' ) : '' )['code'],
		);
		if ( 'Product' === $this->schema_type ) {
			foreach ( array( 'availability', 'itemCondition' ) as $property ) {
				$term = $this->schema_term( $property );
				if ( $term ) {
					$offer[ $property ] = $term;
				}
			}
		}
		return $offer;
	}

	/**
	 * The schema.org term for this listing's condition or availability. A value an owner added
	 * that has no matching term is left out rather than sent as text search engines reject.
	 *
	 * @param string $property 'availability' or 'itemCondition'.
	 * @return string
	 */
	private function schema_term( string $property ): string {
		$terms = array(
			'availability'  => array(
				'available' => 'InStock',
				'reserved'  => 'Reserved',
				'sold'      => 'SoldOut',
			),
			'itemCondition' => array(
				'new'         => 'NewCondition',
				'like-new'    => 'UsedCondition',
				'used'        => 'UsedCondition',
				'refurbished' => 'RefurbishedCondition',
				'for-parts'   => 'DamagedCondition',
			),
		);
		$field = $this->field_for( $property );
		$value = $field ? ( $this->meta[ $field->get_key() ] ?? '' ) : '';
		$term  = is_string( $value ) ? ( $terms[ $property ][ $value ] ?? '' ) : '';
		return $term ? 'https://schema.org/' . $term : '';
	}

	/**
	 * The type's field mapped to a schema property.
	 *
	 * @param string $schema_prop Schema property.
	 * @return \WBListora\Core\Field|null
	 */
	private function field_for( string $schema_prop ) {
		foreach ( $this->type->get_all_fields() as $field ) {
			if ( $field->get( 'schema_prop' ) === $schema_prop ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * A stored address as a schema.org PostalAddress.
	 *
	 * @param array<string, mixed> $address Address meta.
	 * @return array<string, string>
	 */
	private static function postal_address( array $address ): array {
		// Empty parts are left out: Google flags "addressCountry": "" as invalid.
		return array_filter(
			array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => (string) ( $address['address'] ?? '' ),
				'addressLocality' => (string) ( $address['city'] ?? '' ),
				'addressRegion'   => (string) ( $address['state'] ?? '' ),
				'postalCode'      => (string) ( $address['postal_code'] ?? '' ),
				'addressCountry'  => (string) ( $address['country'] ?? '' ),
			),
			static fn ( string $part ): bool => '' !== $part
		);
	}

	/**
	 * JobPosting in the shape Google's job results accept.
	 *
	 * The location lives in jobLocation, salary is a MonetaryAmount in the
	 * site currency, and employmentType / jobLocationType use Google's values.
	 * Properties a JobPosting does not take are dropped.
	 *
	 * @param array<string, mixed> $data Schema data.
	 * @return array<string, mixed>
	 */
	private static function shape_job_posting( array $data ): array {
		if ( empty( $data['jobLocation'] ) && isset( $data['address'] ) ) {
			$data['jobLocation'] = array(
				'@type'   => 'Place',
				'address' => $data['address'],
			);
		}
		unset( $data['address'], $data['geo'], $data['telephone'], $data['aggregateRating'], $data['hasOfferCatalog'] );

		if ( isset( $data['employmentType'] ) && is_string( $data['employmentType'] ) ) {
			$key                    = strtoupper( (string) preg_replace( '/[^a-z]+/i', '_', trim( $data['employmentType'] ) ) );
			$map                    = array(
				'CONTRACT'   => 'CONTRACTOR',
				'FREELANCE'  => 'CONTRACTOR',
				'INTERNSHIP' => 'INTERN',
				'TEMP'       => 'TEMPORARY',
			);
			$data['employmentType'] = $map[ $key ] ?? $key;
		}

		if ( isset( $data['jobLocationType'] ) ) {
			// Google requires the country a remote hire must live in; the job's
			// address names it. Without one, a job that has an address is
			// published as on-site there rather than as an incomplete remote posting.
			$country = (string) ( $data['jobLocation']['address']['addressCountry'] ?? '' );
			if ( false !== stripos( (string) $data['jobLocationType'], 'remote' ) && ( '' !== $country || empty( $data['jobLocation'] ) ) ) {
				$data['jobLocationType'] = 'TELECOMMUTE';
				if ( '' !== $country ) {
					$data['applicantLocationRequirements'] = array(
						'@type' => 'Country',
						'name'  => $country,
					);
				}
			} else {
				unset( $data['jobLocationType'] );
			}
		}

		$salary = $data['baseSalary'] ?? null;
		if ( is_array( $salary ) && ( isset( $salary['minValue'] ) || isset( $salary['maxValue'] ) ) ) {
			$unit  = strtolower( (string) ( $salary['unitText'] ?? '' ) );
			$units = array(
				'year'   => 'YEAR',
				'annual' => 'YEAR',
				'month'  => 'MONTH',
				'week'   => 'WEEK',
				'day'    => 'DAY',
				'daily'  => 'DAY',
				'hour'   => 'HOUR',
			);
			$value = array( '@type' => 'QuantitativeValue' );
			foreach ( array( 'minValue', 'maxValue' ) as $bound ) {
				if ( isset( $salary[ $bound ] ) && is_numeric( $salary[ $bound ] ) ) {
					$value[ $bound ] = (float) $salary[ $bound ];
				}
			}
			foreach ( $units as $needle => $google_unit ) {
				if ( false !== strpos( $unit, $needle ) ) {
					$value['unitText'] = $google_unit;
					break;
				}
			}
			$data['baseSalary'] = array(
				'@type'    => 'MonetaryAmount',
				'currency' => wb_listora_get_currency_format()['code'],
				'value'    => $value,
			);
		}

		return $data;
	}

	/**
	 * Format a field value for Schema.org.
	 *
	 * @param \WBListora\Core\Field $field Field.
	 * @param mixed                 $value Value.
	 * @return mixed
	 */
	private function format_schema_value( $field, $value ) {
		$type = $field->get_type();

		switch ( $type ) {
			case 'price':
				if ( is_array( $value ) && isset( $value['amount'] ) ) {
					return (float) $value['amount'];
				}
				return is_numeric( $value ) ? (float) $value : $value;

			case 'multiselect':
				return is_array( $value ) ? $value : array( $value );

			case 'checkbox':
				return $value ? true : false;

			case 'file':
				// Stored as an attachment ID; search engines need its URL.
				return is_numeric( $value ) ? (string) wp_get_attachment_url( (int) $value ) : $value;

			case 'gallery':
				return array_values( array_filter( array_map( 'wp_get_attachment_url', array_map( 'intval', (array) $value ) ) ) );

			case 'map_location':
				return is_array( $value ) ? array(
					'@type'   => 'Place',
					'address' => self::postal_address( $value ),
				) : $value;

			case 'select':
			case 'radio':
				// Search engines read text: "Mid Level", not the stored "mid".
				foreach ( (array) $field->get( 'options' ) as $option ) {
					if ( is_array( $option ) && isset( $option['value'], $option['label'] ) && (string) $option['value'] === (string) $value ) {
						return (string) $option['label'];
					}
				}
				return is_string( $value ) ? $value : (string) $value;

			case 'date':
				return $value; // Y-m-d is a valid ISO 8601 date.

			case 'datetime':
				// Stored as the wall time typed; Google needs the offset, read in
				// the same site timezone the listing page uses to show it.
				$date = date_create_immutable( (string) $value, wp_timezone() );
				return $date ? $date->format( DATE_ATOM ) : $value;

			default:
				if ( is_array( $value ) ) {
					return wp_json_encode( $value );
				}
				return is_string( $value ) ? $value : (string) $value;
		}
	}

	/**
	 * Format business hours for Schema.org.
	 *
	 * @param array $hours Business hours data.
	 * @return array
	 */
	private function format_hours_schema( $hours ) {
		$day_names = array(
			0 => 'Sunday',
			1 => 'Monday',
			2 => 'Tuesday',
			3 => 'Wednesday',
			4 => 'Thursday',
			5 => 'Friday',
			6 => 'Saturday',
		);

		$specs = array();

		foreach ( $hours as $h ) {
			if ( ! isset( $h['day'] ) || ! empty( $h['closed'] ) ) {
				continue;
			}

			$day  = (int) $h['day'];
			$spec = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => $day_names[ $day ] ?? 'Monday',
			);

			if ( ! empty( $h['is_24h'] ) ) {
				$spec['opens']  = '00:00';
				$spec['closes'] = '23:59';
			} else {
				$spec['opens']  = $h['open'] ?? '09:00';
				$spec['closes'] = $h['close'] ?? '17:00';
			}

			$specs[] = $spec;
		}

		return $specs;
	}

	/**
	 * Output Open Graph and Twitter Card meta tags.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function output_og_tags( $post_id ) {
		if ( ! wb_listora_feature_enabled( 'opengraph' ) ) {
			return;
		}

		// Defer OG + Twitter + meta to any active SEO plugin (Yoast / Rank Math /
		// AIOSEO / SEOPress) — those plugins emit their own. Single canonical
		// detector in Free.
		if ( function_exists( 'wb_listora_seo_plugin_active' ) && wb_listora_seo_plugin_active() ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$title     = $post->post_title;
		$desc      = \WBListora\Core\Entitlements::excerpt( (int) $post_id, wp_trim_words( wp_strip_all_tags( $post->post_content ), 30 ) );
		$url       = get_permalink( $post_id );
		$image_url = get_the_post_thumbnail_url( $post_id, 'large' );

		$registry  = \WBListora\Core\Listing_Type_Registry::instance();
		$type      = $registry->get_for_post( $post_id );
		$type_name = $type ? $type->get_name() : '';

		if ( $type_name ) {
			$title .= ' — ' . $type_name;
		}

		// Open Graph.
		echo '<meta property="og:type" content="place" />' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( $title ) . '" />' . "\n";
		echo '<meta property="og:description" content="' . esc_attr( $desc ) . '" />' . "\n";
		echo '<meta property="og:url" content="' . esc_url( $url ) . '" />' . "\n";
		echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '" />' . "\n";
		echo '<meta property="og:locale" content="' . esc_attr( str_replace( '-', '_', get_locale() ) ) . '" />' . "\n";

		if ( $image_url ) {
			echo '<meta property="og:image" content="' . esc_url( $image_url ) . '" />' . "\n";
		}

		// Geo.
		$meta = \WBListora\Core\Meta_Handler::get_visible_values( $post_id );
		$addr = $meta['address'] ?? array();
		if ( is_array( $addr ) && wb_listora_has_place( $addr['lat'] ?? null, $addr['lng'] ?? null ) ) {
			echo '<meta property="place:location:latitude" content="' . esc_attr( $addr['lat'] ) . '" />' . "\n";
			echo '<meta property="place:location:longitude" content="' . esc_attr( $addr['lng'] ) . '" />' . "\n";
		}

		// Twitter Card.
		echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
		echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '" />' . "\n";
		echo '<meta name="twitter:description" content="' . esc_attr( $desc ) . '" />' . "\n";

		if ( $image_url ) {
			echo '<meta name="twitter:image" content="' . esc_url( $image_url ) . '" />' . "\n";
		}
	}

	/**
	 * Build the canonical breadcrumb trail for a listing.
	 *
	 * Shared by the visual breadcrumb (blocks/listing-detail/render.php) and
	 * the JSON-LD BreadcrumbList, so the two always match. Trail: directory
	 * root → listing type → primary category → the listing (leaf, empty URL).
	 *
	 * @since 1.1.0
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array{name: string, url: string}> Ordered crumb trail.
	 */
	public static function get_breadcrumb_items( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		// Directory root — resolved via the page registry so it matches the
		// visual breadcrumb (label "Directory", URL of the mapped page).
		$directory_url = function_exists( 'wb_listora_get_page_url' ) ? wb_listora_get_page_url( 'directory' ) : '';
		if ( '' === $directory_url ) {
			$directory_url = home_url( '/' );
		}

		$items = array(
			array(
				'name' => __( 'Directory', 'wb-listora' ),
				'url'  => $directory_url,
			),
		);

		// Listing type — resolve the real type page (matches the visual
		// breadcrumb's `get_page_by_path( $type_slug )` lookup) rather than a
		// hardcoded `home_url( '/' . $slug . '/' )` pattern that need not exist.
		$registry = \WBListora\Core\Listing_Type_Registry::instance();
		$type     = $registry->get_for_post( $post_id );
		if ( $type ) {
			$type_slug = $type->get_slug();
			$type_page = $type_slug ? get_page_by_path( $type_slug ) : null;
			$items[]   = array(
				'name' => $type->get_name(),
				'url'  => $type_page ? get_permalink( $type_page ) : '',
			);
		}

		// Primary category — guarded term link (H14).
		$cats = wp_get_object_terms( $post_id, 'listora_listing_cat' );
		if ( ! is_wp_error( $cats ) && ! empty( $cats ) ) {
			$cat_link = get_term_link( $cats[0] );
			$items[]  = array(
				'name' => $cats[0]->name,
				'url'  => is_wp_error( $cat_link ) ? '' : $cat_link,
			);
		}

		// The listing itself — leaf node, no URL.
		$items[] = array(
			'name' => wb_listora_decode_text( $post->post_title ),
			'url'  => '',
		);

		return $items;
	}

	/**
	 * Output breadcrumb JSON-LD.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function output_breadcrumbs( $post_id ) {
		if ( ! wb_listora_feature_enabled( 'breadcrumbs' ) ) {
			return;
		}

		// Defer the BreadcrumbList JSON-LD to any active SEO plugin (Yoast / Rank
		// Math / AIOSEO / SEOPress) — they emit their own breadcrumb structured
		// data. The VISUAL breadcrumb still renders in the listing-detail template
		// (it draws from get_breadcrumb_items() directly, not from this head
		// emitter), so only the duplicate structured data is suppressed.
		if ( function_exists( 'wb_listora_seo_plugin_active' ) && wb_listora_seo_plugin_active() ) {
			return;
		}

		$items = self::get_breadcrumb_items( $post_id );
		if ( empty( $items ) ) {
			return;
		}

		$breadcrumb_data = array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => array(),
		);

		foreach ( $items as $pos => $item ) {
			$el = array(
				'@type'    => 'ListItem',
				'position' => $pos + 1,
				'name'     => $item['name'],
			);

			if ( $item['url'] ) {
				$el['item'] = $item['url'];
			}

			$breadcrumb_data['itemListElement'][] = $el;
		}

		wp_print_inline_script_tag( (string) wp_json_encode( $breadcrumb_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ), array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Output canonical URL for search/filtered pages.
	 */
	public static function output_canonical() {
		if ( ! is_singular( 'listora_listing' ) ) {
			return;
		}

		// Defer to any active SEO plugin (Yoast / Rank Math / AIOSEO / SEOPress)
		// — it owns the canonical. Single canonical detector in Free.
		if ( function_exists( 'wb_listora_seo_plugin_active' ) && wb_listora_seo_plugin_active() ) {
			return;
		}

		// Suppress WordPress core's rel_canonical() (wp_head priority 10) so we don't
		// emit a duplicate <link rel="canonical"> on listing singulars. Third-party SEO
		// plugins are already short-circuited by the wb_listora_seo_plugin_active() check
		// above, so we only remove the WP-core hook here.
		remove_action( 'wp_head', 'rel_canonical' );

		echo '<link rel="canonical" href="' . esc_url( get_permalink() ) . '" />' . "\n";
	}

	/**
	 * Initialize all SEO hooks.
	 */
	public static function init_seo() {
		// OG tags + Twitter Cards.
		add_action(
			'wp_head',
			function () {
				if ( is_singular( 'listora_listing' ) ) {
					self::output_og_tags( get_the_ID() );
					self::output_breadcrumbs( get_the_ID() );
					self::output_canonical();
				}
			},
			5
		);

		// A mix of three or more filters is not for search engines. One tag, through whoever prints it.
		add_filter( 'wp_robots', array( __CLASS__, 'noindex_filtered' ) );
		add_filter( 'wpseo_robots_array', array( __CLASS__, 'noindex_filtered' ) );
		add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'noindex_filtered' ) );
	}

	/**
	 * Ask search engines to skip a directory address with three or more filters.
	 *
	 * Only Listora's own filters count, so tracking codes in a link do not.
	 *
	 * @since 2.3.0
	 *
	 * @param array<string, mixed> $robots Directives: name => true (WordPress) or name => value (Yoast, Rank Math).
	 * @return array<string, mixed>
	 */
	public static function noindex_filtered( $robots ) {
		$filters = 0;
		foreach ( $_GET as $name => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count of filters.
			if ( 0 === strpos( (string) $name, 'listora_' ) && '' !== $value && array() !== $value && ! in_array( $name, array( 'listora_page', 'listora_sort' ), true ) ) {
				++$filters;
			}
		}
		if ( $filters < 3 || ! is_array( $robots ) ) {
			return $robots;
		}
		if ( 'wp_robots' === current_filter() ) {
			unset( $robots['index'], $robots['nofollow'] );
			return array_merge(
				$robots,
				array(
					'noindex' => true,
					'follow'  => true,
				)
			);
		}
		return array_merge(
			$robots,
			array(
				'index'  => 'noindex',
				'follow' => 'follow',
			)
		);
	}
}
