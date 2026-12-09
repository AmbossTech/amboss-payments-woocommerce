<?php
/**
 * Machine checkout that does not touch WooCommerce.
 *
 * Disabled mode answers 404 for every route and does not create orders. A
 * priced order is invoiced for the server total, challenged with L402, and
 * completed when the preimage matches the invoice hash.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-amboss-agent-catalog.php';

final class Amboss_Agent_Settings {

	public const OPTION = 'agent_payable';

	/**
	 * @param mixed $settings Saved gateway settings.
	 */
	public static function enabled( $settings ): bool {
		return is_array( $settings ) && 'yes' === ( $settings[ self::OPTION ] ?? 'no' );
	}
}

final class Amboss_Agent_Not_Buyable extends RuntimeException {}

/**
 * Another request holds the order (webhook, replay or expiry). Retry shortly.
 */
final class Amboss_Agent_Busy extends RuntimeException {}

final class Amboss_Agent_Order {

	/** @var string */
	public $id;

	/** @var string */
	public $order_key;

	/** @var string */
	public $status;

	/** @var string */
	public $currency;

	/** @var string */
	public $total;

	/** @var bool */
	public $needs_shipping;

	/** @var string */
	public $email;

	/** @var array<int, array{product_id: string, name: string, url: string}> */
	public $downloads;

	/** @var string */
	public $minor_amount;

	/** @var string */
	public $payment_hash;

	/** @var string */
	public $payment_request;

	/** @var string */
	public $transaction_id;

	/** @var int */
	public $expires_at;

	/** @var int */
	public $paid_applications;

	/** @var string */
	public $tag;

	/** @var int */
	public $attempt;

	/** @var array<int, array{product_id: string, quantity: int}> */
	public $items = array();

	/** @var bool */
	public $needs_merchant_review = false;

	/** @var string */
	public $subtotal = '';

	/** @var string */
	public $shipping = '';

	/** @var string */
	public $tax = '';

	/**
	 * @param array<int, array{product_id: string, name: string, url: string}> $downloads
	 */
	public function __construct(
		string $id,
		string $order_key,
		string $status,
		string $currency,
		string $total,
		bool $needs_shipping,
		string $email,
		array $downloads = array(),
		string $minor_amount = '',
		string $payment_hash = '',
		string $payment_request = '',
		string $transaction_id = '',
		int $expires_at = 0,
		int $paid_applications = 0,
		string $tag = '',
		int $attempt = 1
	) {
		$this->id                = $id;
		$this->order_key         = $order_key;
		$this->status            = $status;
		$this->currency          = $currency;
		$this->total             = $total;
		$this->needs_shipping    = $needs_shipping;
		$this->email             = $email;
		$this->downloads         = $downloads;
		$this->minor_amount      = $minor_amount;
		$this->payment_hash      = $payment_hash;
		$this->payment_request   = $payment_request;
		$this->transaction_id    = $transaction_id;
		$this->expires_at        = $expires_at;
		$this->paid_applications = $paid_applications;
		$this->tag               = $tag;
		$this->attempt           = $attempt;
	}

	public function is_paid(): bool {
		return 'processing' === $this->status || 'completed' === $this->status;
	}
}

final class Amboss_Agent_Http {

	/** @var int */
	public $status;

	/** @var array<string, mixed> */
	public $body;

	/** @var array<string, string> */
	public $headers;

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 */
	public function __construct( int $status, array $body, array $headers = array() ) {
		$this->status  = $status;
		$this->body    = $body;
		$this->headers = $headers;
	}
}

final class Amboss_Agent_Request {

	/** @var string */
	public $method;

	/** @var string */
	public $route;

	/** @var array<string, mixed> */
	public $body;

	/** @var array<string, string> */
	public $headers;

	/** @var string */
	public $ip;

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 */
	public function __construct( string $method, string $route, array $body = array(), array $headers = array(), string $ip = '127.0.0.1' ) {
		$this->method  = $method;
		$this->route   = $route;
		$this->body    = $body;
		$this->headers = $headers;
		$this->ip      = $ip;
	}

	public function header( string $name ): string {
		foreach ( $this->headers as $key => $value ) {
			if ( 0 === strcasecmp( (string) $key, $name ) ) {
				return (string) $value;
			}
		}

		return '';
	}
}

/**
 * v1: simple digital/downloadable products, plus physical products that ship
 * by flat rate or free shipping. Anything else is HTTP 422.
 */
final class Amboss_Agent_Policy {

	/**
	 * @param array<string, mixed> $product
	 */
	public static function assert_buyable( array $product ): void {
		if ( true !== ( $product['purchasable'] ?? false ) || 'simple' !== ( $product['type'] ?? '' ) ) {
			throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
		}

		$stock = $product['stock'] ?? null;
		if ( null !== $stock && (int) $stock < 1 ) {
			throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
		}

		if ( true === ( $product['needs_shipping'] ?? false ) ) {
			$methods = is_array( $product['shipping_methods'] ?? null ) ? $product['shipping_methods'] : array();
			$allowed = array_intersect( $methods, array( 'flat_rate', 'free_shipping' ) );
			if ( array() === $allowed ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet. Only fixed or flat-rate shipping is supported." );
			}
		}
	}

	/**
	 * @param array<string, mixed> $product
	 * @return string[]
	 */
	public static function required_inputs( array $product ): array {
		$inputs = array( 'email' );
		if ( true === ( $product['needs_shipping'] ?? false ) ) {
			$inputs[] = 'shipping_address';
		} elseif ( self::needs_tax_address( $product ) ) {
			$inputs[] = 'billing_address';
		}

		return $inputs;
	}

	/**
	 * The store taxes by customer address, so a digital order needs the
	 * buyer's country to be priced.
	 *
	 * @param array<string, mixed> $product
	 */
	public static function needs_tax_address( array $product ): bool {
		return true === ( $product['needs_tax_address'] ?? false );
	}
}

final class Amboss_Agent_Discovery {

