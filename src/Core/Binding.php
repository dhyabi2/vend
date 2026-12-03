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
 * One Nano order: what is owed for one Omnipay transaction, to which account, and how the send is bound to it.
 *
 * A Nano send carries no memo, so a bare block hash only proves that an amount reached an account. The buyer
 * therefore sets the representative of the send block to an account derived from the order (xno-binding v1,
 * option C):
 *
 *   commitment = SHA256("xno-binding/v1/rep|" + orderKey + "|" + payTo + "|" + raw)
 *
 * which makes the block belong to exactly one order at exactly one price.
 */
final class Binding
{
    /** Domain separator of the binding. */
    private const DOMAIN = 'xno-binding/v1/rep|';

    /**
     * The key of an order: the application's own transaction id (Omnipay's transactionId).
     *
     * @param string $transaction_id The merchant's order or transaction id.
     * @return string
     */
    public static function order_key(string $transaction_id): string
    {
        if (1 !== preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $transaction_id)) {
            throw new \InvalidArgumentException('A transactionId is 1 to 128 of A-Z a-z 0-9 _ . : -.');
        }

        return 'omnipay:' . $transaction_id;
    }

    /**
     * The representative account that binds a send to this order, pay-to account and raw amount.
     *
     * @param string $order_key From order_key().
     * @param string $pay_to The merchant's account.
     * @param string $raw The raw owed.
     * @return string
     */
    public static function representative(string $order_key, string $pay_to, string $raw): string
    {
        $commitment = hash('sha256', self::DOMAIN . $order_key . '|' . $pay_to . '|' . Amount::normalize_raw($raw));

        return Address::from_public_key($commitment);
    }

    /**
     * Everything the buyer needs to pay, and the verifier needs to check, for one order. The application stores
     * it with the order at purchase time and hands it back at completePurchase, so a later change of rate never
     * changes what an order owes.
     *
     * @param string $amount The amount as Omnipay formats it (a decimal string, at most 4 places).
     * @param string $rate XNO for one unit of the order's currency.
     * @param string $pay_to The merchant's account.
     * @param string $order_key From order_key().
     * @return array{pay_to:string,raw:string,xno:string,representative:string}
     */
    public static function quote(string $amount, string $rate, string $pay_to, string $order_key): array
    {
        if (!Address::is_valid($pay_to)) {
            throw new \InvalidArgumentException('The pay-to account is not a valid Nano address.');
        }
        $raw = Amount::raw_for_price($amount, $rate);

        return array(
            'pay_to' => $pay_to,
            'raw' => $raw,
            'xno' => Amount::raw_to_xno($raw),
            'representative' => self::representative($order_key, $pay_to, $raw),
        );
    }

    /**
     * The payment request a wallet opens: nano:<account>?amount=<raw>&representative=<binding>.
     *
     * @param array{pay_to:string,raw:string,representative:string} $quote From quote().
     * @return string
     */
    public static function uri(array $quote): string
    {
        return 'nano:' . $quote['pay_to'] . '?amount=' . $quote['raw'] . '&representative=' . $quote['representative'];
    }

    /**
     * Whether a node RPC URL may be used: https, or plain http only to this machine.
     *
     * @param string $url The setting.
     * @return bool
     */
    public static function is_node_url(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme'] ?? '');

        return 'https' === $scheme
            || ('http' === $scheme && in_array(strtolower($parts['host']), array('localhost', '127.0.0.1', '[::1]'), true));
    }
}
