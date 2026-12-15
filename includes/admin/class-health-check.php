<?php
/**
 * Health Check — admin trust signal page.
 *
 * Renders a card grid of pass/fail/warning checks so site owners can
 * confirm WB Listora is "100% working" at a glance. Each check returns
 * one of three states (`pass`, `fail`, `warn`) plus an explanation and
 * optional fix link.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Self-diagnostic page for WB Listora.
 */
class Health_Check {

	const STATE_PASS = 'pass';
	const STATE_FAIL = 'fail';
	const STATE_WARN = 'warn';

	/**
	 * Run all checks and render the page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_listora_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wb-listora' ) );
		}

		$checks = $this->run_checks();

		$summary = array(
			self::STATE_PASS => 0,
			self::STATE_FAIL => 0,
			self::STATE_WARN => 0,
		);
		foreach ( $checks as $check ) {
			++$summary[ $check['state'] ];
		}

		?>
		<div class="wrap wb-listora-admin listora-health-page">
			<?php
			wb_listora_render_admin_header(
				array(
					'title'       => __( 'Health Check', 'wb-listora' ),
					'icon'        => 'activity',
					/* translators: %s: product name */
					'description' => sprintf( __( 'Verify that %s is wired up correctly. Each card runs a live check on activation, cron, pages, and the server environment.', 'wb-listora' ), wb_listora_brand_name() ),
				)
			);
			?>

			<?php $this->render_summary( $summary ); ?>

			<div class="listora-health-grid">
				<?php foreach ( $checks as $check ) : ?>
					<?php $this->render_card( $check ); ?>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the pass/warn/fail summary pills above the grid.
	 *
	 * @param array<string,int> $summary State => count map.
	 * @return void
	 */
	private function render_summary( array $summary ): void {
		?>
		<div class="listora-health-summary">
			<span class="is-pass">
				<?php
				printf(
					/* translators: %d: count of passing checks */
					esc_html( _n( '%d passing', '%d passing', $summary[ self::STATE_PASS ], 'wb-listora' ) ),
					(int) $summary[ self::STATE_PASS ]
				);
				?>
			</span>
			<?php if ( $summary[ self::STATE_WARN ] > 0 ) : ?>
				<span class="is-warn">
					<?php
					printf(
						/* translators: %d: count of warning checks */
						esc_html( _n( '%d warning', '%d warnings', $summary[ self::STATE_WARN ], 'wb-listora' ) ),
						(int) $summary[ self::STATE_WARN ]
					);
					?>
				</span>
			<?php endif; ?>
			<?php if ( $summary[ self::STATE_FAIL ] > 0 ) : ?>
				<span class="is-fail">
					<?php
					printf(
						/* translators: %d: count of failed checks */
						esc_html( _n( '%d failing', '%d failing', $summary[ self::STATE_FAIL ], 'wb-listora' ) ),
						(int) $summary[ self::STATE_FAIL ]
					);
					?>
				</span>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the diagnostics as a single `.listora-settings-block` card,
	 * suitable for embedding inside Settings → Advanced. Mirrors the markup
	 * shape used by every other settings section so the tab is uniform.
	 *
	 * Called from `Advanced_Settings_Tab::render()` after the existing
	 * Cache / Maintenance / Debug / Data Management cards. The full-page
	 * `render()` method above is preserved for the legacy `?page=listora-health`
	 * URL (which now redirects to the Advanced tab anchor).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_section(): void {
		$checks  = $this->run_checks();
		$summary = array(
			self::STATE_PASS => 0,
			self::STATE_FAIL => 0,
			self::STATE_WARN => 0,
		);
		foreach ( $checks as $check ) {
			++$summary[ $check['state'] ];
		}
		?>
		<section class="listora-settings-block listora-health-block">
			<div class="listora-settings-block__head">
				<h3 class="listora-settings-block__title"><?php esc_html_e( 'Health Check', 'wb-listora' ); ?></h3>
				<p class="listora-settings-block__desc"><?php esc_html_e( 'Verify activation, cron, pages, and the server environment. Each card runs a live check on page load.', 'wb-listora' ); ?></p>
			</div>
			<div class="listora-health-block__body">
				<?php $this->render_summary( $summary ); ?>
				<div class="listora-health-grid">
					<?php foreach ( $checks as $check ) : ?>
						<?php $this->render_card( $check ); ?>
					<?php endforeach; ?>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Render a single check card.
	 *
	 * @param array{label:string,state:string,description:string,fix_url?:string,fix_label?:string} $check Single check result.
	 * @return void
	 */
	private function render_card( array $check ): void {
		$state  = $check['state'];
		$icon   = self::STATE_PASS === $state ? '✓' : ( self::STATE_FAIL === $state ? '✗' : '!' );
		$class  = 'listora-health-card__icon listora-health-card__icon--' . $state;
		$fix    = isset( $check['fix_url'] ) ? (string) $check['fix_url'] : '';
		$flabel = isset( $check['fix_label'] ) ? (string) $check['fix_label'] : __( 'Fix this →', 'wb-listora' );
		?>
		<div class="listora-health-card">
			<div class="<?php echo esc_attr( $class ); ?>" aria-hidden="true"><?php echo esc_html( $icon ); ?></div>
			<div class="listora-health-card__body">
				<p class="listora-health-card__title"><?php echo esc_html( $check['label'] ); ?></p>
				<p class="listora-health-card__desc"><?php echo esc_html( $check['description'] ); ?></p>
				<?php if ( '' !== $fix ) : ?>
					<a class="listora-health-card__fix" href="<?php echo esc_url( $fix ); ?>"><?php echo esc_html( $flabel ); ?></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Build the list of checks. Keep each one cheap (no remote calls).
	 *
	 * @return array<int, array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}>
	 */
	private function run_checks() {
		$checks = array();

		// 1. DB tables.
		$checks[] = $this->check_database_tables();

		// 2-3. Cron events.
		$checks[] = $this->check_cron_event(
			'wb_listora_check_expirations',
			__( 'Listing expiration cron', 'wb-listora' ),
			__( 'Runs twice daily to flip expired listings to the `listora_expired` status.', 'wb-listora' )
		);
		$checks[] = $this->check_cron_event(
			'wb_listora_cleanup_unverified_listings',
			__( 'Unverified listings cron', 'wb-listora' ),
			__( 'Runs daily to clean up listings whose author never confirmed their email.', 'wb-listora' )
		);

		// 4. The search index is usable, not merely present.
		$checks[] = $this->check_search_index();

		// 4b. Live listings that never got a type.
		$checks[] = $this->check_typeless_listings();

		// 5. Essential pages exist with the right blocks.
		$checks[] = $this->check_essential_pages();

		// 5. Permalinks not Plain.
		$checks[] = $this->check_permalinks();

		// 6. PHP version.
		$checks[] = $this->check_php_version();

		// 7. Memory limit.
		$checks[] = $this->check_memory_limit();

		return $checks;
	}

	/**
	 * Published or pending listings with no listing type.
	 *
	 * Listings that went live before the type guard have no fields, location or
	 * photo on their cards and render as a bare page. Opening one in the editor
	 * lets the owner pick its type; this finds them.
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_typeless_listings() {
		$label = __( 'Listings without a type', 'wb-listora' );
		$query = new \WP_Query(
			array(
				'post_type'      => 'listora_listing',
				'post_status'    => array( 'publish', 'pending' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- admin-only health check, one bounded count.
					array(
						'taxonomy' => 'listora_listing_type',
						'operator' => 'NOT EXISTS',
					),
				),
			)
		);
		$count = (int) $query->found_posts;

		if ( 0 === $count ) {
			return array(
				'label'       => $label,
				'state'       => self::STATE_PASS,
				'description' => __( 'Every live listing has a listing type.', 'wb-listora' ),
			);
		}

		return array(
			'label'       => $label,
			'state'       => self::STATE_WARN,
			'description' => sprintf(
				/* translators: %s: number of listings */
				_n( '%s published or pending listing has no listing type, so it shows without fields, location or photo. Open it and choose a type.', '%s published or pending listings have no listing type, so they show without fields, location or photo. Open each and choose a type.', $count, 'wb-listora' ),
				number_format_i18n( $count )
			),
			'fix_url'     => add_query_arg(
				array(
					'post_type'           => 'listora_listing',
					'listora_type_filter' => Listing_Columns::NO_TYPE_FILTER,
				),
				admin_url( 'edit.php' )
			),
			'fix_label'   => __( 'Show these listings →', 'wb-listora' ),
		);
	}

	/**
	 * Verify all 10 custom DB tables exist.
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_database_tables() {
		$missing = \WBListora\Activator::missing_tables();

		if ( empty( $missing ) ) {
			return array(
				'label'       => __( 'Database tables', 'wb-listora' ),
				'state'       => self::STATE_PASS,
				'description' => sprintf(
					/* translators: 1: number of tables, 2: product name */
					_n( '%1$d %2$s table is present.', 'All %1$d %2$s tables are present.', count( \WBListora\Activator::REQUIRED_TABLES ), 'wb-listora' ),
					count( \WBListora\Activator::REQUIRED_TABLES ),
					wb_listora_brand_name()
				),
			);
		}

		return array(
			'label'       => __( 'Database tables', 'wb-listora' ),
			'state'       => self::STATE_FAIL,
			'description' => sprintf(
				/* translators: 1: comma-separated table list, 2: product name */
				__( 'Missing %1$s. Re-activate %2$s to recreate them.', 'wb-listora' ),
				implode( ', ', $missing ),
				wb_listora_brand_name()
			),
			'fix_url'     => admin_url( 'plugins.php' ),
			'fix_label'   => __( 'Open Plugins page →', 'wb-listora' ),
		);
	}

	/**
	 * Verify the search index is USABLE, not merely present.
	 *
	 * An empty-but-present index (imports before the indexer ran, a restored
	 * database, a truncated table) makes search return nothing, and a missing
	 * FULLTEXT index silently degrades keyword search. Both offer the Rebuild
	 * Search Index control.
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_search_index() {
		global $wpdb;

		$label     = __( 'Search index', 'wb-listora' );
		$table     = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'search_index';
		$fix_url   = wp_nonce_url(
			add_query_arg(
				array(
					'page'   => 'listora-settings',
					'action' => 'reindex',
				),
				admin_url( 'admin.php' )
			),
			'listora_reindex'
		);
		$fix_label = __( 'Rebuild Search Index →', 'wb-listora' );

		// Published listings are what the index is expected to contain, so only
		// published rows are counted against them: the index also keeps drafts,
		// pending and expired rows for owner views. With no published listings,
		// an empty index is correct rather than broken.
		$published = (int) wp_count_posts( 'listora_listing' )->publish;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$indexed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'publish'" );

		if ( $published > 0 && 0 === $indexed ) {
			return array(
				'label'       => $label,
				'state'       => self::STATE_FAIL,
				'description' => sprintf(
					/* translators: %s: number of published listings */
					_n( 'The index is empty while %s published listing exists, so search returns no results. Rebuild it.', 'The index is empty while %s published listings exist, so search returns no results. Rebuild it.', (int) $published, 'wb-listora' ),
					number_format_i18n( $published )
				),
				'fix_url'     => $fix_url,
				'fix_label'   => $fix_label,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$has_fulltext = (bool) $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Index_type = 'FULLTEXT'" );

		if ( ! $has_fulltext ) {
			return array(
				'label'       => $label,
				'state'       => self::STATE_WARN,
				'description' => __( 'The FULLTEXT index is missing, so keyword search falls back to slower, less accurate matching. Rebuilding recreates it.', 'wb-listora' ),
				'fix_url'     => $fix_url,
				'fix_label'   => $fix_label,
			);
		}

		// A large shortfall means the index is stale rather than absent — the
		// same silent wrong-results failure, just partial.
		if ( $published > 0 && $indexed < (int) floor( $published * 0.9 ) ) {
			return array(
				'label'       => $label,
				'state'       => self::STATE_WARN,
				'description' => sprintf(
					/* translators: 1: indexed rows, 2: published listings */
					_n( 'Only %1$s of %2$s published listing is indexed, so search results are incomplete.', 'Only %1$s of %2$s published listings are indexed, so search results are incomplete.', (int) $published, 'wb-listora' ),
					number_format_i18n( $indexed ),
					number_format_i18n( $published )
				),
				'fix_url'     => $fix_url,
				'fix_label'   => $fix_label,
			);
		}

		return array(
			'label'       => $label,
			'state'       => self::STATE_PASS,
			'description' => sprintf(
				/* translators: %s: number of indexed listings */
				_n( '%s listing indexed, with the FULLTEXT index in place.', '%s listings indexed, with the FULLTEXT index in place.', (int) $indexed, 'wb-listora' ),
				number_format_i18n( $indexed )
			),
		);
	}

	/**
	 * Verify a cron hook is registered.
	 *
	 * @param string $hook        Cron hook name.
	 * @param string $label       Card label.
	 * @param string $description Card description on success.
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_cron_event( $hook, $label, $description ) {
		// Use the AS-aware check: these crons run on Action Scheduler (via
		// Cron_Scheduler), so wp_next_scheduled() alone reports false negatives.
		if ( \WBListora\Workflow\Cron_Scheduler::has_scheduled( $hook ) ) {
			return array(
				'label'       => $label,
				'state'       => self::STATE_PASS,
				'description' => $description,
			);
		}

		return array(
			'label'       => $label,
			'state'       => self::STATE_FAIL,
			'description' => sprintf(
				/* translators: 1: cron hook name, 2: product name */
				__( 'Cron hook %1$s is not scheduled. Deactivate and reactivate %2$s to re-register it.', 'wb-listora' ),
				$hook,
				wb_listora_brand_name()
			),
			'fix_url'     => admin_url( 'plugins.php' ),
			'fix_label'   => __( 'Open Plugins page →', 'wb-listora' ),
		);
	}

	/**
	 * Verify the 3 essential pages exist with the correct block.
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_essential_pages() {
		$expected = array(
			'wb_listora_directory_page_id'  => array(
				'name'  => __( 'Directory', 'wb-listora' ),
				'block' => 'listora/listing-grid',
			),
			'wb_listora_submission_page_id' => array(
				'name'  => __( 'Add Listing', 'wb-listora' ),
				'block' => 'listora/listing-submission',
			),
			'wb_listora_dashboard_page_id'  => array(
				'name'  => __( 'My Dashboard', 'wb-listora' ),
				'block' => 'listora/user-dashboard',
			),
		);

		$missing = array();
		foreach ( $expected as $option_key => $info ) {
			$page_id = (int) get_option( $option_key, 0 );
			if ( $page_id <= 0 || 'page' !== get_post_type( $page_id ) ) {
				$missing[] = $info['name'];
				continue;
			}
			$post = get_post( $page_id );
			if ( ! $post || ! has_block( $info['block'], $post ) ) {
				$missing[] = $info['name'];
			}
		}

		if ( empty( $missing ) ) {
			return array(
				'label'       => __( 'Essential pages', 'wb-listora' ),
				'state'       => self::STATE_PASS,
				'description' => __( 'Directory, Add Listing and My Dashboard pages exist with the correct blocks.', 'wb-listora' ),
			);
		}

		return array(
			'label'       => __( 'Essential pages', 'wb-listora' ),
			'state'       => self::STATE_FAIL,
			'description' => sprintf(
				/* translators: 1: comma-separated page list, 2: product name */
				__( 'Missing or misconfigured: %1$s. Reactivate %2$s to auto-create them.', 'wb-listora' ),
				implode( ', ', $missing ),
				wb_listora_brand_name()
			),
			'fix_url'     => admin_url( 'plugins.php' ),
			'fix_label'   => __( 'Open Plugins page →', 'wb-listora' ),
		);
	}

	/**
	 * Pretty permalinks check — Plain permalinks break listing single URLs.
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_permalinks() {
		$structure = (string) get_option( 'permalink_structure', '' );

		if ( '' === $structure ) {
			return array(
				'label'       => __( 'Permalinks', 'wb-listora' ),
				'state'       => self::STATE_FAIL,
				'description' => __( 'Permalinks are set to Plain. Listing URLs and pretty taxonomy links will not work.', 'wb-listora' ),
				'fix_url'     => admin_url( 'options-permalink.php' ),
				'fix_label'   => __( 'Open Permalink settings →', 'wb-listora' ),
			);
		}

		return array(
			'label'       => __( 'Permalinks', 'wb-listora' ),
			'state'       => self::STATE_PASS,
			'description' => sprintf(
				/* translators: %s: permalink structure */
				__( 'Pretty permalinks are enabled (%s).', 'wb-listora' ),
				$structure
			),
		);
	}

	/**
	 * PHP at or above the plugin's minimum (WB_LISTORA_MIN_PHP).
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_php_version() {
		$version = PHP_VERSION;

		if ( version_compare( $version, WB_LISTORA_MIN_PHP, '>=' ) ) {
			return array(
				'label'       => __( 'PHP version', 'wb-listora' ),
				'state'       => self::STATE_PASS,
				'description' => sprintf(
					/* translators: 1: PHP version, 2: minimum PHP version */
					__( 'Running PHP %1$s - meets the %2$s minimum.', 'wb-listora' ),
					$version,
					WB_LISTORA_MIN_PHP
				),
			);
		}

		return array(
			'label'       => __( 'PHP version', 'wb-listora' ),
			'state'       => self::STATE_FAIL,
			'description' => sprintf(
				/* translators: 1: PHP version, 2: product name, 3: minimum PHP version */
				__( 'PHP %1$s detected - %2$s requires %3$s or newer. Ask your host to upgrade.', 'wb-listora' ),
				$version,
				wb_listora_brand_name(),
				WB_LISTORA_MIN_PHP
			),
		);
	}

	/**
	 * Memory limit ≥ 128M.
	 *
	 * @return array{label:string,state:string,description:string,fix_url?:string,fix_label?:string}
	 */
	private function check_memory_limit() {
		$raw   = ini_get( 'memory_limit' );
		$bytes = wp_convert_hr_to_bytes( $raw );
		$min   = 128 * MB_IN_BYTES;

		if ( $bytes >= $min ) {
			return array(
				'label'       => __( 'Memory limit', 'wb-listora' ),
				'state'       => self::STATE_PASS,
				'description' => sprintf(
					/* translators: %s: memory limit */
					__( 'PHP memory_limit = %s - comfortably above the 128M minimum.', 'wb-listora' ),
					$raw
				),
			);
		}

		return array(
			'label'       => __( 'Memory limit', 'wb-listora' ),
			'state'       => self::STATE_WARN,
			'description' => sprintf(
				/* translators: %s: memory limit */
				__( 'PHP memory_limit = %s. Increase to at least 128M in wp-config.php or php.ini for reliable image uploads and CSV imports.', 'wb-listora' ),
				$raw
			),
		);
	}
}
