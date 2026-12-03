import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import {
    FileCandidateStore,
    FileClaimStore,
    INCONCLUSIVE,
    MAX_CANDIDATES,
    MATCHED,
    MemoryClaimStore,
    NOT_BOUND,
    NOT_PAYMENT,
    RAW_PER_XNO,
    WRONG_AMOUNT,
    blake2b,
    checkBlock,
    checkNodeUrl,
    commitmentRepresentative,
    decimalToRaw,
    fetchBlockInfo,
    normalizeAccount,
    normalizeBlockHash,
    orderCommitment,
    paymentRequest,
    settleOnce,
    xnoToRaw,
} from '../src/nano-core.ts';
import type { FetchLike } from '../src/nano-core.ts';

// Vectors from dhyabi2/xno-call-binding docs/BINDING-STANDARD.md (option C).
const BURN = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
const PRICE_RAW = 50000000000000000000000000000n;
const ORDER_ID = 'order-0001';
const COMMITMENT_HEX = '86e75a339b908cc926a478c1a0e5eb5dd6fc612c1d3251eb661faa78135c36cf';
const COMMITMENT_REP = 'nano_33q9dassq66es6mcay83n5kypqgpzjikr9bkc9ope9xch1borfphgehj4ozj';
const HASH = 'A'.repeat(64);
const NODE = 'https://node.example/rpc';

function block(overrides: Record<string, unknown> = {}, contents: Record<string, unknown> = {}) {
    return {
        subtype: 'send',
        confirmed: 'true',
        amount: PRICE_RAW.toString(),
        contents: { type: 'state', link_as_account: BURN, representative: COMMITMENT_REP, ...contents },
        ...overrides,
    };
}

const expected = { payTo: BURN, priceRaw: PRICE_RAW, orderId: ORDER_ID };

function node(reply: unknown, calls: string[] = []): FetchLike {
    return async (url, init) => {
        calls.push(url + ' ' + init.body);
        return { ok: true, status: 200, text: async () => JSON.stringify(reply) };
    };
}

test('blake2b matches RFC 7693 and the blake2b-512 of the standard library', async () => {
    const { createHash } = await import('node:crypto');
    const abc = new TextEncoder().encode('abc');
    assert.equal(
        Buffer.from(blake2b(abc, 64)).toString('hex'),
        createHash('blake2b512').update('abc').digest('hex'),
    );
    const long = new Uint8Array(300).map((_, i) => i & 0xff);
    assert.equal(
        Buffer.from(blake2b(long, 64)).toString('hex'),
        createHash('blake2b512').update(long).digest('hex'),
    );
    assert.throws(() => blake2b(abc, 0), RangeError);
});

test('accounts: checksum verified, xrb_ folded, malformed refused', () => {
    assert.equal(normalizeAccount(BURN), BURN);
    assert.equal(normalizeAccount('xrb_' + BURN.slice(5)), BURN);
    assert.equal(normalizeAccount(COMMITMENT_REP), COMMITMENT_REP);
    for (const bad of ['', 'nano_', 'nano_' + '0'.repeat(60), BURN.slice(0, -1), BURN.slice(0, -1) + 'q', 42, null]) {
        assert.throws(() => normalizeAccount(bad), TypeError, String(bad));
    }
});

test('raw is derived from decimal XNO, never restated', () => {
    assert.equal(xnoToRaw('0.05'), PRICE_RAW);
    assert.equal(xnoToRaw('1'), RAW_PER_XNO);
    assert.equal(xnoToRaw('0.01'), 10n ** 28n);
    assert.equal(xnoToRaw('1234567.89'), 123456789n * 10n ** 28n);
    assert.equal(xnoToRaw('0.' + '0'.repeat(29) + '1'), 1n);
    for (const bad of ['0', '-1', '1e-3', '0.' + '0'.repeat(30) + '1', '', ' ', 'NaN']) {
        assert.throws(() => xnoToRaw(bad), Error, bad);
    }
    // Medusa amounts are decimals in the currency's main unit.
    assert.equal(decimalToRaw('0.05', RAW_PER_XNO), PRICE_RAW);
    assert.equal(decimalToRaw('12.50', RAW_PER_XNO), 125n * 10n ** 29n);
    // A fixed rate of 1.25 XNO per unit: 4 units -> 5 XNO.
    assert.equal(decimalToRaw('4', xnoToRaw('1.25')), 5n * RAW_PER_XNO);
    // A product finer than one raw is rounded up, never down.
    assert.equal(decimalToRaw('0.5', 3n), 2n);
    assert.equal(decimalToRaw('0.3', 10n), 3n);
    for (const bad of ['0', '0.00', '-1', '1e3', '', 'x', ' 1 2']) {
        assert.throws(() => decimalToRaw(bad, RAW_PER_XNO), Error, bad);
    }
    assert.throws(() => decimalToRaw('1', 0n), RangeError);
});

