<?php
/**
 * WooCommerce admin for agent orders: the list label and the "AI agent orders"
 * filter, on HPOS and on the legacy posts list. Meta is read with get_meta(),
 * which works for both stores. The list query uses meta_query, not SQL.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Agent_Order_List {

	public const COLUMN    = 'amboss_agent';
	public const QUERY_ARG = 'amboss_agent';

	/** @var array<int, bool> */
	private static $detail_labeled = array();

	public static function register(): void {
		add_filter( 'woocommerce_shop_order_list_table_columns', array( self::class, 'columns' ) );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( self::class, 'render_order_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( self::class, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'render_post_column' ), 20, 2 );
		add_filter( 'views_woocommerce_page_wc-orders', array( self::class, 'views' ) );
		add_filter( 'views_edit-shop_order', array( self::class, 'views' ) );
		add_filter( 'woocommerce_shop_order_list_table_prepare_items_query_args', array( self::class, 'query_args' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( self::class, 'query_args' ) );
		add_filter( 'request', array( self::class, 'legacy_request' ) );
		add_action( 'woocommerce_admin_order_data_header', array( self::class, 'detail_label' ) );
		add_action( 'woocommerce_admin_order_data_header_right', array( self::class, 'detail_label' ) );
	}

	/**
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		$label = __( 'AI agent', 'amboss-payments' );
		$with  = array();
		foreach ( $columns as $key => $text ) {
			$with[ $key ] = $text;
			if ( 'order_number' === $key || 'order_title' === $key ) {
				$with[ self::COLUMN ] = $label;
			}
		}
		if ( ! isset( $with[ self::COLUMN ] ) ) {
			$with[ self::COLUMN ] = $label;
		}

		return $with;
	}

	/**
	 * @param mixed $order
	 */
	public static function render_order_column( string $column, $order ): void {
		if ( self::COLUMN !== $column || ! $order instanceof WC_Order ) {
			return;
		}
		self::echo_label( $order );
	}

	/**
	 * @param mixed $post_id
	 */
	public static function render_post_column( string $column, $post_id ): void {
		if ( self::COLUMN !== $column || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( (int) $post_id );
		if ( $order instanceof WC_Order ) {
			self::echo_label( $order );
		}
	}

	/**
	 * @param array<string, string> $views
	 * @return array<string, string>
	 */
	public static function views( array $views ): array {
		$url   = self::filter_url();
		$class = self::filtering() ? ' class="current"' : '';
		$count = self::count_orders();
		$views[ self::QUERY_ARG ] = '<a href="' . esc_url( $url ) . '"' . $class . '>'
			. esc_html__( 'AI agent orders', 'amboss-payments' )
			. ' <span class="count">(' . (int) $count . ')</span></a>';

		return $views;
	}

	/**
	 * HPOS list query. meta_query is applied by WooCommerce's order query for
	 * both the custom order tables and the posts table.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public static function query_args( array $args ): array {
		if ( ! self::filtering() ) {
			return $args;
		}
		if ( ! isset( $args['meta_query'] ) || ! is_array( $args['meta_query'] ) ) {
			$args['meta_query'] = array();
		}
		$args['meta_query'][] = array(
			'key'     => Amboss_Agent::META_AGENT,
			'value'   => 'yes',
			'compare' => '=',
		);

		return $args;
	}

	/**
	 * Legacy posts list. The shop_order screen is the posts screen only when
	 * HPOS is off, so this does not also filter the HPOS table.
	 *
	 * @param array<string, mixed> $vars
	 * @return array<string, mixed>
	 */
	public static function legacy_request( array $vars ): array {
		if ( ! self::filtering() || ! is_admin() ) {
			return $vars;
		}
		global $typenow;
		if ( 'shop_order' !== $typenow ) {
			return $vars;
		}
		if ( ! isset( $vars['meta_query'] ) || ! is_array( $vars['meta_query'] ) ) {
			$vars['meta_query'] = array();
		}
		$vars['meta_query'][] = array(
			'key'     => Amboss_Agent::META_AGENT,
			'value'   => 'yes',
			'compare' => '=',
		);

		return $vars;
	}

	/**
	 * @param mixed $order
	 */
	public static function detail_label( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$id = (int) $order->get_id();
		if ( isset( self::$detail_labeled[ $id ] ) || 'yes' !== $order->get_meta( Amboss_Agent::META_AGENT ) ) {
			return;
		}
		self::$detail_labeled[ $id ] = true;
		echo '<span class="amboss-agent-order-label" style="display:inline-block;margin-left:8px;padding:2px 8px;border-radius:3px;background:#2271b1;color:#fff;font-size:12px;line-height:1.4;vertical-align:middle;">'
			. esc_html__( 'AI agent', 'amboss-payments' )
			. '</span>';
	}

	public static function filtering(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return false;
		}
		$value = $_GET[ self::QUERY_ARG ];
		if ( function_exists( 'wp_unslash' ) ) {
			$value = wp_unslash( $value );
		}
		if ( function_exists( 'sanitize_text_field' ) ) {
			$value = sanitize_text_field( $value );
		}

		return 'yes' === (string) $value;
	}

	private static function echo_label( WC_Order $order ): void {
		if ( 'yes' !== $order->get_meta( Amboss_Agent::META_AGENT ) ) {
			return;
		}
		echo '<mark class="order-status"><span>' . esc_html__( 'AI agent', 'amboss-payments' ) . '</span></mark>';
	}

	private static function filter_url(): string {
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' ) ) {
			try {
				$controller = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
				if ( is_object( $controller ) && method_exists( $controller, 'custom_orders_table_usage_is_enabled' ) && $controller->custom_orders_table_usage_is_enabled() ) {
					return admin_url( 'admin.php?page=wc-orders&' . self::QUERY_ARG . '=yes' );
				}
			} catch ( Throwable $exception ) {
				unset( $exception );
			}
		}

		return admin_url( 'edit.php?post_type=shop_order&' . self::QUERY_ARG . '=yes' );
	}

	private static function count_orders(): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$result = wc_get_orders(
			array(
				'status'     => 'any',
				'limit'      => 1,
				'paginate'   => true,
				'return'     => 'ids',
				'meta_key'   => Amboss_Agent::META_AGENT,
				'meta_value' => 'yes',
			)
		);
		if ( is_object( $result ) && isset( $result->total ) ) {
			return (int) $result->total;
		}

		return 0;
	}
}
