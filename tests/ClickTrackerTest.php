<?php
/**
 * Integration tests for Vio Red attribution (Click_Tracker).
 *
 * Nothing leaves the machine: every outbound HTTP call is refused and no order
 * webhook is queued while these tests run. Cookies are never really sent: the
 * viosync_click_cookie filter records them instead. The options, superglobals
 * and the current user are restored after each test, and every order created
 * here is deleted.
 *
 * @package VioSync\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use VioSync\Ajax;
use VioSync\Click_Tracker;
use VioSync\Plugin;
use VioSync\Store_Status;

/** Thrown by the wp_die() handler so an AJAX action can be called in a test. */
final class Viosync_Test_Ajax_Die extends RuntimeException {}

final class ClickTrackerTest extends TestCase {

	/** The test vector of ADR-0058 D4: a well-formed, signed vio_click. */
	private const CLICK = 'a0_16_t7b800_Ab3dE9_8mW9xdlb4Nk';

	/** @var array<int,array{name:string,value:string,options:array}> Cookies the plugin tried to set. */
	private $cookies = array();

	/** @var int[] Orders to delete in tearDown. */
	private $orders = array();

	/** @var array<string,mixed> Saved state, restored in tearDown. */
	private $saved = array();

	/** @var array<int,array{0:string,1:callable,2:int}> Filters added by the test. */
	private $filters = array();

	protected function setUp(): void {
		$this->saved = array(
			'red'         => get_option( Plugin::OPT_RED_ENABLED, null ),
			'key'         => get_option( Plugin::OPT_API_KEY, null ),
			'get'         => $_GET,
			'post'        => $_POST,
			'request'     => $_REQUEST,
			'cookie'      => $_COOKIE,
			'server'      => $_SERVER,
			'user'        => get_current_user_id(),
			'screen'      => $GLOBALS['current_screen'] ?? null,
		);

		$_GET    = array();
		$_COOKIE = array();

		// Start from no tracker hooks, whatever this site's switch says; tearDown
		// puts them back if the site has Vio Red on.
		$this->remove_tracker_hooks();

		// Hermetic: refuse any outbound HTTP the code under test might try, and
		// never queue an order webhook for the orders created here.
		$this->filter(
			'pre_http_request',
			static function ( $pre ) {
				return false === $pre ? new WP_Error( 'viosync_test_offline', 'No outbound HTTP in tests.' ) : $pre;
			},
			PHP_INT_MAX,
			1
		);
		$this->filter( 'woocommerce_webhook_should_deliver', '__return_false', PHP_INT_MAX, 1 );

		// Record the cookies instead of sending them.
		$this->cookies = array();
		$this->filter(
			'viosync_click_cookie',
			function ( $cookie ) {
				$this->cookies[] = $cookie;
				return null;
			},
			10,
			1
		);
	}

