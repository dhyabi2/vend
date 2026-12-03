<?php
/**
 * Part of omnipay-nano (copied from the Nano Payments for WooCommerce core, same tests).
 *
 * @package OmnipayNano
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Omnipay\Nano\Core;

/**
 * Decides whether a node's block_info reply (json_block=true) pays one order. No network and no key.
 */
final class Verifier {
	/**
	 * Whether the text is a 64-hex block hash.
	 *
	 * @param string $hash The submitted hash.
	 * @return bool
	 */
	public static function is_block_hash( string $hash ): bool {
		return 1 === preg_match( '/^[0-9A-Fa-f]{64}$/', trim( $hash ) );
	}

	/**
	 * Decode a block_info reply; null for anything that is not a block (an error object, not JSON).
	 *
	 * @param string $body The node's reply body.
	 * @return array|null
	 */
	public static function parse_block_info( string $body ): ?array {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || isset( $data['error'] ) || ! is_array( $data['contents'] ?? null ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Why the block does not pay the order, as a reason code, or '' when it does.
	 *
	 * @param array  $block_info The node's block_info reply.
	 * @param string $pay_to The store's account stored on the order.
	 * @param string $raw The raw owed, stored on the order.
	 * @param string $representative The order's binding, stored on the order.
	 * @return string
	 */
	public static function refusal( array $block_info, string $pay_to, string $raw, string $representative ): string {
		$contents = is_array( $block_info['contents'] ?? null ) ? $block_info['contents'] : array();
		$amount   = is_string( $block_info['amount'] ?? null ) ? $block_info['amount'] : '';
		$subtype  = $block_info['subtype'] ?? ( $contents['subtype'] ?? null );

		return match ( true ) {
			! in_array( $block_info['confirmed'] ?? null, array( true, 'true' ), true ) => 'unconfirmed',
			'send' !== $subtype || ! is_string( $block_info['block_account'] ?? null ) => 'not_send',
			! Amount::is_raw( $amount ) => 'bad_amount',
			! Address::matches( $contents['link_as_account'] ?? null, $pay_to ) => 'wrong_account',
			! Amount::at_least( $amount, $raw ) => 'underpaid',
			! Address::matches( $contents['representative'] ?? null, $representative ) => 'not_bound',
			default => '',
		};
	}

	/**
	 * What a block hash already claimed by this plugin means for a new claim of it.
	 *
	 * @param array|null $existing The claim row for this hash: order_key, done.
	 * @param string     $order_key The order now being paid.
	 * @return string 'new' (unclaimed), 'resume' (claimed by this order, completion not recorded),
	 *                'repeat' (this order, already completed) or 'used' (another order).
	 */
	public static function claim_state( ?array $existing, string $order_key ): string {
		if ( null === $existing ) {
			return 'new';
		}
		if ( (string) ( $existing['order_key'] ?? '' ) !== $order_key ) {
			return 'used';
		}

		return ! empty( $existing['done'] ) ? 'repeat' : 'resume';
	}
}
