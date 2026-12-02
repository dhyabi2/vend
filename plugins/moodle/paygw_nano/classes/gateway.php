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

namespace paygw_nano;

use paygw_nano\local\address;
use paygw_nano\local\order;

/**
 * The gateway class for the Nano (XNO) payment gateway.
 *
 * Courses stay priced in their own currency; the administrator sets how many XNO one unit of that currency is,
 * and the buyer pays the derived raw amount to the account the administrator configured.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gateway extends \core_payment\gateway {
    /**
     * The currencies a rate can be set for (ISO-4217); a currency with no rate line is refused at checkout.
     *
     * @return string[]
     */
    public static function get_supported_currencies(): array {
        return [
            'AUD', 'BRL', 'CAD', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'INR', 'JPY',
            'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'SEK', 'SGD', 'THB', 'TRY', 'TWD', 'USD', 'ZAR',
        ];
    }

    /**
     * Configuration form for the gateway instance.
     *
     * @param \core_payment\form\account_gateway $form
     */
    public static function add_configuration_to_gateway_form(\core_payment\form\account_gateway $form): void {
        $mform = $form->get_mform();

        $mform->addElement('text', 'payto', get_string('payto', 'paygw_nano'), ['size' => 70]);
        $mform->setType('payto', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('payto', 'payto', 'paygw_nano');

        $mform->addElement('text', 'nodeurl', get_string('nodeurl', 'paygw_nano'), ['size' => 70]);
        $mform->setType('nodeurl', PARAM_URL);
        $mform->addHelpButton('nodeurl', 'nodeurl', 'paygw_nano');

        $mform->addElement('textarea', 'rates', get_string('rates', 'paygw_nano'), ['rows' => 4, 'cols' => 40]);
        $mform->setType('rates', PARAM_TEXT);
        $mform->addHelpButton('rates', 'rates', 'paygw_nano');
    }

    /**
     * Validates the gateway configuration form.
     *
     * @param \core_payment\form\account_gateway $form
     * @param \stdClass $data
     * @param array $files
     * @param array $errors form errors (passed by reference)
     */
    public static function validate_gateway_form(\core_payment\form\account_gateway $form,
                                                 \stdClass $data, array $files, array &$errors): void {
        if (!empty($data->payto) && !address::is_valid($data->payto)) {
            $errors['payto'] = get_string('invalidpayto', 'paygw_nano');
        }
        if (!empty($data->nodeurl) && !preg_match('#^https?://#i', $data->nodeurl)) {
            $errors['nodeurl'] = get_string('invalidnodeurl', 'paygw_nano');
        }
        $rates = [];
        if (!empty($data->rates)) {
            try {
                $rates = order::parse_rates($data->rates);
            } catch (\InvalidArgumentException $e) {
                $errors['rates'] = get_string('invalidrates', 'paygw_nano', $e->getMessage());
            }
        }
        if ($data->enabled && (empty($data->payto) || empty($data->nodeurl) || !$rates)) {
            $errors['enabled'] = get_string('gatewaycannotbeenabled', 'payment');
        }
    }
}
