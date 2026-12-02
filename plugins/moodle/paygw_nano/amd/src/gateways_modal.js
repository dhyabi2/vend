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
 * Nano content in the gateways modal: what to send, then the block hash the buyer pastes back.
 *
 * @module     paygw_nano/gateways_modal
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import * as Repository from './repository';
import Templates from 'core/templates';
import ModalSaveCancel from 'core/modal_save_cancel';
import ModalEvents from 'core/modal_events';
import {getString} from 'core/str';

/**
 * Process the payment.
 *
 * @param {string} component Name of the component that the itemId belongs to
 * @param {string} paymentArea The area of the component that the itemId belongs to
 * @param {number} itemId An internal identifier that is used by the component
 * @param {string} description Description of the payment
 * @returns {Promise<string>}
 */
export const process = async(component, paymentArea, itemId, description) => {
    const order = await Repository.getConfigForJs(component, paymentArea, itemId);
    const modal = await ModalSaveCancel.create({
        title: description,
        body: Templates.render('paygw_nano/nano_order', {
            ...order,
            uri: `nano:${order.payto}?amount=${order.raw}`,
        }),
        buttons: {save: getString('confirmpayment', 'paygw_nano')},
        removeOnClose: true,
        show: true,
    });

    return new Promise((resolve, reject) => {
        modal.getRoot().on(ModalEvents.save, (e) => {
            e.preventDefault();
            const hash = modal.getRoot().find('[data-region="paygw_nano-blockhash"]').val().trim();
            getString('checking', 'paygw_nano').then(text => modal.setFooter(text)).catch(() => null);
            Repository.markTransactionComplete(component, paymentArea, itemId, hash)
                .then(res => {
                    modal.destroy();
                    return res.success ? resolve(res.message) : reject(res.message);
                })
                .catch(reject);
        });
        modal.getRoot().on(ModalEvents.hidden, () => reject(''));
    });
};
