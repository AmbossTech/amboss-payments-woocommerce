<?php
/**
 * L402 macaroon (libmacaroons v1, HMAC-SHA256) and preimage check.
 *
 * The root key is derived the same way as go-macaroon / libmacaroons:
 * HMAC-SHA256(key = "macaroons-key-generator", data = rootKey). The signature
 * then chains HMAC(identifier) and HMAC(each first-party caveat). The binary
 * form is standard base64, which is what an L402 client echoes back.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Failure from issuing or verifying an L402 token. The message is a stable code.
 */
class Amboss_L402_Exception extends RuntimeException {}

/**
 * A Lightning payment is proven when SHA-256(preimage) equals the invoice
 * payment hash. Both values are 32-byte hex strings.
 */
final class Amboss_L402_Preimage {

	public static function matches( string $preimage_hex, string $payment_hash_hex ): bool {
		$preimage_hex     = strtolower( trim( $preimage_hex ) );
		$payment_hash_hex = strtolower( trim( $payment_hash_hex ) );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $preimage_hex ) || ! preg_match( '/^[0-9a-f]{64}$/', $payment_hash_hex ) ) {
			return false;
		}

		$raw = hex2bin( $preimage_hex );
		if ( false === $raw ) {
			return false;
		}

		return hash_equals( $payment_hash_hex, hash( 'sha256', $raw ) );
	}
}

/**
 * Version-1 macaroon packet encoding.
 */
final class Amboss_L402_Macaroon {

	private const KEY_GENERATOR = 'macaroons-key-generator';

