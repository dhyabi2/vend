"use strict";
Object.defineProperty(exports, "__esModule", { value: true });
exports.NanoProviderService = void 0;
exports.amountText = amountText;
const node_path_1 = require("node:path");
const utils_1 = require("@medusajs/framework/utils");
const nano_core_1 = require("./nano-core");
/** Medusa sends a BigNumberInput: a number, a decimal string, or a BigNumber object carrying `raw.value`. */
function amountText(amount) {
    if (typeof amount === 'string')
        return amount.trim();
    if (typeof amount === 'number') {
        const text = String(amount);
        if (!Number.isFinite(amount) || /e/i.test(text))
            throw new RangeError('The amount is not a plain decimal.');
        return text;
    }
    if (amount !== null && typeof amount === 'object') {
        const raw = amount.raw;
        if (raw && (typeof raw.value === 'string' || typeof raw.value === 'number'))
            return amountText(raw.value);
    }
    throw new TypeError('Unreadable amount.');
}
class NanoProviderService extends utils_1.AbstractPaymentProvider {
    static identifier = 'nano';
    payTo;
    nodeUrl;
    rates;
    claims;
    candidates;
    /** For tests: replaces global fetch for the one node read. */
    fetchImpl;
    static validateOptions(options) {
        try {
            (0, nano_core_1.normalizeAccount)(options.payTo);
            (0, nano_core_1.checkNodeUrl)(options.nodeUrl);
            if (typeof options.dataDir !== 'string' || options.dataDir.length === 0) {
                throw new TypeError('dataDir is required: claimed block hashes must survive a restart.');
            }
            const rates = options.xnoPerUnit ?? {};
            if (rates === null || typeof rates !== 'object')
                throw new TypeError('xnoPerUnit must be an object.');
            for (const value of Object.values(rates))
                (0, nano_core_1.xnoToRaw)(String(value));
        }
        catch (error) {
            throw new utils_1.MedusaError(utils_1.MedusaError.Types.INVALID_DATA, 'Nano payment provider: ' + error.message);
        }
    }
    constructor(container, options) {
        super(container, options);
        NanoProviderService.validateOptions(options);
        this.payTo = (0, nano_core_1.normalizeAccount)(options.payTo);
        this.nodeUrl = (0, nano_core_1.checkNodeUrl)(options.nodeUrl);
        this.rates = new Map([['xno', nano_core_1.RAW_PER_XNO]]);
        for (const [code, xno] of Object.entries(options.xnoPerUnit ?? {})) {
            this.rates.set(code.toLowerCase(), (0, nano_core_1.xnoToRaw)(String(xno)));
        }
        this.claims = new nano_core_1.FileClaimStore((0, node_path_1.join)(options.dataDir, 'claims'));
        this.candidates = new nano_core_1.FileCandidateStore((0, node_path_1.join)(options.dataDir, 'candidates'));
    }
    priceRaw(amount, currencyCode) {
        const rate = this.rates.get(String(currencyCode).toLowerCase());
        if (rate === undefined) {
            throw new utils_1.MedusaError(utils_1.MedusaError.Types.NOT_ALLOWED, 'Nano payment provider: no xnoPerUnit for currency ' + currencyCode + '.');
        }
        return (0, nano_core_1.decimalToRaw)(amountText(amount), rate);
    }
    request(sessionId, amount, currencyCode) {
        if (typeof sessionId !== 'string' || sessionId.length === 0) {
            throw new utils_1.MedusaError(utils_1.MedusaError.Types.INVALID_DATA, 'Nano payment provider: no session id.');
        }
        return { session_id: sessionId, nano: (0, nano_core_1.paymentRequest)(sessionId, this.payTo, this.priceRaw(amount, currencyCode)) };
    }
    async initiatePayment(input) {
        const data = this.request(input.data?.session_id, input.amount, input.currency_code);
        return { id: data.session_id, data, status: utils_1.PaymentSessionStatus.PENDING };
    }
    /**
     * True only when our own claim store says this session settled `block_hash`.
     * Medusa merges a client's `data` into the session at initiate, so a
     * `block_hash` field on its own proves nothing.
     */
    async settled(data) {
        if (typeof data.block_hash !== 'string' || typeof data.session_id !== 'string')
            return false;
        return (await this.claims.holderOf(data.block_hash)) === data.session_id;
    }
    async updatePayment(input) {
        const current = (input.data ?? {});
        if (await this.settled(current))
            return { data: input.data, status: utils_1.PaymentSessionStatus.CAPTURED };
        return { data: this.request(current.session_id, input.amount, input.currency_code) };
    }
    /**
     * Read every block hash reported for this session from the node and settle
     * the first one that is a confirmed send of exactly the session's raw amount
     * to the shop, bound to this session. The amount and destination come from
     * the session data Medusa stored at initiate, never from the report.
     */
    async authorizePayment(input) {
        const data = (input.data ?? {});
        if (await this.settled(data))
            return { data: input.data, status: utils_1.PaymentSessionStatus.CAPTURED };
        const nano = data.nano;
        if (!data.session_id || !nano || nano.orderId !== data.session_id || nano.payTo !== this.payTo) {
            return { data: input.data, status: utils_1.PaymentSessionStatus.ERROR };
        }
        for (const hash of this.candidates.list(data.session_id)) {
            const outcome = await (0, nano_core_1.settleOnce)({
                blockHash: hash,
                orderId: data.session_id,
                payTo: this.payTo,
                priceRaw: BigInt(nano.amountRaw),
                owner: data.session_id,
                nodeUrl: this.nodeUrl,
                store: this.claims,
                fetchImpl: this.fetchImpl,
            });
            if (outcome.status === 'settled') {
                return { data: { ...data, block_hash: outcome.blockHash }, status: utils_1.PaymentSessionStatus.CAPTURED };
            }
        }
        return { data: input.data, status: utils_1.PaymentSessionStatus.PENDING_AUTHORIZATION };
    }
    async capturePayment(input) {
        return { data: input.data };
    }
    async cancelPayment(input) {
        return { data: input.data };
    }
    async deletePayment(input) {
        return { data: input.data };
    }
    async retrievePayment(input) {
        return { data: input.data };
    }
    async getPaymentStatus(input) {
        const data = (input.data ?? {});
        const status = (await this.settled(data)) ? utils_1.PaymentSessionStatus.CAPTURED : utils_1.PaymentSessionStatus.PENDING;
        return { data: input.data, status };
    }
    /** This provider holds no key, so it cannot send a refund; Medusa must not record one. */
    async refundPayment(_input) {
        throw new utils_1.MedusaError(utils_1.MedusaError.Types.NOT_ALLOWED, 'Nano payment provider holds no key: send the refund from your own wallet.');
    }
    /**
     * POST /hooks/payment/nano_<id> with JSON `{ "session_id": "...", "block_hash": "..." }`.
     * The hash is only recorded as a candidate; Medusa then authorizes the
     * session, and `authorizePayment` reads the block. Nothing here marks a
     * payment paid, so the endpoint needs no secret.
     */
    async getWebhookActionAndData(payload) {
        const body = (payload?.data ?? {});
        const sessionId = body.session_id;
        try {
            if (typeof sessionId !== 'string' || !this.candidates.add(sessionId, body.block_hash)) {
                return { action: utils_1.PaymentActions.NOT_SUPPORTED };
            }
        }
        catch {
            return { action: utils_1.PaymentActions.NOT_SUPPORTED };
        }
        // `amount` is required by the type; Medusa's authorize branch does not read it, and the
        // amount that counts is the session's own, checked in authorizePayment.
        return { action: utils_1.PaymentActions.AUTHORIZED, data: { session_id: sessionId, amount: 0 } };
    }
}
exports.NanoProviderService = NanoProviderService;
exports.default = NanoProviderService;
