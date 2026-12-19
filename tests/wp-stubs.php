<?php
/**
 * Minimal WordPress and WooCommerce stand-ins so payment confirmation can be
 * exercised without a full WordPress install.
 */

$GLOBALS['amboss_test_options']     = array();
$GLOBALS['amboss_test_orders']      = array();
$GLOBALS['amboss_test_http']        = array();
$GLOBALS['amboss_test_http_calls']  = array();
$GLOBALS['amboss_test_locks']       = array();
$GLOBALS['amboss_test_actions']     = array();
$GLOBALS['amboss_test_cron']        = array();
$GLOBALS['amboss_test_as_actions']  = array();
$GLOBALS['amboss_test_now']         = time();

function amboss_test_reset(): void {
	$GLOBALS['amboss_test_options']    = array(
		'woocommerce_amboss_settings' => array(
			'enabled'        => 'yes',
			'api_key'        => 'amb_test_key',
			'wallet_id'      => 'wallet_store',
			'webhook_secret' => 'whsec_test',
		),
	);
	$GLOBALS['amboss_test_orders']     = array();
	$GLOBALS['amboss_test_http']       = array();
	$GLOBALS['amboss_test_http_calls'] = array();
	$GLOBALS['amboss_test_locks']      = array();
	$GLOBALS['amboss_test_cron']       = array();
	$GLOBALS['amboss_test_as_actions'] = array();
	$GLOBALS['wpdb']                   = new Amboss_Test_Wpdb();
	$GLOBALS['amboss_test_wc']         = new Amboss_Test_WC();
}

function __( $text, $domain = null ) {
	unset( $domain );
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html__( $text, $domain = null ) {
	unset( $domain );
	return esc_html( $text );
}

function esc_url( $url ) {
	return (string) $url;
}

function rest_url( $path = '' ) {
	return 'https://shop.example/wp-json/' . ltrim( (string) $path, '/' );
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['amboss_test_actions'][ $hook ][] = $callback;
	unset( $priority, $accepted_args );
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_action( $hook, $callback, $priority, $accepted_args );
}

function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['amboss_test_options'] ) ? $GLOBALS['amboss_test_options'][ $key ] : $default;
}

function update_option( $key, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['amboss_test_options'][ $key ] = $value;
	return true;
}

function delete_option( $key ) {
	unset( $GLOBALS['amboss_test_options'][ $key ] );
	return true;
}

function get_woocommerce_currency() {
	return 'USD';
}

function wc_format_decimal( $number, $dp = 2, $trim = false ) {
	unset( $trim );
	return number_format( (float) $number, (int) $dp, '.', '' );
}

function wc_get_order( $order_id ) {
	$order_id = (int) $order_id;
	return $GLOBALS['amboss_test_orders'][ $order_id ] ?? false;
}

function wc_get_orders( $args ) {
	$ids     = array();
	$limit   = (int) ( $args['limit'] ?? 20 );
	$methods = $args['payment_method'] ?? array();
	$status  = $args['status'] ?? array();
	$meta    = (string) ( $args['meta_key'] ?? '' );
	foreach ( $GLOBALS['amboss_test_orders'] as $order ) {
		if ( $status && ! in_array( $order->get_status(), (array) $status, true ) ) {
			continue;
		}
		if ( $methods && ! in_array( $order->get_payment_method(), (array) $methods, true ) ) {
			continue;
		}
		if ( '' !== $meta && '' === (string) $order->get_meta( $meta ) ) {
			continue;
		}
		$ids[] = $order->get_id();
		if ( count( $ids ) >= $limit ) {
			break;
		}
	}
	return $ids;
}

