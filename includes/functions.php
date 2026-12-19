<?php

defined( 'ABSPATH' ) || exit;

const AMBOSS_WEBHOOK_TOLERANCE_SECONDS = 300;

/**
 * Verifies an Amboss webhook the same way as Payments.webhooks.verify in the
 * TypeScript SDK: HMAC-SHA256 over "{timestamp}.{raw body}", hex-encoded.
 *
 * @return array<string, mixed> The decoded event.
 * @throws InvalidArgumentException When the signature, timestamp or body is invalid.
 */
function amboss_verify_webhook( string $secret, string $raw_body, string $signature, string $timestamp, int $now ): array {
	if ( '' === $secret ) {
		throw new InvalidArgumentException( 'missing_secret' );
	}
	if ( '' === $signature ) {
		throw new InvalidArgumentException( 'missing_signature' );
	}
	if ( ! is_numeric( $timestamp ) ) {
		throw new InvalidArgumentException( 'invalid_timestamp' );
	}
	if ( abs( $now - (int) $timestamp ) > AMBOSS_WEBHOOK_TOLERANCE_SECONDS ) {
		throw new InvalidArgumentException( 'timestamp_out_of_tolerance' );
	}
	if ( ! preg_match( '/^[0-9a-f]{64}$/i', $signature ) ) {
		throw new InvalidArgumentException( 'invalid_signature_format' );
	}

	$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
	if ( ! hash_equals( $expected, strtolower( $signature ) ) ) {
		throw new InvalidArgumentException( 'signature_mismatch' );
	}

	$event = json_decode( $raw_body, true );
	if ( ! is_array( $event ) ) {
		throw new InvalidArgumentException( 'invalid_payload_json' );
	}

	return $event;
}

/**
 * A store can take payments with an API key and a wallet ID. The webhook
 * secret is optional: without it, the thank-you page and the pending-order
 * sweep confirm payments with Payments: Read.
 *
 * @param array<string, mixed> $settings Saved gateway settings.
 */
function amboss_settings_are_configured( array $settings ): bool {
	return '' !== (string) ( $settings['api_key'] ?? '' )
		&& '' !== (string) ( $settings['wallet_id'] ?? '' );
}

/**
 * When the store has a wallet ID, the payload must carry the same ID.
 * An empty configured wallet skips the check. A missing payload wallet fails it.
 *
 * @param mixed $payload_wallet_id wallet_id from a webhook or a transaction.
 */
function amboss_wallet_ids_match( string $configured_wallet_id, $payload_wallet_id ): bool {
	if ( '' === $configured_wallet_id ) {
		return true;
	}
	if ( ! is_string( $payload_wallet_id ) || '' === $payload_wallet_id ) {
		return false;
	}
	if ( strlen( $configured_wallet_id ) !== strlen( $payload_wallet_id ) ) {
		return false;
	}

	return hash_equals( $configured_wallet_id, $payload_wallet_id );
}

/**
 * Maps a PaymentsTransaction status to the webhook event the order logic uses.
 * GraphQL returns COMPLETED; a webhook payload uses completed.
 */
function amboss_event_type_from_status( string $status ): string {
	$map = array(
		'COMPLETED' => 'payment.completed',
		'FAILED'    => 'payment.failed',
		'EXPIRED'   => 'payment.expired',
		'PENDING'   => 'payment.pending',
	);
	$key = strtoupper( $status );

	return $map[ $key ] ?? '';
}

/**
 * A poll may complete or fail an order. It must not fail an order because the
 * transaction is EXPIRED: an expired checkout can still settle when a late
 * payment confirms, and a new checkout can still pay the same WooCommerce order.
 * Signed payment.expired webhooks keep the existing terminal behaviour.
 */
function amboss_poll_applies_event( string $event_type ): bool {
	return in_array( $event_type, array( 'payment.completed', 'payment.failed' ), true );
}

/**
 * Thank-you confirmation and the sweep look up unpaid Amboss orders that still
 * have a saved transaction ID.
 */
function amboss_order_awaits_confirmation( string $payment_method, string $status, bool $is_paid, string $transaction_id ): bool {
	if ( $is_paid || '' === $transaction_id ) {
		return false;
	}
	if ( ! in_array( $payment_method, array( 'amboss', 'amboss_cashapp' ), true ) ) {
		return false;
	}

	return in_array( $status, array( 'pending', 'on-hold', 'failed' ), true );
}
