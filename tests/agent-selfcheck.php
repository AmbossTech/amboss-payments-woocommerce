<?php
/**
 * L402 and agent-checkout checks. Loaded by tests/selfcheck.php.
 */

date_default_timezone_set( 'UTC' );

require_once __DIR__ . '/../includes/class-amboss-l402.php';
require_once __DIR__ . '/../includes/class-amboss-amounts.php';
require_once __DIR__ . '/../includes/class-amboss-agent-api.php';
require_once __DIR__ . '/../includes/class-amboss-agent-activity.php';

function check_same( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new AssertionError( $message . ' expected ' . var_export( $expected, true ) . ' got ' . var_export( $actual, true ) );
	}
}

function expect_l402( callable $fn, string $code = '' ): void {
	try {
		$fn();
	} catch ( Amboss_L402_Exception $error ) {
		if ( '' !== $code ) {
			check_same( $code, $error->getMessage(), 'L402 code' );
		}
		return;
	}
	throw new AssertionError( 'expected an L402 failure' . ( '' !== $code ? " ({$code})" : '' ) );
}

function agent_preimage(): string {
	return bin2hex( str_repeat( "\x11", 32 ) );
}

function agent_hash(): string {
	return hash( 'sha256', str_repeat( "\x11", 32 ) );
}

function test_l402_issue_and_verify(): void {
	$secret = 'agent-signing-secret-generated-once';
	$hash   = agent_hash();
	$issued = Amboss_L402_Token::issue( $secret, '55', '11000000', 'USD', $hash, 1700000900, 'lnbc1testinvoice' );

	assert( 0 === strpos( $issued['header'], 'L402 macaroon="' ) );
	assert( false !== strpos( $issued['header'], 'invoice="lnbc1testinvoice"' ) );

	$parsed = Amboss_L402_Macaroon::verify( $secret, $issued['macaroon'] );
	check_same( 'l402-order-55', $parsed['identifier'], 'identifier' );
	assert( in_array( 'order_id = 55', $parsed['caveats'], true ) );
	assert( in_array( 'amount = 11000000', $parsed['caveats'], true ) );
	assert( in_array( 'expires_at = 1700000900', $parsed['caveats'], true ) );

	$auth   = Amboss_L402_Token::parse_authorization( 'L402 ' . $issued['macaroon'] . ':' . agent_preimage() );
	$claims = Amboss_L402_Token::verify( $secret, $auth['macaroon'], $auth['preimage'] );
	check_same( '55', $claims['order_id'], 'order id' );
	check_same( '11000000', $claims['amount'], 'amount' );
	check_same( $hash, $claims['payment_hash'], 'payment hash' );
}

/**
 * What a token holder can do without the secret: append a caveat and chain
 * the signature with HMAC(old signature, caveat).
 */
function agent_append_caveat( string $macaroon, string $caveat ): string {
	$binary    = base64_decode( $macaroon, true );
	// The signature packet is the last 47 bytes: 4 length + "signature " + 32 + "\n".
	$sig_start = strlen( $binary ) - 47;
	$signature = substr( $binary, $sig_start + 14, 32 );
	$packet    = static function ( string $field, string $data ): string {
		return sprintf( '%04x', 4 + strlen( $field ) + 1 + strlen( $data ) + 1 ) . $field . ' ' . $data . "\n";
	};

	return base64_encode(
		substr( $binary, 0, $sig_start )
		. $packet( 'cid', $caveat )
		. $packet( 'signature', hash_hmac( 'sha256', $caveat, $signature, true ) )
	);
}

function test_appended_caveats_are_rejected(): void {
	$secret = 'agent-signing-secret-generated-once';
	$issued = Amboss_L402_Token::issue( $secret, '55', '11000000', 'USD', agent_hash(), 1700000900, 'lnbc1testinvoice' );

	$extended = agent_append_caveat( $issued['macaroon'], 'expires_at = 99999999999' );
	Amboss_L402_Macaroon::verify( $secret, $extended );
	expect_l402(
		function () use ( $secret, $extended ): void {
			Amboss_L402_Token::verify( $secret, $extended, agent_preimage() );
		},
		'invalid_caveat'
	);

	$unknown = agent_append_caveat( $issued['macaroon'], 'tier = gold' );
	expect_l402(
		function () use ( $secret, $unknown ): void {
			Amboss_L402_Token::verify( $secret, $unknown, agent_preimage() );
		},
		'invalid_caveat'
	);
}

function test_l402_rejects_bad_signature_and_wrong_key(): void {
	$secret = 'agent-signing-secret-generated-once';
	$issued = Amboss_L402_Token::issue( $secret, '55', '11000000', 'USD', agent_hash(), 1700000900, 'lnbc1testinvoice' );
	$tampered = substr( $issued['macaroon'], 0, -2 ) . 'aa';

	expect_l402(
		function () use ( $secret, $tampered ): void {
			Amboss_L402_Macaroon::verify( $secret, $tampered );
		}
	);
	expect_l402(
		function () use ( $issued ): void {
			Amboss_L402_Macaroon::verify( 'other-secret', $issued['macaroon'] );
		},
		'bad_signature'
	);
}

function test_preimage_must_hash_to_the_invoice_payment_hash(): void {
	// SHA-256 of 32 zero bytes.
	$zeros = str_repeat( '00', 32 );
	check_same( '66687aadf862bd776c8fc18b8e9f8e20089714856ee233b3902a591d0d5f2925', hash( 'sha256', str_repeat( "\0", 32 ) ), 'sha256 vector' );
	assert( true === Amboss_L402_Preimage::matches( $zeros, '66687aadf862bd776c8fc18b8e9f8e20089714856ee233b3902a591d0d5f2925' ) );

	assert( true === Amboss_L402_Preimage::matches( agent_preimage(), agent_hash() ) );
	assert( false === Amboss_L402_Preimage::matches( str_repeat( '00', 32 ), agent_hash() ) );
	assert( false === Amboss_L402_Preimage::matches( 'abcd', agent_hash() ) );
	assert( false === Amboss_L402_Preimage::matches( agent_preimage(), str_repeat( 'cd', 32 ) ) );

	$issued = Amboss_L402_Token::issue( 'agent-signing-secret-generated-once', '9', '500', 'USD', agent_hash(), 1700000900, 'lnbc1testinvoice' );
	expect_l402(
		function () use ( $issued ): void {
			Amboss_L402_Token::verify( 'agent-signing-secret-generated-once', $issued['macaroon'], str_repeat( '02', 32 ) );
		},
		'preimage_mismatch'
	);
}

function test_authorization_requires_the_l402_scheme(): void {
	expect_l402(
		function (): void {
			Amboss_L402_Token::parse_authorization( 'Bearer abc' );
		},
		'invalid_authorization'
	);
}

