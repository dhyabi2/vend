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
 * Durable record of which block hash paid which order. The plugin's implementation is a database table whose
 * primary key is the block hash, so a claim survives a restart and two racing requests cannot both insert it.
 */
interface ClaimStore {
	/** Seconds a take holds before a stopped process's claim can be taken again. */
	public const LEASE_SECONDS = 600;

	/**
	 * The claim of a block hash, or null.
	 *
	 * @param string $hash Uppercase 64-hex block hash.
	 * @return array{order_key:string,done:bool}|null done is true only after mark_done().
	 */
	public function find( string $hash ): ?array;

	/**
	 * Insert the claim; false when the hash is already claimed (by anyone).
	 *
	 * @param string $hash Uppercase 64-hex block hash.
	 * @param string $order_key The order it pays.
	 * @param int    $order_id The order id, for the store's records.
	 * @return bool
	 */
	public function insert( string $hash, string $order_key, int $order_id ): bool;

	/**
	 * Take the right to complete the order with this claim. Exactly one caller gets true while the claim is open:
	 * the store decides in one atomic step (a conditional UPDATE), never after a separate read. A take older than
	 * LEASE_SECONDS can be taken again, so a process that stopped before mark_done() can be resumed.
	 *
	 * @param string $hash Uppercase 64-hex block hash.
	 * @param string $order_key The order the claim must belong to.
	 * @return bool
	 */
	public function take( string $hash, string $order_key ): bool;

	/**
	 * Record that the order was completed with this hash.
	 *
	 * @param string $hash Uppercase 64-hex block hash.
	 * @return void
	 */
	public function mark_done( string $hash ): void;
}
