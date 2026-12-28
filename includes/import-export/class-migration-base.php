<?php
/**
 * Migration Base — abstract class for migrating from competitor plugins.
 *
 * @package WBListora\ImportExport
 */

namespace WBListora\ImportExport;

defined( 'ABSPATH' ) || exit;

/**
 * Abstract base class for directory plugin migrators.
 *
 * Subclasses implement detect(), get_source_count(), and migrate_listing()
 * to handle plugin-specific data mapping. Shared helpers handle Listora
 * listing creation, taxonomy mapping, geo indexing, and duplicate prevention.
 */
abstract class Migration_Base {

	/**
	 * Batch size for migration processing.
	 *
	 * @var int
	 */
	protected $batch_size = 50;

	/**
	 * The source identifier (e.g. 'directorist', 'geodirectory').
	 *
	 * @var string
	 */
	protected $source_slug = '';

	/**
	 * Human-readable source plugin name.
	 *
	 * @var string
	 */
	protected $source_name = '';

	/**
	 * Short description of what gets migrated.
	 *
	 * @var string
	 */
	protected $source_description = '';

	/**
	 * Listings in this run whose source hours Listora could not interpret.
	 *
	 * Surfaced in the run summary so an import that quietly dropped hours says
	 * so, instead of reporting a clean success.
	 *
	 * Per-instance, initialised here rather than reset inside migrate_all():
	 * a migrator is constructed for one run, so the declaration IS the reset.
	 *
	 * @var int
	 */
	protected $unreadable_hours_count = 0;

	/**
	 * Detect whether the source plugin data exists.
	 *
	 * Should work even if the source plugin is deactivated — check
	 * tables and posts directly, not CPT registration.
	 *
	 * @return bool True if source data is available.
	 */
	abstract public function detect();

	/**
	 * Count the number of source listings available for migration.
	 *
	 * @return int
	 */
	abstract public function get_source_count();

	/**
	 * Migrate a single listing from the source plugin.
	 *
	 * @param int $source_id The source post ID.
	 * @return array {
	 *     @type string $status  'imported', 'skipped', or 'error'.
	 *     @type int    $post_id The new Listora listing ID (if imported).
	 *     @type string $message Human-readable status message.
	 * }
	 */
	abstract public function migrate_listing( $source_id );

	/**
	 * Return the field catalog Pro's visual mapper UI shows to the admin.
	 *
	 * Each entry: `source_key` (the migrator's internal key — meta key, detail
	 * column or form-field id), `label`, `type` ('text'|'email'|'image'|
	 * 'gallery'|'geo'|'taxonomy'|...), and optional `source_table` and `sample`.
	 * Default is empty; subclasses override with their schema.
	 *
	 * @since 1.1.0
	 * @return array<int, array<string, mixed>>
	 */
	public function detect_source_fields(): array {
		return array();
	}

	/**
	 * Return the default source-field → Listora-field mapping the visual
	 * mapper UI pre-fills. Each key is a Listora canonical field; each
	 * value is the `source_key` from {@see detect_source_fields()}.
	 *
	 * Default returns an empty array.
	 *
	 * @since 1.1.0
	 * @return array<string, string>
	 */
	public function get_default_mapping(): array {
		return array();
	}

	/**
	 * Single-listing extraction helper Pro's visual importer + preview
	 * surface need. Returns the full mapped data for ONE source listing
	 * WITHOUT writing anything. Used to render a preview before commit.
	 *
	 * Default returns an empty array — subclasses may override to power
	 * a richer preview.
	 *
	 * @since 1.1.0
	 * @param int $source_id Source-plugin listing ID.
	 * @return array<string, mixed>
	 */
	public function extract_for_preview( int $source_id ): array {
		unset( $source_id ); // Default no-op; subclasses use the ID.
		return array();
	}

	/**
	 * Get all source post IDs to migrate.
	 *
	 * @param int $offset Offset for pagination.
	 * @param int $limit  Number of IDs to return.
	 * @return int[] Array of source post IDs.
	 */
	abstract protected function get_source_ids( $offset, $limit );

