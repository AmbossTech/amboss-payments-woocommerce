<?php
/**
 * WooCommerce wiring for opt-in L402 agent checkout.
 *
 * The checkbox lives on the existing gateway settings. These routes price an
 * order with WooCommerce, then invoice that total through Amboss_Gateway.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Agent {

	public const META_AGENT   = '_amboss_agent';
	public const META_PAID_BY = '_amboss_paid_by';

	public const SIGNING_SECRET_OPTION = 'amboss_agent_signing_secret';

	private const CRON_HOOK = 'amboss_agent_expire_orders';

	// Requested invoice lifetime. Amboss may cap it lower, never higher.
	public const INVOICE_TTL_SECONDS = 900;

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_rewrite' ) );
		add_action( 'init', array( self::class, 'maybe_flush_ucp_rewrites' ), 20 );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'parse_request', array( self::class, 'maybe_discovery' ) );
		add_action( 'parse_request', array( self::class, 'maybe_ucp' ) );
		add_filter( 'redirect_canonical', array( self::class, 'skip_canonical_redirect' ) );
		Amboss_Agent_Ucp_Core::register_payment_handler();
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( self::CRON_HOOK, array( self::class, 'expire_orders' ) );
		add_action( 'init', array( self::class, 'ensure_cron' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( self::class, 'admin_order_note' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'product_exclude_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_product_exclude' ) );
		Amboss_Agent_Order_List::register();
		Amboss_Agent_Activity::register();
	}

	public static function activate(): void {
		self::register_rewrite();
		self::ensure_cron();
		flush_rewrite_rules( false );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		flush_rewrite_rules( false );
	}

	public static function enabled(): bool {
		if ( ! class_exists( 'Amboss_Gateway' ) ) {
			return false;
		}
		$settings = get_option( Amboss_Gateway::SETTINGS_OPTION, array() );
		return Amboss_Agent_Settings::enabled( $settings );
	}

	public static function on_settings_saved( bool $enabled ): void {
		if ( ! $enabled ) {
			return;
		}
		self::ensure_signing_secret();
		self::register_rewrite();
		flush_rewrite_rules( false );
	}

	public static function ensure_signing_secret(): string {
		$secret = get_option( self::SIGNING_SECRET_OPTION, '' );
		if ( is_string( $secret ) && '' !== $secret ) {
			return $secret;
		}

		try {
			$secret = bin2hex( random_bytes( 32 ) );
		} catch ( Exception $exception ) {
			$secret = hash( 'sha256', uniqid( 'amboss-agent', true ) );
		}

		add_option( self::SIGNING_SECRET_OPTION, $secret, '', false );
		$stored = get_option( self::SIGNING_SECRET_OPTION, '' );
		if ( is_string( $stored ) && '' !== $stored ) {
			return $stored;
		}

		return $secret;
	}

	public static function register_rewrite(): void {
		add_rewrite_rule( '^\.well-known/amboss-agent/?$', 'index.php?amboss_agent=1', 'top' );
		if ( ! class_exists( 'Amboss_Agent_Ucp_Core' ) || Amboss_Agent_Ucp_Core::present() ) {
			return;
		}
		add_rewrite_rule( '^\.well-known/ucp/?$', 'index.php?amboss_ucp=profile', 'top' );
		add_rewrite_rule( '^agents\.md$', 'index.php?amboss_ucp=agents', 'top' );
		add_rewrite_rule( '^llms\.txt$', 'index.php?amboss_ucp=llms', 'top' );
	}

	/**
	 * Flush once when UCP rules are added, and again if WooCommerce core UCP appears.
	 */
	public static function maybe_flush_ucp_rewrites(): void {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) || ! function_exists( 'flush_rewrite_rules' ) ) {
			return;
		}
		if ( ! class_exists( 'Amboss_Agent_Ucp_Core' ) ) {
			return;
		}
		$present = Amboss_Agent_Ucp_Core::present() ? 'yes' : 'no';
		$marker  = 'ucp-2026-08-25-' . $present;
		if ( (string) get_option( 'amboss_ucp_rewrite', '' ) === $marker ) {
			return;
		}
		update_option( 'amboss_ucp_rewrite', $marker, false );
		self::register_rewrite();
		flush_rewrite_rules( false );
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = 'amboss_agent';
		$vars[] = 'amboss_ucp';
		return $vars;
	}

	/**
	 * @param mixed $redirect
	 * @return mixed
	 */
	public static function skip_canonical_redirect( $redirect ) {
		if ( self::is_discovery_request() || '' !== self::ucp_request_kind() ) {
			return false;
		}
		return $redirect;
	}

	public static function maybe_discovery( $wp ): void {
		unset( $wp );
		if ( ! self::is_discovery_request() ) {
			return;
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		if ( ! self::enabled() ) {
			status_header( 404 );
			echo wp_json_encode(
				array(
					'error'   => 'not_found',
					'message' => 'Agent checkout is not enabled.',
				)
			);
			exit;
		}

		Amboss_Agent_Activity::record( 'views' );
		status_header( 200 );
		echo wp_json_encode( self::discovery_document() );
		exit;
	}

	public static function register_routes(): void {
		register_rest_route(
			'amboss-agent/v1',
			'/catalog',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_catalog' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'amboss-agent/v1',
			'/products/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_product' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'amboss-agent/v1',
			'/quote',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_quote' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'amboss-agent/v1',
			'/checkout',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_checkout' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'amboss-agent/v1',
			'/orders/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_order' ),
				'permission_callback' => '__return_true',
			)
		);
		if ( self::ucp_open() ) {
			register_rest_route(
				'amboss-agent/v1',
				'/ucp/mcp',
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'rest_ucp_mcp' ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	public static function rest_ucp_mcp( WP_REST_Request $request ): WP_REST_Response {
		$result = ( new Amboss_Agent_Ucp( self::api(), Amboss_Agent_Ucp_Store::current() ) )->handle_body(
			(string) $request->get_body(),
			self::client_ip(),
			(string) $request->get_header( 'ucp-agent' )
		);
		if ( 202 === $result->status ) {
			return new WP_REST_Response( null, 202 );
		}

		$response = new WP_REST_Response( $result->body, $result->status );
		foreach ( $result->headers as $name => $value ) {
			$response->header( $name, $value );
		}

		return $response;
	}

	public static function rest_catalog( WP_REST_Request $request ): WP_REST_Response {
		return self::dispatch( 'GET', 'catalog', $request->get_query_params(), array() );
	}

	public static function rest_product( WP_REST_Request $request ): WP_REST_Response {
		return self::dispatch( 'GET', 'product', array( 'id' => (string) $request->get_param( 'id' ) ), array() );
	}

	public static function rest_quote( WP_REST_Request $request ): WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		return self::dispatch( 'POST', 'quote', $body, array(), self::client_ip() );
	}

	public static function rest_order( WP_REST_Request $request ): WP_REST_Response {
		$token = (string) $request->get_param( 'token' );
		if ( '' === $token ) {
			$token = (string) $request->get_header( 'x-order-token' );
		}

		return self::dispatch(
			'GET',
			'order',
			array(
				'id'    => (string) $request->get_param( 'id' ),
				'token' => $token,
			),
			array()
		);
	}

	public static function rest_checkout( WP_REST_Request $request ): WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		return self::dispatch( 'POST', 'checkout', $body, array( 'Authorization' => self::authorization_header( $request ) ), self::client_ip() );
	}

	public static function ensure_cron(): void {
		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		if ( self::enabled() ) {
			if ( ! $scheduled ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
			}
			return;
		}
		if ( $scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	public static function expire_orders(): void {
		if ( ! self::enabled() ) {
			return;
		}
		( new Amboss_Agent_Wc_Orders() )->expire_unpaid( time() );
	}

	public static function tag_paid_order( WC_Order $order ): void {
		if ( 'yes' !== $order->get_meta( self::META_AGENT ) ) {
			return;
		}
		if ( 'AI agent' === $order->get_meta( self::META_PAID_BY ) ) {
			return;
		}

		$order->update_meta_data( self::META_PAID_BY, 'AI agent' );
		$order->add_order_note( __( 'Paid by AI agent', 'amboss-payments' ) );
		$order->save();
		Amboss_Agent_Activity::record( 'paid' );
	}

	public static function product_exclude_field(): void {
		if ( ! function_exists( 'woocommerce_wp_checkbox' ) ) {
			return;
		}
		woocommerce_wp_checkbox(
			array(
				'id'          => '_amboss_agent_exclude',
				'label'       => __( 'AI agents', 'amboss-payments' ),
				'description' => __( 'Exclude this product from the AI agent catalog. This can only force the product out. A product is listed only when you also pick its category.', 'amboss-payments' ),
			)
		);
	}

	/**
	 * @param mixed $product
	 */
	public static function save_product_exclude( $product ): void {
		if ( ! is_object( $product ) || ! method_exists( $product, 'update_meta_data' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the product nonce.
		$excluded = isset( $_POST['_amboss_agent_exclude'] ) ? 'yes' : 'no';
		$product->update_meta_data( '_amboss_agent_exclude', $excluded );
	}

	/**
	 * @return array<int, array{product_id: string, name: string, url: string}>
	 */
	public static function download_links( WC_Order $order ): array {
		$links = array();
		foreach ( $order->get_downloadable_items() as $download ) {
			if ( ! is_array( $download ) ) {
				continue;
			}
			$links[] = array(
				'product_id' => (string) ( $download['product_id'] ?? '' ),
				'name'       => (string) ( $download['product_name'] ?? ( $download['download_name'] ?? '' ) ),
				'url'        => (string) ( $download['download_url'] ?? '' ),
			);
		}

		return $links;
	}

	public static function admin_order_note( WC_Order $order ): void {
		if ( 'yes' !== $order->get_meta( self::META_AGENT ) ) {
			return;
		}
		if ( 'AI agent' === $order->get_meta( self::META_PAID_BY ) ) {
			echo '<p><strong>' . esc_html__( 'Paid by AI agent', 'amboss-payments' ) . '</strong></p>';
			return;
		}
		echo '<p>' . esc_html__( 'AI agent checkout. Awaiting Lightning payment.', 'amboss-payments' ) . '</p>';
	}

	public static function is_discovery_request(): bool {
		if ( function_exists( 'get_query_var' ) && '1' === (string) get_query_var( 'amboss_agent' ) ) {
			return true;
		}

		$path = parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return false;
		}

		return 1 === preg_match( '#/\.well-known/amboss-agent$#', untrailingslashit( $path ) );
	}

	public static function ucp_request_kind(): string {
		if ( function_exists( 'get_query_var' ) ) {
			$kind = (string) get_query_var( 'amboss_ucp' );
			if ( in_array( $kind, array( 'profile', 'agents', 'llms' ), true ) ) {
				return $kind;
			}
		}

		$path = parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return '';
		}
		$path = untrailingslashit( $path );
		if ( 1 === preg_match( '#/\.well-known/ucp$#', $path ) ) {
			return 'profile';
		}
		if ( 1 === preg_match( '#/agents\.md$#', $path ) ) {
			return 'agents';
		}
		if ( 1 === preg_match( '#/llms\.txt$#', $path ) ) {
			return 'llms';
		}

		return '';
	}

	/**
	 * UCP discovery is absent unless the catalog is listed in the directory.
	 * An empty 404 matches a store where these files were never installed.
	 */
	public static function maybe_ucp( $wp ): void {
		unset( $wp );
		$kind = self::ucp_request_kind();
		if ( '' === $kind ) {
			return;
		}
		if ( ! class_exists( 'Amboss_Agent_Ucp' ) || Amboss_Agent_Ucp_Core::present() ) {
			return;
		}
		if ( 200 !== Amboss_Agent_Ucp::discovery_status( self::enabled(), self::directory_enabled() ) ) {
			status_header( 404 );
			exit;
		}

		nocache_headers();
		$store = Amboss_Agent_Ucp_Store::current();
		if ( 'profile' === $kind ) {
			header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
			status_header( 200 );
			echo wp_json_encode( Amboss_Agent_Ucp::profile( $store ) );
			exit;
		}

		header( 'Content-Type: text/markdown; charset=' . get_option( 'blog_charset' ) );
		status_header( 200 );
		echo Amboss_Agent_Ucp::agents_markdown( $store );
		exit;
	}

	private static function ucp_open(): bool {
		return class_exists( 'Amboss_Agent_Ucp' ) && 200 === Amboss_Agent_Ucp::discovery_status( self::enabled(), self::directory_enabled() );
	}

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 */
	private static function dispatch( string $method, string $route, array $body, array $headers, string $ip = '' ): WP_REST_Response {
		try {
			$result = self::api()->handle( new Amboss_Agent_Request( $method, $route, $body, $headers, $ip ) );
		} catch ( Throwable $exception ) {
			self::log( $exception );
			return new WP_REST_Response(
				array(
					'error'   => 'server_error',
					'message' => 'Agent checkout failed.',
				),
				500
			);
		}

		$response = new WP_REST_Response( $result->body, $result->status );
		foreach ( $result->headers as $name => $value ) {
			$response->header( $name, $value );
		}

		return $response;
	}

	private static function api(): Amboss_Agent_Api {
		$enabled = self::enabled();
		return new Amboss_Agent_Api(
			$enabled,
			$enabled ? self::ensure_signing_secret() : '',
			new Amboss_Agent_Wc_Orders(),
			new Amboss_Agent_Wc_Invoice(),
			new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Transient_Hits(), 20, HOUR_IN_SECONDS, 200 ),
			static function (): int {
				return time();
			},
			(string) rest_url( 'amboss-agent/v1/catalog' ),
			(string) rest_url( 'amboss-agent/v1/checkout' ),
			(string) home_url( '/.well-known/amboss-agent' ),
			self::INVOICE_TTL_SECONDS,
			(string) rest_url( 'amboss-agent/v1/quote' ),
			(string) rest_url( 'amboss-agent/v1/orders/{id}' ),
			new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Transient_Hits(), 100, HOUR_IN_SECONDS, 2000, 'quote|' ),
			array( Amboss_Agent_Activity::class, 'record' ),
			new Amboss_Agent_Transient_Hits()
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function discovery_document(): array {
		$meta = ( new Amboss_Agent_Wc_Orders() )->catalog_meta();
		$ships = $meta['ships_to'] ?? array();
		if ( ! is_array( $ships ) ) {
			$ships = array();
		}

		return Amboss_Agent_Discovery::document(
			(string) rest_url( 'amboss-agent/v1/catalog' ),
			(string) rest_url( 'amboss-agent/v1/checkout' ),
			(string) home_url( '/.well-known/amboss-agent' ),
			(string) rest_url( 'amboss-agent/v1/quote' ),
			(string) rest_url( 'amboss-agent/v1/orders/{id}' ),
			(string) ( $meta['currency'] ?? 'USD' ),
			$ships,
			true === ( $meta['list_in_directory'] ?? false ),
			is_array( $meta['categories'] ?? null ) ? $meta['categories'] : array(),
			(string) rest_url( 'amboss-agent/v1/products/{id}' )
		);
	}

	private static function authorization_header( WP_REST_Request $request ): string {
		$header = (string) $request->get_header( 'authorization' );
		if ( '' !== $header ) {
			return $header;
		}
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] );
		}
		if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return (string) wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		}

		return '';
	}

	private static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		// Behind a reverse proxy REMOTE_ADDR is the proxy, so all agents share one
		// limit. X-Forwarded-For can be forged, so it is not read here; a store
		// that trusts its proxy can return the client IP from this filter.
		$ip = (string) apply_filters( 'amboss_agent_client_ip', $ip );
		return substr( $ip, 0, 64 );
	}

	private static function log( Throwable $exception ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->error(
			'Agent checkout failed: ' . $exception->getMessage(),
			array( 'source' => Amboss_Gateway::ID )
		);
	}
}

