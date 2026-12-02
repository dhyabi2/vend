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
use core_external\external_single_structure;
use core_external\external_value;
use core_payment\helper;
use paygw_nano\local\order;

/**
 * Returns what the buyer must send for one payable: account, raw amount and the bound representative.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_config_for_js extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'component' => new external_value(PARAM_COMPONENT, 'Component'),
            'paymentarea' => new external_value(PARAM_AREA, 'Payment area in the component'),
            'itemid' => new external_value(PARAM_INT, 'An identifier for payment area in the component'),
        ]);
    }

    /**
     * Returns the order the buyer pays.
     *
     * @param string $component
     * @param string $paymentarea
     * @param int $itemid
     * @return array
     */
    public static function execute(string $component, string $paymentarea, int $itemid): array {
        global $USER;

        self::validate_parameters(self::execute_parameters(), [
            'component' => $component,
            'paymentarea' => $paymentarea,
            'itemid' => $itemid,
        ]);
        self::validate_context(\context_system::instance());

        $config = helper::get_gateway_configuration($component, $paymentarea, $itemid, 'nano');
        $payable = helper::get_payable($component, $paymentarea, $itemid);
        $currency = $payable->get_currency();
        $cost = helper::get_rounded_cost($payable->get_amount(), $currency, helper::get_gateway_surcharge('nano'));

        $quote = order::quote($cost, $currency, (string) ($config['rates'] ?? ''), (string) ($config['payto'] ?? ''),
            order::key($component, $paymentarea, $itemid, (int) $USER->id));

        return $quote + ['cost' => $cost, 'currency' => $currency];
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'payto' => new external_value(PARAM_ALPHANUMEXT, 'The account to pay'),
            'raw' => new external_value(PARAM_ALPHANUM, 'The amount in raw (1 XNO = 10^30 raw)'),
            'xno' => new external_value(PARAM_RAW, 'The same amount in XNO, for display'),
            'representative' => new external_value(PARAM_ALPHANUMEXT, 'The representative that binds the send to this order'),
            'cost' => new external_value(PARAM_FLOAT, 'Cost with gateway surcharge'),
            'currency' => new external_value(PARAM_TEXT, 'Currency'),
        ]);
    }
}
