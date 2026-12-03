/**
 * One row per Nano block that settled a Vendure payment. The block hash is the
 * primary key, so the database refuses a second payment for the same block,
 * from any server process and after any restart.
 */
export declare class NanoBlockClaim {
    blockHash: string;
    /** `payment:<id>` of the Vendure payment the block settled. */
    owner: string;
    createdAt: Date;
}
