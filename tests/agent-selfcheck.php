<?php
/**
 * L402 and agent-checkout checks. Loaded by tests/selfcheck.php.
 */

date_default_timezone_set( 'UTC' );

require_once __DIR__ . '/../includes/class-amboss-l402.php';
require_once __DIR__ . '/../includes/class-amboss-amounts.php';
require_once __DIR__ . '/../includes/class-amboss-agent-api.php';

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

	public function create_pending( string $email, array $items, ?array $shipping_address, ?array $billing_address = null ): Amboss_Agent_Order {
		$this->last_billing = $billing_address;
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
		++$this->sequence;
		$order                    = new Amboss_Agent_Order(
			(string) $this->sequence,
			'wc_order_' . $this->sequence,
			'pending',
			'USD',
			$this->format_cents( $taxable + $tax ),
			$needs_shipping,
			$email,
			$downloads
		);
		$this->orders[ $order->id ] = $order;
		++$this->creates;

		return $order;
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
		unset( $description );
		$this->calls[] = array(
			'display_amount'   => $display_amount,
			'idempotency_key'  => $idempotency_key,
			'metadata'         => $metadata,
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
	foreach ( array( 'catalog', 'checkout', 'discovery' ) as $route ) {
		$method = ( 'catalog' === $route || 'discovery' === $route ) ? 'GET' : 'POST';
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
