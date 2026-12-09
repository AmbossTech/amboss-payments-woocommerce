<?php
/**
 * Universal Commerce Protocol checks. Loaded by tests/selfcheck.php.
 */

require_once __DIR__ . '/../includes/class-amboss-agent-ucp.php';

/**
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function ucp_store( array $extra = array() ): array {
	$store = array(
		'name'        => 'Test Store',
		'home_url'    => 'https://shop.example/',
		'profile_url' => 'https://shop.example/.well-known/ucp',
		'mcp_url'     => 'https://shop.example/wp-json/amboss-agent/v1/ucp/mcp',
		'currency'    => 'USD',
		'categories'  => array(),
		'policies'    => array(
			array(
				'type'  => 'refund_policy',
				'title' => 'Refund policy',
				'url'   => 'https://shop.example/refund',
				'text'  => 'Refunds within 30 days.',
			),
			array(
				'type'  => 'shipping_policy',
				'title' => 'Shipping policy',
				'url'   => 'https://shop.example/shipping',
				'text'  => 'Flat rate shipping.',
			),
			array(
				'type'  => 'privacy_policy',
				'title' => 'Privacy policy',
				'url'   => 'https://shop.example/privacy',
				'text'  => 'We store the order on this shop.',
			),
			array(
				'type'  => 'terms_of_service',
				'title' => 'Terms of service',
				'url'   => 'https://shop.example/terms',
				'text'  => 'These are the terms.',
			),
		),
	);

	return array_merge( $store, $extra );
}

/**
 * @return array<string, string>
 */
function ucp_destination(): array {
	return array(
		'street_address'   => '1 Market St',
		'address_locality' => 'San Francisco',
		'address_region'   => 'CA',
		'postal_code'      => '94105',
		'address_country'  => 'US',
	);
}

/**
 * @param array<string, string> $destination
 * @return array<string, mixed>
 */
function ucp_cart_args( string $product_id, int $quantity, array $destination ): array {
	return array(
		'cart' => array(
			'line_items'  => array(
				array(
					'item'     => array( 'id' => $product_id ),
					'quantity' => $quantity,
				),
			),
			'fulfillment' => array(
				'methods' => array(
					array(
						'type'         => 'shipping',
						'destinations' => array( $destination ),
					),
				),
			),
		),
	);
}

/**
 * @return array<string, mixed>
 */
function ucp_checkout_args( string $product_id, int $quantity, string $email = 'buyer@example.com' ): array {
	$checkout = array(
		'buyer'      => array(
			'email'      => $email,
			'first_name' => 'Ada',
			'last_name'  => 'Agent',
		),
		'line_items' => array(
			array(
				'item'     => array( 'id' => $product_id ),
				'quantity' => $quantity,
			),
		),
	);
	if ( '1' !== $product_id ) {
		$checkout['fulfillment'] = array(
			'methods' => array(
				array(
					'type'         => 'shipping',
					'destinations' => array( ucp_destination() ),
				),
			),
		);
	}

	return array( 'checkout' => $checkout );
}

/**
 * @return array<string, mixed>
 */
function ucp_body( Amboss_Agent_Http $response ): array {
	return $response->body['result']['structuredContent'];
}

