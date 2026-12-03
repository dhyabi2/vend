# django-payments-nano

A [django-payments](https://github.com/jazzband/django-payments) provider for Nano (XNO), as a stand-alone
package (the form django-payments asks new providers to take).

- **No key, no seed, no processor account.** The customer's wallet sends straight to your `nano_` account.
  The provider only reads one block (`block_info`) from a node RPC URL you choose.
- **Bound to the order.** Each payment's order id is its django-payments `token` (a random UUID, set once and
  never changed) without dashes, so showing the payment page writes nothing. The customer's send block must set its
  `representative` to an account derived from `SHA256("xno-binding/v1/rep|" + order_id + "|" + pay_to + "|" + raw)`,
  so a block made for one order never verifies for another, and amount and destination are in the same commitment.
- **Settles once.** A matching block hash is claimed in this package's own table (the hash is the primary key)
  before the payment is confirmed. The database's primary key refuses a second claim from any payment, whatever
  process asks and after a restart (tests: a claim already held by another payment, a claim read back by a fresh
  provider, and the database's refusal path). Of several submissions of one block for one payment, one conditional
  `UPDATE` lets exactly one move the payment from `WAITING` or `INPUT` to `CONFIRMED`, so `status_changed` fires
  once. A payment you marked `REFUNDED`, `REJECTED` or `ERROR` is never confirmed again, not even by its own block
  hash, and a payment page built from an old copy of the row never writes `INPUT` over `CONFIRMED`. The claim is
  taken only after the block matched, so nobody can block a customer's hash by submitting it first to a payment of
  their own. A block that matched the order but could not be recorded on it (a second payment for an order already
  confirmed by another block, or a payment for an order you closed in between) keeps its claim row and is written to
  the `payments_nano` logger at WARNING with the block hash and the transaction the payment names, so a double payment is visible to the shop.
- **Exact amounts.** The amount in raw is derived from `payment.total` (1 XNO = 10^30 raw); a total finer than one
  raw is refused. django-payments stores `total` with two decimal places (`DecimalField(max_digits=9,
  decimal_places=2)`), so prices are whole multiples of 0.01 XNO, at most 9,999,999.99 XNO.
  The payment currency must be `XNO`. Only a block the node reports as confirmed is accepted; an
  unconfirmed one can be submitted again later.
- The receiving account's checksum is verified at start-up; the node URL must be https (or http on loopback).
- Not supported: pre-authorization, refunds, fraud checks.

## Install

From the `dhyabi2/vend` repository (no package index release yet). Pin a commit of `main` in place of `main`:

```
pip install "django-payments-nano @ git+https://github.com/dhyabi2/vend@main#subdirectory=libraries/django-payments-nano"
```

```python
INSTALLED_APPS = [..., "payments", "payments_nano"]

PAYMENT_VARIANTS = {
    "nano": (
        "payments_nano.NanoProvider",
        {"account": "nano_<your account>", "node_url": "https://<your node>/rpc"},
    ),
}
```

Then `python manage.py migrate payments_nano`. Create payments with `currency="XNO"`. The form the provider returns
carries `form.nano_request` (`pay_to`, `amount_raw`, `representative`) for your template, and a `block_hash` field
the customer fills in after sending.

## Tests

```
pip install django-payments pytest pytest-django
python -m pytest
```

62 tests: the binding vectors of `docs/BINDING-STANDARD.md` in `dhyabi2/xno-call-binding`, the provider with a
mocked node, and the provider driven through django-payments' own `process_data` view and models on SQLite.

## Origin

This is the code first offered in-tree as jazzband/django-payments#512, moved out as the maintainer asked
("New providers should be external/stand-alone Python packages"), plus the claim table.

License: BSD-3-Clause.
