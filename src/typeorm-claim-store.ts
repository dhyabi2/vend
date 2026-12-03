import { RequestContext, TransactionalConnection } from '@vendure/core';

import { NanoBlockClaim } from './nano-block-claim.entity';
import { ClaimStore } from './nano-core';

/**
 * The `nano_block_claim` table as a {@link ClaimStore}. The insert ignores a
 * conflict instead of raising it (ON CONFLICT DO NOTHING / INSERT IGNORE /
 * INSERT OR IGNORE), so a lost race never aborts the surrounding transaction;
 * the row read back afterwards names the payment that holds the block.
 */
export class TypeOrmClaimStore implements ClaimStore {
    constructor(
        private readonly connection: TransactionalConnection,
        private readonly ctx: RequestContext,
    ) {}

    async claim(blockHash: string, owner: string): Promise<string> {
        const repository = this.connection.getRepository(this.ctx, NanoBlockClaim);
        await repository
            .createQueryBuilder()
            .insert()
            .into(NanoBlockClaim)
            .values({ blockHash, owner })
            .orIgnore()
            .execute();
        const row = await repository.findOne({ where: { blockHash } });
        if (!row) throw new Error('nano_block_claim row missing after insert for ' + blockHash);
        return row.owner;
    }
}