test('binding standard vectors', () => {
    assert.equal(Buffer.from(orderCommitment(ORDER_ID, BURN, PRICE_RAW)).toString('hex'), COMMITMENT_HEX);
    assert.equal(commitmentRepresentative(ORDER_ID, BURN, PRICE_RAW), COMMITMENT_REP);
    assert.notEqual(commitmentRepresentative('order-0002', BURN, PRICE_RAW), COMMITMENT_REP);
    assert.notEqual(commitmentRepresentative(ORDER_ID, BURN, PRICE_RAW + 1n), COMMITMENT_REP);
    assert.throws(() => orderCommitment(ORDER_ID, BURN, 5 as unknown as bigint), TypeError);
    assert.throws(() => orderCommitment('a|b', BURN, PRICE_RAW), TypeError);
    assert.deepEqual(paymentRequest(ORDER_ID, 'xrb_' + BURN.slice(5), PRICE_RAW), {
        payTo: BURN,
        amountRaw: '50000000000000000000000000000',
        representative: COMMITMENT_REP,
        orderId: ORDER_ID,
    });
});

test('block verdicts', () => {
    assert.equal(checkBlock(block(), expected), MATCHED);
    assert.equal(checkBlock(block(), { ...expected, orderId: 'o-2' }), NOT_BOUND);
    assert.equal(checkBlock(block({}, { representative: BURN }), expected), NOT_BOUND);
    assert.equal(checkBlock(block({}, { representative: 'nano_x' }), expected), NOT_BOUND);
    assert.equal(checkBlock(block({ amount: (PRICE_RAW - 1n).toString() }), expected), WRONG_AMOUNT);
    assert.equal(checkBlock(block({ amount: (PRICE_RAW + 1n).toString() }), expected), WRONG_AMOUNT);
    assert.equal(checkBlock(block({}, { link_as_account: COMMITMENT_REP }), expected), NOT_PAYMENT);
    assert.equal(checkBlock(block({ subtype: 'receive' }), expected), NOT_PAYMENT);
    for (const info of [
        block({ confirmed: 'false' }),
        block({ amount: '5e28' }),
        block({ amount: '1'.repeat(41) }),
        { error: 'Block not found' },
        { subtype: 'send' },
        ['not', 'an', 'object'],
        null,
    ]) {
        assert.equal(checkBlock(info, expected), INCONCLUSIVE, JSON.stringify(info));
    }
});

test('block hash and node URL', () => {
    assert.equal(normalizeBlockHash('a'.repeat(64)), HASH);
    for (const bad of ['a'.repeat(63), 'g'.repeat(64), '', 7]) assert.throws(() => normalizeBlockHash(bad), TypeError);
    assert.ok(checkNodeUrl('https://node.example/rpc'));
    assert.ok(checkNodeUrl('http://127.0.0.1:7076'));
    assert.ok(checkNodeUrl('http://localhost:7076'));
    assert.ok(checkNodeUrl('http://[::1]:7076'));
    for (const bad of ['http://node.example:7076', 'ftp://127.0.0.1', 'https://', 'not a url', 'http://127.0.0.1.evil.example']) {
        assert.throws(() => checkNodeUrl(bad), TypeError, bad);
    }
});

test('fetchBlockInfo sends one block_info and refuses a clear-text remote node', async () => {
    const calls: string[] = [];
    assert.deepEqual(await fetchBlockInfo(NODE, 'a'.repeat(64), node(block(), calls)), block());
    assert.equal(calls.length, 1);
    assert.match(calls[0], /"action":"block_info","json_block":"true","hash":"A{64}"/);
    await assert.rejects(fetchBlockInfo('http://node.example', HASH, node(block())), TypeError);
    const big: FetchLike = async () => ({ ok: true, status: 200, text: async () => 'x'.repeat(70_000) });
    await assert.rejects(fetchBlockInfo(NODE, HASH, big), RangeError);
    const down: FetchLike = async () => ({ ok: false, status: 502, text: async () => '' });
    await assert.rejects(fetchBlockInfo(NODE, HASH, down), /HTTP 502/);
});

function input(overrides: Partial<Parameters<typeof settleOnce>[0]> = {}) {
    return {
        blockHash: HASH,
        orderId: ORDER_ID,
        payTo: BURN,
        priceRaw: PRICE_RAW,
        owner: 'payment-1',
        nodeUrl: NODE,
        store: new MemoryClaimStore(),
        fetchImpl: node(block()),
        ...overrides,
    };
}

test('settleOnce: matched block settles, the same payment may retry, another payment is a replay', async () => {
    const store = new MemoryClaimStore();
    assert.deepEqual(await settleOnce(input({ store })), { status: 'settled', blockHash: HASH });
    assert.deepEqual(await settleOnce(input({ store })), { status: 'settled', blockHash: HASH });
    assert.deepEqual(await settleOnce(input({ store, owner: 'payment-2' })), {
        status: 'refused',
        blockHash: HASH,
        reason: 'replay',
    });
});

