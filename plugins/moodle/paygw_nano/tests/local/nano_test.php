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

namespace paygw_nano\local;

use paygw_nano\node_client;

/**
 * The Nano checks that need no database and no network: address checksum, raw amounts derived from the price,
 * the binding of a send to one order, the block checks, the settle-once decision and the node reply parser.
 *
 * @package    paygw_nano
 * @category   test
 * @copyright  2026 paygw_nano contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \paygw_nano\local\address
 * @covers     \paygw_nano\local\amount
 * @covers     \paygw_nano\local\order
 * @covers     \paygw_nano\local\verifier
 */
final class nano_test extends \basic_testcase {
    /** Published vector: the genesis account and its public key. */
    private const GENESIS = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
    /** Public key of the genesis account. */
    private const GENESIS_KEY = 'E89208DD038FBB269987689621D52292AE9C35941A7484756ECCED92A65093BA';
    /** The all-zero account. */
    private const BURN = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
    /** Order key used by the vectors below. */
    private const KEY = 'moodle-payment:enrol_fee:fee:7:42';
    /** 10 XNO in raw. */
    private const TEN_XNO = '10000000000000000000000000000000';
    /** The representative for KEY, GENESIS and TEN_XNO, computed independently with Python hashlib. */
    private const REP = 'nano_3wr8ajdane7ky3gcysipfifknc7oaatfcqrhzw368jc6ymyo9ucgbt6im87x';

    public function test_blake2b_matches_the_rfc7693_vector_for_abc(): void {
        $this->assertSame(
            'ba80a53f981c4d0d6a2797b69f12f6e94c212f14685ac4b74b12bb6fdbffa2d1'
            . '7d87c5392aab792dc252d5de4533cc9518d38aa8dbf1925ab92386edd4009923',
            bin2hex(blake2b::hash('abc', 64))
        );
    }

    public function test_address_decodes_to_its_published_key_and_back(): void {
        $this->assertSame(self::GENESIS_KEY, address::public_key(self::GENESIS));
        $this->assertSame(str_repeat('0', 64), address::public_key(self::BURN));
        $this->assertSame(self::GENESIS, address::from_public_key(self::GENESIS_KEY));
        $this->assertTrue(address::matches(self::GENESIS, 'xrb_' . substr(self::GENESIS, 5)));
    }

    public function test_address_with_a_wrong_checksum_is_refused(): void {
        $typo = substr(self::GENESIS, 0, -1) . ('3' === substr(self::GENESIS, -1) ? '4' : '3');
        $this->assertFalse(address::is_valid($typo));
        $this->assertFalse(address::matches($typo, self::GENESIS));
        $this->assertFalse(address::is_valid('nano_123'));
    }

    public function test_raw_is_derived_exactly_from_price_and_rate(): void {
        // 12.50 EUR at 0.8 XNO per euro is exactly 10 XNO.
        $this->assertSame(self::TEN_XNO, amount::raw_for_price('12.50', '0.8'));
        $this->assertSame('10', amount::raw_to_xno(self::TEN_XNO));
        // A price that is not a binary fraction stays exact: 0.1 at 3 XNO = 0.3 XNO.
        $this->assertSame('300000000000000000000000000000', amount::raw_for_price('0.1', '3'));
        // The smallest rate a 4-place price allows: 0.0001 * 10^-26 XNO = one raw.
        $this->assertSame('1', amount::raw_for_price('0.0001', '0.00000000000000000000000001'));
        $this->assertSame(amount::xno_to_raw('0.3'), amount::raw_for_price('0.1', '3'));
    }

    public function test_a_rate_finer_than_one_raw_is_refused(): void {
        $this->expectException(\InvalidArgumentException::class);
        amount::raw_for_price('0.0001', '0.000000000000000000000000001');
    }

    public function test_a_zero_price_is_refused(): void {
        $this->expectException(\InvalidArgumentException::class);
        amount::raw_for_price('0.00', '1');
    }

    public function test_at_least_compares_raw_integers_without_floats(): void {
        $this->assertTrue(amount::at_least('1000000000000000000000000000001', '1000000000000000000000000000000'));
        $this->assertFalse(amount::at_least('999999999999999999999999999999', '1000000000000000000000000000000'));
        $this->assertTrue(amount::at_least('0010', '10'));
    }

    public function test_rates_are_read_one_currency_a_line(): void {
        $this->assertSame(['EUR' => '0.8', 'USD' => '1.25'], order::parse_rates("EUR 0.8\r\n\nUSD=1.25\n"));
    }

    public function test_a_repeated_currency_line_is_refused(): void {
        $this->expectException(\InvalidArgumentException::class);
        order::parse_rates("EUR 0.8\nEUR 0.9");
    }

    public function test_a_zero_rate_is_refused(): void {
        $this->expectException(\InvalidArgumentException::class);
        order::parse_rates('EUR 0');
    }

