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
Object.defineProperty(exports, "__esModule", { value: true });
exports.NanoBlockClaim = void 0;
const typeorm_1 = require("typeorm");
/**
 * One row per Nano block that settled a Vendure payment. The block hash is the
 * primary key, so the database refuses a second payment for the same block,
 * from any server process and after any restart.
 */
let NanoBlockClaim = class NanoBlockClaim {
    blockHash;
    /** `payment:<id>` of the Vendure payment the block settled. */
    owner;
    createdAt;
};
exports.NanoBlockClaim = NanoBlockClaim;
__decorate([
    (0, typeorm_1.PrimaryColumn)({ type: 'varchar', length: 64 }),
    __metadata("design:type", String)
], NanoBlockClaim.prototype, "blockHash", void 0);
__decorate([
    (0, typeorm_1.Column)({ type: 'varchar', length: 255 }),
    __metadata("design:type", String)
], NanoBlockClaim.prototype, "owner", void 0);
__decorate([
    (0, typeorm_1.CreateDateColumn)(),
    __metadata("design:type", Date)
], NanoBlockClaim.prototype, "createdAt", void 0);
exports.NanoBlockClaim = NanoBlockClaim = __decorate([
    (0, typeorm_1.Entity)('nano_block_claim')
], NanoBlockClaim);
