<?php
/**
 * Every setting an owner can change, described once as data.
 *
 * The get-settings and update-settings abilities read this list. Saving goes through the same
 * code as the settings screen: Settings_Page::sanitize(), the Features tab, or the add-on's own
 * save function. A test compares this list with the fields the screen prints.
 *
 * @package WBListora\Core
 * @since 2.3.0
 */

namespace WBListora\Core;

use WBListora\Admin\Features_Settings_Tab;
use WBListora\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and changes settings by id.
 */
final class Settings_Registry {

	/**
	 * What a stored secret is shown as. Sent back, it changes nothing.
	 */
	const HIDDEN = '********';

	/**
	 * Settings that guard the site: their values from closed to open. A step to a later value needs a yes,
	 * as every secret does. An add-on's row can say the same in `opens`.
	 */
	const OPENS = array(
		'app_password_login'        => array( false, true ),
		'feature.outgoing_webhooks' => array( false, true ),
		'visibility'                => array( 'coming_soon', 'private', 'public' ),
		'visibility_scope'          => array( 'site', 'directory' ),
		'moderation'                => array( 'manual', 'auto_approve' ),
		'reviews.auto_approve'      => array( false, true ),
		'need_moderation'           => array( 'manual', 'auto' ),
		'submission_who'            => array( 'roles', 'any' ),
		'captcha_provider'          => array( 'a provider', 'none' ),
	);

	/**
	 * The settings, id => row.
	 *
	 * A row has section (a settings tab), group (the box on it), label, type and description. Optional:
	 * choices (value => label), min, max, default, secret, option (a WordPress option of its own; add
	 * `key` when that option is an array), read and write (callables), opens (values from closed to open).
	 * Types: boolean, integer, number, string, html, url, email, color, list, page.
	 * Without option or write, the id is a key in wb_listora_settings; "." goes one level down.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$rows = array_merge( self::general(), self::submissions(), self::maps(), self::credits(), self::advanced(), self::notifications(), self::features() );

		/**
		 * Filters the settings AI tools and scripts can read and change. Add-ons add their own rows.
		 *
		 * @since 2.3.0
		 *
		 * @param array<string, array<string, mixed>> $rows Setting id => row.
		 */
		$rows     = (array) apply_filters( 'wb_listora_settings_registry', $rows );
		$sections = self::sections();
		$defaults = wb_listora_get_default_settings();
		$ranges   = Settings_Page::bounded_int_ranges();
		$choices  = Settings_Page::allowed_choices();

