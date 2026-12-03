/**
 * Saleor payment app for Nano (XNO): manifest, signature check and the three
 * synchronous payment webhooks. Node standard library only; no key, no seed,
 * no signing, no app token kept.
 *
 * Flow (Saleor "transactions" API):
 *   1. TRANSACTION_INITIALIZE_SESSION: the app derives the exact raw amount from
 *      Saleor's signed action amount, stores the payment request for this
 *      transaction id (first write wins) and answers CHARGE_ACTION_REQUIRED with
 *      `data.nano = { payTo, amountRaw, representative, transactionId }`.
 *   2. The customer's wallet sends exactly amountRaw to payTo, with the send
 *      block's representative set to `representative` (the xno-binding v1
 *      commitment to transaction id, payTo and amount).
 *   3. TRANSACTION_PROCESS_SESSION with `data: { blockHash }`: the app reads that
 *      block from the shop's node and answers CHARGE_SUCCESS (pspReference = the
 *      block hash) only for a confirmed send that matches the stored request.
 *      A block settles one transaction, and a transaction is charged once, both
 *      recorded in files under dataDir, so a restart forgets neither.
 */

import { createHash, createPublicKey, verify as verifySignature } from 'node:crypto';
import {
    closeSync,
    fsyncSync,
    linkSync,
    mkdirSync,
    openSync,
    readFileSync,
    unlinkSync,
    writeSync,
} from 'node:fs';
import { join } from 'node:path';

import {
    FileClaimStore,
    RAW_PER_XNO,
    checkNodeUrl,
    decimalToRaw,
    normalizeAccount,
    paymentRequest,
    settleOnce,
    xnoToRaw,
} from './nano-core.mjs';

export const DEFAULT_APP_ID = 'xno.nano.payments';
export const APP_VERSION = '0.1.0';
const MAX_JWKS_BYTES = 64 * 1024;
const JWKS_REFRESH_MS = 60_000;

export const EVENTS = {
    gateway: 'payment_gateway_initialize_session',
    initialize: 'transaction_initialize_session',
    process: 'transaction_process_session',
};

export const QUERIES = {
    gateway: 'subscription { event { ... on PaymentGatewayInitializeSession { __typename } } }',
    initialize:
        'subscription { event { ... on TransactionInitializeSession { action { amount currency actionType } transaction { id } } } }',
    process:
        'subscription { event { ... on TransactionProcessSession { action { amount currency actionType } transaction { id } data } } }',
};

const PATHS = {
    gateway: '/api/webhooks/gateway-initialize',
    initialize: '/api/webhooks/transaction-initialize',
    process: '/api/webhooks/transaction-process',
};

// ---------------------------------------------------------------- config

/** "usd=0.9,eur=1.1" (XNO per one unit of that currency) -> Map of lowercase code -> raw per unit. */
export function parseRates(text) {
    const rates = new Map();
    if (text === undefined || text === null || String(text).trim() === '') return rates;
    for (const part of String(text).split(',')) {
        const match = /^\s*([A-Za-z]{3})\s*=\s*([0-9.]+)\s*$/.exec(part);
        if (!match) throw new TypeError('NANO_XNO_PER_UNIT is a list like "usd=0.9,eur=1.1".');
        const code = match[1].toLowerCase();
        if (code === 'xno') throw new TypeError('XNO needs no rate: 1 XNO = 10^30 raw.');
        rates.set(code, xnoToRaw(match[2]));
    }
    return rates;
}

/** The Saleor API URL as Saleor sends it in Saleor-Api-Url, e.g. https://shop.example.com/graphql/ */
export function normalizeApiUrl(url) {
    let parsed;
    try {
        parsed = new URL(String(url));
    } catch {
        throw new TypeError('SALEOR_API_URL must be a URL such as https://shop.example.com/graphql/');
    }
    checkNodeUrl(parsed.origin + '/'); // https, or http on a loopback address
    if (parsed.search || parsed.hash) throw new TypeError('SALEOR_API_URL has no query or fragment.');
    return parsed.href.endsWith('/') ? parsed.href : parsed.href + '/';
}