/**
 * One bucket per IP per window, stored in a transient.
 */
final class Amboss_Agent_Transient_Hits implements Amboss_Agent_Hit_Counter {

	public function increment( string $key, int $window_seconds, int $now ): int {
		$window = intdiv( $now, max( 1, $window_seconds ) );
		$name   = 'amboss_agent_rl_' . md5( $key . '|' . $window );
		// A busy lock counts as over the limit.
		$count = PHP_INT_MAX;
		Amboss_Lock::run(
			'rate|' . $name,
			static function () use ( $name, $window_seconds, &$count ): void {
				$count = (int) get_transient( $name ) + 1;
				set_transient( $name, $count, max( 1, $window_seconds ) );
			},
			5
		);

		return $count;
	}
}

/**
 * Invoices the WooCommerce order total through the gateway's receive call.
 */
final class Amboss_Agent_Wc_Invoice implements Amboss_Agent_Invoice_Issuer {

	/**
	 * @param array<string, scalar|null> $metadata
	 */
	public function issue(
		string $display_amount,
		string $idempotency_key,
		array $metadata,
		string $description,
		int $expires_in_seconds
	): array {
		unset( $display_amount, $description );

		$order_id = (int) ( $metadata['order_id'] ?? 0 );
		$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			throw new RuntimeException( 'Order not found.' );
		}

