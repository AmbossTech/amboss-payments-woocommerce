<?php
/**
 * Converts a display amount into the minor-unit string Amboss expects.
 *
 * minor = display × 10^(precision), using integer arithmetic. The API rejects
 * floats, zero, and leading zeros.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Amounts {

	/**
	 * "38.99" at precision 6 gives "38990000". More decimals than the asset
	 * allows is an error: money is never rounded here.
	 */
	public static function to_minor_units( string $display_amount, int $precision ): string {
		if ( $precision < 0 || $precision > 18 ) {
			throw new InvalidArgumentException( 'Asset precision must be between 0 and 18.' );
		}

		$display_amount = trim( $display_amount );
		if ( ! preg_match( '/^(\d+)(?:\.(\d*))?$/', $display_amount, $matches ) ) {
			throw new InvalidArgumentException( 'Amount must be a non-negative decimal string.' );
		}

		$fraction = rtrim( $matches[2] ?? '', '0' );
		if ( strlen( $fraction ) > $precision ) {
			throw new InvalidArgumentException( "The amount {$display_amount} has more decimals than the wallet asset allows ({$precision})." );
		}

		$minor = ltrim( $matches[1] . str_pad( $fraction, $precision, '0' ), '0' );
		if ( '' === $minor ) {
			throw new InvalidArgumentException( 'Amount must be greater than zero.' );
		}

		return $minor;
	}
}

/**
 * Stable idempotency key derived from the WooCommerce order.
 *
 * Replays of the same attempt return the original Amboss invoice. A later
 * attempt (after expiry) is still derived from the order, not random.
 */
final class Amboss_Idempotency {

	/**
	 * @param int|string $order_id
	 */
	public static function for_order( $order_id, string $order_key, int $attempt = 1 ): string {
		if ( '' === $order_key ) {
			throw new InvalidArgumentException( 'Order key is required to derive an idempotency key.' );
		}
		if ( $attempt < 1 ) {
			throw new InvalidArgumentException( 'Invoice attempt must be 1 or greater.' );
		}

		$order_id = (string) $order_id;
		if ( '' === $order_id || ! preg_match( '/^[A-Za-z0-9_-]+$/', $order_id ) ) {
			throw new InvalidArgumentException( 'Order id cannot be used in an idempotency key.' );
		}

		$key = 'wc-' . $order_id . '-' . substr( hash( 'sha256', $order_key ), 0, 24 ) . '-a' . $attempt;
		if ( strlen( $key ) > 255 ) {
			throw new InvalidArgumentException( 'Idempotency key exceeds 255 characters.' );
		}

		return $key;
	}
}