test('settleOnce: pending and refused outcomes take no claim', async () => {
    const store = new MemoryClaimStore();
    const pending = await settleOnce(input({ store, fetchImpl: node(block({ confirmed: 'false' })) }));
    assert.equal(pending.status, 'pending');
    const failing: FetchLike = async () => {
        throw new Error('connect ECONNREFUSED');
    };
    const down = await settleOnce(input({ store, fetchImpl: failing }));
    assert.equal(down.status, 'pending');
    assert.match((down as { reason: string }).reason, /ECONNREFUSED/);
    const other = await settleOnce(input({ store, orderId: 'order-0002' }));
    assert.deepEqual(other, { status: 'refused', blockHash: HASH, reason: NOT_BOUND });
    const short = await settleOnce(input({ store, fetchImpl: node(block({ amount: '1' })) }));
    assert.deepEqual(short, { status: 'refused', blockHash: HASH, reason: WRONG_AMOUNT });
    const junk = await settleOnce(input({ store, blockHash: 'zz' }));
    assert.equal(junk.status, 'refused');
    assert.equal(store.held.size, 0);
    // A later confirmed read of the same hash still settles: nothing was burned by the earlier tries.
    assert.equal((await settleOnce(input({ store }))).status, 'settled');
});

test('FileClaimStore: a claim survives a restart (a new store on the same directory)', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'nano-claims-'));
    const first = new FileClaimStore(dir);
    assert.equal(await first.claim(HASH, 'payment-1'), 'payment-1');
    const afterRestart = new FileClaimStore(dir);
    assert.equal(await afterRestart.claim(HASH, 'payment-2'), 'payment-1');
    const refused = await settleOnce(input({ store: afterRestart, owner: 'payment-2' }));
    assert.deepEqual(refused, { status: 'refused', blockHash: HASH, reason: 'replay' });
    assert.deepEqual(readdirSync(dir), [HASH]);
});

test('FileClaimStore: twelve processes racing for one hash leave exactly one owner', () => {
    const dir = mkdtempSync(join(tmpdir(), 'nano-race-'));
    const core = new URL('../src/nano-core.ts', import.meta.url).href;
    const script =
        'const { FileClaimStore } = await import(' + JSON.stringify(core) + ');' +
        'const s = new FileClaimStore(' + JSON.stringify(dir) + ');' +
        'const who = "p" + process.argv[1];' +
        'await new Promise(r => setTimeout(r, 200 - Date.now() % 200));' +
        'process.stdout.write(await s.claim("' + HASH + '", who) === who ? "won" : "lost");';
    const children = Array.from({ length: 12 }, (_, i) =>
        import('node:child_process').then(({ spawn }) =>
            new Promise<string>((resolve, reject) => {
                const child = spawn(process.execPath, ['--input-type=module', '-e', script, String(i)]);
                let out = '';
                let err = '';
                child.stdout.on('data', (d) => (out += d));
                child.stderr.on('data', (d) => (err += d));
                child.on('close', (code) => (code === 0 ? resolve(out) : reject(new Error(out + err))));
            }),
        ),
    );
    return Promise.all(children).then((outs) => {
        assert.equal(outs.filter((o) => o === 'won').length, 1, outs.join(','));
        assert.equal(outs.filter((o) => o === 'lost').length, 11, outs.join(','));
        assert.deepEqual(readdirSync(dir), [HASH]);
    });
});


test('FileCandidateStore: bounded, idempotent, survives a restart, and refuses a bad session id', () => {
    const dir = mkdtempSync(join(tmpdir(), 'nano-cand-'));
    const store = new FileCandidateStore(dir);
    assert.deepEqual(store.list('payses_1'), []);
    assert.equal(store.add('payses_1', 'a'.repeat(64)), true);
    assert.equal(store.add('payses_1', 'A'.repeat(64)), true);
    assert.deepEqual(new FileCandidateStore(dir).list('payses_1'), [HASH]);
    for (let i = 1; i < MAX_CANDIDATES; i++) assert.equal(store.add('payses_1', i.toString(16).padStart(64, '0')), true);
    assert.equal(store.list('payses_1').length, MAX_CANDIDATES);
    assert.equal(store.add('payses_1', 'f'.repeat(64)), false);
    assert.equal(store.add('payses_1', HASH), true);
    assert.deepEqual(store.list('payses_2'), []);
    for (const bad of ['', '../x', 'a/b', 'x'.repeat(65), 7]) {
        assert.throws(() => store.add(bad as string, HASH), TypeError, String(bad));
    }
    assert.throws(() => store.add('payses_1', 'zz'), TypeError);
});

test('FileClaimStore.holderOf reads without claiming', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'nano-holder-'));
    const store = new FileClaimStore(dir);
    assert.equal(await store.holderOf(HASH), null);
    assert.equal(await store.holderOf('not a hash'), null);
    assert.deepEqual(readdirSync(dir), []);
    await store.claim(HASH, 'payses_1');
    assert.equal(await new FileClaimStore(dir).holderOf(HASH.toLowerCase()), 'payses_1');
});
