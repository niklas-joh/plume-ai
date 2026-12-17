<?php
/**
 * Unit tests for the drafting helpers a background skill uses.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ProviderInterface;
use Plume\Runs\BackgroundDrafting;
use Plume\Runs\BackgroundRoute;
use Plume\Runs\BackgroundScope;

/**
 * Refusals that must happen before any request is made. The calls themselves run on a real WordPress in
 * tests/Integration/Runs/BackgroundDraftingTest.php.
 */
class BackgroundDraftingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		BackgroundScope::enter( 7 );
	}

	protected function tearDown(): void {
		BackgroundScope::leave();
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * A route that resolves to the given outcome.
	 *
	 * @param ProviderInterface|null $provider Provider, or null for a skipped route.
	 * @param bool                   $managed  Whether it is Plume's service.
	 * @return BackgroundRoute
	 */
	private function route( ?ProviderInterface $provider, bool $managed ): BackgroundRoute {
		$route = Mockery::mock( BackgroundRoute::class );
		$route->shouldReceive( 'resolve' )->andReturn(
			[
				'provider' => $provider,
				'managed'  => $managed,
				'skip'     => null === $provider ? 'No route.' : '',
			]
		);

		return $route;
	}

	public function test_the_post_fee_is_the_workers_flat_generator_fee(): void {
		$worker = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plume-proxy/src/credits.ts' );

		$this->assertSame( 1, preg_match( '/GENERATOR_CREDITS\s*=\s*(\d+)/', $worker, $m ) );
		$this->assertSame( (int) $m[1], BackgroundDrafting::DRAFT_CREDITS );
	}

	public function test_a_draft_on_plumes_service_is_refused_with_no_request_when_the_run_cannot_pay_for_it(): void {
		$provider = Mockery::mock( ProviderInterface::class );
		$provider->shouldNotReceive( 'complete' );

		$result = ( new BackgroundDrafting( $this->route( $provider, true ) ) )->draft( 1, 7, 'A title', '', BackgroundDrafting::DRAFT_CREDITS - 1 );

		$this->assertSame( 'background_run_limit', $result['error'] );
		$this->assertArrayNotHasKey( 'content', $result );
		$this->assertSame( 0, $result['credits'] );
	}

	public function test_a_site_with_no_route_gets_the_routes_own_sentence_and_nothing_is_sent(): void {
		$drafting = new BackgroundDrafting( $this->route( null, false ) );

		$draft = $drafting->draft( 1, 7, 'A title', '', 100 );
		$ideas = $drafting->ideas( 1, 7, [ '2026-12-24' ], 20 );

		foreach ( [ $draft, $ideas ] as $result ) {
			$this->assertSame( 'background_unavailable', $result['error'] );
			$this->assertSame( 'No route.', $result['message'] );
		}
	}

	public function test_ideas_with_no_valid_day_make_no_request(): void {
		$provider = Mockery::mock( ProviderInterface::class );
		$provider->shouldNotReceive( 'complete' );

		$result = ( new BackgroundDrafting( $this->route( $provider, false ) ) )->ideas( 1, 7, [ 'tomorrow', '24/12/2026', '' ], 20 );

		$this->assertSame( 'idea_unreadable', $result['error'] );
	}

	public function test_a_call_outside_its_own_step_is_refused_and_nothing_is_sent(): void {
		$provider = Mockery::mock( ProviderInterface::class );
		$provider->shouldNotReceive( 'complete' );
		$drafting = new BackgroundDrafting( $this->route( $provider, true ) );

		// Another run's step is executing, and then none at all.
		foreach ( [ 8, 7 ] as $asking ) {
			if ( 7 === $asking ) {
				BackgroundScope::leave();
			}
			$this->assertSame( 'background_unavailable', $drafting->draft( 1, $asking, 'A title', '', 100 )['error'] );
			$this->assertSame( 'background_unavailable', $drafting->ideas( 1, $asking, [ '2026-12-24' ], 100 )['error'] );
		}
		BackgroundScope::enter( 7 );
	}

	public function test_ideas_on_plumes_service_are_refused_with_no_request_when_the_run_has_nothing_left(): void {
		$provider = Mockery::mock( ProviderInterface::class );
		$provider->shouldNotReceive( 'complete' );

		$result = ( new BackgroundDrafting( $this->route( $provider, true ) ) )->ideas( 1, 7, [ '2026-12-24' ], 0 );

		$this->assertSame( 'background_run_limit', $result['error'] );
	}
}
