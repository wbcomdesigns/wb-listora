<?php
/**
 * Import helper functions — public extension surface.
 *
 * These functions are the documented Free→Pro contract: Pro calls them
 * instead of internal classes such as `\WBListora\ImportExport\Term_Helper`,
 * which may be refactored freely. See
 * `audit/architecture/pro-coupling-contract.md`.
 *
 * @package WBListora
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

// Bootstrap the background-import subsystem. This file is require_once'd at
// plugin load (see wb-listora.php), so binding the Action Scheduler handlers
// here keeps the wiring inside the import-export module without editing the
// central plugin bootstrap. init() is idempotent (add_action de-dupes the
// same callback), so a double-include is harmless.
add_action(
	'init',
	static function () {
		if ( class_exists( '\WBListora\ImportExport\Background_Import' ) ) {
			\WBListora\ImportExport\Background_Import::init();
		}
	},
	5
);

if ( ! function_exists( 'wb_listora_set_taxonomy_terms' ) ) {
	/**
	 * Set taxonomy terms on a listing, creating terms that do not yet exist.
	 *
	 * Pro calls this documented surface; Free may call Term_Helper directly.
	 * Existing terms are matched by name (case-insensitive per `term_exists()`).
	 *
	 * @since 1.1.0
	 *
	 * @param int      $post_id  Listing post ID.
	 * @param string[] $terms    Array of term names.
	 * @param string   $taxonomy Taxonomy slug.
	 * @return int[] Resolved term IDs (after any creates).
	 */
	function wb_listora_set_taxonomy_terms( int $post_id, array $terms, string $taxonomy ): array {
		return \WBListora\ImportExport\Term_Helper::set_terms( $post_id, $terms, $taxonomy );
	}
}

if ( ! function_exists( 'wb_listora_set_location_terms' ) ) {
	/**
	 * Assign hierarchical Country > State > City location terms to a listing
	 * from an address array.
	 *
	 * Reads the same address array that feeds `_listora_address` and the geo
	 * row, so location terms agree with the map and displayed address.
	 *
	 * @since 1.1.0
	 *
	 * @param int                  $post_id Listing post ID.
	 * @param array<string, mixed> $address Address array with optional `country`/`state`/`city` keys.
	 * @return int[] Assigned location term IDs.
	 */
	function wb_listora_set_location_terms( int $post_id, array $address ): array {
		return \WBListora\ImportExport\Term_Helper::set_location_terms( $post_id, $address );
	}
}

if ( ! function_exists( 'wb_listora_get_demo_packs' ) ) {
	/**
	 * Every demo pack slug, in import order. Each maps to demo/{slug}-pack.php.
	 *
	 * The one list the setup wizard, the Settings re-import and WP-CLI read;
	 * three hand-kept copies had drifted (Settings imported 6 of the 9).
	 *
	 * @since 1.9.1
	 *
	 * @return string[]
	 */
	function wb_listora_get_demo_packs(): array {
		return array( 'restaurant', 'hotel', 'real-estate', 'job-board', 'general', 'classified', 'education', 'healthcare', 'place', 'event' );
	}
}

if ( ! function_exists( 'wb_listora_queue_demo_import' ) ) {
	/**
	 * Queue a demo-pack import on Action Scheduler batches (group `wb-listora`).
	 *
	 * The documented surface for the setup wizard, CLI, and Pro to trigger a
	 * resumable demo import. Tiny single packs fall back to a synchronous run
	 * inside {@see \WBListora\ImportExport\Background_Import}. Poll progress via
	 * `wb_listora_get_import_progress()` or the REST endpoint
	 * `/{namespace}/v1/import/progress/{run_id}`.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $packs Demo pack slugs to run, in order.
	 * @return string The run_id (empty string if the subsystem is unavailable).
	 */
	function wb_listora_queue_demo_import( array $packs ): string {
		if ( ! class_exists( '\WBListora\ImportExport\Background_Import' ) ) {
			return '';
		}
		return \WBListora\ImportExport\Background_Import::queue_demo( $packs );
	}
}