		$gateways = function_exists( 'WC' ) ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway  = $gateways[ Amboss_Gateway::ID ] ?? null;
		if ( ! $gateway instanceof Amboss_Gateway ) {
			throw new RuntimeException( 'Amboss gateway is not available.' );
		}

		return $gateway->create_agent_invoice( $order, $idempotency_key, $expires_in_seconds );
	}
}

/**
 * Prices agent carts with WooCommerce, then stores a normal pending order.
 */
final class Amboss_Agent_Wc_Orders implements Amboss_Agent_Order_Book {

	private const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	private const EXPIRE_BATCH_SIZE  = 50;
	private const EXPIRE_MAX_BATCHES = 20;
	// Slack for clock skew between this server and Amboss.
	private const EXPIRE_GRACE_SECONDS = 60;

	public function products( int $page, int $per_page ): array {
		if ( ! function_exists( 'wc_get_products' ) || array() === self::selected_category_ids() ) {
			return array(
				'products'    => array(),
				'total_pages' => 1,
			);
		}

		$methods  = self::store_shipping_methods();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$slugs    = array();
		foreach ( self::selected_category_rows() as $category ) {
			if ( '' !== $category['slug'] ) {
				$slugs[] = $category['slug'];
			}
		}
		if ( array() === $slugs ) {
			return array(
				'products'    => array(),
				'total_pages' => 1,
			);
		}

		$rows   = array();
		$result = wc_get_products(
			array(
				'status'   => 'publish',
				'type'     => array( 'simple' ),
				'category' => $slugs,
				'limit'    => $per_page,
				'page'     => $page,
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'return'   => 'objects',
			)
		);
		foreach ( $result->products as $product ) {
			if ( ! is_object( $product ) || ! self::is_listed( $product ) ) {
				continue;
			}
			$rows[] = self::map_product( $product, $currency, $methods );
		}

		return array(
			'products'    => $rows,
			'total_pages' => (int) $result->max_num_pages,
		);
	}

