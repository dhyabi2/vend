# omnipay-nano

Nano (XNO) driver for [Omnipay](https://github.com/thephpleague/omnipay). The buyer sends XNO straight to
the merchant's own account; `completePurchase` reads the send block from a node the merchant chooses and checks it.
No processor account, no API key, no seed or private key anywhere.

Status: rung 2 - its own suite (32 tests) passes with `vendor/bin/phpunit` against omnipay/common v3.5.1
and PHPUnit 10.5. Not yet run inside a shop application or against a live node.

## Install (Composer, from a git branch; no Packagist account needed)

The package lives on the `omnipay-nano` branch of https://github.com/dhyabi2/vend, with `composer.json` at the
branch root. Add the repository and require the branch in your project's `composer.json`:

```json
{
    "repositories": [{ "type": "vcs", "url": "https://github.com/dhyabi2/vend", "no-api": true }],
    "require": {
        "dhyabi2/omnipay-nano": "dev-omnipay-nano",
        "php-http/guzzle7-adapter": "^1.1"
    }
}
```

then `composer update` (a project with no `composer.lock` yet cannot update one package alone). Omnipay sends
its node calls through a PSR-18 HTTP client, and `Omnipay::create('Nano')` fails with "No PSR-18 clients found"
when none is installed: `php-http/guzzle7-adapter` above is one; any `psr/http-client-implementation` works, so
drop that line if your project already has one. Composer records the exact commit in `composer.lock`; to pin one
commit yourself, write `"dev-omnipay-nano#<commit>"`.

## Use

```php
use Omnipay\Omnipay;
use Omnipay\Nano\Core\PdoClaimStore;

$claims = new PdoClaimStore($pdo);      // your PDO connection: SQLite, MySQL/MariaDB or PostgreSQL
$claims->createTable();                 // once, at install

$gateway = Omnipay::create('Nano');
$gateway->initialize([
    'payTo'      => 'nano_...',             // your own account
    'nodeUrl'    => 'https://node.example', // any Nano node RPC: https, or http to localhost
    'rate'       => '0.8',                  // XNO for one unit of the order currency
    'claimStore' => $claims,
]);

// 1. Checkout: quote the order and keep the quote with the order, on the server.
$quote = $gateway->purchase(['amount' => '12.50', 'currency' => 'EUR', 'transactionId' => $orderId])
    ->send()->getQuote();               // pay_to, raw, xno, representative
// Show the buyer: send $quote['xno'] XNO to $quote['pay_to'] with representative $quote['representative'].

// 2. The buyer gives the send block's hash.
$response = $gateway->completePurchase([
    'transactionId'        => $orderId,
    'transactionReference' => $blockHash,
    'quote'                => $storedQuote,  // from your database, never from the buyer's request
])->send();
if ($response->isSuccessful()) {
    // mark the order paid, then:
    $response->markSettled();
} elseif ($response->isRepeat() && !$response->isFulfilled()) {
    // 'paid' was answered for this block before, but markSettled() was not reached (a stopped process).
    // Finish only if YOUR record says the order is unfulfilled and no request for it is in flight.
}
```

## What `completePurchase` checks

1. The block is confirmed (`block_info` `confirmed`), and it is a send.
2. It sends to the quote's `pay_to` and at least the quote's `raw` (1 XNO = 10^30 raw, derived from amount and
   rate with integer arithmetic, never a float).
3. **Bound to this order.** A Nano send has no memo, so the buyer sets the send's representative to an account
   derived from the order: `SHA256("xno-binding/v1/rep|" + "omnipay:" + transactionId + "|" + payTo + "|" + raw)`.
   A block for another order or another price does not match.
4. **Settled once, per block and per order.** The block hash is the primary key of the claim table, so one block
   pays one order, also after a restart. The order is the primary key of a second table (`<table>_orders`), so
   one order is answered `paid` once, ever: the same block again answers `isRepeat()` (with `isFulfilled()`
   telling whether `markSettled()` was reached), and a different block for an order already paid is refused
   `order_paid` before any node read. Racing requests for one order, with one block or many: only one gets
   `isSuccessful()`. There is no lease, so a stopped process is never paid twice; a second block the buyer sent
   is theirs to settle with them, outside this driver. When that second block had already been checked and
   claimed (two blocks racing for one order), its claim row is left with `done = 2` ("late duplicate"), so
   `SELECT block_hash, order_key FROM nano_payment_claims WHERE done = 2` lists every second payment to refund.

Call `completePurchase()->send()` outside an open database transaction. The store relies on the primary key
refusing a duplicate INSERT; on PostgreSQL that refusal aborts an enclosing transaction (SQLSTATE 25P02 on the
next statement). If you must call it inside one on PostgreSQL, wrap the call in a savepoint.

Codes (`getCode()`): `paid`, `repeat`, `refused`; `getMessage()` names the refusal (`bad_hash`, `bad_quote`,
`used`, `order_paid`, `no_block`, `unconfirmed`, `not_send`, `bad_amount`, `wrong_account`, `underpaid`, `not_bound`).

## Tests

```
composer install --no-scripts
vendor/bin/phpunit
```

`tests/CoreTest.php` covers the core (address checksum, BLAKE2b vector, amounts, the binding against a vector
computed independently with Python's hashlib, every refusal, both claim tables across a restart, a second block
for a paid order, and two races interleaved through the node read);
`tests/GatewayTest.php` drives `Omnipay::create('Nano')` with a stand-in node.

License: MIT.
