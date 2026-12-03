// Runs the built provider (dist/) against the real @medusajs/framework classes.
// No Medusa server and no database: the provider is driven the way Medusa's
// payment module drives it (see README "How Medusa calls it"), with a stub node.
'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const { mkdtempSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');

const { AbstractPaymentProvider, MedusaError } = require('@medusajs/framework/utils');
const pkg = require('../dist/index.js');
const { NanoProviderService, RAW_PER_XNO, commitmentRepresentative } = pkg;

const PAY_TO = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
const NODE = 'https://node.example/rpc';
const HASH = 'B'.repeat(64);
const OTHER = 'C'.repeat(64);

function provider(dataDir, extra = {}) {
    return new NanoProviderService({}, { payTo: PAY_TO, nodeUrl: NODE, dataDir, ...extra });
}

// A stub node: blocks by hash; counts reads.
function node(blocks) {
    const reads = [];
    const fetchImpl = async (_url, init) => {
        const hash = JSON.parse(init.body).hash;
        reads.push(hash);
        const reply = blocks[hash] ?? { error: 'Block not found' };
        return { ok: true, status: 200, text: async () => JSON.stringify(reply) };
    };
    return { fetchImpl, reads };
}

function sendBlock(sessionId, raw, overrides = {}) {
    return {
        subtype: 'send',
        confirmed: 'true',
        amount: raw.toString(),
        contents: {
            type: 'state',
            link_as_account: PAY_TO,
            representative: commitmentRepresentative(sessionId, PAY_TO, raw),
        },
        ...overrides,
    };
}

// What Medusa's payment module stores as session.data after createPaymentSession:
// { ...client data, ...provider data } (payment-module.ts createPaymentSession).
async function initiate(p, sessionId, amount, currency, clientData = {}) {
    const out = await p.initiatePayment({ amount, currency_code: currency, data: { ...clientData, session_id: sessionId } });
    return { out, sessionData: { ...clientData, ...out.data } };
}

test('module export: a Medusa payment ModuleProvider whose service is an AbstractPaymentProvider', () => {
    const service = pkg.default.services[0];
    assert.equal(service, NanoProviderService);
    assert.equal(service.identifier, 'nano');
    assert.equal(pkg.default.module, 'payment');
    assert.ok(AbstractPaymentProvider.isPaymentProvider(provider(mkdtempSync(join(tmpdir(), 'mpn-')))));
});

test('validateOptions refuses a bad address, a clear-text remote node, no dataDir and a bad rate', () => {
    const dir = mkdtempSync(join(tmpdir(), 'mpn-'));
    const good = { payTo: PAY_TO, nodeUrl: NODE, dataDir: dir };
    NanoProviderService.validateOptions(good);
    for (const bad of [
        { ...good, payTo: PAY_TO.slice(0, -1) + 'q' },
        { ...good, nodeUrl: 'http://node.example:7076' },
        { ...good, dataDir: '' },
        { ...good, xnoPerUnit: { eur: '-1' } },
    ]) {
        assert.throws(() => NanoProviderService.validateOptions(bad), MedusaError, JSON.stringify(bad));
        assert.throws(() => new NanoProviderService({}, bad), MedusaError);
    }
});

