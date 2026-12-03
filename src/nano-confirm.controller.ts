import { Body, Controller, HttpCode, Post } from '@nestjs/common';
import {
    Allow,
    Ctx,
    OrderService,
    Payment,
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
    ) {}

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
        const payment = order?.payments?.find(p => p.method === NANO_HANDLER_CODE && p.state === 'Authorized');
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
