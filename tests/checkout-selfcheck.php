<?php
/**
 * Store API agent checkout. Loaded by tests/selfcheck.php. No WordPress.
 */

if ( ! defined( 'AMBOSS_VERSION' ) ) {
	define( 'AMBOSS_VERSION', '0.2.0' );
}

$GLOBALS['amboss_http_calls'] = array();
$GLOBALS['amboss_notices']    = array();
$GLOBALS['amboss_test_order'] = null;
$GLOBALS['amboss_products']   = array();

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
		unset( $hook, $callback, $priority, $accepted_args );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://shop.example/wp-json/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		if ( 'amboss_wallet_asset' === $key ) {
			return array(
				'id'        => 'asset_1',
				'symbol'    => 'USDT',
				'precision' => 6,
				'type'      => 'TOKEN',
			);
		}
		if ( 'woocommerce_amboss_settings' === $key ) {
			return array( 'discount_percent' => '0' );
		}
		return $default;
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		unset( $show );
		return 'Test Store';
	}
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency() {
		return 'USD';
	}
}
if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
		unset( $quote_style );
		return (string) $text;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
		unset( $depth );
		$encoded = json_encode( $data, $flags );
		return false === $encoded ? false : $encoded;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}
}
if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $number, $dp = false, $trim_zeros = false ) {
		unset( $trim_zeros );
		$places = false === $dp ? 2 : (int) $dp;
		return number_format( (float) $number, $places, '.', '' );
	}
}
if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	function wc_get_price_decimals() {
		return 2;
	}
}
if ( ! function_exists( 'wc_add_notice' ) ) {
	function wc_add_notice( $message, $notice_type = 'success' ): void {
		$GLOBALS['amboss_notices'][] = array(
			'message' => (string) $message,
			'type'    => (string) $notice_type,
		);
	}
}
if ( ! function_exists( 'wc_get_logger' ) ) {
	function wc_get_logger() {
		return new Amboss_Checkout_Logger();
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		unset( $thing );
		return false;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return (string) ( $response['body'] ?? '' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return (int) ( $response['response']['code'] ?? 0 );
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		$body = (string) ( $args['body'] ?? '' );
		$GLOBALS['amboss_http_calls'][] = array(
			'url'  => (string) $url,
			'body' => $body,
		);
		$decoded = json_decode( $body, true );
		$query   = is_array( $decoded ) ? (string) ( $decoded['query'] ?? '' ) : '';
		if ( false !== strpos( $query, 'payment_request' ) ) {
			$amount = (string) ( $decoded['variables']['input']['amount'] ?? '0' );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'data' => array(
							'payment' => array(
								'transaction' => array(
									'create_receive' => array(
										'id'              => 'tx_agent',
										'status'          => 'pending',
										'payment_request' => 'lnbc1agentinvoice',
										'payment_hash'    => hash( 'sha256', 'agent-invoice' ),
										'expires_at'      => '2026-12-10T12:15:00+00:00',
										'amount'          => array( 'full_amount' => $amount ),
									),
								),
							),
						),
					)
				),
			);
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode(
				array(
					'data' => array(
						'payment' => array(
							'transaction' => array(
								'create_receive' => array(
									'id'       => 'tx_human',
									'status'   => 'pending',
									'checkout' => array(
										'id'  => 'chk_1',
										'url' => 'https://ambosspay.com/checkout/tx_human',
									),
								),
							),
						),
					),
				)
			),
		);
	}
}
if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $order_id ) {
		unset( $order_id );
		return $GLOBALS['amboss_test_order'];
	}
}
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $product_id ) {
		return $GLOBALS['amboss_products'][ (int) $product_id ] ?? false;
	}
}

if ( ! class_exists( 'Amboss_Checkout_Logger' ) ) {
	class Amboss_Checkout_Logger {
		public function error( $message, $context = array() ): void {
			unset( $message, $context );
		}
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

		/** @var string */
		public $title = '';

		/** @var string */
		public $description = '';

		/** @var bool */
		public $has_fields = false;

		/** @var string */
		public $method_title = '';

		/** @var string */
		public $method_description = '';

		/** @var string[] */
		public $supports = array();

		public function init_settings(): void {}

		public function init_form_fields(): void {}

		public function get_option( $key, $empty_value = '' ) {
			if ( array_key_exists( $key, $this->settings ) ) {
				return $this->settings[ $key ];
			}
			return $empty_value;
		}

		public function get_return_url( $order = null ) {
			return 'https://shop.example/checkout/order-received/' . $order->get_id() . '/?key=' . $order->get_order_key();
		}
	}
}

