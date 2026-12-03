<?php
/**
 * Part of omnipay-nano. Tests of the core only: runs with no Omnipay install.
 *
 * @package OmnipayNano
 * @license MIT
 */

declare(strict_types=1);

namespace Omnipay\Nano\Tests;

use Omnipay\Nano\Core\Address;
use Omnipay\Nano\Core\Amount;
use Omnipay\Nano\Core\Binding;
use Omnipay\Nano\Core\Blake2b;
use Omnipay\Nano\Core\PdoClaimStore;
use Omnipay\Nano\Core\Settlement;
use Omnipay\Nano\Core\Verifier;
use PHPUnit\Framework\TestCase;

final class CoreTest extends TestCase
{
    public const GENESIS = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
    public const GENESIS_KEY = 'E89208DD038FBB269987689621D52292AE9C35941A7484756ECCED92A65093BA';
    public const BURN = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
    public const TEN_XNO = '10000000000000000000000000000000';
    /** Binding of omnipay:order-1001, GENESIS, TEN_XNO - computed independently with Python hashlib. */
    public const REP = 'nano_3jkmdhnbnbx47z536rph64x4c1mu7sjnmbhm31xeztotnj58h7iy61xjmrtk';
    public const HASH = '991CF190094C00F0B68E2E5F75F6BEE95A2E0BD93CEAA4A6734DB9F19B728948';

    /** @var int */
    private $now = 1700000000;

    public static function block(array $change = array()): array
    {
        $block = array(
            'block_account' => self::BURN,
            'amount' => self::TEN_XNO,
            'confirmed' => 'true',
            'subtype' => 'send',
            'contents' => array(
                'type' => 'state',
                'link_as_account' => self::GENESIS,
                'representative' => self::REP,
            ),
        );
        foreach ($change as $field => $value) {
            $block[$field] = is_array($value) ? array_merge($block[$field], $value) : $value;
        }
        return $block;
    }

    private function key(string $id = 'order-1001'): string
    {
        return Binding::order_key($id);
    }

    private function quote(): array
    {
        return Binding::quote('12.50', '0.8', self::GENESIS, $this->key());
    }

    private function store(\PDO $pdo): PdoClaimStore
    {
        $store = new PdoClaimStore($pdo, 'nano_payment_claims', function () {
            return $this->now;
        });
        $store->createTable();
        return $store;
    }

    private function settlement(PdoClaimStore $store, ?array $block, int &$reads = 0): Settlement
    {
        return new Settlement($store, function (string $hash) use ($block, &$reads): ?array {
            ++$reads;
            return $block;
        });
    }

    public function testBlake2bMatchesTheRfc7693VectorForAbc(): void
    {
        $this->assertSame(
            'ba80a53f981c4d0d6a2797b69f12f6e94c212f14685ac4b74b12bb6fdbffa2d1'
            . '7d87c5392aab792dc252d5de4533cc9518d38aa8dbf1925ab92386edd4009923',
            bin2hex(Blake2b::hash('abc', 64))
        );
    }

    public function testAddressRoundTripAndChecksum(): void
    {
        $this->assertSame(self::GENESIS_KEY, Address::public_key(self::GENESIS));
        $this->assertSame(self::GENESIS, Address::from_public_key(self::GENESIS_KEY));
        $this->assertFalse(Address::is_valid(substr(self::GENESIS, 0, -1) . '4'));
    }

    public function testRawIsDerivedExactlyFromAmountAndRate(): void
    {
        $this->assertSame(self::TEN_XNO, Amount::raw_for_price('12.50', '0.8'));
        $this->assertSame(Amount::xno_to_raw('0.3'), Amount::raw_for_price('0.10', '3'));
    }

    public function testOrderKeyRefusesUnsafeTransactionIds(): void
    {
        $this->assertSame('omnipay:order-1001', $this->key());
        $this->expectException(\InvalidArgumentException::class);
        Binding::order_key("1001'; DROP");
    }

    public function testBindingMatchesTheIndependentVectorAndChangesWithEachInput(): void
    {
        $this->assertSame(self::REP, Binding::representative($this->key(), self::GENESIS, self::TEN_XNO));
        $reps = array(
            self::REP,
            Binding::representative($this->key('order-1002'), self::GENESIS, self::TEN_XNO),
            Binding::representative($this->key(), self::BURN, self::TEN_XNO),
            Binding::representative($this->key(), self::GENESIS, '10000000000000000000000000000001'),
        );
        $this->assertSame(4, count(array_unique($reps)));
    }