function test_ucp_profile_markdown_and_discovery_gate(): void {
	check_same( 404, Amboss_Agent_Ucp::discovery_status( true, false ), 'directory off is 404' );
	check_same( 404, Amboss_Agent_Ucp::discovery_status( false, true ), 'catalog off is 404' );
	check_same( 404, Amboss_Agent_Ucp::discovery_status( false, false ), 'both off is 404' );
	check_same( 200, Amboss_Agent_Ucp::discovery_status( true, true ), 'listed catalog is open' );
	check_same( false, Amboss_Agent_Ucp_Core::present(), 'core UCP is not installed' );

	$store   = ucp_store(
		array(
			'categories' => array(
				array(
					'id'   => '12',
					'name' => 'Posters',
					'slug' => 'posters',
				),
			),
		)
	);
	$profile = Amboss_Agent_Ucp::profile( $store );
	check_same( '2026-08-25', $profile['ucp']['version'], 'ucp version' );
	check_same(
		'https://shop.example/wp-json/amboss-agent/v1/ucp/mcp',
		$profile['ucp']['services']['dev.ucp.shopping'][0]['endpoint'],
		'mcp endpoint'
	);
	check_same( 'mcp', $profile['ucp']['services']['dev.ucp.shopping'][0]['transport'], 'mcp transport' );
	check_same(
		Amboss_Agent_Ucp::HANDLER_ID,
		$profile['ucp']['payment_handlers'][ Amboss_Agent_Ucp::HANDLER_KEY ][0]['id'],
		'lightning handler id'
	);
	assert( isset( $profile['ucp']['capabilities']['dev.ucp.shopping.catalog.search'] ) );
	assert( isset( $profile['ucp']['capabilities']['dev.ucp.common.ask'] ) );
	assert( isset( $profile['ucp']['capabilities']['dev.ucp.shopping.checkout'] ) );

	$markdown = Amboss_Agent_Ucp::agents_markdown( $store );
	check_same( $markdown, Amboss_Agent_Ucp::agents_markdown( $store ), 'llms uses the same document' );
	assert( false !== strpos( $markdown, '# Test Store' ) );
	assert( false !== strpos( $markdown, 'https://shop.example/.well-known/ucp' ) );
	assert( false !== strpos( $markdown, 'Posters' ) );
	assert( false !== strpos( $markdown, 'macaroon:preimage' ) );
	check_same( 1, substr_count( $markdown, 'Amboss' ), 'Amboss is named once' );
}