/**
 * Queue a competitor migration on Action Scheduler batches (group `wb-listora`).
 *
 * The documented surface Pro's migration screen uses. Poll progress with
 * wb_listora_get_import_progress() or GET /import/progress/{run_id}.
 *
 * @since 1.9.1
 *
 * @param string $source Migrator source slug (see wb_listora_get_migrators()).
 * @param int    $total  Source listing count, for the progress bar.
 * @return string|\WP_Error The run_id, or WP_Error for an unknown source.
 */
function wb_listora_queue_migration_import( $source, $total = 0 ) {
	return \WBListora\ImportExport\Background_Import::queue_migration( (string) $source, (int) $total );
}

if ( ! function_exists( 'wb_listora_queue_file_import' ) ) {
	/**
	 * Queue a large CSV/JSON file import on Action Scheduler batches.
	 *
	 * The file is staged into uploads so it outlives the request; retried
	 * batches resume from the stored cursor.
	 *
	 * @since 1.2.0
	 *
	 * @param string                   $kind      'csv' | 'json'.
	 * @param string                   $file_path Readable path to the source file.
	 * @param string                   $type_slug Listing type slug for new listings.
	 * @param array<int|string,string> $mapping   Column/field mapping (CSV only).
	 * @param int                      $total     Pre-counted row total (for progress UI).
	 * @return string|\WP_Error The run_id, or WP_Error if the file is unusable.
	 */
	function wb_listora_queue_file_import( string $kind, string $file_path, string $type_slug, array $mapping = array(), int $total = 0 ) {
		if ( ! class_exists( '\WBListora\ImportExport\Background_Import' ) ) {
			return new \WP_Error( 'listora_bg_import_unavailable', __( 'Background import is not available.', 'wb-listora' ) );
		}
		return \WBListora\ImportExport\Background_Import::queue_file( $kind, $file_path, $type_slug, $mapping, $total );
	}
}

/**
 * Download an image URL and attach it to a listing, owned by the listing's
 * author: the one sideload for every importer, Free and Pro.
 *
 * @since 2.0.0
 *
 * @param string $url     Image URL.
 * @param int    $post_id Listing ID.
 * @param string $name    File name; defaults to the URL's base name.
 * @param int    $timeout Download timeout in seconds.
 * @return int|\WP_Error Attachment ID.
 */
function wb_listora_sideload_listing_image( string $url, int $post_id, string $name = '', int $timeout = 300 ) {
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$tmp = download_url( esc_url_raw( $url ), $timeout );
	if ( is_wp_error( $tmp ) ) {
		return $tmp;
	}

	$file_array = array(
		'name'     => '' !== $name ? $name : basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
		'tmp_name' => $tmp,
	);

	$id = media_handle_sideload( $file_array, $post_id, null, array( 'post_author' => (int) get_post_field( 'post_author', $post_id ) ) );
	if ( is_wp_error( $id ) ) {
		wp_delete_file( $tmp );
	} else {
		update_post_meta( $id, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, '1' );
	}

	return $id;
}

/**
 * Save the gallery of an imported listing: the one place every importer uses, Free and Pro.
 *
 * Pictures that work replace the saved gallery; when none works, it stays as it was.
 * shortcut: importing the same file again downloads its pictures again, like the featured image does.
 *
 * @since 2.3.0
 *
 * @param int   $post_id Listing ID.
 * @param mixed $value   Media IDs and web addresses, as a list or as text with a comma, semicolon, "|" or space between them.
 * @return string[] Entries that could not be added.
 */
function wb_listora_import_gallery( int $post_id, $value ): array {
	$items  = is_array( $value ) ? $value : preg_split( '/[\s,;|]+/', is_scalar( $value ) ? (string) $value : '', -1, PREG_SPLIT_NO_EMPTY );
	$media  = (string) ( wp_get_upload_dir()['baseurl'] ?? '' );
	$ids    = array();
	$failed = array();

	foreach ( (array) $items as $item ) {
		$item = is_scalar( $item ) ? trim( (string) $item ) : (string) wp_json_encode( $item );
		$id   = 0;
		if ( ctype_digit( $item ) ) {
			$id = (int) $item;
		} elseif ( '' !== $media && str_starts_with( $item, $media . '/' ) ) {
			$id = attachment_url_to_postid( $item );
		} elseif ( wp_http_validate_url( $item ) ) {
			$id = wb_listora_sideload_listing_image( $item, $post_id, '', 15 ); // A gallery has many: one slow server must not hold the import.
			if ( ! is_wp_error( $id ) && ! wp_attachment_is_image( $id ) ) {
				wp_delete_attachment( $id, true ); // Just downloaded, and no picture.
			}
		}

		if ( ! is_wp_error( $id ) && $id && wp_attachment_is_image( $id ) ) {
			$ids[] = (int) $id;
		} else {
			$failed[] = $item;
		}
	}

	if ( $ids ) {
		\WBListora\Core\Meta_Handler::set_value( $post_id, 'gallery', array_values( array_unique( $ids ) ) );
	}
	return $failed;
}

