<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;
use Plume\Runs\RunRetention;

class RunRetentionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_register_hooks_the_job_the_schedule_and_the_user_clean_up(): void {
		RunRetention::register();

		$this->assertNotFalse( has_action( 'init', [ RunRetention::class, 'maybe_schedule' ] ) );
		$this->assertNotFalse( has_action( RunRetention::CRON_HOOK, [ RunRetention::class, 'run' ] ) );
		$this->assertNotFalse( has_action( 'delete_user', [ RunRetention::class, 'on_delete_user' ] ) );
	}

	public function test_the_cron_hook_name_matches_the_one_uninstall_clears(): void {
		$this->assertSame( 'plume_runs_housekeeping', RunRetention::CRON_HOOK );
		$this->assertStringContainsString( "wp_clear_scheduled_hook( 'plume_runs_housekeeping' )", (string) file_get_contents( dirname( __DIR__, 3 ) . '/uninstall.php' ) );
	}

	public function test_a_user_id_that_is_not_positive_does_nothing(): void {
		// No database is touched: a wpdb call here would fail the test.
		RunRetention::on_delete_user( 0 );
		RunRetention::on_delete_user( '-1' );
		$this->addToAssertionCount( 1 );
	}
}
