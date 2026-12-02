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

declare(strict_types=1);

namespace paygw_nano\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_payment\helper;
use paygw_nano\local\order;
use paygw_nano\local\verifier;
use paygw_nano\node_client;

/**
 * Checks a Nano send block against one order and, when it pays it, records the payment and delivers the order.
 *
 * The cost is never taken from the request: it is derived again from the payable, as at checkout.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class transaction_complete extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'component' => new external_value(PARAM_COMPONENT, 'The component name'),
            'paymentarea' => new external_value(PARAM_AREA, 'Payment area in the component'),
            'itemid' => new external_value(PARAM_INT, 'The item id in the context of the component area'),
            'blockhash' => new external_value(PARAM_ALPHANUM, 'The hash of the Nano send block'),
        ]);
    }

    /**
     * Verify the block and, when it pays the order, give the buyer what they paid for.
     *
     * @param string $component
     * @param string $paymentarea
     * @param int $itemid
     * @param string $blockhash
     * @return array
     */
    public static function execute(string $component, string $paymentarea, int $itemid, string $blockhash): array {
        global $USER, $DB;

        self::validate_parameters(self::execute_parameters(), [
            'component' => $component,
            'paymentarea' => $paymentarea,
            'itemid' => $itemid,
            'blockhash' => $blockhash,
        ]);
        self::validate_context(\context_system::instance());

        if (!verifier::is_block_hash($blockhash)) {
            return ['success' => false, 'message' => get_string('invalidblockhash', 'paygw_nano')];
        }
        $blockhash = strtoupper(trim($blockhash));
        $userid = (int) $USER->id;

        $config = helper::get_gateway_configuration($component, $paymentarea, $itemid, 'nano');
        $payable = helper::get_payable($component, $paymentarea, $itemid);
        $currency = $payable->get_currency();
        $cost = helper::get_rounded_cost($payable->get_amount(), $currency, helper::get_gateway_surcharge('nano'));
        $orderkey = order::key($component, $paymentarea, $itemid, $userid);

        // Settle once: a block that completed an order never completes another.
        $state = verifier::claim_state($DB->get_record('paygw_nano', ['blockhash' => $blockhash]) ?: null, $orderkey);
        if ('repeat' === $state) {
            return ['success' => true, 'message' => get_string('repeatedorder', 'paygw_nano')];
        }
        if ('used' === $state) {
            return ['success' => false, 'message' => get_string('blockalreadyused', 'paygw_nano')];
        }

        try {
            $quote = order::quote($cost, $currency, (string) ($config['rates'] ?? ''), (string) ($config['payto'] ?? ''),
                $orderkey);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'message' => get_string('notconfigured', 'paygw_nano')];
        }

        $blockinfo = (new node_client((string) $config['nodeurl']))->block_info($blockhash);
        if (null === $blockinfo) {
            return ['success' => false, 'message' => get_string('cannotreadblock', 'paygw_nano')];
        }
        $refusal = verifier::refusal($blockinfo, $quote['payto'], $quote['raw'], $quote['representative']);
        if ('' !== $refusal) {
            return ['success' => false, 'message' => get_string($refusal, 'paygw_nano')];
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            // The unique index on blockhash refuses a second claim, even from a request racing this one.
            $claimid = $DB->insert_record('paygw_nano', (object) [
                'paymentid' => 0,
                'blockhash' => $blockhash,
                'orderkey' => $orderkey,
                'rawamount' => $quote['raw'],
                'timecreated' => time(),
            ]);
            $paymentid = helper::save_payment($payable->get_account_id(), $component, $paymentarea, $itemid, $userid,
                $cost, $currency, 'nano');
            $DB->set_field('paygw_nano', 'paymentid', $paymentid, ['id' => $claimid]);
            helper::deliver_order($component, $paymentarea, $itemid, $paymentid, $userid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rolledback) {
                debugging('Nano payment not recorded: ' . $rolledback->getMessage(), DEBUG_DEVELOPER);
            }

            return ['success' => false, 'message' => get_string('internalerror', 'paygw_nano')];
        }

        return ['success' => true, 'message' => ''];
    }

    /**
     * Returns description of method result value.
     *
     * @return external_function_parameters
     */
    public static function execute_returns(): external_function_parameters {
        return new external_function_parameters([
            'success' => new external_value(PARAM_BOOL, 'Whether everything was successful or not.'),
            'message' => new external_value(PARAM_RAW, 'Message (usually the error message).'),
        ]);
    }
}
