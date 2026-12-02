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
 * Settles one order with one submitted block hash: the five checks, then a claim that holds once.
 *
 * Confirmed block, payTo = the store's account, at least the raw owed, bound to this order, settled once. The
 * caller completes the order only on 'paid' and then calls mark_done(); WooCommerce's payment_complete() does not
 * look for the same transaction id on another order, so the claim is what refuses a replay, and the claim's take
 * is what stops two racing requests for the same order from both completing it.
 */
final class Settlement {
	/**
	 * Constructor.
	 *
	 * @param ClaimStore $store The claims.
	 * @param callable   $read_block fn(string $hash): ?array, the node's block_info reply.
	 */
	public function __construct( private ClaimStore $store, private $read_block ) {
	}

	/**
	 * Check a submitted hash against an order's stored quote and claim it.
	 *
	 * @param int    $order_id The order id.
	 * @param string $order_key From Binding::order_key().
	 * @param array  $quote The quote stored on the order at checkout (pay_to, raw, representative).
	 * @param string $hash The submitted block hash.
	 * @return array{status:string,reason:string,hash:string} status 'paid', 'repeat' or 'refused'.
	 */
	public function settle( int $order_id, string $order_key, array $quote, string $hash ): array {
		if ( ! Verifier::is_block_hash( $hash ) ) {
			return self::result( 'refused', 'bad_hash', '' );
		}
		$hash = strtoupper( trim( $hash ) );

		// The quote must still be the one this order's binding was made from.
		$raw = (string) ( $quote['raw'] ?? '' );
		if ( ! Address::is_valid( (string) ( $quote['pay_to'] ?? '' ) ) || ! Amount::is_raw( $raw )
			|| ( $quote['representative'] ?? null ) !== Binding::representative( $order_key, (string) $quote['pay_to'], $raw ) ) {
			return self::result( 'refused', 'bad_quote', $hash );
		}

		$state = Verifier::claim_state( $this->store->find( $hash ), $order_key );
		if ( 'used' === $state ) {
			return self::result( 'refused', 'used', $hash );
		}
		if ( 'repeat' === $state ) {
			return self::result( 'repeat', '', $hash );
		}

		$block = ( $this->read_block )( $hash );
		if ( ! is_array( $block ) ) {
			return self::result( 'refused', 'no_block', $hash );
		}
		$reason = Verifier::refusal( $block, (string) $quote['pay_to'], $raw, (string) $quote['representative'] );
		if ( '' !== $reason ) {
			return self::result( 'refused', $reason, $hash );
		}

		if ( 'new' === $state && ! $this->store->insert( $hash, $order_key, $order_id ) ) {
			// Lost a race: another request claimed the hash between find() and insert().
			$state = Verifier::claim_state( $this->store->find( $hash ), $order_key );
			if ( 'used' === $state ) {
				return self::result( 'refused', 'used', $hash );
			}
			// 'repeat' or 'resume': a concurrent request for this same order won the insert and completes the
			// order itself. Only the request whose insert succeeded (or a resume found before any insert of ours)
			// may answer 'paid', so payment_complete() and the order note run once.
			return self::result( 'repeat', '', $hash );
		}

		// The claim is this order's. Two requests for the same order and hash both get here; only the one whose
		// take succeeds completes the order, the other is told it is already being processed.
		if ( ! $this->store->take( $hash, $order_key ) ) {
			return self::result( 'repeat', 'in_progress', $hash );
		}

		return self::result( 'paid', '', $hash );
	}

	/**
	 * Build a result.
	 *
	 * @param string $status The status.
	 * @param string $reason The reason code.
	 * @param string $hash The normalized hash.
	 * @return array{status:string,reason:string,hash:string}
	 */
	private static function result( string $status, string $reason, string $hash ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'hash'   => $hash,
		);
	}
}