	protected function tearDown(): void {
		foreach ( $this->orders as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		$this->orders = array();

		foreach ( array_reverse( $this->filters ) as [ $hook, $callback, $priority ] ) {
			remove_filter( $hook, $callback, $priority );
		}
		$this->filters = array();

		$this->restore_option( Plugin::OPT_RED_ENABLED, $this->saved['red'] );
		$this->restore_option( Plugin::OPT_API_KEY, $this->saved['key'] );
		$this->remove_tracker_hooks();
		Click_Tracker::init();

		$_GET     = $this->saved['get'];
		$_POST    = $this->saved['post'];
		$_REQUEST = $this->saved['request'];
		$_COOKIE  = $this->saved['cookie'];
		$_SERVER  = $this->saved['server'];
		$GLOBALS['current_screen'] = $this->saved['screen'];
		wp_set_current_user( (int) $this->saved['user'] );
	}

	/* ---- pure helpers ---- */

	public function test_parse_click_accepts_well_formed_ids_only(): void {
		foreach ( array( self::CLICK, str_repeat( 'a', 8 ), str_repeat( 'Z', 64 ), 'abc_DEF_123' ) as $ok ) {
			$this->assertSame( $ok, Click_Tracker::parse_click( $ok ), $ok );
		}

		$bad = array(
			'abcdefg',               // 7 characters.
			str_repeat( 'a', 65 ),   // 65 characters.
			'abc-defgh',
			'abc.defgh',
			'abcd efgh',
			"abcdefgh\n",            // $ alone would accept a trailing newline.
			'<script>x</script>',
			'abcdefgh%00',
			"\u{00e5}bcdefgh",
			'',
			null,
			12345678,
			array( self::CLICK ),
		);
		foreach ( $bad as $value ) {
			$this->assertSame( '', Click_Tracker::parse_click( $value ), var_export( $value, true ) );
		}
	}

	public function test_cookie_value_round_trip_and_bad_cookies(): void {
		$value = Click_Tracker::cookie_value( self::CLICK, 1765800000 );
		$this->assertSame( self::CLICK . '.1765800000', $value );
		$this->assertSame( array( 'id' => self::CLICK, 'ts' => 1765800000 ), Click_Tracker::parse_cookie( $value ) );

		foreach ( array( 'abcdefgh', 'abcdefgh.', '.123', 'abcdefgh.12a', 'abc.123', 'abcdefgh.0', "abcdefgh.123\n", 'abc-defgh.123', '', null, array( 'abcdefgh.1' ) ) as $raw ) {
			$this->assertNull( Click_Tracker::parse_cookie( $raw ), var_export( $raw, true ) );
		}
	}

	public function test_the_most_recent_cookie_wins_and_a_tie_keeps_the_server_one(): void {
		$server = 'serverclick.100';
		$this->assertSame( 'jsclick_1', Click_Tracker::pick_click( $server, 'jsclick_1.200' )['id'], 'newer JS cookie' );
		$this->assertSame( 'serverclick', Click_Tracker::pick_click( 'serverclick.300', 'jsclick_1.200' )['id'], 'newer server cookie' );
		$this->assertSame( 'serverclick', Click_Tracker::pick_click( 'serverclick.200', 'jsclick_1.200' )['id'], 'tie' );
		$this->assertSame( 'jsclick_1', Click_Tracker::pick_click( 'garbage', 'jsclick_1.200' )['id'], 'bad server cookie is ignored' );
		$this->assertSame( 'serverclick', Click_Tracker::pick_click( $server, null )['id'] );
		$this->assertNull( Click_Tracker::pick_click( null, null ) );
		$this->assertNull( Click_Tracker::pick_click( 'bad', 'also bad' ) );
	}

	public function test_browser_context(): void {
		$front = array(
			'cron'      => false,
			'cli'       => false,
			'queue'     => false,
			'rest'      => false,
			'store_api' => false,
			'admin'     => false,
			'ajax'      => false,
			'referer'   => '',
			'admin_url' => 'https://shop.example/wp-admin/',
		);
		$is = static function ( array $over ) use ( $front ): bool {
			return Click_Tracker::is_browser_context( array_merge( $front, $over ) );
		};

		$this->assertTrue( $is( array() ), 'front-end page or wc-ajax checkout' );
		$this->assertFalse( $is( array( 'cron' => true ) ), 'cron' );
		$this->assertFalse( $is( array( 'cli' => true ) ), 'WP-CLI' );
		$this->assertFalse( $is( array( 'queue' => true ) ), 'Action Scheduler queue' );
		$this->assertFalse( $is( array( 'queue' => true, 'admin' => true, 'ajax' => true, 'referer' => 'https://shop.example/checkout/' ) ), 'Action Scheduler queue, whatever the Referer' );
		$this->assertFalse( $is( array( 'rest' => true ) ), 'WooCommerce REST API (API keys)' );
		$this->assertTrue( $is( array( 'rest' => true, 'store_api' => true ) ), 'Store API (block checkout)' );
		$this->assertFalse( $is( array( 'admin' => true ) ), 'wp-admin screen' );
		$this->assertFalse( $is( array( 'admin' => true, 'ajax' => true, 'referer' => 'https://shop.example/wp-admin/post.php?post=1' ) ), 'admin-ajax from wp-admin' );
		$this->assertFalse( $is( array( 'admin' => true, 'ajax' => true, 'referer' => 'http://shop.example/wp-admin/admin.php?page=wc-orders' ) ), 'scheme does not matter' );
		$this->assertTrue( $is( array( 'admin' => true, 'ajax' => true, 'referer' => 'https://shop.example/checkout/' ) ), 'admin-ajax from the shop' );
		$this->assertTrue( $is( array( 'admin' => true, 'ajax' => true, 'referer' => 'https://shop.example/' ) ), 'admin-ajax, origin-only Referer' );
		$this->assertFalse( $is( array( 'admin' => true, 'ajax' => true ) ), 'admin-ajax without Referer: a server loopback (Action Scheduler, background processes)' );
		$this->assertFalse( $is( array( 'admin' => true, 'ajax' => true, 'referer' => '' ) ), 'admin-ajax with an empty Referer' );
	}

	public function test_consent_follows_the_consent_api_and_the_filter(): void {
		$this->assertTrue( Click_Tracker::resolve_consent( null ), 'no Consent API: allowed (provisional default)' );
		$this->assertTrue( Click_Tracker::resolve_consent( true ) );
		$this->assertFalse( Click_Tracker::resolve_consent( false ) );

		$seen = array();
		$this->filter(
			'viosync_red_tracking_allowed',
			static function ( $allowed, $consent_api ) use ( &$seen ) {
				$seen[] = $consent_api;
				return false;
			},
			10,
			2
		);
		$this->assertFalse( Click_Tracker::resolve_consent( null ) );
		$this->assertSame( array( null ), $seen, 'the filter is told there is no Consent API' );
	}

	/* ---- capture ---- */

	public function test_capture_sets_the_cookie_from_the_landing_url(): void {
		$_GET[ Click_Tracker::QUERY_ARG ] = self::CLICK;
		$before                           = time();

		Click_Tracker::capture();

		$this->assertCount( 1, $this->cookies );
		$cookie = $this->cookies[0];
		$this->assertSame( Plugin::COOKIE_CLICK, $cookie['name'] );

		$parsed = Click_Tracker::parse_cookie( $cookie['value'] );
		$this->assertSame( self::CLICK, $parsed['id'] );
		$this->assertGreaterThanOrEqual( $before, $parsed['ts'] );

		$options = $cookie['options'];
		$this->assertTrue( $options['httponly'] );
		$this->assertSame( 'Lax', $options['samesite'] );
		$this->assertSame( is_ssl(), $options['secure'] );
		$this->assertNotSame( '', $options['path'] );
		$this->assertEqualsWithDelta( $parsed['ts'] + 30 * DAY_IN_SECONDS, $options['expires'], 2 );
	}

	public function test_capture_ignores_missing_or_malformed_clicks(): void {
		Click_Tracker::capture();
		foreach ( array( 'short', str_repeat( 'a', 65 ), 'abc-defgh', '"><script>', 'abcdefgh.123' ) as $bad ) {
			$_GET[ Click_Tracker::QUERY_ARG ] = $bad;
			Click_Tracker::capture();
		}
		$_GET[ Click_Tracker::QUERY_ARG ] = array( self::CLICK );
		Click_Tracker::capture();

		$this->assertSame( array(), $this->cookies );
	}

	public function test_without_consent_nothing_is_stored_and_old_cookies_are_dropped(): void {
		$this->filter( 'viosync_red_tracking_allowed', '__return_false', 10, 1 );

		$_GET[ Click_Tracker::QUERY_ARG ] = self::CLICK;
		Click_Tracker::capture();
		$this->assertSame( array(), $this->cookies, 'no cookie without consent' );

		$_GET = array();
		$_COOKIE[ Plugin::COOKIE_CLICK ]         = Click_Tracker::cookie_value( self::CLICK, time() - 60 );
		$_COOKIE[ Plugin::COOKIE_CLICK . '_js' ] = Click_Tracker::cookie_value( self::CLICK, time() - 30 );
		Click_Tracker::capture();

		$this->assertSame( array( Plugin::COOKIE_CLICK, Plugin::COOKIE_CLICK . '_js' ), array_column( $this->cookies, 'name' ) );
		foreach ( $this->cookies as $cookie ) {
			$this->assertSame( '', $cookie['value'] );
			$this->assertLessThan( time(), $cookie['options']['expires'], 'expired' );
		}
		$this->assertArrayNotHasKey( Plugin::COOKIE_CLICK, $_COOKIE );
		$this->assertNull( Click_Tracker::current_click() );
	}

	public function test_cookie_name_and_lifetime_are_filterable(): void {
		$this->filter(
			'viosync_click_cookie_name',
			static function () {
				return 'shop_vr';
			},
			10,
			1
		);
		$this->filter(
			'viosync_click_cookie_days',
			static function () {
				return 7;
			},
			10,
			1
		);

		$_GET[ Click_Tracker::QUERY_ARG ] = self::CLICK;
		Click_Tracker::capture();

		$this->assertSame( 'shop_vr', $this->cookies[0]['name'] );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, $this->cookies[0]['options']['expires'], 2 );
		$this->assertSame( 'shop_vr_js', Click_Tracker::script_config()['cookie'] );
	}

