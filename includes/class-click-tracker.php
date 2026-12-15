<?php
/**
 * Vio Red attribution: remembers the Vio Red click a visitor arrived with and
 * writes it on the order, so Vio can credit the sale to the publisher whose
 * link brought the visitor.
 *
 * Off unless the store turns "Vio Red" on (Plugin::OPT_RED_ENABLED) while it is
 * connected. A wordpress.org release reaches every store at once, so none of
 * this runs on the front end of a store that has not opted in.
 *
 * 1. Capture. Vio's redirect lands the visitor with ?vio_click=<id>. On
 *    template_redirect the id goes into a first-party cookie, viosync_click =
 *    "<id>.<unix seconds>": 30 days, HttpOnly, SameSite=Lax, Secure on SSL, on
 *    a response that page caches must not store.
 * 2. Cached pages, where PHP does not run: assets/js/click.js writes a second
 *    cookie, viosync_click_js (JS cannot overwrite an HttpOnly cookie). At
 *    checkout the cookie with the latest timestamp wins.
 * 3. Order. The click id and its time are saved as order meta (_vio_click,
 *    _vio_click_at) from the classic checkout, the block checkout and, for
 *    gateways with their own flow, woocommerce_new_order. The order webhooks
 *    carry them to Vio, which validates the click and decides the sale.
 *
 * Never on the orders Vio creates itself (meta vio-app). woocommerce_new_order
 * only counts in browser requests: never REST with API keys, cron, CLI,
 * wp-admin, the Action Scheduler queue or the server's own loopback requests
 * (admin-ajax without a Referer), which carry the cookies of whoever triggered
 * them. With the WP Consent API nothing is stored without "marketing" consent.
 * No personal data is read or stored.
 *
 * @package VioSync
 */

declare( strict_types=1 );

namespace VioSync;

defined( 'ABSPATH' ) || exit;

final class Click_Tracker {

	/** Query argument Vio's redirect adds to the destination URL. */
	public const QUERY_ARG = 'vio_click';

	/** Shape of a vio_click (ADR-0058 D4). Anything else is ignored. */
	public const CLICK_PATTERN = '/^[A-Za-z0-9_]{8,64}$/D';

	/** Cookie value: "<click id>.<unix seconds>". */
	private const COOKIE_PATTERN = '/^([A-Za-z0-9_]{8,64})\.([0-9]{1,12})$/D';

	/** Allowed shape for a filtered cookie name. */
	private const COOKIE_NAME_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

	/** Cookie lifetime in days (filter: viosync_click_cookie_days). Matches the attribution window. */
	public const COOKIE_DAYS = 30;

	/** Suffix of the cookie the JS fallback writes. */
	public const JS_COOKIE_SUFFIX = '_js';

	/** WP Consent API category the cookie waits for. */
	public const CONSENT_CATEGORY = 'marketing';

	/**
	 * Hook Action Scheduler runs its queue in (WP-Cron and its async admin-ajax
	 * runner). Orders created there (subscription renewals, for instance) belong
	 * to other customers, whatever cookies the request carries.
	 */
	public const QUEUE_HOOK = 'action_scheduler_run_queue';

	public const SCRIPT_HANDLE = 'viosync-click';

	/**
	 * Front-end and order hooks, registered only while Vio Red is active.
	 *
	 * @return array<int,array{0:string,1:string,2:int,3:int}> Hook, method, priority, accepted args.
	 */
	public static function hooks(): array {
		return array(
			array( 'template_redirect', 'capture', 1, 0 ),
			array( 'wp_enqueue_scripts', 'enqueue', 10, 0 ),
			array( 'woocommerce_checkout_create_order', 'on_classic_checkout', 10, 2 ),
			array( 'woocommerce_store_api_checkout_update_order_from_request', 'on_blocks_checkout', 10, 2 ),
			array( 'woocommerce_new_order', 'on_new_order', 20, 2 ),
			array( 'admin_init', 'add_privacy_policy_content', 10, 0 ),
		);
	}

	public static function init(): void {
		if ( ! self::is_active() ) {
			return;
		}

		foreach ( self::hooks() as [ $hook, $method, $priority, $args ] ) {
			add_action( $hook, [ self::class, $method ], $priority, $args );
		}

		// Tell the WP Consent API that this plugin follows it.
		add_filter( 'wp_consent_api_registered_' . VIOSYNC_BASENAME, '__return_true' );
	}

	/** The store turned Vio Red on. Off by default. */
	public static function is_enabled(): bool {
		return 'yes' === get_option( Plugin::OPT_RED_ENABLED, 'no' );
	}

	/** On and connected: without a connection there are no order webhooks to carry the click. */
	public static function is_active(): bool {
		return self::is_enabled() && Api_Client::has_api_key();
	}

