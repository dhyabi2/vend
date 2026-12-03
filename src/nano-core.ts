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

import { createHash } from 'node:crypto';
import {
    closeSync,
    fsyncSync,
    linkSync,
    mkdirSync,
    openSync,
    readFileSync,
    readdirSync,
    unlinkSync,
    writeSync,
} from 'node:fs';
import { join } from 'node:path';

export const RAW_PER_XNO: bigint = 10n ** 30n;

const ALPHABET = '13456789abcdefghijkmnopqrstuwxyz';
const HASH_RE = /^[0-9A-Fa-f]{64}$/;
const MAX_REPLY_BYTES = 64 * 1024;

export const MATCHED = 'matched';
export const INCONCLUSIVE = 'inconclusive';
export const NOT_PAYMENT = 'refusable_not_payment';
export const WRONG_AMOUNT = 'refusable_wrong_amount';
export const NOT_BOUND = 'refusable_not_bound';

export type BlockVerdict =
    | typeof MATCHED
    | typeof INCONCLUSIVE
    | typeof NOT_PAYMENT
    | typeof WRONG_AMOUNT
    | typeof NOT_BOUND;

// ---------------------------------------------------------------- blake2b

const MASK64 = (1n << 64n) - 1n;
const IV: readonly bigint[] = [
    0x6a09e667f3bcc908n,
    0xbb67ae8584caa73bn,
    0x3c6ef372fe94f82bn,
    0xa54ff53a5f1d36f1n,
    0x510e527fade682d1n,
    0x9b05688c2b3e6c1fn,
    0x1f83d9abfb41bd6bn,
    0x5be0cd19137e2179n,
];
const SIGMA: readonly (readonly number[])[] = [
    [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15],
    [14, 10, 4, 8, 9, 15, 13, 6, 1, 12, 0, 2, 11, 7, 5, 3],
    [11, 8, 12, 0, 5, 2, 15, 13, 10, 14, 3, 6, 7, 1, 9, 4],
    [7, 9, 3, 1, 13, 12, 11, 14, 2, 6, 5, 10, 4, 0, 15, 8],
    [9, 0, 5, 7, 2, 4, 10, 15, 14, 1, 11, 12, 6, 8, 3, 13],
    [2, 12, 6, 10, 0, 11, 8, 3, 4, 13, 7, 5, 15, 14, 1, 9],
    [12, 5, 1, 15, 14, 13, 4, 10, 0, 7, 6, 3, 9, 2, 8, 11],
    [13, 11, 7, 14, 12, 1, 3, 9, 5, 0, 15, 4, 8, 6, 2, 10],
    [6, 15, 14, 9, 11, 3, 0, 8, 12, 2, 13, 7, 1, 4, 10, 5],
    [10, 2, 8, 4, 7, 6, 1, 5, 15, 11, 9, 14, 3, 12, 13, 0],
];

function rotr(x: bigint, n: bigint): bigint {
    return ((x >> n) | (x << (64n - n))) & MASK64;
}

function compress(h: bigint[], block: Uint8Array, counter: bigint, last: boolean): void {
    const m: bigint[] = [];
    for (let i = 0; i < 16; i++) {
        let word = 0n;
        for (let b = 7; b >= 0; b--) word = (word << 8n) | BigInt(block[i * 8 + b]);
        m.push(word);
    }
    const v: bigint[] = [...h, ...IV];
    v[12] ^= counter & MASK64;
    if (last) v[14] ^= MASK64;
    const g = (a: number, b: number, c: number, d: number, x: bigint, y: bigint) => {
        v[a] = (v[a] + v[b] + x) & MASK64;
        v[d] = rotr(v[d] ^ v[a], 32n);
        v[c] = (v[c] + v[d]) & MASK64;
        v[b] = rotr(v[b] ^ v[c], 24n);
        v[a] = (v[a] + v[b] + y) & MASK64;
        v[d] = rotr(v[d] ^ v[a], 16n);
        v[c] = (v[c] + v[d]) & MASK64;
        v[b] = rotr(v[b] ^ v[c], 63n);
    };
    for (let round = 0; round < 12; round++) {
        const s = SIGMA[round % 10];
        g(0, 4, 8, 12, m[s[0]], m[s[1]]);
        g(1, 5, 9, 13, m[s[2]], m[s[3]]);
        g(2, 6, 10, 14, m[s[4]], m[s[5]]);
        g(3, 7, 11, 15, m[s[6]], m[s[7]]);
        g(0, 5, 10, 15, m[s[8]], m[s[9]]);
        g(1, 6, 11, 12, m[s[10]], m[s[11]]);
        g(2, 7, 8, 13, m[s[12]], m[s[13]]);
        g(3, 4, 9, 14, m[s[14]], m[s[15]]);
    }
    for (let i = 0; i < 8; i++) h[i] ^= v[i] ^ v[i + 8];
}

