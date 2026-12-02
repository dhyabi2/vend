<?php
/**
 * The Nano checks that need no WordPress, no database and no network.
 *
 * @package NanoPaymentsWC
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace NanoPaymentsWC\Tests;

use NanoPaymentsWC\Address;
use NanoPaymentsWC\Amount;
use NanoPaymentsWC\Binding;
use NanoPaymentsWC\Blake2b;
use NanoPaymentsWC\ClaimStore;
use NanoPaymentsWC\Settlement;
use NanoPaymentsWC\Verifier;
use PHPUnit\Framework\TestCase;

/**
 * A ClaimStore over a shared array, so a second instance stands for the store after a restart.
 */
final class ArrayClaims implements ClaimStore {
	/**
	 * Constructor.
	 *
	 * @param \ArrayObject $rows Rows by hash, shared between instances.
	 */
	public function __construct( private \ArrayObject $rows ) {
	}

	public function find( string $hash ): ?array {
		return $this->rows[ $hash ] ?? null;
	}

	public function insert( string $hash, string $order_key, int $order_id ): bool {
		if ( isset( $this->rows[ $hash ] ) ) {
			return false;
		}
		$this->rows[ $hash ] = array(
			'order_key' => $order_key,
			'done'      => false,
			'taken_at'  => null,
		);
		return true;
	}

	public function take( string $hash, string $order_key ): bool {
		$row = $this->rows[ $hash ] ?? null;
		if ( null === $row || $row['order_key'] !== $order_key || $row['done'] ) {
			return false;
		}
		$taken = $row['taken_at'] ?? null;
		if ( null !== $taken && $taken > time() - self::LEASE_SECONDS ) {
			return false;
		}
		$row['taken_at']     = time();
		$this->rows[ $hash ] = $row;
		return true;
	}

	public function mark_done( string $hash ): void {
		$row                 = $this->rows[ $hash ];
		$row['done']         = true;
		$this->rows[ $hash ] = $row;
	}
}

final class NanoTest extends TestCase {
	private const GENESIS     = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
	private const GENESIS_KEY = 'E89208DD038FBB269987689621D52292AE9C35941A7484756ECCED92A65093BA';
	private const BURN        = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';
	private const TEN_XNO     = '10000000000000000000000000000000';
	/** Binding for order 7, key wc_order_Ab12Cd34Ef56, GENESIS, TEN_XNO - computed independently with Python hashlib. */
	private const REP  = 'nano_1qcobki7ihiadpgxbd3uojb9bqk4ek681zaeswmot9fd4hfjxhfqik41e1j5';
	private const HASH = '991CF190094C00F0B68E2E5F75F6BEE95A2E0BD93CEAA4A6734DB9F19B728948';

	private function key( int $id = 7 ): string {
		return Binding::order_key( $id, 'wc_order_Ab12Cd34Ef56' );
	}

	private function quote(): array {
		return Binding::quote( '12.50', 'EUR', "EUR 0.8\nUSD 1", self::GENESIS, $this->key() );
	}

	private function block( array $change = array() ): array {
		$block = array(
			'block_account' => self::BURN,
			'amount'        => self::TEN_XNO,
			'confirmed'     => 'true',
			'subtype'       => 'send',
			'contents'      => array(
				'type'            => 'state',
				'link_as_account' => self::GENESIS,
				'representative'  => self::REP,
			),
		);
		foreach ( $change as $field => $value ) {
			$block[ $field ] = is_array( $value ) ? array_merge( $block[ $field ], $value ) : $value;
		}
		return $block;
	}

	private function settlement( \ArrayObject $rows, ?array $block, int &$reads = 0 ): Settlement {
		return new Settlement(
			new ArrayClaims( $rows ),
			function ( string $hash ) use ( $block, &$reads ): ?array {
				++$reads;
				return $block;
			}
		);
	}

	public function test_blake2b_matches_the_rfc7693_vector_for_abc(): void {
		$this->assertSame(
			'ba80a53f981c4d0d6a2797b69f12f6e94c212f14685ac4b74b12bb6fdbffa2d1'
			. '7d87c5392aab792dc252d5de4533cc9518d38aa8dbf1925ab92386edd4009923',
			bin2hex( Blake2b::hash( 'abc', 64 ) )
		);
	}

