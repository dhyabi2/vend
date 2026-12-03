<?php
/**
 * Part of omnipay-nano.
 *
 * @package OmnipayNano
 * @license MIT
 */

declare(strict_types=1);

namespace Omnipay\Nano\Core;

/**
 * Durable record of which block hash paid which order, held two ways:
 * - a claim per block hash (one block pays at most one order), and
 * - a slot per order (one order is answered 'paid' at most once, whatever block pays it).
 * The shipped implementation (PdoClaimStore) keeps both in tables whose primary keys decide, so a claim survives a
 * restart and two racing requests cannot both insert it.
 */
interface ClaimStore
{
    /**
     * The claim of a block hash, or null.
     *
     * @param string $hash Uppercase 64-hex block hash.
     * @return array{order_key:string,done:bool,late:bool}|null done is true only after mark_done(); late only
     *         after mark_late().
     */
    public function find(string $hash): ?array;

    /**
     * Insert the claim; false when the hash is already claimed (by anyone).
     *
     * @param string $hash Uppercase 64-hex block hash.
     * @param string $order_key The order it pays.
     * @return bool
     */
    public function insert(string $hash, string $order_key): bool;

    /**
     * The slot of an order, or null when no block has been given 'paid' for it.
     *
     * @param string $order_key The order.
     * @return array{block_hash:string,done:bool}|null done is true only after mark_done().
     */
    public function order(string $order_key): ?array;

    /**
     * Take the order's one slot for this block. Exactly one caller ever gets true for an order: the store decides
     * in one atomic step (an insert on the order's primary key), never after a separate read. There is no lease:
     * a process that stopped after its take and before mark_done() leaves the slot taken and not done, which
     * order() reports, and the application finishes from its own record.
     *
     * @param string $order_key The order.
     * @param string $hash Uppercase 64-hex block hash that pays it.
     * @return bool
     */
    public function take_order(string $order_key, string $hash): bool;

    /**
     * Record that the order was completed with this hash (its claim and its order's slot).
     *
     * @param string $hash Uppercase 64-hex block hash.
     * @return void
     */
    public function mark_done(string $hash): void;

    /**
     * Mark this order's claim of a block hash as a late duplicate: the block matched and was claimed, but another
     * block already holds the order's slot. Changes only a claim row of this order that is not done; find() then
     * reports 'late' => true, so a second payment for one order is a row the application can list and refund,
     * never a row that looks in flight.
     *
     * @param string $hash Uppercase 64-hex block hash.
     * @param string $order_key The order the claim names.
     * @return void
     */
    public function mark_late(string $hash, string $order_key): void;
}
