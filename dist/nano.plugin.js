"use strict";
var __decorate = (this && this.__decorate) || function (decorators, target, key, desc) {
    var c = arguments.length, r = c < 3 ? target : desc === null ? desc = Object.getOwnPropertyDescriptor(target, key) : desc, d;
    if (typeof Reflect === "object" && typeof Reflect.decorate === "function") r = Reflect.decorate(decorators, target, key, desc);
    else for (var i = decorators.length - 1; i >= 0; i--) if (d = decorators[i]) r = (c < 3 ? d(r) : c > 3 ? d(target, key, r) : d(target, key)) || r;
    return c > 3 && r && Object.defineProperty(target, key, r), r;
};
Object.defineProperty(exports, "__esModule", { value: true });
exports.NanoPaymentPlugin = void 0;
const core_1 = require("@vendure/core");
const nano_block_claim_entity_1 = require("./nano-block-claim.entity");
const nano_confirm_controller_1 = require("./nano-confirm.controller");
const nano_payment_handler_1 = require("./nano-payment-handler");
/**
 * Adds the `nano` payment method handler, the `nano_block_claim` table and the
 * public POST /nano/confirm endpoint. Nothing is offered until an administrator
 * creates a payment method with this handler and its arguments.
 */
let NanoPaymentPlugin = class NanoPaymentPlugin {
};
exports.NanoPaymentPlugin = NanoPaymentPlugin;
exports.NanoPaymentPlugin = NanoPaymentPlugin = __decorate([
    (0, core_1.VendurePlugin)({
        imports: [core_1.PluginCommonModule],
        entities: [nano_block_claim_entity_1.NanoBlockClaim],
        controllers: [nano_confirm_controller_1.NanoConfirmController],
        configuration: config => {
            config.paymentOptions.paymentMethodHandlers.push(nano_payment_handler_1.nanoPaymentHandler);
            return config;
        },
        compatibility: '^3.0.0',
    })
], NanoPaymentPlugin);