	/**
	 * @return array<string, mixed>
	 */
	/**
	 * @param string[]                              $ships_to
	 * @param array<int, array<string, string>>     $categories
	 * @return array<string, mixed>
	 */
	public static function document(
		string $catalog_url,
		string $checkout_url,
		string $discovery_url,
		string $quote_url = '',
		string $orders_url = '',
		string $currency = 'USD',
		array $ships_to = array(),
		bool $list_in_directory = false,
		array $categories = array(),
		string $products_url = ''
	): array {
		return array(
			'protocol'           => 'L402',
			'version'            => 1,
			'payment'            => 'lightning',
			'payer'              => 'any Lightning wallet',
			'catalog'            => $catalog_url,
			'checkout'           => $checkout_url,
			'quote'              => $quote_url,
			'products'           => $products_url,
			'orders'             => $orders_url,
			'discovery'          => $discovery_url,
			'www_authenticate'   => 'L402 macaroon="<macaroon>", invoice="<bolt11>"',
			'authorization'      => 'Authorization: L402 <macaroon>:<hex-preimage>',
			'catalog_paging'     => 'GET catalog?page=<n>&per_page=<1-100>; follow "next" until it is null',
			'scope'              => array(
				'digital and downloadable products',
				'flat rate or free shipping',
			),
			'currency'           => $currency,
			'ships_to'           => array_values( $ships_to ),
			'categories'         => $categories,
			'list_in_directory'  => $list_in_directory,
		);
	}
}

interface Amboss_Agent_Hit_Counter {

	public function increment( string $key, int $window_seconds, int $now ): int;
}

final class Amboss_Agent_Memory_Hits implements Amboss_Agent_Hit_Counter {

	/** @var array<string, array{window: int, count: int}> */
	private $buckets = array();

	public function increment( string $key, int $window_seconds, int $now ): int {
		$window  = intdiv( $now, max( 1, $window_seconds ) );
		$current = $this->buckets[ $key ] ?? null;
		if ( null === $current || $current['window'] !== $window ) {
			$this->buckets[ $key ] = array(
				'window' => $window,
				'count'  => 1,
			);
			return 1;
		}
		++$current['count'];
		$this->buckets[ $key ] = $current;

		return $current['count'];
	}
}

final class Amboss_Agent_Rate_Limit_Exception extends RuntimeException {

	/** @var int */
	public $retry_after;

	public function __construct( int $retry_after ) {
		$this->retry_after = $retry_after;
		parent::__construct( 'Too many pending orders.' );
	}
}

final class Amboss_Agent_Rate_Limiter {

	/** @var Amboss_Agent_Hit_Counter */
	private $counter;

	/** @var int */
	private $limit;

	/** @var int */
	private $window_seconds;

	/** @var int */
	private $store_limit;

	/** @var string */
	private $prefix;

	/**
	 * @param int    $limit       Pending orders per client IP per window.
	 * @param int    $store_limit Pending orders for the whole store per window. Caps
	 *                            abuse from many IPs, and pending orders hold stock.
	 * @param string $prefix      Keeps a second limiter (quotes) out of the order buckets.
	 */
	public function __construct( Amboss_Agent_Hit_Counter $counter, int $limit = 20, int $window_seconds = 3600, int $store_limit = 200, string $prefix = '' ) {
		$this->counter        = $counter;
		$this->limit          = $limit;
		$this->window_seconds = $window_seconds;
		$this->store_limit    = $store_limit;
		$this->prefix         = $prefix;
	}

	public function assert_allowed( string $ip, int $now ): void {
		$count = $this->counter->increment( $this->prefix . 'ip|' . ( '' === $ip ? 'unknown' : $ip ), $this->window_seconds, $now );
		if ( $count > $this->limit ) {
			throw new Amboss_Agent_Rate_Limit_Exception( $this->window_seconds );
		}

		$store_count = $this->counter->increment( $this->prefix . 'store', $this->window_seconds, $now );
		if ( $store_count > $this->store_limit ) {
			throw new Amboss_Agent_Rate_Limit_Exception( $this->window_seconds );
		}
	}
}

interface Amboss_Agent_Order_Book {

	/**
	 * One page of published simple products, before the agent policy filter.
	 *
	 * @return array{products: array<int, array<string, mixed>>, total_pages: int}
	 */
	public function products( int $page, int $per_page ): array;

	/**
	 * @return array<string, mixed>|null
	 */
	public function product( string $id ): ?array;

	/**
	 * Price the cart with the store's own totals (tax and shipping included)
	 * and persist a pending order. A client-supplied total is not an argument.
	 *
	 * @param array<int, array{product_id: string, quantity: int}> $items
	 * @param array<string, string>|null                           $shipping_address Set for physical goods; also used as the billing address.
	 * @param array<string, string>|null                           $billing_address  Optional for digital goods; prices tax by the buyer's country.
	 * @throws Amboss_Agent_Not_Buyable When the order cannot be priced or the stock cannot be held.
	 */
	public function create_pending( string $email, array $items, ?array $shipping_address, ?array $billing_address = null ): Amboss_Agent_Order;

	public function find( string $id ): ?Amboss_Agent_Order;

	/**
	 * @throws Amboss_Agent_Busy When another request holds the order.
	 */
	public function save( Amboss_Agent_Order $order ): void;

	public function expire_unpaid( int $now ): int;

	/**
	 * Price the cart the way create_pending() does, without an order or a stock hold.
	 *
	 * @param array<int, array{product_id: string, quantity: int}> $items
	 * @param array<string, string>|null                           $shipping_address
	 * @param array<string, string>|null                           $billing_address
	 * @return array{currency: string, subtotal: string, shipping: string, tax: string, total: string}
	 * @throws Amboss_Agent_Not_Buyable When the cart cannot be priced.
	 */
	public function price( array $items, ?array $shipping_address, ?array $billing_address = null ): array;

	/**
	 * False when a cancelled order can no longer be filled because the stock
	 * that was released is gone. Pending orders still hold their stock.
	 */
	public function can_fulfill( Amboss_Agent_Order $order ): bool;

	/**
	 * Store facts the manifest and the country check need.
	 *
	 * ships_to null means the store has not published a country list (any
	 * country the shipping zones accept). An array, including an empty one,
	 * is the list checkout will allow.
	 *
	 * @return array{currency?: string, ships_to?: array<int, string>|null, categories?: array<int, array<string, string>>, list_in_directory?: bool}
	 */
	public function catalog_meta(): array;
}