test('initiatePayment: pay-to, raw amount derived from the Medusa amount, representative bound to the session', async () => {
    const p = provider(mkdtempSync(join(tmpdir(), 'mpn-')), { xnoPerUnit: { eur: '1.25' } });
    const { out } = await initiate(p, 'payses_01', '12.5', 'XNO');
    assert.equal(out.id, 'payses_01');
    assert.equal(out.status, 'pending');
    const raw = 125n * RAW_PER_XNO / 10n;
    assert.deepEqual(out.data.nano, {
        payTo: PAY_TO,
        amountRaw: raw.toString(),
        representative: commitmentRepresentative('payses_01', PAY_TO, raw),
        orderId: 'payses_01',
    });
    // A BigNumber-shaped amount (raw.value) and a plain number give the same raw.
    assert.equal((await p.initiatePayment({ amount: { raw: { value: '12.5' } }, currency_code: 'xno', data: { session_id: 'payses_01' } })).data.nano.amountRaw, raw.toString());
    assert.equal((await p.initiatePayment({ amount: 12.5, currency_code: 'xno', data: { session_id: 'payses_01' } })).data.nano.amountRaw, raw.toString());
    // A fixed rate for EUR: 4 EUR -> 5 XNO.
    assert.equal((await initiate(p, 'payses_02', 4, 'eur')).out.data.nano.amountRaw, (5n * RAW_PER_XNO).toString());
    await assert.rejects(initiate(p, 'payses_03', 4, 'usd'), MedusaError);
    await assert.rejects(p.initiatePayment({ amount: 1, currency_code: 'xno', data: {} }), MedusaError);
    await assert.rejects(p.initiatePayment({ amount: 1e-7, currency_code: 'xno', data: { session_id: 'payses_04' } }), RangeError);
});

test('webhook records a candidate only; authorize captures the matching block; nothing settles without the node', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mpn-'));
    const p = provider(dir);
    const { sessionData } = await initiate(p, 'payses_10', '0.05', 'xno');
    const raw = BigInt(sessionData.nano.amountRaw);
    const stub = node({ [HASH]: sendBlock('payses_10', raw) });
    p.fetchImpl = stub.fetchImpl;

    // Before any report: pending_authorization, no node read.
    assert.equal((await p.authorizePayment({ data: sessionData })).status, 'pending_authorization');
    assert.equal(stub.reads.length, 0);

    const hook = await p.getWebhookActionAndData({ data: { session_id: 'payses_10', block_hash: HASH.toLowerCase() }, rawData: '', headers: {} });
    assert.deepEqual(hook, { action: 'authorized', data: { session_id: 'payses_10', amount: 0 } });
    assert.equal(stub.reads.length, 0, 'the webhook itself reads nothing and settles nothing');

    const auth = await p.authorizePayment({ data: sessionData });
    assert.equal(auth.status, 'captured');
    assert.equal(auth.data.block_hash, HASH);
    // Medusa calls authorize again (idempotent); the session is settled from our claim store.
    assert.equal((await p.authorizePayment({ data: auth.data })).status, 'captured');
    assert.equal((await p.getPaymentStatus({ data: auth.data })).status, 'captured');
    assert.equal((await p.updatePayment({ data: auth.data, amount: '0.05', currency_code: 'xno' })).status, 'captured');
});

test('a block_hash the client put in session data proves nothing', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mpn-'));
    const p = provider(dir);
    // Medusa merges client data into the session: a forged block_hash survives initiate.
    const { sessionData } = await initiate(p, 'payses_20', '0.05', 'xno', { block_hash: HASH });
    assert.equal(sessionData.block_hash, HASH);
    p.fetchImpl = node({}).fetchImpl;
    assert.equal((await p.authorizePayment({ data: sessionData })).status, 'pending_authorization');
    assert.equal((await p.getPaymentStatus({ data: sessionData })).status, 'pending');
    // Client data cannot replace the provider's own nano fields either.
    const forged = await initiate(p, 'payses_21', '0.05', 'xno', { nano: { payTo: PAY_TO, amountRaw: '1' } });
    assert.equal(forged.sessionData.nano.amountRaw, (5n * RAW_PER_XNO / 100n).toString());
});