function test_ucp_catalog_tools(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$orders->add_product(
		array(
			'id'             => '9',
			'name'           => 'Secret poster',
			'price'          => '5.00',
			'currency'       => 'USD',
			'type'           => 'simple',
			'purchasable'    => true,
			'needs_shipping' => false,
			'excluded'       => true,
			'description'    => 'hidden from agents',
			'sku'            => 'SECRET',
		)
	);
	$orders->add_product(
		array(
			'id'               => '5',
			'name'             => 'Blue poster',
			'price'            => '6.00',
			'currency'         => 'USD',
			'type'             => 'simple',
			'purchasable'      => true,
			'needs_shipping'   => true,
			'shipping_methods' => array( 'flat_rate' ),
			'shipping_cents'   => 400,
			'description'      => 'A blue paper poster',
			'sku'              => 'BLUE',
			'categories'       => array(
				array(
					'id'   => '12',
					'name' => 'Posters',
					'slug' => 'posters',
				),
			),
		)
	);
	$orders->add_product(
		array(
			'id'               => '6',
			'name'             => 'Blue mug',
			'price'            => '7.00',
			'currency'         => 'USD',
			'type'             => 'simple',
			'purchasable'      => true,
			'needs_shipping'   => true,
			'shipping_methods' => array( 'flat_rate' ),
			'description'      => 'A blue mug',
			'sku'              => 'MUG',
			'categories'       => array(
				array(
					'id'   => '13',
					'name' => 'Mugs',
					'slug' => 'mugs',
				),
			),
		)
	);
	$ucp = new Amboss_Agent_Ucp( agent_api( $orders ), ucp_store() );

	$listed = $ucp->handle_body(
		(string) json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 7,
				'method'  => 'tools/list',
			)
		),
		'203.0.113.10',
		'profile="https://agent.example/profile.json"'
	);
	check_same( 200, $listed->status, 'tools/list' );
	$names = array();
	foreach ( $listed->body['result']['tools'] as $tool ) {
		$names[] = $tool['name'];
	}
	foreach ( array_keys( Amboss_Agent_Ucp::tool_names() ) as $name ) {
		assert( in_array( $name, $names, true ), 'missing tool ' . $name );
	}

	$init = $ucp->handle_body(
		(string) json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'initialize',
				'params'  => array( 'protocolVersion' => '2025-06-18' ),
			)
		),
		'203.0.113.10'
	);
	check_same( '2025-06-18', $init->body['result']['protocolVersion'], 'mcp version' );

	$search = $ucp->handle_body(
		(string) json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 'abc',
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => 'search_catalog',
					'arguments' => array(
						'meta'    => array(
							'ucp-agent' => array( 'profile' => 'https://agent.example/profile.json' ),
						),
						'catalog' => array(
							'query'      => 'poster',
							'filters'    => array(
								'price' => array( 'max' => 550 ),
							),
							'pagination' => array( 'limit' => 10 ),
						),
					),
				),
			)
		),
		'203.0.113.10',
		'profile="https://agent.example/profile.json"'
	);
	check_same( 'abc', $search->body['id'], 'json-rpc id' );
	$body = ucp_body( $search );
	check_same( 1, count( $body['products'] ), 'price filter keeps the five dollar poster' );
	check_same( 'Poster', $body['products'][0]['title'], 'ucp title' );
	check_same( '2', $body['products'][0]['variants'][0]['id'], 'simple product has one variant' );
	check_same( 500, $body['products'][0]['variants'][0]['price']['amount'], 'minor units' );
	check_same( 'USD', $body['products'][0]['price_range']['min']['currency'], 'currency' );
	check_same( true, $body['products'][0]['variants'][0]['availability']['available'], 'in stock' );

	$hidden = ucp_body( $ucp->call( 'search_catalog', array( 'catalog' => array( 'query' => 'Secret' ) ) ) );
	check_same( 0, $hidden['pagination']['total_count'], 'excluded product is hidden' );

	$shirt = ucp_body( $ucp->call( 'search_catalog', array( 'catalog' => array( 'query' => 'Shirt' ) ) ) );
	check_same( 0, $shirt['pagination']['total_count'], 'variable product is hidden' );

	$opt_in = new Amboss_Agent_Ucp(
		agent_api( $orders ),
		ucp_store(
			array(
				'categories' => array(
					array(
						'id'   => '12',
						'name' => 'Posters',
						'slug' => 'posters',
					),
				),
			)
		)
	);
	$blue = ucp_body(
		$opt_in->call(
			'search_catalog',
			array(
				'catalog' => array(
					'query'   => 'blue',
					'filters' => array( 'categories' => array( 'Posters' ) ),
				),
			)
		)
	);
	check_same( 1, count( $blue['products'] ), 'category opt-in' );
	check_same( 'Blue poster', $blue['products'][0]['title'], 'category name filter' );

	$lookup = ucp_body( $ucp->call( 'lookup_catalog', array( 'catalog' => array( 'ids' => array( '2', 'missing' ) ) ) ) );
	check_same( '2', $lookup['products'][0]['id'], 'lookup found' );
	check_same( 'not_found', $lookup['messages'][0]['code'], 'lookup missing' );
	check_same( 'missing', $lookup['messages'][0]['content'], 'missing id' );

	$product = ucp_body( $ucp->call( 'get_product', array( 'catalog' => array( 'id' => '2' ) ) ) );
	check_same( 'Poster', $product['product']['title'], 'get_product title' );
	check_same( '2', $product['product']['variants'][0]['id'], 'get_product variant' );

	$missing = ucp_body( $ucp->call( 'get_product', array( 'catalog' => array( 'id' => 'missing' ) ) ) );
	check_same( 'error', $missing['ucp']['status'], 'missing product' );
	check_same( 'not_found', $missing['messages'][0]['code'], 'missing code' );

	$paged = ucp_body(
		$ucp->call(
			'search_catalog',
			array(
				'catalog' => array(
					'query'      => 'blue',
					'pagination' => array( 'limit' => 1 ),
				),
			)
		)
	);
	check_same( true, $paged['pagination']['has_next_page'], 'cursor has next' );
	check_same( 1, count( $paged['products'] ), 'page size' );
	$next = ucp_body(
		$ucp->call(
			'search_catalog',
			array(
				'catalog' => array(
					'query'      => 'blue',
					'pagination' => array(
						'limit'  => 1,
						'cursor' => $paged['pagination']['cursor'],
					),
				),
			)
		)
	);
	check_same( false, $next['pagination']['has_next_page'], 'second page ends' );
	assert( $paged['products'][0]['id'] !== $next['products'][0]['id'] );
}

