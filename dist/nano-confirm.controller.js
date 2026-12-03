"use strict";
var __decorate = (this && this.__decorate) || function (decorators, target, key, desc) {
    var c = arguments.length, r = c < 3 ? target : desc === null ? desc = Object.getOwnPropertyDescriptor(target, key) : desc, d;
    if (typeof Reflect === "object" && typeof Reflect.decorate === "function") r = Reflect.decorate(decorators, target, key, desc);
    else for (var i = decorators.length - 1; i >= 0; i--) if (d = decorators[i]) r = (c < 3 ? d(r) : c > 3 ? d(target, key, r) : d(target, key)) || r;
    return c > 3 && r && Object.defineProperty(target, key, r), r;
};
var __metadata = (this && this.__metadata) || function (k, v) {
    if (typeof Reflect === "object" && typeof Reflect.metadata === "function") return Reflect.metadata(k, v);
};
var __param = (this && this.__param) || function (paramIndex, decorator) {
    return function (target, key) { decorator(target, key, paramIndex); }
};
Object.defineProperty(exports, "__esModule", { value: true });
exports.NanoConfirmController = void 0;
const common_1 = require("@nestjs/common");
const core_1 = require("@vendure/core");
const nano_core_1 = require("./nano-core");
const nano_payment_handler_1 = require("./nano-payment-handler");
/**
 * POST /nano/confirm {"orderCode": "...", "blockHash": "..."}
 *
 * Public on purpose: the handler settles only a block that pays this order's
 * exact amount to the shop's account with this order's representative, so a
 * caller can do nothing but trigger one node read.
 */
let NanoConfirmController = class NanoConfirmController {
    orderService;
    connection;
    paymentMethodService;
    constructor(orderService, connection, paymentMethodService) {
        this.orderService = orderService;
        this.connection = connection;
        this.paymentMethodService = paymentMethodService;
    }
    /**
     * Payment.method holds the code of the PaymentMethod the client chose (an admin may name it
     * anything), not the handler code. A payment is ours when its PaymentMethod, looked up the way
     * Vendure's own settlePayment looks it up (this channel, enabled), runs the Nano handler.
     */
    async isNanoPayment(ctx, payment) {
        try {
            const { paymentMethod } = await this.paymentMethodService.getMethodAndOperations(ctx, payment.method);
            return paymentMethod.handler?.code === nano_payment_handler_1.NANO_HANDLER_CODE;
        }
        catch {
            return false;
        }
    }
    async confirm(ctx, body) {
        let blockHash;
        try {
            blockHash = (0, nano_core_1.normalizeBlockHash)(body?.blockHash);
        }
        catch (error) {
            return { state: 'refused', reason: error.message };
        }
        if (typeof body?.orderCode !== 'string')
            return { state: 'refused', reason: 'orderCode is required.' };
        const order = await this.orderService.findOneByCode(ctx, body.orderCode, ['payments']);
        let payment;
        for (const p of order?.payments ?? []) {
            if (p.state === 'Authorized' && (await this.isNanoPayment(ctx, p))) {
                payment = p;
                break;
            }
        }
        if (!payment)
            return { state: 'refused', reason: 'No Authorized Nano payment for this order.' };
        payment.metadata = { ...payment.metadata, nanoBlockHash: blockHash };
        await this.connection.getRepository(ctx, core_1.Payment).save(payment, { reload: false });
        const result = await this.orderService.settlePayment(ctx, payment.id);
        if (!(result instanceof core_1.Payment)) {
            // SettlePaymentError: the handler kept the payment Authorized (pending or wrong block); it can be retried.
            if ('paymentErrorMessage' in result)
                return { state: 'Authorized', reason: result.paymentErrorMessage };
            return { state: 'refused', reason: result.message };
        }
        return { state: result.state, reason: result.state === 'Settled' ? undefined : result.errorMessage };
    }
};
exports.NanoConfirmController = NanoConfirmController;
__decorate([
    (0, common_1.Post)('confirm'),
    (0, common_1.HttpCode)(200),
    (0, core_1.Allow)(core_1.Permission.Public),
    (0, core_1.Transaction)(),
    __param(0, (0, core_1.Ctx)()),
    __param(1, (0, common_1.Body)()),
    __metadata("design:type", Function),
    __metadata("design:paramtypes", [core_1.RequestContext, Object]),
    __metadata("design:returntype", Promise)
], NanoConfirmController.prototype, "confirm", null);
exports.NanoConfirmController = NanoConfirmController = __decorate([
    (0, common_1.Controller)('nano'),
    __metadata("design:paramtypes", [core_1.OrderService,
        core_1.TransactionalConnection,
        core_1.PaymentMethodService])
], NanoConfirmController);
