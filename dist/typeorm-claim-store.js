"use strict";
Object.defineProperty(exports, "__esModule", { value: true });
exports.TypeOrmClaimStore = void 0;
const nano_block_claim_entity_1 = require("./nano-block-claim.entity");
/**
 * The `nano_block_claim` table as a {@link ClaimStore}. The insert ignores a
 * conflict instead of raising it (ON CONFLICT DO NOTHING / INSERT IGNORE /
 * INSERT OR IGNORE), so a lost race never aborts the surrounding transaction;
 * the row read back afterwards names the payment that holds the block.
 */
class TypeOrmClaimStore {
    connection;
    ctx;
    constructor(connection, ctx) {
        this.connection = connection;
        this.ctx = ctx;
    }
    async claim(blockHash, owner) {
        const repository = this.connection.getRepository(this.ctx, nano_block_claim_entity_1.NanoBlockClaim);
        await repository
            .createQueryBuilder()
            .insert()
            .into(nano_block_claim_entity_1.NanoBlockClaim)
            .values({ blockHash, owner })
            .orIgnore()
            .execute();
        const row = await repository.findOne({ where: { blockHash } });
        if (!row)
            throw new Error('nano_block_claim row missing after insert for ' + blockHash);
        return row.owner;
    }
}
exports.TypeOrmClaimStore = TypeOrmClaimStore;
