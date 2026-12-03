"use strict";
Object.defineProperty(exports, "__esModule", { value: true });
exports.nanoPaymentHandler = exports.NANO_HANDLER_CODE = void 0;
const core_1 = require("@vendure/core");
const nano_core_1 = require("./nano-core");
const typeorm_claim_store_1 = require("./typeorm-claim-store");
exports.NANO_HANDLER_CODE = 'nano';
const loggerCtx = 'NanoPaymentPlugin';
let connection;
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
exports.nanoPaymentHandler = new core_1.PaymentMethodHandler({
    code: exports.NANO_HANDLER_CODE,
    description: [{ languageCode: core_1.LanguageCode.en, value: 'Nano (XNO), paid straight to your account' }],
    args: {
        account: {
            type: 'string',
            required: true,
            label: [{ languageCode: core_1.LanguageCode.en, value: 'Receiving nano_ account' }],
        },
        nodeUrl: {
            type: 'string',
            required: true,
            label: [{ languageCode: core_1.LanguageCode.en, value: 'Node RPC URL (https, or http on loopback)' }],
        },
        currencyCode: {
            type: 'string',
            required: true,
            label: [{ languageCode: core_1.LanguageCode.en, value: 'Channel currency code whose prices are in XNO' }],
        },
        xnoPerMinorUnit: {
            type: 'string',
            defaultValue: '0.01',
            label: [{ languageCode: core_1.LanguageCode.en, value: 'XNO in one minor unit of that currency' }],
        },
    },
    init(injector) {
        connection = injector.get(core_1.TransactionalConnection);
    },
    createPayment: (ctx, order, amount, args) => {
        try {
            if (order.currencyCode !== args.currencyCode) {
                return {
                    amount,
                    state: 'Declined',
                    errorMessage: 'Nano is offered for orders in ' + args.currencyCode + ' only.',
                };
            }
            (0, nano_core_1.checkNodeUrl)(args.nodeUrl);
            const payTo = (0, nano_core_1.normalizeAccount)(args.account);
            const priceRaw = (0, nano_core_1.minorUnitsToRaw)(amount, (0, nano_core_1.xnoToRaw)(args.xnoPerMinorUnit));
            const request = (0, nano_core_1.paymentRequest)(order.code, payTo, priceRaw);
            const snapshot = { orderId: order.code, payTo, priceRaw: request.amountRaw };
            return {
                amount,
                state: 'Authorized',
                metadata: { public: { nano: request }, nano: snapshot },
            };
        }
        catch (error) {
            return { amount, state: 'Error', errorMessage: error.message };
        }
    },
    settlePayment: async (ctx, order, payment, args) => {
        const snapshot = payment.metadata?.nano;
        const blockHash = payment.metadata?.nanoBlockHash;
        // A failed settle keeps the payment Authorized (Vendure saves a same-state result without a transition),
        // so the customer can submit the right block later.
        const stay = (errorMessage) => ({ success: false, state: 'Authorized', errorMessage });
        if (!snapshot || typeof blockHash !== 'string')
            return stay('No Nano block hash has been submitted.');
        if (!connection)
            return stay('NanoPaymentPlugin is not initialised.');
        const outcome = await (0, nano_core_1.settleOnce)({
            blockHash,
            orderId: snapshot.orderId,
            payTo: snapshot.payTo,
            priceRaw: BigInt(snapshot.priceRaw),
            owner: 'payment:' + String(payment.id),
            nodeUrl: args.nodeUrl,
            store: new typeorm_claim_store_1.TypeOrmClaimStore(connection, ctx),
        });
        if (outcome.status === 'settled') {
            return { success: true, metadata: { nanoSettledBlock: outcome.blockHash } };
        }
        if (outcome.status === 'refused' && outcome.reason === 'replay') {
            core_1.Logger.warn('Block ' + outcome.blockHash + ' already settled another payment; payment ' + String(payment.id) + ' stays Authorized', loggerCtx);
        }
        return stay('Nano block ' + outcome.status + ': ' + outcome.reason);
    },
});