if ( ! class_exists( 'Amboss_Checkout_Product' ) ) {
	class Amboss_Checkout_Product {
		/** @var int */
		public $id = 123;

		/** @var string */
		public $type = 'simple';

		public function get_id() {
			return $this->id;
		}
		public function get_status() {
			return 'publish';
		}
		public function get_name() {
			return 'Poster';
		}
		public function get_price() {
			return '11.00';
		}
		public function get_type() {
			return $this->type;
		}
		public function needs_shipping() {
			return false;
		}
		public function managing_stock() {
			return false;
		}
		public function get_stock_quantity() {
			return null;
		}
		public function is_purchasable() {
			return true;
		}
		public function is_in_stock() {
			return true;
		}
		public function is_taxable() {
			return false;
		}
	}
}

if ( ! class_exists( 'Amboss_Checkout_Item' ) ) {
	class Amboss_Checkout_Item {
		/** @var Amboss_Checkout_Product */
		public $product;

		public function get_product_id() {
			return $this->product->get_id();
		}
		public function get_product() {
			return $this->product;
		}
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		/** @var array<string, mixed> */
		public $meta = array();

		/** @var string[] */
		public $notes = array();

		/** @var Amboss_Checkout_Item[] */
		public $items = array();

		/** @var int */
		public $saved = 0;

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
		public function get_order_key() {
			return checkout_pii()['key'];
		}
		public function get_billing_email() {
			return checkout_pii()['email'];
		}
		public function get_billing_phone() {
			return checkout_pii()['phone'];
		}
		public function get_billing_first_name() {
			return checkout_pii()['first'];
		}
		public function get_billing_last_name() {
			return checkout_pii()['last'];
		}
		public function get_shipping_first_name() {
			return checkout_pii()['first'];
		}
		public function get_shipping_last_name() {
			return checkout_pii()['last'];
		}
		public function get_billing_address_1() {
			return checkout_pii()['address'];
		}
		public function get_billing_address_2() {
			return '';
		}
		public function get_shipping_address_1() {
			return checkout_pii()['address'];
		}
		public function get_shipping_address_2() {
			return '';
		}
		public function get_billing_city() {
			return checkout_pii()['city'];
		}
		public function get_shipping_city() {
			return checkout_pii()['city'];
		}
		public function get_checkout_payment_url() {
			return 'https://shop.example/checkout/order-pay/55/?pay_for_order=true&key=' . $this->get_order_key();
		}
		public function get_items( $type = 'line_item' ) {
			unset( $type );
			return $this->items;
		}
		public function get_meta( $key ) {
			return $this->meta[ $key ] ?? '';
		}
		public function update_meta_data( $key, $value ): void {
			$this->meta[ $key ] = $value;
		}
		public function add_order_note( $note ): void {
			$this->notes[] = (string) $note;
		}
		public function save(): void {
			++$this->saved;
		}
	}
}

require_once __DIR__ . '/../includes/class-amboss-client.php';
require_once __DIR__ . '/../includes/class-amboss-webhook.php';
require_once __DIR__ . '/../includes/class-amboss-gateway.php';
require_once __DIR__ . '/../includes/class-amboss-agent.php';
require_once __DIR__ . '/../includes/class-amboss-agent-admin.php';

/**
 * @return array{email: string, phone: string, first: string, last: string, address: string, city: string, key: string, header: string}
 */
function checkout_pii(): array {
	return array(
		'email'   => 'buyer-privacy@example.com',
		'phone'   => '+15551230000',
		'first'   => 'Privacy',
		'last'    => 'Buyer',
		'address' => '742 Evergreen Privacy Lane',
		'city'    => 'Springfield',
		'key'     => 'wc_order_PRIVACYKEY123',
		'header'  => 'do-not-forward-this-token',
	);
}

function checkout_reset(): void {
	$GLOBALS['amboss_http_calls'] = array();
	$GLOBALS['amboss_notices']    = array();
	unset( $_SERVER['HTTP_X_AMBOSS_AGENT'], $_SERVER['REDIRECT_HTTP_X_AMBOSS_AGENT'] );
}

function checkout_gateway( string $agent_payable ): Amboss_Gateway {
	$gateway           = new Amboss_Gateway();
	$gateway->settings = array(
		'enabled'        => 'yes',
		'api_key'        => 'ak_test',
		'wallet_id'      => 'wallet_123',
		'webhook_secret' => 'whsec_test',
		'agent_payable'  => $agent_payable,
	);
	return $gateway;
}

function checkout_prepare_order( string $type = 'simple' ): WC_Order {
	$product       = new Amboss_Checkout_Product();
	$product->id   = 123;
	$product->type = $type;
	$GLOBALS['amboss_products'][123] = $product;

	$item          = new Amboss_Checkout_Item();
	$item->product = $product;

	$order         = new WC_Order();
	$order->items  = array( $item );
	$GLOBALS['amboss_test_order'] = $order;
	return $order;
}

