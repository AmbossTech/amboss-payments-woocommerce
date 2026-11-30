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

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_rewrite' ) );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'parse_request', array( self::class, 'maybe_discovery' ) );
		add_filter( 'redirect_canonical', array( self::class, 'skip_canonical_redirect' ) );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( self::CRON_HOOK, array( self::class, 'expire_orders' ) );
		add_action( 'init', array( self::class, 'ensure_cron' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( self::class, 'admin_order_note' ) );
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
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = 'amboss_agent';
		return $vars;
	}

	/**
	 * @param mixed $redirect
	 * @return mixed
	 */
	public static function skip_canonical_redirect( $redirect ) {
		if ( self::is_discovery_request() ) {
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
			'/checkout',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_checkout' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function rest_catalog( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		return self::dispatch( 'GET', 'catalog', array(), array() );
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
			new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Transient_Hits(), 20, HOUR_IN_SECONDS ),
			static function (): int {
				return time();
			},
			(string) rest_url( 'amboss-agent/v1/catalog' ),
			(string) rest_url( 'amboss-agent/v1/checkout' ),
			(string) home_url( '/.well-known/amboss-agent' ),
			900
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function discovery_document(): array {
		return Amboss_Agent_Discovery::document(
			(string) rest_url( 'amboss-agent/v1/catalog' ),
			(string) rest_url( 'amboss-agent/v1/checkout' ),
			(string) home_url( '/.well-known/amboss-agent' )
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
		$count  = (int) get_transient( $name ) + 1;
		set_transient( $name, $count, max( 1, $window_seconds ) );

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

	public function products(): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$methods  = self::store_shipping_methods();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$rows     = array();
		$products = wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => 100,
				'type'   => array( 'simple' ),
				'return' => 'objects',
			)
		);
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) ) {
				continue;
			}
			$rows[] = self::map_product( $product, $currency, $methods );
		}

		return $rows;
	}

	public function product( string $id ): ?array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( (int) $id );
		if ( ! is_object( $product ) || 'publish' !== $product->get_status() ) {
			return null;
		}

		return self::map_product(
			$product,
			function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			self::store_shipping_methods()
		);
	}

	public function create_pending( string $email, array $items, ?array $shipping_address ): Amboss_Agent_Order {
		if ( ! function_exists( 'wc_load_cart' ) || ! function_exists( 'wc_create_order' ) ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
		}

		$this->boot_cart();
		$needs_shipping = false;
		try {
			WC()->cart->empty_cart();
			WC()->session->set( 'chosen_payment_method', Amboss_Gateway::ID );
			$this->place_customer( $email, $shipping_address );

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

			$order = wc_create_order( array( 'customer_id' => 0 ) );
			if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
			}

			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$order->add_product( $cart_item['data'], (int) $cart_item['quantity'] );
			}
			if ( $needs_shipping ) {
				$this->add_shipping_item( $order );
			}
			$this->copy_fees( $order );
			$this->copy_address( $order, $email, $shipping_address );
			$order->set_payment_method( Amboss_Gateway::ID );
			$order->set_payment_method_title( __( 'Pay with Bitcoin / Crypto', 'amboss-payments' ) );
			$order->set_created_via( 'amboss-agent' );
			$order->update_meta_data( Amboss_Agent::META_AGENT, 'yes' );
			$order->calculate_totals( true );
			$order->save();

			$total = self::display_total( $order );
			if ( (float) $total <= 0 ) {
				$order->update_status( 'cancelled', __( 'Agent checkout cannot invoice a zero total.', 'amboss-payments' ) );
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
			}

			$order->update_status( 'pending', __( 'Awaiting Lightning payment from an AI agent.', 'amboss-payments' ) );

			return new Amboss_Agent_Order(
				(string) $order->get_id(),
				(string) $order->get_order_key(),
				'pending',
				(string) $order->get_currency(),
				$total,
				$needs_shipping,
				$email
			);
		} finally {
			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->empty_cart();
			}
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

		return new Amboss_Agent_Order(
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
	}

	public function save( Amboss_Agent_Order $order ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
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
			$wc->update_status( 'cancelled', __( 'Unpaid agent invoice expired.', 'amboss-payments' ) );
		}

		if ( ! $order->is_paid() ) {
			return;
		}

		$wc = wc_get_order( (int) $order->id );
		if ( ! $wc instanceof WC_Order ) {
			return;
		}

		$invoiced = (string) $wc->get_meta( Amboss_Gateway::META_ORDER_TOTAL );
		$current  = self::display_total( $wc );
		if ( '' !== $invoiced && $invoiced !== $current && ! $wc->is_paid() ) {
			if ( $wc->has_status( 'pending' ) ) {
				$wc->update_status( 'on-hold', __( 'The order total changed after the Amboss invoice was created. Check the payment by hand.', 'amboss-payments' ) );
			}
			$order->status = (string) $wc->get_status();
			$order->tag    = '';
			return;
		}

		if ( ! $wc->is_paid() ) {
			$wc->payment_complete( $order->transaction_id );
		}
		$fresh = wc_get_order( (int) $order->id );
		if ( $fresh instanceof WC_Order ) {
			Amboss_Agent::tag_paid_order( $fresh );
			$order->status    = (string) $fresh->get_status();
			$order->downloads = Amboss_Agent::download_links( $fresh );
			$order->tag       = 'Paid by AI agent';
		}
	}

	public function expire_unpaid( int $now ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}

		$expired = 0;
		$orders  = wc_get_orders(
			array(
				'status'     => array( 'pending' ),
				'limit'      => 50,
				'meta_key'   => Amboss_Agent::META_AGENT,
				'meta_value' => 'yes',
				'return'     => 'objects',
			)
		);
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$expires_at = (int) $order->get_meta( '_amboss_invoice_expires_at' );
			if ( $expires_at > 0 && $expires_at <= $now ) {
				$order->update_status( 'cancelled', __( 'Unpaid agent invoice expired.', 'amboss-payments' ) );
				++$expired;
			}
		}

		return $expired;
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
			'id'               => (string) $product->get_id(),
			'name'             => (string) $product->get_name(),
			'price'            => $price,
			'currency'         => $currency,
			'stock'            => $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
			'type'             => (string) $product->get_type(),
			'purchasable'      => (bool) $product->is_purchasable() && (bool) $product->is_in_stock(),
			'needs_shipping'   => $needs_shipping,
			'shipping_methods' => $needs_shipping ? $shipping_methods : array(),
		);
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

	private function boot_cart(): void {
		wc_load_cart();
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
		}
		if ( method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	/**
	 * @param array<string, string>|null $address
	 */
	private function place_customer( string $email, ?array $address ): void {
		$customer = WC()->customer;
		if ( ! is_object( $customer ) ) {
			return;
		}
		$customer->set_billing_email( $email );
		if ( null === $address ) {
			$customer->set_billing_first_name( 'AI' );
			$customer->set_billing_last_name( 'Agent' );
			return;
		}
		foreach ( array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$value = $address[ $field ] ?? '';
			$customer->{ 'set_shipping_' . $field }( $value );
			$customer->{ 'set_billing_' . $field }( $value );
		}
		$customer->set_billing_email( $email );
		if ( method_exists( $customer, 'save' ) ) {
			$customer->save();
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
	 * @param array<string, string>|null $address
	 */
	private function copy_address( WC_Order $order, string $email, ?array $address ): void {
		$order->set_billing_email( $email );
		if ( null === $address ) {
			$order->set_billing_first_name( 'AI' );
			$order->set_billing_last_name( 'Agent' );
			return;
		}
		foreach ( array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$value = isset( $address[ $field ] ) ? sanitize_text_field( $address[ $field ] ) : '';
			$order->{ 'set_billing_' . $field }( $value );
			$order->{ 'set_shipping_' . $field }( $value );
		}
	}

	private static function display_total( WC_Order $order ): string {
		return (string) wc_format_decimal( $order->get_total(), 2 );
	}
}