export function loadConfig(env) {
    const saleorApiUrl = normalizeApiUrl(env.SALEOR_API_URL);
    const appUrl = String(env.APP_URL ?? '').replace(/\/+$/, '');
    if (!/^https?:\/\/[^/]+/.test(appUrl)) throw new TypeError('APP_URL is this app\'s public base URL.');
    if (!env.NANO_DATA_DIR) throw new TypeError('NANO_DATA_DIR is required (claims must survive a restart).');
    return {
        payTo: normalizeAccount(env.NANO_PAY_TO),
        nodeUrl: checkNodeUrl(env.NANO_NODE_URL),
        saleorApiUrl,
        jwksUrl: env.SALEOR_JWKS_URL
            ? checkNodeUrl(env.SALEOR_JWKS_URL)
            : new URL('/.well-known/jwks.json', saleorApiUrl).href,
        appUrl,
        appId: env.SALEOR_APP_ID || DEFAULT_APP_ID,
        dataDir: String(env.NANO_DATA_DIR),
        rawPerUnit: parseRates(env.NANO_XNO_PER_UNIT),
    };
}

// ---------------------------------------------------------------- amounts

/** Saleor's PositiveDecimal as a plain decimal string; refuses exponents and non-positive values. */
export function amountText(value) {
    const text = typeof value === 'number' && Number.isFinite(value) ? String(value) : value;
    if (typeof text !== 'string' || !/^\d+(?:\.\d+)?$/.test(text.trim())) {
        throw new TypeError('The action amount is not a plain decimal.');
    }
    return text.trim();
}

/** Raw for Saleor's action amount: XNO at 10^30 raw, another currency only at the configured rate. */
export function rawForAction(action, rawPerUnit) {
    if (action === null || typeof action !== 'object') throw new TypeError('No action in the payload.');
    const currency = String(action.currency ?? '').toLowerCase();
    const rate = currency === 'xno' ? RAW_PER_XNO : rawPerUnit.get(currency);
    if (rate === undefined) throw new RangeError('No XNO rate is configured for ' + currency.toUpperCase() + '.');
    return decimalToRaw(amountText(action.amount), rate);
}

// ---------------------------------------------------------------- signature

function decodeJson(segment) {
    return JSON.parse(Buffer.from(segment, 'base64url').toString('utf8'));
}

/**
 * Saleor signs every webhook body with a detached JWS (RFC 7797, b64 false,
 * RS256) in the Saleor-Signature header, verifiable with the keys Saleor
 * publishes at /.well-known/jwks.json. Only the configured JWKS URL is read,
 * never one taken from a request.
 */
export class JwksVerifier {
    constructor(jwksUrl, fetchImpl = globalThis.fetch, now = Date.now) {
        this.jwksUrl = jwksUrl;
        this.fetchImpl = fetchImpl;
        this.now = now;
        this.keys = new Map();
        this.fetchedAt = -Infinity;
    }
    async refresh() {
        this.fetchedAt = this.now();
        const response = await this.fetchImpl(this.jwksUrl, { signal: AbortSignal.timeout(10_000) });
        const text = await response.text();
        if (!response.ok || text.length > MAX_JWKS_BYTES) throw new Error('JWKS not read.');
        const keys = new Map();
        for (const jwk of JSON.parse(text).keys ?? []) {
            if (jwk && jwk.kty === 'RSA' && typeof jwk.kid === 'string') {
                keys.set(jwk.kid, createPublicKey({ key: { kty: 'RSA', n: jwk.n, e: jwk.e }, format: 'jwk' }));
            }
        }
        this.keys = keys;
    }
    async key(kid) {
        if (!this.keys.has(kid) && this.now() - this.fetchedAt >= JWKS_REFRESH_MS) await this.refresh();
        return this.keys.get(kid);
    }
    /** True only for a valid RS256 detached signature over exactly `rawBody`. */
    async verify(rawBody, signature) {
        if (typeof signature !== 'string') return false;
        const parts = signature.split('.');
        if (parts.length !== 3 || parts[1] !== '' || !parts[0] || !parts[2]) return false;
        let header;
        try {
            header = decodeJson(parts[0]);
        } catch {
            return false;
        }
        if (
            header === null ||
            header.alg !== 'RS256' ||
            header.b64 !== false ||
            !Array.isArray(header.crit) ||
            !header.crit.includes('b64') ||
            typeof header.kid !== 'string'
        ) {
            return false;
        }
        let key;
        try {
            key = await this.key(header.kid);
        } catch {
            return false;
        }
        if (!key) return false;
        const signingInput = Buffer.concat([Buffer.from(parts[0] + '.', 'ascii'), rawBody]);
        try {
            return verifySignature('sha256', signingInput, key, Buffer.from(parts[2], 'base64url'));
        } catch {
            return false;
        }
    }
}

