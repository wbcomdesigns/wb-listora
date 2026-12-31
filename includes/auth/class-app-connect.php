<?php
/**
 * Which door the Listora app uses to get its credential, always a core
 * Application Password. The app follows the `auth` block in its app-config.
 * - With BuddyNext active, `bridge_info()` points at its bridge and Listora adds
 *   `listoraapp://` to its allowlist. Alone, core's authorize screen (fixed by
 *   `App_Authorize_Access`) runs the real login, second factor included.
 * - Sibling apps add a scheme through `wb_listora_app_connect_schemes`.
 * - Reconnect replaces, on our doors only: on `wp_create_application_password`,
 *   older rows with the same `app_id` are pruned only after a mint one of our
 *   doors marked (`note_own_connect()`): the credentials exchange, or core's
 *   authorize screen opened with a `success_url` on one of `schemes()`. Other
 *   mints (a third-party app may reuse one id) and rows without one stay.
 *
 * @package WBListora\Auth
 */

namespace WBListora\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-plugin app-connect seams + the app-config auth block.
 *
 * @since 1.4.0
 */
class App_Connect {

	/**
	 * Hook the seams. Registered unconditionally at boot — the BuddyNext
	 * filter is harmless when BN is absent, and unconditional registration is
	 * what makes plugin activation ORDER irrelevant.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'buddynext_app_connect_schemes', array( __CLASS__, 'join_buddynext_allowlist' ) );
		add_action( 'wp_authorize_application_password_request_errors', array( __CLASS__, 'note_core_connect' ), 10, 3 );
		add_action( 'wp_create_application_password', array( __CLASS__, 'forget_older_installs' ), 10, 2 );
	}

	/**
	 * Register the Listora app's scheme with BuddyNext's connect bridge.
	 *
	 * @param mixed $schemes Schemes BN will hand credentials to — a filter
	 *                       value, so guarded rather than trusted.
	 * @return string[]
	 */
	public static function join_buddynext_allowlist( $schemes ) {
		$schemes   = is_array( $schemes ) ? $schemes : array();
		$schemes[] = App_Authorize_Access::app_scheme();

		return array_values( array_unique( array_filter( $schemes ) ) );
	}

	/**
	 * The schemes THIS site's Listora flows may hand a credential to.
	 *
	 * @return string[]
	 */
	public static function schemes() {
		/**
		 * Filter the custom URL schemes the Listora app-connect flow may
		 * deliver a credential to. Every scheme here can RECEIVE an
		 * Application Password — add a scheme only for an app you ship, never
		 * a wildcard.
		 *
		 * @since 1.4.0
		 *
		 * @param string[] $schemes Allowed schemes.
		 */
		$schemes = (array) apply_filters(
			'wb_listora_app_connect_schemes',
			array( App_Authorize_Access::app_scheme() )
		);

		return array_values( array_filter( array_map( 'strval', $schemes ) ) );
	}

	/**
	 * Which bridge serves this site, per the one-door rule.
	 *
	 * Keys: owner, connect_url, connect_schemes. Typed loosely because the
	 * value passes through a filter and callers must not trust its shape.
	 *
	 * @return array<string,mixed>
	 */
	public static function bridge_info() {
		if ( class_exists( '\BuddyNext\App\AppConnectService' ) ) {
			$info = array(
				'owner'           => 'buddynext',
				'connect_url'     => (string) \BuddyNext\App\AppConnectService::connect_url(),
				'connect_schemes' => (array) \BuddyNext\App\AppConnectService::schemes(),
			);
		} else {
			// No Listora bridge, by decision: standalone sites use core's
			// repaired authorize screen or the credentials exchange. An empty
			// connect_url is how the app learns to route through those.
			$info = array(
				'owner'           => 'wb-listora',
				'connect_url'     => '',
				'connect_schemes' => self::schemes(),
			);
		}

		/**
		 * Filter the resolved app-connect bridge for this site.
		 *
		 * Tests use it to simulate the BuddyNext-active path; a site with an
		 * unusual auth topology can point the app at its own door.
		 *
		 * @since 1.4.0
		 *
		 * @param array $info { owner, connect_url, connect_schemes }.
		 */
		return (array) apply_filters( 'wb_listora_app_connect_bridge', $info );
	}

	/**
	 * May the mobile app connect to this site at all?
	 *
	 * The app is a Pro benefit: Free alone answers false, and with Pro active it answers true until Pro's licence
	 * check, hooked on the filter, says otherwise. ONE rule, read
	 * by the app-config's `app_enabled` and by the password sign-in route, so what the app is told and what the
	 * site enforces cannot drift.
	 *
	 * @since 2.3.1
	 *
	 * @return bool
	 */
	public static function app_enabled() {
		/**
		 * Filter whether the mobile app may connect to this site. Pro ANDs a valid license.
		 *
		 * @since 2.3.1
		 *
		 * @param bool $on True only while Pro is active; Pro ANDs a valid license.
		 */
		return (bool) apply_filters( 'wb_listora_app_enabled', defined( 'WB_LISTORA_PRO_VERSION' ) );
	}

