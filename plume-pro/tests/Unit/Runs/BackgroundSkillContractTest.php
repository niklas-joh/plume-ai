<?php
/**
 * Unit tests for starting a run.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\StepHandler;
use Plume\Pro\Runs\StepResult;

/**
 * Only a skill the engine was given can be started, and only by someone who may run it.
 *
 * @since NEXT_VERSION
 */
class BackgroundSkillContractTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		RunEngine::reset_handlers();
	}

	protected function tearDown(): void {
		RunEngine::reset_handlers();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A skill that does nothing, for registering.
	 *
	 * @return StepHandler
	 */
	private function skill(): StepHandler {
		return new class implements StepHandler {
			public function capability(): string {
				return 'manage_options';
			}

			public function step( RunContext $context ): StepResult {
				return StepResult::done( 'Done' );
			}
		};
	}

	public function test_an_unregistered_skill_cannot_be_started(): void {
		Functions\expect( 'as_enqueue_async_action' )->never();

		$result = ( new RunEngine( $this->createMock( RunStore::class ) ) )->start( 'nobody', 1, 0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'unknown_skill', $result->get_error_code() );
		$this->assertFalse( RunEngine::has_handlers() );
	}

	public function test_start_returns_a_run_id_for_a_registered_skill_and_authorised_user(): void {
		RunEngine::add_handler( 'pro_skill', $this->skill() );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'as_enqueue_async_action' )->justReturn( 99 );

		$store = $this->createMock( RunStore::class );
		$store->method( 'create' )->willReturn( 42 );

		$this->assertTrue( RunEngine::has_handlers() );
		$this->assertSame( 42, ( new RunEngine( $store ) )->start( 'pro_skill', 7, 0 ) );
	}

	public function test_start_returns_forbidden_when_user_lacks_the_skills_capability(): void {
		RunEngine::add_handler( 'pro_skill', $this->skill() );
		Functions\when( 'user_can' )->justReturn( false );

		$result = ( new RunEngine( $this->createMock( RunStore::class ) ) )->start( 'pro_skill', 1, 0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}
}
