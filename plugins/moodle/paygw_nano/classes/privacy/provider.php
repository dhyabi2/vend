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

namespace paygw_nano\privacy;

use core_payment\privacy\paygw_provider;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\writer;

/**
 * Privacy Subsystem implementation for paygw_nano.
 *
 * @package    paygw_nano
 * @category   privacy
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements \core_privacy\local\metadata\provider, paygw_provider {
    /**
     * The data this plugin stores, and what it sends to the configured node.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('paygw_nano', [
            'paymentid' => 'privacy:metadata:paygw_nano:paymentid',
            'blockhash' => 'privacy:metadata:paygw_nano:blockhash',
            'orderkey' => 'privacy:metadata:paygw_nano:orderkey',
            'rawamount' => 'privacy:metadata:paygw_nano:rawamount',
        ], 'privacy:metadata:paygw_nano');
        $collection->add_external_location_link('paygw_nano_node', [
            'blockhash' => 'privacy:metadata:paygw_nano_node:blockhash',
        ], 'privacy:metadata:paygw_nano_node');

        return $collection;
    }

    /**
     * Export all user data for the specified payment record, and the given context.
     *
     * @param \context $context Context
     * @param array $subcontext The location within the current context that the payment data belongs
     * @param \stdClass $payment The payment record
     */
    public static function export_payment_data(\context $context, array $subcontext, \stdClass $payment) {
        global $DB;

        $record = $DB->get_record('paygw_nano', ['paymentid' => $payment->id]);
        if (!$record) {
            return;
        }
        $subcontext[] = get_string('gatewayname', 'paygw_nano');
        writer::with_context($context)->export_data($subcontext, (object) [
            'blockhash' => $record->blockhash,
            'rawamount' => $record->rawamount,
        ]);
    }

    /**
     * Delete all user data related to the given payments.
     *
     * @param string $paymentsql SQL query that selects payment.id field for the payments
     * @param array $paymentparams Array of parameters for $paymentsql
     */
    public static function delete_data_for_payment_sql(string $paymentsql, array $paymentparams) {
        global $DB;

        $DB->delete_records_select('paygw_nano', "paymentid IN ({$paymentsql})", $paymentparams);
    }
}
