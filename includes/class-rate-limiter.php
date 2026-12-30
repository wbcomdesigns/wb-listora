<?php
/**
 * Rate limiter for public REST endpoints.
 *
 * Shared per-user / per-IP transient counters so every controller uses the
 * same limits and error shape. Usage:
 *
 *     $check = \WBListora\Rate_Limiter::check( 'review_create' );
 *
 * Defaults live in {@see self::DEFAULTS}; override with
 * `wb_listora_rate_limit_config`, bypass with `wb_listora_rate_limit_bypass`.
 *
 * @package WBListora
 */

namespace WBListora;

defined( 'ABSPATH' ) || exit;

/**
 * Static rate-limit gate for public write endpoints.
 */
class Rate_Limiter {

	/**
	 * Built-in per-action limits.
	 *
	 * Bot-detection thresholds, set far above any human pace. `ip_max` is the
	 * anti-abuse gate; `user_max` guards against a runaway script or stolen
	 * credential. Each entry: `user_max` per `user_window` seconds, `ip_max`
	 * per `ip_window` seconds. Override via `wb_listora_rate_limit_config`.
	 *
	 * @var array<string,array<string,int>>
	 */
	const DEFAULTS = array(
		// The mobile app's credential exchange (POST /auth/app-password). The
		// caller is anonymous by definition — it is asking for its FIRST
		// credential — so only the IP counter can bind, and it must, because
		// the route accepts a real account password. This entry is what makes
		// the cap enforce at all: config_for() returns empty for an unknown
		// action and check() then returns true, i.e. unlimited password
		// guesses. App_Credentials keeps its own failure-only lockout on top;
		// this is the coarse ceiling that bounds even a slow probe.
		'app_password'        => array(
			'user_max'    => 0,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 20,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Logged-out reads of listing data: bounds bulk scraping of contact
		// fields. Members and the signed-in app are not counted.
		'public_read'         => array(
			'user_max'    => 0,
			'user_window' => MINUTE_IN_SECONDS,
			'ip_max'      => 120,
			'ip_window'   => MINUTE_IN_SECONDS,
		),
		// Listing submissions are the highest-value abuse target — a successful
		// submission yields a public page, so the IP cap is tighter here.
		'submission'          => array(
			'user_max'    => 30,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 10,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Member photo uploads: well above a full gallery, low enough that one account cannot fill the disk.
		'media_upload'        => array(
			'user_max'    => 200,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 300,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		'review_create'       => array(
			'user_max'    => 30,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 15,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		'review_vote'         => array(
			'user_max'    => 300,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 150,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Owner replies — the calling account is already proven to own a
		// listing, so the user cap is essentially a runaway-script guard.
		// Lead replies leave the site as email carrying free text, so these are
		// real sending limits: per member, and per member to one address.
		'lead_reply'          => array(
			'user_max'    => 50,
			'user_window' => DAY_IN_SECONDS,
			'ip_max'      => 0,
			'ip_window'   => DAY_IN_SECONDS,
		),
		'lead_reply_address'  => array(
			'user_max'    => 5,
			'user_window' => DAY_IN_SECONDS,
			'ip_max'      => 0,
			'ip_window'   => DAY_IN_SECONDS,
		),
		// Pro review photos: each call is a media upload by the review author.
		'review_photo'        => array(
			'user_max'    => 30,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 30,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		'review_reply'        => array(
			'user_max'    => 200,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 50,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		'review_report'       => array(
			'user_max'    => 50,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 20,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		'member_report'       => array(
			'user_max'    => 20,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 20,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		'listing_report'      => array(
			'user_max'    => 50,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 20,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Account lifecycle. These are once-in-a-lifetime actions for a real
		// member, so the caps exist purely to blunt scripted abuse of a
		// destructive endpoint. Deliberately NOT tight enough to lock a genuine
		// member out of deleting their own account — Apple 5.1.1(v) requires the
		// path to actually work, and a rate limit that blocks a legitimate
		// deletion request is a compliance failure, not a security win.
		'account_deactivate'  => array(
			'user_max'    => 10,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 20,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// "Delete my account": password tries, counted before the password is checked.
		'account_delete'      => array(
			'user_max'    => 5,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 10,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// "Delete my account" confirmation emails ("I don't know my password").
		'account_delete_link' => array(
			'user_max'    => 3,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 10,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Claims are infrequent by nature; daily windows are the right scale.
		'claim_submit'        => array(
			'user_max'    => 20,
			'user_window' => DAY_IN_SECONDS,
			'ip_max'      => 10,
			'ip_window'   => DAY_IN_SECONDS,
		),
		// Favourites are pure UX — only block runaway scripts.
		'favorite'            => array(
			'user_max'    => 1000,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 500,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Bulk listing fetch — public endpoint that returns up to 50 listings
		// per call (heavy: 50 × join + meta + image URL resolution). The cap
		// catches scrapers and accidental N+1 client loops while leaving the
		// legitimate card-grid initial render (1 call/page navigation) far
		// inside the budget. F-01 in plan/release-issues-and-flow-tests.md.
		'bulk_listings'       => array(
			'user_max'    => 120,
			'user_window' => MINUTE_IN_SECONDS,
			'ip_max'      => 30,
			'ip_window'   => MINUTE_IN_SECONDS,
		),
		// Resend-verification — defence-in-depth on top of the per-listing
		// 5-minute RESEND_COOLDOWN inside Email_Verification::resend_verification.
		// The per-listing cooldown already blocks spam against any single
		// listing; this IP cap stops an attacker from probing many listing
		// IDs in sequence (a 403 from the email-match gate still costs DB
		// queries). F-02 in plan/release-issues-and-flow-tests.md.
		'resend_verification' => array(
			'user_max'    => 100,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 30,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Verify-email endpoint — the listing/token lookup runs before the
		// pending-status gate, so distinct responses (404 vs not-pending vs
		// verified) let a caller probe listing IDs. Same IP cap as
		// resend_verification blunts that enumeration.
		'verify_email'        => array(
			'user_max'    => 100,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 30,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// One-click unsubscribe — public GET (RFC 8058). The signed HMAC token is
		// the credential, but the route is reachable unauthenticated, so an
		// attacker could hammer it with forged tokens to flood the endpoint (each
		// call still costs an unsubscribable-events lookup + user lookup + HMAC
		// derivation, and a valid token flips a user-meta row). The IP cap blunts
		// that abuse without ever blocking a real recipient, who clicks the footer
		// link once. Same shape as resend_verification / verify_email.
		'unsubscribe'         => array(
			'user_max'    => 100,
			'user_window' => HOUR_IN_SECONDS,
			'ip_max'      => 30,
			'ip_window'   => HOUR_IN_SECONDS,
		),
		// Faceted search — public endpoint that hits the DB on every call
		// (search_index FULLTEXT + meta filters + geo). One legitimate user
		// session typically fires <10 calls/min (initial render + filter
		// changes + sort). 60/min IP catches scrapers without limiting fast
		// browsing; 300/min user is a runaway-script guard for logged-in
		// dashboards. F-03 in plan/release-issues-and-flow-tests.md.
		'search'              => array(
			'user_max'    => 300,
			'user_window' => MINUTE_IN_SECONDS,
			'ip_max'      => 60,
			'ip_window'   => MINUTE_IN_SECONDS,
		),
		// Suggest (autocomplete) — fires on every keystroke after 2 chars.
		// Frontend already debounces ~250ms, so a user typing fast still
		// stays around 4-8/sec briefly, ~30/min sustained. Cap at 30/min
		// IP catches non-debounced scraper loops without blocking legitimate
		// typing; 150/min user keeps multiple-tab usage working.
		'search_suggest'      => array(
			'user_max'    => 150,
			'user_window' => MINUTE_IN_SECONDS,
			'ip_max'      => 30,
			'ip_window'   => MINUTE_IN_SECONDS,
		),
	);

	/**
	 * Check + record a hit against the rate limit for an action.
	 *
	 * Increments the relevant counter(s) on every call. Returns a WP_Error
	 * with HTTP status 429 when either the per-user or per-IP limit is hit;
	 * returns true on pass.
	 *
	 * Bypass is honoured via `wb_listora_rate_limit_bypass` (filter receives
	 * the action and current user ID) — used by Pro to exempt trusted roles
	 * (e.g. paid moderators) without changing the default limits.
	 *
	 * @param string $action  Action key — see self::DEFAULTS for known actions.
	 * @param int    $user_id Optional explicit user ID. Defaults to current user.
	 * @return true|\WP_Error True on pass, WP_Error (429) on limit hit.
	 */
	public static function check( $action, $user_id = 0 ) {
		$action = sanitize_key( $action );
		if ( '' === $action ) {
			return true;
		}

		/**
		 * Allow trusted contexts to bypass rate limiting.
		 *
		 * Returning true skips the check entirely — useful for paid roles,
		 * cron, CLI, and integration tests.
		 *
		 * @param bool   $bypass  Default false.
		 * @param string $action  Rate-limit action key.
		 * @param int    $user_id Current user ID (0 for guests).
		 */
		if ( apply_filters( 'wb_listora_rate_limit_bypass', false, $action, (int) $user_id ) ) {
			return true;
		}

		$config = self::config_for( $action );
		if ( empty( $config ) ) {
			return true;
		}

		$user_id = (int) $user_id ?: get_current_user_id();

		// Per-user counter — only meaningful when a user is logged in.
		if ( $user_id > 0 && ! empty( $config['user_max'] ) ) {
			$wait = self::hit( self::key( $action, 'u', (string) $user_id ), (int) $config['user_max'], (int) $config['user_window'] );
			if ( $wait ) {
				return self::error( $action, 'user', $wait );
			}
		}

		// Per-IP counter, only for callers the per-user counter cannot identify:
		// members behind one shared address (office, campus, carrier) must not
		// share a budget. Applies to guests and to actions with no per-user limit.
		$ip          = self::client_ip();
		// A request with no readable address still shares one ceiling for sign-in, instead of skipping it.
		if ( '' === $ip && 'app_password' === $action ) {
			$ip = 'unknown';
		}
		$counts_user = $user_id > 0 && ! empty( $config['user_max'] );

		/**
		 * Whether the per-IP limit also counts signed-in members.
		 *
		 * Return true to restore the pre-1.8.0 behaviour, where every account
		 * on one network shared the IP budget.
		 *
		 * @since 1.8.0
		 *
		 * @param bool   $count   Default false.
		 * @param string $action  Rate-limit action key.
		 * @param int    $user_id Signed-in user ID.
		 */
		$ip_counts_members = $counts_user && (bool) apply_filters( 'wb_listora_rate_limit_ip_counts_members', false, $action, $user_id );

		if ( '' !== $ip && ! empty( $config['ip_max'] ) && ( ! $counts_user || $ip_counts_members ) ) {
			$wait = self::hit( self::key( $action, 'ip', md5( $ip ) ), (int) $config['ip_max'], (int) $config['ip_window'] );
			if ( $wait ) {
				return self::error( $action, 'ip', $wait );
			}
		}

		return true;
	}

	/**
	 * Count one hit by the current member against one target (an address, say),
	 * using the action's per-user limit.
	 *
	 * @since 2.1.3
	 *
	 * @param string $action Action key.
	 * @param string $target What is being acted on.
	 * @param int    $user_id Member.
	 * @return true|\WP_Error True on pass, WP_Error (429) on limit hit.
	 */
	public static function check_target( $action, $target, $user_id ) {
		$config = self::config_for( $action );
		/** This filter is documented in check(). */
		if ( empty( $config['user_max'] ) || apply_filters( 'wb_listora_rate_limit_bypass', false, $action, (int) $user_id ) ) {
			return true;
		}
		$wait = self::hit( self::key( $action, 't', md5( (int) $user_id . '|' . strtolower( (string) $target ) ) ), (int) $config['user_max'], (int) $config['user_window'] );
		return $wait ? self::error( $action, 'user', $wait ) : true;
	}

	/**
	 * Resolve the active config for an action, after the override filter.
	 *
	 * @param string $action Action key.
	 * @return array<string,int>
	 */
	private static function config_for( $action ) {
		$config = self::DEFAULTS[ $action ] ?? array();

		/**
		 * Filter the rate-limit config for an action.
		 *
		 * @param array  $config Defaults — keys: user_max, user_window, ip_max, ip_window.
		 * @param string $action Action key.
		 */
		$config = (array) apply_filters( 'wb_listora_rate_limit_config', $config, $action );

		// Defensive defaults so a misconfigured filter can't disable limits silently.
		return wp_parse_args(
			$config,
			array(
				'user_max'    => 0,
				'user_window' => HOUR_IN_SECONDS,
				'ip_max'      => 0,
				'ip_window'   => HOUR_IN_SECONDS,
			)
		);
	}

	/**
	 * Count one hit in a fixed window that starts at the first hit.
	 *
	 * Refused hits are not counted and do not move the window, so a client that
	 * waits the Retry-After time always gets through. Free and Pro both count through
	 * here; the default storage is a transient, and `wb_listora_rate_limit_hit` lets a
	 * plugin supply an atomic one (Pro does, for sites without a persistent object cache).
	 *
	 * @param string $key    Counter key.
	 * @param int    $max    Hits allowed per window.
	 * @param int    $window Window length in seconds.
	 * @return int 0 when the hit is allowed, else seconds until the window resets.
	 */
	public static function hit( $key, $max, $window ) {
		/**
		 * Count the hit in another store. Return null to use the default transient counter.
		 *
		 * @since 2.1.1
		 *
		 * @param int|null $wait   Null, or 0 (allowed) / seconds to wait (refused).
		 * @param string   $key    Counter key.
		 * @param int      $max    Hits allowed per window.
		 * @param int      $window Window length in seconds.
		 */
		$wait = apply_filters( 'wb_listora_rate_limit_hit', null, $key, (int) $max, (int) $window );
		if ( null !== $wait ) {
			return (int) $wait;
		}

		$now   = time();
		$state = get_transient( $key );
		// A pre-2.0.0 integer counter, or an expired window, starts a fresh one.
		if ( ! is_array( $state ) || (int) ( $state['reset'] ?? 0 ) <= $now ) {
			$state = array(
				'n'     => 0,
				'reset' => $now + max( 1, $window ),
			);
		}
		if ( (int) $state['n'] >= $max ) {
			return max( 1, (int) $state['reset'] - $now );
		}
		++$state['n'];
		set_transient( $key, $state, (int) $state['reset'] - $now );
		return 0;
	}

	/**
	 * Build a stable transient key for a counter.
	 *
	 * @param string $action Action key.
	 * @param string $scope  'u' (user) or 'ip'.
	 * @param string $id     User ID or hashed IP.
	 * @return string
	 */
	private static function key( $action, $scope, $id ) {
		return 'listora_rl_' . $action . '_' . $scope . '_' . $id;
	}

	/**
	 * The visitor's IP address. Kept for existing callers; the rule lives in wb_listora_client_ip().
	 *
	 * @return string
	 */
	public static function client_ip() {
		return wb_listora_client_ip();
	}

	/**
	 * Handlers whose responses carry listing fields: class => methods.
	 * Matched on the resolved handler, so route casing, a trailing slash or a
	 * HEAD request cannot step around the limit. Typeahead and map clusters
	 * fire on every keystroke or pan and stay out.
	 */
	const PUBLIC_READ_HANDLERS = array(
		REST\Listings_Controller::class => array( 'get_items', 'get_item', 'get_listing', 'get_related', 'get_bulk' ),
		REST\Search_Controller::class   => array( 'search' ),
	);

	/**
	 * Rate-limit logged-out reads of listing data (`rest_request_before_callbacks`).
	 *
	 * Limit via `wb_listora_rate_limit_config` ('public_read').
	 * shortcut: one transient write per guest read; heavy API sites want an object cache.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed            $response Null, or an earlier error.
	 * @param array<string, mixed> $handler  Matched route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function limit_public_reads( $response, $handler, $request ) {
		$callback = $handler['callback'] ?? null;
		if ( is_wp_error( $response ) || is_user_logged_in() || ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) ) {
			return $response;
		}
		foreach ( self::PUBLIC_READ_HANDLERS as $class => $methods ) {
			if ( $callback[0] instanceof $class && in_array( $callback[1] ?? '', $methods, true ) ) {
				$check = self::check( 'public_read' );
				return is_wp_error( $check ) ? $check : $response;
			}
		}
		return $response;
	}

	/**
	 * A wait in words, such as "42 minutes". Rounded up, so waiting that long is always enough.
	 *
	 * @since 2.3.1
	 *
	 * @param int $wait Seconds until the window resets.
	 * @return string
	 */
	public static function wait_label( int $wait ): string {
		$unit = $wait > HOUR_IN_SECONDS ? HOUR_IN_SECONDS : ( $wait > MINUTE_IN_SECONDS ? MINUTE_IN_SECONDS : 1 );
		$now  = time();
		return human_time_diff( $now, $now + (int) ceil( $wait / $unit ) * $unit );
	}

	/**
	 * Build the standard WP_Error returned when a limit is hit.
	 *
	 * @param string $action Action key.
	 * @param string $scope  'user' or 'ip'.
	 * @param int    $wait   Seconds until the window resets.
	 * @return \WP_Error
	 */
	private static function error( $action, $scope, $wait ) {
		$message = ( 'user' === $scope )
			/* translators: %s: a length of time, such as "42 minutes". */
			? __( 'Too many requests. You can try again in %s.', 'wb-listora' )
			/* translators: %s: a length of time, such as "42 minutes". */
			: __( 'Too many requests from this network. You can try again in %s.', 'wb-listora' );

		return new \WP_Error(
			'listora_rate_limit',
			sprintf( $message, self::wait_label( $wait ) ),
			array(
				'status'      => 429,
				'action'      => $action,
				'scope'       => $scope,
				'retry_after' => (int) $wait,
			)
		);
	}

	/**
	 * Send Retry-After on every Listora 429 that says when to retry, Free's and
	 * Pro's limiters alike (`rest_post_dispatch`).
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_HTTP_Response|mixed $response Response.
	 * @return mixed
	 */
	public static function retry_after_header( $response ) {
		if ( $response instanceof \WP_HTTP_Response && 429 === $response->get_status() ) {
			$data = $response->get_data();
			$code = is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
			$wait = 0 === strpos( $code, 'listora_' ) || 0 === strpos( $code, 'wb_listora_' ) ? (int) ( $data['data']['retry_after'] ?? 0 ) : 0;
			if ( $wait > 0 ) {
				$response->header( 'Retry-After', (string) $wait );
			}
		}
		return $response;
	}
}
