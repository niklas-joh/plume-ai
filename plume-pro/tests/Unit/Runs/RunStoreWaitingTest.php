<?php
/**
 * Unit tests for the cached count behind the menu badge.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Plume\Pro\Runs\RunStore;
use PHPUnit\Framework\TestCase;

/**
 * Covers RunStore::count_waiting() and when its cached answer is dropped.
 */
class RunStoreWaitingTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string,mixed> Stored options. */
	private array $options = [];

	/** @var \Mockery\MockInterface Database stand-in. */
	private $wpdb;

	/** @var mixed The $wpdb that was there before. */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options       = [];
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = Mockery::mock( 'stdClass' );
		$this->wpdb->prefix  = 'wp_';
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql ): string => $sql );
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'get_option' )->alias(
			fn( string $key, $fallback = false ) => array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $fallback
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ): bool {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $key ): bool {
				unset( $this->options[ $key ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_second_look_reads_no_database(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( '3' );
		$store = new RunStore();

		$this->assertSame( 3, $store->count_waiting( null ) );
		$this->assertSame( 3, $store->count_waiting( null ) );
	}

	public function test_each_person_has_their_own_count(): void {
		$this->wpdb->shouldReceive( 'get_var' )->twice()->andReturn( '3', '1' );
		$store = new RunStore();

		$this->assertSame( 3, $store->count_waiting( null ) );
		$this->assertSame( 1, $store->count_waiting( 7 ) );
		$this->assertSame( 3, $store->count_waiting( null ) );
		$this->assertSame( 1, $store->count_waiting( 7 ) );
	}

	public function test_an_old_count_is_read_again(): void {
		$this->options[ RunStore::WAITING_OPTION ] = [
			'all' => [
				'count' => 9,
				'until' => time() - 1,
			],
		];
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( '2' );

		$this->assertSame( 2, ( new RunStore() )->count_waiting( null ) );
	}

	public function test_a_failed_query_is_not_remembered(): void {
		$this->wpdb->shouldReceive( 'get_var' )->twice()->andReturn( null, '4' );
		$store = new RunStore();

		$this->assertSame( 0, $store->count_waiting( null ) );
		$this->assertSame( 4, $store->count_waiting( null ) );
	}

	public function test_deciding_a_proposal_drops_the_counts(): void {
		$this->wpdb->shouldReceive( 'get_var' )->twice()->andReturn( '2', '1' );
		$this->wpdb->shouldReceive( 'update' )->once()->andReturn( 1 );
		$store = new RunStore();

		$this->assertSame( 2, $store->count_waiting( null ) );
		$this->assertTrue( $store->reject_proposal( 5, 1 ) );
		$this->assertSame( 1, $store->count_waiting( null ) );
	}

	public function test_a_change_that_touches_no_row_keeps_the_counts(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( '2' );
		$this->wpdb->shouldReceive( 'update' )->once()->andReturn( 0 );
		$store = new RunStore();

		$this->assertSame( 2, $store->count_waiting( null ) );
		$this->assertFalse( $store->reject_proposal( 5, 1 ) );
		$this->assertSame( 2, $store->count_waiting( null ) );
	}
}