		foreach ( $rows as $id => $row ) {
			// A section that is not on the screen belongs to a feature that is off.
			if ( ! isset( $sections[ $row['section'] ] ) ) {
				unset( $rows[ $id ] );
				continue;
			}
			if ( isset( $ranges[ $id ] ) ) {
				list( $row['min'], $row['max'] ) = $ranges[ $id ];
			} elseif ( 'integer' === $row['type'] && ! isset( $row['min'] ) ) {
				$row['min'] = 0;
			}
			if ( isset( $choices[ $id ] ) ) {
				$row['choices'] = array_intersect_key( $row['choices'] ?? array(), array_flip( $choices[ $id ] ) ) + array_combine( $choices[ $id ], $choices[ $id ] );
			}
			if ( ! array_key_exists( 'default', $row ) ) {
				$row['default'] = self::dig( $defaults, $id );
			}
			$rows[ $id ] = $row;
		}
		return $rows;
	}

	/**
	 * The sections, as the settings screen shows them.
	 *
	 * @return array<string, string> Tab id => label.
	 */
	public static function sections(): array {
		$sections = array();
		foreach ( Settings_Page::get_nav_groups() as $group ) {
			foreach ( $group['tabs'] as $id => $tab ) {
				$sections[ (string) $id ] = (string) ( $tab['label'] ?? $id );
			}
		}
		return $sections;
	}

	/**
	 * Current values, id => value. Secrets are masked.
	 *
	 * @param array<string, array<string, mixed>> $rows   Rows.
	 * @param array<string, mixed>|null           $stored Settings to read from; null for the saved ones.
	 * @return array<string, mixed>
	 */
	public static function values( array $rows, ?array $stored = null ): array {
		$stored ??= (array) get_option( Settings_Page::OPTION_KEY, array() );
		$values   = array();
		foreach ( $rows as $id => $row ) {
			if ( isset( $row['read'] ) ) {
				$value = $row['read']( $stored );
			} elseif ( isset( $row['option'] ) ) {
				$value = get_option( $row['option'], isset( $row['key'] ) ? array() : $row['default'] );
				$value = isset( $row['key'] ) ? ( ( (array) $value )[ $row['key'] ] ?? $row['default'] ) : $value;
			} else {
				$value = self::dig( $stored, $id ) ?? $row['default'];
			}
			$value         = null === $value ? null : self::cast( $value, $row['type'] );
			$values[ $id ] = ! empty( $row['secret'] ) && '' !== (string) $value ? self::HIDDEN : $value;
		}
		return $values;
	}

	/**
	 * Change settings: all of them, or none when one is wrong.
	 *
	 * @param array<string, mixed> $changes Setting id => new value.
	 * @param bool                 $dry_run Only say what would change.
	 * @param bool                 $confirm The owner agreed to a change of a key, or one that opens the site.
	 * @return array<string, array{old:mixed,new:mixed,needs_confirm?:bool}>|\WP_Error Only the settings that change.
	 */
	public static function update( array $changes, bool $dry_run = false, bool $confirm = false ) {
		$rows    = self::all();
		$unknown = array_diff( array_keys( $changes ), array_keys( $rows ) );
		if ( $unknown ) {
			return self::refuse(
				array_fill_keys( $unknown, __( 'This is not a setting here, or its feature is off.', 'wb-listora' ) )
			);
		}

		$errors = array();
		foreach ( $changes as $id => $value ) {
			if ( ! empty( $rows[ $id ]['secret'] ) && self::HIDDEN === $value ) {
				unset( $changes[ $id ] ); // The mask came back: keep the real one.
				continue;
			}
			$checked = self::check( $value, $rows[ $id ] );
			if ( is_wp_error( $checked ) ) {
				$errors[ $id ] = $checked->get_error_message();
			} else {
				$changes[ $id ] = $checked;
			}
		}
		if ( $errors ) {
			return self::refuse( $errors );
		}

		$rows   = array_intersect_key( $rows, $changes );
		$old    = self::values( $rows );
		$shared = array_filter( $changes, static fn( $id ) => ! isset( $rows[ $id ]['option'] ) && ! isset( $rows[ $id ]['write'] ), ARRAY_FILTER_USE_KEY );
		$own    = array_diff_key( $changes, $shared );
		$stored = $shared ? Settings_Page::sanitize( self::nest( $shared ) ) : null;
		$new    = array_merge( self::values( $rows, $stored ), $own );

		foreach ( $shared as $id => $value ) {
			// The sanitizer may tidy text, but must not throw a value away.
			if ( empty( $rows[ $id ]['secret'] ) && ! self::is_empty( $value ) && self::is_empty( $new[ $id ] ) ) {
				$errors[ $id ] = __( 'This value cannot be saved.', 'wb-listora' );
			}
		}
		if ( $errors ) {
			return self::refuse( $errors );
		}

		$result = array();
		foreach ( $changes as $id => $value ) {
			$secret = ! empty( $rows[ $id ]['secret'] );
			if ( $secret ) {
				$new[ $id ] = '' === $value ? '' : self::HIDDEN;
			}
			if ( ( $secret && '' !== $value ) || $old[ $id ] !== $new[ $id ] ) {
				$result[ $id ] = array(
					'old' => $old[ $id ],
					'new' => $new[ $id ],
				);
				if ( $secret || self::opens( $id, $rows[ $id ], $old[ $id ], $new[ $id ] ) ) {
					$result[ $id ]['needs_confirm'] = true;
				}
			}
		}
		if ( $dry_run ) {
			return $result;
		}
		$sensitive = array_keys( array_filter( $result, static fn( $change ) => isset( $change['needs_confirm'] ) ) );
		if ( $sensitive && ! $confirm ) {
			return self::refuse( array_fill_keys( $sensitive, __( 'This changes a key, lets more people, posts or services in, or deletes older entries. Ask the site owner, then send confirm: true.', 'wb-listora' ) ) );
		}

		if ( null !== $stored ) {
			update_option( Settings_Page::OPTION_KEY, $stored, false );
			wb_listora_get_setting( null, null, true );
		}
		foreach ( $own as $id => $value ) {
			if ( isset( $rows[ $id ]['write'] ) ) {
				$rows[ $id ]['write']( $value );
			} else {
				$option = $rows[ $id ]['option'];
				$value  = is_bool( $value ) ? (int) $value : $value; // update_option() does not save false over a missing option.
				update_option( $option, isset( $rows[ $id ]['key'] ) ? array_merge( (array) get_option( $option, array() ), array( $rows[ $id ]['key'] => $value ) ) : $value );
			}
		}
		$new = self::values( $rows );
		foreach ( $result as $id => $change ) {
			if ( empty( $rows[ $id ]['secret'] ) && $new[ $id ] === $change['old'] ) {
				$errors[] = $id;
			}
			$result[ $id ]['new'] = $new[ $id ];
		}
		if ( $errors ) {
			/* translators: %s: setting names */
			return new \WP_Error( 'listora_setting_not_saved', sprintf( __( 'The site did not save: %s. Other settings you sent are saved.', 'wb-listora' ), implode( ', ', $errors ) ), array( 'status' => 500 ) );
		}
		return $result;
	}

	/**
	 * What is wrong with settings in the shape they are stored in, such as an export file.
	 *
	 * Only what is sent is checked. An empty value means the default, and a page is only checked for being
	 * a number: a file from another site names pages of that site.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return \WP_Error|null Null when nothing is wrong.
	 */
	public static function problems( array $settings ): ?\WP_Error {
		$errors = array();
		foreach ( self::all() as $id => $row ) {
			$value = isset( $row['option'] ) || isset( $row['read'] ) ? null : self::dig( $settings, $id );
			if ( null === $value || '' === $value ) {
				continue;
			}
			$row['type'] = 'page' === $row['type'] ? 'integer' : $row['type'];
			$checked     = self::check( $value, $row );
			if ( is_wp_error( $checked ) ) {
				$errors[ $id ] = $checked->get_error_message();
			}
		}
		return $errors ? self::refuse( $errors ) : null;
	}

	/**
	 * Whether a change lets more people, posts or services in, or deletes older entries.
	 *
	 * @param string               $id  Setting id.
	 * @param array<string, mixed> $row Row.
	 * @param mixed                $old Value now.
	 * @param mixed                $new Value asked for.
	 * @return bool
	 */
	private static function opens( string $id, array $row, $old, $new ): bool {
		if ( 'submission_roles' === $id ) {
			return (bool) array_diff( (array) $new, (array) $old );
		}
		if ( 'captcha_site_key' === $id ) {
			return '' !== (string) $old && '' === (string) $new; // No key: no CAPTCHA.
		}
		$steps = $row['opens'] ?? self::OPENS[ $id ] ?? array();
		return (int) array_search( $new, $steps, true ) > (int) array_search( $old, $steps, true );
	}

	/**
	 * Check one value against its row.
	 *
	 * @param mixed                $value Value sent.
	 * @param array<string, mixed> $row   Row.
	 * @return mixed The value in its type, or WP_Error saying what is allowed.
	 */
	private static function check( $value, array $row ) {
		$type = $row['type'];
		if ( 'list' === $type ) {
			if ( ! is_array( $value ) || array_diff( array_filter( $value, 'is_scalar' ), array_map( 'strval', array_keys( $row['choices'] ) ) ) || count( $value ) !== count( array_filter( $value, 'is_scalar' ) ) ) {
				/* translators: %s: comma-separated allowed values */
				return new \WP_Error( 'value', sprintf( __( 'Send a list with only these values: %s.', 'wb-listora' ), implode( ', ', array_keys( $row['choices'] ) ) ) );
			}
			return array_values( array_unique( array_map( 'strval', $value ) ) );
		}
		if ( null === $value && null === $row['default'] ) {
			return null; // Back to "not set".
		}
		if ( ! is_scalar( $value ) ) {
			return new \WP_Error( 'value', __( 'Send one plain value.', 'wb-listora' ) );
		}
		if ( 'boolean' === $type ) {
			if ( is_bool( $value ) ) {
				return $value;
			}
			return rest_is_boolean( (string) $value ) ? rest_sanitize_boolean( (string) $value ) : new \WP_Error( 'value', __( 'Send true or false.', 'wb-listora' ) );
		}
		if ( isset( $row['choices'] ) ) {
			return isset( $row['choices'][ (string) $value ] )
				? (string) $value
				/* translators: %s: comma-separated allowed values */
				: new \WP_Error( 'value', sprintf( __( 'Choose one of: %s.', 'wb-listora' ), implode( ', ', array_keys( $row['choices'] ) ) ) );
		}
		if ( in_array( $type, array( 'integer', 'number', 'page' ), true ) ) {
			$min = $row['min'] ?? null;
			$max = $row['max'] ?? null;
			if ( is_bool( $value ) || ! ( 'number' === $type ? is_numeric( $value ) : rest_is_integer( $value ) ) ) {
				return new \WP_Error( 'value', 'number' === $type ? __( 'Send a number.', 'wb-listora' ) : __( 'Send a whole number.', 'wb-listora' ) );
			}
			if ( ( null !== $min && $value < $min ) || ( null !== $max && $value > $max ) ) {
				return new \WP_Error(
					'value',
					null === $max
						/* translators: %s: smallest allowed number */
						? sprintf( __( 'The smallest value is %s.', 'wb-listora' ), $min )
						/* translators: 1: smallest allowed number, 2: largest allowed number */
						: sprintf( __( 'Send a number from %1$s to %2$s.', 'wb-listora' ), $min, $max )
				);
			}
			if ( 'page' === $type && (int) $value && 'page' !== get_post_type( (int) $value ) ) {
				return new \WP_Error( 'value', __( 'There is no page with this id. Send 0 for no page.', 'wb-listora' ) );
			}
			return self::cast( $value, $type );
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		switch ( $type ) {
			case 'email':
				return is_email( $value ) ? sanitize_email( $value ) : new \WP_Error( 'value', __( 'This is not an email address.', 'wb-listora' ) );
			case 'url':
				// "{z}" in a map tile address is not valid in a URL, so only the start is checked here.
				return preg_match( '~^https?://[^\s"\'<>]+$~i', $value ) ? $value : new \WP_Error( 'value', __( 'Send a full address that starts with https:// or http://.', 'wb-listora' ) );
			case 'color':
				return sanitize_hex_color( $value ) ?? new \WP_Error( 'value', __( 'Send a colour like #1a73e8.', 'wb-listora' ) );
			case 'html':
				return wp_kses_post( $value );
			default:
				return empty( $row['lines'] ) ? sanitize_text_field( $value ) : sanitize_textarea_field( $value );
		}
	}

	/**
	 * The answer when nothing was saved.
	 *
	 * @param array<string, string> $errors Setting id => reason.
	 * @return \WP_Error
	 */
	private static function refuse( array $errors ): \WP_Error {
		$lines = array();
		foreach ( $errors as $id => $reason ) {
			$lines[] = $id . ': ' . $reason;
		}
		return new \WP_Error(
			'listora_invalid_setting',
			/* translators: %s: setting names, each with the reason it was refused */
			sprintf( __( 'Nothing was saved. %s', 'wb-listora' ), implode( ' ', $lines ) ),
			array(
				'status'   => 400,
				'settings' => $errors,
			)
		);
	}

	/**
	 * Put ids back into the shape the settings screen posts. A group is sent whole, because the
	 * sanitizer replaces it whole.
	 *
	 * @param array<string, mixed> $changes Setting id => value.
	 * @return array<string, mixed>
	 */
	private static function nest( array $changes ): array {
		$stored   = (array) get_option( Settings_Page::OPTION_KEY, array() );
		$defaults = wb_listora_get_default_settings();
		$input    = array();
		foreach ( $changes as $id => $value ) {
			$path = explode( '.', $id, 2 );
			if ( isset( $path[1] ) ) {
				$input[ $path[0] ]           ??= array_merge( (array) ( $defaults[ $path[0] ] ?? array() ), (array) ( $stored[ $path[0] ] ?? array() ) );
				$input[ $path[0] ][ $path[1] ] = $value;
			} else {
				$input[ $id ] = $value;
			}
		}
		if ( 'roles' === ( $input['submission_who'] ?? '' ) ) {
			$input['submission_roles'] ??= $stored['submission_roles'] ?? Capabilities::submission_roles();
		} elseif ( isset( $input['submission_roles'] ) && ! isset( $input['submission_who'] ) ) {
			$input['submission_who'] = 'roles';
		}
		return $input;
	}

	/**
	 * Value of an id in a settings array.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $id       Setting id.
	 * @return mixed Null when not set.
	 */
	private static function dig( array $settings, string $id ) {
		$path = explode( '.', $id, 2 );
		return isset( $path[1] ) ? ( ( (array) ( $settings[ $path[0] ] ?? array() ) )[ $path[1] ] ?? null ) : ( $settings[ $id ] ?? null );
	}

	/**
	 * A stored value in the type its row names.
	 *
	 * @param mixed  $value Value.
	 * @param string $type  Row type.
	 * @return mixed
	 */
	private static function cast( $value, string $type ) {
		switch ( $type ) {
			case 'boolean':
				return (bool) $value;
			case 'integer':
			case 'page':
				return (int) $value;
			case 'number':
				return (float) $value;
			case 'list':
				return array_values( (array) $value );
			default:
				return is_scalar( $value ) ? (string) $value : '';
		}
	}

	/**
	 * Whether a value is an empty text or list; 0 and false are values.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_empty( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}

	/**
	 * One row.
	 *
	 * @param string               $section     Settings tab id.
	 * @param string               $group       Box on that tab.
	 * @param string               $label       Label on the screen.
	 * @param string               $type        Value type.
	 * @param string               $description What it does.
	 * @param array<string, mixed> $more        Other row keys.
	 * @return array<string, mixed>
	 */
	public static function row( string $section, string $group, string $label, string $type, string $description = '', array $more = array() ): array {
		return compact( 'section', 'group', 'label', 'type', 'description' ) + $more;
	}

	/**
	 * A row that says how long something is kept. Keeping it shorter deletes data, so that needs confirm.
	 *
	 * @param string             $section     Settings tab id.
	 * @param string             $group       Screen that has it.
	 * @param string             $label       Label.
	 * @param string             $description What it does.
	 * @param array<int, string> $choices     Time => label; 0 is for ever.
	 * @param int                $default_time Time when nothing is saved.
	 * @param callable           $read        Reads the time.
	 * @param callable           $write       Saves the time and deletes what is older.
	 * @return array<string, mixed>
	 */
	private static function retention( string $section, string $group, string $label, string $description, array $choices, int $default_time, callable $read, callable $write ): array {
		$times = array_diff( array_keys( $choices ), array( 0 ) );
		rsort( $times );
		return self::row(
			$section,
			$group,
			$label,
			'string',
			$description,
			array(
				'choices' => $choices,
				'default' => (string) $default_time,
				'read'    => static fn() => (string) $read(),
				'write'   => static fn( $value ) => $write( (int) $value ),
				'opens'   => array_map( 'strval', array_merge( array( 0 ), $times ) ),
			)
		);
	}

	/**
	 * General.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function general(): array {
		$basics = __( 'Basics', 'wb-listora' );
		$words  = __( 'What you call listings', 'wb-listora' );
		$life   = __( 'Listing Lifecycle', 'wb-listora' );
		$rows   = array(
			'per_page'                      => self::row( 'general', $basics, __( 'Listings per page', 'wb-listora' ), 'integer', __( 'Number of listings shown per page in archive, search, and grid views.', 'wb-listora' ) ),
			'listing_slug'                  => self::row( 'general', $basics, __( 'Listing URL slug', 'wb-listora' ), 'string', __( 'Single listing URL segment (e.g. /listing/{slug}/). Changing it changes the address of every listing.', 'wb-listora' ) ),
			'default_country'               => self::row( 'general', $basics, __( 'Country', 'wb-listora' ), 'string', __( 'Shared with the mobile app to say where your directory is based; it does not change the website. Leave blank for a worldwide directory. Where maps start is set under Maps.', 'wb-listora' ) ),
			'default_city'                  => self::row( 'general', $basics, __( 'City', 'wb-listora' ), 'string', __( 'Optional. Shared with the mobile app, like Country; it does not change the website.', 'wb-listora' ) ),
			'currency'                      => self::row( 'general', $basics, __( 'Currency', 'wb-listora' ), 'string', __( 'Symbol shown alongside prices and pricing ranges on listing cards and detail pages.', 'wb-listora' ), array( 'choices' => wb_listora_get_currencies() ) ),
			'currency_position'             => self::row( 'general', $basics, __( 'Currency symbol position', 'wb-listora' ), 'string', __( 'Whether the symbol stands before or after the figure.', 'wb-listora' ) ),
			'distance_unit'                 => self::row( 'general', $basics, __( 'Distance unit', 'wb-listora' ), 'string', __( 'Used for the distance shown on listing cards and search results.', 'wb-listora' ) ),
			'near_me_radius'                => self::row( 'general', $basics, __( 'Near me radius', 'wb-listora' ), 'integer', __( 'How far "Near me" searches at first, in the distance unit above. Visitors can change it next to the search bar.', 'wb-listora' ) ),
			'label_singular'                => self::row( 'general', $words, __( 'One', 'wb-listora' ), 'string', __( 'The word for one, as in "Add Listing".', 'wb-listora' ) ),
			'label_plural'                  => self::row( 'general', $words, __( 'Many', 'wb-listora' ), 'string', __( 'The word for many, as in "My Listings". Only the words change: page addresses and saved links stay the same.', 'wb-listora' ) ),
			'enable_expiration'             => self::row( 'general', $life, __( 'Listing expiration', 'wb-listora' ), 'boolean', __( 'Off by default: most directories keep listings until they are removed. When on, listings unpublish after their plan, type or default period, with reminder emails 7 days and 1 day before. Events and job deadlines end on their own date either way.', 'wb-listora' ) ),
			'default_expiration'            => self::row( 'general', $life, __( 'Default expiration', 'wb-listora' ), 'integer', __( 'Days before a new listing expires. 0 means never.', 'wb-listora' ) ),
			'renewal_window_days'           => self::row( 'general', $life, __( 'Renewal window', 'wb-listora' ), 'integer', __( 'How many days before expiry users can start renewing. Already-expired listings can always renew.', 'wb-listora' ) ),
			'default_renewal_duration_days' => self::row( 'general', $life, __( 'Renewal duration', 'wb-listora' ), 'integer', __( 'Days added when a listing is renewed. 0 uses the default expiration.', 'wb-listora' ) ),
			'default_renewal_credit_cost'   => self::row( 'general', $life, __( 'Renewal cost', 'wb-listora' ), 'integer', __( 'Default credit cost for renewals. Set to 0 for free renewals. Plans (Pro) override this per plan.', 'wb-listora' ) ),
		);
		foreach ( Page_Registry::all() as $key => $page ) {
			$rows[ 'page.' . $key ] = self::row( 'general', __( 'Pages', 'wb-listora' ), (string) ( $page['default_title'] ?? $key ), 'page', (string) $page['description'], array( 'option' => (string) $page['option_key'], 'default' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
		}
		return $rows;
	}

	/**
	 * Submissions and Reviews.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function submissions(): array {
		$rules = __( 'Submission Rules', 'wb-listora' );
		$mod   = __( 'Moderation', 'wb-listora' );
		return array(
			'submission_who'        => self::row(
				'submissions',
				$rules,
				__( 'Who can add listings', 'wb-listora' ),
				'string',
				__( 'Any logged-in member, or only the roles in submission_roles.', 'wb-listora' ),
				array(
					'choices' => array(
						'any'   => __( 'Any logged-in member', 'wb-listora' ),
						'roles' => __( 'Only these roles', 'wb-listora' ),
					),
					'default' => 'any',
					'read'    => static fn( array $stored ) => isset( $stored['submission_roles'] ) ? 'roles' : 'any',
				)
			),
			'submission_roles'      => self::row(
				'submissions',
				$rules,
				__( 'Roles that can add listings', 'wb-listora' ),
				'list',
				__( 'Setting this also turns on "Only these roles". Administrators can always add listings.', 'wb-listora' ),
				array(
					'choices' => wp_roles()->get_names(),
					'default' => Capabilities::default_submission_roles(),
					'read'    => static fn( array $stored ) => $stored['submission_roles'] ?? Capabilities::submission_roles(),
				)
			),
			'moderation'            => self::row(
				'submissions',
				$rules,
				$mod,
				'string',
				__( 'Whether a new listing waits for your approval.', 'wb-listora' ),
				array(
					'choices' => array(
						'manual'       => __( 'Require admin approval', 'wb-listora' ),
						'auto_approve' => __( 'Publish right away', 'wb-listora' ),
					),
				)
			),
			'submission_form_style' => self::row(
				'submissions',
				$rules,
				__( 'Submission form style', 'wb-listora' ),
				'string',
				__( 'A Listing Submission block whose author chose a layout in the editor keeps it.', 'wb-listora' ),
				array(
					'choices' => array(
						'wizard'      => __( 'Step-by-step wizard', 'wb-listora' ),
						'single_form' => __( 'Single page form', 'wb-listora' ),
					),
				)
			),
			'max_gallery_images'    => self::row( 'submissions', $rules, __( 'Max gallery images', 'wb-listora' ), 'integer', __( 'Maximum number of gallery images a user can attach to a single listing.', 'wb-listora' ) ),
			'require_subcategory'   => self::row( 'submissions', $rules, __( 'Require a subcategory', 'wb-listora' ), 'boolean', __( 'Members must choose a subcategory when the main category has one', 'wb-listora' ) ),
			'captcha_provider'      => self::row( 'submissions', $rules, __( 'CAPTCHA provider', 'wb-listora' ), 'string', __( 'Protects submission and review forms from spam. Requires a site key and secret from the selected provider.', 'wb-listora' ) ),
			'captcha_site_key'      => self::row( 'submissions', $rules, __( 'CAPTCHA site key', 'wb-listora' ), 'string', __( 'Public site key from your CAPTCHA provider dashboard.', 'wb-listora' ) ),
			'captcha_secret_key'    => self::row( 'submissions', $rules, __( 'CAPTCHA secret key', 'wb-listora' ), 'string', __( 'Private secret key used for server-side verification. Never share publicly.', 'wb-listora' ), array( 'secret' => true ) ),
			'social_platforms'      => self::row(
				'submissions',
				__( 'Social Links', 'wb-listora' ),
				__( 'Platforms', 'wb-listora' ),
				'list',
				__( 'The profiles members can link from their listing. Leave them all ticked to offer every one.', 'wb-listora' ),
				array(
					'choices' => Field::social_link_platforms_all(),
					'default' => array_keys( Field::social_link_platforms_all() ),
				)
			),
			'reviews.auto_approve'  => self::row( 'reviews', $mod, __( 'Auto-approve', 'wb-listora' ), 'boolean', __( 'When disabled, reviews stay in Pending until an admin approves them.', 'wb-listora' ) ),
			'reviews.min_length'    => self::row( 'reviews', $mod, __( 'Minimum length', 'wb-listora' ), 'integer', __( 'Minimum characters required for the review body. Set to 0 to allow ratings with no written feedback.', 'wb-listora' ) ),
			'reviews.allow_reply'   => self::row( 'reviews', __( 'Owner Replies', 'wb-listora' ), __( 'Enable replies', 'wb-listora' ), 'boolean', __( 'Allow listing owners to publicly reply to reviews', 'wb-listora' ) ),
		);
	}

	/**
	 * Maps.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function maps(): array {
		$provider = __( 'Map Provider', 'wb-listora' );
		$start    = __( 'Where maps start', 'wb-listora' );
		$options  = __( 'Options', 'wb-listora' );
		$secret   = array( 'secret' => true );
		return array(
			'map_provider'         => self::row( 'maps', $provider, __( 'Provider', 'wb-listora' ), 'string', __( 'OpenStreetMap needs no key. The others need the key named after them.', 'wb-listora' ) ),
			'map_tile_url'         => self::row( 'maps', $provider, __( 'Map tile URL', 'wb-listora' ), 'url', __( 'Where OpenStreetMap pictures come from, with {z}, {x} and {y} in it.', 'wb-listora' ) ),
			'map_tile_attribution' => self::row( 'maps', $provider, __( 'Map credit line', 'wb-listora' ), 'html', __( 'The credit your tile provider asks for, shown on the map.', 'wb-listora' ) ),
			'map_default_lat'      => self::row( 'maps', $start, __( 'Default latitude', 'wb-listora' ), 'number', __( 'Decimal degrees. Example: 40.7128 (New York).', 'wb-listora' ), array( 'min' => -90, 'max' => 90 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
			'map_default_lng'      => self::row( 'maps', $start, __( 'Default longitude', 'wb-listora' ), 'number', __( 'Decimal degrees. Example: -74.0060 (New York).', 'wb-listora' ), array( 'min' => -180, 'max' => 180 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
			'map_default_zoom'     => self::row( 'maps', $start, __( 'Default zoom', 'wb-listora' ), 'integer', __( 'Zoom level 1 (world) to 20 (street). City views typically use 12-14.', 'wb-listora' ) ),
			'map_clustering'       => self::row( 'maps', $options, __( 'Marker clustering', 'wb-listora' ), 'boolean', __( 'Collapses nearby listings into a single badge on dense maps. Applies to every map block that has not set its own clustering, and to the mobile app.', 'wb-listora' ) ),
			'map_search_on_drag'   => self::row( 'maps', $options, __( 'Search on drag', 'wb-listora' ), 'boolean', __( 'Automatically refreshes results based on the current map viewport.', 'wb-listora' ) ),
			'map_max_markers'      => self::row( 'maps', $options, __( 'Max markers', 'wb-listora' ), 'integer', __( 'Upper cap on markers rendered at once. Higher values impact performance on low-powered devices.', 'wb-listora' ) ),
			'google_maps_key'      => self::row( 'maps', $provider, __( 'Google Maps API key', 'wb-listora' ), 'string', __( 'Needed for Google Maps and Google Places.', 'wb-listora' ), $secret ),
			'kakao_maps_key'       => self::row( 'maps', $provider, __( 'Kakao Maps JavaScript key', 'wb-listora' ), 'string', __( 'Needed for Kakao Maps.', 'wb-listora' ), $secret ),
			'naver_maps_key'       => self::row( 'maps', $provider, __( 'Naver Maps client ID', 'wb-listora' ), 'string', __( 'Needed for Naver Maps.', 'wb-listora' ), $secret ),
			'amap_maps_key'        => self::row( 'maps', $provider, __( 'AMap Web JS API key', 'wb-listora' ), 'string', __( 'Needed for AMap.', 'wb-listora' ), $secret ),
			'amap_security_code'   => self::row( 'maps', $provider, __( 'AMap security code', 'wb-listora' ), 'string', __( 'Goes with the AMap key.', 'wb-listora' ), $secret ),
		);
	}

	/**
	 * Credits.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function credits(): array {
		$costs  = __( 'Credit Costs', 'wb-listora' );
		$limits = __( 'Listing Limits per Role', 'wb-listora' );
		$rows   = array(
			'default_listing_credit_cost'   => self::row( 'credits', $costs, __( 'Listing submission cost', 'wb-listora' ), 'integer', __( 'Charged when submitting a standard listing without a paid plan. Set to 0 for free submissions.', 'wb-listora' ) ),
			'featured_credit_cost'          => self::row( 'credits', $costs, __( 'Featured upgrade cost', 'wb-listora' ), 'integer', __( 'Charged when a user upgrades an existing listing to Featured. Set to 0 to make upgrades free.', 'wb-listora' ) ),
			'featured_duration_days'        => self::row( 'credits', $costs, __( 'Featured duration', 'wb-listora' ), 'integer', __( 'How many days a listing stays featured after upgrade. 0 means always.', 'wb-listora' ) ),
			'low_credit_threshold'          => self::row( 'credits', $costs, __( 'Low Balance Alert', 'wb-listora' ), 'integer', __( 'Email the user when their credit balance drops below this amount. Set to 0 to disable.', 'wb-listora' ), array( 'option' => 'wb_listora_low_credit_threshold', 'default' => 5 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
			'listing_limits_period'         => self::row( 'credits', $limits, __( 'Limit period', 'wb-listora' ), 'string', __( 'Over which time a member\'s listings are counted.', 'wb-listora' ) ),
			'listing_limits_default'        => self::row( 'credits', $limits, __( 'Default limit', 'wb-listora' ), 'integer', __( 'Listings a member may add when their role has no limit of its own. -1 means unlimited, 0 means none.', 'wb-listora' ), array( 'min' => -1 ) ),
			'listing_beyond_limit_behavior' => self::row( 'credits', $limits, __( 'Beyond-limit behavior', 'wb-listora' ), 'string', __( 'Past the limit: stop the submission, or charge credits for it.', 'wb-listora' ) ),
			'overflow_credit_cost'          => self::row( 'credits', $limits, __( 'Overflow cost', 'wb-listora' ), 'integer', __( 'Charged when a user submits beyond their role limit. 0 makes the limit a hard stop.', 'wb-listora' ), array( 'option' => Listing_Limits::OVERFLOW_COST_OPTION, 'default' => 10 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
		);
		foreach ( wp_roles()->get_names() as $role => $name ) {
			if ( 'administrator' !== $role ) {
				/* translators: %s: role name */
				$rows[ 'listing_limits_per_role.' . $role ] = self::row( 'credits', $limits, sprintf( __( 'Limit for %s', 'wb-listora' ), translate_user_role( $name ) ), 'integer', __( '-1 means unlimited, 0 means none. No value (null) means the default limit applies.', 'wb-listora' ), array( 'default' => null ) + array( 'min' => -1 ) );
			}
		}
		return $rows;
	}

	/**
	 * Advanced.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function advanced(): array {
		$legal = __( 'Terms and legal links', 'wb-listora' );
		return array(
			'app_password_login'             => self::row( 'advanced', __( 'App sign-in', 'wb-listora' ), __( 'Password sign-in', 'wb-listora' ), 'boolean', __( 'Administrators, editors and members with two-factor sign-in (BuddyNext, Two Factor, Wordfence Login Security, WP 2FA, Solid Security, All-In-One Security, Shield, miniOrange or Loginizer) always sign in on your website. If you use another two-factor plugin, turn this off. When this is off, the app sends every member to your website instead. Existing app sign-ins keep working either way.', 'wb-listora' ), array( 'option' => 'wb_listora_app_password_login', 'default' => true ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
			'legal_terms_page_id'            => self::row( 'advanced', $legal, __( 'Terms of service page', 'wb-listora' ), 'page', __( 'Members must accept these terms to submit a listing, and the mobile app links to the same page.', 'wb-listora' ), array( 'default' => 0 ) ),
			'legal_terms_url'                => self::row( 'advanced', $legal, __( 'Terms of service address', 'wb-listora' ), 'url', __( 'Used when no terms page is chosen.', 'wb-listora' ) ),
			'legal_community_guidelines_url' => self::row( 'advanced', $legal, __( 'Community guidelines URL', 'wb-listora' ), 'url', __( 'Optional. Rules for reviews and user submissions.', 'wb-listora' ) ),
			'legal_abuse_contact_email'      => self::row( 'advanced', $legal, __( 'Abuse contact email', 'wb-listora' ), 'email', __( 'Where people report objectionable content. The app stores require one.', 'wb-listora' ) ),
			'leads_retention_months'         => self::retention( 'advanced', __( 'Leads screen', 'wb-listora' ), __( 'Keep messages for', 'wb-listora' ), __( 'Months. Older messages from visitors are deleted every day. 0 keeps them until somebody deletes them.', 'wb-listora' ), Leads::retention_choices(), Leads::DEFAULT_RETENTION, array( Leads::class, 'retention_months' ), array( Leads::class, 'set_retention' ) ),
			'email_log_retention_days'       => self::retention( 'advanced', __( 'Email log screen', 'wb-listora' ), __( 'Keep emails for', 'wb-listora' ), __( 'Days. Older entries of the email log are deleted every day. 0 keeps them all.', 'wb-listora' ), \WBListora\Workflow\Notifications::retention_choices(), \WBListora\Workflow\Notifications::DEFAULT_RETENTION_DAYS, array( \WBListora\Workflow\Notifications::class, 'get_retention_days' ), array( \WBListora\Workflow\Notifications::class, 'set_retention' ) ),
			'search_cache_ttl'               => self::row( 'advanced', __( 'Cache', 'wb-listora' ), __( 'Search results TTL', 'wb-listora' ), 'integer', __( 'Minutes that search results are kept. Set to 0 to disable caching for search queries.', 'wb-listora' ) ),
			'debug_logging'                  => self::row( 'advanced', __( 'Debug', 'wb-listora' ), __( 'Debug logging', 'wb-listora' ), 'boolean', __( 'Requires WP_DEBUG and WP_DEBUG_LOG in wp-config.php. Output appears in wp-content/debug.log.', 'wb-listora' ) ),
		);
	}

	/**
	 * One switch per email.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function notifications(): array {
		$rows = array();
		foreach ( \WBListora\Admin\Email_Templates_Page::get_event_map() as $event => $email ) {
			$rows[ 'notifications.' . $event ] = self::row( 'notifications', (string) ( $email['group'] ?? '' ), (string) ( $email['label'] ?? $event ), 'boolean', (string) ( $email['desc'] ?? '' ), array( 'default' => true ) );
		}
		return $rows;
	}

	/**
	 * One switch per feature, an add-on's included.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function features(): array {
		$labels = wb_listora_features_category_labels();
		$rows   = array();
		foreach ( wb_listora_features_registry() as $key => $feature ) {
			$rows[ 'feature.' . $key ] = self::row(
				'features',
				(string) ( $labels[ $feature['category'] ?? 'core' ] ?? '' ),
				(string) $feature['label'],
				'boolean',
				(string) ( $feature['desc'] ?? '' ),
				array(
					'default' => ! empty( $feature['default'] ),
					'read'    => static fn() => Features_Settings_Tab::state( $key, $feature ),
					'write'   => static fn( bool $on ) => Features_Settings_Tab::store( array( $key => $on ) ),
				)
			);
		}
		return $rows;
	}
}