	public function test_an_invalid_cookie_name_or_lifetime_falls_back(): void {
		$this->filter(
			'viosync_click_cookie_name',
			static function () {
				return 'bad name;';
			},
			10,
			1
		);
		$this->filter(
			'viosync_click_cookie_days',
			static function () {
				return 0;
			},
			10,
			1
		);

		$this->assertSame( Plugin::COOKIE_CLICK, Click_Tracker::cookie_name() );
		$this->assertSame( DAY_IN_SECONDS, Click_Tracker::cookie_ttl(), 'at least one day' );
	}

	public function test_script_config_for_cached_pages(): void {
		$config = Click_Tracker::script_config();

		$this->assertSame( Click_Tracker::QUERY_ARG, $config['param'] );
		$this->assertSame( Plugin::COOKIE_CLICK . '_js', $config['cookie'] );
		$this->assertSame( 30 * DAY_IN_SECONDS, $config['maxAge'] );
		$this->assertSame( 'marketing', $config['category'] );
		$this->assertSame( ! Click_Tracker::consent_api_active(), $config['allowed'] );

		$this->filter( 'viosync_red_tracking_allowed', '__return_false', 10, 1 );
		$this->assertFalse( Click_Tracker::script_config()['allowed'] );
	}

	/* ---- orders ---- */