	// --- Capture ----------------------------------------------------------

	/**
	 * template_redirect: store the click from ?vio_click= in the cookie. Front-end
	 * page loads only (never admin, AJAX, REST or cron) and before any redirect.
	 */
	public static function capture(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- public landing parameter from Vio's redirect; parse_click() only lets [A-Za-z0-9_] through, and all it does is set a first-party cookie.
		$raw   = isset( $_GET[ self::QUERY_ARG ] ) ? wp_unslash( $_GET[ self::QUERY_ARG ] ) : null;
		$click = self::parse_click( $raw );

		if ( ! self::tracking_allowed() ) {
			self::forget();
			return;
		}
		if ( '' === $click ) {
			return;
		}

		$now = time();
		self::send_cookie( self::cookie_name(), self::cookie_value( $click, $now ), $now + self::cookie_ttl() );
	}

	/**
	 * Without consent (for instance, withdrawn after the visit) drop both cookies,
	 * so the click is not kept around and never reaches an order.
	 */
	private static function forget(): void {
		$name = self::cookie_name();
		foreach ( array( $name, $name . self::JS_COOKIE_SUFFIX ) as $cookie ) {
			if ( isset( $_COOKIE[ $cookie ] ) ) {
				unset( $_COOKIE[ $cookie ] );
				self::send_cookie( $cookie, '', time() - YEAR_IN_SECONDS );
			}
		}
	}

