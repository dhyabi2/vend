import {
    Injector,
    LanguageCode,
    Logger,
    PaymentMethodHandler,
    TransactionalConnection,
} from '@vendure/core';

import {
    checkNodeUrl,
    minorUnitsToRaw,
    normalizeAccount,
    paymentRequest,
    settleOnce,
    xnoToRaw,
} from './nano-core';
import { TypeOrmClaimStore } from './typeorm-claim-store';

export const NANO_HANDLER_CODE = 'nano';
const loggerCtx = 'NanoPaymentPlugin';

let connection: TransactionalConnection | undefined;

/** What createPayment stores in the payment's private metadata; the settle step reads only this. */
interface NanoSnapshot {
    orderId: string;
    payTo: string;
    priceRaw: string;
}

/**
 * Nano (XNO) payment, settled by reading one block from the operator's node.
 *
 * createPayment returns an `Authorized` payment whose `metadata.public.nano`
 * tells the storefront where to send, how much (raw) and which representative
 * binds the send block to this order. The confirm endpoint of
 * {@link NanoPaymentPlugin} stores the customer's block hash on the payment and
 * calls `OrderService.settlePayment`; settlePayment below verifies the block and
 * claims it in `nano_block_claim` before the payment becomes `Settled`.
 */
export const nanoPaymentHandler = new PaymentMethodHandler({
    code: NANO_HANDLER_CODE,
    description: [{ languageCode: LanguageCode.en, value: 'Nano (XNO), paid straight to your account' }],
    args: {
        account: {
            type: 'string',
            required: true,
            label: [{ languageCode: LanguageCode.en, value: 'Receiving nano_ account' }],
        },
        nodeUrl: {
            type: 'string',
            required: true,
            label: [{ languageCode: LanguageCode.en, value: 'Node RPC URL (https, or http on loopback)' }],
        },
        currencyCode: {
            type: 'string',
            required: true,
            label: [{ languageCode: LanguageCode.en, value: 'Channel currency code whose prices are in XNO' }],
        },
        xnoPerMinorUnit: {
            type: 'string',
            defaultValue: '0.01',
            label: [{ languageCode: LanguageCode.en, value: 'XNO in one minor unit of that currency' }],
        },
    },

    init(injector: Injector) {
        connection = injector.get(TransactionalConnection);
    },

    createPayment: (ctx, order, amount, args) => {
        try {
            if (order.currencyCode !== args.currencyCode) {
                return {
                    amount,
                    state: 'Declined' as const,
                    errorMessage: 'Nano is offered for orders in ' + args.currencyCode + ' only.',
                };
            }
            checkNodeUrl(args.nodeUrl);
            const payTo = normalizeAccount(args.account);
            const priceRaw = minorUnitsToRaw(amount, xnoToRaw(args.xnoPerMinorUnit));
            const request = paymentRequest(order.code, payTo, priceRaw);
            const snapshot: NanoSnapshot = { orderId: order.code, payTo, priceRaw: request.amountRaw };
            return {
                amount,
                state: 'Authorized' as const,
                metadata: { public: { nano: request }, nano: snapshot },
            };
        } catch (error) {
            return { amount, state: 'Error' as const, errorMessage: (error as Error).message };
        }
    },

    settlePayment: async (ctx, order, payment, args) => {
        const snapshot = payment.metadata?.nano as NanoSnapshot | undefined;
        const blockHash = payment.metadata?.nanoBlockHash;
        // A failed settle keeps the payment Authorized (Vendure saves a same-state result without a transition),
        // so the customer can submit the right block later.
        const stay = (errorMessage: string) => ({ success: false as const, state: 'Authorized' as const, errorMessage });
        if (!snapshot || typeof blockHash !== 'string') return stay('No Nano block hash has been submitted.');
        if (!connection) return stay('NanoPaymentPlugin is not initialised.');
        const outcome = await settleOnce({
            blockHash,
            orderId: snapshot.orderId,
            payTo: snapshot.payTo,
            priceRaw: BigInt(snapshot.priceRaw),
            owner: 'payment:' + String(payment.id),
            nodeUrl: args.nodeUrl,
            store: new TypeOrmClaimStore(connection, ctx),
        });
        if (outcome.status === 'settled') {
            return { success: true as const, metadata: { nanoSettledBlock: outcome.blockHash } };
        }
        if (outcome.status === 'refused' && outcome.reason === 'replay') {
            Logger.warn(
                'Block ' + outcome.blockHash + ' already settled another payment; payment ' + String(payment.id) + ' stays Authorized',
                loggerCtx,
            );
        }
        return stay('Nano block ' + outcome.status + ': ' + outcome.reason);
    },
});
