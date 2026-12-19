<?php
/**
 * Wallet checks, optional webhook secret, thank-you confirmation, sweep, and
 * idempotent locking. Loaded by tests/selfcheck.php.
 */

if ( ! defined( 'AMBOSS_VERSION' ) ) {
	define( 'AMBOSS_VERSION', '0.1.2' );
}

require_once __DIR__ . '/wp-stubs.php';
require_once __DIR__ . '/../includes/class-amboss-client.php';
require_once __DIR__ . '/../includes/class-amboss-lock.php';
require_once __DIR__ . '/../includes/class-amboss-gateway.php';
require_once __DIR__ . '/../includes/class-amboss-cash-app-gateway.php';
require_once __DIR__ . '/../includes/class-amboss-webhook.php';
require_once __DIR__ . '/../includes/class-amboss-reconcile.php';

function payment_order( int $id, string $status = 'pending', string $tx = 'tx_live', string $method = 'amboss' ): WC_Order {
	$order = new WC_Order(
		$id,
		$status,
		$method,
		array(
			Amboss_Gateway::META_TRANSACTION_ID => $tx,
			Amboss_Gateway::META_ORDER_TOTAL    => '10.00',
		)
	);
	amboss_test_put_order( $order );
	return $order;
}

function completed_event( int $order_id, string $wallet_id, string $tx = 'tx_live' ): array {
	return array(
		'event_type' => 'payment.completed',
		'wallet_id'  => $wallet_id,
		'data'       => array(
			'id'        => $tx,
			'direction' => 'receive',
			'metadata'  => array( 'wc_order_id' => $order_id ),
		),
	);
}

function test_settings_do_not_require_a_webhook_secret(): void {
	assert( true === amboss_settings_are_configured( array( 'api_key' => 'k', 'wallet_id' => 'w' ) ) );
	assert( true === amboss_settings_are_configured( array( 'api_key' => 'k', 'wallet_id' => 'w', 'webhook_secret' => '' ) ) );
	assert( false === amboss_settings_are_configured( array( 'api_key' => 'k', 'wallet_id' => '' ) ) );
	assert( false === amboss_settings_are_configured( array( 'api_key' => '', 'wallet_id' => 'w' ) ) );

	$gateway = file_get_contents( __DIR__ . '/../includes/class-amboss-gateway.php' );
	assert( is_string( $gateway ) );
	assert( false === strpos( $gateway, "&& '' !== \$this->get_option( 'webhook_secret' )" ) );
	assert( false !== strpos( $gateway, 'amboss_settings_are_configured' ) );
	assert( false !== strpos( $gateway, 'Optional. Webhooks tell this store when an order is paid.' ) );
}

function test_blank_webhook_secret_rejects_incoming_requests(): void {
	amboss_test_reset();
	$GLOBALS['amboss_test_options']['woocommerce_amboss_settings']['webhook_secret'] = '';
	payment_order( 42 );

	$response = Amboss_Webhook::handle( amboss_test_signed_request( completed_event( 42, 'wallet_store' ) ) );
	check_same( 401, $response->get_status(), 'blank secret status' );
	check_same( 'missing_secret', $response->get_data()['error'], 'blank secret error' );
	check_same( 'pending', wc_get_order( 42 )->get_status(), 'blank secret leaves the order' );
	check_same( 0, wc_get_order( 42 )->complete_calls, 'blank secret does not complete' );
}

function test_wallet_id_mismatch_is_ignored(): void {
	amboss_test_reset();
	payment_order( 42 );

	assert( true === amboss_wallet_ids_match( 'wallet_store', 'wallet_store' ) );
	assert( false === amboss_wallet_ids_match( 'wallet_store', 'wallet_other' ) );
	assert( false === amboss_wallet_ids_match( 'wallet_store', '' ) );
	assert( true === amboss_wallet_ids_match( '', 'wallet_other' ) );

	$response = Amboss_Webhook::handle( amboss_test_signed_request( completed_event( 42, 'wallet_other' ) ) );
	check_same( 200, $response->get_status(), 'mismatch status' );
	check_same( 'ignored', $response->get_data()['status'], 'mismatch ignored' );
	check_same( 'pending', wc_get_order( 42 )->get_status(), 'mismatch leaves the order' );
	check_same( 0, wc_get_order( 42 )->complete_calls, 'mismatch does not complete' );

	$missing = completed_event( 42, 'wallet_store' );
	unset( $missing['wallet_id'] );
	$ignored = Amboss_Webhook::handle( amboss_test_signed_request( $missing ) );
	check_same( 'ignored', $ignored->get_data()['status'], 'missing wallet ignored' );
	check_same( 0, wc_get_order( 42 )->complete_calls, 'missing wallet does not complete' );
}