	public function test_address_round_trip_and_checksum(): void {
		$this->assertSame( self::GENESIS_KEY, Address::public_key( self::GENESIS ) );
		$this->assertSame( self::GENESIS, Address::from_public_key( self::GENESIS_KEY ) );
		$this->assertTrue( Address::matches( self::GENESIS, 'xrb_' . substr( self::GENESIS, 5 ) ) );
		$typo = substr( self::GENESIS, 0, -1 ) . '4';
		$this->assertFalse( Address::is_valid( $typo ) );
	}

	public function test_raw_is_derived_exactly_from_total_and_rate(): void {
		$this->assertSame( self::TEN_XNO, Amount::raw_for_price( '12.50', '0.8' ) );
		$this->assertSame( '300000000000000000000000000000', Amount::raw_for_price( '0.1', '3' ) );
		$this->assertSame( Amount::xno_to_raw( '0.3' ), Amount::raw_for_price( '0.10', '3' ) );
	}

	public function test_a_total_with_more_than_four_places_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		Amount::raw_for_price( '1.00001', '1' );
	}

	public function test_order_key_needs_id_and_wc_key(): void {
		$this->assertSame( 'woocommerce-order:7:wc_order_Ab12Cd34Ef56', $this->key() );
		$this->expectException( \InvalidArgumentException::class );
		Binding::order_key( 7, "wc_order_x'; DROP" );
	}

	public function test_binding_matches_the_independent_vector_and_changes_with_each_input(): void {
		$this->assertSame( self::REP, Binding::representative( $this->key(), self::GENESIS, self::TEN_XNO ) );
		$reps = array(
			self::REP,
			Binding::representative( $this->key( 8 ), self::GENESIS, self::TEN_XNO ),
			Binding::representative( Binding::order_key( 7, 'wc_order_other' ), self::GENESIS, self::TEN_XNO ),
			Binding::representative( $this->key(), self::BURN, self::TEN_XNO ),
			Binding::representative( $this->key(), self::GENESIS, '10000000000000000000000000000001' ),
		);
		$this->assertSame( 5, count( array_unique( $reps ) ) );
	}

	public function test_quote_and_rates(): void {
		$quote = $this->quote();
		$this->assertSame( self::TEN_XNO, $quote['raw'] );
		$this->assertSame( '10', $quote['xno'] );
		$this->assertSame( self::REP, $quote['representative'] );
		$this->assertSame( array( 'EUR' => '0.8', 'USD' => '1.25' ), Binding::parse_rates( "EUR 0.8\r\n\nUSD=1.25\n" ) );
	}

	public function test_quote_refuses_a_currency_without_rate(): void {
		$this->expectException( \InvalidArgumentException::class );
		Binding::quote( '12.50', 'GBP', 'EUR 0.8', self::GENESIS, $this->key() );
	}

	public function test_node_url_must_be_https_or_local(): void {
		$this->assertTrue( Binding::is_node_url( 'https://node.example/rpc' ) );
		$this->assertTrue( Binding::is_node_url( 'http://127.0.0.1:7076' ) );
		$this->assertFalse( Binding::is_node_url( 'http://node.example/rpc' ) );
		$this->assertFalse( Binding::is_node_url( 'https://user:pw@node.example/' ) );
		$this->assertFalse( Binding::is_node_url( 'file:///etc/passwd' ) );
	}

	public function test_each_failed_check_names_its_reason(): void {
		$cases = array(
			'unconfirmed'   => array( 'confirmed' => 'false' ),
			'not_send'      => array( 'subtype' => 'receive' ),
			'bad_amount'    => array( 'amount' => '10.5' ),
			'wrong_account' => array( 'contents' => array( 'link_as_account' => self::BURN ) ),
			'underpaid'     => array( 'amount' => '9999999999999999999999999999999' ),
			'not_bound'     => array( 'contents' => array( 'representative' => self::GENESIS ) ),
		);
		foreach ( $cases as $reason => $change ) {
			$this->assertSame( $reason, Verifier::refusal( $this->block( $change ), self::GENESIS, self::TEN_XNO, self::REP ), $reason );
		}
		$this->assertSame( '', Verifier::refusal( $this->block(), self::GENESIS, self::TEN_XNO, self::REP ) );
	}

	public function test_node_errors_are_not_blocks(): void {
		$this->assertSame( null, Verifier::parse_block_info( '{"error":"Block not found"}' ) );
		$this->assertSame( null, Verifier::parse_block_info( 'not json' ) );
		$this->assertSame( 'send', Verifier::parse_block_info( json_encode( $this->block() ) )['subtype'] );
	}

	public function test_a_bound_confirmed_send_pays_and_is_claimed(): void {
		$rows   = new \ArrayObject();
		$result = $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), strtolower( self::HASH ) );
		$this->assertSame( 'paid', $result['status'] );
		$this->assertSame( self::HASH, $result['hash'] );
		$this->assertSame( $this->key(), $rows[ self::HASH ]['order_key'] );
	}

	public function test_a_block_that_paid_one_order_is_refused_for_another_after_a_restart(): void {
		$rows = new \ArrayObject();
		$this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH );
		( new ArrayClaims( $rows ) )->mark_done( self::HASH );

		// A fresh store and settlement over the same rows: what a restarted PHP process sees in the table.
		$other  = Binding::order_key( 8, 'wc_order_Ab12Cd34Ef56' );
		$quote8 = Binding::quote( '12.50', 'EUR', 'EUR 0.8', self::GENESIS, $other );
		$reads  = 0;
		$result = $this->settlement( $rows, $this->block( array( 'contents' => array( 'representative' => $quote8['representative'] ) ) ), $reads )
			->settle( 8, $other, $quote8, self::HASH );
		$this->assertSame( 'refused', $result['status'] );
		$this->assertSame( 'used', $result['reason'] );
		$this->assertSame( 0, $reads );
	}

	public function test_resubmitting_the_same_block_for_the_same_order_is_a_repeat(): void {
		$rows = new \ArrayObject();
		$this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH );
		( new ArrayClaims( $rows ) )->mark_done( self::HASH );
		$this->assertSame( 'repeat', $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH )['status'] );
	}

	public function test_a_claim_left_before_completion_resumes_for_its_own_order_only(): void {
		$rows = new \ArrayObject();
		$this->assertSame( 'paid', $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH )['status'] );
		// No mark_done: the process stopped between the take and payment_complete(). Inside the lease it is held.
		$this->assertSame( 'in_progress', $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH )['reason'] );
		// After the lease, the same order resumes.
		$row             = $rows[ self::HASH ];
		$row['taken_at'] = time() - ClaimStore::LEASE_SECONDS - 1;
		$rows[ self::HASH ] = $row;
		$this->assertSame( 'paid', $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH )['status'] );
		$this->assertSame( 'used', Verifier::claim_state( $rows[ self::HASH ], 'woocommerce-order:8:wc_order_x' ) );
	}

	public function test_two_racing_requests_for_the_same_order_complete_it_once(): void {
		$rows  = new \ArrayObject();
		$stale = new class( $rows ) implements ClaimStore {
			public function __construct( private \ArrayObject $rows ) {
			}
			public function find( string $hash ): ?array {
				return null; // Read before the other request inserted.
			}
			public function insert( string $hash, string $order_key, int $order_id ): bool {
				return ( new ArrayClaims( $this->rows ) )->insert( $hash, $order_key, $order_id );
			}
			public function take( string $hash, string $order_key ): bool {
				return ( new ArrayClaims( $this->rows ) )->take( $hash, $order_key );
			}
			public function mark_done( string $hash ): void {
			}
		};
		$block  = $this->block();
		$first  = ( new Settlement( $stale, fn ( string $h ): ?array => $block ) )->settle( 7, $this->key(), $this->quote(), self::HASH );
		$second = ( new Settlement( $stale, fn ( string $h ): ?array => $block ) )->settle( 7, $this->key(), $this->quote(), self::HASH );
		$this->assertSame( array( 'paid', 'repeat' ), array( $first['status'], $second['status'] ) );
	}

	public function test_two_racing_requests_that_both_find_the_claim_open_complete_it_once(): void {
		// Both requests read the claim as open (state 'new' then 'resume', or both 'resume'); only one take wins.
		$rows   = new \ArrayObject();
		$first  = $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH );
		$second = $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH );
		$this->assertSame( 'paid', $first['status'] );
		$this->assertSame( 'repeat', $second['status'] );
		$this->assertSame( 'in_progress', $second['reason'] );
	}

	public function test_the_insert_race_lost_to_the_same_order_does_not_pay_twice(): void {
		// Our find() saw no claim; the other request for order 7 inserted and took it before our insert().
		$rows   = new \ArrayObject();
		$key    = $this->key();
		$racing = new class( $rows, $key ) implements ClaimStore {
			public function __construct( private \ArrayObject $rows, private string $key ) {
			}
			public function find( string $hash ): ?array {
				return $this->rows[ $hash ] ?? null;
			}
			public function insert( string $hash, string $order_key, int $order_id ): bool {
				$this->rows[ $hash ] = array(
					'order_key' => $this->key,
					'done'      => false,
					'taken_at'  => time(),
				);
				return false;
			}
			public function take( string $hash, string $order_key ): bool {
				return false;
			}
			public function mark_done( string $hash ): void {
			}
		};
		$block  = $this->block();
		$result = ( new Settlement( $racing, fn ( string $h ): ?array => $block ) )->settle( 7, $key, $this->quote(), self::HASH );
		$this->assertSame( 'repeat', $result['status'] );
	}

	public function test_a_completed_claim_cannot_be_taken_again(): void {
		$rows   = new \ArrayObject();
		$claims = new ArrayClaims( $rows );
		$this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), self::HASH );
		$claims->mark_done( self::HASH );
		$this->assertFalse( $claims->take( self::HASH, $this->key() ) );
		$this->assertFalse( $claims->take( 'F' . substr( self::HASH, 1 ), $this->key() ) );
	}

	public function test_losing_the_insert_race_to_another_order_is_refused(): void {
		$rows   = new \ArrayObject();
		$racing = new class( $rows ) implements ClaimStore {
			public function __construct( private \ArrayObject $rows ) {
			}
			public function find( string $hash ): ?array {
				return $this->rows[ $hash ] ?? null;
			}
			public function take( string $hash, string $order_key ): bool {
				return false;
			}
			public function insert( string $hash, string $order_key, int $order_id ): bool {
				// Another request for order 8 inserted the same hash after our find().
				$this->rows[ $hash ] = array(
					'order_key' => 'woocommerce-order:8:wc_order_z',
					'done'      => false,
				);
				return false;
			}
			public function mark_done( string $hash ): void {
			}
		};
		$block  = $this->block();
		$result = ( new Settlement( $racing, fn ( string $h ): ?array => $block ) )->settle( 7, $this->key(), $this->quote(), self::HASH );
		$this->assertSame( 'used', $result['reason'] );
	}

	public function test_refusals_before_any_claim(): void {
		$rows = new \ArrayObject();
		$this->assertSame( 'bad_hash', $this->settlement( $rows, $this->block() )->settle( 7, $this->key(), $this->quote(), 'abc' )['reason'] );
		$this->assertSame( 'no_block', $this->settlement( $rows, null )->settle( 7, $this->key(), $this->quote(), self::HASH )['reason'] );
		$this->assertSame( 'underpaid', $this->settlement( $rows, $this->block( array( 'amount' => '1' ) ) )->settle( 7, $this->key(), $this->quote(), self::HASH )['reason'] );
		$this->assertSame( 0, count( $rows ) );
	}

	public function test_a_tampered_stored_quote_is_refused(): void {
		$quote        = $this->quote();
		$quote['raw'] = '1';
		$rows         = new \ArrayObject();
		$this->assertSame( 'bad_quote', $this->settlement( $rows, $this->block( array( 'amount' => '1' ) ) )->settle( 7, $this->key(), $quote, self::HASH )['reason'] );
	}
}
