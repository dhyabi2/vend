import { OrderService, RequestContext, TransactionalConnection } from '@vendure/core';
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
    constructor(orderService: OrderService, connection: TransactionalConnection);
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