interface Amboss_Agent_Invoice_Issuer {

	/**
	 * @param array<string, scalar|null> $metadata
	 * @return array{
	 *   id: string,
	 *   payment_request: string,
	 *   payment_hash: string,
	 *   minor_amount: string,
	 *   precision: int,
	 *   symbol: string,
	 *   expires_at: string|null
	 * }
	 */
	public function issue(
		string $display_amount,
		string $idempotency_key,
		array $metadata,
		string $description,
		int $expires_in_seconds
	): array;
}

final class Amboss_Agent_Api {

	/** @var bool */
	private $enabled;

	/** @var string */
	private $signing_secret;

	/** @var Amboss_Agent_Order_Book */
	private $orders;

	/** @var Amboss_Agent_Invoice_Issuer */
	private $invoices;

	/** @var Amboss_Agent_Rate_Limiter */
	private $rate_limiter;

	/** @var callable */
	private $now;

	/** @var string */
	private $catalog_url;

	/** @var string */
	private $checkout_url;

	/** @var string */
	private $discovery_url;

	/** @var int */
	private $invoice_ttl;

	/** @var string */
	private $quote_url;

	/** @var string */
	private $orders_url;

	/** @var string */
	private $products_url;

	/** @var Amboss_Agent_Rate_Limiter */
	private $quote_limiter;

	/** @var callable|null */
	private $activity;

	/** @var Amboss_Agent_Hit_Counter|null */
	private $holds;

	private const CATALOG_PAGE_SIZE = 100;

