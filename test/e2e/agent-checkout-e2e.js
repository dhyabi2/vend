/*
 * FRONTIER 135 (b): an agent completes a checkout by itself and pays it in Nano.
 *
 * A real Vendure 3.8.2 server (@vendure/testing, sql.js) with this plugin, a stub Nano node on 127.0.0.1, and
 * the buyer agent `shop_checkout.py` (dhyabi2/swarm-decisions claude/tools/nano_fetch, Python standard
 * library) run as a separate process that knows only the shop URL: it adds the item, sets customer, address
 * and shipping, moves to ArrangingPayment, reads metadata.public.nano, re-derives the binding representative,
 * calls the key-free stub signer (test/e2e/stub_signer.py) and posts the hash to /nano/confirm until Settled.
 *
 * Needs what nano-e2e.js needs, plus python3 and NANO_SHOP_CHECKOUT=<path to shop_checkout.py>. Run with:
 *   NANO_SHOP_CHECKOUT=/path/to/shop_checkout.py node test/e2e/agent-checkout-e2e.js
 */
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawn } = require('node:child_process');

const { mergeConfig, LanguageCode, DefaultLogger, LogLevel } = require('@vendure/core');
const { createTestEnvironment, registerInitializer, SqljsInitializer, testConfig } = require('@vendure/testing');
const { parse } = require('graphql');
const { NanoPaymentPlugin } = require('../../dist');

const AGENT = process.env.NANO_SHOP_CHECKOUT;
if (!AGENT || !fs.existsSync(AGENT)) {
    console.error('set NANO_SHOP_CHECKOUT to the path of shop_checkout.py');
    process.exit(2);
}
const PAY_TO = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
const OTHER = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
const NODE_PORT = 47077;
const PORT = 3092;
const SHOP = 'http://127.0.0.1:' + PORT;
const CHANNEL = 'e2e-default-channel';
const RAW_PER_XNO = 10n ** 30n;
const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'vendure-nano-agent-'));
registerInitializer('sqljs', new SqljsInitializer(dataDir));

// ---------------------------------------------------------------- stub node
const blocks = new Map();
const published = [];
let nodeReads = 0;
const node = http.createServer((req, res) => {
    let body = '';
    req.on('data', d => (body += d));
    req.on('end', () => {
        const msg = JSON.parse(body);
        res.setHeader('content-type', 'application/json');
        if (msg.action === 'test_publish') {
            // the stub signer's "publish": test-only, never part of a real node's API
            published.push(msg);
            blocks.set(msg.hash, msg.block);
            return res.end('{}');
        }
        nodeReads++;
        assert.equal(msg.action, 'block_info');
        res.end(JSON.stringify(blocks.get(msg.hash) || { error: 'Block not found' }));
    });
});

// ---------------------------------------------------------------- fixtures
const initialData = {
    defaultLanguage: LanguageCode.en,
    defaultZone: 'Europe',
    taxRates: [{ name: 'Zero', percentage: 0 }],
    shippingMethods: [{ name: 'Collect', price: 0 }],
    paymentMethods: [
        {
            name: 'Nano',
            handler: {
                code: 'nano',
                arguments: [
                    { name: 'account', value: PAY_TO },
                    { name: 'nodeUrl', value: 'http://127.0.0.1:' + NODE_PORT },
                    { name: 'currencyCode', value: 'USD' },
                    { name: 'xnoPerMinorUnit', value: '0.01' },
                ],
            },
        },
    ],
    countries: [{ name: 'Netherlands', code: 'NL', zone: 'Europe' }],
    collections: [],
};
const csvPath = path.join(dataDir, 'products.csv');
fs.writeFileSync(
    csvPath,
    'name,slug,description,assets,facets,optionGroups,optionValues,sku,price,taxCategory,stockOnHand,trackInventory,variantAssets,variantFacets\n' +
        'Sticker,sticker,A sticker,,,,,STK-1,1.25,standard,100,false,,\n',
);
const ADMIN_ORDER = parse(`query($code: String!) { orders(options: { filter: { code: { eq: $code } } }) { items { code state totalWithTax payments { state metadata } } } }`);

