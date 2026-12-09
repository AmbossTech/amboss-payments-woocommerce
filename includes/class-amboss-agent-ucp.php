<?php
/**
 * Universal Commerce Protocol (2026-08-25) for the agent catalog.
 *
 * Discovery (/.well-known/ucp, /agents.md, /llms.txt, and the MCP route) is
 * served only when the agent catalog is on and the merchant has opted into
 * the directory. The MCP tools call Amboss_Agent_Api, so quotes, stock holds,
 * invoices, replay, and rate limits stay on the existing paths.
 *
 * Agent profile URLs are accepted and not fetched. Fetching them would be an
 * SSRF and a latency cost, and Shopify-built agents still need a working
 * catalog when the header is missing.
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce core UCP, planned for 11.4 (December 15, 2026).
 *
 * As of December 9, 2026 the core API is not published. There is no class,
 * function, or REST route to call. This detector watches the names below and
 * a filter. When any of them exists, this plugin does not register
 * /.well-known/ucp or the MCP tools.
 *
 * TODO: When WooCommerce publishes the payment-handler extension point,
 * replace the function_exists checks in register_payment_handler() with that
 * API. Until then Lightning is registered only if one of the guessed
 * functions exists.
 */
final class Amboss_Agent_Ucp_Core {

	/**
	 * @return string[]
	 */
	public static function class_signals(): array {
		return array(
			'WC_UCP',
			'WC_UCP_Controller',
			'Automattic\\WooCommerce\\Internal\\UCP\\Ucp',
			'Automattic\\WooCommerce\\Internal\\UCP\\UcpController',
			'Automattic\\WooCommerce\\Internal\\AgenticCommerce\\Ucp',
			'Automattic\\WooCommerce\\StoreApi\\Routes\\V1\\Ucp',
		);
	}

	/**
	 * @return string[]
	 */
	public static function function_signals(): array {
		return array(
			'wc_ucp_register_payment_handler',
			'woocommerce_register_ucp_payment_handler',
		);
	}

	/**
	 * @return string[]
	 */
	public static function route_signals(): array {
		return array(
			'/wc/ucp',
			'/wc/v3/ucp',
			'/woocommerce/ucp',
		);
	}

	public static function present(): bool {
		foreach ( self::class_signals() as $class ) {
			if ( class_exists( $class ) ) {
				return true;
			}
		}
		foreach ( self::function_signals() as $function ) {
			if ( function_exists( $function ) ) {
				return true;
			}
		}
		if ( function_exists( 'rest_get_server' ) ) {
			$server = rest_get_server();
			if ( is_object( $server ) && method_exists( $server, 'get_routes' ) ) {
				$routes = $server->get_routes();
				if ( is_array( $routes ) ) {
					foreach ( self::route_signals() as $route ) {
						if ( isset( $routes[ $route ] ) ) {
							return true;
						}
					}
				}
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			return (bool) apply_filters( 'amboss_woocommerce_ucp_active', false );
		}

		return false;
	}

	/**
	 * Best-effort Lightning registration on core, if core exposes a function.
	 * No-op when the API has not been published.
	 */
	public static function register_payment_handler(): void {
		$handler = Amboss_Agent_Ucp::handler_declaration();
		if ( function_exists( 'wc_ucp_register_payment_handler' ) ) {
			wc_ucp_register_payment_handler( $handler );
		}
		if ( function_exists( 'woocommerce_register_ucp_payment_handler' ) ) {
			woocommerce_register_ucp_payment_handler( Amboss_Agent_Ucp::HANDLER_ID, $handler );
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'woocommerce_ucp_register_payment_handlers', $handler );
		}
	}
}

/**
 * Store facts for the profile and agents.md. No buyer data.
 */
final class Amboss_Agent_Ucp_Store {

	/**
	 * @return array<string, mixed>
	 */
	public static function current(): array {
		$meta = array();
		if ( class_exists( 'Amboss_Agent_Wc_Orders' ) ) {
			$meta = ( new Amboss_Agent_Wc_Orders() )->catalog_meta();
		}
		$categories = is_array( $meta['categories'] ?? null ) ? $meta['categories'] : array();

		return array(
			'name'        => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '',
			'home_url'    => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
			'profile_url' => function_exists( 'home_url' ) ? (string) home_url( '/.well-known/ucp' ) : '',
			'mcp_url'     => function_exists( 'rest_url' ) ? (string) rest_url( 'amboss-agent/v1/ucp/mcp' ) : '',
			'currency'    => (string) ( $meta['currency'] ?? 'USD' ),
			'categories'  => $categories,
			'policies'    => self::policies(),
		);
	}

	/**
	 * @return array<int, array{type: string, title: string, url: string, text: string}>
	 */
	private static function policies(): array {
		$rows = array(
			self::policy( 'privacy_policy', 'Privacy policy', self::privacy_page_id(), function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '' ),
			self::policy( 'terms_of_service', 'Terms of service', self::option_page_id( 'woocommerce_terms_page_id' ), '' ),
			self::policy( 'refund_policy', 'Refund policy', self::option_page_id( 'woocommerce_refund_returns_page_id' ), '' ),
			self::policy( 'shipping_policy', 'Shipping policy', self::page_id_by_path( array( 'shipping-policy', 'shipping' ) ), '' ),
		);
		$policies = array();
		foreach ( $rows as $row ) {
			if ( '' === $row['url'] && '' === $row['text'] ) {
				continue;
			}
			$policies[] = $row;
		}

		return $policies;
	}

	/**
	 * @return array{type: string, title: string, url: string, text: string}
	 */
	private static function policy( string $type, string $title, int $page_id, string $url ): array {
		if ( '' === $url && $page_id > 0 && function_exists( 'get_permalink' ) ) {
			$permalink = get_permalink( $page_id );
			$url       = is_string( $permalink ) ? $permalink : '';
		}

		return array(
			'type'  => $type,
			'title' => $title,
			'url'   => $url,
			'text'  => self::page_text( $page_id ),
		);
	}

	private static function privacy_page_id(): int {
		return self::option_page_id( 'wp_page_for_privacy_policy' );
	}

	private static function option_page_id( string $option ): int {
		if ( ! function_exists( 'get_option' ) ) {
			return 0;
		}
		$id = (int) get_option( $option, 0 );
		if ( $id > 0 ) {
			return $id;
		}
		if ( 'woocommerce_refund_returns_page_id' === $option ) {
			return self::page_id_by_path( array( 'refund_returns', 'refund-and-returns', 'refund-policy' ) );
		}

		return 0;
	}

	/**
	 * @param string[] $paths
	 */
	private static function page_id_by_path( array $paths ): int {
		if ( ! function_exists( 'get_page_by_path' ) ) {
			return 0;
		}
		foreach ( $paths as $path ) {
			$page = get_page_by_path( $path );
			if ( is_object( $page ) && isset( $page->ID ) ) {
				return (int) $page->ID;
			}
		}

		return 0;
	}

	private static function page_text( int $page_id ): string {
		if ( $page_id < 1 || ! function_exists( 'get_post' ) ) {
			return '';
		}
		$post = get_post( $page_id );
		if ( ! is_object( $post ) || ! isset( $post->post_content ) ) {
			return '';
		}
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $post->post_content ) : strip_tags( (string) $post->post_content );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		if ( strlen( $text ) > 2000 ) {
			$text = substr( $text, 0, 2000 );
		}

		return $text;
	}
}

/**
 * MCP endpoint and UCP documents.
 */
final class Amboss_Agent_Ucp {

	public const VERSION = '2026-08-25';

	public const HANDLER_KEY = 'dev.amboss.lightning_l402';

	public const HANDLER_ID = 'lightning_l402';

	/** @var Amboss_Agent_Api */
	private $api;

	/** @var array<string, mixed> */
	private $store;

	/** @var string */
	private $ip = '127.0.0.1';

	/**
	 * @param array<string, mixed> $store
	 */
	public function __construct( Amboss_Agent_Api $api, array $store ) {
		$this->api   = $api;
		$this->store = $store;
	}

	/**
	 * 404 unless the catalog is on, the directory opt-in is on, and WooCommerce
	 * core is not already serving UCP.
	 */
	public static function discovery_status( bool $enabled, bool $directory ): int {
		if ( Amboss_Agent_Ucp_Core::present() || ! $enabled || ! $directory ) {
			return 404;
		}

		return 200;
	}