	/**
	 * @param callable(): int  $now
	 * @param callable|null    $activity function( string $metric ): void Counts views, quotes, and payments. Paid orders are counted by the paid-once guard.
	 */
	public function __construct(
		bool $enabled,
		string $signing_secret,
		Amboss_Agent_Order_Book $orders,
		Amboss_Agent_Invoice_Issuer $invoices,
		Amboss_Agent_Rate_Limiter $rate_limiter,
		callable $now,
		string $catalog_url = 'https://shop.example/wp-json/amboss-agent/v1/catalog',
		string $checkout_url = 'https://shop.example/wp-json/amboss-agent/v1/checkout',
		string $discovery_url = 'https://shop.example/.well-known/amboss-agent',
		int $invoice_ttl = 900,
		string $quote_url = '',
		string $orders_url = '',
		?Amboss_Agent_Rate_Limiter $quote_limiter = null,
		?callable $activity = null,
		?Amboss_Agent_Hit_Counter $holds = null
	) {
		$this->enabled        = $enabled;
		$this->signing_secret = $signing_secret;
		$this->orders         = $orders;
		$this->invoices       = $invoices;
		$this->rate_limiter   = $rate_limiter;
		$this->now            = $now;
		$this->catalog_url    = $catalog_url;
		$this->checkout_url   = $checkout_url;
		$this->discovery_url  = $discovery_url;
		$this->invoice_ttl    = $invoice_ttl;
		$this->quote_url      = '' !== $quote_url ? $quote_url : (string) preg_replace( '#/checkout$#', '/quote', $checkout_url );
		$this->orders_url     = '' !== $orders_url ? $orders_url : (string) preg_replace( '#/checkout$#', '/orders/{id}', $checkout_url );
		$this->products_url   = (string) preg_replace( '#/catalog$#', '/products/{id}', $catalog_url );
		$this->quote_limiter  = $quote_limiter ?? new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 100, 3600, 2000, 'quote|' );
		$this->activity       = $activity;
		$this->holds          = $holds;
	}

	public function handle( Amboss_Agent_Request $request ): Amboss_Agent_Http {
		if ( ! $this->enabled ) {
			return $this->error( 404, 'not_found', 'Agent checkout is not enabled.' );
		}

		if ( 'discovery' === $request->route ) {
			return $this->discovery();
		}
		if ( 'catalog' === $request->route ) {
			return 'GET' === $request->method
				? $this->catalog( $request->body )
				: $this->error( 405, 'method_not_allowed', 'Use GET.' );
		}
		if ( 'product' === $request->route ) {
			return 'GET' === $request->method
				? $this->product( $request->body )
				: $this->error( 405, 'method_not_allowed', 'Use GET.' );
		}
		if ( 'quote' === $request->route ) {
			return 'POST' === $request->method
				? $this->quote( $request )
				: $this->error( 405, 'method_not_allowed', 'Use POST.' );
		}
		if ( 'checkout' === $request->route ) {
			return 'POST' === $request->method
				? $this->checkout( $request )
				: $this->error( 405, 'method_not_allowed', 'Use POST.' );
		}
		if ( 'order' === $request->route ) {
			return 'GET' === $request->method
				? $this->order_status( $request->body )
				: $this->error( 405, 'method_not_allowed', 'Use GET.' );
		}

		return $this->error( 404, 'not_found', 'Unknown agent endpoint.' );
	}

	public function expire_unpaid(): int {
		if ( ! $this->enabled ) {
			return 0;
		}

		return $this->orders->expire_unpaid( (int) call_user_func( $this->now ) );
	}

	private function discovery(): Amboss_Agent_Http {
		$meta  = $this->orders->catalog_meta();
		$ships = $meta['ships_to'] ?? array();
		if ( ! is_array( $ships ) ) {
			$ships = array();
		}
		$this->record( 'views' );

		return new Amboss_Agent_Http(
			200,
			Amboss_Agent_Discovery::document(
				$this->catalog_url,
				$this->checkout_url,
				$this->discovery_url,
				$this->quote_url,
				$this->orders_url,
				(string) ( $meta['currency'] ?? 'USD' ),
				$ships,
				true === ( $meta['list_in_directory'] ?? false ),
				is_array( $meta['categories'] ?? null ) ? $meta['categories'] : array(),
				$this->products_url
			),
			array( 'Content-Type' => 'application/json' )
		);
	}

	/**
	 * @param array<string, mixed> $query
	 */
	private function catalog( array $query ): Amboss_Agent_Http {
		$currency_error = $this->currency_error();
		if ( null !== $currency_error ) {
			return $currency_error;
		}

		$page     = self::positive_int( $query['page'] ?? null, 1, PHP_INT_MAX );
		$per_page = self::positive_int( $query['per_page'] ?? null, self::CATALOG_PAGE_SIZE, self::CATALOG_PAGE_SIZE );
		$category = trim( (string) ( $query['category'] ?? '' ) );
		$listing  = $this->orders->products( $page, $per_page );
		$products = array();
		foreach ( $listing['products'] as $product ) {
			if ( ! $this->listable( $product, $category, $query ) ) {
				continue;
			}
			$products[] = $this->public_product( $product );
		}

		// Pages count store products. A page can list fewer after the policy filter.
		$total_pages = max( 1, (int) $listing['total_pages'] );
		$next        = null;
		if ( $page < $total_pages ) {
			$separator = false === strpos( $this->catalog_url, '?' ) ? '?' : '&';
			$next      = $this->catalog_url . $separator . 'page=' . ( $page + 1 ) . '&per_page=' . $per_page;
		}

		$this->record( 'views' );

		return new Amboss_Agent_Http(
			200,
			array(
				'discovery'   => $this->discovery_url,
				'checkout'    => $this->checkout_url,
				'quote'       => $this->quote_url,
				'products'    => $products,
				'page'        => $page,
				'total_pages' => $total_pages,
				'next'        => $next,
			)
		);
	}

	/**
	 * @param array<string, mixed> $query
	 */
	private function product( array $query ): Amboss_Agent_Http {
		$currency_error = $this->currency_error();
		if ( null !== $currency_error ) {
			return $currency_error;
		}

		$id    = trim( (string) ( $query['id'] ?? '' ) );
		$found = '' === $id ? null : $this->orders->product( $id );
		if ( null === $found || ! $this->listable( $found, '', array() ) ) {
			return $this->error( 404, 'not_found', 'Product not found.' );
		}

		$this->record( 'views' );
		$body             = $this->public_product( $found );
		$body['checkout'] = $this->checkout_url;
		$body['quote']    = $this->quote_url;

		return new Amboss_Agent_Http( 200, $body );
	}

	private function quote( Amboss_Agent_Request $request ): Amboss_Agent_Http {
		if ( '' === $this->signing_secret ) {
			return $this->error( 500, 'misconfigured', 'Agent checkout is not available.' );
		}
		$currency_error = $this->currency_error();
		if ( null !== $currency_error ) {
			return $currency_error;
		}

		$now = (int) call_user_func( $this->now );
		try {
			$this->quote_limiter->assert_allowed( $request->ip, $now );
		} catch ( Amboss_Agent_Rate_Limit_Exception $exception ) {
			return new Amboss_Agent_Http(
				429,
				array(
					'error'   => 'rate_limited',
					'message' => 'Too many quotes. Try again later.',
				),
				array( 'Retry-After' => (string) $exception->retry_after )
			);
		}

		try {
			$command = $this->parse_create( $request->body, false );
			$priced  = $this->orders->price( $command['items'], $command['shipping'], $command['billing'] );
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
		}

		$this->record( 'quotes' );

		return new Amboss_Agent_Http( 200, $this->quote_body( $priced, $command['items'], $command['shipping'] ?? $command['billing'], $now ) );
	}

	/**
	 * @param array<string, mixed> $query
	 */
	private function order_status( array $query ): Amboss_Agent_Http {
		$order = $this->authorized_order( trim( (string) ( $query['id'] ?? '' ) ), trim( (string) ( $query['token'] ?? '' ) ) );
		if ( $order instanceof Amboss_Agent_Http ) {
			return $order;
		}

		return new Amboss_Agent_Http( 200, $this->status_body( $order ) );
	}

	/**
	 * Read a signed quote without creating another one. The claims bind items
	 * and totals. They do not include the address or the email.
	 */
	public function read_quote( string $token ): Amboss_Agent_Http {
		if ( '' === $this->signing_secret ) {
			return $this->error( 500, 'misconfigured', 'Agent checkout is not available.' );
		}

		try {
			$claims = Amboss_Agent_Quote::verify( $this->signing_secret, $token, (int) call_user_func( $this->now ) );
		} catch ( Amboss_Agent_Quote_Exception $exception ) {
			$code = 'quote_expired' === $exception->getMessage() ? 'quote_expired' : 'quote_invalid';
			return $this->error( 409, $code, 'quote_expired' === $code ? 'This quote has expired.' : 'This quote was rejected.' );
		}

		return new Amboss_Agent_Http( 200, $claims );
	}

	/**
	 * Order fields a UCP response may show. No email and no street address.
	 */
	public function order_facts( string $id, string $token ): Amboss_Agent_Http {
		$order = $this->authorized_order( $id, $token );
		if ( $order instanceof Amboss_Agent_Http ) {
			return $order;
		}

		$body                    = $this->status_body( $order );
		$body['items']           = $order->items;
		$body['subtotal']        = $order->subtotal;
		$body['shipping']        = $order->shipping;
		$body['tax']             = $order->tax;
		$body['needs_shipping']  = (bool) $order->needs_shipping;

		return new Amboss_Agent_Http( 200, $body );
	}

	/**
	 * Re-issue the L402 macaroon for an order that already has an invoice.
	 * Does not call Amboss again.
	 */
	public function payment_challenge( string $id, string $token ): Amboss_Agent_Http {
		$order = $this->authorized_order( $id, $token );
		if ( $order instanceof Amboss_Agent_Http ) {
			return $order;
		}
		if ( $order->is_paid() || $order->needs_merchant_review ) {
			return new Amboss_Agent_Http( 200, $this->status_body( $order ) );
		}
		if ( '' === $order->payment_request || '' === $order->payment_hash || '' === $order->minor_amount || $order->expires_at < 1 ) {
			return $this->error( 409, 'payment_unavailable', 'This checkout has no Lightning invoice.' );
		}

		try {
			$issued = Amboss_L402_Token::issue(
				$this->signing_secret,
				$order->id,
				$order->minor_amount,
				$order->currency,
				$order->payment_hash,
				$order->expires_at,
				$order->payment_request
			);
		} catch ( Amboss_L402_Exception $exception ) {
			return $this->error( 502, 'invoice_failed', 'Could not create a Lightning invoice.' );
		}

		return new Amboss_Agent_Http(
			402,
			array(
				'order_id'     => $order->id,
				'status'       => 'pending',
				'currency'     => $order->currency,
				'total'        => $order->total,
				'minor_amount' => $order->minor_amount,
				'payment_hash' => $order->payment_hash,
				'invoice'      => $order->payment_request,
				'expires_at'   => gmdate( 'c', $order->expires_at ),
				'macaroon'     => $issued['macaroon'],
				'order_token'  => $this->order_token( $order->id ),
			),
			array(
				'WWW-Authenticate' => $issued['header'],
				'Content-Type'     => 'application/json',
			)
		);
	}

	/**
	 * Cancel an unpaid checkout. Paid orders stay as they are.
	 */
	public function cancel_pending( string $id, string $token ): Amboss_Agent_Http {
		$order = $this->authorized_order( $id, $token );
		if ( $order instanceof Amboss_Agent_Http ) {
			return $order;
		}
		if ( in_array( $order->status, array( 'cancelled', 'canceled', 'failed' ), true ) ) {
			return new Amboss_Agent_Http( 200, $this->status_body( $order ) );
		}
		if ( $order->is_paid() || 'refunded' === $order->status || $order->needs_merchant_review ) {
			return $this->error( 409, 'order_closed', 'This checkout can no longer be canceled.' );
		}

		$order->status = 'cancelled';
		try {
			$this->orders->save( $order );
		} catch ( Amboss_Agent_Busy $exception ) {
			return $this->busy();
		}

		return new Amboss_Agent_Http( 200, $this->status_body( $order ) );
	}

	/**
	 * @return Amboss_Agent_Order|Amboss_Agent_Http
	 */
	private function authorized_order( string $id, string $token ) {
		if ( '' === $this->signing_secret || '' === $token ) {
			return $this->error( 401, 'invalid_token', 'A valid order token is required.' );
		}

		$token_id = Amboss_Agent_Order_Token::verify( $this->signing_secret, $token );
		if ( null === $token_id || strlen( $token_id ) !== strlen( $id ) || ! hash_equals( $token_id, $id ) ) {
			return $this->error( 401, 'invalid_token', 'A valid order token is required.' );
		}

		$order = $this->orders->find( $id );
		if ( null === $order ) {
			return $this->error( 404, 'not_found', 'Order not found.' );
		}

		return $order;
	}

	/**
	 * @param mixed $value
	 */
	private static function positive_int( $value, int $default, int $max ): int {
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^\d{1,9}$/', $value ) ) ) {
			$value = (int) $value;
			if ( $value >= 1 ) {
				return min( $value, $max );
			}
		}

		return $default;
	}

	private function checkout( Amboss_Agent_Request $request ): Amboss_Agent_Http {
		$authorization = $request->header( 'Authorization' );
		if ( '' !== $authorization ) {
			return $this->replay( $authorization );
		}

		if ( '' === $this->signing_secret ) {
			return $this->error( 500, 'misconfigured', 'Agent checkout is not available.' );
		}

		$currency_error = $this->currency_error();
		if ( null !== $currency_error ) {
			return $currency_error;
		}

		$now = (int) call_user_func( $this->now );
		$this->orders->expire_unpaid( $now );

		try {
			$command = $this->parse_create( $request->body );
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
		}

		$quote_id = trim( (string) ( $request->body['quote_id'] ?? '' ) );
		$priced   = null;
		if ( '' !== $quote_id ) {
			try {
				$priced = $this->orders->price( $command['items'], $command['shipping'], $command['billing'] );
			} catch ( Amboss_Agent_Not_Buyable $exception ) {
				return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
			}
			$rejected = $this->reject_stale_quote( $quote_id, $command, $priced, $now );
			if ( null !== $rejected ) {
				return $rejected;
			}
		}

		try {
			$this->rate_limiter->assert_allowed( $request->ip, $now );
			if ( null !== $this->holds ) {
				$product_ids = array();
				foreach ( $command['items'] as $item ) {
					$product_ids[] = $item['product_id'];
				}
				Amboss_Agent_Hold_Cap::assert_open( $this->holds, $product_ids, $now, $this->invoice_ttl );
			}
		} catch ( Amboss_Agent_Rate_Limit_Exception $exception ) {
			return new Amboss_Agent_Http(
				429,
				array(
					'error'   => 'rate_limited',
					'message' => 'Too many unpaid orders. Try again later.',
				),
				array( 'Retry-After' => (string) $exception->retry_after )
			);
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
		}

		try {
			$order = $this->orders->create_pending( $command['email'], $command['items'], $command['shipping'], $command['billing'] );
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
		}

		if ( null !== $priced && $order->total !== $priced['total'] ) {
			$order->status = 'cancelled';
			$this->orders->save( $order );
			$priced['total'] = $order->total;
			return $this->quote_rejected(
				'quote_mismatch',
				'The total changed. Use the new quote.',
				$this->quote_body( $priced, $command['items'], $command['shipping'] ?? $command['billing'], $now )
			);
		}

		try {
			$invoice = $this->invoices->issue(
				$order->total,
				Amboss_Idempotency::for_order( $order->id, $order->order_key, $order->attempt ),
				array(
					'order_id' => $order->id,
					'source'   => 'agent',
				),
				'Order ' . $order->id,
				$this->invoice_ttl
			);
		} catch ( Throwable $exception ) {
			$order->status = 'cancelled';
			$this->orders->save( $order );

			return $this->error( 502, 'invoice_failed', 'Could not create a Lightning invoice.' );
		}

		try {
			$expected_minor = Amboss_Amounts::to_minor_units( $order->total, (int) $invoice['precision'] );
		} catch ( InvalidArgumentException $exception ) {
			$order->status = 'cancelled';
			$this->orders->save( $order );

			return $this->error( 502, 'invoice_failed', 'Could not create a Lightning invoice.' );
		}

		if ( ! self::same( $expected_minor, (string) $invoice['minor_amount'] ) ) {
			$order->status = 'cancelled';
			$this->orders->save( $order );

			return $this->error( 502, 'invoice_failed', 'Could not create a Lightning invoice.' );
		}

		$expires_at = $now + $this->invoice_ttl;
		if ( is_string( $invoice['expires_at'] ) && false !== strtotime( $invoice['expires_at'] ) ) {
			$expires_at = (int) strtotime( $invoice['expires_at'] );
		}

		try {
			$issued = Amboss_L402_Token::issue(
				$this->signing_secret,
				$order->id,
				(string) $invoice['minor_amount'],
				$order->currency,
				(string) $invoice['payment_hash'],
				$expires_at,
				(string) $invoice['payment_request']
			);
		} catch ( Amboss_L402_Exception $exception ) {
			$order->status = 'cancelled';
			$this->orders->save( $order );

			return $this->error( 502, 'invoice_failed', 'Could not create a Lightning invoice.' );
		}

		$order->minor_amount    = (string) $invoice['minor_amount'];
		$order->payment_hash    = strtolower( (string) $invoice['payment_hash'] );
		$order->payment_request = (string) $invoice['payment_request'];
		$order->transaction_id  = (string) $invoice['id'];
		$order->expires_at      = $expires_at;
		$this->orders->save( $order );
		$this->record( 'payments' );

		return new Amboss_Agent_Http(
			402,
			array(
				'order_id'      => $order->id,
				'status'        => 'pending',
				'currency'      => $order->currency,
				'total'         => $order->total,
				'minor_amount'  => (string) $invoice['minor_amount'],
				'precision'     => (int) $invoice['precision'],
				'asset_symbol'  => (string) $invoice['symbol'],
				'payment_hash'  => strtolower( (string) $invoice['payment_hash'] ),
				'invoice'       => (string) $invoice['payment_request'],
				'expires_at'    => gmdate( 'c', $expires_at ),
				'macaroon'      => $issued['macaroon'],
				'order_token'   => $this->order_token( $order->id ),
			),
			array(
				'WWW-Authenticate' => $issued['header'],
				'Content-Type'     => 'application/json',
			)
		);
	}

	private function replay( string $authorization ): Amboss_Agent_Http {
		if ( '' === $this->signing_secret ) {
			return $this->error( 500, 'misconfigured', 'Agent checkout is not available.' );
		}

		try {
			$presented = Amboss_L402_Token::parse_authorization( $authorization );
			$claims    = Amboss_L402_Token::verify(
				$this->signing_secret,
				$presented['macaroon'],
				$presented['preimage']
			);
		} catch ( Amboss_L402_Exception $exception ) {
			return $this->error( 401, $exception->getMessage(), 'The L402 token was rejected.' );
		}

		$order = $this->orders->find( $claims['order_id'] );
		if ( null === $order ) {
			return $this->error( 404, 'not_found', 'Order not found.' );
		}
		// The preimage proves the invoice was paid. A cancelled order is completed
		// when the stock can still be filled. When the released stock is gone,
		// the order is held for a manual refund instead of being completed.
		if ( 'refunded' === $order->status ) {
			return $this->error( 409, 'order_closed', 'This order was refunded.' );
		}
		if ( '' === $order->minor_amount || ! self::same( $order->minor_amount, $claims['amount'] ) || $order->currency !== $claims['currency'] ) {
			return $this->error( 409, 'amount_mismatch', 'The token does not match the order total.' );
		}
		if ( '' === $order->payment_hash || ! self::same( $order->payment_hash, $claims['payment_hash'] ) ) {
			return $this->error( 409, 'amount_mismatch', 'The token does not match the invoice.' );
		}

		if ( $order->needs_merchant_review ) {
			return $this->review_response( $order );
		}

		if ( ! $order->is_paid() && in_array( $order->status, array( 'cancelled', 'failed' ), true ) && ! $this->orders->can_fulfill( $order ) ) {
			$order->status                 = 'on-hold';
			$order->needs_merchant_review  = true;
			$order->tag                    = '';
			try {
				$this->orders->save( $order );
			} catch ( Amboss_Agent_Busy $exception ) {
				return $this->busy();
			}

			return $this->review_response( $order );
		}

		if ( ! $order->is_paid() ) {
			$order->status = $order->needs_shipping ? 'processing' : 'completed';
			++$order->paid_applications;
		}
		$order->tag = 'Paid by AI agent';
		try {
			$this->orders->save( $order );
		} catch ( Amboss_Agent_Busy $exception ) {
			return $this->busy();
		}

		return new Amboss_Agent_Http( 200, $this->status_body( $order ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{email: string, items: array<int, array{product_id: string, quantity: int}>, shipping: array<string, string>|null, billing: array<string, string>|null}
	 */
	private function parse_create( array $body, bool $require_email = true ): array {
		$email = trim( (string) ( $body['email'] ?? '' ) );
		if ( $require_email || '' !== $email ) {
			if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				throw new Amboss_Agent_Not_Buyable( 'A valid email is required.' );
			}
		}

		$raw_items = $body['items'] ?? null;
		if ( ! is_array( $raw_items ) || array() === $raw_items ) {
			throw new Amboss_Agent_Not_Buyable( 'At least one item is required.' );
		}
		if ( count( $raw_items ) > 20 ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
		}

		$merged            = array();
		$needs_shipping    = false;
		$needs_tax_address = false;
		foreach ( $raw_items as $raw ) {
			if ( ! is_array( $raw ) ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			$product_id = trim( (string) ( $raw['product_id'] ?? '' ) );
			$quantity   = $raw['quantity'] ?? 1;
			if ( ! preg_match( '/^\d+$/', $product_id ) || (int) $product_id < 1 ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			if ( ! is_int( $quantity ) && ! ( is_string( $quantity ) && preg_match( '/^\d+$/', $quantity ) ) ) {
				throw new Amboss_Agent_Not_Buyable( 'Quantity must be a positive integer.' );
			}
			$quantity = (int) $quantity;
			if ( $quantity < 1 || $quantity > 99 ) {
				throw new Amboss_Agent_Not_Buyable( 'Quantity must be between 1 and 99.' );
			}

			$product = $this->orders->product( $product_id );
			if ( null === $product || true === ( $product['excluded'] ?? false ) ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			Amboss_Agent_Policy::assert_buyable( $product );
			$stock = $product['stock'] ?? null;
			$next  = ( $merged[ $product_id ] ?? 0 ) + $quantity;
			if ( null !== $stock && $next > (int) $stock ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			$merged[ $product_id ] = $next;
			if ( true === ( $product['needs_shipping'] ?? false ) ) {
				$needs_shipping = true;
			}
			if ( Amboss_Agent_Policy::needs_tax_address( $product ) ) {
				$needs_tax_address = true;
			}
		}

		$shipping = null;
		$billing  = null;
		if ( $needs_shipping ) {
			$shipping = $this->shipping_address( $body['shipping_address'] ?? $body['shipping'] ?? null );
			$this->assert_ships_to( $shipping['country'] );
		} elseif ( $needs_tax_address || isset( $body['billing_address'] ) ) {
			$billing = $this->billing_address( $body['billing_address'] ?? null );
		}

		$items = array();
		foreach ( $merged as $product_id => $quantity ) {
			$items[] = array(
				'product_id' => (string) $product_id,
				'quantity'   => $quantity,
			);
		}

		return array(
			'email'    => $email,
			'items'    => $items,
			'shipping' => $shipping,
			'billing'  => $billing,
		);
	}

	/**
	 * @param mixed $value
	 * @return array<string, string>
	 */
	private function shipping_address( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new Amboss_Agent_Not_Buyable( 'A shipping address is required for physical goods. This order is not agent-buyable without one.' );
		}

		$address = self::address_fields( $value );
		if ( '' === $address['address_1'] || '' === $address['city'] || '' === $address['postcode'] || ! preg_match( '/^[A-Z]{2}$/', $address['country'] ) ) {
			throw new Amboss_Agent_Not_Buyable( 'A shipping address with address_1, city, postcode, and country is required. This order is not agent-buyable without it.' );
		}

		return $address;
	}

	/**
	 * Digital goods: only the country is required, so the store can price tax.
	 *
	 * @param mixed $value
	 * @return array<string, string>
	 */
	private function billing_address( $value ): array {
		$message = 'A billing_address with a two-letter country is required to price tax for this order.';
		if ( ! is_array( $value ) ) {
			throw new Amboss_Agent_Not_Buyable( $message );
		}

		$address = self::address_fields( $value );
		if ( ! preg_match( '/^[A-Z]{2}$/', $address['country'] ) ) {
			throw new Amboss_Agent_Not_Buyable( $message );
		}

		return $address;
	}

	/**
	 * @param array<string, mixed> $value
	 * @return array<string, string>
	 */
	private static function address_fields( array $value ): array {
		$address = array(
			'first_name' => trim( (string) ( $value['first_name'] ?? 'AI' ) ),
			'last_name'  => trim( (string) ( $value['last_name'] ?? 'Agent' ) ),
			'address_1'  => trim( (string) ( $value['address_1'] ?? '' ) ),
			'address_2'  => trim( (string) ( $value['address_2'] ?? '' ) ),
			'city'       => trim( (string) ( $value['city'] ?? '' ) ),
			'state'      => trim( (string) ( $value['state'] ?? '' ) ),
			'postcode'   => trim( (string) ( $value['postcode'] ?? '' ) ),
			'country'    => strtoupper( trim( (string) ( $value['country'] ?? '' ) ) ),
		);
		foreach ( $address as $field ) {
			if ( strlen( $field ) > 200 ) {
				throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
			}
		}

		return $address;
	}

	private static function same( string $left, string $right ): bool {
		return strlen( $left ) === strlen( $right ) && hash_equals( $left, $right );
	}

	private function currency_error(): ?Amboss_Agent_Http {
		$meta     = $this->orders->catalog_meta();
		$currency = (string) ( $meta['currency'] ?? 'USD' );
		if ( '' !== $currency && 'USD' !== $currency ) {
			return $this->error( 422, 'not_agent_buyable', 'Agent checkout requires a USD store.' );
		}

		return null;
	}

	private function assert_ships_to( string $country ): void {
		$meta = $this->orders->catalog_meta();
		if ( ! array_key_exists( 'ships_to', $meta ) || null === $meta['ships_to'] ) {
			return;
		}
		$allowed = array();
		foreach ( (array) $meta['ships_to'] as $code ) {
			$allowed[] = strtoupper( (string) $code );
		}
		if ( ! in_array( $country, $allowed, true ) ) {
			throw new Amboss_Agent_Not_Buyable( 'This store does not ship to that country.' );
		}
	}

	/**
	 * @param array<string, mixed> $product
	 * @param array<string, mixed> $query
	 */
	private function listable( array $product, string $category, array $query ): bool {
		if ( true === ( $product['excluded'] ?? false ) ) {
			return false;
		}
		if ( '' !== $category && ! $this->matches_category( $product, $category ) ) {
			return false;
		}
		if ( $this->wants_out_of_stock( $query ) ) {
			return false;
		}
		try {
			Amboss_Agent_Policy::assert_buyable( $product );
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return false;
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $product
	 */
	private function matches_category( array $product, string $filter ): bool {
		$categories = is_array( $product['categories'] ?? null ) ? $product['categories'] : array();
		foreach ( $categories as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			if ( (string) ( $category['id'] ?? '' ) === $filter || (string) ( $category['slug'] ?? '' ) === $filter ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $query
	 */
	private function wants_out_of_stock( array $query ): bool {
		if ( ! array_key_exists( 'in_stock', $query ) ) {
			return false;
		}

		return in_array( (string) $query['in_stock'], array( '0', 'false', 'no' ), true );
	}

	/**
	 * @param array<string, mixed> $product
	 * @return array<string, mixed>
	 */
	private function public_product( array $product ): array {
		$stock    = $product['stock'] ?? null;
		$in_stock = null === $stock ? (bool) ( $product['purchasable'] ?? true ) : (int) $stock > 0;
		$image    = $product['image'] ?? null;
		$url      = $product['url'] ?? null;
		$description = (string) ( $product['description'] ?? '' );
		if ( strlen( $description ) > 5000 ) {
			$description = substr( $description, 0, 5000 );
		}

		return array(
			'id'              => (string) $product['id'],
			'name'            => (string) $product['name'],
			'price'           => (string) $product['price'],
			'currency'        => (string) $product['currency'],
			'stock'           => $stock,
			'type'            => (string) $product['type'],
			'required_inputs' => Amboss_Agent_Policy::required_inputs( $product ),
			'description'     => $description,
			'sku'             => (string) ( $product['sku'] ?? '' ),
			'url'             => is_string( $url ) && '' !== $url ? $url : null,
			'image'           => is_string( $image ) && '' !== $image ? $image : null,
			'in_stock'        => $in_stock,
			'categories'      => $this->public_categories( $product['categories'] ?? array() ),
			'input_schema'    => Amboss_Agent_Schema::for_product( $product ),
		);
	}

	/**
	 * @param mixed $categories
	 * @return array<int, array{id: string, name: string, slug: string}>
	 */
	private function public_categories( $categories ): array {
		if ( ! is_array( $categories ) ) {
			return array();
		}
		$rows = array();
		foreach ( $categories as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			$rows[] = array(
				'id'   => (string) ( $category['id'] ?? '' ),
				'name' => (string) ( $category['name'] ?? '' ),
				'slug' => (string) ( $category['slug'] ?? '' ),
			);
		}

		return $rows;
	}

	/**
	 * @param array{currency: string, subtotal: string, shipping: string, tax: string, total: string} $priced
	 * @param array<int, array{product_id: string, quantity: int}>                                    $items
	 * @param array<string, string>|null                                                              $address
	 * @return array<string, mixed>
	 */
	private function quote_body( array $priced, array $items, ?array $address, int $now ): array {
		$token = Amboss_Agent_Quote::issue(
			$this->signing_secret,
			array(
				'items'        => $items,
				'address_hash' => Amboss_Agent_Quote::address_hash( $address ),
				'currency'     => $priced['currency'],
				'subtotal'     => $priced['subtotal'],
				'shipping'     => $priced['shipping'],
				'tax'          => $priced['tax'],
				'total'        => $priced['total'],
			),
			$now
		);
		$claims = Amboss_Agent_Quote::verify( $this->signing_secret, $token, $now );

		return array(
			'quote_id'   => $token,
			'currency'   => (string) $priced['currency'],
			'subtotal'   => (string) $priced['subtotal'],
			'shipping'   => (string) $priced['shipping'],
			'tax'        => (string) $priced['tax'],
			'total'      => (string) $priced['total'],
			'expires_at' => gmdate( 'c', (int) $claims['expires_at'] ),
		);
	}

	/**
	 * @param array{email: string, items: array<int, array{product_id: string, quantity: int}>, shipping: array<string, string>|null, billing: array<string, string>|null} $command
	 * @param array{currency: string, subtotal: string, shipping: string, tax: string, total: string}                                                                   $priced
	 */
	private function reject_stale_quote( string $quote_id, array $command, array $priced, int $now ): ?Amboss_Agent_Http {
		$address = $command['shipping'] ?? $command['billing'];
		$fresh   = $this->quote_body( $priced, $command['items'], $address, $now );
		try {
			$claims = Amboss_Agent_Quote::verify( $this->signing_secret, $quote_id, $now );
		} catch ( Amboss_Agent_Quote_Exception $exception ) {
			if ( 'quote_expired' === $exception->getMessage() ) {
				return $this->quote_rejected( 'quote_expired', 'This quote has expired. Use the new quote.', $fresh );
			}

			return $this->error( 409, 'quote_invalid', 'This quote was rejected.' );
		}

		$same_items = Amboss_Agent_Quote::items( $claims['items'] ) === Amboss_Agent_Quote::items( $command['items'] );
		$same_hash  = hash_equals( (string) $claims['address_hash'], Amboss_Agent_Quote::address_hash( $address ) );
		$same_total = (string) $claims['total'] === (string) $priced['total'] && (string) $claims['currency'] === (string) $priced['currency'];
		if ( $same_items && $same_hash && $same_total ) {
			return null;
		}

		return $this->quote_rejected( 'quote_mismatch', 'The total changed. Use the new quote.', $fresh );
	}

	/**
	 * @param array<string, mixed> $quote
	 */
	private function quote_rejected( string $code, string $message, array $quote ): Amboss_Agent_Http {
		return new Amboss_Agent_Http(
			409,
			array(
				'error'   => $code,
				'message' => $message,
				'quote'   => $quote,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function status_body( Amboss_Agent_Order $order ): array {
		$paid = $order->is_paid();
		$body = array(
			'order_id'               => $order->id,
			'status'                 => $order->status,
			'currency'               => $order->currency,
			'total'                  => $order->total,
			'tag'                    => $paid ? 'Paid by AI agent' : '',
			'downloads'              => $paid ? $order->downloads : array(),
			'needs_merchant_review'  => (bool) $order->needs_merchant_review,
			'order_token'            => $this->order_token( $order->id ),
		);
		if ( $order->needs_merchant_review ) {
			$body['message'] = 'Payment received but this order cannot be filled. The merchant has to refund it by hand.';
		}

		return $body;
	}

	private function review_response( Amboss_Agent_Order $order ): Amboss_Agent_Http {
		$order->status                = 'on-hold';
		$order->needs_merchant_review = true;

		return new Amboss_Agent_Http( 200, $this->status_body( $order ) );
	}

	private function order_token( string $order_id ): string {
		return Amboss_Agent_Order_Token::issue( $this->signing_secret, $order_id );
	}

	private function busy(): Amboss_Agent_Http {
		return new Amboss_Agent_Http(
			503,
			array(
				'error'   => 'busy',
				'message' => 'The order is being updated. Retry with the same Authorization header.',
			),
			array( 'Retry-After' => '2' )
		);
	}

	private function record( string $metric ): void {
		if ( ! is_callable( $this->activity ) ) {
			return;
		}
		try {
			call_user_func( $this->activity, $metric );
		} catch ( Throwable $exception ) {
			unset( $exception );
		}
	}

	private function error( int $status, string $code, string $message ): Amboss_Agent_Http {
		return new Amboss_Agent_Http(
			$status,
			array(
				'error'   => $code,
				'message' => $message,
			)
		);
	}
}