// ---------------------------------------------------------------- stores

function transactionKey(transactionId) {
    if (typeof transactionId !== 'string' || transactionId.length === 0 || transactionId.length > 256) {
        throw new TypeError('No transaction id in the payload.');
    }
    return createHash('sha256').update(transactionId, 'utf8').digest('hex').toUpperCase();
}

/** The payment request of each transaction, one file each, written once (the first initialize wins). */
export class FileRequestStore {
    constructor(directory) {
        this.directory = directory;
        mkdirSync(directory, { recursive: true });
    }
    put(transactionId, request) {
        const path = join(this.directory, transactionKey(transactionId) + '.json');
        const tmp = path + '.' + process.pid + '.' + Math.random().toString(36).slice(2) + '.tmp';
        const fd = openSync(tmp, 'wx');
        try {
            writeSync(fd, JSON.stringify(request));
            fsyncSync(fd);
        } finally {
            closeSync(fd);
        }
        try {
            try {
                linkSync(tmp, path);
            } finally {
                unlinkSync(tmp);
            }
            return request;
        } catch (error) {
            if (error.code !== 'EEXIST') throw error;
            return JSON.parse(readFileSync(path, 'utf8'));
        }
    }
    get(transactionId) {
        try {
            return JSON.parse(readFileSync(join(this.directory, transactionKey(transactionId) + '.json'), 'utf8'));
        } catch (error) {
            if (error.code === 'ENOENT') return null;
            throw error;
        }
    }
}

// ---------------------------------------------------------------- app

export function manifest(config) {
    const webhook = (name, key) => ({
        name,
        syncEvents: [EVENTS[key].toUpperCase()],
        query: QUERIES[key],
        targetUrl: config.appUrl + PATHS[key],
        isActive: true,
    });
    return {
        id: config.appId,
        version: APP_VERSION,
        name: 'Nano (XNO)',
        about: 'Takes Nano (XNO) payments straight to the shop\'s own account; each payment is confirmed by reading one block from a node the shop chooses.',
        permissions: ['HANDLE_PAYMENTS'],
        appUrl: config.appUrl + '/',
        tokenTargetUrl: config.appUrl + '/api/register',
        homepageUrl: 'https://github.com/dhyabi2/vend/tree/saleor-app-nano',
        webhooks: [
            webhook('Nano gateway initialize', 'gateway'),
            webhook('Nano transaction initialize', 'initialize'),
            webhook('Nano transaction process', 'process'),
        ],
    };
}

function header(headers, name) {
    const value = headers[name.toLowerCase()];
    return Array.isArray(value) ? value[0] : value;
}