/** Unkeyed BLAKE2b with a 1..64 byte digest (RFC 7693). */
export function blake2b(data: Uint8Array, outLength: number): Uint8Array {
    if (!Number.isInteger(outLength) || outLength < 1 || outLength > 64) {
        throw new RangeError('blake2b digest length must be 1..64 bytes');
    }
    const h = [...IV];
    h[0] ^= 0x01010000n ^ BigInt(outLength);
    let offset = 0;
    while (data.length - offset > 128) {
        offset += 128;
        compress(h, data.subarray(offset - 128, offset), BigInt(offset), false);
    }
    const tail = new Uint8Array(128);
    tail.set(data.subarray(offset));
    compress(h, tail, BigInt(data.length), true);
    const out = new Uint8Array(outLength);
    for (let i = 0; i < outLength; i++) out[i] = Number((h[i >> 3] >> BigInt(8 * (i & 7))) & 0xffn);
    return out;
}

// ---------------------------------------------------------------- accounts

function bytesToBigInt(bytes: Uint8Array): bigint {
    let n = 0n;
    for (const b of bytes) n = (n << 8n) | BigInt(b);
    return n;
}

function encode(n: bigint, chars: number): string {
    let out = '';
    for (let i = 0; i < chars; i++) {
        out = ALPHABET[Number(n & 31n)] + out;
        n >>= 5n;
    }
    return out;
}

/** Encode a 32-byte public key as a `nano_` account with its checksum. */
export function publicKeyToAccount(publicKey: Uint8Array): string {
    if (publicKey.length !== 32) throw new RangeError('A Nano public key is 32 bytes.');
    const checksum = blake2b(publicKey, 5).reverse();
    return 'nano_' + encode(bytesToBigInt(publicKey), 52) + encode(bytesToBigInt(checksum), 8);
}

/**
 * Return `account` as a `nano_` address, or throw. The blake2b checksum in the
 * last eight characters is verified, so a mistyped address is refused instead
 * of receiving funds.
 */
export function normalizeAccount(account: unknown): string {
    if (typeof account !== 'string') throw new TypeError('Not a Nano account.');
    let text = account;
    if (text.startsWith('xrb_')) text = 'nano_' + text.slice(4);
    if (!/^nano_[13][13456789abcdefghijkmnopqrstuwxyz]{59}$/.test(text)) {
        throw new TypeError('Not a Nano account.');
    }
    let n = 0n;
    for (const ch of text.slice(5, 57)) n = n * 32n + BigInt(ALPHABET.indexOf(ch));
    const publicKey = new Uint8Array(32);
    for (let i = 31; i >= 0; i--) {
        publicKey[i] = Number(n & 0xffn);
        n >>= 8n;
    }
    if (publicKeyToAccount(publicKey) !== text) throw new TypeError('Nano account checksum does not match.');
    return text;
}

// ---------------------------------------------------------------- amounts

/** An exact decimal XNO string to raw. Refuses zero, signs, exponents and anything finer than one raw. */
export function xnoToRaw(amount: string): bigint {
    const match = typeof amount === 'string' ? /^(\d+)(?:\.(\d+))?$/.exec(amount.trim()) : null;
    if (!match) throw new TypeError('The amount must be a plain decimal XNO string.');
    const fraction = (match[2] ?? '').replace(/0+$/, '');
    if (fraction.length > 30) throw new RangeError('The amount is finer than one raw.');
    const raw = BigInt(match[1]) * RAW_PER_XNO + BigInt(fraction.padEnd(30, '0') || '0');
    if (raw <= 0n) throw new RangeError('The amount must be positive.');
    return raw;
}

