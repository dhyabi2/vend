# Nano (XNO) payment plugins for Moodle and WooCommerce

Two payment gateways that let a site accept Nano (XNO) straight into its own `nano_` account. Each gateway reads
the buyer's send block from a Nano node the site operator chooses. It completes the order only when all of
these hold:

- the block is confirmed;
- it is a send to the site's account;
- the amount is at least what the order owes, compared in raw (1 XNO = 10^30 raw) with integer strings and no float;
- the representative is the account derived for this order (xno-binding v1), so a payment made for one order cannot be presented for another;
- the block hash has not paid an order before. Each accepted hash is stored under a unique key, and that check
  still holds after a restart or when two requests race.

Neither plugin holds a key or a seed, and neither sends funds. Both are off until the operator enters a
checksum-valid receiving account, a node URL and a rate for the store currency.

| Folder | Platform | Installs as |
|---|---|---|
| `moodle/paygw_nano` | Moodle 4.3+ `core_payment` gateway | `payment/gateway/nano` |
| `woocommerce/nano-payments-for-woocommerce` | WordPress 6.4+ / WooCommerce, classic and block checkout, HPOS | `wp-content/plugins/nano-payments-for-woocommerce` |

Each tagged release (`plugins-v*`) attaches one zip per plugin.

## Status: version 0.1.0, not yet run on a live site

The Nano logic (address checksum, raw amounts, order binding, block checks, settle-once, node reply parsing) is
covered by each plugin's own tests, which run without the platform:

- Moodle: `tests/local/nano_test.php` has 20 tests and all pass. They were run with a small PHPUnit stand-in that
  maps `paygw_nano\` to `classes/` and aliases `basic_testcase`.
- WooCommerce: `tests/NanoTest.php` has 22 tests and all pass. They run over an in-memory claim store and
  include a restart and two racing requests.
- WooCommerce inside WordPress 6.8.3 + WooCommerce 10.3.5 (2026-12-03), on the SQLite drop-in
  (WordPress/sqlite-database-integration; no MySQL server was available): `tests/platform/` installs WordPress,
  activates both plugins and drives a real order through `process_payment` and the payment endpoint against a
  stub node: 15 checks, then 4 more in a second PHP process (the restart), all pass - the paid block is refused
  for every other order before and after the restart. This run found and fixed one defect: without `GET_LOCK`
  (SQLite, as in WordPress Playground) every valid payment was refused. Steps are in the plugin's `tests/platform/` files.

These have **not** been run yet: a real Moodle install, WooCommerce on MySQL, the platforms' own PHPUnit and Behat suites,
and a payment paid end to end on a live site. The Moodle plugin also ships without `amd/build/`, so build its
JavaScript with Moodle's `grunt amd` before you use it. Try both on a test site first.

## Licence

Moodle plugin: GPL v3 or later. WooCommerce plugin: GPL v2 or later. These are the licences each platform requires.
