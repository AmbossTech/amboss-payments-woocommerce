<?php
/**
 * Pure helpers for the agent catalog: what is listed, the quote token, the
 * order token, and the per-product hold cap. No WordPress or WooCommerce calls.
 */

defined( 'ABSPATH' ) || exit;

final class Amboss_Agent_Catalog {

	/**
	 * A product is listed only when the merchant picked its category and the
	 * per-product box has not forced it out. The box cannot force a product in.
	 *
	 * @param int[] $category_ids
	 * @param int[] $selected_category_ids
	 */
	public static function visible( array $category_ids, array $selected_category_ids, bool $excluded ): bool {
		if ( $excluded || array() === $selected_category_ids ) {
			return false;
		}

		$selected = array_map( 'intval', $selected_category_ids );
		foreach ( $category_ids as $category_id ) {
			if ( in_array( (int) $category_id, $selected, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Countries the manifest may advertise. A rest-of-world flat or free zone
	 * keeps the merchant's list. Otherwise the list is cut to countries that
	 * have such a zone. The result is uppercase and unique.
	 *
	 * @param string[] $selected
	 * @param string[] $zone_countries
	 * @return string[]
	 */
	public static function ships_to( array $selected, array $zone_countries, bool $rest_of_world ): array {
		$picked = array();
		foreach ( $selected as $code ) {
			$code = strtoupper( (string) $code );
			if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
				$picked[] = $code;
			}
		}
		$picked = array_values( array_unique( $picked ) );
		if ( $rest_of_world ) {
			return $picked;
		}

		$zones = array();
		foreach ( $zone_countries as $code ) {
			$code = strtoupper( (string) $code );
			if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
				$zones[] = $code;
			}
		}

		return array_values( array_intersect( $picked, $zones ) );
	}
}

/**
 * JSON Schema for the checkout body of one simple product.
 */
final class Amboss_Agent_Schema {

	/**
	 * @param array<string, mixed> $product
	 * @return array<string, mixed>
	 */
	public static function for_product( array $product ): array {
		$stock   = $product['stock'] ?? null;
		$maximum = 99;
		if ( null !== $stock && (int) $stock > 0 ) {
			$maximum = min( 99, (int) $stock );
		}

		$properties = array(
			'email' => array(
				'type'   => 'string',
				'format' => 'email',
			),
			'items' => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => 20,
				'items'    => array(
					'type'       => 'object',
					'properties' => array(
						'product_id' => array(
							'const' => (string) ( $product['id'] ?? '' ),
						),
						'quantity'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => $maximum,
						),
					),
					'required'   => array( 'product_id', 'quantity' ),
				),
			),
		);
		$required   = array( 'email', 'items' );

		if ( true === ( $product['needs_shipping'] ?? false ) ) {
			$properties['shipping_address'] = self::address( true );
			$required[]                     = 'shipping_address';
		} elseif ( true === ( $product['needs_tax_address'] ?? false ) ) {
			$properties['billing_address'] = self::address( false );
			$required[]                    = 'billing_address';
		}

		return array(
			'type'       => 'object',
			'properties' => $properties,
			'required'   => $required,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function address( bool $shipping ): array {
		$properties = array(
			'first_name' => array( 'type' => 'string' ),
			'last_name'  => array( 'type' => 'string' ),
			'address_1'  => array( 'type' => 'string' ),
			'address_2'  => array( 'type' => 'string' ),
			'city'       => array( 'type' => 'string' ),
			'state'      => array( 'type' => 'string' ),
			'postcode'   => array( 'type' => 'string' ),
			'country'    => array(
				'type'    => 'string',
				'pattern' => '^[A-Z]{2}$',
			),
		);
		$required   = $shipping
			? array( 'address_1', 'city', 'postcode', 'country' )
			: array( 'country' );

		return array(
			'type'       => 'object',
			'properties' => $properties,
			'required'   => $required,
		);
	}
}

/**
 * Stateless quote. HMAC over a canonical payload, valid for 10 minutes.
 * The payload binds the items, a hash of the address, and the totals. It does
 * not contain the address or the email.
 */
final class Amboss_Agent_Quote {

	public const TTL_SECONDS = 600;

	/**
	 * @param array<string, mixed> $claims items, address_hash, currency, subtotal, shipping, tax, total.
	 */
	public static function issue( string $secret, array $claims, int $now ): string {
		if ( '' === $secret ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_invalid' );
		}

		$payload = array(
			'items'         => self::items( $claims['items'] ?? array() ),
			'address_hash'  => (string) ( $claims['address_hash'] ?? '' ),
			'currency'      => (string) ( $claims['currency'] ?? '' ),
			'subtotal'      => (string) ( $claims['subtotal'] ?? '' ),
			'shipping'      => (string) ( $claims['shipping'] ?? '' ),
			'tax'           => (string) ( $claims['tax'] ?? '' ),
			'total'         => (string) ( $claims['total'] ?? '' ),
			'expires_at'    => $now + self::TTL_SECONDS,
		);
		$encoded = self::encode( $payload );
		$sig     = hash_hmac( 'sha256', $encoded, $secret );

		return $encoded . '.' . $sig;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function verify( string $secret, string $token, int $now ): array {
		if ( '' === $secret ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_invalid' );
		}

		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[0] || ! preg_match( '/^[0-9a-f]{64}$/', $parts[1] ) ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_invalid' );
		}

		$expected = hash_hmac( 'sha256', $parts[0], $secret );
		if ( ! hash_equals( $expected, $parts[1] ) ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_invalid' );
		}

		$json = self::decode( $parts[0] );
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_invalid' );
		}

		$expires_at = (int) ( $data['expires_at'] ?? 0 );
		if ( $expires_at < 1 || $now >= $expires_at ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_expired' );
		}

		return array(
			'items'        => self::items( $data['items'] ?? array() ),
			'address_hash' => (string) ( $data['address_hash'] ?? '' ),
			'currency'     => (string) ( $data['currency'] ?? '' ),
			'subtotal'     => (string) ( $data['subtotal'] ?? '' ),
			'shipping'     => (string) ( $data['shipping'] ?? '' ),
			'tax'          => (string) ( $data['tax'] ?? '' ),
			'total'        => (string) ( $data['total'] ?? '' ),
			'expires_at'   => $expires_at,
		);
	}

	/**
	 * @param array<string, string>|null $address Normalized address, or null when the cart has none.
	 */
	public static function address_hash( ?array $address ): string {
		if ( null === $address ) {
			return hash( 'sha256', '' );
		}

		$canonical = array();
		foreach ( array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$canonical[ $field ] = (string) ( $address[ $field ] ?? '' );
		}

		return hash( 'sha256', (string) json_encode( $canonical ) );
	}

	/**
	 * @param mixed $items
	 * @return array<int, array{product_id: string, quantity: int}>
	 */
	public static function items( $items ): array {
		if ( ! is_array( $items ) ) {
			return array();
		}

		$rows = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$rows[] = array(
				'product_id' => (string) ( $item['product_id'] ?? '' ),
				'quantity'   => (int) ( $item['quantity'] ?? 0 ),
			);
		}

		usort(
			$rows,
			static function ( array $left, array $right ): int {
				return strcmp( $left['product_id'], $right['product_id'] );
			}
		);

		return $rows;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function encode( array $payload ): string {
		$json = (string) json_encode( $payload );
		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );
	}

