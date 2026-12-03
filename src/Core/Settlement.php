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
 * Settles one order with one submitted block hash: the five checks, then claims that hold once.
 *
 * Confirmed block, payTo = the merchant's account, at least the raw owed, bound to this order, settled once. Two
 * claims decide: the block's (one block pays one order) and the order's slot (one order is answered 'paid' once,
 * ever, whichever bound block pays it). A second block for an order that already has a paid block is refused
 * 'order_paid' before any node read. The application fulfils the order only on 'paid' and then calls mark_done()
 * (CompletePurchaseResponse::markSettled). A 'repeat' carries 'fulfilled': false means 'paid' was given for this
 * block but mark_done() was not reached; the application finishes from its own record of the order, never by
 * treating the repeat as a new payment.
 */
final class Settlement
{
    /** @var ClaimStore */
    private $store;

    /** @var callable fn(string $hash): ?array, the node's block_info reply */
    private $read_block;

    public function __construct(ClaimStore $store, callable $read_block)
    {
        $this->store = $store;
        $this->read_block = $read_block;
    }

    /**
     * Check a submitted hash against an order's stored quote and claim it.
     *
     * @param string $order_key From Binding::order_key().
     * @param array  $quote The quote stored with the order at purchase (pay_to, raw, representative).
     * @param string $hash The submitted block hash.
     * @return array{status:string,reason:string,hash:string,fulfilled:bool} status 'paid', 'repeat' or 'refused'.
     */
    public function settle(string $order_key, array $quote, string $hash): array
    {
        if (!Verifier::is_block_hash($hash)) {
            return self::result('refused', 'bad_hash', '');
        }
        $hash = strtoupper(trim($hash));

        // The quote must still be the one this order's binding was made from.
        $raw = (string) ($quote['raw'] ?? '');
        if (!Address::is_valid((string) ($quote['pay_to'] ?? '')) || !Amount::is_raw($raw)
            || ($quote['representative'] ?? null) !== Binding::representative($order_key, (string) $quote['pay_to'], $raw)) {
            return self::result('refused', 'bad_quote', $hash);
        }

        $state = Verifier::claim_state($this->store->find($hash), $order_key);
        if ('used' === $state) {
            return self::result('refused', 'used', $hash);
        }
        $slot = $this->store->order($order_key);
        if (null !== $slot) {
            // 'resume': this order holds a claim of the hash from a run that stopped before its take of the slot.
            return $this->answer_slot($slot, $order_key, $hash, 'resume' === $state);
        }

        $block = ($this->read_block)($hash);
        if (!is_array($block)) {
            return self::result('refused', 'no_block', $hash);
        }
        $reason = Verifier::refusal($block, (string) $quote['pay_to'], $raw, (string) $quote['representative']);
        if ('' !== $reason) {
            return self::result('refused', $reason, $hash);
        }

        if ('new' === $state && !$this->store->insert($hash, $order_key)
            && 'used' === Verifier::claim_state($this->store->find($hash), $order_key)) {
            // Lost a race: another order claimed the hash between find() and insert().
            return self::result('refused', 'used', $hash);
        }

        // The block is this order's. Only the request whose take of the order's slot succeeds answers 'paid'.
        if (!$this->store->take_order($order_key, $hash)) {
            $slot = $this->store->order($order_key);
            if (null === $slot) {
                $this->store->mark_late($hash, $order_key);
                return self::result('refused', 'order_paid', $hash);
            }

            return $this->answer_slot($slot, $order_key, $hash, true);
        }

        return self::result('paid', '', $hash);
    }

    /**
     * The answer for an order whose slot is taken. When another block holds it and this order also holds a claim
     * of this hash, that claim is marked late (a second payment for one order), so it never looks in flight.
     *
     * @param array{block_hash:string,done:bool} $slot
     */
    private function answer_slot(array $slot, string $order_key, string $hash, bool $claimed): array
    {
        if ($claimed && $slot['block_hash'] !== $hash) {
            $this->store->mark_late($hash, $order_key);
        }

        return self::from_slot($slot, $hash);
    }

    /**
     * The answer for an order whose slot is already taken.
     *
     * @param array{block_hash:string,done:bool} $slot
     * @param string $hash
     * @return array{status:string,reason:string,hash:string,fulfilled:bool}
     */
    private static function from_slot(array $slot, string $hash): array
    {
        if ($slot['block_hash'] !== $hash) {
            return self::result('refused', 'order_paid', $hash);
        }

        return self::result('repeat', $slot['done'] ? '' : 'in_progress', $hash, $slot['done']);
    }

    /**
     * @return array{status:string,reason:string,hash:string,fulfilled:bool}
     */
    private static function result(string $status, string $reason, string $hash, bool $fulfilled = false): array
    {
        return array('status' => $status, 'reason' => $reason, 'hash' => $hash, 'fulfilled' => $fulfilled);
    }
}