function test_ucp_cart_checkout_and_order(): void {
	$orders = new Amboss_Agent_Memory_Orders();
	$issuer = new Amboss_Agent_Recording_Issuer( 6, agent_hash() );
	$api    = agent_api( $orders, $issuer );
	$ucp    = new Amboss_Agent_Ucp( $api, ucp_store() );

	$created = ucp_body( $ucp->call( 'create_cart', ucp_cart_args( '2', 1, ucp_destination() ) ) );
	check_same( 990, $created['totals'][3]['amount'], 'cart total minor' );
	check_same( 'total', $created['totals'][3]['type'], 'total type' );
	check_same( 500, $created['line_items'][0]['item']['price'], 'line price' );
	check_same( 'Poster', $created['line_items'][0]['item']['title'], 'line title' );
	assert( false === strpos( $created['id'], '1 Market St' ) );
	$read = ucp_body( $ucp->call( 'get_cart', array( 'id' => $created['id'] ) ) );
	check_same( $created['id'], $read['id'], 'get cart' );

	$replaced = ucp_body( $ucp->call( 'update_cart', array( 'id' => $created['id'] ) + ucp_cart_args( '2', 2, ucp_destination() ) ) );
	assert( $replaced['id'] !== $created['id'] );
	check_same( 2, $replaced['line_items'][0]['quantity'], 'replaced quantity' );
	check_same( 1540, $replaced['totals'][3]['amount'], 'replaced total' );

	$canceled = ucp_body( $ucp->call( 'cancel_cart', array( 'id' => $replaced['id'] ) ) );
	check_same( 'canceled', $canceled['messages'][0]['code'], 'cart cancel message' );

	$checkout = ucp_body( $ucp->call( 'create_checkout', ucp_checkout_args( '2', 1 ) ) );
	check_same( 'ready_for_complete', $checkout['status'], 'checkout status' );
	check_same( 990, $checkout['totals'][3]['amount'], 'checkout total' );
	check_same(
		Amboss_Agent_Ucp::HANDLER_ID,
		$checkout['ucp']['payment_handlers'][ Amboss_Agent_Ucp::HANDLER_KEY ][0]['id'],
		'handler on create'
	);
	assert( ! isset( $checkout['ucp']['payment_handlers'][ Amboss_Agent_Ucp::HANDLER_KEY ][0]['config']['macaroon'] ) );
	check_same( 1, count( $issuer->calls ), 'invoice issued once' );
	check_same( 'agent', $issuer->calls[0]['metadata']['source'], 'source' );
	$ref = array(
		'id'          => $checkout['id'],
		'order_token' => $checkout['order_token'],
	);

	$again = ucp_body( $ucp->call( 'get_checkout', $ref ) );
	check_same( 'ready_for_complete', $again['status'], 'get checkout' );
	assert( ! isset( $again['ucp']['payment_handlers'][ Amboss_Agent_Ucp::HANDLER_KEY ][0]['config']['macaroon'] ) );

	$challenge = $ucp->call( 'complete_checkout', $ref );
	check_same( 200, $challenge->status, 'challenge http' );
	$challenge_body = ucp_body( $challenge );
	$config         = $challenge_body['ucp']['payment_handlers'][ Amboss_Agent_Ucp::HANDLER_KEY ][0]['config'];
	check_same( 'lnbc1testinvoice', $config['bolt11'], 'bolt11' );
	check_same( $config['bolt11'], $config['invoice'], 'invoice alias' );
	assert( '' !== $config['macaroon'] );
	check_same( 'ready_for_complete', $challenge_body['status'], 'still awaiting payment' );
	check_same( 1, count( $issuer->calls ), 'challenge does not invoice again' );
	assert( isset( $challenge->headers['WWW-Authenticate'] ) );

	$paid = ucp_body(
		$ucp->call(
			'complete_checkout',
			$ref + array(
				'checkout' => array(
					'payment' => array(
						'instruments' => array(
							array(
								'id'         => 'pay_1',
								'handler_id' => Amboss_Agent_Ucp::HANDLER_ID,
								'type'       => Amboss_Agent_Ucp::HANDLER_ID,
								'credential' => array(
									'token' => $config['macaroon'] . ':' . agent_preimage(),
								),
							),
						),
					),
				),
			)
		)
	);
	check_same( 'completed', $paid['status'], 'paid' );
	check_same( $checkout['id'], $paid['order']['id'], 'order id' );

	$order = ucp_body( $ucp->call( 'get_order', $ref ) );
	check_same( $checkout['id'], $order['id'], 'get_order id' );
	check_same( 'Poster', $order['line_items'][0]['item']['title'], 'order title' );
	check_same( 1, $order['line_items'][0]['quantity']['total'], 'order quantity' );
	check_same( 1, $order['line_items'][0]['quantity']['fulfilled'], 'fulfilled' );
	check_same( 'processing', $order['line_items'][0]['status'], 'physical order is processing' );
	check_same( 990, $order['totals'][3]['amount'], 'order total' );
	check_same( 'shipping', $order['fulfillment']['expectations'][0]['method_type'], 'ships' );
	assert( false === strpos( (string) json_encode( $order ), 'buyer@example.com' ) );
	assert( false === strpos( (string) json_encode( $order ), '1 Market St' ) );

	$second = ucp_body( $ucp->call( 'create_checkout', ucp_checkout_args( '2', 1 ) ) );
	$old    = $second['id'];
	$edited = ucp_body(
		$ucp->call(
			'update_checkout',
			array(
				'id'          => $old,
				'order_token' => $second['order_token'],
			) + ucp_checkout_args( '2', 2 )
		)
	);
	assert( $edited['id'] !== $old );
	check_same( 'ready_for_complete', $edited['status'], 'updated checkout' );
	$closed = ucp_body(
		$ucp->call(
			'get_checkout',
			array(
				'id'          => $old,
				'order_token' => $second['order_token'],
			)
		)
	);
	check_same( 'canceled', $closed['status'], 'old checkout canceled' );

	$third = ucp_body( $ucp->call( 'create_checkout', ucp_checkout_args( '1', 1 ) ) );
	$done  = ucp_body(
		$ucp->call(
			'cancel_checkout',
			array(
				'id'          => $third['id'],
				'order_token' => $third['order_token'],
			)
		)
	);
	check_same( 'canceled', $done['status'], 'cancel checkout' );

	$asked = ucp_body( $ucp->call( 'ask_business', array( 'ask' => array( 'query' => 'What is your refund policy?' ) ) ) );
	assert( false !== strpos( $asked['answer']['plain'], '30 days' ) );
	check_same( 'refund_policy', $asked['links'][0]['type'], 'refund link' );
	check_same( 'https://shop.example/refund', $asked['links'][0]['url'], 'refund url' );
}