function clean_post_cache( $order_id ) {
	unset( $order_id );
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function wp_remote_post( $url, $args ) {
	$GLOBALS['amboss_test_http_calls'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( array() === $GLOBALS['amboss_test_http'] ) {
		return array(
			'body'     => wp_json_encode( array( 'errors' => array( array( 'message' => 'no mock response' ) ) ) ),
			'response' => array( 'code' => 200 ),
		);
	}
	return array_shift( $GLOBALS['amboss_test_http'] );
}

function is_wp_error( $thing ) {
	return $thing instanceof Amboss_Test_WP_Error;
}

function wp_remote_retrieve_body( $response ) {
	return (string) ( $response['body'] ?? '' );
}

function wp_remote_retrieve_response_code( $response ) {
	return (int) ( $response['response']['code'] ?? 0 );
}

function wc_get_logger() {
	return new class() {
		public function error( $message, $context = array() ): void {
			unset( $message, $context );
		}
	};
}

function WC() {
	return $GLOBALS['amboss_test_wc'];
}

function wp_next_scheduled( $hook ) {
	return $GLOBALS['amboss_test_cron'][ $hook ] ?? false;
}

function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	$GLOBALS['amboss_test_cron'][ $hook ] = array(
		'timestamp'  => $timestamp,
		'recurrence' => $recurrence,
	);
	return true;
}

function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['amboss_test_cron'][ $hook ] );
	return 1;
}

function as_has_scheduled_action( $hook, $args = array(), $group = '' ) {
	unset( $args );
	$key = $group . '|' . $hook;
	return ! empty( $GLOBALS['amboss_test_as_actions'][ $key ] );
}

function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '' ) {
	unset( $args );
	$key = $group . '|' . $hook;
	$GLOBALS['amboss_test_as_actions'][ $key ] = array(
		'timestamp' => $timestamp,
		'interval'  => $interval,
	);
	return 1;
}

function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	unset( $args );
	unset( $GLOBALS['amboss_test_as_actions'][ $group . '|' . $hook ] );
}

function register_rest_route( $namespace, $route, $args ) {
	unset( $namespace, $route, $args );
	return true;
}

class Amboss_Test_WP_Error {
	public function get_error_message() {
		return 'error';
	}
}

class WP_REST_Request {
	/** @var string */
	private $body;
	/** @var array<string, string> */
	private $headers;

	/**
	 * @param array<string, string> $headers
	 */
	public function __construct( string $body, array $headers ) {
		$this->body    = $body;
		$this->headers = $headers;
	}

	public function get_body(): string {
		return $this->body;
	}

	public function get_header( string $name ): string {
		return $this->headers[ strtolower( $name ) ] ?? '';
	}
}

class WP_REST_Response {
	/** @var mixed */
	private $data;
	/** @var int */
	private $status;

	/**
	 * @param mixed $data
	 */
	public function __construct( $data, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}

	/**
	 * @return mixed
	 */
	public function get_data() {
		return $this->data;
	}

	public function get_status(): int {
		return $this->status;
	}
}

class WC_Payment_Gateway {
	/** @var string */
	public $id = '';
	/** @var array<string, mixed> */
	public $settings = array();
	/** @var string */
	public $enabled = 'no';
	/** @var array<string, mixed> */
	public $form_fields = array();
	/** @var bool */
	public $has_fields = false;
	/** @var string */
	public $method_title = '';
	/** @var string */
	public $method_description = '';
	/** @var array<int, string> */
	public $supports = array();
	/** @var string */
	public $title = '';
	/** @var string */
	public $description = '';

	public function init_settings(): void {
		$saved          = get_option( 'woocommerce_' . $this->id . '_settings', array() );
		$this->settings = is_array( $saved ) ? $saved : array();
		$this->enabled  = (string) ( $this->settings['enabled'] ?? 'no' );
	}

	/**
	 * @param mixed $empty_value
	 * @return mixed
	 */
	public function get_option( $key, $empty_value = null ) {
		if ( ! array_key_exists( $key, $this->settings ) || '' === $this->settings[ $key ] ) {
			return null === $empty_value ? '' : $empty_value;
		}
		return $this->settings[ $key ];
	}

	public function is_available(): bool {
		return 'yes' === $this->enabled;
	}
}

class WC_Order {
	/** @var int */
	private $id;
	/** @var string */
	private $status;
	/** @var string */
	private $payment_method;
	/** @var array<string, mixed> */
	private $meta;
	/** @var string */
	private $total;
	/** @var bool */
	private $paid;
	/** @var int */
	public $complete_calls = 0;
	/** @var string[] */
	public $notes = array();
	/** @var int */
	public $status_changes = 0;

