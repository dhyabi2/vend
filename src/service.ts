import { join } from 'node:path';

import { AbstractPaymentProvider, MedusaError, PaymentActions, PaymentSessionStatus } from '@medusajs/framework/utils';
import type {
    AuthorizePaymentInput,
    AuthorizePaymentOutput,
    CancelPaymentInput,
    CancelPaymentOutput,
    CapturePaymentInput,
    CapturePaymentOutput,
    DeletePaymentInput,
    DeletePaymentOutput,
    GetPaymentStatusInput,
    GetPaymentStatusOutput,
    InitiatePaymentInput,
    InitiatePaymentOutput,
    ProviderWebhookPayload,
    RefundPaymentInput,
    RefundPaymentOutput,
    RetrievePaymentInput,
    RetrievePaymentOutput,
    UpdatePaymentInput,
    UpdatePaymentOutput,
    WebhookActionResult,
} from '@medusajs/framework/types';

import {
    FetchLike,
    FileCandidateStore,
    FileClaimStore,
    RAW_PER_XNO,
    checkNodeUrl,
    decimalToRaw,
    normalizeAccount,
    paymentRequest,
    settleOnce,
    xnoToRaw,
} from './nano-core';

export type NanoProviderOptions = {
    /** The shop's own `nano_` account. Checksum-validated at start-up. */
    payTo: string;
    /** A node RPC URL the shop chooses: https, or http on a loopback address. Read with `block_info` only. */
    nodeUrl: string;
    /** A directory every server process shares; it keeps claimed block hashes across restarts. */
    dataDir: string;
    /**
     * Fixed XNO per one unit of a non-XNO currency, e.g. `{ eur: "1.25" }`. Not an exchange rate feed.
     * A session in a currency that is neither `xno` nor listed here is refused.
     */
    xnoPerUnit?: Record<string, string>;
};

type NanoData = {
    session_id: string;
    nano: { payTo: string; amountRaw: string; representative: string; orderId: string };
    block_hash?: string;
};

/** Medusa sends a BigNumberInput: a number, a decimal string, or a BigNumber object carrying `raw.value`. */
export function amountText(amount: unknown): string {
    if (typeof amount === 'string') return amount.trim();
    if (typeof amount === 'number') {
        const text = String(amount);
        if (!Number.isFinite(amount) || /e/i.test(text)) throw new RangeError('The amount is not a plain decimal.');
        return text;
    }
    if (amount !== null && typeof amount === 'object') {
        const raw = (amount as { raw?: { value?: unknown } }).raw;
        if (raw && (typeof raw.value === 'string' || typeof raw.value === 'number')) return amountText(raw.value);
    }
    throw new TypeError('Unreadable amount.');
}

class NanoProviderService extends AbstractPaymentProvider<NanoProviderOptions> {
    static identifier = 'nano';

    protected readonly payTo: string;
    protected readonly nodeUrl: string;
    protected readonly rates: Map<string, bigint>;
    protected readonly claims: FileClaimStore;
    protected readonly candidates: FileCandidateStore;
    /** For tests: replaces global fetch for the one node read. */
    fetchImpl?: FetchLike;

    static validateOptions(options: Record<string, unknown>): void {
        try {
            normalizeAccount(options.payTo);
            checkNodeUrl(options.nodeUrl);
            if (typeof options.dataDir !== 'string' || options.dataDir.length === 0) {
                throw new TypeError('dataDir is required: claimed block hashes must survive a restart.');
            }
            const rates = options.xnoPerUnit ?? {};
            if (rates === null || typeof rates !== 'object') throw new TypeError('xnoPerUnit must be an object.');
            for (const value of Object.values(rates as Record<string, unknown>)) xnoToRaw(String(value));
        } catch (error) {
            throw new MedusaError(MedusaError.Types.INVALID_DATA, 'Nano payment provider: ' + (error as Error).message);
        }
    }

    constructor(container: Record<string, unknown>, options: NanoProviderOptions) {
        super(container, options);
        NanoProviderService.validateOptions(options as unknown as Record<string, unknown>);
        this.payTo = normalizeAccount(options.payTo);
        this.nodeUrl = checkNodeUrl(options.nodeUrl);
        this.rates = new Map([['xno', RAW_PER_XNO]]);
        for (const [code, xno] of Object.entries(options.xnoPerUnit ?? {})) {
            this.rates.set(code.toLowerCase(), xnoToRaw(String(xno)));
        }
        this.claims = new FileClaimStore(join(options.dataDir, 'claims'));
        this.candidates = new FileCandidateStore(join(options.dataDir, 'candidates'));
    }

    protected priceRaw(amount: unknown, currencyCode: string): bigint {
        const rate = this.rates.get(String(currencyCode).toLowerCase());
        if (rate === undefined) {
            throw new MedusaError(
                MedusaError.Types.NOT_ALLOWED,
                'Nano payment provider: no xnoPerUnit for currency ' + currencyCode + '.',
            );
        }
        return decimalToRaw(amountText(amount), rate);
    }