	/**
	 * Get the source slug identifier.
	 *
	 * @return string
	 */
	public function get_source_slug() {
		return $this->source_slug;
	}

	/**
	 * Get the source plugin name.
	 *
	 * @return string
	 */
	public function get_source_name() {
		return $this->source_name;
	}

	/**
	 * Get the source plugin description.
	 *
	 * @return string
	 */
	public function get_source_description() {
		return $this->source_description;
	}

	/**
	 * Migrate one batch of source listings in a transaction (rolled back if any row fails).
	 *
	 * The one path for a batch: migrate_all() loops over it and the background
	 * import queue runs it one batch per job.
	 *
	 * @since 1.9.1
	 *
	 * @param int           $offset    Source offset.
	 * @param bool          $dry_run   Count what would happen without writing.
	 * @param callable|null $progress  Called after each row with ( processed, total, result ).
	 * @param int           $processed Rows processed so far (updated).
	 * @param int           $total     Total for the progress callback.
	 * @return array{count:int, imported:int, skipped:int, errors:int, messages:string[], created:int[]}
	 */
	public function migrate_batch( $offset, $dry_run = false, $progress = null, &$processed = 0, $total = 0 ) {
		global $wpdb;

		$batch = array(
			'count'    => 0,
			'imported' => 0,
			'skipped'  => 0,
			'errors'   => 0,
			'messages' => array(),
			'created'  => array(),
		);

		$ids = $this->get_source_ids( (int) $offset, $this->batch_size );
		if ( empty( $ids ) ) {
			return $batch;
		}
		$batch['count'] = count( $ids );

		// Wrap each batch in a transaction — commit after the batch completes.
		if ( ! $dry_run ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
		}

		$batch_error = false;

		foreach ( $ids as $source_id ) {
			++$processed;

			// Check if already migrated.
			if ( $this->is_already_migrated( $source_id ) ) {
				++$batch['skipped'];
				$result = array(
					'status'  => 'skipped',
					'post_id' => 0,
					'message' => sprintf(
						/* translators: %d: source listing ID */
						__( 'Listing #%d already migrated, skipped.', 'wb-listora' ),
						$source_id
					),
				);
			} elseif ( $dry_run ) {
				++$batch['imported'];
				$result = array(
					'status'  => 'imported',
					'post_id' => 0,
					'message' => sprintf(
						/* translators: %d: source listing ID */
						__( 'Listing #%d would be imported.', 'wb-listora' ),
						$source_id
					),
				);
			} else {
				try {
					$result = $this->migrate_listing( $source_id );
				} catch ( \Exception $e ) {
					$result = array(
						'status'  => 'error',
						'post_id' => 0,
						'message' => sprintf(
							/* translators: 1: source listing ID, 2: error message */
							__( 'Listing #%1$d failed: %2$s', 'wb-listora' ),
							$source_id,
							$e->getMessage()
						),
					);
				}

				if ( 'imported' === $result['status'] ) {
					++$batch['imported'];
					if ( ! empty( $result['post_id'] ) ) {
						$batch['created'][] = (int) $result['post_id'];
						$type_slugs         = wp_get_object_terms( (int) $result['post_id'], 'listora_listing_type', array( 'fields' => 'slugs' ) );
						$missing            = wb_listora_import_hold_incomplete( (int) $result['post_id'], is_array( $type_slugs ) ? (string) ( $type_slugs[0] ?? '' ) : '' );
						if ( $missing ) {
							/* translators: %d: listing ID, shown when a listing has no title. */
							$result['message'] = wb_listora_import_incomplete_message( sprintf( __( 'Listing #%d', 'wb-listora' ), (int) $source_id ), $missing );
						}
					}
				} elseif ( 'skipped' === $result['status'] ) {
					++$batch['skipped'];
				} else {
					++$batch['errors'];
					$batch_error = true;
				}

				$batch['messages'][] = $result['message'];
			}

			if ( is_callable( $progress ) ) {
				call_user_func( $progress, $processed, $total, $result );
			}
		}

		// Commit or rollback the batch.
		if ( ! $dry_run ) {
			if ( $batch_error ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
				$batch['created'] = array();
			} else {
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
			}
		}

		return $batch;
	}

