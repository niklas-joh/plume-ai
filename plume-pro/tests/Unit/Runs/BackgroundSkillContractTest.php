<?php
/**
 * Guards the promise Plume Pro and other add-ons build background skills on.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Extension\Hooks;
use Plume\Runs\RunContext;
use Plume\Runs\RunEngine;
use Plume\Runs\RunStore;
use Plume\Runs\StepHandler;
use Plume\Runs\StepResult;

/**
 * The engine must keep asking the filter the manifest names, and keep accepting only a StepHandler.
 *
 * @since NEXT_VERSION
 */
class BackgroundSkillContractTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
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

	public function test_the_engine_asks_the_promised_filter_and_drops_anything_that_is_not_a_step_handler(): void {
		Filters\expectApplied( Hooks::BACKGROUND_SKILLS )
			->once()
			->with( [] )
			->andReturn( [ 'not_a_handler' => new \stdClass() ] );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$result = Api::start_background_run( 'not_a_handler', 1, 0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'unknown_skill', $result->get_error_code() );
	}

	public function test_has_handlers_is_true_only_for_a_registered_step_handler(): void {
		$registered = [];
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$registered ) {
				return Hooks::BACKGROUND_SKILLS === $hook ? $registered : $value;
			}
		);

		$this->assertFalse( RunEngine::has_handlers() );

		$registered = [ 'bad' => new \stdClass() ];
		$this->assertFalse( RunEngine::has_handlers() );

		$registered = [ 'pro_skill' => $this->skill() ];
		$this->assertTrue( RunEngine::has_handlers() );
	}

	public function test_start_returns_a_run_id_for_a_registered_skill_and_authorised_user(): void {
		$skill_slug = 'pro_skill';
		$run_id     = 42;
		$skill      = $this->skill();

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( $skill_slug, $skill ) {
				return Hooks::BACKGROUND_SKILLS === $hook ? [ $skill_slug => $skill ] : $value;
			}
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'as_enqueue_async_action' )->justReturn( 99 );
		// Starting a run also books daily housekeeping, which reads whether any run is stored: '0' is none.
		Functions\when( 'get_option' )->justReturn( '0' );

		$store = $this->createMock( RunStore::class );
		$store->method( 'create' )->willReturn( $run_id );

		$result = ( new RunEngine( $store ) )->start( $skill_slug, 7, 0 );

		$this->assertSame( $run_id, $result );
	}

	public function test_start_returns_forbidden_when_user_lacks_the_skills_capability(): void {
		$skill_slug = 'pro_skill';
		$skill      = $this->skill();

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( $skill_slug, $skill ) {
				return Hooks::BACKGROUND_SKILLS === $hook ? [ $skill_slug => $skill ] : $value;
			}
		);
		Functions\when( 'user_can' )->justReturn( false );

		$result = Api::start_background_run( $skill_slug, 1, 0 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
	}
}
