import { Body, Controller, HttpCode, Post } from '@nestjs/common';
import {
    Allow,
    Ctx,
    OrderService,
    Payment,
    PaymentMethodService,
    Permission,
    RequestContext,
    Transaction,
    TransactionalConnection,
} from '@vendure/core';

import { normalizeBlockHash } from './nano-core';
import { NANO_HANDLER_CODE } from './nano-payment-handler';

/**
 * POST /nano/confirm {"orderCode": "...", "blockHash": "..."}
 *
 * Public on purpose: the handler settles only a block that pays this order's
 * exact amount to the shop's account with this order's representative, so a
 * caller can do nothing but trigger one node read.
 */
@Controller('nano')
export class NanoConfirmController {
    constructor(
        private readonly orderService: OrderService,
        private readonly connection: TransactionalConnection,
        private readonly paymentMethodService: PaymentMethodService,
    ) {}

    /**
     * Payment.method holds the code of the PaymentMethod the client chose (an admin may name it
     * anything), not the handler code. A payment is ours when its PaymentMethod, looked up the way
     * Vendure's own settlePayment looks it up (this channel, enabled), runs the Nano handler.
     */
    private async isNanoPayment(ctx: RequestContext, payment: Payment): Promise<boolean> {
        try {
            const { paymentMethod } = await this.paymentMethodService.getMethodAndOperations(ctx, payment.method);
            return paymentMethod.handler?.code === NANO_HANDLER_CODE;
        } catch {
            return false;
        }
    }

    @Post('confirm')
    @HttpCode(200)
    @Allow(Permission.Public)
    @Transaction()
    async confirm(@Ctx() ctx: RequestContext, @Body() body: { orderCode?: unknown; blockHash?: unknown }) {
        let blockHash: string;
        try {
            blockHash = normalizeBlockHash(body?.blockHash);
        } catch (error) {
            return { state: 'refused', reason: (error as Error).message };
        }
        if (typeof body?.orderCode !== 'string') return { state: 'refused', reason: 'orderCode is required.' };
        const order = await this.orderService.findOneByCode(ctx, body.orderCode, ['payments']);
        let payment: Payment | undefined;
        for (const p of order?.payments ?? []) {
            if (p.state === 'Authorized' && (await this.isNanoPayment(ctx, p))) {
                payment = p;
                break;
            }
        }
        if (!payment) return { state: 'refused', reason: 'No Authorized Nano payment for this order.' };
        payment.metadata = { ...payment.metadata, nanoBlockHash: blockHash };
        await this.connection.getRepository(ctx, Payment).save(payment, { reload: false });
        const result = await this.orderService.settlePayment(ctx, payment.id);
        if (!(result instanceof Payment)) {
            // SettlePaymentError: the handler kept the payment Authorized (pending or wrong block); it can be retried.
            if ('paymentErrorMessage' in result) return { state: 'Authorized', reason: result.paymentErrorMessage };
            return { state: 'refused', reason: result.message };
        }
        return { state: result.state, reason: result.state === 'Settled' ? undefined : result.errorMessage };
    }
}