	/**
	 * Migrate all listings from the source plugin.
	 *
	 * Processes in batches to avoid memory issues. Skips already-migrated listings.
	 *
	 * @param bool          $dry_run  If true, validate without creating.
	 * @param callable|null $progress Optional callback for progress reporting: function( $current, $total, $result ).
	 * @return array {
	 *     @type int      $imported Total imported.
	 *     @type int      $skipped  Total skipped (already migrated or no data).
	 *     @type int      $errors   Total errors.
	 *     @type int      $total    Total source listings.
	 *     @type string[] $messages Array of status messages.
	 * }
	 */
	public function migrate_all( $dry_run = false, $progress = null ) {
		$stats = array(
			'imported' => 0,
			'skipped'  => 0,
			'errors'   => 0,
			'total'    => $this->get_source_count(),
			'messages' => array(),
		);

		$offset    = 0;
		$processed = 0;

		while ( true ) {
			$batch = $this->migrate_batch( $offset, $dry_run, $progress, $processed, $stats['total'] );
			if ( 0 === $batch['count'] ) {
				break;
			}

			$stats['imported'] += $batch['imported'];
			$stats['skipped']  += $batch['skipped'];
			$stats['errors']   += $batch['errors'];
			$stats['messages']  = array_merge( $stats['messages'], $batch['messages'] );

			$offset += $this->batch_size;

			// Free memory between batches; the persistent cache (Redis, Memcached) is the whole site's, so only the runtime cache goes.
			wp_cache_flush_runtime();
		}

		/*
		 * Say it out loud. An import that silently dropped every listing's
		 * opening hours otherwise reports the same clean success as one that
		 * carried them across.
		 */
		if ( $this->unreadable_hours_count > 0 ) {
			$stats['unreadable_hours'] = $this->unreadable_hours_count;
			$stats['messages'][]       = sprintf(
				/* translators: 1: number of listings, 2: source plugin name */
				_n(
					'%1$d listing had business hours in a %2$s format Listora could not read. Its hours were not imported; the original value is kept on the listing so it can be converted later.',
					'%1$d listings had business hours in a %2$s format Listora could not read. Their hours were not imported; the original values are kept on those listings so they can be converted later.',
					$this->unreadable_hours_count,
					'wb-listora'
				),
				$this->unreadable_hours_count,
				$this->source_name ? $this->source_name : $this->source_slug
			);
		}

		return $stats;
	}