/**
 * Raw for a Medusa amount (a decimal in the currency's main unit, e.g. "12.5")
 * at a fixed `rawPerUnit`. The product is rounded UP to a whole raw, so the
 * shop is never paid less than the configured rate; with XNO as the currency
 * (`rawPerUnit` = 10^30) nothing is rounded.
 */
export function decimalToRaw(amount: string, rawPerUnit: bigint): bigint {
    const match = typeof amount === 'string' ? /^(\d+)(?:\.(\d+))?$/.exec(amount.trim()) : null;
    if (!match) throw new TypeError('The amount must be a plain positive decimal.');
    if (typeof rawPerUnit !== 'bigint' || rawPerUnit <= 0n) {
        throw new RangeError('rawPerUnit must be a positive bigint.');
    }
    const fraction = (match[2] ?? '').replace(/0+$/, '');
    const scale = 10n ** BigInt(fraction.length);
    const units = BigInt(match[1]) * scale + BigInt(fraction || '0');
    if (units <= 0n) throw new RangeError('The amount must be positive.');
    const product = units * rawPerUnit;
    return (product + scale - 1n) / scale;
}

// ---------------------------------------------------------------- binding

/** SHA-256 commitment to the order, destination and exact price (xno-call-binding option C). */
export function orderCommitment(orderId: string, payTo: string, priceRaw: bigint): Uint8Array {
    if (typeof priceRaw !== 'bigint') throw new TypeError('priceRaw must be a bigint of raw.');
    if (typeof orderId !== 'string' || orderId.length === 0 || orderId.includes('|')) {
        throw new TypeError('The order id must be a non-empty string without "|".');
    }
    const message = ['xno-binding/v1/rep', orderId, payTo, priceRaw.toString()].join('|');
    return new Uint8Array(createHash('sha256').update(message, 'utf8').digest());
}

/** The representative a payer sets on the send block for this order. */
export function commitmentRepresentative(orderId: string, payTo: string, priceRaw: bigint): string {
    return publicKeyToAccount(orderCommitment(orderId, payTo, priceRaw));
}

export interface PaymentRequest {
    payTo: string;
    amountRaw: string;
    representative: string;
    orderId: string;
}

/** What the storefront shows the customer: where, how much (raw, as a string) and which representative. */
export function paymentRequest(orderId: string, payTo: string, priceRaw: bigint): PaymentRequest {
    const account = normalizeAccount(payTo);
    return {
        payTo: account,
        amountRaw: priceRaw.toString(),
        representative: commitmentRepresentative(orderId, account, priceRaw),
        orderId,
    };
}

export function normalizeBlockHash(blockHash: unknown): string {
    if (typeof blockHash !== 'string' || !HASH_RE.test(blockHash.trim())) {
        throw new TypeError('A block hash is 64 hexadecimal characters.');
    }
    return blockHash.trim().toUpperCase();
}

/**
 * Judge a node's `block_info` reply (`json_block: "true"`) for one order.
 * MATCHED only for a confirmed send of exactly `priceRaw` to `payTo` whose
 * representative is this order's commitment.
 */