function test_amounts_and_idempotency_key(): void {
	check_same( '11000000', Amboss_Amounts::to_minor_units( '11.00', 6 ), '11.00 at precision 6' );
	check_same( '1100', Amboss_Amounts::to_minor_units( '11.00', 2 ), '11.00 at precision 2' );
	check_same( '9900000', Amboss_Amounts::to_minor_units( '9.90', 6 ), '9.90 at precision 6' );
	// The vectors of the gateway helper this replaced, which the human checkout uses.
	check_same( '38990000', Amboss_Amounts::to_minor_units( '38.99', 6 ), '38.99 at precision 6' );
	check_same( '10', Amboss_Amounts::to_minor_units( '0.10', 2 ), '0.10 at precision 2' );
	check_same( '123', Amboss_Amounts::to_minor_units( '1.230', 2 ), 'trailing zero' );
	check_same( '5', Amboss_Amounts::to_minor_units( '5', 0 ), 'precision 0' );
	foreach ( array( array( '1.234', 2 ), array( '0.00', 2 ), array( '-1.00', 2 ), array( '1e3', 2 ) ) as $bad ) {
		try {
			Amboss_Amounts::to_minor_units( $bad[0], $bad[1] );
		} catch ( InvalidArgumentException $error ) {
			continue;
		}
		throw new AssertionError( 'expected a failure for ' . $bad[0] );
	}

	$key = Amboss_Idempotency::for_order( '55', 'wc_order_55', 1 );
	check_same( $key, Amboss_Idempotency::for_order( 55, 'wc_order_55', 1 ), 'stable key' );
	assert( 0 === strpos( $key, 'wc-55-' ) );
	assert( false !== strpos( $key, '-a1' ) );
}

/**
 * Stand-in for WooCommerce totals: price × quantity, flat shipping, then tax.
 * A client-supplied total is not an input.
 */
final class Amboss_Agent_Memory_Orders implements Amboss_Agent_Order_Book {

	/** @var int */
	public $creates = 0;

	/** @var array<string, string>|null */
	public $last_billing = null;

	/** @var bool */
	public $busy = false;

	/** @var array<string, Amboss_Agent_Order> */
	private $orders = array();

	/** @var int */
	private $sequence = 1000;

	/** @var int */
	private $tax_basis_points;

	/** @var array<string, mixed> */
	public $meta = array(
		'currency'           => 'USD',
		'ships_to'           => null,
		'categories'         => array(),
		'list_in_directory'  => false,
	);

	/** @var array<string, array<string, mixed>> */
	private $products;

	public function __construct( int $tax_basis_points = 1000 ) {
		$this->tax_basis_points = $tax_basis_points;
		$this->products         = array(
			'1' => $this->make_product( '1', 'Field notes', '10.00', false, null, 'simple', array(), array(
				array(
					'product_id' => '1',
					'name'       => 'Field notes',
					'url'        => 'https://shop.example/download/1',
				),
			) ),
			'2' => $this->make_product( '2', 'Poster', '5.00', true, 4, 'simple', array( 'flat_rate' ), array(), 400 ),
			'3' => $this->make_product( '3', 'Shirt', '20.00', true, 2, 'variable', array( 'flat_rate' ) ),
			'4' => $this->make_product( '4', 'Live-rate mug', '8.00', true, null, 'simple', array( 'table_rate' ) ),
		);
	}

	public function add_product( array $product ): void {
		$this->products[ (string) $product['id'] ] = $product + $this->make_product( (string) $product['id'], 'Extra', '1.00', false, null, 'simple', array() );
	}

	public function products( int $page, int $per_page ): array {
		$all = array_values( $this->products );
		return array(
			'products'    => array_slice( $all, ( $page - 1 ) * $per_page, $per_page ),
			'total_pages' => max( 1, (int) ceil( count( $all ) / $per_page ) ),
		);
	}

	public function product( string $id ): ?array {
		return $this->products[ $id ] ?? null;
	}

	public function price( array $items, ?array $shipping_address, ?array $billing_address = null ): array {
		unset( $billing_address );
		$totals = $this->priced_cents( $items, $shipping_address );

		return array(
			'currency' => 'USD',
			'subtotal' => $this->format_cents( $totals['subtotal'] ),
			'shipping' => $this->format_cents( $totals['shipping'] ),
			'tax'      => $this->format_cents( $totals['tax'] ),
			'total'    => $this->format_cents( $totals['total'] ),
		);
	}

	public function create_pending( string $email, array $items, ?array $shipping_address, ?array $billing_address = null ): Amboss_Agent_Order {
		$this->last_billing = $billing_address;
		$totals             = $this->priced_cents( $items, $shipping_address );
		++$this->sequence;
		$order = new Amboss_Agent_Order(
			(string) $this->sequence,
			'wc_order_' . $this->sequence,
			'pending',
			'USD',
			$this->format_cents( $totals['total'] ),
			$totals['needs_shipping'],
			$email,
			$totals['downloads']
		);
		foreach ( $items as $item ) {
			$order->items[] = array(
				'product_id' => (string) $item['product_id'],
				'quantity'   => (int) $item['quantity'],
			);
		}
		$order->subtotal = $this->format_cents( $totals['subtotal'] );
		$order->shipping = $this->format_cents( $totals['shipping'] );
		$order->tax      = $this->format_cents( $totals['tax'] );
		$this->orders[ $order->id ] = $order;
		++$this->creates;

		return $order;
	}

	public function can_fulfill( Amboss_Agent_Order $order ): bool {
		if ( ! in_array( $order->status, array( 'cancelled', 'failed' ), true ) ) {
			return true;
		}
		foreach ( $order->items as $item ) {
			$product = $this->product( (string) $item['product_id'] );
			if ( null === $product ) {
				return false;
			}
			$stock = $product['stock'] ?? null;
			if ( null !== $stock && (int) $stock < (int) $item['quantity'] ) {
				return false;
			}
			if ( false === ( $product['in_stock'] ?? true ) ) {
				return false;
			}
		}

		return true;
	}

	public function catalog_meta(): array {
		return $this->meta;
	}

	public function set_price( string $id, string $price ): void {
		if ( isset( $this->products[ $id ] ) ) {
			$this->products[ $id ]['price'] = $price;
		}
	}

	public function set_stock( string $id, ?int $stock ): void {
		if ( isset( $this->products[ $id ] ) ) {
			$this->products[ $id ]['stock'] = $stock;
		}
	}

	public function find( string $id ): ?Amboss_Agent_Order {
		return $this->orders[ $id ] ?? null;
	}

	public function save( Amboss_Agent_Order $order ): void {
		if ( $this->busy && $order->is_paid() ) {
			throw new Amboss_Agent_Busy( 'Order is locked.' );
		}
		$this->orders[ $order->id ] = $order;
	}

	public function expire_unpaid( int $now ): int {
		$expired = 0;
		foreach ( $this->orders as $order ) {
			if ( 'pending' === $order->status && $order->expires_at > 0 && $order->expires_at <= $now ) {
				$order->status = 'cancelled';
				++$expired;
			}
		}

		return $expired;
	}

