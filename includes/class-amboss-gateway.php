<?php

defined( 'ABSPATH' ) || exit;

/**
 * "Pay with Bitcoin". Owns the settings that Amboss_Cash_App_Gateway shares.
 */
class Amboss_Gateway extends WC_Payment_Gateway {

	public const ID = 'amboss';

	public const SETTINGS_OPTION = 'woocommerce_' . self::ID . '_settings';

	private const API_URL         = 'https://app.amboss.tech/graphql';
	private const DASHBOARD_URL   = 'https://app.amboss.tech/pay';

	// The wallet is looked up once when the settings are saved, so a slow or
	// failing API never delays cart and checkout page loads.
	private const OPTION_WALLET_ASSET   = 'amboss_wallet_asset';
	private const OPTION_ENVIRONMENT_ID = 'amboss_environment_id';

	// A USD store, paid into a BTC or USD stablecoin wallet.
	private const SUPPORTED_CURRENCY    = 'USD';
	private const BTC_ASSET_TYPE        = 'BASE_ASSET';
	private const USD_STABLECOIN_PREFIX = 'USD';

	// The API maximum for asset invoices. The API default is 2 minutes.
	private const STABLECOIN_EXPIRY_SECONDS = 240;

	private const MAX_DISCOUNT_PERCENT = 100;

	protected const OPTION_PAY_WITH_BITCOIN = 'pay_with_bitcoin';
	protected const OPTION_PAY_WITH_CASHAPP = 'pay_with_cashapp';

	// The settings checkbox that shows this gateway at checkout.
	protected const PAYMENT_OPTION = self::OPTION_PAY_WITH_BITCOIN;

	public const META_ATTEMPT        = '_amboss_attempt';
	public const META_TRANSACTION_ID = '_amboss_transaction_id';
	public const META_ORDER_TOTAL    = '_amboss_order_total';