	/**
	 * Set (or expire) the HttpOnly cookie on a response that page caches must not store.
	 */
	private static function send_cookie( string $name, string $value, int $expires ): void {
		$cookie = array(
			'name'    => $name,
			'value'   => $value,
			'options' => array(
				'expires'  => $expires,
				'path'     => self::cookie_path(),
				'domain'   => self::cookie_domain(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			),
		);

		/**
		 * Filters the Vio Red cookie right before it is sent.
		 *
		 * @param array|null $cookie Name, value and the setcookie() options. Return null to skip it.
		 */
		$cookie = apply_filters( 'viosync_click_cookie', $cookie );
		if ( ! is_array( $cookie ) || headers_sent() ) {
			return;
		}

		wc_maybe_define_constant( 'DONOTCACHEPAGE', true );
		nocache_headers();
		setcookie( (string) $cookie['name'], (string) $cookie['value'], (array) $cookie['options'] );
	}

	// --- Pure helpers -------------------------------------------------------

	/**
	 * A valid vio_click, or '' for anything else (wrong type, length or characters).
	 *
	 * @param mixed $raw
	 */
	public static function parse_click( $raw ): string {
		if ( ! is_string( $raw ) || 1 !== preg_match( self::CLICK_PATTERN, $raw ) ) {
			return '';
		}
		return $raw;
	}

	public static function cookie_value( string $click, int $timestamp ): string {
		return $click . '.' . $timestamp;
	}

	/**
	 * Parse a cookie value ("<click id>.<unix seconds>").
	 *
	 * @param mixed $raw
	 * @return array{id:string,ts:int}|null
	 */
	public static function parse_cookie( $raw ): ?array {
		if ( ! is_string( $raw ) || 1 !== preg_match( self::COOKIE_PATTERN, $raw, $m ) ) {
			return null;
		}
		$ts = (int) $m[2];
		return $ts > 0 ? array( 'id' => $m[1], 'ts' => $ts ) : null;
	}

	/**
	 * The click to write on the order: of the server cookie and the JS one, the
	 * one with the latest timestamp. On a tie, the server cookie.
	 *
	 * @param mixed $server_raw Value of the HttpOnly cookie.
	 * @param mixed $js_raw     Value of the cookie written by the JS fallback.
	 * @return array{id:string,ts:int}|null
	 */
	public static function pick_click( $server_raw, $js_raw ): ?array {
		$server = self::parse_cookie( $server_raw );
		$js     = self::parse_cookie( $js_raw );

		if ( null === $server || null === $js ) {
			return $server ?? $js;
		}
		return $js['ts'] > $server['ts'] ? $js : $server;
	}

	/**
	 * Whether the current request comes from the shopper's browser.
	 *
	 * Cron, CLI, wp-admin screens and the Action Scheduler queue never count. REST
	 * only counts for the Store API (the block checkout, cookie-authenticated);
	 * the WooCommerce REST API, which Vio uses with API keys, does not. admin-ajax
	 * only counts with a Referer from the shop: one from a wp-admin page does not,
	 * and neither does a request without one, which is the shape of the server's
	 * own loopbacks (Action Scheduler's async runner, WP_Background_Process).
	 * Those are sent by wp_remote_post() with the cookies of the request that
	 * triggered them, so they may carry somebody else's click.
	 *
	 * @param array<string,mixed> $ctx Keys: cron, cli, queue, rest, store_api, admin, ajax (bool); referer, admin_url (string).
	 */
	public static function is_browser_context( array $ctx ): bool {
		if ( ! empty( $ctx['cron'] ) || ! empty( $ctx['cli'] ) || ! empty( $ctx['queue'] ) ) {
			return false;
		}
		if ( ! empty( $ctx['rest'] ) && empty( $ctx['store_api'] ) ) {
			return false;
		}
		if ( ! empty( $ctx['admin'] ) ) {
			if ( empty( $ctx['ajax'] ) ) {
				return false;
			}
			$referer = (string) ( $ctx['referer'] ?? '' );
			if ( '' === $referer ) {
				return false;
			}
			$admin_path = (string) wp_parse_url( (string) ( $ctx['admin_url'] ?? '' ), PHP_URL_PATH );
			$ref_path   = (string) wp_parse_url( $referer, PHP_URL_PATH );
			if ( '' !== $admin_path && '' !== $ref_path && 0 === strpos( $ref_path, $admin_path ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Consent decision. $consent_api is the WP Consent API answer for "marketing",
	 * or null when the site does not have it. Without it the cookie is allowed
	 * (provisional, ADR-0058 decision 6); the filter lets a store wire in its own
	 * cookie banner.
	 */
	public static function resolve_consent( ?bool $consent_api ): bool {
		$allowed = $consent_api ?? true;

		/**
		 * Filters whether Vio Red may store the click for this visitor.
		 *
		 * @param bool      $allowed     The decision so far.
		 * @param bool|null $consent_api The WP Consent API "marketing" answer, or null without the Consent API.
		 */
		return (bool) apply_filters( 'viosync_red_tracking_allowed', $allowed, $consent_api );
	}

	// --- Request context ------------------------------------------------------

	public static function consent_api_active(): bool {
		return function_exists( 'wp_has_consent' );
	}

	public static function tracking_allowed(): bool {
		$consent = self::consent_api_active() ? (bool) wp_has_consent( self::CONSENT_CATEGORY ) : null;
		return self::resolve_consent( $consent );
	}

	public static function is_browser_request(): bool {
		$wc = function_exists( 'WC' ) ? WC() : null;

		return self::is_browser_context(
			array(
				'cron'      => wp_doing_cron(),
				'cli'       => defined( 'WP_CLI' ) && WP_CLI,
				'queue'     => doing_action( self::QUEUE_HOOK ),
				'rest'      => ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( $wc && $wc->is_rest_api_request() ),
				'store_api' => $wc && method_exists( $wc, 'is_store_api_request' ) && $wc->is_store_api_request(),
				'admin'     => is_admin(),
				'ajax'      => wp_doing_ajax(),
				'referer'   => (string) wp_get_raw_referer(),
				'admin_url' => admin_url(),
			)
		);
	}

	/** Cookie name, filterable (viosync_click_cookie_name); the JS cookie adds "_js". */
	public static function cookie_name(): string {
		$name = (string) apply_filters( 'viosync_click_cookie_name', Plugin::COOKIE_CLICK );
		return 1 === preg_match( self::COOKIE_NAME_PATTERN, $name ) ? $name : Plugin::COOKIE_CLICK;
	}

	public static function cookie_ttl(): int {
		$days = (int) apply_filters( 'viosync_click_cookie_days', self::COOKIE_DAYS );
		return max( 1, min( 365, $days ) ) * DAY_IN_SECONDS;
	}

	private static function cookie_path(): string {
		return ( defined( 'COOKIEPATH' ) && COOKIEPATH ) ? (string) COOKIEPATH : '/';
	}

	private static function cookie_domain(): string {
		return ( defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ) ? (string) COOKIE_DOMAIN : '';
	}

	/**
	 * The click carried by this request's cookies, if any.
	 *
	 * @return array{id:string,ts:int}|null
	 */
	public static function current_click(): ?array {
		$name = self::cookie_name();
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by parse_cookie(), which only lets "<[A-Za-z0-9_]>.<digits>" through.
		$server = isset( $_COOKIE[ $name ] ) ? wp_unslash( $_COOKIE[ $name ] ) : null;
		$js     = isset( $_COOKIE[ $name . self::JS_COOKIE_SUFFIX ] ) ? wp_unslash( $_COOKIE[ $name . self::JS_COOKIE_SUFFIX ] ) : null;
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return self::pick_click( $server, $js );
	}

	// --- Order ------------------------------------------------------------

	/**
	 * Put the click on the order (not saved here). Never on Vio's own orders or
	 * without consent. An order that already has a click keeps it, unless $latest:
	 * the checkout hooks run on an order that is not paid yet, which WooCommerce
	 * reuses when the shopper retries, and the last click is the one that counts.
	 *
	 * @param mixed $order
	 * @param bool  $latest Replace a different click already on the order.
	 * @return bool Whether the meta changed.
	 */
	public static function attach( $order, bool $latest = false ): bool {
		if ( ! $order instanceof \WC_Order || $order->meta_exists( Plugin::META_VIO_APP ) ) {
			return false;
		}
		$current = (string) $order->get_meta( Plugin::META_CLICK, true );
		if ( '' !== $current && ! $latest ) {
			return false;
		}
		if ( ! self::tracking_allowed() ) {
			return false;
		}

		$click = self::current_click();
		if ( null === $click || $click['id'] === $current ) {
			return false;
		}

		$order->update_meta_data( Plugin::META_CLICK, $click['id'] );
		$order->update_meta_data( Plugin::META_CLICK_AT, gmdate( 'c', min( $click['ts'], time() ) ) );
		return true;
	}

	/**
	 * Classic checkout. Runs before WooCommerce saves the new order; that save
	 * persists the meta, so order.created already carries it.
	 *
	 * @param mixed $order
	 * @param mixed $data
	 */
	public static function on_classic_checkout( $order, $data = null ): void {
		if ( self::attach( $order, true ) ) {
			Logger::info( '[vio-red] click saved on a classic checkout order' );
		}
	}

	/**
	 * Block checkout (Store API). Runs on the draft order before it leaves the
	 * draft status, which is what fires woocommerce_new_order and order.created.
	 *
	 * @param mixed $order
	 * @param mixed $request
	 */
	public static function on_blocks_checkout( $order, $request = null ): void {
		if ( self::attach( $order, true ) ) {
			$order->save_meta_data();
			Logger::info( '[vio-red] click saved on order ' . $order->get_id() . ' (block checkout)' );
		}
	}

	/**
	 * Safety net for gateways that create the order outside the checkout hooks.
	 * Browser requests only. The webhook payload is built after the request, so
	 * the meta saved here still travels in order.created.
	 *
	 * @param int|string $order_id
	 * @param mixed      $order
	 */
	public static function on_new_order( $order_id, $order = null ): void {
		if ( ! self::is_browser_request() ) {
			return;
		}
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( self::attach( $order ) ) {
			$order->save_meta_data();
			Logger::info( '[vio-red] click saved on order ' . $order->get_id() . ' (new order)' );
		}
	}

	// --- JS fallback ------------------------------------------------------

	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT_HANDLE, VIOSYNC_URL . 'assets/js/click.js', array(), VIOSYNC_VERSION, true );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.viosyncClick = ' . wp_json_encode( self::script_config(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);
	}

	/**
	 * Settings for assets/js/click.js.
	 *
	 * @return array<string,mixed>
	 */
	public static function script_config(): array {
		$consent_api = self::consent_api_active();

		return array(
			'param'    => self::QUERY_ARG,
			'cookie'   => self::cookie_name() . self::JS_COOKIE_SUFFIX,
			'maxAge'   => self::cookie_ttl(),
			'path'     => self::cookie_path(),
			'domain'   => self::cookie_domain(),
			'category' => self::CONSENT_CATEGORY,
			// With the Consent API the script asks it; this is only its answer when the page has none.
			'allowed'  => $consent_api ? false : self::tracking_allowed(),
		);
	}

	// --- Privacy ----------------------------------------------------------

	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$days = (int) ( self::cookie_ttl() / DAY_IN_SECONDS );
		$name = self::cookie_name();

		$text = '<p>' . esc_html(
			sprintf(
				/* translators: 1: cookie name, 2: cookie name used on cached pages, 3: number of days */
				__( 'When a visitor arrives through a link from a Vio partner publisher, this store sets a first-party cookie (%1$s, and %2$s on cached pages). It holds only the Vio click identifier and the time of the visit, and lasts %3$d days.', 'vio-sync-for-woocommerce' ),
				$name,
				$name . self::JS_COOKIE_SUFFIX,
				$days
			)
		) . '</p>'
			. '<p>' . esc_html__( 'If the visitor places an order, the click identifier and that time are saved on the order and sent to Vio with the order data, so Vio can credit the sale to the publisher. If the site uses the WP Consent API, the cookie is only set with consent to marketing cookies.', 'vio-sync-for-woocommerce' ) . '</p>';

		wp_add_privacy_policy_content( __( 'Vio Sync for WooCommerce', 'vio-sync-for-woocommerce' ), wp_kses_post( $text ) );
	}
}
