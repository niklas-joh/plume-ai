<?php
/**
 * Unit tests for what RunEngine does around a step that fails or starts late.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\StepHandler;
use Plume\Pro\Runs\StepResult;
use Plume\Pro\Tests\Helpers\RequiresEngine;

/**
 * A claimed run always ends up queued again or ended, and its step sees the newest row.
 */
class RunEngineStepTest extends TestCase {

	use RequiresEngine;

	private const RUN = [
		'id'      => 7,
		'user_id' => 1,
		'skill'   => 'scripted',
		'status'  => RunStore::QUEUED,
		'steps'   => 2,
		'spent'   => 0,
		'budget'  => 20,
		'state'   => [ 'post' => 1 ],
		'tainted' => 0,
	];

	/**
	 * Statuses the engine saved, in order.
	 *
	 * @var string[]
	 */
	private array $saved = [];

	protected function setUp(): void {
		parent::setUp();
		$this->require_engine();
		Monkey\setUp();
		$this->saved = [];
		RunEngine::reset_handlers();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 1 ] );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
		Functions\when( 'as_enqueue_async_action' )->justReturn( 9 );
	}

	protected function tearDown(): void {
		RunEngine::reset_handlers();
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * A store for one run that records each status saved.
	 *
	 * @param bool $refuses_the_step Whether the database refuses a row carrying state.
	 * @return RunStore&\Mockery\MockInterface
	 */
	private function store( bool $refuses_the_step = false ) {
		$store = Mockery::mock( RunStore::class );
		$store->shouldReceive( 'claim' )->andReturn( true );
		$store->shouldReceive( 'now' )->andReturn( '2026-12-19 10:00:00' );
		$store->shouldReceive( 'update' )->andReturnUsing(
			function ( int $id, array $fields ) use ( $refuses_the_step ): int {
				if ( $refuses_the_step && isset( $fields['state'] ) ) {
					return 0;
				}
				$this->saved[] = $fields['status'];
				return 1;
			}
		);

		return $store;
	}

	/**
	 * Register the skill the run names.
	 *
	 * @param \Closure $step Receives the context and returns the step's result.
	 */
	private function skill( \Closure $step ): void {
		RunEngine::add_handler(
			'scripted',
			new class( $step ) implements StepHandler {
				public function __construct( private \Closure $step ) {}

				public function capability(): string {
					return 'edit_posts';
				}

				public function step( RunContext $context ): StepResult {
					return ( $this->step )( $context );
				}
			}
		);
	}

	public function test_a_step_that_throws_ends_the_run_as_failed(): void {
		$this->skill(
			static function (): StepResult {
				throw new \Error( 'boom' );
			}
		);
		$store = $this->store();
		$store->shouldReceive( 'get' )->andReturn( self::RUN );

		( new RunEngine( $store ) )->run_step( 7 );

		$this->assertSame( [ RunStore::FAILED ], $this->saved );
	}

	public function test_a_filter_that_throws_around_the_step_ends_the_run_as_failed(): void {
		$this->skill( static fn(): StepResult => StepResult::done( 'x' ) );
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) {
				if ( 'plume_background_runs_enabled' === $hook ) {
					throw new \RuntimeException( 'another plugin' );
				}
				return $value;
			}
		);
		$store = $this->store();
		$store->shouldReceive( 'get' )->andReturn( self::RUN );

		( new RunEngine( $store ) )->run_step( 7 );

		$this->assertSame( [ RunStore::FAILED ], $this->saved );
	}

	public function test_a_step_the_database_refuses_ends_the_run_as_failed(): void {
		$this->skill( static fn(): StepResult => StepResult::done( str_repeat( 'a', 70000 ) ) );
		$store = $this->store( true );
		$store->shouldReceive( 'get' )->andReturn( self::RUN );

		( new RunEngine( $store ) )->run_step( 7 );

		$this->assertSame( [ RunStore::FAILED ], $this->saved );
	}

	/**
	 * Another worker saved a step between this one's first read and its claim.
	 */
	public function test_the_step_carries_on_from_the_row_as_it_is_after_the_claim(): void {
		$seen = null;
		$this->skill(
			static function ( RunContext $context ) use ( &$seen ): StepResult {
				$seen = [ $context->steps(), $context->state() ];
				return StepResult::done( 'x' );
			}
		);
		$store = $this->store();
		$store->shouldReceive( 'get' )->andReturn(
			self::RUN,
			array_merge(
				self::RUN,
				[
					'steps' => 3,
					'state' => [ 'post' => 2 ],
				]
			)
		);

		( new RunEngine( $store ) )->run_step( 7 );

		$this->assertSame( [ 3, [ 'post' => 2 ] ], $seen );
	}
}
