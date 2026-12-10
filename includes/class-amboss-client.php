<?php

defined( 'ABSPATH' ) || exit;

/**
 * Minimal client for the Amboss Payments GraphQL API. It covers only what the
 * hosted checkout needs; sends stay in the TypeScript SDK.
 */
final class Amboss_Client {

	private const GET_WALLET = 'query GetWallet($id: String!) {
		payment { wallet { find_one(id: $id) { id environment_id asset { id symbol precision type } } } }
	}';

	private const LIST_CHECKOUT_STYLES = 'query ListCheckoutStyles {
		payment { checkout_style { find_many { id name } } }
	}';

	private const CREATE_RECEIVE = 'mutation CreateReceive($input: CreateReceiveTransactionInput!) {
		payment { transaction { create_receive(input: $input) { id status checkout { id url } } } }
	}';

	// Agent checkout needs the BOLT11 invoice. Human checkout keeps CREATE_RECEIVE.
	private const CREATE_INVOICE = 'mutation CreateInvoice($input: CreateReceiveTransactionInput!) {
		payment { transaction { create_receive(input: $input) { id status payment_request payment_hash expires_at amount { full_amount } } } }
	}';

	private string $api_url;
	private string $api_key;

	public function __construct( string $api_url, string $api_key ) {
		$this->api_url = $api_url;
		$this->api_key = $api_key;
	}

	/**
	 * @return array{id: string, environment_id: string, asset: array{id: string, symbol: string, precision: int, type: string}}
	 */
	public function get_wallet( string $wallet_id ): array {
		$data = $this->request( self::GET_WALLET, array( 'id' => $wallet_id ) );
		return $data['payment']['wallet']['find_one'];
	}

	/**
	 * @return array<int, array{id: string, name: string}>
	 */
	public function list_checkout_styles(): array {
		$data = $this->request( self::LIST_CHECKOUT_STYLES, array() );
		return $data['payment']['checkout_style']['find_many'];
	}

	/**
	 * @param array<string, mixed> $input CreateReceiveTransactionInput.
	 * @return array{id: string, status: string, checkout: array{id: string, url: ?string}|null}
	 */
	public function create_receive( array $input ): array {
		$data = $this->request( self::CREATE_RECEIVE, array( 'input' => $input ) );
		return $data['payment']['transaction']['create_receive'];
	}

	/**
	 * Same receive mutation as create_receive(), selecting the Lightning invoice
	 * instead of the hosted checkout URL.
	 *
	 * @param array<string, mixed> $input CreateReceiveTransactionInput.
	 * @return array<string, mixed>
	 */
	public function create_invoice( array $input ): array {
		self::assert_no_buyer_fields( $input );
		$data = $this->request( self::CREATE_INVOICE, array( 'input' => $input ) );
		return $data['payment']['transaction']['create_receive'];
	}

	/**
	 * Agent invoices use this mutation. Refuse buyer fields and order-key URLs
	 * before the request is sent. Human checkout uses create_receive() instead.
	 *
	 * @param mixed $value
	 */
	private static function assert_no_buyer_fields( $value ): void {
		if ( is_string( $value ) ) {
			if ( false !== strpos( $value, '?key=' ) || false !== strpos( $value, '&key=' ) ) {
				throw new InvalidArgumentException( 'Invoice must not include an order-key URL.' );
			}
			if ( preg_match( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value ) ) {
				throw new InvalidArgumentException( 'Invoice must not include an email address.' );
			}
			return;
		}
		if ( ! is_array( $value ) ) {
			return;
		}

		$forbidden = array(
			'checkout',
			'success_url',
			'return_url',
			'email',
			'phone',
			'first_name',
			'last_name',
			'address',
			'address_1',
			'address_2',
			'billing',
			'shipping',
			'billing_address',
			'shipping_address',
			'customer',
		);
		foreach ( $value as $key => $child ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), $forbidden, true ) ) {
				throw new InvalidArgumentException( 'Invoice must not include buyer details.' );
			}
			self::assert_no_buyer_fields( $child );
		}
	}

	/**
	 * @param array<string, mixed> $variables
	 * @return array<string, mixed>
	 * @throws RuntimeException On transport, HTTP or GraphQL errors.
	 */
	private function request( string $query, array $variables ): array {
		$response = wp_remote_post(
			$this->api_url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'                 => 'application/json',
					'x-api-key'                    => $this->api_key,
					'apollographql-client-name'    => 'amboss-payments-woocommerce',
					'apollographql-client-version' => AMBOSS_VERSION,
				),
				'body'    => wp_json_encode(
					array(
						'query'     => $query,
						// An empty PHP array encodes as [], and GraphQL needs an object.
						'variables' => (object) $variables,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Amboss API request failed: ' . $response->get_error_message() );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['errors'] ) ) {
			throw new RuntimeException( 'Amboss API error: ' . implode( '; ', array_column( $body['errors'], 'message' ) ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status || ! isset( $body['data'] ) ) {
			throw new RuntimeException( "Amboss API returned HTTP {$status}" );
		}

		return $body['data'];
	}
}