	/**
	 * @param string[] $caveats
	 */
	public static function issue( string $root_key, string $identifier, array $caveats, string $location = 'amboss-payments' ): string {
		if ( '' === $root_key || '' === $identifier || '' === $location ) {
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		$signature = self::initial_signature( $root_key, $identifier );
		foreach ( $caveats as $caveat ) {
			if ( '' === $caveat ) {
				throw new Amboss_L402_Exception( 'invalid_caveat' );
			}
			$signature = hash_hmac( 'sha256', $caveat, $signature, true );
		}

		$binary = self::packet( 'location', $location ) . self::packet( 'identifier', $identifier );
		foreach ( $caveats as $caveat ) {
			$binary .= self::packet( 'cid', $caveat );
		}
		$binary .= self::packet( 'signature', $signature );

		return base64_encode( $binary );
	}

	/**
	 * @return array{location: string, identifier: string, caveats: string[], signature: string}
	 */
	public static function verify( string $root_key, string $token ): array {
		if ( '' === $root_key ) {
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		$packets    = self::parse( self::decode( $token ) );
		$location   = null;
		$identifier = null;
		$caveats    = array();
		$signature  = null;

		foreach ( $packets as $packet ) {
			$field = $packet[0];
			$data  = $packet[1];
			if ( 'location' === $field && null === $location ) {
				$location = $data;
				continue;
			}
			if ( 'identifier' === $field && null === $identifier ) {
				$identifier = $data;
				continue;
			}
			if ( 'cid' === $field ) {
				if ( null !== $signature ) {
					throw new Amboss_L402_Exception( 'invalid_macaroon' );
				}
				$caveats[] = $data;
				continue;
			}
			if ( 'signature' === $field && null === $signature ) {
				$signature = $data;
				continue;
			}
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		if ( ! is_string( $identifier ) || '' === $identifier || ! is_string( $signature ) || 32 !== strlen( $signature ) ) {
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		$expected = self::initial_signature( $root_key, $identifier );
		foreach ( $caveats as $caveat ) {
			$expected = hash_hmac( 'sha256', $caveat, $expected, true );
		}
		if ( ! hash_equals( $expected, $signature ) ) {
			throw new Amboss_L402_Exception( 'bad_signature' );
		}

		return array(
			'location'   => $location ?? '',
			'identifier' => $identifier,
			'caveats'    => $caveats,
			'signature'  => $signature,
		);
	}

	private static function initial_signature( string $root_key, string $identifier ): string {
		$derived = hash_hmac( 'sha256', $root_key, self::KEY_GENERATOR, true );
		return hash_hmac( 'sha256', $identifier, $derived, true );
	}

	private static function packet( string $field, string $data ): string {
		$length = 4 + strlen( $field ) + 1 + strlen( $data ) + 1;
		if ( $length > 0xffff ) {
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		return sprintf( '%04x', $length ) . $field . ' ' . $data . "\n";
	}

	/**
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function parse( string $binary ): array {
		$packets = array();
		$offset  = 0;
		$total   = strlen( $binary );
		while ( $offset < $total ) {
			if ( $total - $offset < 6 ) {
				throw new Amboss_L402_Exception( 'invalid_macaroon' );
			}
			$size_hex = substr( $binary, $offset, 4 );
			if ( ! preg_match( '/^[0-9a-f]{4}$/', $size_hex ) ) {
				throw new Amboss_L402_Exception( 'invalid_macaroon' );
			}
			$size = (int) hexdec( $size_hex );
			if ( $size < 6 || $offset + $size > $total ) {
				throw new Amboss_L402_Exception( 'invalid_macaroon' );
			}
			$packet = substr( $binary, $offset, $size );
			if ( "\n" !== $packet[ $size - 1 ] ) {
				throw new Amboss_L402_Exception( 'invalid_macaroon' );
			}
			$body  = substr( $packet, 4, $size - 5 );
			$space = strpos( $body, ' ' );
			if ( false === $space || 0 === $space ) {
				throw new Amboss_L402_Exception( 'invalid_macaroon' );
			}
			$packets[] = array( substr( $body, 0, $space ), substr( $body, $space + 1 ) );
			$offset   += $size;
		}

		if ( array() === $packets ) {
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		return $packets;
	}

	private static function decode( string $token ): string {
		$token   = trim( $token );
		$decoded = base64_decode( $token, true );
		if ( false !== $decoded && '' !== $decoded && base64_encode( $decoded ) === $token ) {
			return $decoded;
		}

		$url       = strtr( $token, '-_', '+/' );
		$remainder = strlen( $url ) % 4;
		if ( 0 !== $remainder ) {
			$url .= str_repeat( '=', 4 - $remainder );
		}
		$decoded = base64_decode( $url, true );
		if ( false === $decoded || '' === $decoded ) {
			throw new Amboss_L402_Exception( 'invalid_macaroon' );
		}

		return $decoded;
	}
}

/**
 * L402 macaroon bound to the order id, the minor-unit total, and the invoice.
 *
 * expires_at is the invoice expiry, for the client. It is not checked on
 * replay: a node only settles an unexpired invoice, so a preimage that matches
 * the payment hash proves an on-time payment whenever it is presented.
 */
final class Amboss_L402_Token {

	private const CAVEATS = array( 'order_id', 'amount', 'currency', 'payment_hash', 'expires_at' );

	/**
	 * @return array{macaroon: string, header: string, caveats: array<string, string>}
	 */
	public static function issue(
		string $secret,
		string $order_id,
		string $minor_amount,
		string $currency,
		string $payment_hash,
		int $expires_at,
		string $invoice
	): array {
		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $order_id ) ) {
			throw new Amboss_L402_Exception( 'invalid_caveat' );
		}
		if ( ! preg_match( '/^[1-9]\d*$/', $minor_amount ) ) {
			throw new Amboss_L402_Exception( 'invalid_caveat' );
		}
		if ( ! preg_match( '/^[A-Z0-9]{3,6}$/', $currency ) ) {
			throw new Amboss_L402_Exception( 'invalid_caveat' );
		}
		$payment_hash = strtolower( $payment_hash );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $payment_hash ) ) {
			throw new Amboss_L402_Exception( 'invalid_caveat' );
		}
		if ( $expires_at < 1 || '' === $invoice ) {
			throw new Amboss_L402_Exception( 'invalid_caveat' );
		}

		$caveats = array(
			'order_id'     => $order_id,
			'amount'       => $minor_amount,
			'currency'     => $currency,
			'payment_hash' => $payment_hash,
			'expires_at'   => (string) $expires_at,
		);
		$lines   = array();
		foreach ( $caveats as $name => $value ) {
			$lines[] = $name . ' = ' . $value;
		}

		$macaroon = Amboss_L402_Macaroon::issue( $secret, 'l402-order-' . $order_id, $lines, 'amboss-payments' );

		return array(
			'macaroon' => $macaroon,
			'header'   => self::www_authenticate( $macaroon, $invoice ),
			'caveats'  => $caveats,
		);
	}

	/**
	 * @return array{order_id: string, amount: string, currency: string, payment_hash: string, expires_at: int}
	 */
	public static function verify( string $secret, string $macaroon, string $preimage_hex ): array {
		$parsed  = Amboss_L402_Macaroon::verify( $secret, $macaroon );
		$caveats = self::caveat_map( $parsed['caveats'] );
		if ( ( $parsed['identifier'] ?? '' ) !== 'l402-order-' . $caveats['order_id'] ) {
			throw new Amboss_L402_Exception( 'bad_signature' );
		}
		if ( ! Amboss_L402_Preimage::matches( $preimage_hex, $caveats['payment_hash'] ) ) {
			throw new Amboss_L402_Exception( 'preimage_mismatch' );
		}

		return array(
			'order_id'     => $caveats['order_id'],
			'amount'       => $caveats['amount'],
			'currency'     => $caveats['currency'],
			'payment_hash' => $caveats['payment_hash'],
			'expires_at'   => (int) $caveats['expires_at'],
		);
	}

	public static function www_authenticate( string $macaroon, string $invoice ): string {
		return 'L402 macaroon="' . self::quote( $macaroon ) . '", invoice="' . self::quote( $invoice ) . '"';
	}

	/**
	 * @return array{macaroon: string, preimage: string}
	 */
	public static function parse_authorization( string $header ): array {
		if ( ! preg_match( '/^\s*L402\s+(\S+)\s*$/i', $header, $matches ) ) {
			throw new Amboss_L402_Exception( 'invalid_authorization' );
		}
		$parts = explode( ':', $matches[1], 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			throw new Amboss_L402_Exception( 'invalid_authorization' );
		}

		return array(
			'macaroon' => $parts[0],
			'preimage' => $parts[1],
		);
	}

	/**
	 * A token holder can append caveats and re-sign them, so a key that appears
	 * twice, or one this code does not issue, is rejected instead of read.
	 *
	 * @param string[] $lines
	 * @return array{order_id: string, amount: string, currency: string, payment_hash: string, expires_at: string}
	 */
	private static function caveat_map( array $lines ): array {
		$map = array();
		foreach ( $lines as $line ) {
			$parts = explode( ' = ', $line, 2 );
			if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
				throw new Amboss_L402_Exception( 'invalid_caveat' );
			}
			if ( isset( $map[ $parts[0] ] ) || ! in_array( $parts[0], self::CAVEATS, true ) ) {
				throw new Amboss_L402_Exception( 'invalid_caveat' );
			}
			$map[ $parts[0] ] = $parts[1];
		}

		foreach ( self::CAVEATS as $required ) {
			if ( ! isset( $map[ $required ] ) || ! is_string( $map[ $required ] ) || '' === $map[ $required ] ) {
				throw new Amboss_L402_Exception( 'invalid_caveat' );
			}
		}
		if ( ! preg_match( '/^[1-9]\d*$/', $map['amount'] ) || ! preg_match( '/^\d+$/', $map['expires_at'] ) ) {
			throw new Amboss_L402_Exception( 'invalid_caveat' );
		}

		return array(
			'order_id'     => $map['order_id'],
			'amount'       => $map['amount'],
			'currency'     => $map['currency'],
			'payment_hash' => strtolower( $map['payment_hash'] ),
			'expires_at'   => $map['expires_at'],
		);
	}

	private static function quote( string $value ): string {
		return str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value );
	}
}