function test_matching_wallet_webhook_completes_once(): void {
	amboss_test_reset();
	$order = payment_order( 42 );

	$first  = Amboss_Webhook::handle( amboss_test_signed_request( completed_event( 42, 'wallet_store' ) ) );
	$second = Amboss_Webhook::handle( amboss_test_signed_request( completed_event( 42, 'wallet_store' ) ) );

	check_same( 200, $first->get_status(), 'first webhook' );
	check_same( 'ok', $first->get_data()['status'], 'first webhook body' );
	check_same( 200, $second->get_status(), 'second webhook' );
	check_same( 'processing', $order->get_status(), 'paid status' );
	check_same( 1, $order->complete_calls, 'completed once' );
	check_same( 1, count( $order->notes ), 'one completion note' );
}

function test_thankyou_confirms_a_paid_transaction(): void {
	amboss_test_reset();
	$order = payment_order( 7 );
	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_live',
			'status'    => 'COMPLETED',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_store',
		)
	);

	Amboss_Reconcile::on_thankyou( 7 );

	check_same( 'processing', $order->get_status(), 'thank-you paid' );
	check_same( 1, $order->complete_calls, 'thank-you completes' );
	check_same( 1, count( $GLOBALS['amboss_test_http_calls'] ), 'one lookup' );
	$body = (string) $GLOBALS['amboss_test_http_calls'][0]['args']['body'];
	assert( false !== strpos( $body, 'find_one' ) );
	assert( false !== strpos( $body, 'tx_live' ) );

	Amboss_Reconcile::on_thankyou( 7 );
	check_same( 1, $order->complete_calls, 'thank-you is idempotent' );
	check_same( 1, count( $GLOBALS['amboss_test_http_calls'] ), 'paid order is not looked up again' );
}

function test_thankyou_ignores_a_foreign_wallet_transaction(): void {
	amboss_test_reset();
	$order = payment_order( 8 );
	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_live',
			'status'    => 'COMPLETED',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_other',
		)
	);

	Amboss_Reconcile::on_thankyou( 8 );
	check_same( 'pending', $order->get_status(), 'foreign wallet stays pending' );
	check_same( 0, $order->complete_calls, 'foreign wallet is not completed' );
}

function test_expired_poll_does_not_fail_the_order(): void {
	amboss_test_reset();
	$order = payment_order( 9 );
	check_same( 'payment.expired', amboss_event_type_from_status( 'EXPIRED' ), 'expired maps' );
	assert( false === amboss_poll_applies_event( 'payment.expired' ) );
	assert( true === amboss_poll_applies_event( 'payment.completed' ) );

	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_live',
			'status'    => 'EXPIRED',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_store',
		)
	);
	Amboss_Reconcile::on_thankyou( 9 );
	check_same( 'pending', $order->get_status(), 'expired poll stays pending' );
	check_same( 0, $order->status_changes, 'expired poll does not fail' );

	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_live',
			'status'    => 'COMPLETED',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_store',
		)
	);
	Amboss_Reconcile::on_thankyou( 9 );
	check_same( 'processing', $order->get_status(), 'late settlement still completes' );
}

function test_webhook_expired_still_fails_a_pending_order(): void {
	amboss_test_reset();
	$order = payment_order( 10 );
	$event = completed_event( 10, 'wallet_store' );
	$event['event_type'] = 'payment.expired';

	$response = Amboss_Webhook::handle( amboss_test_signed_request( $event ) );
	check_same( 200, $response->get_status(), 'expired webhook' );
	check_same( 'failed', $order->get_status(), 'signed expired fails pending' );
}

function test_sweep_reconciles_recent_pending_orders_and_is_capped(): void {
	amboss_test_reset();
	check_same( 20, Amboss_Reconcile::SWEEP_LIMIT, 'sweep cap' );
	check_same( 86400, Amboss_Reconcile::SWEEP_WINDOW_SECONDS, 'sweep window' );

	$paid = payment_order( 21, 'pending', 'tx_paid' );
	$wait = payment_order( 22, 'pending', 'tx_wait' );
	payment_order( 23, 'processing', 'tx_done' );

	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_paid',
			'status'    => 'COMPLETED',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_store',
		)
	);
	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_wait',
			'status'    => 'PENDING',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_store',
		)
	);

	Amboss_Reconcile::sweep();

	check_same( 'processing', $paid->get_status(), 'sweep completes paid' );
	check_same( 'pending', $wait->get_status(), 'sweep leaves unpaid' );
	check_same( 2, count( $GLOBALS['amboss_test_http_calls'] ), 'processing orders are not looked up' );

	amboss_test_reset();
	for ( $i = 1; $i <= 25; $i++ ) {
		payment_order( 100 + $i, 'pending', 'tx_cap_' . $i );
		amboss_test_queue_transaction(
			array(
				'id'        => 'tx_cap_' . $i,
				'status'    => 'PENDING',
				'direction' => 'RECEIVE',
				'wallet_id' => 'wallet_store',
			)
		);
	}
	Amboss_Reconcile::sweep();
	check_same( 20, count( $GLOBALS['amboss_test_http_calls'] ), 'sweep stops at the cap' );

	Amboss_Reconcile::ensure_schedule();
	assert( as_has_scheduled_action( Amboss_Reconcile::CRON_HOOK, array(), Amboss_Reconcile::ACTION_GROUP ) );
	check_same( array(), $GLOBALS['amboss_test_cron'], 'Action Scheduler replaces WP-Cron' );
}

