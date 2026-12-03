/**
 * Nano (XNO) settlement core for the Medusa v2 payment provider.
 *
 * Node standard library only (node:crypto, node:fs, node:path): no key, no
 * seed, no signing. Amounts are bigint raw throughout (1 XNO = 10^30 raw),
 * never a JavaScript number.
 *
 * A Nano block carries no memo, so a payment is bound to its order through the
 * send block's `representative` field: the payer sets it to an account derived
 * from SHA256("xno-binding/v1/rep|" + order_id + "|" + pay_to + "|" + raw).
 * The payer signs that value, so a block made for one order never verifies for
 * another, and amount and destination are covered by the same commitment.
 *
 * Written with erasable TypeScript only, so `node --test` runs it unbuilt.
 */
export declare const RAW_PER_XNO: bigint;
export declare const MATCHED = "matched";
export declare const INCONCLUSIVE = "inconclusive";
export declare const NOT_PAYMENT = "refusable_not_payment";
export declare const WRONG_AMOUNT = "refusable_wrong_amount";
export declare const NOT_BOUND = "refusable_not_bound";
export type BlockVerdict = typeof MATCHED | typeof INCONCLUSIVE | typeof NOT_PAYMENT | typeof WRONG_AMOUNT | typeof NOT_BOUND;
/** Unkeyed BLAKE2b with a 1..64 byte digest (RFC 7693). */
export declare function blake2b(data: Uint8Array, outLength: number): Uint8Array;
/** Encode a 32-byte public key as a `nano_` account with its checksum. */
export declare function publicKeyToAccount(publicKey: Uint8Array): string;
/**
 * Return `account` as a `nano_` address, or throw. The blake2b checksum in the
 * last eight characters is verified, so a mistyped address is refused instead
 * of receiving funds.
 */
export declare function normalizeAccount(account: unknown): string;
/** An exact decimal XNO string to raw. Refuses zero, signs, exponents and anything finer than one raw. */
export declare function xnoToRaw(amount: string): bigint;
/**
 * Raw for a Medusa amount (a decimal in the currency's main unit, e.g. "12.5")
 * at a fixed `rawPerUnit`. The product is rounded UP to a whole raw, so the
 * shop is never paid less than the configured rate; with XNO as the currency
 * (`rawPerUnit` = 10^30) nothing is rounded.
 */
export declare function decimalToRaw(amount: string, rawPerUnit: bigint): bigint;
/** SHA-256 commitment to the order, destination and exact price (xno-call-binding option C). */
export declare function orderCommitment(orderId: string, payTo: string, priceRaw: bigint): Uint8Array;
/** The representative a payer sets on the send block for this order. */
export declare function commitmentRepresentative(orderId: string, payTo: string, priceRaw: bigint): string;
export interface PaymentRequest {
    payTo: string;
    amountRaw: string;
    representative: string;
    orderId: string;
}
/** What the storefront shows the customer: where, how much (raw, as a string) and which representative. */
export declare function paymentRequest(orderId: string, payTo: string, priceRaw: bigint): PaymentRequest;
export declare function normalizeBlockHash(blockHash: unknown): string;
/**
 * Judge a node's `block_info` reply (`json_block: "true"`) for one order.
 * MATCHED only for a confirmed send of exactly `priceRaw` to `payTo` whose
 * representative is this order's commitment.
 */
export declare function checkBlock(blockInfo: unknown, expected: {
    payTo: string;
    priceRaw: bigint;
    orderId: string;
}): BlockVerdict;
/** Refuse a node URL that would send RPC in clear text off this host. */
export declare function checkNodeUrl(url: unknown): string;
export type FetchLike = (url: string, init: {
    method: string;
    headers: Record<string, string>;
    body: string;
    signal?: AbortSignal;
}) => Promise<{
    ok: boolean;
    status: number;
    text(): Promise<string>;
}>;
/** Read one block from the operator's node with a bounded request. Throws on any transport failure. */
export declare function fetchBlockInfo(nodeUrl: string, blockHash: string, fetchImpl?: FetchLike, timeoutMs?: number): Promise<unknown>;
/**
 * One block settles one payment. `claim` records `owner` for `blockHash` if the
 * hash is free and returns whoever holds it afterwards; it must be atomic
 * across processes and survive a restart.
 */
export interface ClaimStore {
    claim(blockHash: string, owner: string): Promise<string>;
}
/** For tests and one-process demos only: forgets everything on restart. */
export declare class MemoryClaimStore implements ClaimStore {
    readonly held: Map<string, string>;
    claim(blockHash: string, owner: string): Promise<string>;
}
/**
 * One file per claimed block hash in `directory`, created with O_EXCL, so two
 * processes on one host cannot both claim a hash and a restart keeps every
 * claim. Several Medusa server processes must share `directory` (one host, or
 * a shared volume with POSIX link semantics).
 */
export declare class FileClaimStore implements ClaimStore {
    readonly directory: string;
    constructor(directory: string);
    claim(blockHash: string, owner: string): Promise<string>;
    /** Who holds `blockHash`, or null; never claims. */
    holderOf(blockHash: string): Promise<string | null>;
}
export declare const MAX_CANDIDATES = 16;
/**
 * Block hashes a customer has reported for a payment session, before any of
 * them is checked. Reporting is not trusted: each hash is only a candidate
 * that `settleOnce` later reads from the node against the session's own data.
 * At most MAX_CANDIDATES per session, so a stranger cannot fill the disk.
 */
export declare class FileCandidateStore {
    readonly directory: string;
    constructor(directory: string);
    private dir;
    /** Record `blockHash` for `sessionId`; false when the session already holds MAX_CANDIDATES others. */
    add(sessionId: string, blockHash: unknown): boolean;
    list(sessionId: string): string[];
}
export type SettleOutcome = {
    status: 'settled';
    blockHash: string;
} | {
    status: 'pending';
    blockHash: string;
    reason: string;
} | {
    status: 'refused';
    blockHash: string | null;
    reason: string;
};
export interface SettleInput {
    blockHash: unknown;
    orderId: string;
    payTo: string;
    priceRaw: bigint;
    /** Who may own this block: one id per Medusa payment session. A retry with the same owner is a repeat, not a replay. */
    owner: string;
    nodeUrl: string;
    store: ClaimStore;
    fetchImpl?: FetchLike;
}
/**
 * Read the block once and claim it for `owner` only after it matched, so a
 * customer's hash cannot be taken first by anyone else's payment.
 */
export declare function settleOnce(input: SettleInput): Promise<SettleOutcome>;