export function createApp(config, options = {}) {
    const fetchImpl = options.fetchImpl ?? globalThis.fetch;
    const verifier = options.verifier ?? new JwksVerifier(config.jwksUrl, fetchImpl);
    const requests = new FileRequestStore(join(config.dataDir, 'requests'));
    const claims = new FileClaimStore(join(config.dataDir, 'claims'));
    const charged = new FileClaimStore(join(config.dataDir, 'charged'));

    function nanoData(request) {
        return {
            nano: {
                network: 'nano:mainnet',
                payTo: request.payTo,
                amountRaw: request.amountRaw,
                representative: request.representative,
                transactionId: request.orderId,
            },
        };
    }

    function waiting(request, message) {
        return { result: 'CHARGE_ACTION_REQUIRED', amount: request.amount, data: nanoData(request), message };
    }

    async function initialize(event) {
        const action = event?.action ?? {};
        if (action.actionType !== 'CHARGE') {
            return { result: 'AUTHORIZATION_FAILURE', message: 'Nano payments are charged, not authorized.' };
        }
        let request;
        try {
            const transactionId = event?.transaction?.id;
            transactionKey(transactionId);
            const raw = rawForAction(action, config.rawPerUnit);
            const fresh = paymentRequest(transactionId, config.payTo, raw);
            request = requests.put(transactionId, {
                ...fresh,
                amount: amountText(action.amount),
                currency: String(action.currency).toUpperCase(),
            });
        } catch (error) {
            return { result: 'CHARGE_FAILURE', message: error.message };
        }
        return waiting(request, 'Send exactly amountRaw raw to payTo with representative set as given.');
    }

    async function processSession(event) {
        const transactionId = event?.transaction?.id;
        let key;
        let request;
        try {
            key = transactionKey(transactionId);
            request = requests.get(transactionId);
        } catch (error) {
            return { result: 'CHARGE_FAILURE', message: error.message };
        }
        if (!request) return { result: 'CHARGE_FAILURE', message: 'This transaction was not initialized by this app.' };
        const done = await charged.holderOf(key);
        if (done) return { result: 'CHARGE_SUCCESS', pspReference: done, amount: request.amount };
        const blockHash = event?.data?.blockHash;
        const outcome = await settleOnce({
            blockHash,
            orderId: request.orderId,
            payTo: request.payTo,
            priceRaw: BigInt(request.amountRaw),
            owner: transactionId,
            nodeUrl: config.nodeUrl,
            store: claims,
            fetchImpl,
        });
        if (outcome.status === 'settled') {
            const first = await charged.claim(key, outcome.blockHash);
            const message = first === outcome.blockHash
                ? 'Paid.'
                : 'Already charged by block ' + first + '; block ' + outcome.blockHash + ' was not charged.';
            return { result: 'CHARGE_SUCCESS', pspReference: first, amount: request.amount, message };
        }
        return waiting(request, outcome.status === 'pending'
            ? 'Not confirmed yet (' + outcome.reason + '); report the block again.'
            : 'Block refused: ' + outcome.reason + '.');
    }

    async function gateway() {
        return { data: { nano: { network: 'nano:mainnet', payTo: config.payTo } } };
    }

    const routes = {
        [PATHS.gateway]: [EVENTS.gateway, gateway],
        [PATHS.initialize]: [EVENTS.initialize, initialize],
        [PATHS.process]: [EVENTS.process, processSession],
    };

    /** One request in, one { status, body } out. `rawBody` is a Buffer of the exact bytes Saleor sent. */
    async function handle({ method, path, headers, rawBody }) {
        const url = new URL(path, 'http://app.invalid');
        if (method === 'GET' && url.pathname === '/api/manifest') return { status: 200, body: manifest(config) };
        if (method === 'GET' && url.pathname === '/') {
            return { status: 200, body: { app: 'Nano (XNO)', payTo: config.payTo } };
        }
        if (method !== 'POST') return { status: 404, body: { error: 'not found' } };
        const apiUrl = header(headers, 'saleor-api-url');
        let sameShop = false;
        try {
            sameShop = normalizeApiUrl(apiUrl) === config.saleorApiUrl;
        } catch {
            sameShop = false;
        }
        if (url.pathname === '/api/register') {
            // The app token is not needed (the app never calls Saleor back), so it is not kept.
            return sameShop ? { status: 200, body: { success: true } } : { status: 403, body: { error: 'unknown shop' } };
        }
        const route = routes[url.pathname];
        if (!route) return { status: 404, body: { error: 'not found' } };
        if (!sameShop) return { status: 403, body: { error: 'unknown shop' } };
        if (!(await verifier.verify(rawBody, header(headers, 'saleor-signature')))) {
            return { status: 401, body: { error: 'bad signature' } };
        }
        if (String(header(headers, 'saleor-event') ?? '').toLowerCase() !== route[0]) {
            return { status: 400, body: { error: 'wrong event' } };
        }
        let event;
        try {
            event = JSON.parse(rawBody.toString('utf8'));
        } catch {
            return { status: 400, body: { error: 'not JSON' } };
        }
        return { status: 200, body: await route[1](event) };
    }

    return { handle, manifest: () => manifest(config) };
}
