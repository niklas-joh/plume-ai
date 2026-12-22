<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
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

		$this->assertNotFalse( has_action( 'admin_init', [ RunRetention::class, 'maybe_schedule' ] ) );
		$this->assertFalse( has_action( 'init', [ RunRetention::class, 'maybe_schedule' ] ), 'Front-end requests do no scheduling work.' );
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

	public function test_the_retention_days_default_to_90(): void {
		$this->assertSame( 90, RunRetention::retention_days() );
		$this->assertSame( RunRetention::DEFAULT_RETENTION_DAYS, RunRetention::retention_days() );
	}

	public function test_the_retention_days_honour_the_filter_and_never_drop_below_one(): void {
		Functions\when( 'apply_filters' )->alias( fn( $hook, $value ) => 'plume_background_run_retention_days' === $hook ? $this->filtered : $value );

		$this->filtered = '45';
		$this->assertSame( 45, RunRetention::retention_days() );
		$this->filtered = 0;
		$this->assertSame( 1, RunRetention::retention_days() );
		$this->filtered = -7;
		$this->assertSame( 1, RunRetention::retention_days() );
		$this->filtered = 'soon';
		$this->assertSame( 90, RunRetention::retention_days() );
	}

	/**
	 * What the retention filter returns in a test.
	 *
	 * @var mixed
	 */
	private mixed $filtered = 90;
}