	/**
	 * @param string[]                                                                 $shipping_methods
	 * @param array<int, array{product_id: string, name: string, url: string}>       $downloads
	 * @return array<string, mixed>
	 */
	private function make_product(
		string $id,
		string $name,
		string $price,
		bool $needs_shipping,
		?int $stock,
		string $type,
		array $shipping_methods,
		array $downloads = array(),
		int $shipping_cents = 0
	): array {
		return array(
			'id'               => $id,
			'name'             => $name,
			'price'            => $price,
			'currency'         => 'USD',
			'stock'            => $stock,
			'type'             => $type,
			'purchasable'      => true,
			'needs_shipping'   => $needs_shipping,
			'shipping_methods' => $shipping_methods,
			'downloads'        => $downloads,
			'shipping_cents'   => $shipping_cents,
		);
	}

	/**
	 * @param array<int, array{product_id: string, quantity: int}> $items
	 * @param array<string, string>|null                           $shipping_address
	 * @return array{subtotal: int, shipping: int, tax: int, total: int, needs_shipping: bool, downloads: array<int, array<string, string>>}
	 */
	private function priced_cents( array $items, ?array $shipping_address ): array {
		$subtotal       = 0;
		$shipping       = 0;
		$needs_shipping = false;
		$downloads      = array();
		foreach ( $items as $item ) {
			$product = $this->product( $item['product_id'] );
			if ( null === $product ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			$subtotal += $this->cents( (string) $product['price'] ) * $item['quantity'];
			if ( true === ( $product['needs_shipping'] ?? false ) ) {
				$needs_shipping = true;
				$shipping      += (int) ( $product['shipping_cents'] ?? 0 );
			}
			foreach ( $product['downloads'] ?? array() as $download ) {
				$downloads[] = $download;
			}
		}
		if ( $needs_shipping && null === $shipping_address ) {
			throw new Amboss_Agent_Not_Buyable( 'A shipping address is required for physical goods.' );
		}

		$taxable = $subtotal + $shipping;
		$tax     = intdiv( $taxable * $this->tax_basis_points, 10000 );

		return array(
			'subtotal'       => $subtotal,
			'shipping'       => $shipping,
			'tax'            => $tax,
			'total'          => $taxable + $tax,
			'needs_shipping' => $needs_shipping,
			'downloads'      => $downloads,
		);
	}

	private function cents( string $decimal ): int {
		return (int) Amboss_Amounts::to_minor_units( $decimal, 2 );
	}

	private function format_cents( int $cents ): string {
		return sprintf( '%d.%02d', intdiv( $cents, 100 ), $cents % 100 );
	}
}

final class Amboss_Agent_Recording_Issuer implements Amboss_Agent_Invoice_Issuer {

	/** @var array<int, array{display_amount: string, idempotency_key: string, metadata: array<string, scalar|null>}> */
	public $calls = array();

	/** @var int */
	private $precision;

	/** @var string */
	private $hash;

	public function __construct( int $precision, string $hash ) {
		$this->precision = $precision;
		$this->hash      = $hash;
	}

	public function issue(
		string $display_amount,
		string $idempotency_key,
		array $metadata,
		string $description,
		int $expires_in_seconds
	): array {
		$this->calls[] = array(
			'display_amount'  => $display_amount,
			'idempotency_key' => $idempotency_key,
			'metadata'        => $metadata,
			'description'     => $description,
		);

		return array(
			'id'              => 'tx_test',
			'payment_request' => 'lnbc1testinvoice',
			'payment_hash'    => $this->hash,
			'minor_amount'    => Amboss_Amounts::to_minor_units( $display_amount, $this->precision ),
			'precision'       => $this->precision,
			'symbol'          => 'USDT',
			'expires_at'      => gmdate( 'c', 1700000000 + $expires_in_seconds ),
		);
	}
}

function agent_api( Amboss_Agent_Memory_Orders $orders, ?Amboss_Agent_Recording_Issuer $issuer = null, bool $enabled = true ): Amboss_Agent_Api {
	return new Amboss_Agent_Api(
		$enabled,
		'generated-agent-secret',
		$orders,
		$issuer ? $issuer : new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 20, 3600 ),
		static function (): int {
			return 1700000000;
		}
	);
}

/**
 * @return array<string, string>
 */
function agent_address(): array {
	return array(
		'address_1' => '1 Market St',
		'city'      => 'San Francisco',
		'state'     => 'CA',
		'postcode'  => '94105',
		'country'   => 'US',
	);
}

function agent_digital_checkout( string $ip = '203.0.113.9' ): Amboss_Agent_Request {
	return new Amboss_Agent_Request(
		'POST',
		'checkout',
		array(
			'items' => array(
				array(
					'product_id' => '1',
					'quantity'   => 1,
				),
			),
			'email' => 'buyer@example.com',
		),
		array(),
		$ip
	);
}

function test_checkbox_off_is_404_and_creates_nothing(): void {
	assert( false === Amboss_Agent_Settings::enabled( array() ) );
	assert( false === Amboss_Agent_Settings::enabled( array( 'agent_payable' => 'no' ) ) );
	assert( true === Amboss_Agent_Settings::enabled( array( 'agent_payable' => 'yes' ) ) );
	check_same( 'agent_payable', Amboss_Agent_Settings::OPTION, 'settings key' );

	$gateway = file_get_contents( __DIR__ . '/../includes/class-amboss-gateway.php' );
	assert( is_string( $gateway ) );
	assert( false !== strpos( $gateway, "__( 'Let AI agents buy from this store', 'amboss-payments' )" ) );
	assert( false !== strpos( $gateway, "Amboss_Agent_Settings::OPTION" ) );

	$orders = new Amboss_Agent_Memory_Orders();
	$api    = agent_api( $orders, null, false );
	foreach ( array( 'catalog', 'checkout', 'discovery', 'product', 'quote', 'order' ) as $route ) {
		$method = in_array( $route, array( 'catalog', 'discovery', 'product', 'order' ), true ) ? 'GET' : 'POST';
		$result = $api->handle(
			new Amboss_Agent_Request(
				$method,
				$route,
				array(
					'items' => array(
						array(
							'product_id' => '1',
							'quantity'   => 1,
						),
					),
					'email' => 'buyer@example.com',
				)
			)
		);
		check_same( 404, $result->status, $route );
	}
	check_same( 0, $orders->creates, 'creates while off' );
}

function test_catalog_lists_buyable_products(): void {
	$result = agent_api( new Amboss_Agent_Memory_Orders() )->handle( new Amboss_Agent_Request( 'GET', 'catalog' ) );
	check_same( 200, $result->status, 'catalog status' );
	$ids = array_column( $result->body['products'], 'id' );
	check_same( array( '1', '2' ), $ids, 'catalog ids' );
	$by_id = array();
	foreach ( $result->body['products'] as $product ) {
		$by_id[ $product['id'] ] = $product;
	}
	check_same( array( 'email' ), $by_id['1']['required_inputs'], 'digital inputs' );
	check_same( array( 'email', 'shipping_address' ), $by_id['2']['required_inputs'], 'physical inputs' );
	check_same( 'Field notes', $by_id['1']['name'], 'name' );
	check_same( '10.00', $by_id['1']['price'], 'price' );
	check_same( 'USD', $by_id['1']['currency'], 'currency' );
	check_same( null, $by_id['1']['stock'], 'stock' );
	check_same( 'simple', $by_id['1']['type'], 'type' );
	check_same( 4, $by_id['2']['stock'], 'poster stock' );
	assert( false !== strpos( (string) $result->body['discovery'], '/.well-known/amboss-agent' ) );
}