export function checkBlock(
    blockInfo: unknown,
    expected: { payTo: string; priceRaw: bigint; orderId: string },
): BlockVerdict {
    if (blockInfo === null || typeof blockInfo !== 'object' || Array.isArray(blockInfo)) return INCONCLUSIVE;
    const info = blockInfo as Record<string, unknown>;
    if ('error' in info) return INCONCLUSIVE;
    const contents = info.contents;
    if (contents === null || typeof contents !== 'object' || Array.isArray(contents)) return INCONCLUSIVE;
    const body = contents as Record<string, unknown>;
    if (info.subtype !== 'send') return NOT_PAYMENT;
    let destination: string;
    try {
        destination = normalizeAccount(body.link_as_account);
    } catch {
        return INCONCLUSIVE;
    }
    if (destination !== expected.payTo) return NOT_PAYMENT;
    if (String(info.confirmed).toLowerCase() !== 'true') return INCONCLUSIVE;
    const amount = info.amount;
    if (typeof amount !== 'string' || !/^\d{1,40}$/.test(amount)) return INCONCLUSIVE;
    if (BigInt(amount) !== expected.priceRaw) return WRONG_AMOUNT;
    const want = commitmentRepresentative(expected.orderId, expected.payTo, expected.priceRaw);
    let representative: string;
    try {
        representative = normalizeAccount(body.representative);
    } catch {
        return NOT_BOUND;
    }
    return representative === want ? MATCHED : NOT_BOUND;
}

// ---------------------------------------------------------------- node

/** Refuse a node URL that would send RPC in clear text off this host. */
export function checkNodeUrl(url: unknown): string {
    let parsed: URL;
    try {
        parsed = new URL(String(url));
    } catch {
        throw new TypeError('The node URL must be https, or http on a loopback address.');
    }
    if (parsed.protocol === 'https:' && parsed.hostname) return parsed.href;
    const host = parsed.hostname.replace(/^\[|\]$/g, '');
    if (
        parsed.protocol === 'http:' &&
        (host === 'localhost' || host === '::1' || /^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/.test(host))
    ) {
        return parsed.href;
    }
    throw new TypeError('The node URL must be https, or http on a loopback address.');
}

export type FetchLike = (
    url: string,
    init: { method: string; headers: Record<string, string>; body: string; signal?: AbortSignal },
) => Promise<{ ok: boolean; status: number; text(): Promise<string> }>;

/** Read one block from the operator's node with a bounded request. Throws on any transport failure. */
export async function fetchBlockInfo(
    nodeUrl: string,
    blockHash: string,
    fetchImpl: FetchLike = globalThis.fetch as unknown as FetchLike,
    timeoutMs = 10_000,
): Promise<unknown> {
    const url = checkNodeUrl(nodeUrl);
    const response = await fetchImpl(url, {
        method: 'POST',
        headers: { 'content-type': 'application/json' },
        body: JSON.stringify({ action: 'block_info', json_block: 'true', hash: normalizeBlockHash(blockHash) }),
        signal: AbortSignal.timeout(timeoutMs),
    });
    const text = await response.text();
    if (text.length > MAX_REPLY_BYTES) throw new RangeError('The node reply is too large.');
    if (!response.ok) throw new Error('The node answered HTTP ' + response.status + '.');
    return JSON.parse(text);
}

// ---------------------------------------------------------------- replay

/**
 * One block settles one payment. `claim` records `owner` for `blockHash` if the
 * hash is free and returns whoever holds it afterwards; it must be atomic
 * across processes and survive a restart.
 */
export interface ClaimStore {
    claim(blockHash: string, owner: string): Promise<string>;
}

/** For tests and one-process demos only: forgets everything on restart. */
export class MemoryClaimStore implements ClaimStore {
    readonly held = new Map<string, string>();
    async claim(blockHash: string, owner: string): Promise<string> {
        const current = this.held.get(blockHash);
        if (current !== undefined) return current;
        this.held.set(blockHash, owner);
        return owner;
    }
}

/**
 * One file per claimed block hash in `directory`, created with O_EXCL, so two
 * processes on one host cannot both claim a hash and a restart keeps every
 * claim. Several Medusa server processes must share `directory` (one host, or
 * a shared volume with POSIX link semantics).
 */