test('wrong amount, other session, unconfirmed and wrong destination never capture', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mpn-'));
    const p = provider(dir);
    const { sessionData } = await initiate(p, 'payses_30', '0.05', 'xno');
    const raw = BigInt(sessionData.nano.amountRaw);
    const blocks = {
        ['1'.repeat(64)]: sendBlock('payses_30', raw - 1n),
        ['2'.repeat(64)]: sendBlock('payses_31', raw),
        ['3'.repeat(64)]: sendBlock('payses_30', raw, { confirmed: 'false' }),
        ['4'.repeat(64)]: { ...sendBlock('payses_30', raw), contents: { ...sendBlock('payses_30', raw).contents, link_as_account: commitmentRepresentative('x', PAY_TO, 1n) } },
    };
    p.fetchImpl = node(blocks).fetchImpl;
    for (const hash of Object.keys(blocks)) {
        await p.getWebhookActionAndData({ data: { session_id: 'payses_30', block_hash: hash } });
    }
    assert.equal((await p.authorizePayment({ data: sessionData })).status, 'pending_authorization');
    // Once the unconfirmed one confirms, it captures.
    blocks['3'.repeat(64)] = sendBlock('payses_30', raw);
    p.fetchImpl = node(blocks).fetchImpl;
    const auth = await p.authorizePayment({ data: sessionData });
    assert.equal(auth.status, 'captured');
    assert.equal(auth.data.block_hash, '3'.repeat(64));
});

test('replay: a block that settled one session is refused for another, also after a restart', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'mpn-'));
    const first = provider(dir);
    const a = await initiate(first, 'payses_40', '1', 'xno');
    const raw = BigInt(a.sessionData.nano.amountRaw);
    // A block bound to session 40 ...
    const blocks = { [HASH]: sendBlock('payses_40', raw) };
    first.fetchImpl = node(blocks).fetchImpl;
    await first.getWebhookActionAndData({ data: { session_id: 'payses_40', block_hash: HASH } });
    assert.equal((await first.authorizePayment({ data: a.sessionData })).status, 'captured');

    // ... "restart": a new provider instance on the same dataDir. Session 41 has the same price and
    // reports the same hash. Make the node claim the block is ALSO bound to 41 (a hostile node or a
    // bug elsewhere) - the claim store still refuses it.
    const restarted = provider(dir);
    const b = await initiate(restarted, 'payses_41', '1', 'xno');
    restarted.fetchImpl = node({ [HASH]: sendBlock('payses_41', raw) }).fetchImpl;
    await restarted.getWebhookActionAndData({ data: { session_id: 'payses_41', block_hash: HASH } });
    assert.equal((await restarted.authorizePayment({ data: b.sessionData })).status, 'pending_authorization');
    // And session 40 still reads as settled after the restart.
    assert.equal((await restarted.getPaymentStatus({ data: { session_id: 'payses_40', block_hash: HASH } })).status, 'captured');
});

test('webhook: junk, a bad session id, and a full candidate list are not_supported', async () => {
    const p = provider(mkdtempSync(join(tmpdir(), 'mpn-')));
    for (const body of [{}, { session_id: 'payses_50' }, { session_id: '../x', block_hash: HASH }, { session_id: 'payses_50', block_hash: 'zz' }, null]) {
        assert.deepEqual(await p.getWebhookActionAndData({ data: body }), { action: 'not_supported' }, JSON.stringify(body));
    }
    for (let i = 0; i < 16; i++) {
        assert.equal((await p.getWebhookActionAndData({ data: { session_id: 'payses_51', block_hash: i.toString(16).padStart(64, '0') } })).action, 'authorized');
    }
    assert.deepEqual(await p.getWebhookActionAndData({ data: { session_id: 'payses_51', block_hash: OTHER } }), { action: 'not_supported' });
});

test('refunds are refused (no key); capture, cancel, delete and retrieve pass data through', async () => {
    const p = provider(mkdtempSync(join(tmpdir(), 'mpn-')));
    await assert.rejects(p.refundPayment({ data: {}, amount: 1 }), MedusaError);
    const data = { session_id: 'payses_60' };
    for (const m of ['capturePayment', 'cancelPayment', 'deletePayment', 'retrievePayment']) {
        assert.deepEqual(await p[m]({ data }), { data }, m);
    }
});