	public function product( string $id ): ?array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( (int) $id );
		if ( ! is_object( $product ) || ! self::is_listed( $product ) ) {
			return null;
		}

		return self::map_product(
			$product,
			function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			self::store_shipping_methods()
		);
	}

	public function price( array $items, ?array $shipping_address, ?array $billing_address = null ): array {
		if ( ! function_exists( 'WC' ) ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
		}

		$previous = $this->isolate_cart();
		try {
			$this->fill_cart( '', $items, $shipping_address, $billing_address );
			return $this->cart_totals();
		} finally {
			$this->restore_cart( $previous );
		}
	}

	public function can_fulfill( Amboss_Agent_Order $order ): bool {
		if ( ! in_array( $order->status, array( 'cancelled', 'failed' ), true ) ) {
			return true;
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return false;
		}
		$wc = wc_get_order( (int) $order->id );
		if ( ! $wc instanceof WC_Order ) {
			return false;
		}
		foreach ( $wc->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product' ) ) {
				return false;
			}
			$product = $item->get_product();
			$qty     = (int) $item->get_quantity();
			if ( ! is_object( $product ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				return false;
			}
			if ( $product->managing_stock() && ! $product->backorders_allowed() && (int) $product->get_stock_quantity() < $qty ) {
				return false;
			}
		}

		return true;
	}

	public function catalog_meta(): array {
		return array(
			'currency'           => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'ships_to'           => self::effective_ships_to(),
			'categories'         => self::selected_category_rows(),
			'list_in_directory'  => self::directory_enabled(),
		);
	}

	public function create_pending( string $email, array $items, ?array $shipping_address, ?array $billing_address = null ): Amboss_Agent_Order {
		if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_create_order' ) ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
		}

		$previous = $this->isolate_cart();
		$order    = null;
		try {
			$needs_shipping = $this->fill_cart( $email, $items, $shipping_address, $billing_address );

			$order = wc_create_order( array( 'customer_id' => 0 ) );
			if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
				$order = null;
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
			}

			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$order->add_product( $cart_item['data'], (int) $cart_item['quantity'] );
			}
			if ( $needs_shipping ) {
				$this->add_shipping_item( $order );
			}
			$this->copy_fees( $order );
			$this->copy_address( $order, $email, $shipping_address, $billing_address );
			$order->set_payment_method( Amboss_Gateway::ID );
			$order->set_payment_method_title( __( 'Pay with Bitcoin / Crypto', 'amboss-payments' ) );
			$order->set_created_via( 'amboss-agent' );
			$order->update_meta_data( Amboss_Agent::META_AGENT, 'yes' );
			$order->calculate_totals( true );
			$order->save();

			$total = self::display_total( $order );
			if ( (float) $total <= 0 ) {
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
			}

			$this->hold_stock( $order );
			$order->update_status( 'pending', __( 'Awaiting Lightning payment from an AI agent.', 'amboss-payments' ) );

			$dto = new Amboss_Agent_Order(
				(string) $order->get_id(),
				(string) $order->get_order_key(),
				'pending',
				(string) $order->get_currency(),
				$total,
				$needs_shipping,
				$email
			);
			self::hydrate_order( $dto, $order );

			return $dto;
		} catch ( Throwable $exception ) {
			// Cancelling also releases any stock held for the order.
			if ( null !== $order && $order->get_id() ) {
				$order->update_status( 'cancelled', __( 'Agent checkout could not create this order.', 'amboss-payments' ) );
			}
			throw $exception;
		} finally {
			$this->restore_cart( $previous );
		}
	}

	public function find( string $id ): ?Amboss_Agent_Order {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( (int) $id );
		if ( ! $order instanceof WC_Order || 'yes' !== $order->get_meta( Amboss_Agent::META_AGENT ) ) {
			return null;
		}

		$dto                         = new Amboss_Agent_Order(
			(string) $order->get_id(),
			(string) $order->get_order_key(),
			(string) $order->get_status(),
			(string) $order->get_currency(),
			self::display_total( $order ),
			(bool) $order->needs_shipping_address(),
			(string) $order->get_billing_email(),
			$order->is_paid() ? Amboss_Agent::download_links( $order ) : array(),
			(string) $order->get_meta( '_amboss_minor_amount' ),
			strtolower( (string) $order->get_meta( '_amboss_payment_hash' ) ),
			(string) $order->get_meta( '_amboss_payment_request' ),
			(string) $order->get_meta( Amboss_Gateway::META_TRANSACTION_ID ),
			(int) $order->get_meta( '_amboss_invoice_expires_at' ),
			$order->is_paid() ? 1 : 0,
			'AI agent' === $order->get_meta( Amboss_Agent::META_PAID_BY ) ? 'Paid by AI agent' : '',
			max( 1, (int) $order->get_meta( Amboss_Gateway::META_ATTEMPT ) )
		);
		$dto->needs_merchant_review = 'yes' === (string) $order->get_meta( '_amboss_needs_merchant_review' );
		self::hydrate_order( $dto, $order );

		return $dto;
	}

	/**
	 * Line items and the tax breakdown, for UCP order reads. No address.
	 */
	private static function hydrate_order( Amboss_Agent_Order $dto, WC_Order $order ): void {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			$items[] = array(
				'product_id' => (string) $item->get_product_id(),
				'quantity'   => method_exists( $item, 'get_quantity' ) ? (int) $item->get_quantity() : 1,
			);
		}
		$dto->items = $items;
		if ( method_exists( $order, 'get_subtotal' ) ) {
			$dto->subtotal = self::display_money( $order->get_subtotal() );
			$dto->shipping = self::display_money( $order->get_shipping_total() );
			$dto->tax      = self::display_money( $order->get_total_tax() );
		}
	}

	/**
	 * @param mixed $amount
	 */
	private static function display_money( $amount ): string {
		if ( function_exists( 'wc_format_decimal' ) ) {
			return (string) wc_format_decimal( $amount, 2 );
		}

		return number_format( (float) $amount, 2, '.', '' );
	}

	public function save( Amboss_Agent_Order $order ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		if ( $order->needs_merchant_review ) {
			$this->flag_for_manual_refund( $order );
			return;
		}

		if ( $order->is_paid() ) {
			$done = Amboss_Lock::run(
				Amboss_Lock::order_key( (int) $order->id ),
				function () use ( $order ): void {
					$this->complete_paid( $order );
				}
			);
			if ( ! $done ) {
				throw new Amboss_Agent_Busy( 'Order is locked.' );
			}
			return;
		}

		$wc = wc_get_order( (int) $order->id );
		if ( ! $wc instanceof WC_Order ) {
			return;
		}

		$wc->update_meta_data( Amboss_Agent::META_AGENT, 'yes' );
		$wc->update_meta_data( '_amboss_minor_amount', $order->minor_amount );
		$wc->update_meta_data( '_amboss_payment_hash', $order->payment_hash );
		$wc->update_meta_data( '_amboss_payment_request', $order->payment_request );
		$wc->update_meta_data( Amboss_Gateway::META_TRANSACTION_ID, $order->transaction_id );
		// Keep the total the invoice was created for. The webhook compares it
		// with the live order total and will not auto-complete a mismatch.
		if ( '' === (string) $wc->get_meta( Amboss_Gateway::META_ORDER_TOTAL ) && '' !== $order->total ) {
			$wc->update_meta_data( Amboss_Gateway::META_ORDER_TOTAL, $order->total );
		}
		$wc->update_meta_data( '_amboss_invoice_expires_at', (string) $order->expires_at );
		$wc->update_meta_data( Amboss_Gateway::META_ATTEMPT, (string) $order->attempt );
		$wc->save();

		if ( 'cancelled' === $order->status && ! $wc->has_status( array( 'cancelled', 'completed', 'processing', 'refunded' ) ) ) {
			$wc->update_status( 'cancelled', __( 'Agent invoice could not be created.', 'amboss-payments' ) );
		}
	}

	/**
	 * Runs under the order lock. The caller already checked that a cancelled
	 * order can still be filled. A cancelled order whose stock is gone never
	 * reaches this method.
	 */
	private function complete_paid( Amboss_Agent_Order $order ): void {
		$wc = Amboss_Lock::fresh_order( (int) $order->id );
		if ( null === $wc ) {
			return;
		}

		$invoiced = (string) $wc->get_meta( Amboss_Gateway::META_ORDER_TOTAL );
		$current  = self::display_total( $wc );
		if ( '' !== $invoiced && $invoiced !== $current && ! $wc->is_paid() ) {
			if ( ! $wc->has_status( 'on-hold' ) ) {
				$wc->update_status( 'on-hold', __( 'The order total changed after the Amboss invoice was created. Check the payment by hand.', 'amboss-payments' ) );
			}
			$order->status = (string) $wc->get_status();
			$order->tag    = '';
			return;
		}

		if ( ! $wc->is_paid() ) {
			$wc->payment_complete( $order->transaction_id );
		}
		$fresh = Amboss_Lock::fresh_order( (int) $order->id );
		if ( null !== $fresh ) {
			Amboss_Agent::tag_paid_order( $fresh );
			$order->status    = (string) $fresh->get_status();
			$order->downloads = Amboss_Agent::download_links( $fresh );
			$order->tag       = $fresh->is_paid() ? 'Paid by AI agent' : '';
		}
	}

	/**
	 * Cancels unpaid agent orders whose invoice can no longer be paid. The
	 * query selects only such orders, oldest first, so a large queue drains in
	 * batches instead of hiding old orders behind new ones. $now is the time
	 * the sweep runs.
	 */
	public function expire_unpaid( int $now ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}

		$expired = 0;
		for ( $batch = 0; $batch < self::EXPIRE_MAX_BATCHES; $batch++ ) {
			$order_ids = wc_get_orders(
				array(
					'status'       => array( 'pending' ),
					'limit'        => self::EXPIRE_BATCH_SIZE,
					'orderby'      => 'date',
					'order'        => 'ASC',
					'date_created' => '<' . ( $now - Amboss_Agent::INVOICE_TTL_SECONDS - self::EXPIRE_GRACE_SECONDS ),
					'meta_key'     => Amboss_Agent::META_AGENT,
					'meta_value'   => 'yes',
					'return'       => 'ids',
				)
			);
			foreach ( $order_ids as $order_id ) {
				Amboss_Lock::run(
					Amboss_Lock::order_key( (int) $order_id ),
					static function () use ( $order_id, &$expired ): void {
						$order = Amboss_Lock::fresh_order( (int) $order_id );
						if ( null === $order || ! $order->has_status( 'pending' ) ) {
							return;
						}
						$order->update_status( 'cancelled', __( 'Unpaid agent invoice expired.', 'amboss-payments' ) );
						++$expired;
					},
					0
				);
			}
			if ( count( $order_ids ) < self::EXPIRE_BATCH_SIZE ) {
				break;
			}
		}

		return $expired;
	}

	/**
	 * Holds the stock like WooCommerce checkout does, so two pending orders
	 * cannot both buy the last unit. Cancelling the order releases it. The hold
	 * ends with the invoice, not after the store's hold time (60 minutes by
	 * default), so an unpaid agent order does not keep stock from shoppers.
	 */
	private function flag_for_manual_refund( Amboss_Agent_Order $order ): void {
		$done = Amboss_Lock::run(
			Amboss_Lock::order_key( (int) $order->id ),
			function () use ( $order ): void {
				$wc = Amboss_Lock::fresh_order( (int) $order->id );
				if ( null === $wc ) {
					return;
				}
				if ( 'yes' === (string) $wc->get_meta( '_amboss_needs_merchant_review' ) ) {
					$order->status                = (string) $wc->get_status();
					$order->needs_merchant_review = true;
					return;
				}

				$wc->update_meta_data( '_amboss_needs_merchant_review', 'yes' );
				$wc->update_meta_data( '_amboss_manual_refund', 'yes' );
				$note = __( 'Lightning payment received after this agent order was cancelled, and there is not enough stock to fill it. Refund the payment by hand. Do not ship this order.', 'amboss-payments' );
				if ( ! $wc->has_status( 'on-hold' ) ) {
					$wc->update_status( 'on-hold', $note );
				} else {
					$wc->add_order_note( $note );
					$wc->save();
				}
				$this->email_merchant_refund( $wc );
				$order->status                = 'on-hold';
				$order->needs_merchant_review = true;
			}
		);
		if ( ! $done ) {
			throw new Amboss_Agent_Busy( 'Order is locked.' );
		}
	}

	private function email_merchant_refund( WC_Order $order ): void {
		if ( ! function_exists( 'wp_mail' ) || ! function_exists( 'get_option' ) ) {
			return;
		}
		$to = (string) get_option( 'admin_email' );
		if ( ! function_exists( 'is_email' ) || ! is_email( $to ) ) {
			return;
		}

		$store = function_exists( 'get_bloginfo' ) ? wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) : '';
		/* translators: 1: store name, 2: order number */
		$subject = sprintf( __( '[%1$s] Agent order #%2$s needs a manual refund', 'amboss-payments' ), $store, $order->get_order_number() );
		/* translators: %s: order number */
		$body = sprintf( __( 'Order #%s was paid by an AI agent after it was cancelled, and there is not enough stock to fill it. Refund the payment by hand. Do not ship this order.', 'amboss-payments' ), $order->get_order_number() );
		if ( method_exists( $order, 'get_edit_order_url' ) ) {
			$body .= "\n\n" . $order->get_edit_order_url();
		}
		wp_mail( $to, $subject, $body );
	}

	/**
	 * @param array<int, array{product_id: string, quantity: int}> $items
	 * @param array<string, string>|null                           $shipping
	 * @param array<string, string>|null                           $billing
	 */
	private function fill_cart( string $email, array $items, ?array $shipping, ?array $billing ): bool {
		WC()->session->set( 'chosen_payment_method', Amboss_Gateway::ID );
		$this->place_customer( $email, $shipping, $billing );

		$needs_shipping = false;
		foreach ( $items as $item ) {
			$product = wc_get_product( (int) $item['product_id'] );
			if ( is_object( $product ) && $product->needs_shipping() ) {
				$needs_shipping = true;
			}
			$added = WC()->cart->add_to_cart( (int) $item['product_id'], (int) $item['quantity'] );
			if ( ! $added ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
		}

		if ( $needs_shipping ) {
			$this->choose_flat_rate();
		}
		WC()->cart->calculate_totals();

		return $needs_shipping;
	}

	/**
	 * @return array{currency: string, subtotal: string, shipping: string, tax: string, total: string}
	 */
	private function cart_totals(): array {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

		return array(
			'currency' => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'subtotal' => (string) wc_format_decimal( WC()->cart->get_subtotal(), $decimals ),
			'shipping' => (string) wc_format_decimal( WC()->cart->get_shipping_total(), $decimals ),
			'tax'      => (string) wc_format_decimal( WC()->cart->get_total_tax(), $decimals ),
			'total'    => (string) wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ),
		);
	}

	private function hold_stock( WC_Order $order ): void {
		if ( ! function_exists( 'wc_reserve_stock_for_order' ) ) {
			return;
		}

		$invoice_minutes = (int) ceil( ( Amboss_Agent::INVOICE_TTL_SECONDS + self::EXPIRE_GRACE_SECONDS ) / MINUTE_IN_SECONDS );
		$cap             = static function ( $minutes ) use ( $invoice_minutes ): int {
			return min( (int) $minutes, $invoice_minutes );
		};
		// The filter exists from WooCommerce 8.8. On 8.3 to 8.7 the store's hold time applies.
		add_filter( 'woocommerce_order_hold_stock_minutes', $cap );
		try {
			wc_reserve_stock_for_order( $order );
		} catch ( Exception $exception ) {
			throw new Amboss_Agent_Not_Buyable( 'There is not enough stock for this order.' );
		} finally {
			remove_filter( 'woocommerce_order_hold_stock_minutes', $cap );
		}
	}

	/**
	 * Prices the order as a guest in memory. The shopper's session, cookie,
	 * saved cart and account are never read or written, even when the request
	 * carries them.
	 *
	 * @return array{user: int, session: mixed, customer: mixed, cart: mixed}
	 */
	private function isolate_cart(): array {
		include_once WC_ABSPATH . 'includes/wc-cart-functions.php';
		include_once WC_ABSPATH . 'includes/wc-notice-functions.php';

		$previous = array(
			'user'     => get_current_user_id(),
			'session'  => WC()->session,
			'customer' => WC()->customer,
			'cart'     => WC()->cart,
		);

		wp_set_current_user( 0 );
		// Defined here, not at file level: WC_Session does not exist when the
		// plugin is deactivated without WooCommerce.
		WC()->session  = new class() extends WC_Session {};
		WC()->customer = new WC_Customer( 0, true );
		// No cart session hooks: they set cookies and write the persistent cart.
		add_filter( 'woocommerce_cart_session_initialize', '__return_false' );
		try {
			WC()->cart = new WC_Cart();
		} finally {
			remove_filter( 'woocommerce_cart_session_initialize', '__return_false' );
		}

		return $previous;
	}

	/**
	 * @param array{user: int, session: mixed, customer: mixed, cart: mixed} $previous
	 */
	private function restore_cart( array $previous ): void {
		if ( WC()->cart ) {
			WC()->cart->empty_cart( false );
		}
		WC()->cart     = $previous['cart'];
		WC()->customer = $previous['customer'];
		WC()->session  = $previous['session'];
		wp_set_current_user( $previous['user'] );
	}

	/**
	 * @param string[] $shipping_methods
	 * @return array<string, mixed>
	 */
	private static function map_product( object $product, string $currency, array $shipping_methods ): array {
		$needs_shipping = (bool) $product->needs_shipping();
		$price          = (string) $product->get_price();
		if ( '' !== $price && function_exists( 'wc_format_decimal' ) && function_exists( 'wc_get_price_decimals' ) ) {
			$price = (string) wc_format_decimal( $price, wc_get_price_decimals() );
		}

		return array(
			'id'                => (string) $product->get_id(),
			'name'              => (string) $product->get_name(),
			'price'             => $price,
			'currency'          => $currency,
			'stock'             => $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
			'type'              => (string) $product->get_type(),
			'purchasable'       => (bool) $product->is_purchasable() && (bool) $product->is_in_stock(),
			'needs_shipping'    => $needs_shipping,
			'needs_tax_address' => ! $needs_shipping && self::taxes_by_customer_address() && (bool) $product->is_taxable(),
			'shipping_methods'  => $needs_shipping ? $shipping_methods : array(),
			'description'       => self::plain_text( (string) ( $product->get_description() ?: $product->get_short_description() ) ),
			'sku'               => (string) $product->get_sku(),
			'url'               => method_exists( $product, 'get_permalink' ) ? (string) $product->get_permalink() : '',
			'image'             => self::image_url( $product ),
			'categories'        => self::product_categories( $product ),
			'excluded'          => 'yes' === (string) $product->get_meta( '_amboss_agent_exclude' ),
		);
	}

	private static function is_listed( object $product ): bool {
		if ( ! method_exists( $product, 'get_status' ) || 'publish' !== $product->get_status() ) {
			return false;
		}
		if ( ! method_exists( $product, 'get_type' ) || 'simple' !== $product->get_type() ) {
			return false;
		}
		$excluded = 'yes' === (string) $product->get_meta( '_amboss_agent_exclude' );
		$ids      = array_map( 'intval', (array) $product->get_category_ids() );

		return Amboss_Agent_Catalog::visible( $ids, self::selected_category_ids(), $excluded );
	}

	/**
	 * @return int[]
	 */
	private static function selected_category_ids(): array {
		$settings = get_option( Amboss_Gateway::SETTINGS_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			return array();
		}
		$ids = array();
		foreach ( (array) ( $settings['agent_categories'] ?? array() ) as $id ) {
			if ( preg_match( '/^\d+$/', (string) $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @return array<int, array{id: string, name: string, slug: string}>
	 */
	private static function selected_category_rows(): array {
		$rows = array();
		foreach ( self::selected_category_ids() as $id ) {
			if ( ! function_exists( 'get_term' ) ) {
				continue;
			}
			$term = get_term( $id, 'product_cat' );
			if ( ! is_object( $term ) || ( function_exists( 'is_wp_error' ) && is_wp_error( $term ) ) ) {
				continue;
			}
			$rows[] = array(
				'id'   => (string) $term->term_id,
				'name' => (string) $term->name,
				'slug' => (string) $term->slug,
			);
		}

		return $rows;
	}

	/**
	 * @return array<int, array{id: string, name: string, slug: string}>
	 */
	private static function product_categories( object $product ): array {
		$rows = array();
		if ( ! method_exists( $product, 'get_category_ids' ) || ! function_exists( 'get_term' ) ) {
			return $rows;
		}
		foreach ( (array) $product->get_category_ids() as $id ) {
			$term = get_term( (int) $id, 'product_cat' );
			if ( ! is_object( $term ) || ( function_exists( 'is_wp_error' ) && is_wp_error( $term ) ) ) {
				continue;
			}
			$rows[] = array(
				'id'   => (string) $term->term_id,
				'name' => (string) $term->name,
				'slug' => (string) $term->slug,
			);
		}

		return $rows;
	}

	private static function directory_enabled(): bool {
		$settings = get_option( Amboss_Gateway::SETTINGS_OPTION, array() );
		return is_array( $settings ) && 'yes' === ( $settings['agent_directory'] ?? 'no' );
	}

	/**
	 * @return string[]
	 */
	private static function effective_ships_to(): array {
		$zones = self::shipping_zone_countries();
		return Amboss_Agent_Catalog::ships_to( self::selected_ship_countries(), $zones['countries'], $zones['rest_of_world'] );
	}

	/**
	 * Missing setting means the countries the store already sells to.
	 *
	 * @return string[]
	 */
	private static function selected_ship_countries(): array {
		$settings = get_option( Amboss_Gateway::SETTINGS_OPTION, array() );
		$store    = self::store_country_codes();
		if ( ! is_array( $settings ) || ! array_key_exists( 'agent_ships_to', $settings ) ) {
			return $store;
		}
		$picked = array();
		foreach ( (array) $settings['agent_ships_to'] as $code ) {
			$code = strtoupper( (string) $code );
			if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
				$picked[] = $code;
			}
		}

		return array_values( array_unique( $picked ) );
	}

	/**
	 * @return string[]
	 */
	private static function store_country_codes(): array {
		if ( ! function_exists( 'WC' ) || ! is_object( WC()->countries ) || ! method_exists( WC()->countries, 'get_allowed_countries' ) ) {
			return array();
		}
		$countries = WC()->countries->get_allowed_countries();
		if ( ! is_array( $countries ) ) {
			return array();
		}

		return array_keys( $countries );
	}

	/**
	 * @return array{countries: string[], rest_of_world: bool}
	 */
	private static function shipping_zone_countries(): array {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return array(
				'countries'      => array(),
				'rest_of_world'  => true,
			);
		}

		$countries = array();
		$rest      = false;
		$zones     = WC_Shipping_Zones::get_zones();
		$zones[]   = array(
			'zone_id'          => 0,
			'zone_locations'   => array(),
			'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods( true ),
		);
		foreach ( $zones as $zone ) {
			if ( ! self::zone_has_agent_shipping( $zone['shipping_methods'] ?? array() ) ) {
				continue;
			}
			$zone_id = (int) ( $zone['zone_id'] ?? $zone['id'] ?? 0 );
			if ( 0 === $zone_id ) {
				$rest = true;
				continue;
			}
			foreach ( $zone['zone_locations'] ?? array() as $location ) {
				foreach ( self::location_countries( $location ) as $code ) {
					$countries[] = $code;
				}
			}
		}

		return array(
			'countries'     => array_values( array_unique( $countries ) ),
			'rest_of_world' => $rest,
		);
	}

	/**
	 * @param mixed $methods
	 */
	private static function zone_has_agent_shipping( $methods ): bool {
		if ( ! is_array( $methods ) ) {
			return false;
		}
		foreach ( $methods as $method ) {
			if ( ! is_object( $method ) ) {
				continue;
			}
			$id      = (string) ( $method->id ?? '' );
			$enabled = method_exists( $method, 'is_enabled' ) ? (bool) $method->is_enabled() : true;
			if ( $enabled && in_array( $id, array( 'flat_rate', 'free_shipping' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $location
	 * @return string[]
	 */
	private static function location_countries( $location ): array {
		$type = is_object( $location ) ? (string) ( $location->type ?? '' ) : (string) ( is_array( $location ) ? ( $location['type'] ?? '' ) : '' );
		$code = is_object( $location ) ? (string) ( $location->code ?? '' ) : (string) ( is_array( $location ) ? ( $location['code'] ?? '' ) : '' );
		if ( 'country' === $type && preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return array( $code );
		}
		if ( 'state' === $type && preg_match( '/^([A-Z]{2}):/', $code, $matches ) ) {
			return array( $matches[1] );
		}
		if ( 'continent' === $type && function_exists( 'WC' ) && is_object( WC()->countries ) && method_exists( WC()->countries, 'get_continents' ) ) {
			$continents = WC()->countries->get_continents();
			$found      = is_array( $continents ) ? ( $continents[ $code ]['countries'] ?? array() ) : array();
			return array_values( array_filter( array_map( 'strval', (array) $found ) ) );
		}

		return array();
	}

	private static function plain_text( string $html ): string {
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $html ) : strip_tags( $html );
		$text = trim( (string) preg_replace( '/\s+/', ' ', (string) $text ) );
		if ( strlen( $text ) > 5000 ) {
			$text = substr( $text, 0, 5000 );
		}

		return $text;
	}

	private static function image_url( object $product ): ?string {
		if ( ! method_exists( $product, 'get_image_id' ) || ! function_exists( 'wp_get_attachment_url' ) ) {
			return null;
		}
		$id = (int) $product->get_image_id();
		if ( $id < 1 ) {
			return null;
		}
		$url = wp_get_attachment_url( $id );

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	private static function taxes_by_customer_address(): bool {
		return function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && 'base' !== get_option( 'woocommerce_tax_based_on', 'shipping' );
	}

	/**
	 * @return string[]
	 */
	private static function store_shipping_methods(): array {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return array();
		}

		$found = array();
		$zones = WC_Shipping_Zones::get_zones();
		$zones[] = array( 'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods( true ) );
		foreach ( $zones as $zone ) {
			foreach ( $zone['shipping_methods'] ?? array() as $method ) {
				if ( ! is_object( $method ) ) {
					continue;
				}
				$id      = (string) ( $method->id ?? '' );
				$enabled = method_exists( $method, 'is_enabled' ) ? (bool) $method->is_enabled() : true;
				if ( $enabled && in_array( $id, array( 'flat_rate', 'free_shipping' ), true ) ) {
					$found[] = $id;
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * A shipping address is also the billing address. A digital order may
	 * have only a billing address, which sets the tax location.
	 *
	 * @param array<string, string>|null $shipping
	 * @param array<string, string>|null $billing
	 */
	private function place_customer( string $email, ?array $shipping, ?array $billing ): void {
		$customer = WC()->customer;
		$customer->set_billing_email( $email );
		$address = $shipping ?? $billing;
		if ( null === $address ) {
			$customer->set_billing_first_name( 'AI' );
			$customer->set_billing_last_name( 'Agent' );
			return;
		}
		foreach ( self::ADDRESS_FIELDS as $field ) {
			$value = $address[ $field ] ?? '';
			$customer->{ 'set_billing_' . $field }( $value );
			if ( null !== $shipping ) {
				$customer->{ 'set_shipping_' . $field }( $value );
			}
		}
	}

	private function choose_flat_rate(): void {
		WC()->cart->calculate_shipping();
		$packages = WC()->shipping()->get_packages();
		$chosen   = array();
		foreach ( $packages as $index => $package ) {
			$rate = self::preferred_rate( $package['rates'] ?? array() );
			if ( null === $rate ) {
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet. Only fixed or flat-rate shipping is supported." );
			}
			$chosen[ $index ] = $rate->get_id();
		}
		if ( array() === $chosen ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet. Only fixed or flat-rate shipping is supported." );
		}
		WC()->session->set( 'chosen_shipping_methods', $chosen );
	}

	private function add_shipping_item( WC_Order $order ): void {
		foreach ( WC()->shipping()->get_packages() as $index => $package ) {
			$rates      = $package['rates'] ?? array();
			$chosen_ids = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();
			$rate       = null;
			if ( isset( $chosen_ids[ $index ], $rates[ $chosen_ids[ $index ] ] ) ) {
				$rate = $rates[ $chosen_ids[ $index ] ];
			}
			if ( null === $rate ) {
				$rate = self::preferred_rate( $rates );
			}
			if ( null === $rate || ! in_array( $rate->get_method_id(), array( 'flat_rate', 'free_shipping' ), true ) ) {
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet. Only fixed or flat-rate shipping is supported." );
			}
			$item = new WC_Order_Item_Shipping();
			$item->set_method_title( $rate->get_label() );
			$item->set_method_id( $rate->get_method_id() );
			$item->set_instance_id( (string) $rate->get_instance_id() );
			$item->set_total( (string) $rate->get_cost() );
			if ( method_exists( $rate, 'get_taxes' ) ) {
				$item->set_taxes( array( 'total' => $rate->get_taxes() ) );
			}
			$order->add_item( $item );
		}
	}

	/**
	 * @param array<string, mixed> $rates
	 */
	private static function preferred_rate( array $rates ): ?object {
		$flat = null;
		foreach ( $rates as $rate ) {
			if ( ! is_object( $rate ) || ! method_exists( $rate, 'get_method_id' ) ) {
				continue;
			}
			if ( 'free_shipping' === $rate->get_method_id() ) {
				return $rate;
			}
			if ( 'flat_rate' === $rate->get_method_id() ) {
				$flat = $rate;
			}
		}

		return $flat;
	}

	private function copy_fees( WC_Order $order ): void {
		if ( ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( ! is_object( $fee ) ) {
				continue;
			}
			$item = new WC_Order_Item_Fee();
			$item->set_name( (string) $fee->name );
			$item->set_amount( (string) $fee->amount );
			$item->set_total( (string) $fee->total );
			$item->set_tax_status( ! empty( $fee->taxable ) ? 'taxable' : 'none' );
			if ( isset( $fee->tax_class ) ) {
				$item->set_tax_class( (string) $fee->tax_class );
			}
			if ( isset( $fee->id ) && 'amboss_discount' === $fee->id ) {
				$item->add_meta_data( '_amboss_discount', 'yes', true );
			}
			$order->add_item( $item );
		}
	}

	/**
	 * @param array<string, string>|null $shipping
	 * @param array<string, string>|null $billing
	 */
	private function copy_address( WC_Order $order, string $email, ?array $shipping, ?array $billing ): void {
		$order->set_billing_email( $email );
		$address = $shipping ?? $billing;
		if ( null === $address ) {
			$order->set_billing_first_name( 'AI' );
			$order->set_billing_last_name( 'Agent' );
			return;
		}
		foreach ( self::ADDRESS_FIELDS as $field ) {
			$value = isset( $address[ $field ] ) ? sanitize_text_field( $address[ $field ] ) : '';
			$order->{ 'set_billing_' . $field }( $value );
			if ( null !== $shipping ) {
				$order->{ 'set_shipping_' . $field }( $value );
			}
		}
	}

	private static function display_total( WC_Order $order ): string {
		return (string) wc_format_decimal( $order->get_total(), 2 );
	}
}
