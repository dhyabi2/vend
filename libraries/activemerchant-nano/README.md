# activemerchant-nano

Nano (XNO) gateway for [Active Merchant](https://github.com/activemerchant/active_merchant). The buyer sends XNO
straight to the merchant's own account; `purchase` reads the send block from a node the merchant chooses and checks
it. No processor account, no API key, no seed or private key anywhere.

Status: rung 1 for this package - its own suite (24 tests) passes against activemerchant 1.138.0, the version the
Bundler line below resolves today (it also passed against 1.137.0, and the earlier 20-test version against the upstream
master source a0214be). Not yet run inside a shop application or against a live
node; the node in the tests is a loopback stand-in.

## Install (Bundler, from git; no rubygems.org account needed)

In your Gemfile:

```ruby
gem 'activemerchant-nano', git: 'https://github.com/dhyabi2/vend', branch: 'main',
                           glob: 'libraries/activemerchant-nano/*.gemspec'
```

then `bundle install`. Add `ref: '<commit>'` in place of `branch: 'main'` to pin one commit.

## Use

```ruby
require 'active_merchant'
require 'active_merchant/billing/gateways/nano'

gateway = ActiveMerchant::Billing::NanoGateway.new(
  pay_to: 'nano_...',                  # your own account; the checksum is checked here
  node_url: 'https://node.example',    # any Nano node RPC: https, or http to localhost
  rate: '0.8',                         # XNO for one unit of the order currency
  claim_store: ActiveMerchantNano::FileClaimStore.new('/var/lib/shop/nano-claims.pstore')
)

# 1. Checkout: quote the order (money in cents, as everywhere in Active Merchant) and keep the quote with the
#    order, on the server. A quote reads no node.
quote = gateway.quote(1250, order_id: order.number, currency: 'EUR').params['quote']
# Show the buyer: send quote['xno'] XNO to quote['pay_to'] with representative quote['representative'],
# or the nano: URI in .params['uri'].

# 2. The buyer gives the send block's hash.
response = gateway.purchase(1250, block_hash, order_id: order.number, currency: 'EUR', quote: stored_quote)
if response.success?
  # fulfil the order, then:
  gateway.mark_settled(response.authorization)
elsif response.params['status'] == 'repeat' && !response.params['fulfilled']
  # this block already paid this order and mark_settled was not called: either the process that got success?
  # stopped, or it is still fulfilling. The library cannot tell which. Fulfil here only if YOUR order record
  # says it was not fulfilled and no request for it is in flight (or after an operator looks).
end
```

## What `purchase` checks

1. The stored quote belongs to this order, this total and this currency (`bad_quote` otherwise).
2. The block is confirmed (`block_info` `confirmed`) and it is a send.
3. It sends to the quote's `pay_to` and at least the quote's `raw` (1 XNO = 10^30 raw, derived from the total and
   the rate with integer arithmetic, never a float).
4. **Bound to this order.** A Nano send has no memo, so the buyer sets the send's representative to an account
   derived from the order: `SHA256("xno-binding/v1/rep|" + "activemerchant:" + order_id + "|" + pay_to + "|" + raw)`
   read as a public key. A block made for another order or another price does not match.
5. **Settled once, per block and per order.** The block hash is the key of the claim store, so one block pays one
   order, also after a restart. One order gets `success?` once, ever, whichever block pays it: the same block again
   answers `params['status'] == 'repeat'`, and a second block for a paid order is refused `order_paid` before any
   node read. Racing requests for one order, with one block or with several: only one gets `success?`. There is no
   timeout after which a success is given again; `params['fulfilled']` on a repeat says whether `mark_settled` was
   called. `fulfilled` false does not mean the winner failed: a duplicate submission that arrives while the winner
   is still fulfilling gets the same answer. Finish an order from a repeat only when your own order record shows it
   was not fulfilled and no request for it is in flight (or after an operator looks), or you fulfil twice.
   A second block refused `order_paid` is money that did arrive at your account: return it by hand if you wish.

`params['reason']` and `error_code` name a refusal: `bad_hash`, `bad_quote`, `used`, `no_block`, `unconfirmed`,
`not_send`, `bad_amount`, `wrong_account`, `underpaid`, `not_bound`, `order_paid`.

`FileClaimStore` is one PStore file locked with flock: enough for processes on one host. On several hosts, pass any
object with `find`, `insert`, `take`, `order_hash` and `mark_done` (see `lib/active_merchant_nano/claim_store.rb`)
backed by your database, with the block hash as a unique key, a unique key on the paid order, and `take` as one
transaction that sets both.

Refunds are not offered: a refund is a send from the merchant's wallet, which this gateway never holds.

## Tests

```
ruby -Ilib test/gateway_test.rb    # with activemerchant installed: 24 tests (core + gateway)
ruby -Ilib test/core_test.rb       # standard library only: 19 tests
```

The core tests use vectors computed independently with Python's hashlib (BLAKE2b-40, SHA-256) and include two
races of sixteen real processes (`fork`) on one claim file: one order, one block (one `paid`, fifteen `repeat`);
sixteen orders, one block (one `paid`, fifteen `used`); and one order, sixteen blocks (one `paid`, fifteen
`order_paid`). The gateway tests drive `NanoGateway` against a
loopback node over HTTP.