// ---------------------------------------------------------------- the agent
function agent(args, env = {}) {
    return new Promise((resolve, reject) => {
        const p = spawn('python3', [AGENT, ...args], {
            env: {
                PATH: process.env.PATH,
                PYTHONPATH: __dirname,
                STUB_NODE_URL: 'http://127.0.0.1:' + NODE_PORT,
                ...env,
            },
        });
        let out = '';
        let err = '';
        p.stdout.on('data', d => (out += d));
        p.stderr.on('data', d => (err += d));
        p.on('error', reject);
        p.on('close', code => {
            let result = null;
            try { result = JSON.parse(out.trim().split('\n').pop()); } catch (e) { /* asserted below */ }
            resolve({ code, result, out, err });
        });
    });
}
const journal = name => path.join(dataDir, name + '.jsonl');
const base = (j, extra = []) => [
    '--shop', SHOP, '--channel-token', CHANNEL, '--variant', 'T_1:2', '--email', 'agent@example.com',
    '--street', '1 Main', '--country', 'NL', '--signer', 'stub_signer.sign', '--journal', j,
    '--interval', '0.2', ...extra,
];
const CAP_3_XNO = (3n * RAW_PER_XNO).toString();

async function adminOrder(env, code) {
    const seen = await env.adminClient.query(ADMIN_ORDER, { code });
    return seen.orders.items[0];
}

