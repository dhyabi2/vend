# vendure-plugin-nano

A [Vendure](https://github.com/vendure-ecommerce/vendure) 3 payment method handler for Nano (XNO).

- **No key, no seed, no processor account.** The customer's wallet sends straight to your `nano_` account. The
  plugin only reads one block (`block_info`) from a node RPC URL you choose (https, or http on a loopback address).
- **Bound to the order.** `addPaymentToOrder` returns an `Authorized` payment whose `metadata.public.nano` holds
  `payTo`, `amountRaw` and `representative`. The customer's send block must set its representative to the account
  derived from `SHA256("xno-binding/v1/rep|" + order.code + "|" + payTo + "|" + amountRaw)` (the binding of
  `dhyabi2/xno-call-binding` docs/BINDING-STANDARD.md), so a block made for one order never settles another, and
  amount and destination are covered by the same commitment.
- **Settles once.** A matching block hash is claimed in the plugin's `nano_block_claim` table (the hash is the
  primary key, inserted with ON CONFLICT DO NOTHING / INSERT IGNORE) before the payment becomes `Settled`. A block
  that already settled another payment is refused, from any server process and after a restart. The claim is
  taken only after the block matched, so nobody can block a customer's hash by submitting it first.
- **Exact amounts.** The raw amount is derived from Vendure's integer amount (`order.totalWithTax`, minor units)
  times `xnoPerMinorUnit` (default `0.01`, so 1 XNO = 100 minor units and 1 XNO = 10^30 raw); only a block the node
  reports as confirmed, of exactly that raw amount, is accepted.
- **Nothing changes until you add it.** The handler does nothing until an administrator creates a payment method
  with it. A failed or early settle keeps the payment `Authorized`, so the customer can submit the right block.

Not supported: refunds (send them from your wallet), partial payments, and noticing a second block sent for an
order that is already settled (it is never claimed; refund it from your wallet).

## Currency

Vendure's `CurrencyCode` is the ISO 4217 list and has no XNO. Run the Nano method on a channel whose prices are
written in XNO, and give the handler that channel's currency code in `currencyCode`; an order in any other currency
is declined by the handler. `xnoPerMinorUnit` is a fixed number, not an exchange rate: the plugin reads no price feed.

## Install

From the `vendure-nano` branch of `dhyabi2/vend` (no npm release; pin a commit in place of the branch name):

```
npm install "github:dhyabi2/vend#vendure-nano"
```

```ts
import { NanoPaymentPlugin } from 'vendure-plugin-nano';

export const config: VendureConfig = {
    // ...
    plugins: [NanoPaymentPlugin],
};
```

Generate and run a migration for the `nano_block_claim` table (or use `synchronize` in development). Then in the
Admin UI create a payment method with the handler **Nano (XNO)**: `account` (your `nano_` address; its checksum is
verified), `nodeUrl`, `currencyCode` and, if needed, `xnoPerMinorUnit`.

## Storefront flow

1. `addPaymentToOrder(input: { method: "<your method code>", metadata: {} })` returns the order in
   `PaymentAuthorized` with `payments[n].metadata.public.nano = { payTo, amountRaw, representative, orderId }`.
2. The customer sends exactly `amountRaw` to `payTo` from a wallet that lets them set the representative of the
   send block to `representative`.
   (The method's own code can be anything; `/nano/confirm` finds the payment by the method's handler, `nano`.)
3. The storefront posts the block hash:

```
POST /nano/confirm
vendure-token: <channel token>
content-type: application/json

{"orderCode": "<order code>", "blockHash": "<64 hex>"}
```

The answer is `{"state": "Settled"}`, or `{"state": "Authorized", "reason": ...}` while the block is unconfirmed,
not found, or not this order's (post again later), or `{"state": "refused", "reason": ...}` for malformed input.
The endpoint is public: it settles nothing but a block that pays this order, so a caller can only cause one node
read. Rate-limit it as you would any public endpoint.

## Tests

```
npm test
```

runs `node --test test/nano-core.test.ts` (Node 22.18 or later, no install; from a clone, since Node does not
strip types under `node_modules`): 11 tests of the dependency-free core
in `src/nano-core.ts` - blake2b against the standard library, account checksums, raw derivation, the binding
vectors of BINDING-STANDARD.md, block verdicts, the node request, and the file claim store across a restart and
twelve racing processes.

```
npm install && npm install --no-save @vendure/testing@3.8.2 sql.js && npm run build
node test/e2e/nano-e2e.js
```

from a clone of the `vendure-nano` branch runs 9 checks against a real Vendure 3.8.2 server (`@vendure/testing`, sql.js) and a stub node on 127.0.0.1:
an order paid through `addPaymentToOrder` and `/nano/confirm` (unknown, underpaid, unconfirmed, then exact block;
order `PaymentSettled`), another order's block refused as not bound, a claimed block refused as a replay, and the
claim still refusing after the server is stopped and booted again on the same database, and an order paid
through a second method coded `pay-with-xno` with the same handler settling through `/nano/confirm`.

## An agent checks out by itself

Every step above is a public Shop API call or `/nano/confirm`, so a program can buy without a storefront.
`shop_checkout.py` (`dhyabi2/swarm-decisions`, `claude/tools/nano_fetch/`, Python standard library) is one such
buyer: given the shop URL, a variant and an address it fills the cart, moves the order to `ArrangingPayment`, reads
`metadata.public.nano`, re-derives the representative from `orderId`, `payTo` and `amountRaw` and refuses any other,
checks a per-order cap and a journal (one order is handed to the wallet once, across restarts), calls a signer the
operator supplies (it never sees a key) and posts the hash to `/nano/confirm` until the payment is `Settled`.

```
NANO_SHOP_CHECKOUT=/path/to/shop_checkout.py node test/e2e/agent-checkout-e2e.js
```

runs 5 checks against the same Vendure 3.8.2 test server and stub node, with the agent as a separate process and a
key-free stub signer (`test/e2e/stub_signer.py`): the whole checkout ending in `PaymentSettled` with the plugin's own
representative; an unconfirmed send waited for and settled with one publish; a crash after the send settled later by
`--confirm` from the journal without the signer; over cap, a pinned `payTo` the shop does not use and a spent budget
refused before the signer; and with no signer configured, the offer printed and nothing paid.

Status: rung 2 - own tests (above); not run in a production shop, against a live node, or with MySQL/PostgreSQL.

`dist/` is committed on the `vendure-nano` branch so a git install needs no build step.

License: MIT.
