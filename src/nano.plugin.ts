import { PluginCommonModule, VendurePlugin } from '@vendure/core';

import { NanoBlockClaim } from './nano-block-claim.entity';
import { NanoConfirmController } from './nano-confirm.controller';
import { nanoPaymentHandler } from './nano-payment-handler';

/**
 * Adds the `nano` payment method handler, the `nano_block_claim` table and the
 * public POST /nano/confirm endpoint. Nothing is offered until an administrator
 * creates a payment method with this handler and its arguments.
 */
@VendurePlugin({
    imports: [PluginCommonModule],
    entities: [NanoBlockClaim],
    controllers: [NanoConfirmController],
    configuration: config => {
        config.paymentOptions.paymentMethodHandlers.push(nanoPaymentHandler);
        return config;
    },
    compatibility: '^3.0.0',
})
export class NanoPaymentPlugin {}
