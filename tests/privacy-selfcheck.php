<?php
/**
 * Proves an agent purchase does not send the buyer to Amboss.
 *
 * The order and the checkout request carry a street address and an email.
 * pre_http_request records every outbound call. The test fails if any body
 * sent to the Amboss API contains either value.
 */

function privacy_pii(): array {
	return array(
		'email'   => 'buyer-privacy@example.com',
		'address' => '742 Evergreen Privacy Lane',
		'name'    => 'Privacy Buyer',
	);
}

function privacy_assert_clean( string $haystack, string $where ): void {
	$pii = privacy_pii();
	foreach ( $pii as $label => $needle ) {
		if ( false !== strpos( $haystack, $needle ) ) {
			throw new AssertionError( $where . ' contains the test ' . $label );
		}
	}
}

function test_api_purchase_does_not_hand_the_buyer_to_the_issuer(): void {
	$pii    = privacy_pii();
	$orders = new Amboss_Agent_Memory_Orders();
	$issuer = new Amboss_Agent_Recording_Issuer( 6, agent_hash() );
	$api    = agent_api( $orders, $issuer );
	$quote  = $api->handle(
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
				'shipping_address' => array(
					'first_name' => $pii['name'],
					'address_1'  => $pii['address'],
					'city'       => 'Springfield',
					'state'      => 'OR',
					'postcode'   => '97403',
					'country'    => 'US',
				),
			)
		)
	);
	check_same( 200, $quote->status, 'privacy quote' );
	privacy_assert_clean( (string) $quote->body['quote_id'], 'quote token' );

	$challenge = $api->handle(
		new Amboss_Agent_Request(
			'POST',
			'checkout',
			array(
				'email'            => $pii['email'],
				'quote_id'         => $quote->body['quote_id'],
				'items'            => array(
					array(
						'product_id' => '2',
						'quantity'   => 1,
					),
				),
				'shipping_address' => array(
					'first_name' => $pii['name'],
					'address_1'  => $pii['address'],
					'city'       => 'Springfield',
					'state'      => 'OR',
					'postcode'   => '97403',
					'country'    => 'US',
				),
			)
		)
	);
	check_same( 402, $challenge->status, 'privacy checkout' );
	privacy_assert_clean( (string) json_encode( $challenge->body ), 'checkout response' );
	privacy_assert_clean( (string) $challenge->headers['WWW-Authenticate'], 'L402 header' );
	check_same( 1, count( $issuer->calls ), 'one invoice call' );
	privacy_assert_clean( (string) json_encode( $issuer->calls ), 'issuer arguments' );
	check_same(
		array( 'order_id', 'source' ),
		array_keys( $issuer->calls[0]['metadata'] ),
		'issuer metadata keys'
	);
	check_same( 'agent', $issuer->calls[0]['metadata']['source'], 'issuer source' );
	assert( false === strpos( (string) $issuer->calls[0]['description'], '@' ) );
}

