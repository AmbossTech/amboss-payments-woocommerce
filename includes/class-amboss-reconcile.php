<?php
/**
 * Confirms Amboss payments by reading the transaction when a webhook is late,
 * missing, or not configured. Uses Payments: Read and the same order lock as
 * the webhook handler.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Reconcile {

	public const CRON_HOOK = 'amboss_reconcile_pending_orders';

	public const ACTION_GROUP = 'amboss';

	// Recent unpaid orders only, and a small batch, so a large store does not
	// call find_one for every historical pending order.
	public const SWEEP_LIMIT           = 20;
	public const SWEEP_WINDOW_SECONDS  = 86400;
	public const SWEEP_INTERVAL_SECONDS = 300;

	private const CRON_SCHEDULE = 'amboss_five_minutes';

	public static function register(): void {
		add_action( 'woocommerce_thankyou', array( self::class, 'on_thankyou' ), 20, 1 );
		add_action( self::CRON_HOOK, array( self::class, 'sweep' ) );
		add_action( 'init', array( self::class, 'ensure_schedule' ) );
		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $schedules
	 * @return array<string, array<string, mixed>>
	 */
	public static function cron_schedules( array $schedules ): array {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => self::SWEEP_INTERVAL_SECONDS,
			'display'  => __( 'Every five minutes (Amboss payment check)', 'amboss-payments' ),
		);
		return $schedules;
	}

	public static function activate(): void {
		self::ensure_schedule();
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::CRON_HOOK, array(), self::ACTION_GROUP );
		}
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	public static function ensure_schedule(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::CRON_HOOK, array(), self::ACTION_GROUP ) ) {
				as_schedule_recurring_action( time() + 60, self::SWEEP_INTERVAL_SECONDS, self::CRON_HOOK, array(), self::ACTION_GROUP );
			}
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
			return;
		}

		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * @param int|string $order_id
	 */
	public static function on_thankyou( $order_id ): void {
		self::reconcile_order( (int) $order_id );
	}

	public static function sweep(): void {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$gateway = self::gateway();
		if ( null === $gateway || '' === $gateway->wallet_id() ) {
			return;
		}

		$order_ids = wc_get_orders(
			array(
				'status'         => array( 'pending', 'on-hold' ),
				'limit'          => self::SWEEP_LIMIT,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'date_created'   => '>' . ( time() - self::SWEEP_WINDOW_SECONDS ),
				'payment_method' => array( Amboss_Gateway::ID, Amboss_Cash_App_Gateway::ID ),
				'meta_key'       => Amboss_Gateway::META_TRANSACTION_ID,
				'return'         => 'ids',
			)
		);
		if ( ! is_array( $order_ids ) ) {
			return;
		}

		foreach ( $order_ids as $order_id ) {
			self::reconcile_order( (int) $order_id );
		}
	}

	public static function reconcile_order( int $order_id ): void {
		if ( $order_id < 1 ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$transaction_id = (string) $order->get_meta( Amboss_Gateway::META_TRANSACTION_ID );
		if ( ! amboss_order_awaits_confirmation( $order->get_payment_method(), $order->get_status(), $order->is_paid(), $transaction_id ) ) {
			return;
		}

		$gateway = self::gateway();
		if ( null === $gateway ) {
			return;
		}

		try {
			$transaction = $gateway->find_transaction( $transaction_id );
		} catch ( Throwable $error ) {
			self::log_error( "Payment lookup failed for order {$order_id}", $error );
			return;
		}

		if ( ! is_array( $transaction ) ) {
			return;
		}

		$found_id = (string) ( $transaction['id'] ?? '' );
		if ( $found_id !== $transaction_id ) {
			return;
		}

		$direction = strtolower( (string) ( $transaction['direction'] ?? '' ) );
		if ( '' !== $direction && 'receive' !== $direction ) {
			return;
		}

		if ( ! amboss_wallet_ids_match( $gateway->wallet_id(), $transaction['wallet_id'] ?? '' ) ) {
			return;
		}

		$event_type = amboss_event_type_from_status( (string) ( $transaction['status'] ?? '' ) );
		// EXPIRED is left pending on purpose. See amboss_poll_applies_event().
		if ( ! amboss_poll_applies_event( $event_type ) ) {
			return;
		}

		Amboss_Webhook::apply_to_order(
			$order_id,
			$event_type,
			array(
				'id'        => $transaction_id,
				'direction' => 'receive',
			)
		);
	}

	private static function gateway(): ?Amboss_Gateway {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateway = WC()->payment_gateways()->payment_gateways()[ Amboss_Gateway::ID ] ?? null;
		return $gateway instanceof Amboss_Gateway ? $gateway : null;
	}

	private static function log_error( string $message, Throwable $error ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->error(
			"{$message}: {$error->getMessage()}",
			array( 'source' => Amboss_Gateway::ID )
		);
	}
}