function checkout_assert_clean( string $body ): void {
	$pii = checkout_pii();
	foreach ( array( 'email', 'phone', 'first', 'last', 'address', 'city', 'key', 'header' ) as $label ) {
		if ( false !== strpos( $body, $pii[ $label ] ) ) {
			throw new AssertionError( 'Amboss payload contains the test ' . $label );
		}
	}
	if ( false !== strpos( $body, '?key=' ) || false !== strpos( $body, '&key=' ) ) {
		throw new AssertionError( 'Amboss payload contains an order-key URL' );
	}
	foreach ( array( 'success_url', 'return_url', '"checkout"', 'first_name', 'address_1' ) as $marker ) {
		if ( false !== strpos( $body, $marker ) ) {
			throw new AssertionError( 'Amboss payload contains ' . $marker );
		}
	}
}

function test_agent_header_returns_bolt11_without_redirect(): void {
	checkout_reset();
	$_SERVER['HTTP_X_AMBOSS_AGENT'] = checkout_pii()['header'];
	$order                          = checkout_prepare_order( 'simple' );
	$result                         = checkout_gateway( 'yes' )->process_payment( 55 );

	check_same( 'success', $result['result'], 'agent result' );
	check_same( 'lnbc1agentinvoice', $result['bolt11'], 'bolt11' );
	check_same( hash( 'sha256', 'agent-invoice' ), $result['payment_hash'], 'payment hash' );
	check_same( '2026-12-10T12:15:00+00:00', $result['expires_at'], 'expires at' );
	assert( ! array_key_exists( 'redirect', $result ), 'agent checkout must not redirect' );
	check_same( 'yes', $order->get_meta( Amboss_Agent::META_AGENT ), 'agent badge' );
	check_same( 'tx_agent', $order->get_meta( Amboss_Gateway::META_TRANSACTION_ID ), 'transaction' );
	check_same( '11.00', $order->get_meta( Amboss_Gateway::META_ORDER_TOTAL ), 'invoiced total' );
	assert( false !== strpos( implode( "\n", $order->notes ), 'AI agent checkout' ) );

	check_same( 1, count( $GLOBALS['amboss_http_calls'] ), 'one Amboss call' );
	$call = $GLOBALS['amboss_http_calls'][0];
	assert( false !== strpos( $call['url'], 'app.amboss.tech/graphql' ) );
	checkout_assert_clean( $call['body'] );

	$decoded = json_decode( $call['body'], true );
	$input   = $decoded['variables']['input'];
	assert( ! isset( $input['checkout'] ) );
	assert( ! isset( $input['success_url'] ) );
	assert( ! isset( $input['return_url'] ) );
	$metadata = json_decode( (string) $input['metadata'], true );
	check_same(
		array(
			'wc_order_id' => 55,
			'source'      => 'agent',
		),
		$metadata,
		'metadata'
	);
	check_same( 'Test Store - Order #55', $input['description'], 'description' );
	check_same( 'wallet_123', $input['wallet_id'], 'wallet' );
	// The header does not change the price. 11.00 USD at 6 decimal places.
	check_same( '11000000', (string) $input['amount'], 'order total in minor units' );
	$allowed = array( 'amount', 'expires_in_seconds', 'wallet_id', 'description', 'idempotency_key', 'metadata' );
	foreach ( array_keys( $input ) as $key ) {
		assert( in_array( $key, $allowed, true ), 'unexpected invoice field ' . $key );
	}
}

function test_toggle_off_or_missing_header_keeps_the_human_redirect(): void {
	$expect_redirect = static function ( string $payable, ?string $header ) {
		checkout_reset();
		if ( null !== $header ) {
			$_SERVER['HTTP_X_AMBOSS_AGENT'] = $header;
		}
		checkout_prepare_order( 'simple' );
		$result = checkout_gateway( $payable )->process_payment( 55 );
		check_same( 'success', $result['result'], 'human result' );
		check_same( 'https://ambosspay.com/checkout/tx_human', $result['redirect'], 'human redirect' );
		assert( ! isset( $result['bolt11'] ), 'human checkout has no bolt11' );
		check_same( 1, count( $GLOBALS['amboss_http_calls'] ), 'human call' );
		$body = $GLOBALS['amboss_http_calls'][0]['body'];
		assert( false !== strpos( $body, '?key=' . checkout_pii()['key'] ), 'human success_url still sends the order key' );
		assert( false !== strpos( $body, '&key=' . checkout_pii()['key'] ), 'human return_url still sends the order key' );
		$decoded = json_decode( $body, true );
		assert( isset( $decoded['variables']['input']['checkout']['success_url'] ) );
		assert( ! isset( $decoded['variables']['input']['metadata'] ) || false === strpos( (string) $decoded['variables']['input']['metadata'], '"source":"agent"' ) );
	};

	$expect_redirect( 'no', checkout_pii()['header'] );
	$expect_redirect( 'yes', null );
	$expect_redirect( 'yes', '   ' );
}

