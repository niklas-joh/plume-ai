<?php
/**
 * Integration test for the warning about an open background job.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\Schema;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Runs on a real database, because the open job is found by a query on the stored state.
 *
 * @since NEXT_VERSION
 */
class OpenJobNoticeTest extends IntegrationTestCase {

	/**
	 * Start from no runs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'runs' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Restore what the store writes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( RunStore::USED_OPTION );
		parent::tear_down();
	}

	/**
	 * What an add-on prints where the connection can be changed.
	 *
	 * @return string
	 */
	private function printed(): string {
		ob_start();
		do_action( 'plume_connection_choice' );
		return (string) ob_get_clean();
	}

	/**
	 * An administrator is warned while a live run holds a job, and not before or after.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_administrator_is_warned_while_a_job_is_open(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		$store = new RunStore();
		$run   = $store->create( 'plan-my-week', $admin, 10, 'now', '' );
		$this->assertSame( '', $this->printed(), 'A run without a job has nothing to lose.' );

		$store->update( $run, [ 'state' => [ 'job' => 'job_1' ] ] );
		$this->assertStringContainsString( 'still waiting on Plume', $this->printed() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( '', $this->printed() );

		wp_set_current_user( $admin );
		$store->update( $run, [ 'status' => RunStore::DONE ] );
		$this->assertSame( '', $this->printed() );
	}
}
