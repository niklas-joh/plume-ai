<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunRetention;

class RunRetentionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_register_hooks_the_job_and_its_repair_and_no_page_load(): void {
		RunRetention::register();

		$this->assertNotFalse( has_action( 'action_scheduler_ensure_recurring_actions', [ RunRetention::class, 'maybe_schedule' ] ) );
		$this->assertFalse( has_action( 'init', [ RunRetention::class, 'maybe_schedule' ] ), 'Front-end requests do no scheduling work.' );
		$this->assertFalse( has_action( 'admin_init', [ RunRetention::class, 'maybe_schedule' ] ) );
		$this->assertNotFalse( has_action( RunRetention::HOOK, [ RunRetention::class, 'run' ] ) );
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