    protected request(sessionId: unknown, amount: unknown, currencyCode: string): NanoData {
        if (typeof sessionId !== 'string' || sessionId.length === 0) {
            throw new MedusaError(MedusaError.Types.INVALID_DATA, 'Nano payment provider: no session id.');
        }
        return { session_id: sessionId, nano: paymentRequest(sessionId, this.payTo, this.priceRaw(amount, currencyCode)) };
    }

    async initiatePayment(input: InitiatePaymentInput): Promise<InitiatePaymentOutput> {
        const data = this.request(input.data?.session_id, input.amount, input.currency_code);
        return { id: data.session_id, data, status: PaymentSessionStatus.PENDING };
    }

    /**
     * True only when our own claim store says this session settled `block_hash`.
     * Medusa merges a client's `data` into the session at initiate, so a
     * `block_hash` field on its own proves nothing.
     */
    protected async settled(data: Partial<NanoData>): Promise<boolean> {
        if (typeof data.block_hash !== 'string' || typeof data.session_id !== 'string') return false;
        return (await this.claims.holderOf(data.block_hash)) === data.session_id;
    }

    async updatePayment(input: UpdatePaymentInput): Promise<UpdatePaymentOutput> {
        const current = (input.data ?? {}) as Partial<NanoData>;
        if (await this.settled(current)) return { data: input.data, status: PaymentSessionStatus.CAPTURED };
        return { data: this.request(current.session_id, input.amount, input.currency_code) };
    }

    /**
     * Read every block hash reported for this session from the node and settle
     * the first one that is a confirmed send of exactly the session's raw amount
     * to the shop, bound to this session. The amount and destination come from
     * the session data Medusa stored at initiate, never from the report.
     */
    async authorizePayment(input: AuthorizePaymentInput): Promise<AuthorizePaymentOutput> {
        const data = (input.data ?? {}) as Partial<NanoData>;
        if (await this.settled(data)) return { data: input.data, status: PaymentSessionStatus.CAPTURED };
        const nano = data.nano;
        if (!data.session_id || !nano || nano.orderId !== data.session_id || nano.payTo !== this.payTo) {
            return { data: input.data, status: PaymentSessionStatus.ERROR };
        }
        for (const hash of this.candidates.list(data.session_id)) {
            const outcome = await settleOnce({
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
                return { data: { ...data, block_hash: outcome.blockHash }, status: PaymentSessionStatus.CAPTURED };
            }
        }
        return { data: input.data, status: PaymentSessionStatus.PENDING_AUTHORIZATION };
    }

    async capturePayment(input: CapturePaymentInput): Promise<CapturePaymentOutput> {
        return { data: input.data };
    }

    async cancelPayment(input: CancelPaymentInput): Promise<CancelPaymentOutput> {
        return { data: input.data };
    }

    async deletePayment(input: DeletePaymentInput): Promise<DeletePaymentOutput> {
        return { data: input.data };
    }

    async retrievePayment(input: RetrievePaymentInput): Promise<RetrievePaymentOutput> {
        return { data: input.data };
    }

    async getPaymentStatus(input: GetPaymentStatusInput): Promise<GetPaymentStatusOutput> {
        const data = (input.data ?? {}) as Partial<NanoData>;
        const status = (await this.settled(data)) ? PaymentSessionStatus.CAPTURED : PaymentSessionStatus.PENDING;
        return { data: input.data, status };
    }

    /** This provider holds no key, so it cannot send a refund; Medusa must not record one. */
    async refundPayment(_input: RefundPaymentInput): Promise<RefundPaymentOutput> {
        throw new MedusaError(
            MedusaError.Types.NOT_ALLOWED,
            'Nano payment provider holds no key: send the refund from your own wallet.',
        );
    }

    /**
     * POST /hooks/payment/nano_<id> with JSON `{ "session_id": "...", "block_hash": "..." }`.
     * The hash is only recorded as a candidate; Medusa then authorizes the
     * session, and `authorizePayment` reads the block. Nothing here marks a
     * payment paid, so the endpoint needs no secret.
     */
    async getWebhookActionAndData(payload: ProviderWebhookPayload['payload']): Promise<WebhookActionResult> {
        const body = (payload?.data ?? {}) as Record<string, unknown>;
        const sessionId = body.session_id;
        try {
            if (typeof sessionId !== 'string' || !this.candidates.add(sessionId, body.block_hash)) {
                return { action: PaymentActions.NOT_SUPPORTED };
            }
        } catch {
            return { action: PaymentActions.NOT_SUPPORTED };
        }
        // `amount` is required by the type; Medusa's authorize branch does not read it, and the
        // amount that counts is the session's own, checked in authorizePayment.
        return { action: PaymentActions.AUTHORIZED, data: { session_id: sessionId, amount: 0 } };
    }
}

export { NanoProviderService };
export default NanoProviderService;
