import { OrderService, PaymentMethodService, RequestContext, TransactionalConnection } from '@vendure/core';
/**
 * POST /nano/confirm {"orderCode": "...", "blockHash": "..."}
 *
 * Public on purpose: the handler settles only a block that pays this order's
 * exact amount to the shop's account with this order's representative, so a
 * caller can do nothing but trigger one node read.
 */
export declare class NanoConfirmController {
    private readonly orderService;
    private readonly connection;
    private readonly paymentMethodService;
    constructor(orderService: OrderService, connection: TransactionalConnection, paymentMethodService: PaymentMethodService);
    /**
     * Payment.method holds the code of the PaymentMethod the client chose (an admin may name it
     * anything), not the handler code. A payment is ours when its PaymentMethod, looked up the way
     * Vendure's own settlePayment looks it up (this channel, enabled), runs the Nano handler.
     */
    private isNanoPayment;
    confirm(ctx: RequestContext, body: {
        orderCode?: unknown;
        blockHash?: unknown;
    }): Promise<{
        state: string;
        reason: string;
    } | {
        state: import("@vendure/core").PaymentState;
        reason: string | undefined;
    }>;
}
