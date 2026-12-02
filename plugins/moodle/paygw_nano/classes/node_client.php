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

/**
 * Reads one block from the Nano node RPC the administrator configured. Read only: no key, no send.
 *
 * @package    paygw_nano
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class node_client {
    /**
     * Constructor.
     *
     * @param string $nodeurl the node's RPC endpoint
     */
    public function __construct(private readonly string $nodeurl) {
    }

    /**
     * The node's block_info reply for a block hash, or null when the node gives none.
     *
     * @param string $hash
     * @return array|null
     */
    public function block_info(string $hash): ?array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $curl = new \curl();
        $curl->setHeader(['Content-Type: application/json']);
        $body = $curl->post($this->nodeurl, json_encode([
            'action' => 'block_info',
            'json_block' => 'true',
            'hash' => strtoupper(trim($hash)),
        ]), ['CURLOPT_TIMEOUT' => 15]);

        if ($curl->get_errno() || (int) ($curl->get_info()['http_code'] ?? 0) !== 200) {
            return null;
        }

        return self::parse_block_info((string) $body);
    }

    /**
     * Decode a block_info reply; null for anything that is not a block (an error object, not JSON).
     *
     * @param string $body
     * @return array|null
     */
    public static function parse_block_info(string $body): ?array {
        $data = json_decode($body, true);
        if (!is_array($data) || isset($data['error']) || !is_array($data['contents'] ?? null)) {
            return null;
        }

        return $data;
    }
}
