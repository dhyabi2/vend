import { AbstractPaymentProvider } from '@medusajs/framework/utils';
import type { AuthorizePaymentInput, AuthorizePaymentOutput, CancelPaymentInput, CancelPaymentOutput, CapturePaymentInput, CapturePaymentOutput, DeletePaymentInput, DeletePaymentOutput, GetPaymentStatusInput, GetPaymentStatusOutput, InitiatePaymentInput, InitiatePaymentOutput, ProviderWebhookPayload, RefundPaymentInput, RefundPaymentOutput, RetrievePaymentInput, RetrievePaymentOutput, UpdatePaymentInput, UpdatePaymentOutput, WebhookActionResult } from '@medusajs/framework/types';
import { FetchLike, FileCandidateStore, FileClaimStore } from './nano-core';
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
    nano: {
        payTo: string;
        amountRaw: string;
        representative: string;
        orderId: string;
    };
    block_hash?: string;
};
/** Medusa sends a BigNumberInput: a number, a decimal string, or a BigNumber object carrying `raw.value`. */
export declare function amountText(amount: unknown): string;
declare class NanoProviderService extends AbstractPaymentProvider<NanoProviderOptions> {
    static identifier: string;
    protected readonly payTo: string;
    protected readonly nodeUrl: string;
    protected readonly rates: Map<string, bigint>;
    protected readonly claims: FileClaimStore;
    protected readonly candidates: FileCandidateStore;
    /** For tests: replaces global fetch for the one node read. */
    fetchImpl?: FetchLike;
    static validateOptions(options: Record<string, unknown>): void;
    constructor(container: Record<string, unknown>, options: NanoProviderOptions);
    protected priceRaw(amount: unknown, currencyCode: string): bigint;
    protected request(sessionId: unknown, amount: unknown, currencyCode: string): NanoData;
    initiatePayment(input: InitiatePaymentInput): Promise<InitiatePaymentOutput>;
    /**
     * True only when our own claim store says this session settled `block_hash`.
     * Medusa merges a client's `data` into the session at initiate, so a
     * `block_hash` field on its own proves nothing.
     */
    protected settled(data: Partial<NanoData>): Promise<boolean>;
    updatePayment(input: UpdatePaymentInput): Promise<UpdatePaymentOutput>;
    /**
     * Read every block hash reported for this session from the node and settle
     * the first one that is a confirmed send of exactly the session's raw amount
     * to the shop, bound to this session. The amount and destination come from
     * the session data Medusa stored at initiate, never from the report.
     */
    authorizePayment(input: AuthorizePaymentInput): Promise<AuthorizePaymentOutput>;
    capturePayment(input: CapturePaymentInput): Promise<CapturePaymentOutput>;
    cancelPayment(input: CancelPaymentInput): Promise<CancelPaymentOutput>;
    deletePayment(input: DeletePaymentInput): Promise<DeletePaymentOutput>;
    retrievePayment(input: RetrievePaymentInput): Promise<RetrievePaymentOutput>;
    getPaymentStatus(input: GetPaymentStatusInput): Promise<GetPaymentStatusOutput>;
    /** This provider holds no key, so it cannot send a refund; Medusa must not record one. */
    refundPayment(_input: RefundPaymentInput): Promise<RefundPaymentOutput>;
    /**
     * POST /hooks/payment/nano_<id> with JSON `{ "session_id": "...", "block_hash": "..." }`.
     * The hash is only recorded as a candidate; Medusa then authorizes the
     * session, and `authorizePayment` reads the block. Nothing here marks a
     * payment paid, so the endpoint needs no secret.
     */
    getWebhookActionAndData(payload: ProviderWebhookPayload['payload']): Promise<WebhookActionResult>;
}
export { NanoProviderService };
export default NanoProviderService;