function test_pre_http_request_rejects_buyer_data_on_the_amboss_call(): void {
	if ( ! defined( 'AMBOSS_VERSION' ) ) {
		define( 'AMBOSS_VERSION', '0.2.0' );
	}

	$GLOBALS['amboss_filters']     = array();
	$GLOBALS['amboss_privacy_http'] = array();

	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
			unset( $priority, $accepted_args );
			$GLOBALS['amboss_filters'][ $hook ][] = $callback;
		}
		function apply_filters( $hook, $value ) {
			$passed = array_slice( func_get_args(), 1 );
			if ( empty( $GLOBALS['amboss_filters'][ $hook ] ) ) {
				return $value;
			}
			foreach ( $GLOBALS['amboss_filters'][ $hook ] as $callback ) {
				$passed[0] = call_user_func_array( $callback, $passed );
			}
			return $passed[0];
		}
		function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
			unset( $hook, $callback, $priority, $accepted_args );
		}
		function __( $text, $domain = 'default' ) {
			unset( $domain );
			return $text;
		}
		function esc_html( $text ) {
			return (string) $text;
		}
		function esc_attr( $text ) {
			return (string) $text;
		}
		function esc_url( $url ) {
			return (string) $url;
		}
		function rest_url( $path = '' ) {
			return 'https://shop.example/wp-json/' . ltrim( (string) $path, '/' );
		}
		function get_option( $key, $default = false ) {
			if ( 'amboss_wallet_asset' === $key ) {
				return array(
					'id'        => 'asset_1',
					'symbol'    => 'USDT',
					'precision' => 6,
					'type'      => 'STABLECOIN',
				);
			}
			if ( 'woocommerce_amboss_settings' === $key ) {
				return array( 'discount_percent' => '0' );
			}
			return $default;
		}
		function get_bloginfo( $show = '' ) {
			unset( $show );
			return 'Test Store';
		}
		function get_woocommerce_currency() {
			return 'USD';
		}
		function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
			unset( $quote_style );
			return (string) $text;
		}
		function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
			unset( $depth );
			return json_encode( $data, $flags );
		}
		function wc_format_decimal( $number, $dp = false, $trim_zeros = false ) {
			unset( $trim_zeros );
			$places = false === $dp ? 2 : (int) $dp;
			return number_format( (float) $number, $places, '.', '' );
		}
		function is_wp_error( $thing ) {
			unset( $thing );
			return false;
		}
		function wp_remote_retrieve_body( $response ) {
			return (string) ( $response['body'] ?? '' );
		}
		function wp_remote_retrieve_response_code( $response ) {
			return (int) ( $response['response']['code'] ?? 0 );
		}
		function wp_remote_post( $url, $args = array() ) {
			$pre = apply_filters( 'pre_http_request', false, $args, $url );
			if ( false !== $pre ) {
				return $pre;
			}
			$decoded = json_decode( (string) ( $args['body'] ?? '' ), true );
			$amount  = (string) ( $decoded['variables']['input']['amount'] ?? '1' );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'data' => array(
							'payment' => array(
								'transaction' => array(
									'create_receive' => array(
										'id'              => 'tx_privacy',
										'status'          => 'pending',
										'payment_request' => 'lnbc1privacy',
										'payment_hash'    => hash( 'sha256', 'privacy-invoice' ),
										'expires_at'      => '2026-12-09T00:15:00+00:00',
										'amount'          => array( 'full_amount' => $amount ),
									),
								),
							),
						),
					)
				),
			);
		}
	}

	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		class WC_Payment_Gateway {
			/** @var string */
			public $id = '';

			/** @var array<string, mixed> */
			public $settings = array();

			/** @var array<string, mixed> */
			public $form_fields = array();

			public function init_settings(): void {}

			public function init_form_fields(): void {}

			public function get_option( $key, $empty_value = '' ) {
				if ( array_key_exists( $key, $this->settings ) ) {
					return $this->settings[ $key ];
				}
				return $empty_value;
			}
		}
	}

	if ( ! class_exists( 'WC_Order' ) ) {
		class WC_Order {
			public function get_id() {
				return 55;
			}
			public function get_total() {
				return '11.00';
			}
			public function get_currency() {
				return 'USD';
			}
			public function get_order_number() {
				return '55';
			}
			public function get_billing_email() {
				return privacy_pii()['email'];
			}
			public function get_billing_first_name() {
				return privacy_pii()['name'];
			}
			public function get_shipping_address_1() {
				return privacy_pii()['address'];
			}
			public function get_formatted_shipping_address() {
				return privacy_pii()['name'] . "\n" . privacy_pii()['address'];
			}
			public function get_address( $type = 'billing' ) {
				unset( $type );
				return array(
					'email'     => privacy_pii()['email'],
					'address_1' => privacy_pii()['address'],
				);
			}
		}
	}

	require_once __DIR__ . '/../includes/class-amboss-client.php';
	require_once __DIR__ . '/../includes/class-amboss-webhook.php';
	require_once __DIR__ . '/../includes/class-amboss-gateway.php';

	$captured = array();
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( &$captured ) {
			$captured[] = array(
				'url'     => (string) $url,
				'body'    => (string) ( $args['body'] ?? '' ),
				'headers' => $args['headers'] ?? array(),
			);
			return $pre;
		},
		10,
		3
	);

	$gateway           = new Amboss_Gateway();
	$gateway->settings = array(
		'api_key'        => 'ak_test',
		'wallet_id'      => 'wallet_123',
		'webhook_secret' => 'whsec_test',
	);
	$order             = new WC_Order();
	$result            = $gateway->create_agent_invoice( $order, 'wc-55-a1', 900 );

	check_same( 'tx_privacy', $result['id'], 'invoice id' );
	assert( array() !== $captured, 'pre_http_request saw the Amboss call' );

	$saw_amboss = false;
	foreach ( $captured as $call ) {
		if ( false === strpos( $call['url'], 'amboss.tech' ) ) {
			continue;
		}
		$saw_amboss = true;
		privacy_assert_clean( $call['url'], 'Amboss URL' );
		privacy_assert_clean( $call['body'], 'Amboss body' );
		privacy_assert_clean( (string) json_encode( $call['headers'] ), 'Amboss headers' );

		$decoded = json_decode( $call['body'], true );
		$input   = $decoded['variables']['input'] ?? null;
		assert( is_array( $input ) );
		$metadata = json_decode( (string) $input['metadata'], true );
		check_same(
			array(
				'wc_order_id' => 55,
				'source'      => 'agent',
			),
			$metadata,
			'Amboss metadata'
		);
		check_same( 'Test Store - Order #55', $input['description'], 'description' );
		check_same( 'wallet_123', $input['wallet_id'], 'wallet' );
		assert( ! isset( $input['checkout'] ) );
		foreach ( array_keys( $input ) as $key ) {
			assert(
				in_array( $key, array( 'amount', 'expires_in_seconds', 'wallet_id', 'description', 'idempotency_key', 'metadata', 'fiat_amount' ), true ),
				'unexpected invoice field ' . $key
			);
		}
	}
	assert( true === $saw_amboss, 'an Amboss request was recorded' );
}