    public function test_the_representative_matches_the_independent_vector(): void {
        $this->assertSame(self::REP, order::representative(self::KEY, self::GENESIS, self::TEN_XNO));
        $this->assertSame(self::REP, order::representative(self::KEY, self::GENESIS, '0' . self::TEN_XNO));
    }

    public function test_the_representative_changes_with_order_user_account_and_amount(): void {
        $reps = [
            order::representative(self::KEY, self::GENESIS, self::TEN_XNO),
            order::representative(order::key('enrol_fee', 'fee', 7, 43), self::GENESIS, self::TEN_XNO),
            order::representative(order::key('enrol_fee', 'fee', 8, 42), self::GENESIS, self::TEN_XNO),
            order::representative(self::KEY, self::BURN, self::TEN_XNO),
            order::representative(self::KEY, self::GENESIS, '10000000000000000000000000000001'),
        ];
        $this->assertSame(self::KEY, order::key('enrol_fee', 'fee', 7, 42));
        $this->assertSame(5, count(array_unique($reps)));
    }

    public function test_quote_carries_the_derived_amount_and_its_binding(): void {
        $quote = order::quote(12.5, 'EUR', "EUR 0.8\nUSD 1", self::GENESIS, self::KEY);
        $this->assertSame(self::TEN_XNO, $quote['raw']);
        $this->assertSame('10', $quote['xno']);
        $this->assertSame(self::GENESIS, $quote['payto']);
        $this->assertSame(self::REP, $quote['representative']);
    }

    public function test_quote_refuses_a_currency_with_no_rate(): void {
        $this->expectException(\InvalidArgumentException::class);
        order::quote(12.5, 'GBP', 'EUR 0.8', self::GENESIS, self::KEY);
    }

    public function test_quote_refuses_a_payto_with_a_bad_checksum(): void {
        $this->expectException(\InvalidArgumentException::class);
        order::quote(12.5, 'EUR', 'EUR 0.8', substr(self::GENESIS, 0, -1) . '1', self::KEY);
    }

    public function test_a_confirmed_bound_send_of_the_full_amount_pays(): void {
        $this->assertSame('', verifier::refusal($this->block(), self::GENESIS, self::TEN_XNO, self::REP));
        // The legacy xrb_ form of the same accounts pays too.
        $block = $this->block();
        $block['contents']['link_as_account'] = 'xrb_' . substr(self::GENESIS, 5);
        $this->assertSame('', verifier::refusal($block, self::GENESIS, self::TEN_XNO, self::REP));
    }

    public function test_each_failed_check_names_its_reason(): void {
        $cases = [
            'refusal_unconfirmed' => ['confirmed' => 'false'],
            'refusal_notsend' => ['subtype' => 'receive'],
            'refusal_badamount' => ['amount' => '10.5'],
            'refusal_wrongaccount' => ['contents' => ['link_as_account' => self::BURN]],
            'refusal_underpaid' => ['amount' => '9999999999999999999999999999999'],
            'refusal_notbound' => ['contents' => ['representative' => self::GENESIS]],
        ];
        foreach ($cases as $reason => $change) {
            $block = $this->block();
            foreach ($change as $field => $value) {
                $block[$field] = is_array($value) ? array_merge($block[$field], $value) : $value;
            }
            $this->assertSame($reason, verifier::refusal($block, self::GENESIS, self::TEN_XNO, self::REP), $reason);
        }
    }

    public function test_a_block_is_settled_once(): void {
        $this->assertSame('new', verifier::claim_state(null, self::KEY));
        $done = (object) ['orderkey' => self::KEY, 'paymentid' => 5];
        $this->assertSame('repeat', verifier::claim_state($done, self::KEY));
        $this->assertSame('used', verifier::claim_state($done, order::key('enrol_fee', 'fee', 7, 43)));
        $unsaved = (object) ['orderkey' => self::KEY, 'paymentid' => 0];
        $this->assertSame('used', verifier::claim_state($unsaved, self::KEY));
    }

    public function test_block_hash_shape(): void {
        $this->assertTrue(verifier::is_block_hash(str_repeat('aF', 32)));
        $this->assertFalse(verifier::is_block_hash(str_repeat('a', 63)));
        $this->assertFalse(verifier::is_block_hash(str_repeat('g', 64)));
    }

    public function test_node_errors_are_not_blocks(): void {
        $this->assertSame(null, node_client::parse_block_info('{"error":"Block not found"}'));
        $this->assertSame(null, node_client::parse_block_info('not json'));
        $this->assertSame(null, node_client::parse_block_info('{"amount":"1"}'));
        $this->assertSame('send', node_client::parse_block_info(json_encode($this->block()))['subtype']);
    }

    /**
     * A block_info reply (json_block=true) for a send that pays KEY in full.
     *
     * @return array
     */
    private function block(): array {
        return [
            'block_account' => self::BURN,
            'amount' => self::TEN_XNO,
            'confirmed' => 'true',
            'subtype' => 'send',
            'contents' => [
                'type' => 'state',
                'link_as_account' => self::GENESIS,
                'representative' => self::REP,
            ],
        ];
    }
}
