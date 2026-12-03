import { LanguageCode, PaymentMethodHandler } from '@vendure/core';
export declare const NANO_HANDLER_CODE = "nano";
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
export declare const nanoPaymentHandler: PaymentMethodHandler<{
    account: {
        type: "string";
        required: true;
        label: {
            languageCode: LanguageCode.en;
            value: string;
        }[];
    };
    nodeUrl: {
        type: "string";
        required: true;
        label: {
            languageCode: LanguageCode.en;
            value: string;
        }[];
    };
    currencyCode: {
        type: "string";
        required: true;
        label: {
            languageCode: LanguageCode.en;
            value: string;
        }[];
    };
    xnoPerMinorUnit: {
        type: "string";
        defaultValue: string;
        label: {
            languageCode: LanguageCode.en;
            value: string;
        }[];
    };
}>;
