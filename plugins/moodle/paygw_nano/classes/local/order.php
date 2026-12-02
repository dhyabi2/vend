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
 * One Nano order: what is owed for one payable, to which account, and how the send is bound to it.
 *
 * A Nano send carries no memo, so a bare block hash only proves that an amount reached an account. The buyer
 * therefore sets the representative of the send block to an account derived from the order (xno-binding v1,
 * option C):
 *
 *   commitment = SHA256("xno-binding/v1/rep|" + orderKey + "|" + payTo + "|" + raw)
 *
 * which makes the block belong to exactly one order at exactly one price.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class order {
    /** @var string Domain separator of the binding. */
    private const DOMAIN = 'xno-binding/v1/rep|';

    /**
     * The key of an order: who pays for which payable.
     *
     * @param string $component
     * @param string $paymentarea
     * @param int $itemid
     * @param int $userid
     * @return string
     */
    public static function key(string $component, string $paymentarea, int $itemid, int $userid): string {
        return 'moodle-payment:' . $component . ':' . $paymentarea . ':' . $itemid . ':' . $userid;
    }

    /**
     * The representative account that binds a send to this order, pay-to account and raw amount.
     *
     * @param string $orderkey
     * @param string $payto
     * @param string $raw
     * @return string
     */
    public static function representative(string $orderkey, string $payto, string $raw): string {
        $commitment = hash('sha256', self::DOMAIN . $orderkey . '|' . $payto . '|' . amount::normalize_raw($raw));

        return address::from_public_key($commitment);
    }

    /**
     * Parse the administrator's rates: one "CUR rate" per line ("EUR 0.85" = 0.85 XNO for one euro).
     *
     * @param string $text
     * @return array currency code => rate
     */
    public static function parse_rates(string $text): array {
        $rates = [];
        foreach (preg_split('/\R/', $text) as $number => $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }
            if (1 !== preg_match('/^([A-Z]{3})\s*[=:\s]\s*(\d+(?:\.\d+)?)$/', $line, $m)) {
                throw new \InvalidArgumentException('Rate line ' . ($number + 1) . ' is not "CUR rate".');
            }
            if (isset($rates[$m[1]])) {
                throw new \InvalidArgumentException('Rate line ' . ($number + 1) . ' repeats ' . $m[1] . '.');
            }
            // Refuses a zero rate or one finer than a whole raw for any 4-place price.
            amount::raw_for_price('1', $m[2]);
            $rates[$m[1]] = $m[2];
        }

        return $rates;
    }

    /**
     * Everything the buyer needs to pay, and the verifier needs to check, for one order.
     *
     * @param float $cost the rounded cost of the payable, surcharge included
     * @param string $currency
     * @param string $ratestext the gateway's rates setting
     * @param string $payto the gateway's account
     * @param string $orderkey
     * @return array payto, raw, xno, representative
     */
    public static function quote(float $cost, string $currency, string $ratestext, string $payto, string $orderkey): array {
        if (!address::is_valid($payto)) {
            throw new \InvalidArgumentException('The pay-to account is not a valid Nano address.');
        }
        $rates = self::parse_rates($ratestext);
        if (!isset($rates[$currency])) {
            throw new \InvalidArgumentException('No XNO rate is configured for ' . $currency . '.');
        }

        // The payment subsystem has already rounded the cost to the currency's minor unit.
        $raw = amount::raw_for_price(sprintf('%.4F', $cost), $rates[$currency]);

        return [
            'payto' => $payto,
            'raw' => $raw,
            'xno' => amount::raw_to_xno($raw),
            'representative' => self::representative($orderkey, $payto, $raw),
        ];
    }
}
