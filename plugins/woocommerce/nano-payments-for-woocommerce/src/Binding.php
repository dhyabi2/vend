<?php
/**
 * Part of Nano Payments for WooCommerce.
 *
 * @package NanoPaymentsWC
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace NanoPaymentsWC;

/**
 * One Nano order: what is owed for one WooCommerce order, to which account, and how the send is bound to it.
 *
 * A Nano send carries no memo, so a bare block hash only proves that an amount reached an account. The buyer
 * therefore sets the representative of the send block to an account derived from the order (xno-binding v1,
 * option C):
 *
 *   commitment = SHA256("xno-binding/v1/rep|" + orderKey + "|" + payTo + "|" + raw)
 *
 * which makes the block belong to exactly one order at exactly one price.
 */
final class Binding {
	/** Domain separator of the binding. */
	private const DOMAIN = 'xno-binding/v1/rep|';

	/**
	 * The key of an order: the order id and WooCommerce's own random order key ("wc_order_...").
	 *
	 * @param int    $order_id The order id.
	 * @param string $wc_order_key The order's order key.
	 * @return string
	 */
	public static function order_key( int $order_id, string $wc_order_key ): string {
		if ( $order_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/', $wc_order_key ) ) {
			throw new \InvalidArgumentException( 'An order key is a positive order id and its wc_order_ key.' );
		}

		return 'woocommerce-order:' . $order_id . ':' . $wc_order_key;
	}

	/**
	 * The representative account that binds a send to this order, pay-to account and raw amount.
	 *
	 * @param string $order_key From order_key().
	 * @param string $pay_to The store's account.
	 * @param string $raw The raw owed.
	 * @return string
	 */
	public static function representative( string $order_key, string $pay_to, string $raw ): string {
		$commitment = hash( 'sha256', self::DOMAIN . $order_key . '|' . $pay_to . '|' . Amount::normalize_raw( $raw ) );

		return Address::from_public_key( $commitment );
	}

	/**
	 * Parse the store's rates: one "CUR rate" per line ("EUR 0.85" = 0.85 XNO for one euro).
	 *
	 * @param string $text The rates setting.
	 * @return array<string,string> Currency code => rate.
	 */
	public static function parse_rates( string $text ): array {
		$rates = array();
		foreach ( preg_split( '/\R/', $text ) as $number => $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( 1 !== preg_match( '/^([A-Z]{3})\s*[=:\s]\s*(\d+(?:\.\d+)?)$/', $line, $m ) ) {
				throw new \InvalidArgumentException( 'Rate line ' . ( $number + 1 ) . ' is not "CUR rate".' );
			}
			if ( isset( $rates[ $m[1] ] ) ) {
				throw new \InvalidArgumentException( 'Rate line ' . ( $number + 1 ) . ' repeats ' . $m[1] . '.' );
			}
			// Refuses a zero rate or one finer than a whole raw for any 4-place price.
			Amount::raw_for_price( '1', $m[2] );
			$rates[ $m[1] ] = $m[2];
		}

		return $rates;
	}

	/**
	 * Everything the buyer needs to pay, and the verifier needs to check, for one order.
	 *
	 * Fixed at checkout and stored on the order, so a later change of rate never changes what an order owes.
	 *
	 * @param string $total The order total as WooCommerce formats it (a decimal string, at most 4 places).
	 * @param string $currency The order's currency code.
	 * @param string $rates_text The rates setting.
	 * @param string $pay_to The store's account.
	 * @param string $order_key From order_key().
	 * @return array{pay_to:string,raw:string,xno:string,representative:string}
	 */
	public static function quote( string $total, string $currency, string $rates_text, string $pay_to, string $order_key ): array {
		if ( ! Address::is_valid( $pay_to ) ) {
			throw new \InvalidArgumentException( 'The pay-to account is not a valid Nano address.' );
		}
		$rates = self::parse_rates( $rates_text );
		if ( ! isset( $rates[ $currency ] ) ) {
			throw new \InvalidArgumentException( 'No XNO rate is configured for ' . $currency . '.' );
		}

		$raw = Amount::raw_for_price( $total, $rates[ $currency ] );

		return array(
			'pay_to'         => $pay_to,
			'raw'            => $raw,
			'xno'            => Amount::raw_to_xno( $raw ),
			'representative' => self::representative( $order_key, $pay_to, $raw ),
		);
	}

	/**
	 * Whether a node RPC URL may be used: https, or plain http only to this machine.
	 *
	 * @param string $url The setting.
	 * @return bool
	 */
	public static function is_node_url( string $url ): bool {
		$parts = parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] ?? '' );

		return 'https' === $scheme
			|| ( 'http' === $scheme && in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1', '[::1]' ), true ) );
	}
}
