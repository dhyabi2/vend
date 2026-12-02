<?php
/**
 * The claims table: one row per block hash that paid an order.
 *
 * @package NanoPaymentsWC
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

/**
 * ClaimStore on a table whose primary key is the block hash. INSERT IGNORE on the key is the settle-once guard:
 * it holds across restarts and between two racing requests, which order meta alone would not. The column done is
 * 0 (claimed), 2 (taken by a request completing the order) or 1 (completed); take() moves 0 to 2, or retakes a 2
 * older than the lease, in one conditional UPDATE.
 */
class Nano_Claim_Table implements \NanoPaymentsWC\ClaimStore {
	/** Schema version stored in an option. */
	private const SCHEMA = '2';

	/**
	 * The table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nano_payment_claims';
	}

	/**
	 * Create or update the table.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  block_hash char(64) NOT NULL,
  order_key varchar(191) NOT NULL,
  order_id bigint(20) unsigned NOT NULL,
  done tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  taken_at datetime DEFAULT NULL,
  PRIMARY KEY  (block_hash),
  KEY order_id (order_id)
) {$collate};"
		);
		update_option( 'nano_payments_wc_schema', self::SCHEMA, false );
	}

	/**
	 * Install the table when the stored schema version differs (updates that skip activation).
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( self::SCHEMA !== get_option( 'nano_payments_wc_schema' ) ) {
			self::install();
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $hash Block hash.
	 * @return array|null
	 */
	public function find( string $hash ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, read at settle time only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT order_key, done FROM {$table} WHERE block_hash = %s", $hash ), ARRAY_A );

		return is_array( $row ) ? array(
			'order_key' => (string) $row['order_key'],
			'done'      => 1 === (int) $row['done'],
		) : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $hash Block hash.
	 * @param string $order_key Order key.
	 * @param int    $order_id Order id.
	 * @return bool
	 */
	public function insert( string $hash, string $order_key, int $order_id ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the primary key must decide, not a prior read.
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (block_hash, order_key, order_id, done, created_at) VALUES (%s, %s, %d, 0, %s)", $hash, $order_key, $order_id, gmdate( 'Y-m-d H:i:s' ) ) );

		return 1 === $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $hash Block hash.
	 * @param string $order_key Order key.
	 * @return bool
	 */
	public function take( string $hash, string $order_key ): bool {
		global $wpdb;
		$table = self::table();
		$now   = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the row count of one UPDATE must decide, not a prior read.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET done = 2, taken_at = %s WHERE block_hash = %s AND order_key = %s AND ( done = 0 OR ( done = 2 AND ( taken_at IS NULL OR taken_at < %s ) ) )", gmdate( 'Y-m-d H:i:s', $now ), $hash, $order_key, gmdate( 'Y-m-d H:i:s', $now - self::LEASE_SECONDS ) ) );
		if ( false === $rows && function_exists( 'wc_get_logger' ) ) {
			// A database error (e.g. the schema-2 column is missing) is not a lost race: say so in the WooCommerce log.
			wc_get_logger()->error( 'Nano claim take failed: ' . $wpdb->last_error, array( 'source' => 'nano-payments-for-woocommerce' ) );
		}

		return 1 === $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $hash Block hash.
	 * @return void
	 */
	public function mark_done( string $hash ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table(), array( 'done' => 1 ), array( 'block_hash' => $hash ), array( '%d' ), array( '%s' ) );
	}
}
