<?php
/**
 * Part of omnipay-nano.
 *
 * @package OmnipayNano
 * @license MIT
 */

declare(strict_types=1);

namespace Omnipay\Nano\Core;

/**
 * ClaimStore over any PDO connection (SQLite, MySQL/MariaDB, PostgreSQL). Two tables: `<table>` keyed by block
 * hash (one block pays one order) and `<table>_orders` keyed by order (one order is paid once). The databases'
 * primary keys, not a prior read, decide; claims live as long as the database does.
 *
 * Call createTable() once (an install step); the gateway never creates tables on its own.
 */
final class PdoClaimStore implements ClaimStore
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $orders;

    /** @var callable fn(): int, seconds since the epoch */
    private $clock;

    /**
     * @param \PDO          $pdo   The application's connection.
     * @param string        $table Table name, letters, digits and underscore, at most 56 (the order table adds _orders).
     * @param callable|null $clock fn(): int; defaults to time(). Tests pass their own.
     */
    public function __construct(\PDO $pdo, string $table = 'nano_payment_claims', ?callable $clock = null)
    {
        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,55}$/', $table)) {
            throw new \InvalidArgumentException('A claim table name is 1 to 56 letters, digits and underscore.');
        }
        $this->pdo = $pdo;
        $this->table = $table;
        $this->orders = $table . '_orders';
        $this->clock = $clock ?? 'time';
    }

    /**
     * Run one statement whatever error mode the application's connection uses; a failure is an exception.
     *
     * @param string $sql
     * @param array  $args
     * @return \PDOStatement
     */
    private function run(string $sql, array $args): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if (false === $statement || false === $statement->execute($args)) {
            $info = false === $statement ? $this->pdo->errorInfo() : $statement->errorInfo();
            throw new \PDOException('Nano claim store: ' . (string) ($info[2] ?? 'statement failed'), 0);
        }

        return $statement;
    }

    /**
     * Whether a failed statement was an integrity constraint violation (SQLSTATE class 23).
     */
    private static function is_duplicate(?string $sqlstate): bool
    {
        return null !== $sqlstate && '23' === substr($sqlstate, 0, 2);
    }

    /**
     * Insert one row; false when its primary key is already taken, in any PDO error mode.
     *
     * @param string $sql
     * @param array  $args
     * @return bool
     */
    private function insert_once(string $sql, array $args): bool
    {
        $statement = $this->pdo->prepare($sql);
        if (false === $statement) {
            throw new \PDOException('Nano claim store: ' . (string) ($this->pdo->errorInfo()[2] ?? 'prepare failed'), 0);
        }
        try {
            $ok = $statement->execute($args);
        } catch (\PDOException $e) {
            // The primary key refused it (exception error mode).
            if (self::is_duplicate(is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : (string) $e->getCode())) {
                return false;
            }
            throw $e;
        }
        if (false === $ok) {
            // The same refusal in silent or warning error mode.
            if (self::is_duplicate($statement->errorInfo()[0] ?? null)) {
                return false;
            }
            throw new \PDOException('Nano claim store: ' . (string) ($statement->errorInfo()[2] ?? 'insert failed'), 0);
        }

        return 1 === $statement->rowCount();
    }

    /**
     * Create both tables if they do not exist. Portable SQL for SQLite, MySQL/MariaDB and PostgreSQL.
     */
    public function createTable(): void
    {
        $this->run(
            'CREATE TABLE IF NOT EXISTS ' . $this->table . ' ('
            . ' block_hash CHAR(64) NOT NULL PRIMARY KEY,'
            . ' order_key VARCHAR(191) NOT NULL,'
            . ' done SMALLINT NOT NULL DEFAULT 0,'
            . ' created_at BIGINT NOT NULL)',
            array()
        );
        $this->run(
            'CREATE TABLE IF NOT EXISTS ' . $this->orders . ' ('
            . ' order_key VARCHAR(191) NOT NULL PRIMARY KEY,'
            . ' block_hash CHAR(64) NOT NULL,'
            . ' done SMALLINT NOT NULL DEFAULT 0,'
            . ' created_at BIGINT NOT NULL)',
            array()
        );
    }

    public function find(string $hash): ?array
    {
        $statement = $this->run('SELECT order_key, done FROM ' . $this->table . ' WHERE block_hash = ?', array($hash));
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? array(
            'order_key' => (string) $row['order_key'],
            'done' => 1 === (int) $row['done'],
            'late' => 2 === (int) $row['done'],
        ) : null;
    }

    public function insert(string $hash, string $order_key): bool
    {
        return $this->insert_once(
            'INSERT INTO ' . $this->table . ' (block_hash, order_key, done, created_at) VALUES (?, ?, 0, ?)',
            array($hash, $order_key, ($this->clock)())
        );
    }

    public function order(string $order_key): ?array
    {
        $statement = $this->run('SELECT block_hash, done FROM ' . $this->orders . ' WHERE order_key = ?', array($order_key));
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? array(
            'block_hash' => (string) $row['block_hash'],
            'done' => 1 === (int) $row['done'],
        ) : null;
    }

    public function take_order(string $order_key, string $hash): bool
    {
        return $this->insert_once(
            'INSERT INTO ' . $this->orders . ' (order_key, block_hash, done, created_at) VALUES (?, ?, 0, ?)',
            array($order_key, $hash, ($this->clock)())
        );
    }

    public function mark_done(string $hash): void
    {
        $this->run('UPDATE ' . $this->table . ' SET done = 1 WHERE block_hash = ?', array($hash));
        $this->run('UPDATE ' . $this->orders . ' SET done = 1 WHERE block_hash = ?', array($hash));
    }

    public function mark_late(string $hash, string $order_key): void
    {
        // done: 0 = claimed, 1 = completed, 2 = late duplicate (another block holds the order's slot).
        $this->run(
            'UPDATE ' . $this->table . ' SET done = 2 WHERE block_hash = ? AND order_key = ? AND done = 0',
            array($hash, $order_key)
        );
    }
}