	public function __construct() {
		$this->id                 = static::ID;
		$this->has_fields         = false;
		$this->method_title       = __( 'Bitcoin Lightning', 'amboss-payments' );
		$this->method_description = __( 'Accept Bitcoin Lightning and Cash App payments through the Amboss hosted checkout.', 'amboss-payments' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->payment_title() . self::discount_note();
		$this->description = $this->payment_description();

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public static function is_amboss_method( string $payment_method ): bool {
		return in_array( $payment_method, array( self::ID, Amboss_Cash_App_Gateway::ID ), true );
	}

	public static function discount_percent(): float {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		return (float) ( $settings['discount_percent'] ?? 0 );
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'                     => array(
				'title'   => __( 'Enable', 'amboss-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Amboss Payments', 'amboss-payments' ),
				'default' => 'no',
			),
			self::OPTION_PAY_WITH_BITCOIN => array(
				'title'   => __( 'Payment options', 'amboss-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Pay with Bitcoin / Crypto', 'amboss-payments' ),
				'default' => 'yes',
			),
			self::OPTION_PAY_WITH_CASHAPP => array(
				'type'        => 'checkbox',
				'label'       => __( 'Pay with Cash App', 'amboss-payments' ),
				'default'     => 'yes',
				'description' => __( 'Each option is a separate payment method at checkout. Pay with Cash App opens the checkout with Cash App selected.', 'amboss-payments' ),
			),
			'discount_percent'            => array(
				'title'             => __( 'Discount (%)', 'amboss-payments' ),
				'type'              => 'number',
				'default'           => '0',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) self::MAX_DISCOUNT_PERCENT,
					'step' => '0.01',
				),
				'description'       => __( 'Optional. Customers who pay with Amboss get this percentage off the products. Shipping is not discounted. Set 0 for no discount.', 'amboss-payments' ),
			),
			Amboss_Agent_Settings::OPTION => array(
				'title'       => __( 'AI agents', 'amboss-payments' ),
				'type'        => 'checkbox',
				'label'       => __( 'Let AI agents buy from this store', 'amboss-payments' ),
				'default'     => 'no',
				'description' => __( 'Optional. Lets an AI agent list products and pay with Lightning (L402). Uses the API key, wallet, and webhook on this page. No extra key to paste.', 'amboss-payments' ),
			),
			'api_key'                     => array(
				'title'       => __( 'API key', 'amboss-payments' ),
				'type'        => 'password',
				'description' => sprintf(
					/* translators: %s: link to the API keys page */
					__( 'In the Amboss dashboard, %s. Do not use the presets. Set Environments to "Read", Wallets to "Read" and Payments to "Read + Write". Keep all other permissions at "No access". You can scope the key to the wallet below. Click "Create API Key", then copy the key and paste it here. The key shows only one time.', 'amboss-payments' ),
					$this->dashboard_link( 'api-keys/create', __( 'create an API key', 'amboss-payments' ) )
				),
			),
			'wallet_id'                   => array(
				'title'       => __( 'Wallet ID', 'amboss-payments' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s: link to the wallets page */
					__( 'The wallet that receives the payments. In the Amboss dashboard, %s and open the wallet. Click the "WALLET ID" chip at the top right to copy the ID, then paste it here.', 'amboss-payments' ),
					$this->dashboard_link( 'wallets', __( 'go to Wallets', 'amboss-payments' ) )
				),
			),
			'webhook_secret'              => array(
				'title'       => __( 'Webhook secret', 'amboss-payments' ),
				'type'        => 'password',
				'description' => sprintf(
					/* translators: 1: link to the webhook page, 2: webhook URL */
					__( 'Webhooks tell this store when an order is paid. In the Amboss dashboard, %1$s. In "URL", paste this URL: %2$s Under "Event Types", click "Select all". Click "Create Endpoint", then copy the "Signing secret" and paste it here. The secret shows only one time.', 'amboss-payments' ),
					$this->dashboard_link( 'webhooks/create', __( 'create a webhook endpoint', 'amboss-payments' ) ),
					'<code>' . esc_html( rest_url( Amboss_Webhook::ROUTE_NAMESPACE . Amboss_Webhook::ROUTE ) ) . '</code>'
				),
			),
			// admin_options() fills the options from the API.
			'style_id'                    => array(
				'title'   => __( 'Checkout style', 'amboss-payments' ),
				'type'    => 'select',
				'options' => array( '' => __( 'Amboss default', 'amboss-payments' ) ),
			),
		);
	}

	public function admin_options(): void {
		$this->form_fields['style_id'] = array_merge( $this->form_fields['style_id'], $this->checkout_style_choices() );
		parent::admin_options();
	}

	/**
	 * @param string|null $value Posted value.
	 */
	public function validate_discount_percent_field( string $key, $value ): string {
		$percent = min( max( (float) $value, 0 ), self::MAX_DISCOUNT_PERCENT );
		return wc_format_decimal( $percent, 2, true );
	}

	public function process_admin_options(): bool {
		$saved = parent::process_admin_options();
		if ( class_exists( 'Amboss_Agent' ) ) {
			Amboss_Agent::on_settings_saved( 'yes' === $this->get_option( Amboss_Agent_Settings::OPTION ) );
		}
		delete_option( self::OPTION_WALLET_ASSET );
		delete_option( self::OPTION_ENVIRONMENT_ID );

		if ( 'yes' !== $this->get_option( 'enabled' ) ) {
			return $saved;
		}

		$pay_with_bitcoin = $this->is_option_on( self::OPTION_PAY_WITH_BITCOIN );
		$pay_with_cashapp = $this->is_option_on( self::OPTION_PAY_WITH_CASHAPP );
		if ( ! $pay_with_bitcoin && ! $pay_with_cashapp ) {
			WC_Admin_Settings::add_error( __( 'Amboss: select at least one payment option.', 'amboss-payments' ) );
			return $saved;
		}

		try {
			$wallet = $this->client()->get_wallet( $this->get_option( 'wallet_id' ) );
			$asset  = $wallet['asset'];
			update_option( self::OPTION_WALLET_ASSET, $asset, false );
			update_option( self::OPTION_ENVIRONMENT_ID, $wallet['environment_id'], false );
		} catch ( Throwable $error ) {
			WC_Admin_Settings::add_error( __( 'Amboss: cannot load the wallet. Check the API key and wallet ID.', 'amboss-payments' ) . ' ' . $error->getMessage() );
			return $saved;
		}

		if ( ! ( $this->is_usd_store() && self::accepts_asset( $asset ) ) ) {
			$this->add_asset_error( $asset );
		}

		return $saved;
	}

	public function is_available(): bool {
		$asset = $this->wallet_asset();
		return parent::is_available()
			&& $this->is_option_on( static::PAYMENT_OPTION )
			&& $this->is_configured()
			&& null !== $asset
			&& $this->is_usd_store()
			&& self::accepts_asset( $asset );
	}

	/**
	 * Classic checkout and the Store API (block checkout) both call this method.
	 *
	 * @param int $order_id
	 * @return array{result: string, redirect?: string, bolt11?: string, payment_hash?: string, expires_at?: string, message?: string}
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		// The header only selects this response and the order note. It is not a credential.
		if ( $order instanceof WC_Order && $this->is_agent_checkout() ) {
			return $this->process_agent_payment( $order );
		}

		$attempt = (int) $order->get_meta( self::META_ATTEMPT ) + 1;
		$total   = wc_format_decimal( $order->get_total(), 2 );

		try {
			$transaction = $this->client()->create_receive(
				$this->amount_input( $total, $order->get_currency() ) + array(
					'wallet_id'       => $this->get_option( 'wallet_id' ),
					/* translators: 1: store name, 2: order number */
					'description'     => sprintf( __( '%1$s - Order #%2$s', 'amboss-payments' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $order->get_order_number() ),
					// A new key per attempt: the API returns the existing transaction for a
					// repeated key, even when it has expired or the order total changed.
					'idempotency_key' => "wc-{$order->get_id()}-{$attempt}",
					'metadata'        => wp_json_encode( array( 'wc_order_id' => $order->get_id() ) ),
					'checkout'        => $this->checkout_input( $order ),
				)
			);
		} catch ( Throwable $error ) {
			$this->log_error( "Checkout creation failed for order {$order->get_id()}", $error );
			wc_add_notice( __( 'The payment could not be started. Please try again.', 'amboss-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$checkout_url = $transaction['checkout']['url'] ?? '';
		if ( '' === $checkout_url ) {
			$this->log_error( "No checkout URL for transaction {$transaction['id']}", null );
			wc_add_notice( __( 'The payment could not be started. Please try again.', 'amboss-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$checkout_url = $this->checkout_url( $checkout_url );

		$order->update_meta_data( self::META_ATTEMPT, $attempt );
		$order->update_meta_data( self::META_TRANSACTION_ID, $transaction['id'] );
		$order->update_meta_data( self::META_ORDER_TOTAL, $total );
		/* translators: %s: Amboss transaction ID */
		$order->add_order_note( sprintf( __( 'Amboss checkout created. Transaction %s.', 'amboss-payments' ), $transaction['id'] ) );
		$order->save();

		return array(
			'result'   => 'success',
			'redirect' => $checkout_url,
		);
	}

	/**
	 * Store API checkout for an AI agent: a Lightning invoice and no redirect.
	 * WooCommerce merges this array into payment_result.payment_details.
	 *
	 * @return array{result: string, bolt11?: string, payment_hash?: string, expires_at?: string, message?: string}
	 */
	private function process_agent_payment( WC_Order $order ): array {
		try {
			$this->assert_order_is_agent_buyable( $order );
			$attempt = (int) $order->get_meta( self::META_ATTEMPT ) + 1;
			$invoice = $this->create_agent_invoice(
				$order,
				'wc-' . $order->get_id() . '-' . $attempt,
				Amboss_Agent::INVOICE_TTL_SECONDS
			);
		} catch ( Amboss_Agent_Not_Buyable $error ) {
			wc_add_notice( $error->getMessage(), 'error' );
			return array(
				'result'  => 'failure',
				'message' => $error->getMessage(),
			);
		} catch ( Throwable $error ) {
			$this->log_error( "Agent invoice failed for order {$order->get_id()}", $error );
			wc_add_notice( __( 'The payment could not be started. Please try again.', 'amboss-payments' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$total = wc_format_decimal( $order->get_total(), 2 );
		$order->update_meta_data( self::META_ATTEMPT, $attempt );
		$order->update_meta_data( self::META_TRANSACTION_ID, $invoice['id'] );
		$order->update_meta_data( self::META_ORDER_TOTAL, $total );
		$order->update_meta_data( Amboss_Agent::META_AGENT, 'yes' );
		/* translators: %s: Amboss transaction ID */
		$order->add_order_note( sprintf( __( 'AI agent checkout. Amboss invoice %s. Awaiting Lightning payment.', 'amboss-payments' ), $invoice['id'] ) );
		$order->save();

		return array(
			'result'       => 'success',
			'bolt11'       => $invoice['payment_request'],
			'payment_hash' => $invoice['payment_hash'],
			'expires_at'   => $invoice['expires_at'],
		);
	}

	/**
	 * True only when the merchant enabled agent checkout and this request
	 * sends X-Amboss-Agent. The header value is ignored.
	 */
	private function is_agent_checkout(): bool {
		if ( 'yes' !== $this->get_option( Amboss_Agent_Settings::OPTION ) ) {
			return false;
		}

		$header = '';
		if ( isset( $_SERVER['HTTP_X_AMBOSS_AGENT'] ) ) {
			$header = wp_unslash( $_SERVER['HTTP_X_AMBOSS_AGENT'] );
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_X_AMBOSS_AGENT'] ) ) {
			$header = wp_unslash( $_SERVER['REDIRECT_HTTP_X_AMBOSS_AGENT'] );
		}
		if ( is_array( $header ) ) {
			return false;
		}

		return '' !== trim( (string) $header );
	}

	private function assert_order_is_agent_buyable( WC_Order $order ): void {
		$orders = new Amboss_Agent_Wc_Orders();
		$seen   = false;
		foreach ( $order->get_items() as $item ) {
			$product_id = is_object( $item ) && method_exists( $item, 'get_product_id' ) ? (string) $item->get_product_id() : '';
			if ( '' === $product_id || '0' === $product_id ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			$seen    = true;
			$product = $orders->product( $product_id );
			if ( null === $product ) {
				throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
			}
			Amboss_Agent_Policy::assert_buyable( $product );
		}
		if ( ! $seen ) {
			throw new Amboss_Agent_Not_Buyable( "This product isn't agent-buyable yet." );
		}
	}

	public function webhook_secret(): string {
		return (string) $this->get_option( 'webhook_secret' );
	}

	/**
	 * Lightning invoice for the order's current total.
	 *
	 * Uses the same amount rules as process_payment(): a stablecoin wallet is
	 * charged the exact total in base units, and a BTC wallet is priced by
	 * Amboss from the fiat total. The hosted checkout redirect is left off so
	 * the response is a BOLT11 invoice.
	 *
	 * @return array{id: string, payment_request: string, payment_hash: string, minor_amount: string, precision: int, symbol: string, expires_at: string}
	 */
	public function create_agent_invoice( WC_Order $order, string $idempotency_key, int $expires_in_seconds ): array {
		if ( '' === $idempotency_key || strlen( $idempotency_key ) > 255 ) {
			throw new InvalidArgumentException( 'Idempotency key must be 1 to 255 characters.' );
		}
		if ( $expires_in_seconds < 1 ) {
			throw new InvalidArgumentException( 'Invoice expiry must be at least one second.' );
		}
		if ( ! $this->is_usd_store() ) {
			throw new RuntimeException( 'Agent checkout requires a USD store.' );
		}
		if ( ! $this->is_configured() ) {
			throw new RuntimeException( 'Amboss Payments is not configured.' );
		}

		$this->ensure_wallet_asset();
		$asset = $this->wallet_asset();
		if ( null === $asset || ! self::accepts_asset( $asset ) ) {
			throw new RuntimeException( 'This wallet cannot take payments in a USD store.' );
		}

		$total       = wc_format_decimal( $order->get_total(), 2 );
		$input       = $this->amount_input( $total, $order->get_currency() );
		$sent_expiry = isset( $input['expires_in_seconds'] ) ? (int) $input['expires_in_seconds'] : $expires_in_seconds;
		if ( ! isset( $input['expires_in_seconds'] ) ) {
			$input['expires_in_seconds'] = $expires_in_seconds;
		}

		$input += array(
			'wallet_id'       => $this->get_option( 'wallet_id' ),
			/* translators: 1: store name, 2: order number */
			'description'     => sprintf( __( '%1$s - Order #%2$s', 'amboss-payments' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $order->get_order_number() ),
			'idempotency_key' => $idempotency_key,
			'metadata'        => wp_json_encode(
				array(
					'wc_order_id' => $order->get_id(),
					'source'      => 'agent',
				)
			),
		);
		// No checkout, success_url, or return_url: those carry the order key.
		$this->assert_agent_payload( $input, $order );

		$transaction = $this->client()->create_invoice( $input );
		if ( ! is_array( $transaction ) ) {
			throw new RuntimeException( 'Amboss did not return an invoice.' );
		}
		$payment_request = (string) ( $transaction['payment_request'] ?? '' );
		$payment_hash    = strtolower( (string) ( $transaction['payment_hash'] ?? '' ) );
		$transaction_id  = (string) ( $transaction['id'] ?? '' );
		if ( '' === $transaction_id || '' === $payment_request || ! preg_match( '/^[0-9a-f]{64}$/', $payment_hash ) ) {
			throw new RuntimeException( 'Amboss returned an incomplete invoice.' );
		}

		if ( isset( $input['amount'] ) ) {
			$minor     = (string) $input['amount'];
			$precision = (int) $asset['precision'];
			$returned  = (string) ( $transaction['amount']['full_amount'] ?? '' );
			if ( '' !== $returned && ( strlen( $returned ) !== strlen( $minor ) || ! hash_equals( $minor, $returned ) ) ) {
				throw new RuntimeException( 'Amboss invoiced a different amount than the order total.' );
			}
		} else {
			// The BOLT11 is priced in sats. Bind the token to the USD total.
			$minor     = Amboss_Amounts::to_minor_units( $total, 2 );
			$precision = 2;
		}

		$expires_at = $transaction['expires_at'] ?? null;
		if ( ! is_string( $expires_at ) || '' === $expires_at ) {
			$expires_at = gmdate( 'c', time() + $sent_expiry );
		}

		return array(
			'id'              => $transaction_id,
			'payment_request' => $payment_request,
			'payment_hash'    => $payment_hash,
			'minor_amount'    => $minor,
			'precision'       => $precision,
			'symbol'          => (string) $asset['symbol'],
			'expires_at'      => $expires_at,
		);
	}

	protected function payment_title(): string {
		return __( 'Pay with Bitcoin / Crypto', 'amboss-payments' );
	}

	protected function payment_description(): string {
		return __( 'Pay instantly with Bitcoin over Lightning, or with other crypto. You go to a secure Amboss checkout page to pay.', 'amboss-payments' );
	}

	protected function checkout_url( string $url ): string {
		return $url;
	}

	/**
	 * @param array{symbol: string, type: string} $asset
	 */
	private static function accepts_asset( array $asset ): bool {
		return self::BTC_ASSET_TYPE === $asset['type'] || 0 === strpos( $asset['symbol'], self::USD_STABLECOIN_PREFIX );
	}

	private static function discount_note(): string {
		$percent = self::discount_percent();
		if ( $percent <= 0 ) {
			return '';
		}
		/* translators: %s: discount percentage */
		return ' ' . sprintf( __( '(%s%% off)', 'amboss-payments' ), wc_format_decimal( $percent, 2, true ) );
	}

	/**
	 * Links to a page of the wallet's environment in the Amboss dashboard. Before
	 * the first save the environment is unknown, so it links to the dashboard home.
	 */
	private function dashboard_link( string $page, string $text ): string {
		$environment_id = (string) get_option( self::OPTION_ENVIRONMENT_ID, '' );
		$url            = '' === $environment_id ? self::DASHBOARD_URL : self::DASHBOARD_URL . '/' . rawurlencode( $environment_id ) . '/' . $page;
		return sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $url ), esc_html( $text ) );
	}

	/**
	 * @return array{options: array<string, string>, description: string}
	 */
	private function checkout_style_choices(): array {
		$options  = array( '' => __( 'Amboss default', 'amboss-payments' ) );
		$selected = (string) $this->get_option( 'style_id' );
		if ( '' !== $selected ) {
			// Keeps the saved style selectable when the list cannot load.
			$options[ $selected ] = $selected;
		}

		if ( '' === $this->get_option( 'api_key' ) ) {
			return array(
				'options'     => $options,
				'description' => __( 'Save your API key to choose a checkout style.', 'amboss-payments' ),
			);
		}

		try {
			$styles = $this->client()->list_checkout_styles();
		} catch ( Throwable $error ) {
			return array(
				'options'     => $options,
				'description' => __( 'Cannot load the checkout styles.', 'amboss-payments' ) . ' ' . esc_html( $error->getMessage() ),
			);
		}

		$create_link = $this->dashboard_link( 'checkout/branding/new', __( 'Create a checkout style', 'amboss-payments' ) );
		if ( array() === $styles ) {
			return array(
				'options'     => $options,
				/* translators: %s: link to create a checkout style */
				'description' => sprintf( __( 'You have no checkout styles. %s to add your logo and colors, then reload this page.', 'amboss-payments' ), $create_link ),
			);
		}

		foreach ( $styles as $style ) {
			$options[ $style['id'] ] = $style['name'];
		}
		return array(
			'options'     => $options,
			/* translators: %s: link to create a checkout style */
			'description' => sprintf( __( 'The logo and colors of the checkout page. %s.', 'amboss-payments' ), $create_link ),
		);
	}

	private function is_option_on( string $option ): bool {
		return 'yes' === $this->get_option( $option );
	}

	/**
	 * @param array{symbol: string} $asset
	 */
	private function add_asset_error( array $asset ): void {
		/* translators: 1: wallet asset symbol, 2: store currency */
		WC_Admin_Settings::add_error( sprintf( __( 'Amboss: a %1$s wallet cannot take payments in a store priced in %2$s.', 'amboss-payments' ), $asset['symbol'], get_woocommerce_currency() ) );
	}

	/**
	 * A USD stablecoin wallet gets the exact amount in its base units, which the
	 * live API accepts. A BTC wallet needs fiat_amount, so Amboss prices it.
	 *
	 * @return array<string, mixed>
	 */
	private function amount_input( string $total, string $currency ): array {
		$asset = $this->wallet_asset();
		if ( null === $asset ) {
			throw new RuntimeException( 'The wallet asset is not known. Save the Amboss settings again.' );
		}

		if ( self::BTC_ASSET_TYPE === $asset['type'] ) {
			return array(
				'fiat_amount' => array(
					'amount'   => $total,
					'currency' => $currency,
				),
			);
		}

		return array(
			'amount'             => Amboss_Amounts::to_minor_units( $total, (int) $asset['precision'] ),
			'expires_in_seconds' => self::STABLECOIN_EXPIRY_SECONDS,
		);
	}

	/**
	 * Hosted-checkout URLs for a human shopper. success_url and return_url include
	 * the WooCommerce order key. Agent invoices must not call this method.
	 *
	 * @return array<string, string>
	 */
	private function checkout_input( WC_Order $order ): array {
		$input = array(
			'success_url' => $this->get_return_url( $order ),
			'return_url'  => $order->get_checkout_payment_url(),
		);

		$style_id = (string) $this->get_option( 'style_id' );
		if ( '' !== $style_id ) {
			$input['style_id'] = $style_id;
		}

		return $input;
	}

	private function is_configured(): bool {
		return '' !== $this->get_option( 'api_key' )
			&& '' !== $this->get_option( 'wallet_id' )
			&& '' !== $this->get_option( 'webhook_secret' );
	}

	private function is_usd_store(): bool {
		return self::SUPPORTED_CURRENCY === get_woocommerce_currency();
	}

	/**
	 * @return array{id: string, symbol: string, precision: int, type: string}|null
	 */
	private function wallet_asset(): ?array {
		$asset = get_option( self::OPTION_WALLET_ASSET );
		return is_array( $asset ) ? $asset : null;
	}

	private function ensure_wallet_asset(): void {
		if ( null !== $this->wallet_asset() ) {
			return;
		}
		$wallet = $this->client()->get_wallet( $this->get_option( 'wallet_id' ) );
		update_option( self::OPTION_WALLET_ASSET, $wallet['asset'], false );
	}

	private function client(): Amboss_Client {
		return new Amboss_Client( self::API_URL, $this->get_option( 'api_key' ) );
	}

	/**
	 * The invoice body may contain the amount, the wallet, the store name, the
	 * order number, and metadata (wc_order_id, source). Nothing else about the buyer.
	 *
	 * @param array<string, mixed> $input
	 */
	private function assert_agent_payload( array $input, WC_Order $order ): void {
		$encoded = wp_json_encode( $input );
		if ( ! is_string( $encoded ) ) {
			throw new RuntimeException( 'Agent invoice payload could not be encoded.' );
		}
		if ( false !== strpos( $encoded, '?key=' ) || false !== strpos( $encoded, '&key=' ) ) {
			throw new RuntimeException( 'Agent invoice must not include an order-key URL.' );
		}

		$store       = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$description = (string) ( $input['description'] ?? '' );
		// Names are checked outside the "Store - Order #N" description, so a
		// last name of "Order" does not collide with that sentence.
		$outside = str_replace( $description, '', $encoded );
		$fields  = array(
			array( (string) $order->get_billing_email(), $encoded ),
			array( (string) $order->get_billing_phone(), $encoded ),
			array( (string) $order->get_billing_address_1(), $encoded ),
			array( (string) $order->get_billing_address_2(), $encoded ),
			array( (string) $order->get_shipping_address_1(), $encoded ),
			array( (string) $order->get_shipping_address_2(), $encoded ),
			array( (string) $order->get_billing_city(), $outside ),
			array( (string) $order->get_shipping_city(), $outside ),
			array( (string) $order->get_order_key(), $encoded ),
			array( (string) $order->get_billing_first_name(), $outside ),
			array( (string) $order->get_billing_last_name(), $outside ),
			array( (string) $order->get_shipping_first_name(), $outside ),
			array( (string) $order->get_shipping_last_name(), $outside ),
		);
		foreach ( $fields as $field ) {
			$needle   = trim( $field[0] );
			$haystack = $field[1];
			if ( strlen( $needle ) < 4 || ( '' !== $store && false !== strpos( $store, $needle ) ) ) {
				continue;
			}
			if ( false !== strpos( $haystack, $needle ) ) {
				throw new RuntimeException( 'Agent invoice must not include buyer details.' );
			}
		}
	}

	private function log_error( string $message, ?Throwable $error ): void {
		wc_get_logger()->error(
			$error ? "{$message}: {$error->getMessage()}" : $message,
			array( 'source' => self::ID )
		);
	}
}
