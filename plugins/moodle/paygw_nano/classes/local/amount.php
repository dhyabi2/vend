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
 * Nano amounts in raw, the integer unit the protocol settles in: 1 XNO = 10^30 raw.
 *
 * Every amount is derived here from the course price (a decimal with at most 4 places, as the payment subsystem
 * rounds it) and the administrator's rate, with integer string arithmetic only, so no amount is ever rounded
 * through a float.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class amount {
    /** @var int Decimal places of one XNO in raw. */
    public const RAW_DECIMALS = 30;

    /** @var int Decimal places a price may carry. */
    public const PRICE_DECIMALS = 4;

    /** @var int Decimal places a rate may carry, so that price times rate stays a whole number of raw. */
    public const RATE_DECIMALS = 26;

    /**
     * Raw for a decimal XNO amount ("0.5" -> "500000000000000000000000000000").
     *
     * More than 30 decimals is below one raw and is refused rather than truncated.
     *
     * @param string $xno
     * @return string
     */
    public static function xno_to_raw(string $xno): string {
        return self::scale($xno, self::RAW_DECIMALS, 'An XNO amount');
    }

    /**
     * Decimal XNO for a raw amount, for display only ("500000000000000000000000000000" -> "0.5").
     *
     * @param string $raw
     * @return string
     */
    public static function raw_to_xno(string $raw): string {
        $raw = str_pad(self::normalize_raw($raw), self::RAW_DECIMALS + 1, '0', STR_PAD_LEFT);
        $integer = self::trim_integer(substr($raw, 0, -self::RAW_DECIMALS));
        $fraction = rtrim(substr($raw, -self::RAW_DECIMALS), '0');

        return '' === $fraction ? $integer : $integer . '.' . $fraction;
    }

    /**
     * Raw owed for a price at a rate of XNO per one unit of the price's currency.
     *
     * @param string $price decimal, at most 4 places, positive
     * @param string $xnoperunit decimal, at most 26 places, positive
     * @return string
     */
    public static function raw_for_price(string $price, string $xnoperunit): string {
        $pricescaled = self::scale($price, self::PRICE_DECIMALS, 'A price');
        $ratescaled = self::scale($xnoperunit, self::RATE_DECIMALS, 'A rate');
        if ('0' === $pricescaled) {
            throw new \InvalidArgumentException('A Nano payment needs a positive price.');
        }
        if ('0' === $ratescaled) {
            throw new \InvalidArgumentException('A rate must be positive.');
        }

        // Price * 10^4 times rate * 10^26 is the amount * 10^30: exactly the raw, no division.
        $raw = self::multiply_integers($pricescaled, $ratescaled);
        if (!self::is_raw($raw)) {
            throw new \InvalidArgumentException('The Nano amount for this price exceeds what one account can hold.');
        }

        return $raw;
    }

    /**
     * Whether the value is a raw integer of 1 to 39 digits.
     *
     * @param string $value
     * @return bool
     */
    public static function is_raw(string $value): bool {
        return 1 === preg_match('/^\d{1,39}$/', trim($value));
    }

    /**
     * The raw integer without leading zeros.
     *
     * @param string $value
     * @return string
     */
    public static function normalize_raw(string $value): string {
        if (!self::is_raw($value)) {
            throw new \InvalidArgumentException('A raw amount is an integer of 1 to 39 digits.');
        }

        return self::trim_integer(trim($value));
    }

    /**
     * True when the raw amount $paid is at least $required.
     *
     * @param string $paid
     * @param string $required
     * @return bool
     */
    public static function at_least(string $paid, string $required): bool {
        $paid = self::normalize_raw($paid);
        $required = self::normalize_raw($required);

        if (strlen($paid) !== strlen($required)) {
            return strlen($paid) > strlen($required);
        }

        return strcmp($paid, $required) >= 0;
    }

    /**
     * A non-negative decimal times 10^$places, as an integer string; finer decimals are refused.
     *
     * @param string $decimal
     * @param int $places
     * @param string $what
     * @return string
     */
    private static function scale(string $decimal, int $places, string $what): string {
        if (1 !== preg_match('/^(\d+)(?:\.(\d+))?$/', trim($decimal), $m)) {
            throw new \InvalidArgumentException($what . ' is a non-negative decimal.');
        }
        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($fraction) > $places) {
            throw new \InvalidArgumentException($what . ' has more than ' . $places . ' decimal places.');
        }

        return self::trim_integer($m[1] . str_pad($fraction, $places, '0'));
    }

    /**
     * Schoolbook multiplication of two non-negative integer strings.
     *
     * @param string $a
     * @param string $b
     * @return string
     */
    private static function multiply_integers(string $a, string $b): string {
        $a = self::trim_integer($a);
        $b = self::trim_integer($b);
        if ('0' === $a || '0' === $b) {
            return '0';
        }

        $result = array_fill(0, strlen($a) + strlen($b), 0);
        $adigits = array_reverse(str_split($a));
        $bdigits = array_reverse(str_split($b));

        foreach ($adigits as $i => $da) {
            foreach ($bdigits as $j => $db) {
                $result[$i + $j] += (int) $da * (int) $db;
                $result[$i + $j + 1] += intdiv($result[$i + $j], 10);
                $result[$i + $j] %= 10;
            }
        }

        return self::trim_integer(implode('', array_reverse($result)));
    }

    /**
     * Strip leading zeros, keeping "0" for zero.
     *
     * @param string $digits
     * @return string
     */
    private static function trim_integer(string $digits): string {
        $digits = ltrim($digits, '0');

        return '' === $digits ? '0' : $digits;
    }
}
