# Nano (XNO) drivers for payment libraries

Drivers that let a site take XNO straight into its own `nano_` account through the payment library it already
uses. Each one reads the buyer's send block from a Nano node the site chooses and accepts it only when the block
is confirmed, is a send to the site's account, carries at least the order's amount in raw (1 XNO = 10^30 raw,
integer arithmetic), and is bound to the order (xno-binding v1 representative). One block pays one order, and
that still holds after a restart. No driver holds a key or a seed, and none sends funds.

**Rung 2: own tests; not run in a production app.**

| Library | Where | Tests | Install |
|---|---|---|---|
| Omnipay (PHP) | branch [`omnipay-nano`](https://github.com/dhyabi2/vend/tree/omnipay-nano) (Composer reads `composer.json` at a branch root) | 32, `vendor/bin/phpunit` | see below |
| django-payments (Python) | [`libraries/django-payments-nano`](django-payments-nano/README.md) on `main` | 62, `python -m pytest` | see below |
| Active Merchant (Ruby) | [`libraries/activemerchant-nano`](activemerchant-nano/README.md) on `main` | 24, `ruby -Ilib test/gateway_test.rb` | see below |
| Vendure 3 (TypeScript) | branch [`vendure-nano`](https://github.com/dhyabi2/vend/tree/vendure-nano) (npm installs a git dependency from its root) | 11 core, `npm test`; 8 end-to-end on a Vendure 3.8.2 test server, `node test/e2e/nano-e2e.js` | see below |
| Medusa v2 (TypeScript) | branch [`medusa-payment-nano`](https://github.com/dhyabi2/vend/tree/medusa-payment-nano) (npm installs a git dependency from its root) | 13 core, `node --test test/nano-core.test.ts`; 9 provider tests against `@medusajs/framework` 2.23.1, `node --test test/provider.test.js` | see below |
| Saleor (Node app) | branch [`saleor-app-nano`](https://github.com/dhyabi2/vend/tree/saleor-app-nano) (a payment app the shop runs and installs from its manifest; no dependencies) | 9 app + 13 core, `node --test test/app.test.mjs test/nano-core.test.mjs` | see below |

## Omnipay

In your project's `composer.json`:

```json
{
    "repositories": [{ "type": "vcs", "url": "https://github.com/dhyabi2/vend", "no-api": true }],
    "require": { "dhyabi2/omnipay-nano": "dev-omnipay-nano" }
}
```

then `composer update dhyabi2/omnipay-nano`. Usage, the checks and the claim table are in the branch's
[README](https://github.com/dhyabi2/vend/blob/omnipay-nano/README.md).

## django-payments

```
pip install "django-payments-nano @ git+https://github.com/dhyabi2/vend@ca3a391754d814e49d8852f525e388269a984ff7#subdirectory=libraries/django-payments-nano"
```

Any later commit of `main` works in place of the one above. Settings, migration and the form fields are in its
[README](django-payments-nano/README.md).

## Active Merchant

In your Gemfile:

```ruby
gem 'activemerchant-nano', git: 'https://github.com/dhyabi2/vend', ref: '1246f339fceb9ac70d958987595f4cc29a44922f',
                           glob: 'libraries/activemerchant-nano/*.gemspec'
```

then `bundle install`. `branch: 'main'` in place of `ref:` follows later commits. Usage and the checks are in its
[README](activemerchant-nano/README.md).

## Vendure

```
npm install "github:dhyabi2/vend#acb39c5632db55bbbaeedc4e3d839fbc22198b58"
```

then add `NanoPaymentPlugin` to `plugins`, migrate the `nano_block_claim` table and create a payment method with
the **Nano (XNO)** handler. `#vendure-nano` in place of the commit follows later commits. This one is exact-amount
(the block must carry the order's raw amount exactly). Storefront flow, the confirm endpoint and the currency note
are in the branch's [README](https://github.com/dhyabi2/vend/blob/vendure-nano/README.md).

## Medusa

```
npm install "github:dhyabi2/vend#21d6b50a69ffb84058cbbfa28bacc176b7f9bc6b"
```

then add `medusa-payment-nano` (id `nano`) to the payment module's `providers` in `medusa-config` with `payTo`,
`nodeUrl` and a `dataDir` every server process shares, and enable `pp_nano_nano` in a region. `#medusa-payment-nano`
in place of the commit follows later commits. This one is exact-amount; the storefront reports the block hash to
Medusa's own `/hooks/payment/nano_nano` route. It has not been run in a Medusa server with a database. Options,
the storefront flow and the currency note are in the branch's
[README](https://github.com/dhyabi2/vend/blob/medusa-payment-nano/README.md).

## Saleor

```
git clone https://github.com/dhyabi2/vend saleor-app-nano
git -C saleor-app-nano checkout 4e4d2545e1f5688b1a29d2a5aacd4651b8dae988
```

then run `node src/server.mjs` with `NANO_PAY_TO`, `NANO_NODE_URL`, `SALEOR_API_URL`, `APP_URL` and a
`NANO_DATA_DIR` every app process shares, behind your HTTPS proxy, and install it in the Saleor dashboard from
`APP_URL/api/manifest` (permission `HANDLE_PAYMENTS`). `--branch saleor-app-nano` in place of the checkout follows
later commits. Every webhook must verify against the shop's JWKS. This one is exact-amount and charge-only; the
storefront calls `transactionInitialize`, then `transactionProcess` with `data: { blockHash }`. It has not been run
against a Saleor server. Variables, the storefront flow and the currency note are in the branch's
[README](https://github.com/dhyabi2/vend/blob/saleor-app-nano/README.md).

Moodle and WooCommerce plugins are in [`plugins/`](../plugins/README.md).
