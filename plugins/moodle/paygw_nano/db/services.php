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
 * External functions and service definitions for the Nano payment gateway plugin.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'paygw_nano_get_config_for_js' => [
        'classname'   => 'paygw_nano\external\get_config_for_js',
        'description' => 'Returns the account, raw amount and bound representative the buyer pays',
        'type'        => 'read',
        'ajax'        => true,
    ],
    'paygw_nano_transaction_complete' => [
        'classname'   => 'paygw_nano\external\transaction_complete',
        'description' => 'Verifies a Nano send block against the order and delivers it when it pays',
        'type'        => 'write',
        'ajax'        => true,
    ],
];
