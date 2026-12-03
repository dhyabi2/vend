# medusa-payment-nano

A [Medusa](https://github.com/medusajs/medusa) v2 payment provider for Nano (XNO).

- **No key, no seed, no processor account.** The customer's wallet sends straight to your `nano_` account. The
  provider only reads one block (`block_info`) from a node RPC URL you choose (https, or http on a loopback address).
- **Bound to the payment session.** `initiatePayment` stores `data.nano = { payTo, amountRaw, representative,
  orderId }` on the session, where `orderId` is the Medusa payment session id. The customer's send block must set
  its representative to the account derived from `SHA256("xno-binding/v1/rep|" + session_id + "|" + payTo + "|" +
  amountRaw)` (the binding of `dhyabi2/xno-call-binding` docs/BINDING-STANDARD.md), so a block made for one session
  never pays another, and amount and destination are covered by the same commitment.
- **Captured once.** A matching block hash is claimed in `<dataDir>/claims/` (one file per hash, created with an
  atomic hard link) before the session is captured. A block that already paid another session is refused, from any
  server process sharing `dataDir` and after a restart. The claim is taken only after the block matched, so nobody
  can block a customer's hash by reporting it first.
- **Exact amounts.** Raw is derived from the session amount: in a region whose currency is `xno`, 1 XNO = 10^30 raw;
  in another currency only at a fixed rate you set in `xnoPerUnit` (rounded up to a whole raw). The provider reads
  no price feed. Only a block the node reports as confirmed, of exactly that raw amount, is accepted.
- **Nothing changes until you add it.** The provider does nothing until it is in `medusa-config` and enabled in a
  region.

Not supported: refunds (`refundPayment` throws: send them from your own wallet, then record them by hand), partial
payments, and noticing a second block sent for a session already captured (it is never claimed; refund it from your
wallet). A customer who pays and then re-initializes the session (a new session id) has paid the old session; its
block will not capture the new one.

## Install

From the `medusa-payment-nano` branch of `dhyabi2/vend` (no npm release; pin a commit in place of the branch name):

```
npm install "github:dhyabi2/vend#medusa-payment-nano"
```

```ts
// medusa-config.ts
module.exports = defineConfig({
  // ...
  modules: [
    {
      resolve: "@medusajs/medusa/payment",
      options: {
        providers: [
          {
            resolve: "medusa-payment-nano",
            id: "nano",
            options: {
              payTo: process.env.NANO_PAY_TO,      // your nano_ account; checksum verified at start-up
              nodeUrl: process.env.NANO_NODE_URL,  // https://..., or http://127.0.0.1:7076
              dataDir: "/var/lib/medusa-nano",     // shared by every server process; keep it across deploys
              // xnoPerUnit: { eur: "1.25" },      // only if a region is not priced in XNO
            },
          },
        ],
      },
    },
  ],
})
```

The provider id is `pp_nano_nano`. Enable it in a region in the admin.

## Storefront flow

1. Initialize a payment session with provider `pp_nano_nano` (`POST /store/payment-collections/:id/payment-sessions`).
   The session's `data.nano` holds `payTo`, `amountRaw` and `representative`.
2. The customer sends exactly `amountRaw` to `payTo` from a wallet that lets them set the representative of the
   send block to `representative`.
3. The storefront reports the block hash to Medusa's own webhook route:

```
POST /hooks/payment/nano_nano
content-type: application/json

{"session_id": "<payment session id>", "block_hash": "<64 hex>"}
```

The report only records the hash as a candidate (at most 16 per session) and asks Medusa to authorize the session.
Medusa then calls `authorizePayment`, which reads each candidate from the node and captures the session with the
first confirmed send of exactly the session's raw amount, bound to that session; the cart is completed by Medusa's
own webhook workflow, or by the storefront calling `POST /store/carts/:id/complete`. Until a block confirms the
session stays `pending_authorization`, and Medusa treats that as a deferred payment: calling
`POST /store/carts/:id/complete` before the block confirms answers `type: "order"` with an order that has no
captured payment (read at medusajs/medusa `91ee68c`, `core-flows/src/payment/steps/authorize-payment-session.ts`).
So:

- fulfil an order only when its `payment_status` is `captured`, never on order creation;
- while the block is unconfirmed, report the same hash to the webhook again (it is idempotent for a hash already
  recorded); once an order exists, re-report the hash rather than completing the cart again;
- an agent or storefront that wants to see `captured` before it treats the purchase as paid polls the order's
  `payment_status`.

The route is public: a report
marks nothing paid, so a caller can only cause node reads for that session. Rate-limit it as you would any public
endpoint.

## How Medusa calls it

Read at medusajs/medusa `9383640d` (`packages/modules/payment/src/services/payment-module.ts`): the session's
`data` is `{ ...client data, ...initiatePayment data }`, so the provider never trusts a `block_hash` field on the
session by itself - a session counts as paid only when the claim store holds its hash for that session id.
`authorizePaymentSession` passes the stored session `data` to `authorizePayment`; `captured` there creates the
Payment and captures it at once.

## Tests

From a clone of the `medusa-payment-nano` branch (Node 22.18 or later):

```
node --test test/nano-core.test.ts
```

runs 13 tests of the dependency-free core in `src/nano-core.ts` (no install): blake2b against the standard library,
account checksums, raw derivation from Medusa decimals, the binding vectors of BINDING-STANDARD.md, block verdicts,
the node request, the file claim store across a restart and twelve racing processes, and the candidate store.

```
npm install --ignore-scripts && node --test test/provider.test.js
```

runs 9 tests of the built provider (`dist/`) against the real `@medusajs/framework` 2.23.1 classes and a stub
node: the module export, option checks, the session data, webhook then authorize, a forged `block_hash` in client
data refused, wrong amount / other session / unconfirmed / wrong destination never captured, a replay refused after
a restart on the same `dataDir`, webhook junk and the candidate cap, and refunds refused.

Status: rung 2 - own tests (above); not run in a Medusa server with a database, in a production shop, or against a
live node.

`dist/` is committed on the `medusa-payment-nano` branch so a git install needs no build step.

License: MIT.