function test_checkout_invoices_server_total_and_replay_is_idempotent(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$issuer = new Amboss_Agent_Recording_Issuer( 6, agent_hash() );
	$api    = agent_api( $orders, $issuer );

	$challenge = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
				'email' => 'buyer@example.com',
				'total' => '0.01',
			)
		)
	);

	check_same( 402, $challenge->status, 'challenge status' );
	check_same( '11.00', $challenge->body['total'], 'server total' );
	check_same( '11000000', $challenge->body['minor_amount'], 'minor amount' );
	check_same( Amboss_Amounts::to_minor_units( '11.00', 6 ), $challenge->body['minor_amount'], 'minor matches amount helper' );
	assert( 0 === strpos( $challenge->headers['WWW-Authenticate'], 'L402 macaroon="' ) );
	assert( false !== strpos( $challenge->headers['WWW-Authenticate'], 'invoice="lnbc1testinvoice"' ) );
	check_same(
		Amboss_Idempotency::for_order( $challenge->body['order_id'], 'wc_order_' . $challenge->body['order_id'], 1 ),
		$issuer->calls[0]['idempotency_key'],
		'idempotency key'
	);
	check_same( '11.00', $issuer->calls[0]['display_amount'], 'invoiced total' );

	$authorization = 'L402 ' . $challenge->body['macaroon'] . ':' . agent_preimage();
	$paid          = $api->handle( new Amboss_Agent_Request( 'POST', 'checkout', array(), array( 'Authorization' => $authorization ) ) );
	$again         = $api->handle( new Amboss_Agent_Request( 'POST', 'checkout', array(), array( 'Authorization' => $authorization ) ) );

	check_same( 200, $paid->status, 'paid status' );
	check_same( 200, $again->status, 'replay status' );
	check_same( $challenge->body['order_id'], $paid->body['order_id'], 'order id' );
	check_same( 'completed', $paid->body['status'], 'completed' );
	check_same( 'Paid by AI agent', $paid->body['tag'], 'tag' );
	check_same( $paid->body, $again->body, 'idempotent body' );
	check_same( 'https://shop.example/download/1', $paid->body['downloads'][0]['url'], 'download' );
	$stored = $orders->find( $paid->body['order_id'] );
	assert( null !== $stored );
	check_same( 1, $stored->paid_applications, 'paid once' );
	check_same( 1, $orders->creates, 'one order' );
	check_same( 1, count( $issuer->calls ), 'one invoice' );
}

function test_wrong_preimage_does_not_mark_the_order_paid(): void {
	$orders    = new Amboss_Agent_Memory_Orders();
	$api       = agent_api( $orders, new Amboss_Agent_Recording_Issuer( 6, agent_hash() ) );
	$challenge = $api->handle( agent_digital_checkout() );
	$bad       = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(),
			array( 'Authorization' => 'L402 ' . $challenge->body['macaroon'] . ':' . str_repeat( '02', 32 ) )
		)
	);

	check_same( 401, $bad->status, 'bad preimage status' );
	check_same( 'preimage_mismatch', $bad->body['error'], 'bad preimage code' );
	$stored = $orders->find( $challenge->body['order_id'] );
	assert( null !== $stored );
	check_same( 'pending', $stored->status, 'still pending' );
	check_same( 0, $stored->paid_applications, 'not paid' );
}

function test_unsupported_products_are_not_agent_buyable(): void {
	$api = agent_api( new Amboss_Agent_Memory_Orders() );

	$variable = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items' => array(
					array(
						'product_id' => '3',
						'quantity'   => 1,
					),
				),
				'email' => 'buyer@example.com',
			)
		)
	);
	$table_rate = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items'            => array(
					array(
						'product_id' => '4',
						'quantity'   => 1,
					),
				),
				'email'            => 'buyer@example.com',
				'shipping_address' => agent_address(),
			)
		)
	);
	$no_address = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items' => array(
					array(
						'product_id' => '2',
						'quantity'   => 1,
					),
				),
				'email' => 'buyer@example.com',
			)
		)
	);

	check_same( 422, $variable->status, 'variable' );
	assert( false !== strpos( $variable->body['message'], "isn't agent-buyable yet" ) );
	check_same( 422, $table_rate->status, 'table rate' );
	assert( false !== strpos( $table_rate->body['message'], "isn't agent-buyable yet" ) );
	check_same( 422, $no_address->status, 'no address' );
	assert( false !== strpos( strtolower( $no_address->body['message'] ), 'shipping address' ) );
}

function test_physical_flat_rate_uses_the_server_total(): void {
	$issuer = new Amboss_Agent_Recording_Issuer( 6, agent_hash() );
	$api    = agent_api( new Amboss_Agent_Memory_Orders(), $issuer );
	$challenge = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items'            => array(
					array(
						'product_id' => '2',
						'quantity'   => 1,
					),
				),
				'email'            => 'buyer@example.com',
				'shipping_address' => agent_address(),
			)
		)
	);

	check_same( 402, $challenge->status, 'physical challenge' );
	// 5.00 + 4.00 shipping = 9.00, plus 10% tax = 9.90.
	check_same( '9.90', $challenge->body['total'], 'physical total' );
	check_same( Amboss_Amounts::to_minor_units( '9.90', 6 ), $challenge->body['minor_amount'], 'physical minor' );

	$paid = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(),
			array( 'Authorization' => 'L402 ' . $challenge->body['macaroon'] . ':' . agent_preimage() )
		)
	);
	check_same( 'processing', $paid->body['status'], 'physical status' );
	check_same( 'Paid by AI agent', $paid->body['tag'], 'physical tag' );
}

function agent_replay( Amboss_Agent_Api $api, string $macaroon ): Amboss_Agent_Http {
	return $api->handle( new Amboss_Agent_Request( 'POST', 'checkout', array(), array( 'Authorization' => 'L402 ' . $macaroon . ':' . agent_preimage() ) ) );
}

function test_rate_limit_and_expiry(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$clock  = new class() {
		/** @var int */
		public $now = 1700000000;
	};
	$api = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		$orders,
		new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 2, 3600 ),
		static function () use ( $clock ): int {
			return $clock->now;
		}
	);

	$first = $api->handle( agent_digital_checkout( '203.0.113.8' ) );
	check_same( 402, $first->status, 'first order' );
	check_same( 402, $api->handle( agent_digital_checkout( '203.0.113.8' ) )->status, 'second order' );
	$limited = $api->handle( agent_digital_checkout( '203.0.113.8' ) );
	check_same( 429, $limited->status, 'rate limit' );
	check_same( 2, $orders->creates, 'stopped at the limit' );

	$clock->now += 1000;
	check_same( 2, $api->expire_unpaid(), 'expired orders' );
	$stored = $orders->find( $first->body['order_id'] );
	assert( null !== $stored );
	check_same( 'cancelled', $stored->status, 'cancelled' );
}