function test_action_scheduler_clears_the_wp_cron_fallback(): void {
	amboss_test_reset();
	$GLOBALS['amboss_test_cron'][ Amboss_Reconcile::CRON_HOOK ] = array( 'timestamp' => time() );
	Amboss_Reconcile::ensure_schedule();
	assert( as_has_scheduled_action( Amboss_Reconcile::CRON_HOOK, array(), Amboss_Reconcile::ACTION_GROUP ) );
	check_same( false, wp_next_scheduled( Amboss_Reconcile::CRON_HOOK ), 'cron fallback cleared' );
}

function test_concurrent_lock_blocks_a_second_completion(): void {
	amboss_test_reset();
	$order = payment_order( 30 );
	$key   = substr( $GLOBALS['wpdb']->prefix . 'amboss_' . md5( Amboss_Lock::order_key( 30 ) ), 0, 64 );
	$GLOBALS['amboss_test_locks'][ $key ] = true;

	$response = Amboss_Webhook::handle( amboss_test_signed_request( completed_event( 30, 'wallet_store' ) ) );
	check_same( 503, $response->get_status(), 'busy webhook' );
	check_same( 'busy', $response->get_data()['error'], 'busy error' );
	check_same( 0, $order->complete_calls, 'locked order is not completed' );

	unset( $GLOBALS['amboss_test_locks'][ $key ] );
	amboss_test_queue_transaction(
		array(
			'id'        => 'tx_live',
			'status'    => 'COMPLETED',
			'direction' => 'RECEIVE',
			'wallet_id' => 'wallet_store',
		)
	);
	$GLOBALS['amboss_test_locks'][ $key ] = true;
	Amboss_Reconcile::on_thankyou( 30 );
	check_same( 0, $order->complete_calls, 'thank-you waits for the lock' );

	unset( $GLOBALS['amboss_test_locks'][ $key ] );
	Amboss_Webhook::handle( amboss_test_signed_request( completed_event( 30, 'wallet_store' ) ) );
	Amboss_Reconcile::on_thankyou( 30 );
	check_same( 1, $order->complete_calls, 'webhook and thank-you complete once' );
}

function test_reconcile_hooks_are_registered_in_source(): void {
	$plugin = file_get_contents( __DIR__ . '/../amboss-payments.php' );
	$recon  = file_get_contents( __DIR__ . '/../includes/class-amboss-reconcile.php' );
	assert( is_string( $plugin ) && is_string( $recon ) );
	assert( false !== strpos( $plugin, 'Amboss_Reconcile::register()' ) );
	assert( false !== strpos( $recon, 'woocommerce_thankyou' ) );
	assert( false !== strpos( $recon, 'as_schedule_recurring_action' ) );
	assert( false !== strpos( $recon, 'wp_schedule_event' ) );
	assert( false !== strpos( $recon, 'payment.transaction.find_one' ) || false !== strpos( file_get_contents( __DIR__ . '/../includes/class-amboss-client.php' ), 'find_one(id: $id)' ) );
}

amboss_test_reset();
test_settings_do_not_require_a_webhook_secret();
test_blank_webhook_secret_rejects_incoming_requests();
test_wallet_id_mismatch_is_ignored();
test_matching_wallet_webhook_completes_once();
test_thankyou_confirms_a_paid_transaction();
test_thankyou_ignores_a_foreign_wallet_transaction();
test_expired_poll_does_not_fail_the_order();
test_webhook_expired_still_fails_a_pending_order();
test_sweep_reconciles_recent_pending_orders_and_is_capped();
test_action_scheduler_clears_the_wp_cron_fallback();
test_concurrent_lock_blocks_a_second_completion();
test_reconcile_hooks_are_registered_in_source();
