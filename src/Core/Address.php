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
 * Nano account addresses.
 *
 * "nano_" (or the legacy "xrb_") followed by the 256-bit public key and a 40-bit BLAKE2b checksum in Nano's
 * base32 alphabet. The checksum catches a mistyped account, so it is always verified.
 */
final class Address {
    /** @var string Nano's base32 alphabet. */
    private const ALPHABET = '13456789abcdefghijkmnopqrstuwxyz';

    /**
     * Whether the address is well formed and its checksum holds.
     *
     * @param string $address
     * @return bool
     */
    public static function is_valid(string $address): bool {
        return null !== self::public_key($address);
    }

    /**
     * The account's public key as uppercase hex, or null when the address is malformed or its checksum fails.
     *
     * @param string $address
     * @return string|null
     */
    public static function public_key(string $address): ?string {
        if (1 !== preg_match('/^(?:nano|xrb)_([13][13-9a-km-uw-z]{59})$/', trim($address), $matches)) {
            return null;
        }

        $bits = '';
        foreach (str_split($matches[1]) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
        }

        // 52 characters carry 260 bits: four zero bits of padding, then the key; then 8 characters of checksum.
        $key = self::bytes(substr($bits, 4, 256));
        $checksum = self::bytes(substr($bits, 260, 40));

        if (!hash_equals(strrev(Blake2b::hash($key, 5)), $checksum)) {
            return null;
        }

        return strtoupper(bin2hex($key));
    }

    /**
     * Encode a 32-byte public key (hex) as a "nano_" account with its checksum.
     *
     * @param string $publickeyhex
     * @return string
     */
    public static function from_public_key(string $publickeyhex): string {
        if (1 !== preg_match('/^[0-9a-fA-F]{64}$/', $publickeyhex)) {
            throw new \InvalidArgumentException('A Nano public key is 32 bytes of hex.');
        }

        $key = hex2bin(strtolower($publickeyhex));
        $checksum = strrev(Blake2b::hash($key, 5));

        $bits = '0000';
        foreach (str_split($key . $checksum) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $account = '';
        foreach (str_split($bits, 5) as $chunk) {
            $account .= self::ALPHABET[(int) bindec($chunk)];
        }

        return 'nano_' . $account;
    }

    /**
     * Compare two addresses by the key they encode, so the "xrb_" and "nano_" forms of one account match.
     *
     * @param string|null $a
     * @param string|null $b
     * @return bool
     */
    public static function matches(?string $a, ?string $b): bool {
        if (null === $a || null === $b) {
            return false;
        }

        $key = self::public_key($a);

        return null !== $key && $key === self::public_key($b);
    }

    /**
     * Pack a string of '0'/'1' characters into bytes.
     *
     * @param string $bits
     * @return string
     */
    private static function bytes(string $bits): string {
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            $bytes .= chr((int) bindec($byte));
        }

        return $bytes;
    }
}
