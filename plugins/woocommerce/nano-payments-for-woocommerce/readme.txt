=== Nano Payments for WooCommerce ===
Tags: nano, xno, payment gateway, cryptocurrency, woocommerce
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Nano (XNO). Each payment is read from a Nano node you choose and checked against its own order before the order completes.

== Description ==

Products stay priced in your store currency. At checkout the plugin fixes the XNO amount for the order from a rate you set, and puts the order on hold with payment instructions. The buyer sends XNO from their own wallet and submits the send block's hash on the order page. The store then reads that block from your node and completes the order only if the block is:

* confirmed by the network;
* a send to your receiving account;
* of at least the amount owed, compared in raw (1 XNO = 10^30 raw), with no floating-point rounding;
* bound to this order: its representative is an account derived from the order, your account and the amount (xno-binding v1), so a payment made for one order cannot be presented for another;
* not already used: every accepted block hash is stored in its own table under a primary key, so a block pays one order only, also after a restart and when two requests race.

The plugin holds no key and no seed, and it never sends funds. It only reads blocks.

== External service ==

The plugin sends `block_info` requests to the Nano node RPC URL you enter in the gateway settings, and to no other server. Each request carries one block hash. Nothing is sent before you set the URL. Run your own node or use a node operator whose terms you accept. Plain http is allowed only for a node on the same machine (localhost).

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. WooCommerce > Settings > Payments > Nano (XNO): enter your receiving `nano_` account, the node RPC URL and one rate line per store currency, for example `EUR 1.25` for 1.25 XNO per euro.
3. Enable the gateway. It cannot be enabled while any of the three settings is invalid.

== Frequently Asked Questions ==

= Why does the buyer set a representative? =

A Nano send has no memo field. The representative is the one field a sender chooses freely, so the plugin derives one per order. It ties the payment to the order and the amount, and the buyer's representative can be changed back afterwards.

= What happens if the rate changes after an order is placed? =

Nothing. The amount owed is fixed on the order at checkout.

== Changelog ==

= 0.1.0 =
* First version.