	public function test_classic_checkout_writes_the_click_that_the_order_webhook_carries(): void {
		$ts = time() - HOUR_IN_SECONDS;
		$this->with_cookie( self::CLICK, $ts );

		$order = new WC_Order();
		Click_Tracker::on_classic_checkout( $order, array() );
		$order->save(); // WooCommerce saves the order right after the hook.
		$this->orders[] = $order->get_id();

		$meta = $this->webhook_meta( $order->get_id() );
		$this->assertSame( self::CLICK, $meta[ Plugin::META_CLICK ] ?? null, 'the order.created payload (GET /wc/v3/orders/ID) carries _vio_click' );
		$this->assertSame( gmdate( 'c', $ts ), $meta[ Plugin::META_CLICK_AT ] ?? null );
	}

	public function test_block_checkout_saves_the_click_on_the_draft_order(): void {
		$ts = time() - 120;
		$this->with_cookie( self::CLICK, $ts );

		$order          = $this->create_order( array(), 'checkout-draft' );
		Click_Tracker::on_blocks_checkout( $order, new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		$order->update_status( 'pending' ); // What the Store API does next; this fires order.created.

		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( self::CLICK, $fresh->get_meta( Plugin::META_CLICK ) );

		$meta = $this->webhook_meta( $order->get_id() );
		$this->assertSame( self::CLICK, $meta[ Plugin::META_CLICK ] ?? null );
		$this->assertSame( gmdate( 'c', $ts ), $meta[ Plugin::META_CLICK_AT ] ?? null );
	}

	public function test_the_newest_cookie_is_the_one_saved(): void {
		$_COOKIE[ Plugin::COOKIE_CLICK ]         = Click_Tracker::cookie_value( 'older_server_click', time() - 500 );
		$_COOKIE[ Plugin::COOKIE_CLICK . '_js' ] = Click_Tracker::cookie_value( 'newer_js_click', time() - 100 );

		$order = $this->create_order();
		Click_Tracker::on_blocks_checkout( $order );

		$this->assertSame( 'newer_js_click', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ) );
	}

	public function test_new_order_safety_net_only_tags_browser_requests(): void {
		$this->with_cookie( self::CLICK, time() - 60 );

		$order = $this->create_order();
		Click_Tracker::on_new_order( $order->get_id(), $order );
		$this->assertSame( self::CLICK, wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ), 'front-end request' );

		$store_api                 = $this->create_order();
		$_SERVER['REQUEST_URI']    = '/' . rest_get_url_prefix() . '/wc/store/v1/checkout';
		Click_Tracker::on_new_order( $store_api->get_id() );
		$this->assertSame( self::CLICK, wc_get_order( $store_api->get_id() )->get_meta( Plugin::META_CLICK ), 'Store API' );