function test_store_wide_rate_limit(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$api    = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		$orders,
		new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 5, 3600, 3 ),
		static function (): int {
			return 1700000000;
		}
	);

	foreach ( array( '203.0.113.1', '203.0.113.2', '203.0.113.3' ) as $ip ) {
		check_same( 402, $api->handle( agent_digital_checkout( $ip ) )->status, 'under the store limit ' . $ip );
	}
	check_same( 429, $api->handle( agent_digital_checkout( '203.0.113.4' ) )->status, 'new IP over the store limit' );
	check_same( 3, $orders->creates, 'store limit' );
}

function test_paid_replay_after_expiry_and_sweep_completes_the_order(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$clock  = new class() {
		/** @var int */
		public $now = 1700000000;
	};
	$api = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		$orders,
		new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 20, 3600 ),
		static function () use ( $clock ): int {
			return $clock->now;
		}
	);

	// Paid just before expiry; the agent replays after expiry, and after the
	// sweep cancelled the order because no webhook arrived yet.
	$challenge = $api->handle( agent_digital_checkout() );
	$clock->now += 2000;
	check_same( 1, $api->expire_unpaid(), 'swept' );

	$paid = agent_replay( $api, $challenge->body['macaroon'] );
	check_same( 200, $paid->status, 'late replay status' );
	check_same( 'completed', $paid->body['status'], 'late replay completes' );
	check_same( 'https://shop.example/download/1', $paid->body['downloads'][0]['url'], 'late replay download' );
}

function test_refunded_order_is_not_completed_again(): void {
	$orders    = new Amboss_Agent_Memory_Orders();
	$api       = agent_api( $orders );
	$challenge = $api->handle( agent_digital_checkout() );
	$stored    = $orders->find( $challenge->body['order_id'] );
	assert( null !== $stored );
	$stored->status = 'refunded';

	$replay = agent_replay( $api, $challenge->body['macaroon'] );
	check_same( 409, $replay->status, 'refunded replay' );
	check_same( 'refunded', $stored->status, 'still refunded' );
}

function test_busy_order_asks_the_agent_to_retry(): void {
	$orders       = new Amboss_Agent_Memory_Orders();
	$api          = agent_api( $orders );
	$challenge    = $api->handle( agent_digital_checkout() );
	$orders->busy = true;

	$busy = agent_replay( $api, $challenge->body['macaroon'] );
	check_same( 503, $busy->status, 'busy status' );
	check_same( '2', $busy->headers['Retry-After'], 'retry after' );

	$orders->busy = false;
	check_same( 200, agent_replay( $api, $challenge->body['macaroon'] )->status, 'retry succeeds' );
}

function test_digital_goods_take_a_billing_address_for_tax(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$orders->add_product(
		array(
			'id'                => '5',
			'name'              => 'Taxed ebook',
			'price'             => '4.00',
			'needs_tax_address' => true,
		)
	);
	$api = agent_api( $orders );

	$catalog = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog' ) );
	$inputs  = array();
	foreach ( $catalog->body['products'] as $product ) {
		$inputs[ $product['id'] ] = $product['required_inputs'];
	}
	check_same( array( 'email', 'billing_address' ), $inputs['5'], 'taxed digital inputs' );
	check_same( array( 'email' ), $inputs['1'], 'untaxed digital inputs' );

	$items   = array(
		array(
			'product_id' => '5',
			'quantity'   => 1,
		),
	);
	$missing = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items' => $items,
				'email' => 'buyer@example.com',
			)
		)
	);
	check_same( 422, $missing->status, 'billing address required' );

	$ok = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items'           => $items,
				'email'           => 'buyer@example.com',
				'billing_address' => array( 'country' => 'de' ),
			)
		)
	);
	check_same( 402, $ok->status, 'country is enough' );
	check_same( 'DE', $orders->last_billing['country'], 'country passed on' );

	$optional = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'items'           => array(
					array(
						'product_id' => '1',
						'quantity'   => 1,
					),
				),
				'email'           => 'buyer@example.com',
				'billing_address' => array( 'country' => 'Germany' ),
			)
		)
	);
	check_same( 422, $optional->status, 'a given billing address is validated' );
}

function test_catalog_pages(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$api    = agent_api( $orders );

	$first = $api->handle(
		new Amboss_Agent_Request(
			'GET',
			'catalog',
			array(
				'page'     => '1',
				'per_page' => '2',
			)
		)
	);
	check_same( 1, $first->body['page'], 'page 1' );
	check_same( 2, $first->body['total_pages'], 'total pages' );
	check_same( 'https://shop.example/wp-json/amboss-agent/v1/catalog?page=2&per_page=2', $first->body['next'], 'next link' );
	check_same( array( '1', '2' ), array_column( $first->body['products'], 'id' ), 'page 1 ids' );

	$second = $api->handle(
		new Amboss_Agent_Request(
			'GET',
			'catalog',
			array(
				'page'     => 2,
				'per_page' => 2,
			)
		)
	);
	check_same( null, $second->body['next'], 'last page' );
	check_same( array(), $second->body['products'], 'page 2 has only unsupported products' );

	$clamped = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog', array( 'per_page' => '5000' ) ) );
	check_same( 1, $clamped->body['total_pages'], 'per_page capped at 100' );
}

function test_catalog_adds_schema_without_dropping_required_inputs(): void {
	$api    = agent_api( new Amboss_Agent_Memory_Orders() );
	$result = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog' ) );
	$by_id  = array();
	foreach ( $result->body['products'] as $product ) {
		$by_id[ $product['id'] ] = $product;
	}

	check_same( array( 'email' ), $by_id['1']['required_inputs'], 'digital inputs stay' );
	check_same( array( 'email', 'items' ), $by_id['1']['input_schema']['required'], 'digital schema' );
	assert( ! in_array( 'shipping_address', $by_id['1']['input_schema']['required'], true ) );
	check_same( array( 'email', 'items', 'shipping_address' ), $by_id['2']['input_schema']['required'], 'physical schema' );
	check_same( 4, $by_id['2']['input_schema']['properties']['items']['items']['properties']['quantity']['maximum'], 'quantity max is stock' );
	check_same( '2', $by_id['2']['input_schema']['properties']['items']['items']['properties']['product_id']['const'], 'schema product id' );
	assert( false !== strpos( (string) $result->body['quote'], '/quote' ) );

	$detail = $api->handle( new Amboss_Agent_Request( 'GET', 'product', array( 'id' => '1' ) ) );
	check_same( 200, $detail->status, 'product detail' );
	check_same( 'Field notes', $detail->body['name'], 'detail name' );
	check_same( array( 'email' ), $detail->body['required_inputs'], 'detail inputs' );
	assert( isset( $detail->body['input_schema'] ) );
	check_same( 404, $api->handle( new Amboss_Agent_Request( 'GET', 'product', array( 'id' => '3' ) ) )->status, 'variable hidden' );
	check_same( 404, $api->handle( new Amboss_Agent_Request( 'GET', 'product', array( 'id' => '99' ) ) )->status, 'missing product' );
}

