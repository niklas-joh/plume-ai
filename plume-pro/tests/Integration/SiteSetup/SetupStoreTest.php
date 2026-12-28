<?php
/**
 * Integration tests: the store of the new site set-up and its lock.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\SetupStore;

/**
 * On real options, which is where the lock lives.
 *
 * @group integration
 */
class SetupStoreTest extends \WP_UnitTestCase {

	public function test_a_change_made_by_another_request_is_read_past_the_cache(): void {
		global $wpdb;
		SetupStore::save( SetupStore::blank( 1 ) );
		$setup            = SetupStore::read();
		$setup['version'] = 7;
		// Written behind this request's cache, as another request would.
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $setup ) ], [ 'option_name' => SetupStore::OPTION ] );

		$this->assertSame( 7, SetupStore::read()['version'] );
	}

	public function test_a_button_does_not_wait_for_a_busy_lock(): void {
		$got = SetupStore::locked( static fn() => SetupStore::locked( static fn() => 'inside' ) );

		$this->assertWPError( $got );
		$this->assertSame( 'plume_setup_busy', $got->get_error_code() );
		$this->assertSame( 'free', SetupStore::locked( static fn() => 'free' ), 'Released afterwards.' );
	}

	public function test_work_that_must_not_be_lost_waits_until_a_dead_lock_runs_out(): void {
		update_option( SetupStore::LOCK . '.lock', time() - SetupStore::RELEASE + 2, false );
		$started = time();

		$this->assertSame( 'stored', SetupStore::locked( static fn() => 'stored', true ) );
		$this->assertGreaterThanOrEqual( 2, time() - $started );
	}

	public function test_the_lock_is_released_when_the_work_fails(): void {
		try {
			SetupStore::locked( static fn() => throw new \RuntimeException( 'No.' ) );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'No.', $e->getMessage() );
		}

		$this->assertSame( 1, SetupStore::locked( static fn() => 1 ) );
	}
}