	/**
	 * Check if a source listing has already been migrated.
	 *
	 * @param int $source_id The source post ID.
	 * @return bool
	 */
	protected function is_already_migrated( $source_id ) {
		global $wpdb;

		$meta_value = $this->source_slug . ':' . $source_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration read, no WP API
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta}
				WHERE meta_key = '_listora_migrated_from'
				AND meta_value = %s
				LIMIT 1",
				$meta_value
			)
		);

		return ! empty( $existing );
	}

	/**
	 * Create a Listora listing from mapped data.
	 *
	 * @param array $data {
	 *     @type string $title       Post title.
	 *     @type string $content     Post content.
	 *     @type string $status      Post status (default 'publish').
	 *     @type int    $author_id   Post author.
	 *     @type string $date        Post date.
	 *     @type int    $source_id   Original source post ID.
	 *     @type int    $thumbnail   Featured image attachment ID.
	 *     @type array  $meta        Key => value pairs for Meta_Handler::set_value().
	 *     @type array  $taxonomies  Taxonomy => terms array.
	 * }
	 * @return int|\WP_Error Post ID or error.
	 */
	protected function create_listing( $data ) {
		$post_data = array(
			'post_type'    => 'listora_listing',
			'post_title'   => sanitize_text_field( $data['title'] ?? '' ),
			'post_content' => wp_kses_post( $data['content'] ?? '' ),
			'post_status'  => sanitize_text_field( $data['status'] ?? 'publish' ),
			'post_author'  => absint( $data['author_id'] ?? get_current_user_id() ),
		);
		if ( empty( $data['author_id'] ) ) {
			// Writer unknown: the text lands under the admin running the migration.
			$post_data['post_content'] = \WBListora\Core\Shortcode_Guard::encode( $post_data['post_content'] );
		}

		if ( ! empty( $data['date'] ) ) {
			$post_data['post_date']     = $data['date'];
			$post_data['post_date_gmt'] = get_gmt_from_date( $data['date'] );
		}

		$post_id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		// Track migration source.
		if ( ! empty( $data['source_id'] ) ) {
			\WBListora\Migration\Migrated_From_Tracker::set( $post_id, (string) $this->source_slug, $data['source_id'] );
		}

		// Set featured image.
		if ( ! empty( $data['thumbnail'] ) ) {
			set_post_thumbnail( $post_id, absint( $data['thumbnail'] ) );
		}

		// Set meta fields.
		if ( ! empty( $data['meta'] ) && is_array( $data['meta'] ) ) {
			foreach ( $data['meta'] as $key => $value ) {
				if ( '' === $value || null === $value ) {
					continue;
				}

				if ( 'business_hours' === $key && ! $this->store_migrated_hours( $post_id, $value ) ) {
					continue;
				}

				\WBListora\Core\Meta_Handler::set_value( $post_id, $key, $value );
			}
		}

		// Set taxonomies.
		if ( ! empty( $data['taxonomies'] ) && is_array( $data['taxonomies'] ) ) {
			foreach ( $data['taxonomies'] as $taxonomy => $terms ) {
				if ( ! empty( $terms ) ) {
					$term_ids = $this->map_taxonomy_terms( $terms, $taxonomy );
					if ( ! empty( $term_ids ) ) {
						wp_set_object_terms( $post_id, $term_ids, $taxonomy );
					}
				}
			}
		}

		return $post_id;
	}

	/**
	 * Decide whether migrated business hours are readable, and report if not.
	 *
	 * Hours in a shape Listora cannot read are kept verbatim under
	 * `_listora_migrated_hours_raw` (so a later mapper can backfill), are NOT
	 * written to the real field (it would look configured while behaving
	 * empty), and are counted so the migrator's summary reports them.
	 *
	 * @since 1.5.0
	 *
	 * @param int   $post_id Newly created listing.
	 * @param mixed $value   Raw hours value from the source.
	 * @return bool True when the value is readable and should be stored normally.
	 */
	protected function store_migrated_hours( $post_id, $value ) {
		if ( ! function_exists( 'wb_listora_normalize_hours' ) ) {
			// Older Free: no normaliser to ask, so behave exactly as before.
			return true;
		}

		if ( ! empty( wb_listora_normalize_hours( $value ) ) ) {
			return true;
		}

		update_post_meta( $post_id, '_listora_migrated_hours_raw', $value );

		++$this->unreadable_hours_count;

		/**
		 * Fires when migrated business hours could not be interpreted.
		 *
		 * Lets a site-specific mapper convert its own source format at import
		 * time rather than waiting for a migrator to ship one.
		 *
		 * @since 1.5.0
		 *
		 * @param int    $post_id     Listing the hours belong to.
		 * @param mixed  $value       The raw, unreadable source value.
		 * @param string $source_slug Which migrator produced it.
		 */
		do_action( 'wb_listora_migrated_hours_unreadable', $post_id, $value, (string) $this->source_slug );

		return false;
	}

	/**
	 * Map source taxonomy terms to Listora taxonomy, creating if needed.
	 *
	 * Flat names go through {@see \WBListora\ImportExport\Term_Helper::resolve_terms()}
	 * so they get the same normalization as the file importers. Hierarchical
	 * terms (an array with a `parent` name) are resolved here. IDs are returned
	 * unassigned; {@see create_listing()} does the `wp_set_object_terms()`.
	 *
	 * @param array  $terms    Array of term names or objects with 'name' and optional 'parent'.
	 * @param string $taxonomy Target Listora taxonomy.
	 * @return int[] Array of term IDs.
	 */
	protected function map_taxonomy_terms( $terms, $taxonomy ) {
		$term_ids   = array();
		$flat_names = array();

		foreach ( $terms as $term_data ) {
			// Hierarchical case: an array carrying a non-empty parent name.
			// Resolve (creating if needed) the parent, then the child under it,
			// normalizing both names the same way Term_Helper does.
			if ( is_array( $term_data ) && ! empty( $term_data['parent'] ) ) {
				$term_name = Term_Helper::normalize_name( (string) ( $term_data['name'] ?? '' ) );
				if ( '' === $term_name ) {
					continue;
				}

				$existing = term_exists( $term_name, $taxonomy );
				if ( $existing ) {
					$term_ids[] = is_array( $existing ) ? (int) $existing['term_id'] : (int) $existing;
					continue;
				}

				$parent_id   = 0;
				$parent_name = Term_Helper::normalize_name( (string) $term_data['parent'] );
				if ( '' !== $parent_name ) {
					$parent_term = term_exists( $parent_name, $taxonomy );
					if ( ! $parent_term ) {
						$parent_term = wp_insert_term( $parent_name, $taxonomy );
					}
					if ( ! is_wp_error( $parent_term ) ) {
						$parent_id = is_array( $parent_term ) ? (int) $parent_term['term_id'] : (int) $parent_term;
					}
				}

				$new_term = wp_insert_term( $term_name, $taxonomy, array( 'parent' => $parent_id ) );
				if ( ! is_wp_error( $new_term ) ) {
					$term_ids[] = (int) $new_term['term_id'];
				}
				continue;
			}

			// Flat case: collect the name and let Term_Helper resolve it.
			$flat_names[] = is_array( $term_data ) ? ( $term_data['name'] ?? '' ) : $term_data;
		}

		if ( ! empty( $flat_names ) ) {
			$term_ids = array_merge( $term_ids, Term_Helper::resolve_terms( $flat_names, $taxonomy ) );
		}

		return $term_ids;
	}

	/**
	 * Insert or update geo data for a listing.
	 *
	 * @param int   $post_id The listing post ID.
	 * @param float $lat     Latitude.
	 * @param float $lng     Longitude.
	 * @param array $address Optional address components: address, city, state, country, postal_code.
	 */
	protected function insert_geo( $post_id, $lat, $lng, $address = array() ) {
		if ( empty( $lat ) && empty( $lng ) ) {
			return;
		}

		// Store address meta in the format the indexer expects.
		$addr_meta = array(
			'lat'         => (float) $lat,
			'lng'         => (float) $lng,
			'address'     => sanitize_text_field( $address['address'] ?? '' ),
			'city'        => sanitize_text_field( $address['city'] ?? '' ),
			'state'       => sanitize_text_field( $address['state'] ?? '' ),
			'country'     => sanitize_text_field( $address['country'] ?? '' ),
			'postal_code' => sanitize_text_field( $address['postal_code'] ?? '' ),
		);

		\WBListora\Core\Meta_Handler::set_value( $post_id, 'address', $addr_meta );
	}

	/**
	 * Trigger search index update for a migrated listing.
	 *
	 * @param int $post_id The listing post ID.
	 */
	protected function index_listing( $post_id ) {
		$indexer = new \WBListora\Search\Search_Indexer();
		$indexer->index_listing( $post_id, get_post( $post_id ) );
	}

	/**
	 * Insert a review into the Listora reviews table.
	 *
	 * @param array $review_data {
	 *     @type int    $listing_id     Listora listing ID.
	 *     @type int    $user_id        User ID.
	 *     @type int    $overall_rating Rating 1-5.
	 *     @type string $title          Review title.
	 *     @type string $content        Review content.
	 *     @type string $status         Review status (default 'approved').
	 *     @type string $created_at     Review date.
	 * }
	 * @return int|false Inserted review ID or false on failure.
	 */
	protected function insert_review( $review_data ) {
		global $wpdb;

		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;

		$data = array(
			'listing_id'     => absint( $review_data['listing_id'] ?? 0 ),
			'user_id'        => absint( $review_data['user_id'] ?? 0 ),
			'overall_rating' => min( 5, max( 1, absint( $review_data['overall_rating'] ?? 5 ) ) ),
			'title'          => sanitize_text_field( $review_data['title'] ?? '' ),
			'content'        => sanitize_textarea_field( $review_data['content'] ?? '' ),
			'status'         => sanitize_text_field( $review_data['status'] ?? 'approved' ),
			'created_at'     => $review_data['created_at'] ?? current_time( 'mysql', true ), // UTC, like every reviews row.
		);

		$data['updated_at'] = $data['created_at']; // An imported review is not news to the owner.

		if ( empty( $data['listing_id'] ) || empty( $data['content'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off migration read, no WP API, table name is the site table prefix
		$inserted = $wpdb->insert( "{$prefix}reviews", $data );

		return $inserted ? $wpdb->insert_id : false;
	}

	/**
	 * Get source terms for a given taxonomy and post.
	 *
	 * @param int    $post_id  Source post ID.
	 * @param string $taxonomy Source taxonomy name.
	 * @return string[] Array of term names.
	 */
	protected function get_source_terms( $post_id, $taxonomy ) {
		$terms = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		return $terms;
	}

	/**
	 * Safely get post meta, returning a default if empty.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $default_value Default value.
	 * @return mixed
	 */
	protected function get_source_meta( $post_id, $key, $default_value = '' ) {
		$value = get_post_meta( $post_id, $key, true );
		return ( '' !== $value && false !== $value ) ? $value : $default_value;
	}

	/**
	 * Move the listings of another directory plugin in the background, or only count them. The screen and the API share it.
	 *
	 * @since 2.3.0
	 *
	 * @param string $source  Source slug, see get_migrators().
	 * @param bool   $dry_run Only count.
	 * @return array<string, mixed>|\WP_Error imported, skipped, errors, total and dry_run; a real run also has run_id, status, processed, percent, messages and done.
	 */
	public static function run_source( string $source, bool $dry_run ) {
		foreach ( self::get_migrators() as $migrator ) {
			if ( $migrator->get_source_slug() !== $source ) {
				continue;
			}
			if ( ! $migrator->detect() ) {
				/* translators: %s: source plugin name */
				return new \WP_Error( 'listora_migration_no_data', sprintf( __( '%s data not found on this site.', 'wb-listora' ), $migrator->get_source_name() ), array( 'status' => 404 ) );
			}
			if ( ! $dry_run ) {
				$run_id = Background_Import::queue_migration( $source, (int) $migrator->get_source_count() );
				return is_wp_error( $run_id ) ? $run_id : (array) Background_Import::get_progress( $run_id ) + array( 'dry_run' => false );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 600 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- large migrations need more than the default time limit.
			}
			$stats = $migrator->migrate_all( $dry_run );
			return array(
				'imported' => (int) $stats['imported'],
				'skipped'  => (int) $stats['skipped'],
				'errors'   => (int) $stats['errors'],
				'total'    => (int) $stats['total'],
				'dry_run'  => $dry_run,
			);
		}
		/* translators: %s: source slug */
		return new \WP_Error( 'listora_migration_unknown', sprintf( __( 'Unknown migration source: %s', 'wb-listora' ), $source ), array( 'status' => 400 ) );
	}

	/**
	 * Get all registered migrators.
	 *
	 * @return Migration_Base[]
	 */
	public static function get_migrators() {
		return array(
			new Directorist_Migrator(),
			new Geodirectory_Migrator(),
			new BDP_Migrator(),
			new Listingpro_Migrator(),
			new Hivepress_Migrator(),
		);
	}
}
