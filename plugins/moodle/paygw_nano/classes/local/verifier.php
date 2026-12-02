<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace paygw_nano\local;

/**
 * Decides whether a node's block_info reply (json_block=true) pays one order, and whether a block is still free.
 *
 * No network and no key: the caller reads the block from the configured node and passes the reply here.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verifier {
    /**
     * Whether the text is a 64-hex block hash.
     *
     * @param string $hash
     * @return bool
     */
    public static function is_block_hash(string $hash): bool {
        return 1 === preg_match('/^[0-9A-Fa-f]{64}$/', trim($hash));
    }

    /**
     * Why the block does not pay the order, as a language string id of paygw_nano, or '' when it does.
     *
     * @param array $blockinfo the node's block_info reply
     * @param string $payto
     * @param string $raw
     * @param string $representative
     * @return string
     */
    public static function refusal(array $blockinfo, string $payto, string $raw, string $representative): string {
        $contents = is_array($blockinfo['contents'] ?? null) ? $blockinfo['contents'] : [];
        $amount = is_string($blockinfo['amount'] ?? null) ? $blockinfo['amount'] : '';
        $subtype = $blockinfo['subtype'] ?? ($contents['subtype'] ?? null);

        return match (true) {
            !in_array($blockinfo['confirmed'] ?? null, [true, 'true'], true) => 'refusal_unconfirmed',
            'send' !== $subtype || !is_string($blockinfo['block_account'] ?? null) => 'refusal_notsend',
            !amount::is_raw($amount) => 'refusal_badamount',
            !address::matches($contents['link_as_account'] ?? null, $payto) => 'refusal_wrongaccount',
            !amount::at_least($amount, $raw) => 'refusal_underpaid',
            !address::matches($contents['representative'] ?? null, $representative) => 'refusal_notbound',
            default => '',
        };
    }

    /**
     * What a block hash already stored by this plugin means for a new claim of it.
     *
     * @param \stdClass|null $existing the paygw_nano row holding this block hash, if any
     * @param string $orderkey the order now being paid
     * @return string 'new' (unclaimed), 'repeat' (this order, already delivered) or 'used' (another order)
     */
    public static function claim_state(?\stdClass $existing, string $orderkey): string {
        if (null === $existing) {
            return 'new';
        }

        return ((string) $existing->orderkey === $orderkey && (int) $existing->paymentid > 0) ? 'repeat' : 'used';
    }
}
