/*
 * End-to-end check against a real Vendure server (@vendure/testing, sql.js)
 * and a stub Nano node on 127.0.0.1. Needs `npm install` of the devDependencies
 * plus `@vendure/testing sql.js`, then `npm run build`. Run with:
 *   node test/e2e/nano-e2e.js
 */
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const { mergeConfig, LanguageCode, DefaultLogger, LogLevel } = require('@vendure/core');
const { createTestEnvironment, registerInitializer, SqljsInitializer, testConfig } = require('@vendure/testing');
const { parse } = require('graphql');
const { NanoPaymentPlugin } = require('../../dist');

const PAY_TO = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
const NODE_PORT = 47076;
const PORT = 3091;
const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'vendure-nano-e2e-'));
registerInitializer('sqljs', new SqljsInitializer(dataDir));

// ---------------------------------------------------------------- stub node
const blocks = new Map();
let nodeReads = 0;
const node = http.createServer((req, res) => {
    let body = '';
    req.on('data', d => (body += d));
    req.on('end', () => {
        nodeReads++;
        const { action, hash } = JSON.parse(body);
        assert.equal(action, 'block_info');
        res.setHeader('content-type', 'application/json');
        res.end(JSON.stringify(blocks.get(hash) || { error: 'Block not found' }));
    });
});
function sendBlock(hash, request, overrides = {}) {
    blocks.set(hash, {
        subtype: 'send',
        confirmed: 'true',
        amount: request.amountRaw,
        contents: { type: 'state', link_as_account: request.payTo, representative: request.representative },
        ...overrides,
    });
}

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
        // Same handler under a method whose own code is not "nano" (an admin may name it anything).
        {
            name: 'Pay with XNO',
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

// ---------------------------------------------------------------- shop flow
const ADD = parse(`mutation($id: ID!) { addItemToOrder(productVariantId: $id, quantity: 2) { ... on Order { code totalWithTax currencyCode } ... on ErrorResult { message } } }`);
const ADDR = parse(`mutation { setOrderShippingAddress(input: { streetLine1: "1 Main", countryCode: "NL" }) { ... on Order { code } ... on ErrorResult { message } } }`);
const METHODS = parse(`query { eligibleShippingMethods { id } }`);
const SHIP = parse(`mutation($id: [ID!]!) { setOrderShippingMethod(shippingMethodId: $id) { ... on Order { code } ... on ErrorResult { message } } }`);
const CUSTOMER = parse(`mutation($e: String!) { setCustomerForOrder(input: { emailAddress: $e, firstName: "A", lastName: "B" }) { ... on Order { code } ... on ErrorResult { message } } }`);
const ARRANGE = parse(`mutation { transitionOrderToState(state: "ArrangingPayment") { ... on Order { state } ... on OrderStateTransitionError { message transitionError } } }`);
const PAY = parse(`mutation($m: String!) { addPaymentToOrder(input: { method: $m, metadata: {} }) { ... on Order { code state totalWithTax payments { id state metadata } } ... on ErrorResult { errorCode message } } }`);
const ADMIN_ORDER = parse(`query($code: String!) { orders(options: { filter: { code: { eq: $code } } }) { items { state payments { state } } } }`);

async function placeOrder(shopClient, email, method = 'nano') {
    await shopClient.asAnonymousUser();
    const added = await shopClient.query(ADD, { id: 'T_1' });
    assert.ok(added.addItemToOrder.code, JSON.stringify(added));
    await shopClient.query(CUSTOMER, { e: email });
    await shopClient.query(ADDR);
    const { eligibleShippingMethods } = await shopClient.query(METHODS);
    await shopClient.query(SHIP, { id: [eligibleShippingMethods[0].id] });
    const arranged = await shopClient.query(ARRANGE);
    assert.equal(arranged.transitionOrderToState.state, 'ArrangingPayment', JSON.stringify(arranged));
    const paid = await shopClient.query(PAY, { m: method });
    const order = paid.addPaymentToOrder;
    assert.equal(order.state, 'PaymentAuthorized', JSON.stringify(paid));
    return order;
}

async function confirm(orderCode, blockHash) {
    const res = await fetch('http://localhost:' + PORT + '/nano/confirm', {
        method: 'POST',
        headers: { 'content-type': 'application/json', 'vendure-token': 'e2e-default-channel' },
        body: JSON.stringify({ orderCode, blockHash }),
    });
    assert.equal(res.status, 200, await res.clone().text());
    return res.json();
}

async function main() {
    await new Promise(r => node.listen(NODE_PORT, '127.0.0.1', r));
    const config = mergeConfig(testConfig, {
        apiOptions: { port: PORT },
        plugins: [NanoPaymentPlugin],
        logger: new DefaultLogger({ level: LogLevel.Error }),
    });
    let env = createTestEnvironment(config);
    await env.server.init({ initialData, productsCsvPath: csvPath, customerCount: 1 });
    let checks = 0;
    const ok = (label) => { checks++; console.log('ok ' + checks + ' - ' + label); };

    // 1. createPayment: Authorized, public metadata derives raw from the order total (2 x 1.25 = 250 minor units).
    const a = await placeOrder(env.shopClient, 'a@example.com');
    const pubA = a.payments[0].metadata.public.nano;
    assert.equal(a.totalWithTax, 250);
    assert.equal(pubA.amountRaw, (250n * 10n ** 28n).toString());
    assert.equal(pubA.payTo, PAY_TO);
    assert.equal(pubA.orderId, a.code);
    assert.equal(a.payments[0].metadata.nano, undefined, 'private snapshot must not reach the Shop API');
    ok('addPaymentToOrder -> Authorized; 2.50 XNO = 2.5e30 raw, derived; snapshot private');

    // 2. Unknown block: pending, payment stays Authorized, nothing claimed.
    const H1 = '1'.repeat(64).toUpperCase();
    let r = await confirm(a.code, H1);
    assert.equal(r.state, 'Authorized', JSON.stringify(r));
    ok('unknown block -> stays Authorized (' + r.reason + ')');

    // 3. Underpaid block: refused, stays Authorized.
    sendBlock(H1, pubA, { amount: (BigInt(pubA.amountRaw) - 1n).toString() });
    r = await confirm(a.code, H1);
    assert.equal(r.state, 'Authorized');
    assert.match(r.reason, /wrong_amount/);
    ok('underpaid block -> refused, stays Authorized');

    // 4. Unconfirmed, then confirmed exact block: settles, order PaymentSettled.
    const H2 = '2'.repeat(64);
    sendBlock(H2, pubA, { confirmed: 'false' });
    r = await confirm(a.code, H2);
    assert.equal(r.state, 'Authorized');
    sendBlock(H2, pubA);
    r = await confirm(a.code, H2);
    assert.equal(r.state, 'Settled', JSON.stringify(r));
    await env.adminClient.asSuperAdmin();
    const seen = await env.adminClient.query(ADMIN_ORDER, { code: a.code });
    assert.equal(seen.orders.items[0].state, 'PaymentSettled', JSON.stringify(seen));
    ok('unconfirmed -> waits; confirmed exact bound block -> payment Settled, order PaymentSettled');

    // 5. Same block for a second order: not bound to it (representative differs).
    const b = await placeOrder(env.shopClient, 'b@example.com');
    const pubB = b.payments[0].metadata.public.nano;
    assert.notEqual(pubB.representative, pubA.representative);
    r = await confirm(b.code, H2);
    assert.equal(r.state, 'Authorized');
    assert.match(r.reason, /not_bound/);
    ok("order A's block refused for order B (not bound)");

    // 6. Replay through the claim table: a block bound to B that is already claimed by another payment.
    //    Force it by claiming B's block for a foreign owner straight in the table, as a second server would.
    const H3 = '3'.repeat(64);
    sendBlock(H3, pubB);
    const { TransactionalConnection } = require('@vendure/core');
    const { NanoBlockClaim } = require('../../dist');
    const conn = env.server.app.get(TransactionalConnection);
    await conn.rawConnection.getRepository(NanoBlockClaim).insert({ blockHash: H3, owner: 'payment:other-server' });
    r = await confirm(b.code, H3);
    assert.equal(r.state, 'Authorized');
    assert.match(r.reason, /replay/);
    ok('block already in nano_block_claim for another payment -> replay, stays Authorized');

    // 7. Restart the server on the same database: the claim survives, a settled order stays settled.
    // sql.js keeps the database in memory: export its bytes, stop the server, boot a new one on those bytes.
    const bytes = conn.rawConnection.driver.export();
    await env.server.destroy();
    const restarted = mergeConfig(config, {});
    restarted.dbConnectionOptions = { ...config.dbConnectionOptions, database: bytes, location: undefined, autoSave: false, synchronize: false };
    env = createTestEnvironment(restarted);
    await env.server.bootstrap();
    const conn2 = env.server.app.get(TransactionalConnection);
    const rows = await conn2.rawConnection.getRepository(NanoBlockClaim).find({ order: { blockHash: 'ASC' } });
    assert.ok(rows.some(row => row.blockHash === H2), JSON.stringify(rows));
    assert.ok(rows.some(row => row.blockHash === H3 && row.owner === 'payment:other-server'));
    r = await confirm(b.code, H3);
    assert.match(r.reason, /replay/);
    r = await confirm(a.code, H2);
    assert.equal(r.state, 'refused', 'a settled order has no Authorized nano payment left');
    ok('after restart: claims still there, replay still refused (' + rows.length + ' rows)');

    // 8. Junk input never reaches the node.
    const before = nodeReads;
    r = await confirm(b.code, 'not-a-hash');
    assert.equal(r.state, 'refused');
    r = await confirm(42, H3);
    assert.equal(r.state, 'refused');
    assert.equal(nodeReads, before);
    ok('malformed hash / order code -> refused with no node read');

    // 9. A method coded "pay-with-xno" running the nano handler: Payment.method is "pay-with-xno", confirm still settles.
    const c = await placeOrder(env.shopClient, 'c@example.com', 'pay-with-xno');
    const pubC = c.payments[0].metadata.public.nano;
    const H4 = '4'.repeat(64);
    sendBlock(H4, pubC);
    r = await confirm(c.code, H4);
    assert.equal(r.state, 'Settled', JSON.stringify(r));
    await env.adminClient.asSuperAdmin();
    const seenC = await env.adminClient.query(ADMIN_ORDER, { code: c.code });
    assert.equal(seenC.orders.items[0].state, 'PaymentSettled', JSON.stringify(seenC));
    ok('payment method coded pay-with-xno with the nano handler -> confirm settles it');

    await env.server.destroy();
    node.close();
    console.log('# e2e checks ' + checks + ' passed, node reads ' + nodeReads);
}

main().catch(error => {
    console.error(error);
    process.exit(1);
});