/**
 * The report line for pictures wb_listora_import_gallery() could not add.
 *
 * @since 2.3.0
 *
 * @param string   $where  "Row 12", "Feature 3" or the listing's title.
 * @param string[] $failed Entries that could not be added.
 * @return string
 */
function wb_listora_import_gallery_message( string $where, array $failed ): string {
	/* translators: 1: row reference such as "Row 12", 2: comma-separated picture addresses or media IDs */
	return sprintf( __( '%1$s: these gallery pictures could not be added: %2$s.', 'wb-listora' ), $where, implode( ', ', $failed ) );
}

if ( ! function_exists( 'wb_listora_get_import_progress' ) ) {
	/**
	 * Read the progress of a background-import run.
	 *
	 * @since 1.2.0
	 *
	 * @param string $run_id Run identifier returned by a queue_* function.
	 * @return array<string,mixed>|null Progress payload, or null if unknown.
	 */
	function wb_listora_get_import_progress( string $run_id ): ?array {
		if ( ! class_exists( '\WBListora\ImportExport\Background_Import' ) ) {
			return null;
		}
		return \WBListora\ImportExport\Background_Import::get_progress( $run_id );
	}
}

/**
 * Labels of the fields a stored listing's type requires and it leaves empty. A field its plan hides is not
 * asked for.
 *
 * @since 2.3.0
 *
 * @param int                                $post_id    Listing.
 * @param \WBListora\Core\Listing_Type|null $type       Its type.
 * @param int[]|null                         $categories Categories this save sets, or null for the stored ones.
 * @param array<string, mixed>               $values     Field values this save sets, by field key.
 * @return string[]
 */
function wb_listora_missing_required_labels( int $post_id, $type, ?array $categories = null, array $values = array() ): array {
	if ( $post_id <= 0 || ! $type ) {
		return array();
	}
	$values += \WBListora\Core\Meta_Handler::get_all_values( $post_id );
	$values[ \WBListora\Core\Field::CATEGORY_SOURCE ] = null === $categories
		? \WBListora\Core\Field::category_condition_values_for( $post_id )
		: \WBListora\Core\Field::category_condition_values( $categories );
	$missing = $type->missing_required_fields( $values );
	$locked  = \WBListora\Core\Entitlements::locked( \WBListora\Core\Entitlements::for_listing( $post_id ), array_keys( $missing ) );
	return array_values( array_diff_key( $missing, array_flip( $locked ) ) );
}

/**
 * After an import or a migration writes a listing: if a field its type requires is empty, keep the
 * listing as a draft instead of publishing it, and say which fields are missing. The row is kept,
 * not dropped, so nothing from the source is lost; the owner fills the gaps and publishes.
 *
 * @since 2.1.3
 *
 * @param int    $post_id   Imported listing.
 * @param string $type_slug Its listing type.
 * @return string[] Labels of the missing fields; empty when the listing is complete.
 */
function wb_listora_import_hold_incomplete( int $post_id, string $type_slug ): array {
	$type    = $post_id > 0 && '' !== $type_slug ? \WBListora\Core\Listing_Type_Registry::instance()->get( $type_slug ) : null;
	$missing = wb_listora_missing_required_labels( $post_id, $type );
	if ( ! $missing ) {
		return array();
	}

	if ( 'publish' === get_post_status( $post_id ) ) {
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
	}

	return $missing;
}

/**
 * The report line for a listing kept as a draft by wb_listora_import_hold_incomplete().
 *
 * @since 2.1.3
 *
 * @param string   $where   "Row 12", "Feature 3", "Listing #88".
 * @param string[] $missing Missing field labels.
 * @return string
 */