function test_ucp_purchase_does_not_hand_the_buyer_to_the_issuer(): void {
	require_once __DIR__ . '/../includes/class-amboss-agent-ucp.php';

	$pii    = privacy_pii();
	$orders = new Amboss_Agent_Memory_Orders();
	$issuer = new Amboss_Agent_Recording_Issuer( 6, agent_hash() );
	$api    = agent_api( $orders, $issuer );
	$ucp    = new Amboss_Agent_Ucp(
		$api,
		array(
			'name'        => 'Test Store',
			'home_url'    => 'https://shop.example/',
			'profile_url' => 'https://shop.example/.well-known/ucp',
			'mcp_url'     => 'https://shop.example/wp-json/amboss-agent/v1/ucp/mcp',
			'categories'  => array(),
			'policies'    => array(),
		)
	);
	$address = array(
		'street_address'   => $pii['address'],
		'address_locality' => 'Springfield',
		'address_region'   => 'OR',
		'postal_code'      => '97403',
		'address_country'  => 'US',
		'first_name'       => $pii['name'],
	);
	$cart    = $ucp->call(
		'create_cart',
		array(
			'cart' => array(
				'line_items'  => array(
					array(
						'item'     => array( 'id' => '2' ),
						'quantity' => 1,
					),
				),
				'fulfillment' => array(
					'methods' => array(
						array( 'destinations' => array( $address ) ),
					),
				),
			),
		)
	);
	check_same( 200, $cart->status, 'ucp privacy cart' );
	privacy_assert_clean( (string) $cart->body['result']['structuredContent']['id'], 'ucp cart id' );

	$created = $ucp->call(
		'create_checkout',
		array(
			'checkout' => array(
				'buyer'       => array(
					'email'      => $pii['email'],
					'first_name' => $pii['name'],
				),
				'line_items'  => array(
					array(
						'item'     => array( 'id' => '2' ),
						'quantity' => 1,
					),
				),
				'fulfillment' => array(
					'methods' => array(
						array(
							'type'         => 'shipping',
							'destinations' => array( $address ),
						),
					),
				),
			),
		)
	);
	check_same( 200, $created->status, 'ucp privacy checkout' );
	$view = $created->body['result']['structuredContent'];
	privacy_assert_clean( (string) $view['id'], 'ucp checkout id' );
	privacy_assert_clean( (string) $view['order_token'], 'ucp order token' );

	$challenge = $ucp->call(
		'complete_checkout',
		array(
			'id'          => $view['id'],
			'order_token' => $view['order_token'],
		)
	);
	check_same( 200, $challenge->status, 'ucp privacy challenge' );
	$config = $challenge->body['result']['structuredContent']['ucp']['payment_handlers']['dev.amboss.lightning_l402'][0]['config'];
	privacy_assert_clean( (string) $config['macaroon'], 'ucp macaroon' );
	privacy_assert_clean( (string) $config['bolt11'], 'ucp bolt11' );

	check_same( 1, count( $issuer->calls ), 'ucp one invoice' );
	privacy_assert_clean( (string) json_encode( $issuer->calls ), 'ucp issuer arguments' );
	check_same( array( 'order_id', 'source' ), array_keys( $issuer->calls[0]['metadata'] ), 'ucp issuer metadata keys' );
	check_same( 'agent', $issuer->calls[0]['metadata']['source'], 'ucp issuer source' );
	assert( false === strpos( (string) $issuer->calls[0]['description'], '@' ) );
}

test_api_purchase_does_not_hand_the_buyer_to_the_issuer();
test_ucp_purchase_does_not_hand_the_buyer_to_the_issuer();
test_pre_http_request_rejects_buyer_data_on_the_amboss_call();