	/**
	 * @param array<string, mixed> $meta
	 */
	public function __construct( int $id, string $status, string $payment_method, array $meta, string $total = '10.00' ) {
		$this->id             = $id;
		$this->status         = $status;
		$this->payment_method = $payment_method;
		$this->meta           = $meta;
		$this->total          = $total;
		$this->paid           = in_array( $status, array( 'processing', 'completed' ), true );
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_status(): string {
		return $this->status;
	}

	public function get_payment_method(): string {
		return $this->payment_method;
	}

	/**
	 * @param mixed $key
	 * @return mixed
	 */
	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}

	public function get_total(): string {
		return $this->total;
	}

	public function is_paid(): bool {
		return $this->paid;
	}

	/**
	 * @param string|string[] $status
	 */
	public function has_status( $status ): bool {
		return in_array( $this->status, (array) $status, true );
	}

	public function update_status( string $status, string $note = '' ): void {
		if ( $this->status === $status ) {
			return;
		}
		$this->status = $status;
		++$this->status_changes;
		if ( '' !== $note ) {
			$this->notes[] = $note;
		}
		$this->paid = in_array( $status, array( 'processing', 'completed' ), true );
	}

	public function payment_complete( string $transaction_id = '' ): void {
		unset( $transaction_id );
		++$this->complete_calls;
		if ( $this->paid ) {
			return;
		}
		$this->paid   = true;
		$this->status = 'processing';
		++$this->status_changes;
		$this->notes[] = 'Payment complete.';
	}
}

class Amboss_Test_Wpdb {
	/** @var string */
	public $prefix = 'wp_';

	/**
	 * @param mixed ...$args
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	public function prepare( $query, ...$args ) {
		return array( (string) $query, $args );
	}

	/**
	 * @param array{0: string, 1: array<int, mixed>}|string $prepared
	 * @return string|null
	 */
	public function get_var( $prepared ) {
		$query = is_array( $prepared ) ? $prepared[0] : (string) $prepared;
		$args  = is_array( $prepared ) ? $prepared[1] : array();
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			$name = (string) ( $args[0] ?? '' );
			if ( ! empty( $GLOBALS['amboss_test_locks'][ $name ] ) ) {
				return '0';
			}
			$GLOBALS['amboss_test_locks'][ $name ] = true;
			return '1';
		}
		return null;
	}

	/**
	 * @param array{0: string, 1: array<int, mixed>}|string $prepared
	 * @return int
	 */
	public function query( $prepared ) {
		$query = is_array( $prepared ) ? $prepared[0] : (string) $prepared;
		$args  = is_array( $prepared ) ? $prepared[1] : array();
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			$name = (string) ( $args[0] ?? '' );
			unset( $GLOBALS['amboss_test_locks'][ $name ] );
		}
		return 1;
	}
}

class Amboss_Test_WC {
	/** @var Amboss_Test_Gateways */
	private $gateways;

	public function __construct() {
		$this->gateways = new Amboss_Test_Gateways();
	}

	public function payment_gateways(): Amboss_Test_Gateways {
		return $this->gateways;
	}
}

class Amboss_Test_Gateways {
	/**
	 * @return array<string, Amboss_Gateway>
	 */
	public function payment_gateways(): array {
		return array(
			Amboss_Gateway::ID => new Amboss_Gateway(),
		);
	}
}

function amboss_test_put_order( WC_Order $order ): void {
	$GLOBALS['amboss_test_orders'][ $order->get_id() ] = $order;
}

/**
 * @param array<string, mixed> $transaction
 */
function amboss_test_queue_transaction( array $transaction ): void {
	$GLOBALS['amboss_test_http'][] = array(
		'body'     => wp_json_encode(
			array(
				'data' => array(
					'payment' => array(
						'transaction' => array(
							'find_one' => $transaction,
						),
					),
				),
			)
		),
		'response' => array( 'code' => 200 ),
	);
}

/**
 * @param array<string, mixed> $event
 */
function amboss_test_signed_request( array $event, string $secret = 'whsec_test' ): WP_REST_Request {
	$body      = (string) wp_json_encode( $event );
	$timestamp = (string) time();
	$signature = hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	return new WP_REST_Request(
		$body,
		array(
			'x-webhook-signature' => $signature,
			'x-webhook-timestamp' => $timestamp,
		)
	);
}
