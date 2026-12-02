<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Strings for component 'paygw_nano', language 'en'
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['blockalreadyused'] = 'This send block has already paid for another order.';
$string['blockhash'] = 'Hash of your send block';
$string['blockhash_help'] = 'After sending, copy the 64-character hash of the send block from your wallet and paste it here.';
$string['cannotreadblock'] = 'The Nano node did not return this block. Check the hash, or try again in a moment.';
$string['checking'] = 'Checking the block on the Nano network. Please wait...';
$string['confirmpayment'] = 'I have sent it';
$string['gatewaydescription'] = 'Nano (XNO) is paid from the buyer\'s own wallet straight to your account, with no fee per payment.';
$string['gatewayname'] = 'Nano (XNO)';
$string['instructions'] = 'Send exactly {$a->xno} XNO ({$a->raw} raw) to {$a->payto}, and set the representative of that send to {$a->representative}. The representative ties the payment to this order.';
$string['internalerror'] = 'An internal error has occurred. Your payment was not recorded; please contact us with the block hash.';
$string['invalidblockhash'] = 'A block hash is 64 hexadecimal characters.';
$string['invalidnodeurl'] = 'The node URL must start with https:// or http://.';
$string['invalidpayto'] = 'This is not a valid Nano account (the checksum does not match).';
$string['invalidrates'] = 'The rates could not be read: {$a}';
$string['nodeurl'] = 'Node RPC URL';
$string['nodeurl_help'] = 'The RPC endpoint of a Nano node this site may read blocks from (for example your own node). The gateway only calls block_info on it; it never holds a key and never sends.';
$string['notconfigured'] = 'This payment account has no Nano account or no XNO rate for this currency.';
$string['payto'] = 'Nano account';
$string['payto_help'] = 'The nano_ account that receives the payments. Only the address is stored here, never a seed or a key.';
$string['pluginname'] = 'Nano (XNO)';
$string['pluginname_desc'] = 'The Nano plugin allows you to receive payments in XNO to your own Nano account.';
$string['privacy:metadata:paygw_nano'] = 'The Nano send block that paid for each payment.';
$string['privacy:metadata:paygw_nano:blockhash'] = 'The hash of the send block, which is public on the Nano network.';
$string['privacy:metadata:paygw_nano:orderkey'] = 'The order the block paid: component, payment area, item and user.';
$string['privacy:metadata:paygw_nano:paymentid'] = 'The payment this block paid.';
$string['privacy:metadata:paygw_nano:rawamount'] = 'The amount owed, in raw.';
$string['privacy:metadata:paygw_nano_node'] = 'The block hash is sent to the configured Nano node to read the block.';
$string['privacy:metadata:paygw_nano_node:blockhash'] = 'The hash of the send block.';
$string['rates'] = 'XNO rates';
$string['rates_help'] = 'One line per currency your courses are priced in: the currency code and how many XNO one unit of it is, for example "EUR 1.25". A course in a currency with no line cannot be paid in XNO.';
$string['refusal_badamount'] = 'The block amount is not a raw integer.';
$string['refusal_notbound'] = 'The send does not carry this order\'s representative, so it is not tied to this order.';
$string['refusal_notsend'] = 'This block is not a send.';
$string['refusal_unconfirmed'] = 'The send is not confirmed yet. Try again in a few seconds.';
$string['refusal_underpaid'] = 'The send is less than the amount owed.';
$string['refusal_wrongaccount'] = 'The send does not pay this site\'s Nano account.';
$string['repeatedorder'] = 'This order has already been processed earlier.';