		$rest                   = $this->create_order();
		$_SERVER['REQUEST_URI'] = '/' . rest_get_url_prefix() . '/wc/v3/orders';
		Click_Tracker::on_new_order( $rest->get_id(), $rest );
		$this->assertSame( '', wc_get_order( $rest->get_id() )->get_meta( Plugin::META_CLICK ), 'WooCommerce REST API' );
		$_SERVER['REQUEST_URI'] = '/';

		$admin                     = $this->create_order();
		$GLOBALS['current_screen'] = new class() {
			public function in_admin( $admin = null ): bool {
				return true;
			}
		};
		Click_Tracker::on_new_order( $admin->get_id(), $admin );
		$this->assertSame( '', wc_get_order( $admin->get_id() )->get_meta( Plugin::META_CLICK ), 'wp-admin' );
		$GLOBALS['current_screen'] = null;

		$cron = $this->create_order();
		$this->filter( 'wp_doing_cron', '__return_true', 10, 1 );
		Click_Tracker::on_new_order( $cron->get_id(), $cron );
		$this->assertSame( '', wc_get_order( $cron->get_id() )->get_meta( Plugin::META_CLICK ), 'cron' );
	}

	/**
	 * Action Scheduler's async runner is a loopback to admin-ajax.php: the server
	 * sends it on shutdown of any wp-admin or admin-ajax request, with that
	 * request's cookies and without a Referer, and runs the queue inside
	 * do_action( 'action_scheduler_run_queue', 'Async Request' ). An order created
	 * there (a subscription renewal, for instance) is another customer's.
	 */
	public function test_orders_created_inside_the_action_scheduler_queue_are_never_tagged(): void {
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			$this->assertSame( \ActionScheduler_QueueRunner::WP_CRON_HOOK, Click_Tracker::QUEUE_HOOK, 'the hook Action Scheduler runs its queue in' );
		}

		$this->with_cookie( self::CLICK, time() - 60 );
		$this->filter( 'woocommerce_new_order', array( Click_Tracker::class, 'on_new_order' ), 20, 2 );

		// The async runner as it arrives: admin-ajax, no Referer, a shopper's cookies.
		$this->in_admin_ajax( '' );
		$renewal = $this->create_order_in_queue();
		$this->assertSame( '', wc_get_order( $renewal->get_id() )->get_meta( Plugin::META_CLICK ), 'async runner' );

		// Even with a Referer from the shop, nothing created inside the queue is tagged...
		$this->in_admin_ajax( home_url( '/checkout/' ) );
		$queued = $this->create_order_in_queue();
		$this->assertSame( '', wc_get_order( $queued->get_id() )->get_meta( Plugin::META_CLICK ), 'inside the queue' );

		// ...while that same admin-ajax request, outside the queue, is the shopper's.
		$order = $this->create_order();
		$this->assertSame( self::CLICK, wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ), 'admin-ajax from the shop' );

		// A server loopback without the queue (WP_Background_Process) is not either.
		$this->in_admin_ajax( '' );
		$background = $this->create_order();
		$this->assertSame( '', wc_get_order( $background->get_id() )->get_meta( Plugin::META_CLICK ), 'admin-ajax without Referer' );

		$GLOBALS['current_screen'] = null;
	}

	public function test_vio_orders_are_never_tagged(): void {
		$this->with_cookie( self::CLICK, time() - 60 );

		$order = $this->create_order( array( Plugin::META_VIO_APP => 'in-article order' ) );
		Click_Tracker::on_classic_checkout( $order, array() );
		Click_Tracker::on_blocks_checkout( $order );
		Click_Tracker::on_new_order( $order->get_id(), $order );
		$order->save();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ) );
		$this->assertArrayNotHasKey( Plugin::META_CLICK, $this->webhook_meta( $order->get_id() ) );
	}

	public function test_an_order_keeps_its_click_unless_the_checkout_runs_again(): void {
		$this->with_cookie( 'newer_click_2', time() - 10 );
		$order = $this->create_order( array( Plugin::META_CLICK => 'older_click_1' ) );

		Click_Tracker::on_new_order( $order->get_id(), $order );
		$this->assertSame( 'older_click_1', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ), 'the safety net never replaces' );

		// The shopper retries the payment: WooCommerce reuses the unpaid order. Last click wins.
		Click_Tracker::on_blocks_checkout( $order );
		$this->assertSame( 'newer_click_2', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ) );
	}

	public function test_no_cookie_or_no_consent_means_no_meta(): void {
		$order = $this->create_order();
		Click_Tracker::on_blocks_checkout( $order );
		Click_Tracker::on_new_order( $order->get_id(), $order );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ), 'no cookie' );

		$this->with_cookie( self::CLICK, time() - 60 );
		$this->filter( 'viosync_red_tracking_allowed', '__return_false', 10, 1 );
		Click_Tracker::on_blocks_checkout( $order );
		Click_Tracker::on_new_order( $order->get_id(), $order );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ), 'no consent' );
	}

	/* ---- switch, hooks and diagnostics ---- */

	public function test_vio_red_is_off_by_default(): void {
		delete_option( Plugin::OPT_RED_ENABLED );
		$this->assertFalse( Click_Tracker::is_enabled() );
		$this->assertFalse( Click_Tracker::is_active() );
	}

	public function test_hooks_are_registered_only_when_on_and_connected(): void {
		try {
			update_option( Plugin::OPT_RED_ENABLED, 'no' );
			update_option( Plugin::OPT_API_KEY, 'test-api-key' );
			Click_Tracker::init();
			$this->assertNoTrackerHooks( 'off' );

			update_option( Plugin::OPT_RED_ENABLED, 'yes' );
			update_option( Plugin::OPT_API_KEY, '' );
			Click_Tracker::init();
			$this->assertNoTrackerHooks( 'on but not connected' );

			update_option( Plugin::OPT_API_KEY, 'test-api-key' );
			Click_Tracker::init();
			foreach ( Click_Tracker::hooks() as [ $hook, $method, $priority ] ) {
				$this->assertSame( $priority, has_action( $hook, array( Click_Tracker::class, $method ) ), "{$hook} → {$method}" );
			}
		} finally {
			$this->remove_tracker_hooks();
		}
	}

	public function test_switch_is_saved_and_shown_in_diagnostics(): void {
		update_option( Plugin::OPT_API_KEY, 'test-api-key' );

		Store_Status::save_red_enabled( true );
		$this->assertSame( 'yes', get_option( Plugin::OPT_RED_ENABLED ) );
		$this->assertTrue( Click_Tracker::is_active() );
		$this->assertStringContainsString( 'Vio Red: on', Store_Status::diag_string() );

		Store_Status::save_red_enabled( false );
		$this->assertSame( 'no', get_option( Plugin::OPT_RED_ENABLED ) );
		$this->assertStringContainsString( 'Vio Red: off', Store_Status::diag_string() );
	}

	public function test_order_webhook_active_needs_the_topic_and_an_active_vio_webhook(): void {
		$backend = (string) wp_parse_url( \VioSync\Api_Client::base_url(), PHP_URL_HOST );
		$this->assertFalse( Store_Status::order_webhook_active( 'order.deleted' ), 'precondition: no order.deleted webhook' );

		$webhook = new WC_Webhook();
		$webhook->set_name( 'vio-test-webhook' );
		$webhook->set_topic( 'order.deleted' );
		$webhook->set_delivery_url( 'https://' . $backend . '/woo/webhooks' );
		$webhook->set_status( 'paused' );
		$webhook->save();

		try {
			$this->assertFalse( Store_Status::order_webhook_active( 'order.deleted' ), 'paused' );

			$webhook->set_status( 'active' );
			$webhook->save();
			$this->assertTrue( Store_Status::order_webhook_active( 'order.deleted' ), 'active, Vio host' );

			$webhook->set_delivery_url( 'https://elsewhere.example/hook' );
			$webhook->save();
			$this->assertFalse( Store_Status::order_webhook_active( 'order.deleted' ), 'not a Vio webhook' );
		} finally {
			$webhook->delete( true );
		}
	}

	/* ---- AJAX route: viosync_save_red ---- */

	public function test_save_red_route_turns_the_switch_on_and_off(): void {
		$this->as_admin();

		$response = $this->ajax( 'save_red', array( 'enabled' => '1' ) );
		$this->assertTrue( $response['success'] );
		$this->assertTrue( $response['data']['enabled'] );
		$this->assertSame( 'yes', get_option( Plugin::OPT_RED_ENABLED ) );

		$response = $this->ajax( 'save_red', array( 'enabled' => '0' ) );
		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['enabled'] );
		$this->assertSame( 'no', get_option( Plugin::OPT_RED_ENABLED ) );
	}

	public function test_save_red_route_needs_the_capability_and_the_nonce(): void {
		update_option( Plugin::OPT_RED_ENABLED, 'no' );

		wp_set_current_user( 0 );
		$response = $this->ajax( 'save_red', array( 'enabled' => '1' ) );
		$this->assertFalse( $response['success'] ?? true, 'logged out' );
		$this->assertSame( 'no', get_option( Plugin::OPT_RED_ENABLED ) );

		$this->as_admin();
		$response = $this->ajax( 'save_red', array( 'enabled' => '1' ), 'not-a-nonce' );
		$this->assertNull( $response, 'bad nonce: wp_die before any output' );
		$this->assertSame( 'no', get_option( Plugin::OPT_RED_ENABLED ) );

		$this->assertSame( 10, has_action( 'wp_ajax_viosync_save_red', array( Ajax::class, 'save_red' ) ) );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_viosync_save_red' ), 'no logged-out variant' );
	}

	/* ---- release ---- */

	public function test_version_is_the_same_in_the_three_places(): void {
		$header = get_file_data( VIOSYNC_FILE, array( 'Version' => 'Version' ) )['Version'];
		$readme = get_file_data( VIOSYNC_DIR . 'readme.txt', array( 'Stable' => 'Stable tag' ) )['Stable'];

		$this->assertSame( VIOSYNC_VERSION, $header, 'plugin header' );
		$this->assertSame( VIOSYNC_VERSION, $readme, 'readme Stable tag' );
	}

	/* ---- WP Consent API (needs a process of its own: it defines wp_has_consent) ---- */

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_with_the_consent_api_the_cookie_waits_for_marketing_consent(): void {
		if ( function_exists( 'wp_has_consent' ) ) {
			$this->markTestSkipped( 'A real WP Consent API is active here.' );
		}
		// Minimal stand-in for the WP Consent API.
		eval( 'function wp_has_consent( $category ) { return ! empty( $GLOBALS["viosync_test_consent"][ $category ] ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		$this->assertTrue( Click_Tracker::consent_api_active() );
		$this->assertFalse( Click_Tracker::script_config()['allowed'], 'the script asks the Consent API itself' );

		$_GET[ Click_Tracker::QUERY_ARG ] = self::CLICK;
		$GLOBALS['viosync_test_consent']  = array( 'marketing' => false );
		Click_Tracker::capture();
		$this->assertSame( array(), $this->cookies, 'no marketing consent: no cookie' );

		$this->with_cookie( self::CLICK, time() - 60 );
		$order = $this->create_order();
		Click_Tracker::on_blocks_checkout( $order );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ), 'no consent: no meta' );

		$GLOBALS['viosync_test_consent'] = array( 'marketing' => true );
		Click_Tracker::capture();
		$this->assertSame( Plugin::COOKIE_CLICK, $this->cookies[0]['name'] ?? null, 'with consent' );
		Click_Tracker::on_blocks_checkout( $order );
		$this->assertSame( self::CLICK, wc_get_order( $order->get_id() )->get_meta( Plugin::META_CLICK ) );
	}

	/* ---- helpers ---- */

	private function filter( string $hook, callable $callback, int $priority, int $args ): void {
		add_filter( $hook, $callback, $priority, $args );
		$this->filters[] = array( $hook, $callback, $priority );
	}

	private function with_cookie( string $click, int $ts ): void {
		$_COOKIE[ Plugin::COOKIE_CLICK ] = Click_Tracker::cookie_value( $click, $ts );
	}

	/**
	 * @param array<string,string> $meta
	 */
	private function create_order( array $meta = array(), string $status = 'pending' ): WC_Order {
		$order = wc_create_order( array( 'status' => $status ) );
		$this->assertInstanceOf( WC_Order::class, $order );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		$this->orders[] = $order->get_id();
		return $order;
	}

	/**
	 * Meta of the order as the order webhooks send it: their payload is
	 * GET /wc/v3/orders/{id}, built as the webhook's user (an admin).
	 *
	 * @return array<string,mixed>
	 */
	private function webhook_meta( int $order_id ): array {
		$user = get_current_user_id();
		$this->as_admin();
		try {
			$data = wc_get_container()
				->get( \Automattic\WooCommerce\Utilities\RestApiUtil::class )
				->get_endpoint_data( '/wc/v3/orders/' . $order_id );
		} finally {
			wp_set_current_user( $user );
		}

		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'meta_data', $data, 'REST answer: ' . wp_json_encode( $data ) );

		$meta = array();
		foreach ( $data['meta_data'] as $entry ) {
			$meta[ $entry['key'] ] = $entry['value'];
		}
		return $meta;
	}

	/**
	 * Make this request look like admin-ajax.php: is_admin() and wp_doing_ajax()
	 * true, with $referer as its Referer ('' for none, as in a server loopback).
	 */
	private function in_admin_ajax( string $referer ): void {
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
		unset( $_REQUEST['_wp_http_referer'] );
		if ( '' === $referer ) {
			unset( $_SERVER['HTTP_REFERER'] );
		} else {
			$_SERVER['HTTP_REFERER'] = $referer;
		}

		$GLOBALS['current_screen'] = new class() {
			/** @var string */
			public $id = '';

			/** @var string */
			public $base = '';

			public function in_admin( $admin = null ): bool {
				return true;
			}
		};

		if ( ! has_filter( 'wp_doing_ajax', '__return_true' ) ) {
			$this->filter( 'wp_doing_ajax', '__return_true', 10, 1 );
		}
	}

	/**
	 * Create an order inside do_action( 'action_scheduler_run_queue', 'Async Request' ),
	 * as the async runner does, without running this site's real queue.
	 */
	private function create_order_in_queue(): WC_Order {
		global $wp_filter;

		$hook    = 'action_scheduler_run_queue';
		$runners = $wp_filter[ $hook ] ?? null;
		unset( $wp_filter[ $hook ] );

		$created  = null;
		$callback = function ( $context ) use ( &$created ) {
			$this->assertSame( 'Async Request', $context );
			$created = $this->create_order();
		};

		add_action( $hook, $callback, 10, 1 );
		try {
			do_action( $hook, 'Async Request' );
		} finally {
			remove_action( $hook, $callback, 10 );
			if ( null === $runners ) {
				unset( $wp_filter[ $hook ] );
			} else {
				$wp_filter[ $hook ] = $runners; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back the real queue runner taken out above.
			}
		}

		$this->assertInstanceOf( WC_Order::class, $created );
		return $created;
	}

	private function as_admin(): void {
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		if ( empty( $admins ) ) {
			$this->markTestSkipped( 'No administrator in this site.' );
		}
		wp_set_current_user( (int) $admins[0] );
	}

	/**
	 * Call an Ajax action the way admin-ajax.php does and decode its JSON answer
	 * (null when it died without output, as a failed nonce check does).
	 *
	 * @param array<string,string> $post
	 * @return array<string,mixed>|null
	 */
	private function ajax( string $method, array $post, ?string $nonce = null ): ?array {
		$_POST    = array_merge( $post, array( 'nonce' => $nonce ?? wp_create_nonce( 'viosync_sync' ) ) );
		$_REQUEST = $_POST;

		$doing_ajax = static function () {
			return true;
		};
		$die = static function () {
			return static function () {
				throw new Viosync_Test_Ajax_Die();
			};
		};
		add_filter( 'wp_doing_ajax', $doing_ajax );
		add_filter( 'wp_die_ajax_handler', $die );

		ob_start();
		try {
			Ajax::$method();
		} catch ( Viosync_Test_Ajax_Die $e ) {
			// wp_send_json_*() and check_ajax_referer() end the request here.
			unset( $e );
		} finally {
			$output = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', $doing_ajax );
			remove_filter( 'wp_die_ajax_handler', $die );
		}

		if ( '' === $output ) {
			return null;
		}
		$decoded = json_decode( $output, true );
		$this->assertIsArray( $decoded, 'JSON answer: ' . $output );
		return $decoded;
	}

	private function remove_tracker_hooks(): void {
		foreach ( Click_Tracker::hooks() as [ $hook, $method, $priority ] ) {
			remove_action( $hook, array( Click_Tracker::class, $method ), $priority );
		}
	}

	private function assertNoTrackerHooks( string $message ): void {
		foreach ( Click_Tracker::hooks() as [ $hook, $method ] ) {
			$this->assertFalse( has_action( $hook, array( Click_Tracker::class, $method ) ), "{$message}: {$hook}" );
		}
	}

	/**
	 * @param mixed $value
	 */
	private function restore_option( string $name, $value ): void {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
}