function test_nothing_listed_when_excluded_or_filtered_out(): void {
	assert( false === Amboss_Agent_Catalog::visible( array( 1 ), array(), false ) );
	assert( false === Amboss_Agent_Catalog::visible( array( 1 ), array( 2 ), false ) );
	assert( true === Amboss_Agent_Catalog::visible( array( 1 ), array( 1 ), false ) );
	assert( false === Amboss_Agent_Catalog::visible( array( 1 ), array( 1 ), true ) );
	assert( false === Amboss_Agent_Catalog::visible( array(), array(), true ) );

	$orders = new Amboss_Agent_Memory_Orders();
	$orders->add_product(
		array(
			'id'         => '8',
			'name'       => 'Hidden notes',
			'price'      => '3.00',
			'excluded'   => true,
			'categories' => array(
				array(
					'id'   => '12',
					'name' => 'Notes',
					'slug' => 'notes',
				),
			),
		)
	);
	$orders->add_product(
		array(
			'id'         => '9',
			'name'       => 'Listed mug',
			'price'      => '3.00',
			'needs_shipping' => false,
			'categories' => array(
				array(
					'id'   => '12',
					'name' => 'Notes',
					'slug' => 'notes',
				),
			),
		)
	);
	$api      = agent_api( $orders );
	$catalog  = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog' ) );
	$ids      = array_column( $catalog->body['products'], 'id' );
	assert( ! in_array( '8', $ids, true ) );
	assert( in_array( '9', $ids, true ) );
	check_same( 404, $api->handle( new Amboss_Agent_Request( 'GET', 'product', array( 'id' => '8' ) ) )->status, 'excluded detail' );

	$filtered = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog', array( 'category' => 'notes' ) ) );
	check_same( array( '9' ), array_column( $filtered->body['products'], 'id' ), 'category filter' );
	$by_slug  = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog', array( 'category' => '12' ) ) );
	check_same( array( '9' ), array_column( $by_slug->body['products'], 'id' ), 'category id filter' );
	$none     = $api->handle( new Amboss_Agent_Request( 'GET', 'catalog', array( 'in_stock' => '0' ) ) );
	check_same( array(), $none->body['products'], 'out of stock never listed' );

	$hidden = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'email' => 'buyer@example.com',
				'items' => array(
					array(
						'product_id' => '8',
						'quantity'   => 1,
					),
				),
			)
		)
	);
	check_same( 422, $hidden->status, 'excluded cannot be bought' );
	check_same( 0, $orders->creates, 'exclude creates nothing' );
}

function test_quote_is_stateless_and_checkout_rechecks_it(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$issuer = new Amboss_Agent_Recording_Issuer( 6, agent_hash() );
	$api    = agent_api( $orders, $issuer );
	$body   = array(
		'items'            => array(
			array(
				'product_id' => '2',
				'quantity'   => 1,
			),
		),
		'shipping_address' => agent_address(),
	);
	$quote  = $api->handle( new Amboss_Agent_Request( 'POST', 'quote', $body ) );

	check_same( 200, $quote->status, 'quote status' );
	check_same( '5.00', $quote->body['subtotal'], 'quote subtotal' );
	check_same( '4.00', $quote->body['shipping'], 'quote shipping' );
	check_same( '0.90', $quote->body['tax'], 'quote tax' );
	check_same( '9.90', $quote->body['total'], 'quote total' );
	check_same( 1700000600, strtotime( (string) $quote->body['expires_at'] ), 'quote lasts 10 minutes' );
	check_same( 0, $orders->creates, 'quote creates no order' );
	check_same( 0, count( $issuer->calls ), 'quote creates no invoice' );
	assert( false === strpos( (string) $quote->body['quote_id'], '1 Market St' ) );
	assert( false === strpos( (string) $quote->body['quote_id'], 'buyer@example.com' ) );

	$paid_setup = $body;
	$paid_setup['email']    = 'buyer@example.com';
	$paid_setup['quote_id'] = $quote->body['quote_id'];
	$challenge              = $api->handle( new Amboss_Agent_Request( 'POST', 'checkout', $paid_setup ) );
	check_same( 402, $challenge->status, 'quoted checkout' );
	check_same( '9.90', $challenge->body['total'], 'quoted total' );
	check_same( 1, $orders->creates, 'one order from the quote' );

	$orders->set_price( '2', '8.00' );
	$moved = $api->handle( new Amboss_Agent_Request( 'POST', 'checkout', $paid_setup ) );
	check_same( 409, $moved->status, 'moved quote' );
	check_same( 'quote_mismatch', $moved->body['error'], 'moved code' );
	assert( isset( $moved->body['quote']['quote_id'] ) );
	assert( '9.90' !== $moved->body['quote']['total'] );
	check_same( 1, $orders->creates, 'mismatch creates no order' );

	$clock = new class() {
		/** @var int */
		public $now = 1700000000;
	};
	$timed = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		$orders,
		$issuer,
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 20, 3600 ),
		static function () use ( $clock ): int {
			return $clock->now;
		}
	);
	$fresh = $timed->handle( new Amboss_Agent_Request( 'POST', 'quote', $body ) );
	check_same( 200, $fresh->status, 'fresh quote' );
	$clock->now += 600;
	$stale_body              = $paid_setup;
	$stale_body['quote_id']  = $fresh->body['quote_id'];
	$stale                   = $timed->handle( new Amboss_Agent_Request( 'POST', 'checkout', $stale_body ) );
	check_same( 409, $stale->status, 'stale quote' );
	check_same( 'quote_expired', $stale->body['error'], 'stale code' );
	assert( isset( $stale->body['quote']['quote_id'] ) );
	check_same( 1, $orders->creates, 'stale quote creates no order' );
}

function test_order_status_uses_a_token_and_hides_the_buyer(): void {
	$orders    = new Amboss_Agent_Memory_Orders();
	$api       = agent_api( $orders );
	$challenge = $api->handle( agent_digital_checkout() );
	$id        = (string) $challenge->body['order_id'];
	$token     = (string) $challenge->body['order_token'];

	$missing = $api->handle( new Amboss_Agent_Request( 'GET', 'order', array( 'id' => $id ) ) );
	check_same( 401, $missing->status, 'token required' );

	$status = $api->handle( new Amboss_Agent_Request( 'GET', 'order', array( 'id' => $id, 'token' => $token ) ) );
	check_same( 200, $status->status, 'status ok' );
	check_same( 'pending', $status->body['status'], 'pending status' );
	check_same( false, $status->body['needs_merchant_review'], 'not in review' );
	$encoded = (string) json_encode( $status->body );
	assert( false === strpos( $encoded, 'buyer@example.com' ) );
	assert( false === strpos( $encoded, '1 Market St' ) );

	$wrong = $api->handle( new Amboss_Agent_Request( 'GET', 'order', array( 'id' => '999', 'token' => $token ) ) );
	check_same( 401, $wrong->status, 'token is for one order' );

	agent_replay( $api, $challenge->body['macaroon'] );
	$paid = $api->handle( new Amboss_Agent_Request( 'GET', 'order', array( 'id' => $id, 'token' => $token ) ) );
	check_same( 'completed', $paid->body['status'], 'paid status' );
	check_same( 'https://shop.example/download/1', $paid->body['downloads'][0]['url'], 'status download' );
}