function wb_listora_import_incomplete_message( string $where, array $missing ): string {
	/* translators: 1: row reference such as "Row 12", 2: comma-separated field names */
	return sprintf( __( '%1$s: imported as a draft, missing %2$s. Fill them in and publish.', 'wb-listora' ), $where, implode( ', ', $missing ) );
}

/**
 * Before an import saves a row: the fields whose value cannot be read. A value that is lost whole is taken
 * out of the row, so it neither looks filled in nor clears what a listing already has. An option written as
 * its label becomes the stored option value, so the editor and the filters know it.
 *
 * @since 2.3.1
 *
 * @param array<string,mixed> $fields    Row values by field key.
 * @param string              $type_slug Listing type of the row.
 * @param string              $prefix    What the field keys start with; other keys are left alone.
 * @return string[] Field labels; empty when all is read.
 */
function wb_listora_import_unread( array &$fields, string $type_slug = '', string $prefix = '' ): array {
	$unread   = array();
	$registry = \WBListora\Core\Listing_Type_Registry::instance();
	$types    = array_filter( array_merge( array( $registry->get( $type_slug ) ), array_values( $registry->get_all() ) ) );
	$blank    = static function ( $value ): bool {
		$filled = false;
		$value  = is_string( $value ) ? json_decode( $value, true ) ?? $value : $value;
		$value  = (array) $value;
		array_walk_recursive(
			$value,
			static function ( $leaf, $key ) use ( &$filled ) {
				// A day or a currency on its own says nothing.
				$filled = $filled || ( ! in_array( $key, array( 'day', 'currency' ), true ) && is_scalar( $leaf ) && false !== $leaf && '' !== trim( (string) $leaf ) );
			}
		);
		return ! $filled;
	};

	foreach ( $fields as $key => $value ) {
		if ( ! str_starts_with( (string) $key, $prefix ) || $blank( $value ) ) {
			continue;
		}
		$name  = substr( (string) $key, strlen( $prefix ) );
		$field = null;
		foreach ( $types as $type ) {
			$field = $type->get_field( $name );
			if ( $field ) {
				break;
			}
		}
		if ( ! $field || 'checkbox' === $field->get_type() ) {
			continue;
		}

		if ( in_array( $field->get_type(), array( 'select', 'radio', 'multiselect' ), true ) ) {
			list( $found, $others ) = $field->match_options( $value );
			if ( $found ) {
				$fields[ $key ] = 'multiselect' === $field->get_type() ? $found : $found[0];
			} else {
				unset( $fields[ $key ] );
			}
			if ( $others ) {
				$unread[] = $field->get_label();
			}
			continue;
		}

		$clean = call_user_func( $field->get_sanitize_callback(), $value );
		$lost  = $blank( $clean );
		$part  = false;
		if ( 'price' === $field->get_type() ) {
			// "1.250" may be a thousand or one and a quarter, so a file's plain number is not guessed either.
			$lost = $lost || ( is_string( $value ) && preg_match( '/^[1-9]\d{0,2}\.\d{3}$/', trim( $value ) ) );
		} elseif ( 'business_hours' === $field->get_type() ) {
			$lost = ! wb_listora_normalize_hours( $clean );
		} elseif ( 'file' === $field->get_type() ) {
			$lost = ! $clean;
		} elseif ( 'social_links' === $field->get_type() ) {
			$links = is_string( $value ) ? json_decode( $value, true ) : $value;
			$links = is_array( $links ) ? array_filter( $links ) : preg_grep( '/\w\.\w/', (array) preg_split( '/[\s,;|]+/', (string) $value ) );
			$part  = count( $clean ) < count( (array) $links );
		}

		if ( $lost ) {
			unset( $fields[ $key ] );
		}
		if ( $lost || $part ) {
			$unread[] = $field->get_label();
		}
	}
	return $unread;
}

/**
 * The report line for values wb_listora_import_unread() could not read.
 *
 * @since 2.3.1
 *
 * @param string   $where  "Row 12", "Feature 3" or the listing's title.
 * @param string[] $unread Field labels.
 * @return string
 */
function wb_listora_import_unread_message( string $where, array $unread ): string {
	/* translators: 1: row reference such as "Row 12", 2: comma-separated field names */
	return sprintf( __( '%1$s: could not read %2$s in full. Check the listing and complete it by hand.', 'wb-listora' ), $where, implode( ', ', $unread ) );
}