	/**
	 * Why the app is off, when Pro is the reason.
	 *
	 * One answer for the app-config `disabled` block, the sign-in route's 403 and the App sign-in notice on
	 * Settings > Advanced, so the owner and the app read the same cause.
	 *
	 * @since 2.3.3
	 *
	 * @return string 'pro_inactive', 'licence_inactive', or '' when the app is on or a site filter closed it.
	 */
	public static function off_reason(): string {
		if ( self::app_enabled() ) {
			return '';
		}
		if ( ! defined( 'WB_LISTORA_PRO_VERSION' ) ) {
			return 'pro_inactive';
		}
		/**
		 * Filter whether this site holds a valid WB Listora Pro license. Pro answers it; fail closed.
		 *
		 * @since 2.3.3
		 *
		 * @param bool $licensed False until Pro says otherwise.
		 */
		return apply_filters( 'wb_listora_pro_licensed', false ) ? '' : 'licence_inactive';
	}

	/**
	 * The `auth` block published on the app-config — the standard shape every
	 * Wbcom product advertises, so ONE app-side reader serves the whole fleet.
	 *
	 * `social_providers` is always empty: Listora has no social login system
	 * of its own; on combined sites the bridge (BuddyNext's) carries the
	 * site's providers behind its own login page. `twofactor` is false because
	 * the credentials exchange cannot complete an inline second factor — a 2FA
	 * site answers 409 there and the app falls back to the interactive flow.
	 *
	 * @return array{social_providers: array<int, string>, twofactor: bool, register: bool, password: bool, app_passwords_available: bool, connect_url: string, connect_schemes: array<int, mixed>}
	 */
	public static function auth_block() {
		$bridge = self::bridge_info();

		return array(
			'social_providers'        => array(),
			'twofactor'               => false,
			// Listora has no REST registration route; the site-level toggle is
			// the truth the app can act on (it opens the site's own
			// registration page in the browser).
			'register'                => (bool) get_option( 'users_can_register' ),
			// Whether the form will be answered: the route's own reader plus the secure connection it needs. Off closes only the
			// password form; the approval screen in the browser still works, so the next key stays true.
			'password'                => App_Credentials::is_enabled() && wp_is_application_passwords_available(),
			'app_passwords_available' => wp_is_application_passwords_available(),
			'connect_url'             => (string) ( isset( $bridge['connect_url'] ) ? $bridge['connect_url'] : '' ),
			'connect_schemes'         => array_values( (array) ( isset( $bridge['connect_schemes'] ) ? $bridge['connect_schemes'] : array() ) ),
		);
	}

	/**
	 * Mark that one of our doors is about to mint a credential for this install.
	 *
	 * Only our apps send a per-install `app_id`, so only a marked mint replaces older rows. Lives 15 minutes, long
	 * enough for a member to finish the authorize screen.
	 *
	 * @since 2.2.0
	 *
	 * @param int    $user_id Member.
	 * @param string $app_id  The install's app_id; ignored unless it is a UUID.
	 * @return void
	 */
	public static function note_own_connect( int $user_id, string $app_id ): void {
		if ( $user_id > 0 && wp_is_uuid( $app_id ) ) {
			set_transient( self::connect_key( $user_id, $app_id ), 1, 15 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Core's authorize screen: mark the mint when it will hand the credential to one of our app schemes.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Error $error   Errors core found in the request.
	 * @param array<string,mixed> $request The authorize request (app_name, app_id, success_url, reject_url).
	 * @param \WP_User  $user    The member authorizing the app.
	 * @return void
	 */
	public static function note_core_connect( $error, $request, $user ): void {
		if ( ! $user instanceof \WP_User || ( $error instanceof \WP_Error && $error->has_errors() ) || ! is_array( $request ) ) {
			return;
		}
		$scheme = (string) wp_parse_url( (string) ( $request['success_url'] ?? '' ), PHP_URL_SCHEME );
		if ( '' !== $scheme && in_array( strtolower( $scheme ), array_map( 'strtolower', self::schemes() ), true ) ) {
			self::note_own_connect( (int) $user->ID, (string) ( $request['app_id'] ?? '' ) );
		}
	}

	/**
	 * Transient key marking an expected mint from one of our doors.
	 *
	 * @param int    $user_id Member.
	 * @param string $app_id  The install's app_id.
	 * @return string
	 */
	private static function connect_key( int $user_id, string $app_id ): string {
		return 'wb_listora_app_connect_' . md5( $user_id . '|' . strtolower( $app_id ) );
	}

	/**
	 * After a mint one of our doors marked, drop OLDER credential rows carrying the same app_id.
	 *
	 * Keyed on `app_id` so this only ever forgets the same install
	 * reconnecting, never another device. An unmarked mint (another app's)
	 * is left alone, and the mark is consumed.
	 *
	 * @param int                  $user_id  Member the credential was minted for.
	 * @param array<string, mixed> $new_item The row core just created (uuid, app_id, ...).
	 * @return void
	 */
	public static function forget_older_installs( $user_id, $new_item ) {
		$app_id   = isset( $new_item['app_id'] ) ? (string) $new_item['app_id'] : '';
		$new_uuid = isset( $new_item['uuid'] ) ? (string) $new_item['uuid'] : '';

		if ( '' === $app_id || '' === $new_uuid ) {
			return;
		}

		$key = self::connect_key( (int) $user_id, $app_id );
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );

		foreach ( \WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $existing ) {
			$existing_app_id = isset( $existing['app_id'] ) ? (string) $existing['app_id'] : '';
			$existing_uuid   = isset( $existing['uuid'] ) ? (string) $existing['uuid'] : '';

			if ( $app_id === $existing_app_id && '' !== $existing_uuid && $new_uuid !== $existing_uuid ) {
				\WP_Application_Passwords::delete_application_password( (int) $user_id, $existing_uuid );
			}
		}
	}
}
