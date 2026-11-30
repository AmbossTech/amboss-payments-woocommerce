<?php
/**
 * Machine checkout that does not touch WooCommerce.
 *
 * Disabled mode answers 404 for every route and does not create orders. A
 * priced order is invoiced for the server total, challenged with L402, and
 * completed when the preimage matches the invoice hash.
 */

defined( 'ABSPATH' ) || exit;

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
		}

		return $inputs;
	}
}

final class Amboss_Agent_Discovery {

	/**
	 * @return array<string, mixed>
	 */
	public static function document( string $catalog_url, string $checkout_url, string $discovery_url ): array {
		return array(
			'protocol'         => 'L402',
			'version'          => 1,
			'payment'          => 'lightning',
			'payer'            => 'any Lightning wallet',
			'catalog'          => $catalog_url,
			'checkout'         => $checkout_url,
			'discovery'        => $discovery_url,
			'www_authenticate' => 'L402 macaroon="<macaroon>", invoice="<bolt11>"',
			'authorization'    => 'Authorization: L402 <macaroon>:<hex-preimage>',
			'scope'            => array(
				'digital and downloadable products',
				'flat rate or free shipping',
			),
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

	public function __construct( Amboss_Agent_Hit_Counter $counter, int $limit = 20, int $window_seconds = 3600 ) {
		$this->counter        = $counter;
		$this->limit          = $limit;
		$this->window_seconds = $window_seconds;
	}

	public function assert_allowed( string $ip, int $now ): void {
		$count = $this->counter->increment( '' === $ip ? 'unknown' : $ip, $this->window_seconds, $now );
		if ( $count > $this->limit ) {
			throw new Amboss_Agent_Rate_Limit_Exception( $this->window_seconds );
		}
	}
}

interface Amboss_Agent_Order_Book {

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function products(): array;

	/**
	 * @return array<string, mixed>|null
	 */
	public function product( string $id ): ?array;

	/**
	 * Price the cart with the store's own totals (tax and shipping included)
	 * and persist a pending order. A client-supplied total is not an argument.
	 *
	 * @param array<int, array{product_id: string, quantity: int}> $items
	 * @param array<string, string>|null                           $shipping_address
	 */
	public function create_pending( string $email, array $items, ?array $shipping_address ): Amboss_Agent_Order;

	public function find( string $id ): ?Amboss_Agent_Order;

	public function save( Amboss_Agent_Order $order ): void;

	public function expire_unpaid( int $now ): int;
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

	/**
	 * @param callable(): int $now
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
		int $invoice_ttl = 900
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
				? $this->catalog()
				: $this->error( 405, 'method_not_allowed', 'Use GET.' );
		}
		if ( 'checkout' === $request->route ) {
			return 'POST' === $request->method
				? $this->checkout( $request )
				: $this->error( 405, 'method_not_allowed', 'Use POST.' );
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
		return new Amboss_Agent_Http(
			200,
			Amboss_Agent_Discovery::document( $this->catalog_url, $this->checkout_url, $this->discovery_url ),
			array( 'Content-Type' => 'application/json' )
		);
	}

	private function catalog(): Amboss_Agent_Http {
		$products = array();
		foreach ( $this->orders->products() as $product ) {
			try {
				Amboss_Agent_Policy::assert_buyable( $product );
			} catch ( Amboss_Agent_Not_Buyable $exception ) {
				continue;
			}
			$products[] = array(
				'id'              => (string) $product['id'],
				'name'            => (string) $product['name'],
				'price'           => (string) $product['price'],
				'currency'        => (string) $product['currency'],
				'stock'           => $product['stock'] ?? null,
				'type'            => (string) $product['type'],
				'required_inputs' => Amboss_Agent_Policy::required_inputs( $product ),
			);
		}

		return new Amboss_Agent_Http(
			200,
			array(
				'discovery' => $this->discovery_url,
				'checkout'  => $this->checkout_url,
				'products'  => $products,
			)
		);
	}

	private function checkout( Amboss_Agent_Request $request ): Amboss_Agent_Http {
		$authorization = $request->header( 'Authorization' );
		if ( '' !== $authorization ) {
			return $this->replay( $authorization );
		}

		if ( '' === $this->signing_secret ) {
			return $this->error( 500, 'misconfigured', 'Agent checkout is not available.' );
		}

		$now = (int) call_user_func( $this->now );
		$this->orders->expire_unpaid( $now );

		try {
			$command = $this->parse_create( $request->body );
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
		}

		try {
			$this->rate_limiter->assert_allowed( $request->ip, $now );
		} catch ( Amboss_Agent_Rate_Limit_Exception $exception ) {
			return new Amboss_Agent_Http(
				429,
				array(
					'error'   => 'rate_limited',
					'message' => 'Too many unpaid orders. Try again later.',
				),
				array( 'Retry-After' => (string) $exception->retry_after )
			);
		}

		try {
			$order = $this->orders->create_pending( $command['email'], $command['items'], $command['shipping'] );
		} catch ( Amboss_Agent_Not_Buyable $exception ) {
			return $this->error( 422, 'not_agent_buyable', $exception->getMessage() );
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
				$presented['preimage'],
				(int) call_user_func( $this->now )
			);
		} catch ( Amboss_L402_Exception $exception ) {
			return $this->error( 401, $exception->getMessage(), 'The L402 token was rejected.' );
		}

		$order = $this->orders->find( $claims['order_id'] );
		if ( null === $order ) {
			return $this->error( 404, 'not_found', 'Order not found.' );
		}
		if ( 'cancelled' === $order->status || 'failed' === $order->status ) {
			return $this->error( 409, 'order_closed', 'This order is no longer payable.' );
		}
		if ( '' === $order->minor_amount || ! self::same( $order->minor_amount, $claims['amount'] ) || $order->currency !== $claims['currency'] ) {
			return $this->error( 409, 'amount_mismatch', 'The token does not match the order total.' );
		}
		if ( '' === $order->payment_hash || ! self::same( $order->payment_hash, $claims['payment_hash'] ) ) {
			return $this->error( 409, 'amount_mismatch', 'The token does not match the invoice.' );
		}

		if ( ! $order->is_paid() ) {
			$order->status = $order->needs_shipping ? 'processing' : 'completed';
			++$order->paid_applications;
		}
		$order->tag = 'Paid by AI agent';
		$this->orders->save( $order );

		$paid = $order->is_paid();
		return new Amboss_Agent_Http(
			200,
			array(
				'order_id'  => $order->id,
				'status'    => $order->status,
				'currency'  => $order->currency,
				'total'     => $order->total,
				'tag'       => $paid ? 'Paid by AI agent' : '',
				'downloads' => $paid ? $order->downloads : array(),
			)
		);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{email: string, items: array<int, array{product_id: string, quantity: int}>, shipping: array<string, string>|null}
	 */
	private function parse_create( array $body ): array {
		$email = trim( (string) ( $body['email'] ?? '' ) );
		if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new Amboss_Agent_Not_Buyable( 'A valid email is required.' );
		}

		$raw_items = $body['items'] ?? null;
		if ( ! is_array( $raw_items ) || array() === $raw_items ) {
			throw new Amboss_Agent_Not_Buyable( 'At least one item is required.' );
		}
		if ( count( $raw_items ) > 20 ) {
			throw new Amboss_Agent_Not_Buyable( "This order isn't agent-buyable yet." );
		}

		$merged         = array();
		$needs_shipping = false;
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
			if ( null === $product ) {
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
		}

		$shipping = null;
		if ( $needs_shipping ) {
			$shipping = $this->shipping_address( $body['shipping_address'] ?? $body['shipping'] ?? null );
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
		if ( '' === $address['address_1'] || '' === $address['city'] || '' === $address['postcode'] || ! preg_match( '/^[A-Z]{2}$/', $address['country'] ) ) {
			throw new Amboss_Agent_Not_Buyable( 'A shipping address with address_1, city, postcode, and country is required. This order is not agent-buyable without it.' );
		}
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