function test_cancelled_paid_order_without_stock_is_not_completed(): void {
	$orders    = new Amboss_Agent_Memory_Orders();
	$api       = agent_api( $orders );
	$challenge = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'email'            => 'buyer@example.com',
				'items'            => array(
					array(
						'product_id' => '2',
						'quantity'   => 1,
					),
				),
				'shipping_address' => agent_address(),
			)
		)
	);
	$stored    = $orders->find( $challenge->body['order_id'] );
	assert( null !== $stored );
	$stored->status = 'cancelled';
	$orders->set_stock( '2', 0 );

	$replay = agent_replay( $api, $challenge->body['macaroon'] );
	check_same( 200, $replay->status, 'payment is acknowledged' );
	check_same( 'on-hold', $replay->body['status'], 'not completed' );
	check_same( true, $replay->body['needs_merchant_review'], 'merchant review' );
	check_same( '', $replay->body['tag'], 'not tagged paid' );
	check_same( array(), $replay->body['downloads'], 'no downloads' );
	assert( false !== strpos( (string) $replay->body['message'], 'refund' ) );

	$again = agent_replay( $api, $challenge->body['macaroon'] );
	check_same( 'on-hold', $again->body['status'], 'replay stays on hold' );
	check_same( true, $again->body['needs_merchant_review'], 'review sticks' );
	check_same( 'on-hold', $stored->status, 'order was not completed' );

	$token  = (string) $replay->body['order_token'];
	$status = $api->handle(
		new Amboss_Agent_Request(
			'GET',
			'order',
			array(
				'id'    => $challenge->body['order_id'],
				'token' => $token,
			)
		)
	);
	check_same( 'on-hold', $status->body['status'], 'status agrees' );
	check_same( true, $status->body['needs_merchant_review'], 'status flag' );
}

function test_manifest_lists_countries_and_the_directory_flag_defaults_off(): void {
	check_same( array( 'US' ), Amboss_Agent_Catalog::ships_to( array( 'us', 'CA' ), array( 'US' ), false ), 'zone intersection' );
	check_same( array( 'US', 'CA' ), Amboss_Agent_Catalog::ships_to( array( 'US', 'CA' ), array(), true ), 'rest of world' );
	check_same( array(), Amboss_Agent_Catalog::ships_to( array( 'US' ), array( 'CA' ), false ), 'no overlap' );

	$orders = new Amboss_Agent_Memory_Orders();
	$api    = agent_api( $orders );
	$doc    = $api->handle( new Amboss_Agent_Request( 'GET', 'discovery' ) );
	check_same( false, $doc->body['list_in_directory'], 'directory off' );
	check_same( 'L402', $doc->body['protocol'], 'protocol stays' );
	check_same(
		array(
			'digital and downloadable products',
			'flat rate or free shipping',
		),
		$doc->body['scope'],
		'scope stays'
	);
	assert( false !== strpos( (string) $doc->body['quote'], '/quote' ) );
	assert( false !== strpos( (string) $doc->body['orders'], '/orders/{id}' ) );
	assert( false !== strpos( (string) $doc->body['products'], '/products/{id}' ) );

	$orders->meta['ships_to']          = array( 'CA' );
	$orders->meta['list_in_directory'] = true;
	$orders->meta['currency']          = 'USD';
	$orders->meta['categories']        = array(
		array(
			'id'   => '4',
			'name' => 'Posters',
			'slug' => 'posters',
		),
	);
	$listed = $api->handle( new Amboss_Agent_Request( 'GET', 'discovery' ) );
	check_same( true, $listed->body['list_in_directory'], 'directory on' );
	check_same( array( 'CA' ), $listed->body['ships_to'], 'ships_to' );
	check_same( 'Posters', $listed->body['categories'][0]['name'], 'manifest categories' );

	$refused = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'quote',
			array(
				'items'            => array(
					array(
						'product_id' => '2',
						'quantity'   => 1,
					),
				),
				'shipping_address' => agent_address(),
			)
		)
	);
	check_same( 422, $refused->status, 'US is outside ships_to' );
	assert( false !== strpos( strtolower( (string) $refused->body['message'] ), 'ship' ) );
	check_same( 0, $orders->creates, 'refused country creates nothing' );

	$orders->meta['currency'] = 'EUR';
	check_same( 422, $api->handle( new Amboss_Agent_Request( 'GET', 'catalog' ) )->status, 'usd only' );
}

function test_quote_rate_limit_is_separate_from_orders(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$api    = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		$orders,
		new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 20, 3600 ),
		static function (): int {
			return 1700000000;
		},
		'https://shop.example/wp-json/amboss-agent/v1/catalog',
		'https://shop.example/wp-json/amboss-agent/v1/checkout',
		'https://shop.example/.well-known/amboss-agent',
		900,
		'',
		'',
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 2, 3600, 10, 'quote|' )
	);
	$body   = array(
		'items' => array(
			array(
				'product_id' => '1',
				'quantity'   => 1,
			),
		),
	);
	check_same( 200, $api->handle( new Amboss_Agent_Request( 'POST', 'quote', $body, array(), '203.0.113.50' ) )->status, 'quote 1' );
	check_same( 200, $api->handle( new Amboss_Agent_Request( 'POST', 'quote', $body, array(), '203.0.113.50' ) )->status, 'quote 2' );
	check_same( 429, $api->handle( new Amboss_Agent_Request( 'POST', 'quote', $body, array(), '203.0.113.50' ) )->status, 'quote limited' );
	check_same( 0, $orders->creates, 'limited quotes create nothing' );
	check_same( 402, $api->handle( agent_digital_checkout( '203.0.113.50' ) )->status, 'order limit is separate' );
}

function test_open_hold_cap_per_product(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$api    = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		$orders,
		new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 100, 3600, 500 ),
		static function (): int {
			return 1700000000;
		},
		'https://shop.example/wp-json/amboss-agent/v1/catalog',
		'https://shop.example/wp-json/amboss-agent/v1/checkout',
		'https://shop.example/.well-known/amboss-agent',
		900,
		'',
		'',
		null,
		null,
		new Amboss_Agent_Memory_Hits()
	);
	for ( $i = 0; $i < Amboss_Agent_Hold_Cap::LIMIT; $i++ ) {
		check_same( 402, $api->handle( agent_digital_checkout( '198.51.100.' . $i ) )->status, 'under the hold cap' );
	}
	$blocked = $api->handle( agent_digital_checkout( '198.51.100.200' ) );
	check_same( 422, $blocked->status, 'hold cap' );
	check_same( Amboss_Agent_Hold_Cap::LIMIT, $orders->creates, 'no order past the cap' );
}