function test_ucp_rate_limit_sets_retry_after(): void {
	$api = new Amboss_Agent_Api(
		true,
		'generated-agent-secret',
		new Amboss_Agent_Memory_Orders(),
		new Amboss_Agent_Recording_Issuer( 6, agent_hash() ),
		new Amboss_Agent_Rate_Limiter( new Amboss_Agent_Memory_Hits(), 1, 3600, 10 ),
		static function (): int {
			return 1700000000;
		}
	);
	$ucp = new Amboss_Agent_Ucp( $api, ucp_store() );
	$ucp->call( 'create_checkout', ucp_checkout_args( '1', 1 ) );
	$limited = $ucp->call( 'create_checkout', ucp_checkout_args( '1', 1 ) );

	check_same( 429, $limited->status, 'http 429' );
	check_same( '3600', $limited->headers['Retry-After'], 'Retry-After' );
	check_same( -32000, $limited->body['error']['code'], 'json-rpc rate limit' );
	check_same( 3600, $limited->body['error']['data']['retry_after'], 'retry_after' );
}

function test_ucp_defers_to_woocommerce_core(): void {
	check_same( false, Amboss_Agent_Ucp_Core::present(), 'no core before the stub' );
	eval( 'class WC_UCP {}' );
	check_same( true, Amboss_Agent_Ucp_Core::present(), 'stubbed core class' );
	check_same( 404, Amboss_Agent_Ucp::discovery_status( true, true ), 'core owns discovery' );

	eval(
		'function wc_ucp_register_payment_handler( $handler ) { $GLOBALS["amboss_ucp_registered"] = $handler; }'
	);
	Amboss_Agent_Ucp_Core::register_payment_handler();
	check_same( Amboss_Agent_Ucp::HANDLER_ID, $GLOBALS['amboss_ucp_registered']['id'], 'lightning registered on core' );
}

test_ucp_profile_markdown_and_discovery_gate();
test_ucp_catalog_tools();
test_ucp_cart_checkout_and_order();
test_ucp_rate_limit_sets_retry_after();
test_ucp_defers_to_woocommerce_core();
