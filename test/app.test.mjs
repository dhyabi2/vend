// The Saleor app driven the way Saleor drives it: signed sync webhooks
// (detached RS256 JWS, b64 false, key from the shop's JWKS) with a stub node.
// No Saleor server runs here.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync, sign } from 'node:crypto';
import { existsSync, mkdtempSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { RAW_PER_XNO, commitmentRepresentative } from '../src/nano-core.mjs';
import { EVENTS, createApp, loadConfig, manifest } from '../src/saleor.mjs';
import { startServer } from '../src/server.mjs';

const PAY_TO = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
const NODE = 'https://node.example/rpc';
const API = 'https://shop.example/graphql/';
const JWKS = 'https://shop.example/.well-known/jwks.json';
const TX = 'VHJhbnNhY3Rpb25JdGVtOjE=';
const TX2 = 'VHJhbnNhY3Rpb25JdGVtOjI=';
const HASH = 'B'.repeat(64);
const OTHER = 'C'.repeat(64);

const shopKey = generateKeyPairSync('rsa', { modulusLength: 2048 });
const strangerKey = generateKeyPairSync('rsa', { modulusLength: 2048 });
const KID = 'shop-key-1';

function env(dataDir, extra = {}) {
    return {
        NANO_PAY_TO: PAY_TO,
        NANO_NODE_URL: NODE,
        SALEOR_API_URL: API,
        APP_URL: 'https://nano-app.example',
        NANO_DATA_DIR: dataDir,
        ...extra,
    };
}

// Stub network: the shop's JWKS and a node answering block_info from `blocks`.
function network(blocks = {}) {
    const calls = [];
    const fetchImpl = async (url, init = {}) => {
        calls.push(url);
        if (url === JWKS) {
            const jwk = shopKey.publicKey.export({ format: 'jwk' });
            return { ok: true, status: 200, text: async () => JSON.stringify({ keys: [{ ...jwk, kid: KID, use: 'sig', alg: 'RS256' }] }) };
        }
        if (url === NODE) {
            const reply = blocks[JSON.parse(init.body).hash] ?? { error: 'Block not found' };
            return { ok: true, status: 200, text: async () => JSON.stringify(reply) };
        }
        throw new Error('unexpected fetch ' + url);
    };
    return { fetchImpl, calls, blocks };
}

// What Saleor sends: PyJWT api_jws.encode(payload, alg RS256, headers {kid, crit: [b64]}, detached).
function saleorSignature(body, { key = shopKey.privateKey, header = {} } = {}) {
    const h = Buffer.from(JSON.stringify({ alg: 'RS256', b64: false, crit: ['b64'], kid: KID, typ: 'JWT', ...header })).toString('base64url');
    const sig = sign('sha256', Buffer.concat([Buffer.from(h + '.'), Buffer.from(body)]), key).toString('base64url');
    return h + '..' + sig;
}

function call(app, path, event, eventName, opts = {}) {
    const body = JSON.stringify(event);
    return app.handle({
        method: 'POST',
        path,
        rawBody: Buffer.from(opts.sentBody ?? body),
        headers: {
            'saleor-api-url': opts.apiUrl ?? API,
            'saleor-event': eventName,
            'saleor-signature': opts.signature ?? saleorSignature(body, opts),
        },
    });
}

const initialize = (app, tx, amount, currency = 'XNO', actionType = 'CHARGE') =>
    call(app, '/api/webhooks/transaction-initialize', { action: { amount, currency, actionType }, transaction: { id: tx } }, EVENTS.initialize);

const processSession = (app, tx, data, amount = 1.5, currency = 'XNO') =>
    call(app, '/api/webhooks/transaction-process', { action: { amount, currency, actionType: 'CHARGE' }, transaction: { id: tx }, data }, EVENTS.process);

function sendBlock(tx, raw, overrides = {}) {
    return {
        subtype: 'send',
        confirmed: 'true',
        amount: raw.toString(),
        contents: { type: 'state', link_as_account: PAY_TO, representative: commitmentRepresentative(tx, PAY_TO, raw) },
        ...overrides,
    };
}

function fresh(blocks, extraEnv) {
    const dir = mkdtempSync(join(tmpdir(), 'san-'));
    const net = network(blocks);
    const config = loadConfig(env(dir, extraEnv));
    return { dir, net, config, app: createApp(config, { fetchImpl: net.fetchImpl }) };
}

const RAW_1_5 = (RAW_PER_XNO * 3n) / 2n;

test('manifest: HANDLE_PAYMENTS, the three sync payment events, targets under APP_URL', () => {
    const { config } = fresh();
    const m = manifest(config);
    assert.equal(m.id, 'xno.nano.payments');
    assert.deepEqual(m.permissions, ['HANDLE_PAYMENTS']);
    assert.equal(m.tokenTargetUrl, 'https://nano-app.example/api/register');
    assert.deepEqual(
        m.webhooks.map((w) => w.syncEvents[0]),
        ['PAYMENT_GATEWAY_INITIALIZE_SESSION', 'TRANSACTION_INITIALIZE_SESSION', 'TRANSACTION_PROCESS_SESSION'],
    );
    assert.ok(m.webhooks.every((w) => w.targetUrl.startsWith('https://nano-app.example/api/webhooks/') && w.isActive));
    assert.match(m.webhooks[2].query, /TransactionProcessSession \{ action \{ amount currency actionType \} transaction \{ id \} data \}/);
});

test('config refuses a bad address, a clear-text remote node or shop, no data dir, a bad rate and a rate for XNO', () => {
    const dir = mkdtempSync(join(tmpdir(), 'san-'));
    loadConfig(env(dir, { NANO_XNO_PER_UNIT: 'usd=0.9, eur=1.25' }));
    for (const bad of [
        { NANO_PAY_TO: PAY_TO.slice(0, -1) + 'q' },
        { NANO_NODE_URL: 'http://node.example:7076' },
        { SALEOR_API_URL: 'http://shop.example/graphql/' },
        { NANO_DATA_DIR: '' },
        { NANO_XNO_PER_UNIT: 'usd=-1' },
        { NANO_XNO_PER_UNIT: 'xno=1' },
        { APP_URL: 'nano-app.example' },
    ]) {
        assert.throws(() => loadConfig(env(dir, bad)), undefined, JSON.stringify(bad));
    }
});

test('signature: only a detached RS256 JWS by the shop key over these exact bytes passes', async () => {
    const { app, net } = fresh();
    const event = { action: { amount: 1.5, currency: 'XNO', actionType: 'CHARGE' }, transaction: { id: TX } };
    const path = '/api/webhooks/transaction-initialize';
    assert.equal((await call(app, path, event, EVENTS.initialize)).status, 200);
    const body = JSON.stringify(event);
    // body changed after signing (amount lowered)
    const lowered = JSON.stringify({ ...event, action: { ...event.action, amount: 0.01 } });
    assert.equal((await call(app, path, event, EVENTS.initialize, { sentBody: lowered, signature: saleorSignature(body) })).status, 401);
    // signed by another key under the shop's kid
    assert.equal((await call(app, path, event, EVENTS.initialize, { key: strangerKey.privateKey })).status, 401);
    // not detached / b64 true / other algorithm / no signature
    assert.equal((await call(app, path, event, EVENTS.initialize, { header: { b64: true } })).status, 401);
    assert.equal((await call(app, path, event, EVENTS.initialize, { header: { alg: 'HS256' } })).status, 401);
    assert.equal((await call(app, path, event, EVENTS.initialize, { signature: '' })).status, 401);
    const good = saleorSignature(body);
    assert.equal((await call(app, path, event, EVENTS.initialize, { signature: good.slice(0, -40) })).status, 401);
    assert.equal((await call(app, path, event, EVENTS.initialize, { signature: good.replace('..', '.e30.') })).status, 401);
    // another shop: refused before any key is fetched from it
    assert.equal((await call(app, path, event, EVENTS.initialize, { apiUrl: 'https://evil.example/graphql/' })).status, 403);
    assert.ok(net.calls.every((u) => u === JWKS), net.calls.join(','));
    // the right signature on the wrong route
    assert.equal((await call(app, path, event, EVENTS.process)).status, 400);
});

test('register: answers the configured shop only and keeps no token', async () => {
    const { app, dir } = fresh();
    const ok = await app.handle({ method: 'POST', path: '/api/register', headers: { 'saleor-api-url': API }, rawBody: Buffer.from('{"auth_token":"t"}') });
    assert.equal(ok.status, 200);
    const other = await app.handle({ method: 'POST', path: '/api/register', headers: { 'saleor-api-url': 'https://evil.example/graphql/' }, rawBody: Buffer.from('{}') });
    assert.equal(other.status, 403);
    assert.deepEqual(readdirSync(dir).sort(), ['charged', 'claims', 'requests']);
    assert.deepEqual(readdirSync(join(dir, 'requests')), []);
});

test('initialize: raw derived from the signed amount, bound to the transaction; first request wins', async () => {
    const { app } = fresh(undefined, { NANO_XNO_PER_UNIT: 'usd=0.3' });
    const r = (await initialize(app, TX, 1.5)).body;
    assert.equal(r.result, 'CHARGE_ACTION_REQUIRED');
    assert.equal(r.amount, '1.5');
    assert.deepEqual(r.data.nano, {
        network: 'nano:mainnet',
        payTo: PAY_TO,
        amountRaw: RAW_1_5.toString(),
        representative: commitmentRepresentative(TX, PAY_TO, RAW_1_5),
        transactionId: TX,
    });
    // a repeat for the same transaction cannot change what is owed
    assert.equal((await initialize(app, TX, 0.01)).body.data.nano.amountRaw, RAW_1_5.toString());
    // USD at 0.3 XNO per dollar: 12.34 USD = 3.702 XNO
    const usd = (await initialize(app, TX2, '12.34', 'USD')).body;
    assert.equal(usd.data.nano.amountRaw, ((RAW_PER_XNO * 3702n) / 1000n).toString());
    assert.equal((await initialize(app, 'tx-eur', 5, 'EUR')).body.result, 'CHARGE_FAILURE');
    assert.equal((await initialize(app, 'tx-exp', 1e-7)).body.result, 'CHARGE_FAILURE');
    assert.equal((await initialize(app, 'tx-auth', 1, 'XNO', 'AUTHORIZATION')).body.result, 'AUTHORIZATION_FAILURE');
});

test('process: waits for a block, refuses a wrong one, charges a confirmed bound send once', async () => {
    const blocks = {};
    const { app, net } = fresh(blocks);
    await initialize(app, TX, 1.5);
    assert.equal((await processSession(app, 'never-initialized', { blockHash: HASH })).body.result, 'CHARGE_FAILURE');
    assert.equal((await processSession(app, TX, {})).body.result, 'CHARGE_ACTION_REQUIRED');
    blocks[HASH] = sendBlock(TX, RAW_1_5, { confirmed: 'false' });
    const pending = (await processSession(app, TX, { blockHash: HASH })).body;
    assert.equal(pending.result, 'CHARGE_ACTION_REQUIRED');
    assert.match(pending.message, /Not confirmed yet/);
    blocks[OTHER] = sendBlock(TX, RAW_1_5 - 1n);
    assert.match((await processSession(app, TX, { blockHash: OTHER })).body.message, /wrong_amount/);
    blocks[OTHER] = sendBlock(TX2, RAW_1_5); // made for another transaction
    assert.match((await processSession(app, TX, { blockHash: OTHER })).body.message, /not_bound/);
    blocks[HASH] = sendBlock(TX, RAW_1_5);
    const paid = (await processSession(app, TX, { blockHash: HASH.toLowerCase() })).body;
    assert.deepEqual([paid.result, paid.pspReference, paid.amount], ['CHARGE_SUCCESS', HASH, '1.5']);
    const reads = net.calls.filter((u) => u === NODE).length;
    const again = (await processSession(app, TX, { blockHash: HASH })).body;
    assert.deepEqual([again.result, again.pspReference], ['CHARGE_SUCCESS', HASH]);
    assert.equal(net.calls.filter((u) => u === NODE).length, reads, 'a charged transaction reads no node');
});

test('replay: after a restart a charged transaction stays charged once, and its block pays nothing else', async () => {
    const blocks = {};
    const first = fresh(blocks);
    await initialize(first.app, TX, 1.5);
    blocks[HASH] = sendBlock(TX, RAW_1_5);
    assert.equal((await processSession(first.app, TX, { blockHash: HASH })).body.result, 'CHARGE_SUCCESS');
    // restart: a new app on the same data dir
    const net = network(blocks);
    const app = createApp(first.config, { fetchImpl: net.fetchImpl });
    // a second matching block for the same transaction (customer paid twice) is not charged again
    blocks[OTHER] = sendBlock(TX, RAW_1_5);
    const twice = (await processSession(app, TX, { blockHash: OTHER })).body;
    assert.deepEqual([twice.result, twice.pspReference], ['CHARGE_SUCCESS', HASH]);
    // the paid block, reported for another transaction of the same amount, is refused
    await initialize(app, TX2, 1.5);
    const reuse = (await processSession(app, TX2, { blockHash: HASH })).body;
    assert.equal(reuse.result, 'CHARGE_ACTION_REQUIRED');
    assert.ok(existsSync(join(first.dir, 'claims', HASH)));
});

test('race: two app processes, two matching blocks for one transaction, one charge', async () => {
    const blocks = {};
    const a = fresh(blocks);
    const b = createApp(a.config, { fetchImpl: network(blocks).fetchImpl });
    await initialize(a.app, TX, 1.5);
    blocks[HASH] = sendBlock(TX, RAW_1_5);
    blocks[OTHER] = sendBlock(TX, RAW_1_5);
    const [x, y] = await Promise.all([
        processSession(a.app, TX, { blockHash: HASH }),
        processSession(b, TX, { blockHash: OTHER }),
    ]);
    assert.equal(x.body.result, 'CHARGE_SUCCESS');
    assert.equal(y.body.result, 'CHARGE_SUCCESS');
    assert.equal(x.body.pspReference, y.body.pspReference, 'both answers name the one charged block');
    assert.deepEqual(readdirSync(join(a.dir, 'charged')).filter((n) => !n.endsWith('.tmp')).length, 1);
});

test('server: a signed initialize over real HTTP, body read byte for byte', async () => {
    const { config, net } = fresh();
    const server = startServer(config, { fetchImpl: net.fetchImpl });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    try {
        const base = 'http://127.0.0.1:' + server.address().port;
        const body = JSON.stringify({ action: { amount: 2, currency: 'XNO', actionType: 'CHARGE' }, transaction: { id: TX } });
        const res = await fetch(base + '/api/webhooks/transaction-initialize', {
            method: 'POST',
            headers: { 'content-type': 'application/json', 'saleor-api-url': API, 'saleor-event': EVENTS.initialize, 'saleor-signature': saleorSignature(body) },
            body,
        });
        assert.equal(res.status, 200);
        assert.equal((await res.json()).data.nano.amountRaw, (2n * RAW_PER_XNO).toString());
        const m = await (await fetch(base + '/api/manifest')).json();
        assert.equal(m.permissions[0], 'HANDLE_PAYMENTS');
    } finally {
        server.close();
    }
});