	/**
	 * @param array<string, mixed> $store
	 * @return array<string, mixed>
	 */
	public static function profile( array $store ): array {
		$mcp = (string) ( $store['mcp_url'] ?? '' );

		return array(
			'ucp' => array(
				'version'          => self::VERSION,
				'services'         => array(
					'dev.ucp.shopping' => array(
						self::service( $mcp, 'https://ucp.dev/2026-08-25/services/shopping/mcp.openrpc.json' ),
					),
					'dev.ucp.common'   => array(
						self::service( $mcp, 'https://ucp.dev/2026-08-25/services/common/mcp.openrpc.json' ),
					),
				),
				'capabilities'     => self::capability_advertisement(),
				'payment_handlers' => self::handler_registry(),
			),
		);
	}

	/**
	 * Same document for /agents.md and /llms.txt.
	 *
	 * @param array<string, mixed> $store
	 */
	public static function agents_markdown( array $store ): string {
		$name = trim( (string) ( $store['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = 'This store';
		}
		$categories = array();
		foreach ( is_array( $store['categories'] ?? null ) ? $store['categories'] : array() as $category ) {
			if ( is_array( $category ) && '' !== (string) ( $category['name'] ?? '' ) ) {
				$categories[] = (string) $category['name'];
			}
		}
		$category_line = array() === $categories ? 'No categories are listed yet.' : 'Categories: ' . implode( ', ', $categories ) . '.';

		$lines   = array();
		$lines[] = '# ' . $name;
		$lines[] = '';
		$lines[] = 'Agents can browse and buy with the Universal Commerce Protocol, version ' . self::VERSION . '.';
		$lines[] = '';
		$lines[] = '- Profile: ' . (string) ( $store['profile_url'] ?? '' );
		$lines[] = '- MCP endpoint: ' . (string) ( $store['mcp_url'] ?? '' );
		$lines[] = '';
		$lines[] = $category_line;
		$lines[] = '';
		$lines[] = 'Payment is Bitcoin Lightning (`' . self::HANDLER_ID . '`). `complete_checkout` returns a macaroon and a BOLT11 invoice. Pay the invoice, then call `complete_checkout` again with the credential `macaroon:preimage`.';
		$lines[] = '';
		$lines[] = 'Lightning invoices are issued by Amboss, the store\'s Lightning payment provider.';
		$lines[] = '';
		$lines[] = 'Policies:';
		$policies = is_array( $store['policies'] ?? null ) ? $store['policies'] : array();
		if ( array() === $policies ) {
			$lines[] = '- This store has not published a policy page.';
		}
		foreach ( $policies as $policy ) {
			if ( ! is_array( $policy ) ) {
				continue;
			}
			$lines[] = '- ' . (string) ( $policy['title'] ?? 'Policy' ) . ': ' . (string) ( $policy['url'] ?? '' );
		}
		$lines[] = '';

		return implode( "\n", $lines );
	}

	/**
	 * @param array<string, string> $config
	 * @return array<string, mixed>
	 */
	public static function handler_declaration( array $config = array() ): array {
		return array(
			'id'                     => self::HANDLER_ID,
			'version'                => self::VERSION,
			'spec'                   => 'https://ucp.dev/2026-08-25/specification/payment/guide/',
			'schema'                 => 'https://ucp.dev/2026-08-25/schemas/payment_handler.json',
			'available_instruments'  => array(
				array( 'type' => self::HANDLER_ID ),
			),
			'config'                 => array_merge(
				array(
					'instrument' => self::HANDLER_ID,
					'credential' => 'macaroon:preimage',
				),
				$config
			),
		);
	}

	/**
	 * @param array<string, string> $config
	 * @return array<string, mixed>
	 */
	public static function handler_registry( array $config = array() ): array {
		return array(
			self::HANDLER_KEY => array( self::handler_declaration( $config ) ),
		);
	}

	public function handle_body( string $raw, string $ip, string $ucp_agent_header = '' ): Amboss_Agent_Http {
		unset( $ucp_agent_header );
		$this->ip = '' === $ip ? '127.0.0.1' : $ip;
		$decoded  = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return $this->rpc_error( null, -32700, 'Parse error', 400 );
		}

		return $this->handle_message( $decoded );
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @param int|string|null      $id
	 */
	public function call( string $tool, array $arguments, $id = 1, string $ip = '203.0.113.10' ): Amboss_Agent_Http {
		$this->ip = $ip;

		return $this->handle_message(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => $tool,
					'arguments' => $arguments,
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $message
	 */
	private function handle_message( array $message ): Amboss_Agent_Http {
		$id     = array_key_exists( 'id', $message ) ? $message['id'] : null;
		$method = (string) ( $message['method'] ?? '' );
		if ( '' === $method ) {
			return $this->rpc_error( $id, -32600, 'Invalid Request', 400 );
		}
		if ( ! array_key_exists( 'id', $message ) || 0 === strpos( $method, 'notifications/' ) ) {
			return new Amboss_Agent_Http( 202, array() );
		}

		if ( 'initialize' === $method ) {
			$requested = '';
			if ( isset( $message['params'] ) && is_array( $message['params'] ) ) {
				$requested = (string) ( $message['params']['protocolVersion'] ?? '' );
			}
			$version = in_array( $requested, array( '2025-06-18', '2025-03-26', '2024-11-05' ), true ) ? $requested : '2025-06-18';

			return $this->rpc_result(
				$id,
				array(
					'protocolVersion' => $version,
					'capabilities'    => array( 'tools' => (object) array() ),
					'serverInfo'      => array(
						'name'    => 'amboss-woocommerce-ucp',
						'version' => self::VERSION,
					),
				)
			);
		}
		if ( 'ping' === $method ) {
			return $this->rpc_result( $id, (object) array() );
		}
		if ( 'tools/list' === $method ) {
			return $this->rpc_result( $id, array( 'tools' => self::tool_definitions() ) );
		}
		if ( 'tools/call' !== $method ) {
			return $this->rpc_error( $id, -32601, 'Method not found', 404 );
		}

		$params    = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();
		$name      = (string) ( $params['name'] ?? '' );
		$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
		// Present profile URLs are ignored on purpose. See the file header.
		unset( $arguments['meta'] );

		switch ( $name ) {
			case 'search_catalog':
				return $this->search_catalog( $id, $arguments );
			case 'lookup_catalog':
				return $this->lookup_catalog( $id, $arguments );
			case 'get_product':
				return $this->get_product( $id, $arguments );
			case 'create_cart':
				return $this->create_cart( $id, $arguments, false );
			case 'get_cart':
				return $this->get_cart( $id, $arguments );
			case 'update_cart':
				return $this->create_cart( $id, $arguments, true );
			case 'cancel_cart':
				return $this->cancel_cart( $id, $arguments );
			case 'create_checkout':
				return $this->create_checkout( $id, $arguments );
			case 'get_checkout':
				return $this->get_checkout( $id, $arguments );
			case 'update_checkout':
				return $this->update_checkout( $id, $arguments );
			case 'complete_checkout':
				return $this->complete_checkout( $id, $arguments );
			case 'cancel_checkout':
				return $this->cancel_checkout( $id, $arguments );
			case 'get_order':
				return $this->get_order( $id, $arguments );
			case 'ask_business':
				return $this->ask_business( $id, $arguments );
			default:
				return $this->rpc_error( $id, -32602, 'Unknown tool', 400 );
		}
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function search_catalog( $id, array $arguments ): Amboss_Agent_Http {
		$catalog    = $this->object_arg( $arguments, 'catalog' );
		$query      = trim( (string) ( $catalog['query'] ?? '' ) );
		$filters    = isset( $catalog['filters'] ) && is_array( $catalog['filters'] ) ? $catalog['filters'] : array();
		$pagination = isset( $catalog['pagination'] ) && is_array( $catalog['pagination'] ) ? $catalog['pagination'] : array();
		$loaded = $this->load_catalog();
		if ( $loaded instanceof Amboss_Agent_Http ) {
			if ( 429 === $loaded->status || 503 === $loaded->status ) {
				return $this->from_transport( $id, $loaded );
			}

			return $this->outcome(
				$id,
				array( 'dev.ucp.shopping.catalog.search' ),
				array( $this->message( 'error', (string) ( $loaded->body['error'] ?? 'error' ), (string) ( $loaded->body['message'] ?? 'Catalog is not available.' ), 'unrecoverable' ) )
			);
		}

		$matched = array();
		foreach ( $loaded as $product ) {
			if ( ! $this->passes_filters( $product, $query, $filters ) ) {
				continue;
			}
			$matched[] = $this->ucp_product( $product );
		}

		$offset = $this->cursor_offset( isset( $pagination['cursor'] ) ? (string) $pagination['cursor'] : '' );
		$limit  = $this->page_limit( $pagination['limit'] ?? null );
		$slice  = array_slice( $matched, $offset, $limit );
		$next   = $offset + count( $slice );
		$page   = array(
			'has_next_page' => $next < count( $matched ),
			'total_count'   => count( $matched ),
		);
		if ( $next < count( $matched ) ) {
			$page['cursor'] = $this->cursor( $next );
		}

		return $this->tool(
			$id,
			array(
				'ucp'        => $this->envelope( array( 'dev.ucp.shopping.catalog.search' ) ),
				'products'   => $slice,
				'pagination' => $page,
			)
		);
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function lookup_catalog( $id, array $arguments ): Amboss_Agent_Http {
		$catalog = $this->object_arg( $arguments, 'catalog' );
		$ids     = isset( $catalog['ids'] ) && is_array( $catalog['ids'] ) ? $catalog['ids'] : array();
		if ( array() === $ids ) {
			return $this->rpc_error( $id, -32602, 'catalog.ids is required', 400 );
		}

		$products = array();
		$missing  = array();
		$seen     = array();
		foreach ( $ids as $raw ) {
			$product_id = trim( (string) $raw );
			if ( '' === $product_id || isset( $seen[ $product_id ] ) ) {
				continue;
			}
			$seen[ $product_id ] = true;
			$found               = $this->load_product( $product_id );
			if ( null === $found ) {
				$missing[] = $product_id;
				continue;
			}
			$products[] = $this->ucp_product( $found );
		}

		$body = array(
			'ucp'      => $this->envelope( array( 'dev.ucp.shopping.catalog.lookup' ) ),
			'products' => $products,
		);
		if ( array() !== $missing ) {
			$body['messages'] = array();
			foreach ( $missing as $product_id ) {
				$body['messages'][] = array(
					'type'    => 'info',
					'code'    => 'not_found',
					'content' => $product_id,
				);
			}
		}

		return $this->tool( $id, $body );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function get_product( $id, array $arguments ): Amboss_Agent_Http {
		$catalog    = $this->object_arg( $arguments, 'catalog' );
		$product_id = trim( (string) ( $catalog['id'] ?? $arguments['id'] ?? '' ) );
		if ( '' === $product_id ) {
			return $this->rpc_error( $id, -32602, 'catalog.id is required', 400 );
		}
		$found = $this->load_product( $product_id );
		if ( null === $found ) {
			return $this->outcome(
				$id,
				array( 'dev.ucp.shopping.catalog.lookup' ),
				array(
					array(
						'type'     => 'error',
						'code'     => 'not_found',
						'severity' => 'unrecoverable',
						'content'  => 'Product not found.',
					),
				)
			);
		}

		return $this->tool(
			$id,
			array(
				'ucp'     => $this->envelope( array( 'dev.ucp.shopping.catalog.lookup' ) ),
				'product' => $this->ucp_product( $found ),
			)
		);
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function create_cart( $id, array $arguments, bool $replace ): Amboss_Agent_Http {
		$cart = $this->object_arg( $arguments, 'cart' );
		if ( $replace ) {
			$existing = trim( (string) ( $arguments['id'] ?? $cart['id'] ?? '' ) );
			if ( '' === $existing ) {
				return $this->rpc_error( $id, -32602, 'id is required', 400 );
			}
			$known = $this->api->read_quote( $existing );
			if ( 200 !== $known->status && 'quote_expired' !== (string) ( $known->body['error'] ?? '' ) ) {
				return $this->outcome(
					$id,
					array( 'dev.ucp.shopping.cart' ),
					array( $this->message( 'error', 'not_found', 'Cart not found.', 'unrecoverable' ) )
				);
			}
		}

		$items   = $this->line_items( $cart );
		$address = $this->cart_address( $cart );
		if ( array() === $items ) {
			return $this->outcome(
				$id,
				array( 'dev.ucp.shopping.cart' ),
				array( $this->message( 'error', 'invalid_request', 'At least one line item is required.', 'recoverable' ) )
			);
		}

		$body = array( 'items' => $items );
		if ( null !== $address ) {
			$body['shipping_address'] = $address;
		}
		$quote = $this->api->handle( new Amboss_Agent_Request( 'POST', 'quote', $body, array(), $this->ip ) );
		if ( 429 === $quote->status || 503 === $quote->status ) {
			return $this->from_transport( $id, $quote );
		}
		if ( 200 !== $quote->status ) {
			return $this->outcome(
				$id,
				array( 'dev.ucp.shopping.cart' ),
				array( $this->message( 'error', (string) ( $quote->body['error'] ?? 'not_agent_buyable' ), (string) ( $quote->body['message'] ?? 'Cart could not be priced.' ), 'recoverable' ) )
			);
		}

		return $this->tool( $id, $this->cart_body( $quote->body, $items ) );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function get_cart( $id, array $arguments ): Amboss_Agent_Http {
		$cart_id = trim( (string) ( $arguments['id'] ?? '' ) );
		$quote   = $this->api->read_quote( $cart_id );
		if ( 200 !== $quote->status ) {
			return $this->outcome(
				$id,
				array( 'dev.ucp.shopping.cart' ),
				array( $this->message( 'error', 'not_found', 'Cart not found or has expired.', 'unrecoverable' ) )
			);
		}
		$quote->body['quote_id']   = $cart_id;
		$quote->body['expires_at'] = gmdate( 'c', (int) ( $quote->body['expires_at'] ?? 0 ) );

		return $this->tool( $id, $this->cart_body( $quote->body, is_array( $quote->body['items'] ?? null ) ? $quote->body['items'] : array() ) );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function cancel_cart( $id, array $arguments ): Amboss_Agent_Http {
		$got = $this->get_cart( $id, $arguments );
		if ( 200 !== $got->status ) {
			return $got;
		}
		$content = isset( $got->body['result']['structuredContent'] ) && is_array( $got->body['result']['structuredContent'] )
			? $got->body['result']['structuredContent']
			: array();
		if ( isset( $content['ucp']['status'] ) && 'error' === $content['ucp']['status'] ) {
			return $got;
		}
		$content['messages'] = array(
			$this->message( 'info', 'canceled', 'The cart was canceled. This store keeps no cart session; the signed quote expires on its own.', '' ),
		);

		return $this->tool( $id, $content );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function create_checkout( $id, array $arguments ): Amboss_Agent_Http {
		$checkout = $this->object_arg( $arguments, 'checkout' );
		$items    = $this->line_items( $checkout );
		$buyer    = isset( $checkout['buyer'] ) && is_array( $checkout['buyer'] ) ? $checkout['buyer'] : array();
		$email    = trim( (string) ( $buyer['email'] ?? $checkout['email'] ?? '' ) );
		$address  = $this->destination( $checkout );
		$body     = array(
			'email' => $email,
			'items' => $items,
		);
		if ( null !== $address ) {
			if ( '' === $address['first_name'] && '' !== (string) ( $buyer['first_name'] ?? '' ) ) {
				$address['first_name'] = (string) $buyer['first_name'];
			}
			if ( '' === $address['last_name'] && '' !== (string) ( $buyer['last_name'] ?? '' ) ) {
				$address['last_name'] = (string) $buyer['last_name'];
			}
			$body['shipping_address'] = $address;
		}
		$quote_id = trim( (string) ( $checkout['quote_id'] ?? $arguments['cart_id'] ?? '' ) );
		if ( '' !== $quote_id ) {
			$body['quote_id'] = $quote_id;
		}

		$result = $this->api->handle( new Amboss_Agent_Request( 'POST', 'checkout', $body, array(), $this->ip ) );
		if ( 402 !== $result->status ) {
			return $this->checkout_failure( $id, $result );
		}

		$facts = $this->api->order_facts( (string) $result->body['order_id'], (string) $result->body['order_token'] );
		$view  = $this->checkout_view( 200 === $facts->status ? $facts->body : $result->body, false );
		if ( '' !== $email ) {
			$view['buyer'] = array( 'email' => $email );
		}
		if ( null !== $address ) {
			$view['fulfillment'] = $this->fulfillment_echo( $address, $view['line_items'] );
		}

		return $this->tool( $id, $view );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function get_checkout( $id, array $arguments ): Amboss_Agent_Http {
		$facts = $this->require_order( $arguments );
		if ( $facts instanceof Amboss_Agent_Http ) {
			return $this->order_failure( $id, $facts, array( 'dev.ucp.shopping.checkout' ) );
		}

		return $this->tool( $id, $this->checkout_view( $facts, false ) );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function update_checkout( $id, array $arguments ): Amboss_Agent_Http {
		$facts = $this->require_order( $arguments );
		if ( $facts instanceof Amboss_Agent_Http ) {
			return $this->order_failure( $id, $facts, array( 'dev.ucp.shopping.checkout' ) );
		}
		if ( 'pending' !== (string) ( $facts['status'] ?? '' ) ) {
			$view             = $this->checkout_view( $facts, false );
			$view['messages'] = array( $this->message( 'error', 'order_closed', 'This checkout can no longer be changed.', 'unrecoverable' ) );

			return $this->tool( $id, $view );
		}

		$canceled = $this->api->cancel_pending( (string) $facts['order_id'], (string) $facts['order_token'] );
		if ( 200 !== $canceled->status ) {
			return $this->checkout_failure( $id, $canceled );
		}

		return $this->create_checkout( $id, $arguments );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function complete_checkout( $id, array $arguments ): Amboss_Agent_Http {
		$facts = $this->require_order( $arguments );
		if ( $facts instanceof Amboss_Agent_Http ) {
			return $this->order_failure( $id, $facts, array( 'dev.ucp.shopping.checkout' ) );
		}

		$credential = $this->credential( $arguments );
		if ( '' === $credential ) {
			$challenge = $this->api->payment_challenge( (string) $facts['order_id'], (string) $facts['order_token'] );
			if ( 402 === $challenge->status ) {
				$view = $this->checkout_view( $facts, true, $challenge->body );
				$http = $this->tool( $id, $view );
				if ( isset( $challenge->headers['WWW-Authenticate'] ) ) {
					$http->headers['WWW-Authenticate'] = $challenge->headers['WWW-Authenticate'];
				}

				return $http;
			}
			if ( 200 === $challenge->status ) {
				$again = $this->api->order_facts( (string) $facts['order_id'], (string) $facts['order_token'] );

				return $this->tool( $id, $this->checkout_view( 200 === $again->status ? $again->body : $facts, false ) );
			}

			return $this->checkout_failure( $id, $challenge );
		}

		$paid = $this->api->handle(
			new Amboss_Agent_Request(
				'POST',
				'checkout',
				array(),
				array( 'Authorization' => 'L402 ' . $credential ),
				$this->ip
			)
		);
		if ( 200 !== $paid->status ) {
			if ( 401 === $paid->status ) {
				return $this->outcome(
					$id,
					array( 'dev.ucp.shopping.checkout' ),
					array( $this->message( 'error', 'payment_failed', (string) ( $paid->body['message'] ?? 'The L402 token was rejected.' ), 'recoverable' ) )
				);
			}

			return $this->checkout_failure( $id, $paid );
		}

		$again = $this->api->order_facts( (string) $paid->body['order_id'], (string) $paid->body['order_token'] );
		$view  = $this->checkout_view( 200 === $again->status ? $again->body : $paid->body, false );
		$view['order'] = array(
			'id'            => (string) $paid->body['order_id'],
			'permalink_url' => $this->continue_url(),
		);

		return $this->tool( $id, $view );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function cancel_checkout( $id, array $arguments ): Amboss_Agent_Http {
		$facts = $this->require_order( $arguments );
		if ( $facts instanceof Amboss_Agent_Http ) {
			return $this->order_failure( $id, $facts, array( 'dev.ucp.shopping.checkout' ) );
		}
		$canceled = $this->api->cancel_pending( (string) $facts['order_id'], (string) $facts['order_token'] );
		if ( 200 !== $canceled->status ) {
			return $this->checkout_failure( $id, $canceled );
		}
		$again = $this->api->order_facts( (string) $facts['order_id'], (string) $facts['order_token'] );

		return $this->tool( $id, $this->checkout_view( 200 === $again->status ? $again->body : $facts, false ) );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function get_order( $id, array $arguments ): Amboss_Agent_Http {
		$facts = $this->require_order( $arguments );
		if ( $facts instanceof Amboss_Agent_Http ) {
			return $this->order_failure( $id, $facts, array( 'dev.ucp.shopping.order' ) );
		}

		$line_items  = $this->order_lines( $facts );
		$expected    = $this->expectation_lines( $line_items );
		$currency    = (string) ( $facts['currency'] ?? 'USD' );
		foreach ( $line_items as $index => $line ) {
			$quantity  = (int) ( $line['quantity'] ?? 1 );
			$fulfilled = in_array( (string) ( $line['status'] ?? '' ), array( 'fulfilled', 'processing' ), true ) ? $quantity : 0;
			$line_items[ $index ]['quantity'] = array(
				'total'     => $quantity,
				'fulfilled' => $fulfilled,
			);
		}
		$status     = (string) ( $facts['status'] ?? '' );
		$messages   = array();
		if ( ! empty( $facts['needs_merchant_review'] ) ) {
			$messages[] = $this->message( 'warning', 'needs_merchant_review', (string) ( $facts['message'] ?? 'The merchant has to review this order.' ), '' );
		}
		if ( 'refunded' === $status ) {
			$messages[] = $this->message( 'info', 'refunded', 'The merchant refunded this order.', '' );
		}
		foreach ( is_array( $facts['downloads'] ?? null ) ? $facts['downloads'] : array() as $download ) {
			if ( is_array( $download ) && '' !== (string) ( $download['url'] ?? '' ) ) {
				$messages[] = $this->message( 'info', 'download', (string) $download['url'], '' );
			}
		}

		$body = array(
			'ucp'           => $this->envelope( array( 'dev.ucp.shopping.order' ) ),
			'id'            => (string) ( $facts['order_id'] ?? '' ),
			'checkout_id'   => (string) ( $facts['order_id'] ?? '' ),
			'permalink_url' => $this->continue_url(),
			'currency'      => $currency,
			'line_items'    => $line_items,
			'fulfillment'   => array(
				'expectations' => array(
					array(
						'id'          => 'exp_1',
						'line_items'  => $expected,
						'method_type' => ! empty( $facts['needs_shipping'] ) ? 'shipping' : 'digital',
						'description' => ! empty( $facts['needs_shipping'] ) ? 'Shipping' : 'Digital delivery',
					),
				),
				'events'       => array(),
			),
			'totals'        => $this->totals_from_facts( $facts ),
		);
		if ( array() !== $messages ) {
			$body['messages'] = $messages;
		}

		return $this->tool( $id, $body );
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $arguments
	 */
	private function ask_business( $id, array $arguments ): Amboss_Agent_Http {
		$ask   = $this->object_arg( $arguments, 'ask' );
		$query = trim( (string) ( $ask['query'] ?? $arguments['query'] ?? '' ) );
		if ( '' === $query ) {
			return $this->rpc_error( $id, -32602, 'ask.query is required', 400 );
		}
		if ( strlen( $query ) > 2000 ) {
			$query = substr( $query, 0, 2000 );
		}

		$policies = is_array( $this->store['policies'] ?? null ) ? $this->store['policies'] : array();
		$matched  = $this->matching_policies( $query, $policies );
		$chosen   = array() === $matched ? $policies : $matched;
		$parts    = array();
		$links    = array();
		foreach ( $chosen as $policy ) {
			if ( ! is_array( $policy ) ) {
				continue;
			}
			$title = (string) ( $policy['title'] ?? 'Policy' );
			$text  = trim( (string) ( $policy['text'] ?? '' ) );
			$url   = (string) ( $policy['url'] ?? '' );
			$parts[] = '' !== $text ? $title . ': ' . $text : $title . ( '' !== $url ? ' (' . $url . ')' : '' );
			if ( '' !== $url ) {
				$links[] = array(
					'type'  => (string) ( $policy['type'] ?? 'faq' ),
					'url'   => $url,
					'title' => $title,
				);
			}
		}
		if ( array() === $parts ) {
			$answer = 'This store has not published a policy page for that question.';
		} else {
			$answer = implode( "\n\n", $parts );
		}

		$body = array(
			'ucp'    => $this->envelope( array( 'dev.ucp.common.ask' ) ),
			'answer' => array(
				'plain'    => $answer,
				'markdown' => $answer,
			),
		);
		if ( array() !== $links ) {
			$body['links'] = $links;
		}
		if ( isset( $ask['conversation'] ) ) {
			$body['messages'] = array(
				$this->message( 'info', 'stateless', 'This store answers each question on its own and does not keep a conversation.', '' ),
			);
		}

		return $this->tool( $id, $body );
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>|Amboss_Agent_Http
	 */
	private function require_order( array $arguments ) {
		$order_id = trim( (string) ( $arguments['id'] ?? '' ) );
		$token    = trim( (string) ( $arguments['order_token'] ?? $arguments['token'] ?? '' ) );
		if ( '' === $token && isset( $arguments['checkout'] ) && is_array( $arguments['checkout'] ) ) {
			$token = trim( (string) ( $arguments['checkout']['order_token'] ?? '' ) );
		}

		$facts = $this->api->order_facts( $order_id, $token );
		if ( 200 !== $facts->status ) {
			return $facts;
		}

		return $facts->body;
	}

	/**
	 * @return array<int, array<string, mixed>>|Amboss_Agent_Http
	 */
	private function load_catalog() {
		$page  = 1;
		$found = array();
		do {
			$response = $this->api->handle(
				new Amboss_Agent_Request(
					'GET',
					'catalog',
					array(
						'page'     => $page,
						'per_page' => 100,
					),
					array(),
					$this->ip
				)
			);
			if ( 200 !== $response->status ) {
				return $response;
			}
			foreach ( is_array( $response->body['products'] ?? null ) ? $response->body['products'] : array() as $product ) {
				if ( is_array( $product ) && $this->category_opt_in( $product ) ) {
					$found[] = $product;
				}
			}
			$total = max( 1, (int) ( $response->body['total_pages'] ?? 1 ) );
			++$page;
		} while ( $page <= $total && $page <= 20 );

		return $found;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function load_product( string $product_id ): ?array {
		$response = $this->api->handle( new Amboss_Agent_Request( 'GET', 'product', array( 'id' => $product_id ), array(), $this->ip ) );
		if ( 200 !== $response->status || ! is_array( $response->body ) ) {
			return null;
		}
		if ( ! $this->category_opt_in( $response->body ) ) {
			return null;
		}

		return $response->body;
	}

	/**
	 * The catalog route already applies the per-product exclude. When the
	 * merchant has published an opt-in list, drop anything outside it.
	 *
	 * @param array<string, mixed> $product
	 */
	private function category_opt_in( array $product ): bool {
		$allowed = is_array( $this->store['categories'] ?? null ) ? $this->store['categories'] : array();
		if ( array() === $allowed ) {
			return true;
		}
		foreach ( $allowed as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			if ( $this->product_in_category( $product, $category ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $product
	 * @param array<string, mixed> $allowed
	 */
	private function product_in_category( array $product, array $allowed ): bool {
		$want = array(
			(string) ( $allowed['id'] ?? '' ),
			(string) ( $allowed['slug'] ?? '' ),
			strtolower( (string) ( $allowed['name'] ?? '' ) ),
		);
		foreach ( is_array( $product['categories'] ?? null ) ? $product['categories'] : array() as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			$have = array(
				(string) ( $category['id'] ?? '' ),
				(string) ( $category['slug'] ?? '' ),
				strtolower( (string) ( $category['name'] ?? '' ) ),
			);
			foreach ( $have as $value ) {
				if ( '' !== $value && in_array( $value, $want, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $product
	 * @param array<string, mixed> $filters
	 */
	private function passes_filters( array $product, string $query, array $filters ): bool {
		if ( '' !== $query ) {
			$haystack = strtolower( (string) ( $product['name'] ?? '' ) . ' ' . (string) ( $product['description'] ?? '' ) . ' ' . (string) ( $product['sku'] ?? '' ) );
			foreach ( preg_split( '/\s+/', strtolower( $query ) ) ?: array() as $token ) {
				if ( '' !== $token && false === strpos( $haystack, $token ) ) {
					return false;
				}
			}
		}
		$categories = isset( $filters['categories'] ) && is_array( $filters['categories'] ) ? $filters['categories'] : array();
		if ( array() !== $categories ) {
			$hit = false;
			foreach ( $categories as $category ) {
				if ( $this->product_in_category( $product, array( 'id' => (string) $category, 'slug' => (string) $category, 'name' => (string) $category ) ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				return false;
			}
		}
		$price = isset( $filters['price'] ) && is_array( $filters['price'] ) ? $filters['price'] : array();
		if ( isset( $price['min'] ) || isset( $price['max'] ) ) {
			$minor = self::minor_amount( (string) ( $product['price'] ?? '0' ) );
			if ( isset( $price['min'] ) && $minor < (int) $price['min'] ) {
				return false;
			}
			if ( isset( $price['max'] ) && $minor > (int) $price['max'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $product
	 * @return array<string, mixed>
	 */
	private function ucp_product( array $product ): array {
		$currency = (string) ( $product['currency'] ?? 'USD' );
		$minor    = self::minor_amount( (string) ( $product['price'] ?? '0' ) );
		$money    = array(
			'amount'   => $minor,
			'currency' => $currency,
		);
		$image    = (string) ( $product['image'] ?? '' );
		$media    = array();
		if ( '' !== $image ) {
			$media[] = array(
				'type' => 'image',
				'url'  => $image,
			);
		}
		$categories = array();
		foreach ( is_array( $product['categories'] ?? null ) ? $product['categories'] : array() as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			$value = (string) ( $category['name'] ?? '' );
			if ( '' === $value ) {
				$value = (string) ( $category['slug'] ?? $category['id'] ?? '' );
			}
			if ( '' === $value ) {
				continue;
			}
			$categories[] = array(
				'value'    => $value,
				'taxonomy' => 'merchant',
			);
		}

		$id = (string) ( $product['id'] ?? '' );

		return array(
			'id'          => $id,
			'title'       => (string) ( $product['name'] ?? '' ),
			'description' => array(
				'plain' => (string) ( $product['description'] ?? '' ),
			),
			'url'         => (string) ( $product['url'] ?? '' ),
			'media'       => $media,
			'categories'  => $categories,
			'price_range' => array(
				'min' => $money,
				'max' => $money,
			),
			'variants'    => array(
				array(
					'id'           => $id,
					'sku'          => (string) ( $product['sku'] ?? '' ),
					'title'        => (string) ( $product['name'] ?? '' ),
					'price'        => $money,
					'availability' => array(
						'available' => true === ( $product['in_stock'] ?? false ),
					),
				),
			),
		);
	}

	/**
	 * @param array<string, mixed>                           $quote
	 * @param array<int, array<string, mixed>>              $items
	 * @return array<string, mixed>
	 */
	private function cart_body( array $quote, array $items ): array {
		$lines = array();
		$index = 0;
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			++$index;
			$product_id = (string) ( $item['product_id'] ?? '' );
			$quantity   = (int) ( $item['quantity'] ?? 1 );
			$product    = $this->load_product( $product_id );
			$unit       = null === $product ? 0 : self::minor_amount( (string) ( $product['price'] ?? '0' ) );
			$title      = null === $product ? $product_id : (string) ( $product['name'] ?? $product_id );
			$subtotal   = $unit * max( 1, $quantity );
			$lines[]    = array(
				'id'       => 'li_' . $index,
				'item'     => array(
					'id'    => $product_id,
					'title' => $title,
					'price' => $unit,
				),
				'quantity' => max( 1, $quantity ),
				'totals'   => array(
					array(
						'type'   => 'subtotal',
						'amount' => $subtotal,
					),
					array(
						'type'   => 'total',
						'amount' => $subtotal,
					),
				),
			);
		}

		return array(
			'ucp'          => $this->envelope( array( 'dev.ucp.shopping.cart', 'dev.ucp.shopping.fulfillment' ) ),
			'id'           => (string) ( $quote['quote_id'] ?? '' ),
			'line_items'   => $lines,
			'currency'     => (string) ( $quote['currency'] ?? 'USD' ),
			'totals'       => array(
				array(
					'type'   => 'subtotal',
					'amount' => self::minor_amount( (string) ( $quote['subtotal'] ?? '0' ) ),
				),
				array(
					'type'         => 'fulfillment',
					'display_text' => 'Shipping',
					'amount'       => self::minor_amount( (string) ( $quote['shipping'] ?? '0' ) ),
				),
				array(
					'type'   => 'tax',
					'amount' => self::minor_amount( (string) ( $quote['tax'] ?? '0' ) ),
				),
				array(
					'type'   => 'total',
					'amount' => self::minor_amount( (string) ( $quote['total'] ?? '0' ) ),
				),
			),
			'expires_at'   => (string) ( $quote['expires_at'] ?? '' ),
			'continue_url' => $this->continue_url(),
			'links'        => $this->policy_links(),
		);
	}

	/**
	 * @param array<string, mixed>      $facts
	 * @param array<string, mixed>|null $challenge
	 * @return array<string, mixed>
	 */
	private function checkout_view( array $facts, bool $with_challenge, ?array $challenge = null ): array {
		$lines    = $this->order_lines( $facts );
		$checkout = array(
			'ucp'          => $this->envelope(
				array( 'dev.ucp.shopping.checkout', 'dev.ucp.shopping.fulfillment' ),
				'',
				$with_challenge && is_array( $challenge ) ? $this->challenge_config( $challenge ) : array()
			),
			'id'           => (string) ( $facts['order_id'] ?? '' ),
			'order_token'  => (string) ( $facts['order_token'] ?? '' ),
			'status'       => $this->checkout_status( $facts ),
			'currency'     => (string) ( $facts['currency'] ?? 'USD' ),
			'line_items'   => $lines,
			'totals'       => $this->totals_from_facts( $facts ),
			'links'        => $this->policy_links(),
			'continue_url' => $this->continue_url(),
		);
		if ( ! empty( $facts['needs_shipping'] ) ) {
			$checkout['fulfillment'] = array(
				'methods' => array(
					array(
						'id'            => 'shipping_1',
						'type'          => 'shipping',
						'line_item_ids' => $this->line_ids( $lines ),
					),
				),
			);
		}
		if ( ! empty( $facts['needs_merchant_review'] ) ) {
			$checkout['messages'] = array(
				$this->message( 'warning', 'needs_merchant_review', (string) ( $facts['message'] ?? 'The merchant has to review this order.' ), '' ),
			);
		}
		if ( $with_challenge && is_array( $challenge ) ) {
			$checkout['messages'] = array(
				$this->message( 'info', 'payment_required', 'Pay the Lightning invoice, then call complete_checkout with credential token macaroon:preimage.', '' ),
			);
		}

		return $checkout;
	}

	/**
	 * @param array<string, mixed> $facts
	 */
	private function checkout_status( array $facts ): string {
		if ( ! empty( $facts['needs_merchant_review'] ) ) {
			return 'requires_escalation';
		}
		$status = (string) ( $facts['status'] ?? '' );
		if ( in_array( $status, array( 'processing', 'completed' ), true ) ) {
			return 'completed';
		}
		if ( in_array( $status, array( 'cancelled', 'canceled', 'failed', 'refunded' ), true ) ) {
			return 'canceled';
		}
		if ( 'on-hold' === $status ) {
			return 'requires_escalation';
		}

		return 'ready_for_complete';
	}

	/**
	 * @param array<string, mixed> $facts
	 * @return array<int, array<string, mixed>>
	 */
	private function order_lines( array $facts ): array {
		$items = is_array( $facts['items'] ?? null ) ? $facts['items'] : array();
		$lines = array();
		$index = 0;
		$paid  = in_array( (string) ( $facts['status'] ?? '' ), array( 'processing', 'completed' ), true );
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			++$index;
			$product_id = (string) ( $item['product_id'] ?? '' );
			$quantity   = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$product    = '' === $product_id ? null : $this->load_product( $product_id );
			$unit       = null === $product ? 0 : self::minor_amount( (string) ( $product['price'] ?? '0' ) );
			$title      = null === $product ? $product_id : (string) ( $product['name'] ?? $product_id );
			$subtotal   = $unit * $quantity;
			$lines[]    = array(
				'id'       => 'li_' . $index,
				'item'     => array(
					'id'    => $product_id,
					'title' => $title,
					'price' => $unit,
				),
				'quantity' => $quantity,
				'totals'   => array(
					array(
						'type'   => 'subtotal',
						'amount' => $subtotal,
					),
					array(
						'type'   => 'total',
						'amount' => $subtotal,
					),
				),
				'status'   => $this->line_status( (string) ( $facts['status'] ?? '' ), $paid ),
			);
		}
		if ( array() === $lines ) {
			$total   = self::minor_amount( (string) ( $facts['total'] ?? '0' ) );
			$lines[] = array(
				'id'       => 'li_1',
				'item'     => array(
					'id'    => (string) ( $facts['order_id'] ?? '' ),
					'title' => 'Order',
					'price' => $total,
				),
				'quantity' => 1,
				'totals'   => array(
					array(
						'type'   => 'subtotal',
						'amount' => $total,
					),
					array(
						'type'   => 'total',
						'amount' => $total,
					),
				),
				'status'   => $this->line_status( (string) ( $facts['status'] ?? '' ), $paid ),
			);
		}

		return $lines;
	}

	private function line_status( string $status, bool $paid ): string {
		unset( $paid );
		if ( 'completed' === $status ) {
			return 'fulfilled';
		}
		if ( in_array( $status, array( 'cancelled', 'canceled', 'failed', 'refunded' ), true ) ) {
			return 'canceled';
		}
		if ( 'processing' === $status ) {
			return 'processing';
		}

		return 'pending';
	}

	/**
	 * @param array<string, mixed> $facts
	 * @return array<int, array<string, mixed>>
	 */
	private function totals_from_facts( array $facts ): array {
		$subtotal = (string) ( $facts['subtotal'] ?? '' );
		$shipping = (string) ( $facts['shipping'] ?? '' );
		$tax      = (string) ( $facts['tax'] ?? '' );
		$total    = (string) ( $facts['total'] ?? '0' );
		if ( '' === $subtotal ) {
			$subtotal = $total;
		}
		if ( '' === $shipping ) {
			$shipping = '0.00';
		}
		if ( '' === $tax ) {
			$tax = '0.00';
		}

		return array(
			array(
				'type'   => 'subtotal',
				'amount' => self::minor_amount( $subtotal ),
			),
			array(
				'type'         => 'fulfillment',
				'display_text' => 'Shipping',
				'amount'       => self::minor_amount( $shipping ),
			),
			array(
				'type'   => 'tax',
				'amount' => self::minor_amount( $tax ),
			),
			array(
				'type'   => 'total',
				'amount' => self::minor_amount( $total ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $challenge
	 * @return array<string, string>
	 */
	private function challenge_config( array $challenge ): array {
		$invoice = (string) ( $challenge['invoice'] ?? '' );

		return array(
			'macaroon'     => (string) ( $challenge['macaroon'] ?? '' ),
			'bolt11'       => $invoice,
			'invoice'      => $invoice,
			'expires_at'   => (string) ( $challenge['expires_at'] ?? '' ),
			'order_token'  => (string) ( $challenge['order_token'] ?? '' ),
			'credential'   => 'macaroon:preimage',
		);
	}

	/**
	 * @param array<string, string> $address
	 * @param array<int, array<string, mixed>> $lines
	 * @return array<string, mixed>
	 */
	private function fulfillment_echo( array $address, array $lines ): array {
		return array(
			'methods' => array(
				array(
					'id'                      => 'shipping_1',
					'type'                    => 'shipping',
					'line_item_ids'           => $this->line_ids( $lines ),
					'selected_destination_id' => 'dest_1',
					'destinations'            => array(
						array(
							'type'              => 'shipping_address',
							'id'                => 'dest_1',
							'street_address'    => (string) ( $address['address_1'] ?? '' ),
							'address_locality'  => (string) ( $address['city'] ?? '' ),
							'address_region'    => (string) ( $address['state'] ?? '' ),
							'postal_code'       => (string) ( $address['postcode'] ?? '' ),
							'address_country'   => (string) ( $address['country'] ?? '' ),
						),
					),
				),
			),
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $lines
	 * @return string[]
	 */
	private function line_ids( array $lines ): array {
		$ids = array();
		foreach ( $lines as $line ) {
			$ids[] = (string) ( $line['id'] ?? '' );
		}

		return $ids;
	}

	/**
	 * @param array<int, array<string, mixed>> $lines
	 * @return array<int, array<string, mixed>>
	 */
	private function expectation_lines( array $lines ): array {
		$rows = array();
		foreach ( $lines as $line ) {
			$rows[] = array(
				'id'       => (string) ( $line['id'] ?? '' ),
				'quantity' => (int) ( $line['quantity'] ?? 1 ),
			);
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed> $source
	 * @return array<int, array{product_id: string, quantity: int}>
	 */
	private function line_items( array $source ): array {
		$raw   = isset( $source['line_items'] ) && is_array( $source['line_items'] ) ? $source['line_items'] : array();
		$items = array();
		foreach ( $raw as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$item = isset( $line['item'] ) && is_array( $line['item'] ) ? $line['item'] : array();
			$product_id = trim( (string) ( $item['id'] ?? $line['product_id'] ?? '' ) );
			$quantity   = $line['quantity'] ?? 1;
			if ( is_array( $quantity ) ) {
				$quantity = $quantity['total'] ?? 1;
			}
			if ( '' === $product_id ) {
				continue;
			}
			$items[] = array(
				'product_id' => $product_id,
				'quantity'   => max( 1, (int) $quantity ),
			);
		}

		return $items;
	}

	/**
	 * @param array<string, mixed> $cart
	 * @return array<string, string>|null
	 */
	private function cart_address( array $cart ): ?array {
		$address = $this->destination( $cart );
		if ( null !== $address ) {
			return $address;
		}
		$context = isset( $cart['context'] ) && is_array( $cart['context'] ) ? $cart['context'] : array();
		$country = strtoupper( trim( (string) ( $context['address_country'] ?? '' ) ) );
		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return null;
		}
		$region = trim( (string) ( $context['address_region'] ?? '' ) );
		$postal = trim( (string) ( $context['postal_code'] ?? '' ) );

		// UCP cart context has no street. The quote pricer requires one, so the
		// estimate uses the country and postal code and a stand-in street. Checkout
		// prices the real address and does not reuse this quote.
		return array(
			'first_name' => '',
			'last_name'  => '',
			'address_1'  => 'Estimate',
			'address_2'  => '',
			'city'       => '' !== $region ? $region : 'Estimate',
			'state'      => $region,
			'postcode'   => '' !== $postal ? $postal : '00000',
			'country'    => $country,
		);
	}

	/**
	 * @param array<string, mixed> $source
	 * @return array<string, string>|null
	 */
	private function destination( array $source ): ?array {
		$fulfillment = isset( $source['fulfillment'] ) && is_array( $source['fulfillment'] ) ? $source['fulfillment'] : array();
		$candidates  = array();
		if ( isset( $fulfillment['methods'] ) && is_array( $fulfillment['methods'] ) ) {
			foreach ( $fulfillment['methods'] as $method ) {
				if ( ! is_array( $method ) || ! isset( $method['destinations'] ) || ! is_array( $method['destinations'] ) ) {
					continue;
				}
				foreach ( $method['destinations'] as $destination ) {
					$candidates[] = $destination;
				}
			}
		}
		if ( isset( $source['shipping_address'] ) && is_array( $source['shipping_address'] ) ) {
			$candidates[] = $source['shipping_address'];
		}
		foreach ( $candidates as $destination ) {
			if ( ! is_array( $destination ) ) {
				continue;
			}
			$mapped = $this->address_from( $destination );
			if ( null !== $mapped && '' !== $mapped['address_1'] && '' !== $mapped['city'] && '' !== $mapped['postcode'] && preg_match( '/^[A-Z]{2}$/', $mapped['country'] ) ) {
				return $mapped;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, string>|null
	 */
	private function address_from( array $raw ): ?array {
		$country = strtoupper( trim( (string) ( $raw['address_country'] ?? $raw['country'] ?? '' ) ) );
		$street  = trim( (string) ( $raw['street_address'] ?? $raw['address_1'] ?? '' ) );
		$city    = trim( (string) ( $raw['address_locality'] ?? $raw['city'] ?? '' ) );
		$postal  = trim( (string) ( $raw['postal_code'] ?? $raw['postcode'] ?? '' ) );
		$region  = trim( (string) ( $raw['address_region'] ?? $raw['state'] ?? '' ) );
		if ( '' === $country && '' === $street && '' === $city && '' === $postal ) {
			return null;
		}

		return array(
			'first_name' => trim( (string) ( $raw['first_name'] ?? '' ) ),
			'last_name'  => trim( (string) ( $raw['last_name'] ?? '' ) ),
			'address_1'  => $street,
			'address_2'  => trim( (string) ( $raw['extended_address'] ?? $raw['address_2'] ?? '' ) ),
			'city'       => $city,
			'state'      => $region,
			'postcode'   => $postal,
			'country'    => $country,
		);
	}

	/**
	 * @param array<string, mixed> $arguments
	 */
	private function credential( array $arguments ): string {
		$checkout    = $this->object_arg( $arguments, 'checkout' );
		$payment     = isset( $checkout['payment'] ) && is_array( $checkout['payment'] ) ? $checkout['payment'] : array();
		$instruments = isset( $payment['instruments'] ) && is_array( $payment['instruments'] ) ? $payment['instruments'] : array();
		foreach ( $instruments as $instrument ) {
			if ( ! is_array( $instrument ) ) {
				continue;
			}
			$handler = (string) ( $instrument['handler_id'] ?? self::HANDLER_ID );
			if ( self::HANDLER_ID !== $handler && self::HANDLER_KEY !== $handler ) {
				continue;
			}
			$credential = isset( $instrument['credential'] ) && is_array( $instrument['credential'] ) ? $instrument['credential'] : array();
			$token      = trim( (string) ( $credential['token'] ?? '' ) );
			if ( '' !== $token ) {
				return $token;
			}
			$macaroon = trim( (string) ( $credential['macaroon'] ?? '' ) );
			$preimage = trim( (string) ( $credential['preimage'] ?? '' ) );
			if ( '' !== $macaroon && '' !== $preimage ) {
				return $macaroon . ':' . $preimage;
			}
		}

		return '';
	}

	/**
	 * @param array<int, array<string, mixed>> $policies
	 * @return array<int, array<string, mixed>>
	 */
	private function matching_policies( string $query, array $policies ): array {
		$needle = strtolower( $query );
		$want   = array();
		$topics = array(
			'refund_policy'    => array( 'refund', 'return', 'exchange' ),
			'shipping_policy'  => array( 'ship', 'deliver', 'postage' ),
			'privacy_policy'   => array( 'privacy', 'personal data', 'gdpr' ),
			'terms_of_service' => array( 'terms', 'conditions' ),
		);
		foreach ( $topics as $type => $words ) {
			foreach ( $words as $word ) {
				if ( false !== strpos( $needle, $word ) ) {
					$want[ $type ] = true;
					break;
				}
			}
		}
		if ( array() === $want ) {
			return array();
		}
		$matched = array();
		foreach ( $policies as $policy ) {
			if ( is_array( $policy ) && isset( $want[ (string) ( $policy['type'] ?? '' ) ] ) ) {
				$matched[] = $policy;
			}
		}

		return $matched;
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	private function policy_links(): array {
		$links = array();
		foreach ( is_array( $this->store['policies'] ?? null ) ? $this->store['policies'] : array() as $policy ) {
			if ( ! is_array( $policy ) || '' === (string) ( $policy['url'] ?? '' ) ) {
				continue;
			}
			$links[] = array(
				'type'  => (string) ( $policy['type'] ?? '' ),
				'url'   => (string) $policy['url'],
				'title' => (string) ( $policy['title'] ?? '' ),
			);
		}

		return $links;
	}

	/**
	 * @param string[]              $capabilities
	 * @param array<string, string> $handler_config
	 * @return array<string, mixed>
	 */
	private function envelope( array $capabilities, string $status = '', array $handler_config = array() ): array {
		$registry = array();
		foreach ( $capabilities as $name ) {
			$registry[ $name ] = array(
				array( 'version' => self::VERSION ),
			);
		}
		$ucp = array(
			'version'      => self::VERSION,
			'capabilities' => $registry,
		);
		if ( '' !== $status ) {
			$ucp['status'] = $status;
		}
		if ( in_array( 'dev.ucp.shopping.checkout', $capabilities, true ) ) {
			$ucp['payment_handlers'] = self::handler_registry( $handler_config );
		}

		return $ucp;
	}

	/**
	 * @param string[]             $capabilities
	 * @param array<int, array<string, string>> $messages
	 * @return Amboss_Agent_Http
	 */
	private function outcome( $id, array $capabilities, array $messages ): Amboss_Agent_Http {
		return $this->tool(
			$id,
			array(
				'ucp'          => $this->envelope( $capabilities, 'error' ),
				'messages'     => $messages,
				'continue_url' => $this->continue_url(),
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function message( string $type, string $code, string $content, string $severity ): array {
		$row = array(
			'type'    => $type,
			'code'    => $code,
			'content' => $content,
		);
		if ( '' !== $severity ) {
			$row['severity'] = $severity;
		}

		return $row;
	}

	/**
	 * @param int|string|null $id
	 */
	private function checkout_failure( $id, Amboss_Agent_Http $http ): Amboss_Agent_Http {
		if ( 429 === $http->status || 503 === $http->status ) {
			return $this->from_transport( $id, $http );
		}
		if ( in_array( $http->status, array( 409, 422, 401, 404 ), true ) ) {
			return $this->outcome(
				$id,
				array( 'dev.ucp.shopping.checkout' ),
				array(
					$this->message(
						'error',
						(string) ( $http->body['error'] ?? 'error' ),
						(string) ( $http->body['message'] ?? 'Checkout failed.' ),
						409 === $http->status ? 'recoverable' : 'unrecoverable'
					),
				)
			);
		}

		return $this->rpc_error( $id, -32603, (string) ( $http->body['message'] ?? 'Checkout failed.' ), $http->status >= 400 ? $http->status : 500 );
	}

	/**
	 * @param int|string|null $id
	 * @param string[]        $capabilities
	 */
	private function order_failure( $id, Amboss_Agent_Http $http, array $capabilities ): Amboss_Agent_Http {
		if ( 429 === $http->status || 503 === $http->status ) {
			return $this->from_transport( $id, $http );
		}
		$code = 401 === $http->status ? 'unauthorized' : 'not_found';

		return $this->outcome(
			$id,
			$capabilities,
			array( $this->message( 'error', $code, (string) ( $http->body['message'] ?? 'Order not found.' ), 'unrecoverable' ) )
		);
	}

	/**
	 * @param int|string|null $id
	 */
	private function from_transport( $id, Amboss_Agent_Http $http ): Amboss_Agent_Http {
		$retry = (int) ( $http->headers['Retry-After'] ?? ( 503 === $http->status ? 2 : 60 ) );
		$error = $this->rpc_error( $id, -32000, (string) ( $http->body['message'] ?? 'Rate limit exceeded' ), $http->status, array( 'retry_after' => $retry ) );
		$error->headers['Retry-After'] = (string) $retry;

		return $error;
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 */
	private function object_arg( array $arguments, string $key ): array {
		if ( isset( $arguments[ $key ] ) && is_array( $arguments[ $key ] ) ) {
			return $arguments[ $key ];
		}

		return $arguments;
	}

	private function continue_url(): string {
		$url = (string) ( $this->store['home_url'] ?? '' );

		return '' !== $url ? $url : '/';
	}

	/**
	 * @param mixed $limit
	 */
	private function page_limit( $limit ): int {
		$limit = (int) $limit;
		if ( $limit < 1 ) {
			return 20;
		}

		return min( 100, $limit );
	}

	private function cursor( int $offset ): string {
		return rtrim( strtr( base64_encode( self::encode_json( array( 'offset' => $offset ) ) ), '+/', '-_' ), '=' );
	}

	private function cursor_offset( string $cursor ): int {
		if ( '' === $cursor ) {
			return 0;
		}
		$b64 = strtr( $cursor, '-_', '+/' );
		$pad = strlen( $b64 ) % 4;
		if ( 0 !== $pad ) {
			$b64 .= str_repeat( '=', 4 - $pad );
		}
		$json = base64_decode( $b64, true );
		if ( false === $json ) {
			return 0;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return 0;
		}

		return max( 0, (int) ( $data['offset'] ?? 0 ) );
	}

	/**
	 * @param int|string|null       $id
	 * @param array<string, mixed>  $structured
	 */
	private function tool( $id, array $structured ): Amboss_Agent_Http {
		$json = self::encode_json( $structured );

		return $this->rpc_result(
			$id,
			array(
				'structuredContent' => $structured,
				'content'           => array(
					array(
						'type' => 'text',
						'text' => $json,
					),
				),
			)
		);
	}

	/**
	 * @param int|string|null $id
	 * @param mixed           $result
	 */
	private function rpc_result( $id, $result ): Amboss_Agent_Http {
		return new Amboss_Agent_Http(
			200,
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			array( 'Content-Type' => 'application/json' )
		);
	}

	/**
	 * @param int|string|null      $id
	 * @param array<string, mixed> $data
	 */
	private function rpc_error( $id, int $code, string $message, int $http, array $data = array() ): Amboss_Agent_Http {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( array() !== $data ) {
			$error['data'] = $data;
		}

		return new Amboss_Agent_Http(
			$http,
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => $error,
			),
			array( 'Content-Type' => 'application/json' )
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function service( string $endpoint, string $schema ): array {
		return array(
			'version'  => self::VERSION,
			'spec'     => 'https://ucp.dev/2026-08-25/specification/overview/',
			'transport' => 'mcp',
			'endpoint' => $endpoint,
			'schema'   => $schema,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function capability_advertisement(): array {
		$base = 'https://ucp.dev/2026-08-25/';

		return array(
			'dev.ucp.shopping.catalog.search' => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/shopping/catalog/search',
					'schema'  => $base . 'schemas/shopping/catalog_search.json',
				),
			),
			'dev.ucp.shopping.catalog.lookup' => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/shopping/catalog/lookup',
					'schema'  => $base . 'schemas/shopping/catalog_lookup.json',
				),
			),
			'dev.ucp.shopping.cart'           => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/shopping/cart/',
					'schema'  => $base . 'schemas/shopping/cart.json',
				),
			),
			'dev.ucp.shopping.checkout'       => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/shopping/checkout/',
					'schema'  => $base . 'schemas/shopping/checkout.json',
				),
			),
			'dev.ucp.shopping.fulfillment'    => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/shopping/extensions/fulfillment/',
					'schema'  => $base . 'schemas/shopping/fulfillment.json',
					'extends' => array( 'dev.ucp.shopping.checkout', 'dev.ucp.shopping.cart' ),
					'config'  => array(
						'method_combinations' => array( array( 'shipping' ) ),
					),
				),
			),
			'dev.ucp.shopping.order'          => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/shopping/order/',
					'schema'  => $base . 'schemas/shopping/order.json',
				),
			),
			'dev.ucp.common.ask'              => array(
				array(
					'version' => self::VERSION,
					'spec'    => $base . 'specification/common/ask/',
					'schema'  => $base . 'schemas/common/ask.json',
				),
			),
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function tool_definitions(): array {
		$tools = array();
		foreach ( self::tool_names() as $name => $description ) {
			$tools[] = array(
				'name'        => $name,
				'description' => $description,
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'meta' => array( 'type' => 'object' ),
					),
				),
			);
		}

		return $tools;
	}

	/**
	 * @return array<string, string>
	 */
	public static function tool_names(): array {
		return array(
			'search_catalog'    => 'Search for products.',
			'lookup_catalog'    => 'Look up products or variants by identifier.',
			'get_product'       => 'Get one product.',
			'create_cart'       => 'Price a cart. The cart id is a signed quote.',
			'get_cart'          => 'Read a cart quote.',
			'update_cart'       => 'Replace a cart. Returns a new quote id.',
			'cancel_cart'       => 'Cancel a cart quote. Nothing is stored.',
			'create_checkout'   => 'Start Lightning checkout and hold stock.',
			'get_checkout'      => 'Read a checkout.',
			'update_checkout'   => 'Replace an unpaid checkout.',
			'complete_checkout' => 'Return the L402 challenge, or finish payment with macaroon:preimage.',
			'cancel_checkout'   => 'Cancel an unpaid checkout.',
			'get_order'         => 'Read an order with its order token.',
			'ask_business'      => 'Return published store policies. No model is called.',
		);
	}

	/**
	 * @param mixed $data
	 */
	private static function encode_json( $data ): string {
		if ( function_exists( 'wp_json_encode' ) ) {
			$json = wp_json_encode( $data );
			return is_string( $json ) ? $json : '{}';
		}
		$json = json_encode( $data );

		return is_string( $json ) ? $json : '{}';
	}

	public static function minor_amount( string $decimal ): int {
		$decimal = trim( $decimal );
		if ( '' === $decimal || ! preg_match( '/^\d+(?:\.\d+)?$/', $decimal ) ) {
			return 0;
		}
		if ( in_array( $decimal, array( '0', '0.0', '0.00' ), true ) || 0.0 === (float) $decimal ) {
			return 0;
		}
		try {
			return (int) Amboss_Amounts::to_minor_units( $decimal, 2 );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			return 0;
		}
	}
}