async function main() {
    await new Promise(r => node.listen(NODE_PORT, '127.0.0.1', r));
    const config = mergeConfig(testConfig, {
        apiOptions: { port: PORT },
        plugins: [NanoPaymentPlugin],
        logger: new DefaultLogger({ level: LogLevel.Error }),
    });
    const env = createTestEnvironment(config);
    await env.server.init({ initialData, productsCsvPath: csvPath, customerCount: 1 });
    await env.adminClient.asSuperAdmin();
    let checks = 0;
    const ok = label => { checks++; console.log('ok ' + checks + ' - ' + label); };

    // 1. The whole checkout by the agent alone: settled, order PaymentSettled, one publish bound to the order.
    const j1 = journal('j1');
    let r = await agent(base(j1, ['--cap-raw', CAP_3_XNO, '--pay-to', PAY_TO]));
    assert.equal(r.code, 0, r.out + r.err);
    assert.equal(r.result.status, 'settled', r.out);
    const code1 = r.result.offer.code;
    let o = await adminOrder(env, code1);
    assert.equal(o.state, 'PaymentSettled', JSON.stringify(o));
    assert.equal(o.totalWithTax, 250);
    const pub = o.payments[0].metadata.public.nano;
    assert.equal(published.length, 1);
    assert.equal(published[0].order.amount_raw, ((250n * RAW_PER_XNO) / 100n).toString(), 'derived: 2.50 XNO');
    assert.equal(published[0].order.amount_raw, pub.amountRaw);
    assert.equal(published[0].order.payTo, PAY_TO);
    assert.equal(published[0].order.representative, pub.representative, 'the agent used the plugin\'s binding');
    assert.equal(published[0].order.orderId, code1);
    assert.equal(r.result.blockHash, published[0].hash);
    const lines = fs.readFileSync(j1, 'utf8').trim().split('\n').map(l => JSON.parse(l));
    assert.deepEqual(lines.map(l => l.state), ['intent', 'paid']);
    ok('agent alone: cart -> ArrangingPayment -> Nano offer -> bound send -> /nano/confirm -> PaymentSettled (' + code1 + ')');

    // 2. Unconfirmed on the node: the agent posts again until the shop settles (first answers Authorized).
    const readsBefore = nodeReads;
    const pending = agent(base(journal('j2'), ['--cap-raw', CAP_3_XNO, '--tries', '30']), { STUB_PUBLISH_CONFIRMED: 'false' });
    while (published.length < 2) await new Promise(s => setTimeout(s, 50));
    while (nodeReads < readsBefore + 2) await new Promise(s => setTimeout(s, 50));
    blocks.get(published[1].hash).confirmed = 'true';
    r = await pending;
    assert.equal(r.code, 0, r.out + r.err);
    assert.equal(r.result.status, 'settled');
    assert.equal(published.length, 2, 'one publish for the order, however many confirm posts');
    assert.equal((await adminOrder(env, r.result.offer.code)).state, 'PaymentSettled');
    ok('unconfirmed send -> agent waits and re-posts -> Settled after the node confirms; still one publish');

    // 3. A crash after the publish: --tries 1 leaves it paid_pending (exit 5); --confirm settles it without the signer.
    const j3 = journal('j3');
    r = await agent(base(j3, ['--cap-raw', CAP_3_XNO, '--tries', '1']), { STUB_PUBLISH_CONFIRMED: 'false' });
    assert.equal(r.code, 5, r.out + r.err);
    assert.equal(r.result.status, 'paid_pending');
    const code3 = r.result.offer.code;
    assert.equal((await adminOrder(env, code3)).state, 'PaymentAuthorized');
    blocks.get(published[2].hash).confirmed = 'true';
    r = await agent(['--shop', SHOP, '--channel-token', CHANNEL, '--journal', j3, '--confirm', code3, '--interval', '0.2']);
    assert.equal(r.code, 0, r.out + r.err);
    assert.equal(r.result.status, 'settled');
    assert.equal(published.length, 3, '--confirm never calls the signer');
    assert.equal((await adminOrder(env, code3)).state, 'PaymentSettled');
    ok('paid but unsettled (exit 5) -> --confirm ' + code3 + ' from the journal -> Settled, no second publish');

    // 4. Guards before the signer: over the cap, a pinned payTo the shop does not use, a spent budget.
    r = await agent(base(journal('j4'), ['--cap-raw', ((250n * RAW_PER_XNO) / 100n - 1n).toString()]));
    assert.equal(r.code, 3);
    assert.equal(r.result.error, 'over_cap');
    r = await agent(base(journal('j5'), ['--cap-raw', CAP_3_XNO, '--pay-to', OTHER]));
    assert.equal(r.code, 3);
    assert.equal(r.result.error, 'wrong_pay_to');
    r = await agent(base(j1, ['--cap-raw', CAP_3_XNO, '--budget-raw', CAP_3_XNO]));
    assert.equal(r.code, 3);
    assert.equal(r.result.error, 'over_budget', '2.5 XNO already in j1, 2.5 more > 3');
    assert.equal(published.length, 3, 'no publish on any refusal');
    ok('over cap / payTo not the pinned account / journal budget spent -> exit 3, signer never called');

    // 5. Not configured: no signer, no journal -> the agent stops at the offer.
    r = await agent(['--shop', SHOP, '--channel-token', CHANNEL, '--variant', 'T_1:1', '--email', 'x@example.com',
        '--street', '1 Main', '--country', 'NL', '--cap-raw', CAP_3_XNO]);
    assert.equal(r.code, 3);
    assert.equal(r.result.error, 'not_configured');
    assert.equal(r.result.offer.amount_raw, ((125n * RAW_PER_XNO) / 100n).toString());
    assert.equal((await adminOrder(env, r.result.offer.code)).state, 'PaymentAuthorized');
    assert.equal(published.length, 3);
    ok('no --signer/--journal -> offer printed (1.25 XNO), nothing paid, order left PaymentAuthorized');

    await env.server.destroy();
    node.close();
    console.log('# agent checkout e2e checks ' + checks + ' passed, publishes ' + published.length + ', node reads ' + nodeReads);
}

main().catch(error => {
    console.error(error);
    process.exit(1);
});