function test_activity_counter_flushes_once_a_minute_and_stores_no_pii(): void {
	$store   = new Amboss_Agent_Memory_Activity_Store();
	$counter = new Amboss_Agent_Activity_Counter( $store );
	$now     = strtotime( '2026-12-09T12:00:00Z' );
	for ( $i = 0; $i < 1000; $i++ ) {
		$counter->record( 'views' );
		$counter->flush( $now );
	}
	check_same( 1, $store->writes(), 'one option write during the burst' );
	check_same( 1000, $counter->totals( $now )[7]['views'], 'burst still counts' );
	check_same( 1000, $counter->totals( $now )[30]['views'], '30 day burst' );
	check_same( 1, $store->days['2026-12-09']['views'], 'option itself was written once' );

	$counter->flush( $now + 60 );
	check_same( 2, $store->writes(), 'next minute flushes the rest' );
	check_same( 1000, $store->days['2026-12-09']['views'], 'option caught up' );
	check_same( array(), $store->pending, 'pending drained' );

	$counter->record( 'quotes' );
	$counter->record( 'payments' );
	$counter->record( 'paid' );
	$counter->record( 'buyer@example.com' );
	$counter->record( '203.0.113.9' );
	$counter->flush( $now + 120 );
	$encoded = (string) json_encode( $store->days );
	assert( false === strpos( $encoded, 'buyer@' ) );
	assert( false === strpos( $encoded, '203.0.113' ) );
	assert( false === strpos( $encoded, 'Market' ) );
	foreach ( $store->days as $date => $row ) {
		assert( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) );
		check_same( array( 'views', 'quotes', 'payments', 'paid' ), array_keys( $row ), 'only counters' );
	}

	$store->days['2026-11-07'] = array(
		'views' => 3,
		'email' => 'secret@example.com',
	);
	$store->days['2026-11-08'] = Amboss_Agent_Activity_Counter::empty_metrics();
	$store->days['2026-11-08']['paid'] = 4;
	$counter->record( 'views' );
	$counter->flush( $now + 180 );
	assert( ! isset( $store->days['2026-11-07'] ) );
	assert( isset( $store->days['2026-11-08'] ) );
	assert( false === strpos( (string) json_encode( $store->days ), 'secret@' ) );

	$eight = gmdate( 'Y-m-d', $now - 8 * 86400 );
	$store->days[ $eight ] = Amboss_Agent_Activity_Counter::empty_metrics();
	$store->days[ $eight ]['paid'] = 11;
	$sum = $counter->totals( $now + 180 );
	check_same( 1, $sum[7]['quotes'], 'quotes in 7 days' );
	check_same( 1, $sum[7]['payments'], 'payments in 7 days' );
	check_same( 1, $sum[7]['paid'], 'older paid is outside 7 days' );
	check_same( 12, $sum[30]['paid'], '30 days keeps the older paid count' );

	$source = file_get_contents( __DIR__ . '/../includes/class-amboss-agent-activity.php' );
	assert( is_string( $source ) );
	assert( false !== strpos( $source, "add_option( Amboss_Agent_Activity::OPTION, \$days, '', false )" ) );
}

function test_order_label_filter_and_settings_are_wired(): void {
	require_once __DIR__ . '/../includes/class-amboss-agent-admin.php';
	require_once __DIR__ . '/../includes/class-amboss-agent.php';

	$_GET['amboss_agent'] = 'yes';
	$args                 = Amboss_Agent_Order_List::query_args( array( 'status' => array( 'pending' ) ) );
	check_same( Amboss_Agent::META_AGENT, $args['meta_query'][0]['key'], 'meta key' );
	check_same( 'yes', $args['meta_query'][0]['value'], 'meta value' );
	check_same( array( 'pending' ), $args['status'], 'status preserved' );
	unset( $_GET['amboss_agent'] );
	$plain = Amboss_Agent_Order_List::query_args( array( 'status' => 'pending' ) );
	assert( ! isset( $plain['meta_query'] ) );

	$admin = file_get_contents( __DIR__ . '/../includes/class-amboss-agent-admin.php' );
	assert( is_string( $admin ) );
	assert( false !== strpos( $admin, 'woocommerce_shop_order_list_table_columns' ) );
	assert( false !== strpos( $admin, 'woocommerce_shop_order_list_table_custom_column' ) );
	assert( false !== strpos( $admin, 'manage_edit-shop_order_columns' ) );
	assert( false !== strpos( $admin, 'manage_shop_order_posts_custom_column' ) );
	assert( false !== strpos( $admin, 'views_woocommerce_page_wc-orders' ) );
	assert( false !== strpos( $admin, 'views_edit-shop_order' ) );
	assert( false !== strpos( $admin, 'woocommerce_shop_order_list_table_prepare_items_query_args' ) );
	assert( false !== strpos( $admin, 'AI agent orders' ) );

	$agent = file_get_contents( __DIR__ . '/../includes/class-amboss-agent.php' );
	assert( is_string( $agent ) );
	assert( false !== strpos( $agent, '_amboss_agent_exclude' ) );
	$guard  = strpos( $agent, "if ( 'AI agent' === \$order->get_meta( self::META_PAID_BY ) )" );
	$record = strpos( $agent, "Amboss_Agent_Activity::record( 'paid' )" );
	assert( false !== $guard && false !== $record && $guard < $record );

	$gateway = file_get_contents( __DIR__ . '/../includes/class-amboss-gateway.php' );
	assert( is_string( $gateway ) );
	assert( false !== strpos( $gateway, 'agent_categories' ) );
	assert( false !== strpos( $gateway, 'agent_ships_to' ) );
	assert( false !== strpos( $gateway, 'agent_directory' ) );
	assert( false !== strpos( $gateway, 'List this store in the Amazap directory' ) );
	assert( false !== strpos( $gateway, 'Amboss only handles the payment.' ) );
}

test_l402_issue_and_verify();
test_l402_rejects_bad_signature_and_wrong_key();
test_appended_caveats_are_rejected();
test_preimage_must_hash_to_the_invoice_payment_hash();
test_authorization_requires_the_l402_scheme();
test_amounts_and_idempotency_key();
test_checkbox_off_is_404_and_creates_nothing();
test_catalog_lists_buyable_products();
test_checkout_invoices_server_total_and_replay_is_idempotent();
test_wrong_preimage_does_not_mark_the_order_paid();
test_unsupported_products_are_not_agent_buyable();
test_physical_flat_rate_uses_the_server_total();
test_rate_limit_and_expiry();
test_store_wide_rate_limit();
test_paid_replay_after_expiry_and_sweep_completes_the_order();
test_refunded_order_is_not_completed_again();
test_busy_order_asks_the_agent_to_retry();
test_digital_goods_take_a_billing_address_for_tax();
test_catalog_pages();
test_catalog_adds_schema_without_dropping_required_inputs();
test_nothing_listed_when_excluded_or_filtered_out();
test_quote_is_stateless_and_checkout_rechecks_it();
test_order_status_uses_a_token_and_hides_the_buyer();
test_cancelled_paid_order_without_stock_is_not_completed();
test_manifest_lists_countries_and_the_directory_flag_defaults_off();
test_quote_rate_limit_is_separate_from_orders();
test_open_hold_cap_per_product();
test_activity_counter_flushes_once_a_minute_and_stores_no_pii();
test_order_label_filter_and_settings_are_wired();