    public function testQuoteAndUri(): void
    {
        $quote = $this->quote();
        $this->assertSame(self::TEN_XNO, $quote['raw']);
        $this->assertSame('10', $quote['xno']);
        $this->assertSame(self::REP, $quote['representative']);
        $this->assertSame('nano:' . self::GENESIS . '?amount=' . self::TEN_XNO . '&representative=' . self::REP, Binding::uri($quote));
    }

    public function testQuoteRefusesABadPayToAccount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Binding::quote('12.50', '0.8', substr(self::GENESIS, 0, -1) . '4', $this->key());
    }

    public function testNodeUrlMustBeHttpsOrLocal(): void
    {
        $this->assertTrue(Binding::is_node_url('https://node.example/rpc'));
        $this->assertTrue(Binding::is_node_url('http://127.0.0.1:7076'));
        $this->assertFalse(Binding::is_node_url('http://node.example/rpc'));
        $this->assertFalse(Binding::is_node_url('https://user:pw@node.example/'));
        $this->assertFalse(Binding::is_node_url('file:///etc/passwd'));
    }

    public function testEachFailedCheckNamesItsReason(): void
    {
        $cases = array(
            'unconfirmed' => array('confirmed' => 'false'),
            'not_send' => array('subtype' => 'receive'),
            'bad_amount' => array('amount' => '10.5'),
            'wrong_account' => array('contents' => array('link_as_account' => self::BURN)),
            'underpaid' => array('amount' => '9999999999999999999999999999999'),
            'not_bound' => array('contents' => array('representative' => self::GENESIS)),
        );
        foreach ($cases as $reason => $change) {
            $this->assertSame($reason, Verifier::refusal(self::block($change), self::GENESIS, self::TEN_XNO, self::REP), $reason);
        }
        $this->assertSame('', Verifier::refusal(self::block(), self::GENESIS, self::TEN_XNO, self::REP));
    }

    public function testABoundConfirmedSendPaysOnceAndAReplayForAnotherOrderIsRefusedAfterARestart(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nano-claims');
        $result = $this->settlement($this->store(new \PDO('sqlite:' . $file)), self::block())
            ->settle($this->key(), $this->quote(), strtolower(self::HASH));
        $this->assertSame('paid', $result['status']);
        $this->assertSame(self::HASH, $result['hash']);

        // A new connection to the same database stands for the process after a restart.
        $after = $this->store(new \PDO('sqlite:' . $file));
        $after->mark_done(self::HASH);
        $other = Binding::quote('12.50', '0.8', self::GENESIS, $this->key('order-1002'));
        $reads = 0;
        $replay = $this->settlement($after, self::block(), $reads)->settle($this->key('order-1002'), $other, self::HASH);
        $this->assertSame('refused', $replay['status']);
        $this->assertSame('used', $replay['reason']);
        $this->assertSame(0, $reads);

        $again = $this->settlement($after, self::block())->settle($this->key(), $this->quote(), self::HASH);
        $this->assertSame('repeat', $again['status']);
        unlink($file);
    }

    public const HASH_B = '0B3A0F9E7C5D4B1A29384756AFBECD0192837465ABCDEF0011223344556677FF';

    public function testTheOrderSlotIsTakenOnceAndMarkDoneClosesBoth(): void
    {
        $store = $this->store(new \PDO('sqlite::memory:'));
        $this->assertTrue($store->insert(self::HASH, $this->key()));
        $this->assertFalse($store->insert(self::HASH, $this->key('order-1002')));
        $this->assertNull($store->order($this->key()));
        $this->assertTrue($store->take_order($this->key(), self::HASH));
        $this->assertFalse($store->take_order($this->key(), self::HASH));
        $this->assertFalse($store->take_order($this->key(), self::HASH_B));
        $this->assertSame(array('block_hash' => self::HASH, 'done' => false), $store->order($this->key()));
        $store->mark_done(self::HASH);
        $this->assertSame(array('block_hash' => self::HASH, 'done' => true), $store->order($this->key()));
        $this->assertTrue($store->find(self::HASH)['done']);
    }

    public function testASecondBoundBlockForAPaidOrderIsRefusedBeforeANodeReadAlsoAfterARestart(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nano-claims');
        $first = $this->settlement($this->store(new \PDO('sqlite:' . $file)), self::block())
            ->settle($this->key(), $this->quote(), self::HASH);
        $this->assertSame('paid', $first['status']);

        // The buyer (or anyone holding the order page) sends the same bound amount again: a second block.
        $after = $this->store(new \PDO('sqlite:' . $file));
        $reads = 0;
        $second = $this->settlement($after, self::block(), $reads)->settle($this->key(), $this->quote(), self::HASH_B);
        $this->assertSame(array('status' => 'refused', 'reason' => 'order_paid', 'hash' => self::HASH_B, 'fulfilled' => false), $second);
        $this->assertSame(0, $reads);
        $this->assertNull($after->find(self::HASH_B));
        unlink($file);
    }

    public function testAStoppedProcessIsNeverPaidAgainOnlyReportedUnfulfilled(): void
    {
        $store = $this->store(new \PDO('sqlite::memory:'));
        $this->assertSame('paid', $this->settlement($store, self::block())->settle($this->key(), $this->quote(), self::HASH)['status']);

        // The process stopped before markSettled. Any time later the same block is a repeat, not a second 'paid'.
        $this->now += 30 * 86400;
        $reads = 0;
        $again = $this->settlement($store, self::block(), $reads)->settle($this->key(), $this->quote(), self::HASH);
        $this->assertSame(array('status' => 'repeat', 'reason' => 'in_progress', 'hash' => self::HASH, 'fulfilled' => false), $again);
        $this->assertSame(0, $reads);

        $store->mark_done(self::HASH);
        $done = $this->settlement($store, self::block())->settle($this->key(), $this->quote(), self::HASH);
        $this->assertSame(array('status' => 'repeat', 'reason' => '', 'hash' => self::HASH, 'fulfilled' => true), $done);
    }

    public function testTwoRacingBlocksForOneOrderGiveOnePaid(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nano-claims');
        $winner = $this->settlement($this->store(new \PDO('sqlite:' . $file)), self::block());
        // The other request reads its block while this one is between its slot check and its take.
        $loser = new Settlement($this->store(new \PDO('sqlite:' . $file)), function (string $hash) use ($winner): ?array {
            $inner = $winner->settle($this->key(), $this->quote(), self::HASH);
            $this->assertSame('paid', $inner['status']);
            return self::block();
        });
        $outer = $loser->settle($this->key(), $this->quote(), self::HASH_B);
        $this->assertSame('refused', $outer['status']);
        $this->assertSame('order_paid', $outer['reason']);
        unlink($file);
    }

    public function testTheLosingRacingBlockIsLeftMarkedLateNotInFlight(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nano-claims');
        $winner = $this->settlement($this->store(new \PDO('sqlite:' . $file)), self::block());
        $store = $this->store(new \PDO('sqlite:' . $file));
        $loser = new Settlement($store, function (string $hash) use ($winner): ?array {
            $this->assertSame('paid', $winner->settle($this->key(), $this->quote(), self::HASH)['status']);
            return self::block();
        });
        $this->assertSame('order_paid', $loser->settle($this->key(), $this->quote(), self::HASH_B)['reason']);
        $this->assertSame(array('order_key' => $this->key(), 'done' => false, 'late' => true), $store->find(self::HASH_B));

        // The winner completes: the late row stays late, the winner's row is done, and a retry of the late hash
        // is still order_paid with no node read.
        $store->mark_done(self::HASH);
        $this->assertSame(array('order_key' => $this->key(), 'done' => true, 'late' => false), $store->find(self::HASH));
        $reads = 0;
        $retry = $this->settlement($store, self::block(), $reads)->settle($this->key(), $this->quote(), self::HASH_B);
        $this->assertSame('order_paid', $retry['reason']);
        $this->assertSame(0, $reads);
        $this->assertTrue($store->find(self::HASH_B)['late']);
        $late = (new \PDO('sqlite:' . $file))->query('SELECT block_hash FROM nano_payment_claims WHERE done = 2')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(array(self::HASH_B), $late);
        unlink($file);
    }

    public function testAClaimLeftByAStoppedRunIsMarkedLateWhenAnotherBlockHoldsTheOrder(): void
    {
        $store = $this->store(new \PDO('sqlite::memory:'));
        // A run claimed HASH_B and stopped before its take; then HASH paid the order.
        $this->assertTrue($store->insert(self::HASH_B, $this->key()));
        $this->assertSame('paid', $this->settlement($store, self::block())->settle($this->key(), $this->quote(), self::HASH)['status']);
        $reads = 0;
        $retry = $this->settlement($store, self::block(), $reads)->settle($this->key(), $this->quote(), self::HASH_B);
        $this->assertSame('order_paid', $retry['reason']);
        $this->assertSame(0, $reads);
        $this->assertTrue($store->find(self::HASH_B)['late']);
    }

    public function testMarkLateTouchesOnlyAnOpenClaimOfThatOrder(): void
    {
        $store = $this->store(new \PDO('sqlite::memory:'));
        $this->assertTrue($store->insert(self::HASH, $this->key()));
        $store->mark_late(self::HASH, $this->key('order-1002'));
        $this->assertFalse($store->find(self::HASH)['late']);
        $this->assertTrue($store->take_order($this->key(), self::HASH));
        $store->mark_done(self::HASH);
        $store->mark_late(self::HASH, $this->key());
        $this->assertSame(array('order_key' => $this->key(), 'done' => true, 'late' => false), $store->find(self::HASH));
    }

    public function testTwoRacingRequestsWithOneBlockGiveOnePaid(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nano-claims');
        $winner = $this->settlement($this->store(new \PDO('sqlite:' . $file)), self::block());
        $loser = new Settlement($this->store(new \PDO('sqlite:' . $file)), function (string $hash) use ($winner): ?array {
            $this->assertSame('paid', $winner->settle($this->key(), $this->quote(), self::HASH)['status']);
            return self::block();
        });
        $outer = $loser->settle($this->key(), $this->quote(), self::HASH);
        $this->assertSame(array('status' => 'repeat', 'reason' => 'in_progress', 'hash' => self::HASH, 'fulfilled' => false), $outer);
        unlink($file);
    }

    public function testATableNameLeavesRoomForTheOrderTable(): void
    {
        new PdoClaimStore(new \PDO('sqlite::memory:'), str_repeat('a', 56));
        $this->expectException(\InvalidArgumentException::class);
        new PdoClaimStore(new \PDO('sqlite::memory:'), str_repeat('a', 57));
    }

    public function testTheStoreWorksInSilentErrorModeAndLeavesTheModeAlone(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $store = $this->store($pdo);
        $this->assertTrue($store->insert(self::HASH, $this->key()));
        $this->assertFalse($store->insert(self::HASH, $this->key('order-1002')));
        $this->assertSame(\PDO::ERRMODE_SILENT, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        $this->assertSame($this->key(), $store->find(self::HASH)['order_key']);
    }

    public function testRefusalsBeforeAnyClaim(): void
    {
        $store = $this->store(new \PDO('sqlite::memory:'));
        $this->assertSame('bad_hash', $this->settlement($store, self::block())->settle($this->key(), $this->quote(), 'xyz')['reason']);
        $this->assertSame('no_block', $this->settlement($store, null)->settle($this->key(), $this->quote(), self::HASH)['reason']);
        $underpaid = $this->settlement($store, self::block(array('amount' => '1')))->settle($this->key(), $this->quote(), self::HASH);
        $this->assertSame('underpaid', $underpaid['reason']);
        $this->assertSame(null, $store->find(self::HASH));
    }

    public function testATamperedStoredQuoteIsRefused(): void
    {
        $store = $this->store(new \PDO('sqlite::memory:'));
        $quote = $this->quote();
        $quote['raw'] = '1';
        $this->assertSame('bad_quote', $this->settlement($store, self::block())->settle($this->key(), $quote, self::HASH)['reason']);
        $quote = $this->quote();
        $quote['pay_to'] = self::BURN;
        $this->assertSame('bad_quote', $this->settlement($store, self::block())->settle($this->key(), $quote, self::HASH)['reason']);
    }
}
