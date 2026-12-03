import { RequestContext, TransactionalConnection } from '@vendure/core';
import { ClaimStore } from './nano-core';
/**
 * The `nano_block_claim` table as a {@link ClaimStore}. The insert ignores a
 * conflict instead of raising it (ON CONFLICT DO NOTHING / INSERT IGNORE /
 * INSERT OR IGNORE), so a lost race never aborts the surrounding transaction;
 * the row read back afterwards names the payment that holds the block.
 */
export declare class TypeOrmClaimStore implements ClaimStore {
    private readonly connection;
    private readonly ctx;
    constructor(connection: TransactionalConnection, ctx: RequestContext);
    claim(blockHash: string, owner: string): Promise<string>;
}
