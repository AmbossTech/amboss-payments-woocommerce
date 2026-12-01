<?php
/**
 * MySQL named locks, so the replay, the webhook and the expiry sweep do not
 * change the same order at the same time.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Lock {

	/**
	 * Runs $callback while holding the lock. Returns false, without running it,
	 * when the lock is not free within $timeout_seconds.
	 */
	public static function run( string $key, callable $callback, int $timeout_seconds = 10 ): bool {
		global $wpdb;

		// MySQL lock names are limited to 64 characters.
		$name     = substr( $wpdb->prefix . 'amboss_' . md5( $key ), 0, 64 );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout_seconds ) );
		if ( '1' !== (string) $acquired ) {
			return false;
		}

		try {
			$callback();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}

		return true;
	}

	public static function order_key( int $order_id ): string {
		return 'order|' . $order_id;
	}

	/**
	 * Loads the order from the database, not from this request's caches, so a
	 * change another request made before the lock was taken is seen.
	 */
	public static function fresh_order( int $order_id ): ?WC_Order {
		clean_post_cache( $order_id );
		$cache_class = 'Automattic\\WooCommerce\\Caches\\OrderCache';
		if ( function_exists( 'wc_get_container' ) && class_exists( $cache_class ) ) {
			wc_get_container()->get( $cache_class )->remove( $order_id );
		}

		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order : null;
	}
}