function test_non_simple_product_is_rejected_without_an_invoice(): void {
	checkout_reset();
	$_SERVER['HTTP_X_AMBOSS_AGENT'] = '1';
	checkout_prepare_order( 'variable' );
	$result = checkout_gateway( 'yes' )->process_payment( 55 );

	check_same( 'failure', $result['result'], 'variable product' );
	assert( false !== strpos( (string) $result['message'], "isn't agent-buyable yet" ) );
	check_same( array(), $GLOBALS['amboss_http_calls'], 'no invoice was created' );
	check_same( 1, count( $GLOBALS['amboss_notices'] ), 'error notice' );
}

function test_invoice_client_rejects_buyer_fields(): void {
	checkout_reset();
	$client = new Amboss_Client( 'https://app.amboss.tech/graphql', 'ak_test' );
	$rejected = false;
	try {
		$client->create_invoice(
			array(
				'amount'      => '100',
				'success_url' => 'https://shop.example/checkout/order-received/55/?key=' . checkout_pii()['key'],
			)
		);
	} catch ( InvalidArgumentException $error ) {
		$rejected = true;
		assert( false !== strpos( $error->getMessage(), 'buyer' ) );
	}
	assert( true === $rejected, 'success_url was rejected' );
	check_same( array(), $GLOBALS['amboss_http_calls'], 'rejected payload was not sent' );

	$rejected = false;
	try {
		$client->create_invoice(
			array(
				'description' => 'Send the receipt to ' . checkout_pii()['email'],
			)
		);
	} catch ( InvalidArgumentException $error ) {
		$rejected = true;
		assert( false !== strpos( $error->getMessage(), 'email' ) );
	}
	assert( true === $rejected, 'email was rejected' );
	check_same( array(), $GLOBALS['amboss_http_calls'], 'email payload was not sent' );
}

function test_paid_agent_order_note_and_orders_list(): void {
	checkout_reset();
	$order = checkout_prepare_order( 'simple' );
	$order->update_meta_data( Amboss_Agent::META_AGENT, 'yes' );
	Amboss_Agent::tag_paid_order( $order );
	check_same( 'AI agent', $order->get_meta( Amboss_Agent::META_PAID_BY ), 'paid by' );
	check_same( array( 'Paid by AI agent' ), $order->notes, 'paid note' );

	$webhook = file_get_contents( __DIR__ . '/../includes/class-amboss-webhook.php' );
	assert( is_string( $webhook ) );
	assert( false !== strpos( $webhook, 'Amboss_Agent::tag_paid_order' ) );
	assert( false !== strpos( $webhook, 'The order total changed after the Amboss checkout was created' ) );

	$blocks = file_get_contents( __DIR__ . '/../includes/class-amboss-blocks.php' );
	assert( is_string( $blocks ) );
	assert( false === strpos( $blocks, 'function process_payment' ) );
	assert( false !== strpos( $blocks, 'Amboss_Gateway::process_payment()' ) );

	$_GET['amboss_agent'] = 'yes';
	$args                 = Amboss_Agent_Order_List::query_args( array( 'status' => array( 'pending' ) ) );
	check_same( Amboss_Agent::META_AGENT, $args['meta_query'][0]['key'], 'list meta key' );
	check_same( 'yes', $args['meta_query'][0]['value'], 'list meta value' );
	unset( $_GET['amboss_agent'] );
	$plain = Amboss_Agent_Order_List::query_args( array( 'status' => 'pending' ) );
	assert( ! isset( $plain['meta_query'] ) );

	$columns = Amboss_Agent_Order_List::columns(
		array(
			'order_number' => 'Order',
			'order_status' => 'Status',
		)
	);
	check_same( 'AI agent', $columns['amboss_agent'], 'column label' );
	$keys = array_keys( $columns );
	check_same( 'amboss_agent', $keys[1], 'column follows the order number' );
}

test_agent_header_returns_bolt11_without_redirect();
test_toggle_off_or_missing_header_keeps_the_human_redirect();
test_non_simple_product_is_rejected_without_an_invoice();
test_invoice_client_rejects_buyer_fields();
test_paid_agent_order_note_and_orders_list();
