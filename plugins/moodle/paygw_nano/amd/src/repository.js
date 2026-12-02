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
 * Nano repository module: the two AJAX requests of the gateway.
 *
 * @module     paygw_nano/repository
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

/**
 * The order the buyer pays: account, raw amount, XNO for display, and the bound representative.
 *
 * @param {string} component Name of the component that the itemId belongs to
 * @param {string} paymentArea The area of the component that the itemId belongs to
 * @param {number} itemId An internal identifier that is used by the component
 * @returns {Promise<{payto: string, raw: string, xno: string, representative: string, cost: number, currency: string}>}
 */
export const getConfigForJs = (component, paymentArea, itemId) => Ajax.call([{
    methodname: 'paygw_nano_get_config_for_js',
    args: {component, paymentarea: paymentArea, itemid: itemId},
}])[0];

/**
 * Ask the server to check a send block against the order and deliver it.
 *
 * @param {string} component Name of the component that the itemId belongs to
 * @param {string} paymentArea The area of the component that the itemId belongs to
 * @param {number} itemId An internal identifier that is used by the component
 * @param {string} blockHash The hash of the send block
 * @returns {Promise<{success: boolean, message: string}>}
 */
export const markTransactionComplete = (component, paymentArea, itemId, blockHash) => Ajax.call([{
    methodname: 'paygw_nano_transaction_complete',
    args: {component, paymentarea: paymentArea, itemid: itemId, blockhash: blockHash},
}])[0];