	private static function decode( string $encoded ): string {
		$b64 = strtr( $encoded, '-_', '+/' );
		$pad = strlen( $b64 ) % 4;
		if ( 0 !== $pad ) {
			$b64 .= str_repeat( '=', 4 - $pad );
		}
		$json = base64_decode( $b64, true );
		if ( false === $json ) {
			throw new Amboss_Agent_Quote_Exception( 'quote_invalid' );
		}

		return $json;
	}
}

final class Amboss_Agent_Quote_Exception extends RuntimeException {}

/**
 * Stateless token for GET /orders/{id}. The payload is the order id only.
 */
final class Amboss_Agent_Order_Token {

	public static function issue( string $secret, string $order_id ): string {
		$body = 'v1.' . rtrim( strtr( base64_encode( $order_id ), '+/', '-_' ), '=' );
		return $body . '.' . hash_hmac( 'sha256', $body, $secret );
	}

	public static function verify( string $secret, string $token ): ?string {
		if ( '' === $secret || '' === $token ) {
			return null;
		}

		$dot = strrpos( $token, '.' );
		if ( false === $dot || 0 === $dot ) {
			return null;
		}

		$body = substr( $token, 0, $dot );
		$sig  = substr( $token, $dot + 1 );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $sig ) || ! hash_equals( hash_hmac( 'sha256', $body, $secret ), $sig ) ) {
			return null;
		}
		if ( 0 !== strpos( $body, 'v1.' ) ) {
			return null;
		}

		$encoded = substr( $body, 3 );
		$b64     = strtr( $encoded, '-_', '+/' );
		$pad     = strlen( $b64 ) % 4;
		if ( 0 !== $pad ) {
			$b64 .= str_repeat( '=', 4 - $pad );
		}
		$order_id = base64_decode( $b64, true );
		if ( ! is_string( $order_id ) || ! preg_match( '/^[1-9]\d*$/', $order_id ) ) {
			return null;
		}

		return $order_id;
	}
}

/**
 * Caps how many unpaid agent orders can hold one product at a time. The
 * window is the invoice lifetime, which is also how long a hold lasts.
 */
final class Amboss_Agent_Hold_Cap {

	public const LIMIT = 20;

	/**
	 * @param string[] $product_ids
	 */
	public static function assert_open( Amboss_Agent_Hit_Counter $counter, array $product_ids, int $now, int $window_seconds ): void {
		foreach ( $product_ids as $product_id ) {
			$count = $counter->increment( 'hold|' . $product_id, $window_seconds, $now );
			if ( $count > self::LIMIT ) {
				throw new Amboss_Agent_Not_Buyable( 'Too many unpaid orders for this product. Try again later.' );
			}
		}
	}
}
