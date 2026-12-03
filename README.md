# saleor-app-nano

A [Saleor](https://github.com/saleor/saleor) payment app for Nano (XNO), on Saleor's transactions API.

- **No key, no seed, no processor account, no dependencies.** The customer's wallet sends straight to your `nano_`
  account. The app only reads one block (`block_info`) from a node RPC URL you choose (https, or http on a loopback
  address). It is plain Node (22 or later) with the standard library only, and it keeps no Saleor app token: it never
  calls Saleor back.
- **Only your shop can drive it.** Every webhook must carry a `Saleor-Signature` that verifies (detached RS256 JWS,
  RFC 7797) against the keys at your shop's `/.well-known/jwks.json`, and a `Saleor-Api-Url` equal to the one you
  configured. The key URL comes from your configuration, never from a request.
- **Bound to the transaction.** `TRANSACTION_INITIALIZE_SESSION` stores, once per Saleor transaction id, `payTo`,
  `amountRaw` and `representative`, where `representative` is the account derived from
  `SHA256("xno-binding/v1/rep|" + transaction_id + "|" + payTo + "|" + amountRaw)` (the binding of
  `dhyabi2/xno-call-binding` docs/BINDING-STANDARD.md). The customer's send block sets its representative to it, so a
  block made for one transaction never pays another. A repeated initialize cannot change what is owed.
- **Charged once.** A matching block hash is claimed in `<dataDir>/claims/` and the transaction's charge in
  `<dataDir>/charged/` (one file each, created with an atomic hard link), before Saleor is told `CHARGE_SUCCESS`. A
  block that paid one transaction pays no other, and a transaction is charged by one block only, across app
  processes that share `dataDir` and after a restart.
- **Exact amounts.** Raw is derived from Saleor's signed action amount: in a channel whose currency is `XNO`,
  1 XNO = 10^30 raw; in another currency only at a fixed rate you set in `NANO_XNO_PER_UNIT` (rounded up to a whole
  raw). No price feed is read. Only a block the node reports as confirmed, a send of exactly that raw amount to
  `payTo`, is accepted.

Not supported: authorization (only the CHARGE flow), refunds and cancels (send them from your own wallet), partial
payments. A second block sent for a transaction already charged is claimed but not charged; refund it by hand.

## Install

From the `saleor-app-nano` branch of `dhyabi2/vend` (no npm release; pin a commit in place of the branch name):

```
git clone --branch saleor-app-nano --depth 1 https://github.com/dhyabi2/vend saleor-app-nano
cd saleor-app-nano
NANO_PAY_TO=nano_... NANO_NODE_URL=https://your-node.example/rpc \
SALEOR_API_URL=https://your-shop.example/graphql/ APP_URL=https://nano-app.your-shop.example \
NANO_DATA_DIR=/var/lib/saleor-app-nano PORT=3000 node src/server.mjs
```

Put it behind your HTTPS reverse proxy at `APP_URL` (it listens on `HOST`, default `127.0.0.1`), then install it in
the Saleor dashboard (Apps -> Install external app) from `APP_URL/api/manifest`. It asks for `HANDLE_PAYMENTS` only.

| variable | meaning |
|---|---|
| `NANO_PAY_TO` | your `nano_` account; checksum verified at start-up |
| `NANO_NODE_URL` | node RPC, https, or http on a loopback address |
| `SALEOR_API_URL` | your shop's API URL exactly as Saleor sends it in `Saleor-Api-Url` |
| `APP_URL` | this app's public base URL (manifest, register and webhook targets) |
| `NANO_DATA_DIR` | shared by every app process; keep it across deploys |
| `NANO_XNO_PER_UNIT` | optional, `usd=0.9,eur=1.25`: XNO per unit of a channel currency that is not XNO |
| `SALEOR_JWKS_URL` | optional; default `<origin of SALEOR_API_URL>/.well-known/jwks.json` |
| `SALEOR_APP_ID` | optional; default `xno.nano.payments` (the payment gateway id) |

## Storefront flow

1. `transactionInitialize(id: <checkout id>, paymentGateway: { id: "xno.nano.payments" })`. The answer's `data.nano`
   holds `payTo`, `amountRaw`, `representative` and `transactionId`; the result is `CHARGE_ACTION_REQUIRED`.
2. The customer sends exactly `amountRaw` to `payTo` from a wallet that lets them set the representative of the send
   block to `representative`.
3. `transactionProcess(id: <transaction id>, data: { blockHash: "<64 hex>" })`. The app reads the block from your
   node: `CHARGE_SUCCESS` with `pspReference` = the block hash once it is a confirmed, bound send of the exact amount;
   otherwise `CHARGE_ACTION_REQUIRED` again with the reason in `message` (not confirmed yet, wrong amount, made for
   another transaction, already used). Call it again until it succeeds, then `checkoutComplete`.

## How Saleor calls it

Read at saleor/saleor `db4d503f`: the app's manifest declares sync webhooks for `PAYMENT_GATEWAY_INITIALIZE_SESSION`,
`TRANSACTION_INITIALIZE_SESSION` and `TRANSACTION_PROCESS_SESSION` with its own subscription queries; a query whose
root is `event` is delivered as the event object itself (`graphql/webhook/subscription_payload.py`). Bodies are
signed by `signature_for_payload` with the shop's RS256 key, detached (`core/jwt_manager.py` `jws_encode`, header
`kid` and `crit: ["b64"]`). The answers follow `webhook/response_schemas/transaction.py`
(`TransactionSessionActionRequiredSchema`, `TransactionSessionSuccessSchema`, `TransactionSessionFailureSchema`).

## Tests

From a clone of the `saleor-app-nano` branch (Node 22 or later, nothing to install):

```
node --test test/app.test.mjs test/nano-core.test.mjs
```

runs 9 tests of the app and 13 of the core. The app tests sign each webhook body the way Saleor does, with an RSA key
whose JWKS a stub serves, and read blocks from a stub node: the manifest, configuration refusals, signatures (a
changed body, another key, a non-detached or HS256 header, a cut signature, another shop's `Saleor-Api-Url`, the
wrong event), register, initialize (raw from the signed amount, the binding, first request wins, rates, refusals),
process (waiting, unconfirmed, wrong amount, made for another transaction, charged, a repeat reads no node), a
restart on the same `dataDir` (a second block is not charged; the paid block refused for another transaction), two
app instances racing two matching blocks for one transaction (one charge), and a signed request over real HTTP.
The core tests are those of `medusa-payment-nano` (blake2b, checksums, raw derivation, binding vectors, block
verdicts, the claim store across a restart and twelve racing processes).

Status: rung 2 - own tests (above); not run against a Saleor server, in a production shop, or against a live node.

License: MIT.
