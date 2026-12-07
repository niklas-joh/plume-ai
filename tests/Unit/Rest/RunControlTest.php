<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Rest;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Rest\RunControl;
use PHPUnit\Framework\TestCase;

/**
 * Run ownership, the Stop flag, and reading that flag past the in-request options cache.
 *
 * get_transient() is emulated the way core reads it without an external object cache:
 * notoptions first, then the options cache, then the database (which fills the cache).
 */
class RunControlTest extends TestCase {

	private const RUN = '0b7e3c1a-1111-4222-8333-944455556666';

	/** @var array<string, mixed> Rows in wp_options. */
	private array $db = [];

	/** @var array<string, mixed> The 'options' cache group. */
	private array $cache = [];

	private bool $external_cache = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_using_ext_object_cache' )->alias( fn() => $this->external_cache );
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => 'options' === $group && array_key_exists( $key, $this->cache ) ? $this->cache[ $key ] : false );
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value, $group = '' ) {
				$this->cache[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group = '' ) {
				unset( $this->cache[ $key ] );
				return true;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->db[ '_transient_' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $key ) {
				unset( $this->db[ '_transient_' . $key ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				$option     = '_transient_' . $key;
				$notoptions = $this->cache['notoptions'] ?? [];
				if ( isset( $notoptions[ $option ] ) ) {
					return false;
				}
				if ( array_key_exists( $option, $this->cache ) ) {
					return $this->cache[ $option ];
				}
				if ( ! array_key_exists( $option, $this->db ) ) {
					$notoptions[ $option ]     = true;
					$this->cache['notoptions'] = $notoptions;
					return false;
				}
				$this->cache[ $option ] = $this->db[ $option ];
				return $this->db[ $option ];
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_owner_can_stop_a_run(): void {
		RunControl::open( self::RUN, 7, 'chat' );
		$this->assertSame( RunControl::STOPPED, RunControl::request_stop( self::RUN, 7 ) );
		$this->assertTrue( RunControl::stop_requested( self::RUN ) );
	}

	public function test_another_user_cannot_stop_a_run(): void {
		RunControl::open( self::RUN, 7, 'chat' );
		$this->assertSame( RunControl::FORBIDDEN, RunControl::request_stop( self::RUN, 8 ) );
		$this->assertFalse( RunControl::stop_requested( self::RUN ) );
	}

	public function test_an_unknown_run_is_not_found(): void {
		$this->assertSame( RunControl::NOT_FOUND, RunControl::request_stop( self::RUN, 7 ) );
	}

	public function test_a_closed_run_can_no_longer_be_stopped(): void {
		RunControl::open( self::RUN, 7, 'chat' );
		RunControl::close( self::RUN );
		$this->assertSame( RunControl::NOT_FOUND, RunControl::request_stop( self::RUN, 7 ) );
	}

	public function test_the_running_request_sees_a_flag_set_after_its_first_miss(): void {
		RunControl::open( self::RUN, 7, 'chat' );
		// The long request polls once and misses: core caches the miss in notoptions.
		$this->assertFalse( RunControl::stop_requested( self::RUN ) );
		$this->assertArrayHasKey( '_transient_plume_run_stop_' . self::RUN, $this->cache['notoptions'] );

		// The Stop request (another PHP process) writes the flag straight to the database.
		$this->db[ '_transient_plume_run_stop_' . self::RUN ] = 1;

		$this->assertTrue( RunControl::stop_requested( self::RUN ) );
	}

	public function test_without_the_bypass_the_cached_miss_would_hide_the_flag(): void {
		// Control for the test above: core's own read keeps answering from notoptions.
		$this->assertFalse( get_transient( 'plume_run_stop_' . self::RUN ) );
		$this->db[ '_transient_plume_run_stop_' . self::RUN ] = 1;
		$this->assertFalse( get_transient( 'plume_run_stop_' . self::RUN ) );
	}

	public function test_a_stale_cached_value_is_dropped_before_the_read(): void {
		$this->cache[ '_transient_plume_run_stop_' . self::RUN ] = false;
		$this->db[ '_transient_plume_run_stop_' . self::RUN ]    = 1;
		$this->assertTrue( RunControl::stop_requested( self::RUN ) );
	}

	public function test_an_external_object_cache_is_left_alone(): void {
		$this->external_cache = true;
		Functions\expect( 'wp_cache_delete' )->never();
		Functions\expect( 'wp_cache_set' )->never();
		$this->assertFalse( RunControl::stop_requested( self::RUN ) );
	}

	public function test_only_run_control_names_the_stop_flag(): void {
		$root  = dirname( __DIR__, 3 ) . '/includes';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$found = [];
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() && str_contains( (string) file_get_contents( $file->getPathname() ), 'plume_run_stop_' ) ) {
				$found[] = substr( $file->getPathname(), strlen( $root ) + 1 );
			}
		}
		$this->assertSame( [ 'Rest/RunControl.php' ], $found );
	}
}