export class FileClaimStore implements ClaimStore {
    readonly directory: string;
    constructor(directory: string) {
        this.directory = directory;
        mkdirSync(directory, { recursive: true });
    }
    async claim(blockHash: string, owner: string): Promise<string> {
        const hash = normalizeBlockHash(blockHash);
        const path = join(this.directory, hash);
        const tmp = path + '.' + process.pid + '.' + Math.random().toString(36).slice(2) + '.tmp';
        const fd = openSync(tmp, 'wx');
        try {
            writeSync(fd, owner);
            fsyncSync(fd);
        } finally {
            closeSync(fd);
        }
        try {
            // A hard link fails with EEXIST when the hash is taken, and never exposes a half-written owner.
            try {
                linkSync(tmp, path);
            } finally {
                unlinkSync(tmp);
            }
            return owner;
        } catch (error) {
            if ((error as { code?: string }).code !== 'EEXIST') throw error;
            return readFileSync(path, 'utf8');
        }
    }
    /** Who holds `blockHash`, or null; never claims. */
    async holderOf(blockHash: string): Promise<string | null> {
        try {
            return readFileSync(join(this.directory, normalizeBlockHash(blockHash)), 'utf8');
        } catch (error) {
            const code = (error as { code?: string }).code;
            if (code === 'ENOENT') return null;
            if (error instanceof TypeError) return null;
            throw error;
        }
    }
}

// ---------------------------------------------------------------- candidates

const SESSION_RE = /^[A-Za-z0-9_-]{1,64}$/;
export const MAX_CANDIDATES = 16;

/**
 * Block hashes a customer has reported for a payment session, before any of
 * them is checked. Reporting is not trusted: each hash is only a candidate
 * that `settleOnce` later reads from the node against the session's own data.
 * At most MAX_CANDIDATES per session, so a stranger cannot fill the disk.
 */
export class FileCandidateStore {
    readonly directory: string;
    constructor(directory: string) {
        this.directory = directory;
        mkdirSync(directory, { recursive: true });
    }
    private dir(sessionId: string): string {
        if (typeof sessionId !== 'string' || !SESSION_RE.test(sessionId)) {
            throw new TypeError('Not a payment session id.');
        }
        return join(this.directory, sessionId);
    }
    /** Record `blockHash` for `sessionId`; false when the session already holds MAX_CANDIDATES others. */
    add(sessionId: string, blockHash: unknown): boolean {
        const hash = normalizeBlockHash(blockHash);
        const dir = this.dir(sessionId);
        mkdirSync(dir, { recursive: true });
        const held = readdirSync(dir).filter((name) => HASH_RE.test(name));
        if (held.includes(hash)) return true;
        if (held.length >= MAX_CANDIDATES) return false;
        try {
            closeSync(openSync(join(dir, hash), 'wx'));
        } catch (error) {
            if ((error as { code?: string }).code !== 'EEXIST') throw error;
        }
        return true;
    }
    list(sessionId: string): string[] {
        const dir = this.dir(sessionId);
        try {
            return readdirSync(dir).filter((name) => HASH_RE.test(name)).sort();
        } catch (error) {
            if ((error as { code?: string }).code === 'ENOENT') return [];
            throw error;
        }
    }
}

// ---------------------------------------------------------------- settle

export type SettleOutcome =
    | { status: 'settled'; blockHash: string }
    | { status: 'pending'; blockHash: string; reason: string }
    | { status: 'refused'; blockHash: string | null; reason: string };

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
export async function settleOnce(input: SettleInput): Promise<SettleOutcome> {
    let hash: string;
    try {
        hash = normalizeBlockHash(input.blockHash);
    } catch (error) {
        return { status: 'refused', blockHash: null, reason: (error as Error).message };
    }
    const payTo = normalizeAccount(input.payTo);
    let info: unknown;
    try {
        info = await fetchBlockInfo(input.nodeUrl, hash, input.fetchImpl);
    } catch (error) {
        return { status: 'pending', blockHash: hash, reason: 'node not read: ' + (error as Error).message };
    }
    const verdict = checkBlock(info, { payTo, priceRaw: input.priceRaw, orderId: input.orderId });
    if (verdict === INCONCLUSIVE) return { status: 'pending', blockHash: hash, reason: verdict };
    if (verdict !== MATCHED) return { status: 'refused', blockHash: hash, reason: verdict };
    const holder = await input.store.claim(hash, input.owner);
    if (holder !== input.owner) return { status: 'refused', blockHash: hash, reason: 'replay' };
    return { status: 'settled', blockHash: hash };
}
