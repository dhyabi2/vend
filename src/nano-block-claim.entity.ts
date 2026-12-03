import { Column, CreateDateColumn, Entity, PrimaryColumn } from 'typeorm';

/**
 * One row per Nano block that settled a Vendure payment. The block hash is the
 * primary key, so the database refuses a second payment for the same block,
 * from any server process and after any restart.
 */
@Entity('nano_block_claim')
export class NanoBlockClaim {
    @PrimaryColumn({ type: 'varchar', length: 64 })
    blockHash: string;

    /** `payment:<id>` of the Vendure payment the block settled. */
    @Column({ type: 'varchar', length: 255 })
    owner: string;

    @CreateDateColumn()
    createdAt: Date;
}
