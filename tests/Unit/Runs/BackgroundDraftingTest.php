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
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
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

	/**
	 * A route for the batch methods.
	 *
	 * @param ProviderInterface|null $provider  Provider for resolve(), or null for a skipped route.
	 * @param bool                   $managed   Whether it is Plume's service.
	 * @param bool                   $batch     What batch_available() says.
	 * @param ClaudeProvider|null    $collector What managed_claude() returns.
	 * @return BackgroundRoute
	 */
	private function batch_route( ?ProviderInterface $provider, bool $managed, bool $batch, ?ClaudeProvider $collector = null ): BackgroundRoute {
		$route = Mockery::mock( BackgroundRoute::class );
		$route->shouldReceive( 'resolve' )->andReturn(
			[
				'provider' => $provider,
				'managed'  => $managed,
				'skip'     => null === $provider ? 'No route.' : '',
			]
		);
		$route->shouldReceive( 'batch_available' )->andReturn( $batch );
		$route->shouldReceive( 'managed_claude' )->andReturn( $collector );

		return $route;
	}

	/**
	 * A Claude provider that answers a poll with the given answer.
	 *
	 * @param array<string,mixed> $answer What collect_job() returns.
	 * @return ClaudeProvider
	 */
	private function collector( array $answer ): ClaudeProvider {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldReceive( 'collect_job' )->andReturn( $answer );

		return $claude;
	}

	/**
	 * A succeeded answer.
	 *
	 * @param string $content Reply text.
	 * @param int    $credits Credits charged.
	 * @return array<string,mixed>
	 */
	private function succeeded( string $content, int $credits = 5 ): array {
		return [
			'state'    => 'succeeded',
			'response' => new CompletionResponse( $content, 'claude-sonnet-4-6', 10, 10, [], null, 0, 0, $credits ),
			'credits'  => $credits,
		];
	}

	public function test_the_batch_post_fee_is_half_the_workers_generator_fee(): void {
		$worker = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plume-proxy/src/credits.ts' );

		$this->assertSame( 1, preg_match( '/GENERATOR_CREDITS\s*=\s*(\d+)/', $worker, $fee ) );
		$this->assertSame( 1, preg_match( '/BATCH_CREDIT_FACTOR\s*=\s*([0-9.]+)/', $worker, $factor ) );
		$this->assertSame( (int) ( (int) $fee[1] * (float) $factor[1] ), BackgroundDrafting::BATCH_DRAFT_CREDITS );
	}

	/**
	 * @return array<string,array{0: ?ProviderInterface, 1: bool, 2: bool}>
	 */
	public static function sync_only_routes(): array {
		return [
			'no route at all'          => [ null, false, false ],
			'own key, not managed'     => [ Mockery::mock( ProviderInterface::class ), false, false ],
			'managed but batch is off' => [ Mockery::mock( ClaudeProvider::class ), true, false ],
			'managed but not Claude'   => [ Mockery::mock( ProviderInterface::class ), true, true ],
		];
	}

	/**
	 * @dataProvider sync_only_routes
	 */
	public function test_a_route_that_cannot_batch_sends_nothing_and_tells_the_skill_to_use_the_synchronous_method( ?ProviderInterface $provider, bool $managed, bool $batch ): void {
		if ( null !== $provider ) {
			$provider->shouldNotReceive( 'complete' );
			if ( $provider instanceof ClaudeProvider ) {
				$provider->shouldNotReceive( 'submit_job' );
			}
		}
		$drafting = new BackgroundDrafting( $this->batch_route( $provider, $managed, $batch ) );

		$draft = $drafting->submit_draft( 1, 7, 'A title', '', 100 );
		$ideas = $drafting->submit_ideas( 1, 7, [ '2026-12-24' ], 100 );

		foreach ( [ $draft, $ideas ] as $result ) {
			$this->assertTrue( $result['use_sync'] );
			$this->assertSame( 'background_batch_unavailable', $result['error'] );
			$this->assertSame( 0, $result['credits'] );
			$this->assertArrayNotHasKey( 'job', $result );
			$this->assertArrayNotHasKey( 'uncertain', $result );
		}
	}

	public function test_a_batch_draft_is_refused_with_no_request_when_the_run_cannot_pay_the_batch_fee(): void {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldNotReceive( 'submit_job' );

		$result = ( new BackgroundDrafting( $this->batch_route( $claude, true, true ) ) )->submit_draft( 1, 7, 'A title', '', BackgroundDrafting::BATCH_DRAFT_CREDITS - 1 );

		$this->assertSame( 'background_run_limit', $result['error'] );
		$this->assertArrayNotHasKey( 'use_sync', $result );
		$this->assertSame( 0, $result['credits'] );
	}

	public function test_batch_ideas_are_refused_with_no_request_when_the_run_has_nothing_left(): void {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldNotReceive( 'submit_job' );

		$result = ( new BackgroundDrafting( $this->batch_route( $claude, true, true ) ) )->submit_ideas( 1, 7, [ '2026-12-24' ], 0 );

		$this->assertSame( 'background_run_limit', $result['error'] );
	}

	public function test_batch_ideas_with_no_valid_day_make_no_request(): void {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldNotReceive( 'submit_job' );

		$result = ( new BackgroundDrafting( $this->batch_route( $claude, true, true ) ) )->submit_ideas( 1, 7, [ 'tomorrow', '' ], 20 );

		$this->assertSame( 'idea_unreadable', $result['error'] );
	}

	public function test_the_batch_methods_are_refused_outside_the_runs_own_step_and_nothing_is_sent(): void {
		$claude = Mockery::mock( ClaudeProvider::class );
		$claude->shouldNotReceive( 'submit_job' );
		$claude->shouldNotReceive( 'collect_job' );
		$drafting = new BackgroundDrafting( $this->batch_route( $claude, true, true, $claude ) );
		$job      = '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e';

		foreach ( [ 8, 7 ] as $asking ) {
			if ( 7 === $asking ) {
				BackgroundScope::leave();
			}
			$this->assertSame( 'background_unavailable', $drafting->submit_draft( 1, $asking, 'A title', '', 100 )['error'] );
			$this->assertSame( 'background_unavailable', $drafting->submit_ideas( 1, $asking, [ '2026-12-24' ], 100 )['error'] );
			$this->assertSame( 'background_unavailable', $drafting->collect_draft( 1, $asking, $job )['error'] );
			$this->assertSame( 'background_unavailable', $drafting->collect_ideas( 1, $asking, $job, [ '2026-12-24' ] )['error'] );
		}
		BackgroundScope::enter( 7 );
	}

	public function test_a_job_that_is_still_pending_reports_the_gap_and_no_credits(): void {
		$answer   = [
			'state'       => 'pending',
			'retry_after' => 240,
			'credits'     => 0,
		];
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $answer ) ) );

		$draft = $drafting->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );
		$ideas = $drafting->collect_ideas( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e', [ '2026-12-24' ] );

		foreach ( [ $draft, $ideas ] as $result ) {
			$this->assertTrue( $result['pending'] );
			$this->assertSame( 240, $result['retry_after'] );
			$this->assertSame( 0, $result['credits'] );
			$this->assertArrayNotHasKey( 'settled', $result );
		}
	}

	public function test_a_collected_post_carries_its_text_and_the_credits_the_worker_charged(): void {
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $this->succeeded( "  A post.  \n" ) ) ) );

		$result = $drafting->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );

		$this->assertSame( 'A post.', $result['content'] );
		$this->assertSame( BackgroundDrafting::BATCH_DRAFT_CREDITS, $result['credits'] );
		$this->assertTrue( $result['managed'] );
		$this->assertTrue( $result['settled'] );
	}

	public function test_an_empty_collected_post_is_an_error_that_still_counts_its_credits(): void {
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $this->succeeded( "  \n", 5 ) ) ) );

		$result = $drafting->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );

		$this->assertSame( 'post_empty', $result['error'] );
		$this->assertSame( 5, $result['credits'] );
		$this->assertTrue( $result['settled'] );
	}

	/**
	 * @return array<string,array{0: array<string,mixed>, 1: string}>
	 */
	public static function ended_jobs(): array {
		return [
			'refused'            => [ [ 'state' => 'refused', 'code' => 'job_refused', 'credits' => 0 ], 'background_job_refused' ],
			'expired'            => [ [ 'state' => 'expired', 'code' => 'job_expired', 'credits' => 0 ], 'background_job_expired' ],
			'failed'             => [ [ 'state' => 'failed', 'code' => 'job_failed', 'credits' => 0 ], 'background_job_failed' ],
			'failed, no reply'   => [ [ 'state' => 'failed', 'code' => 'empty_answer', 'credits' => 3 ], 'post_empty' ],
		];
	}

	/**
	 * @dataProvider ended_jobs
	 * @param array<string,mixed> $answer   What the poll returns.
	 * @param string              $expected The code a post is stored with.
	 */
	public function test_a_job_the_worker_ended_without_a_reply_is_settled_with_its_own_code( array $answer, string $expected ): void {
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $answer ) ) );

		$result = $drafting->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );

		$this->assertSame( $expected, $result['error'] );
		$this->assertSame( $answer['credits'], $result['credits'] );
		$this->assertTrue( $result['settled'] );
		$this->assertArrayNotHasKey( 'content', $result );
	}

	public function test_ideas_with_no_reply_are_unreadable_whatever_the_worker_calls_it(): void {
		$answer   = [
			'state'   => 'failed',
			'code'    => 'empty_answer',
			'credits' => 0,
		];
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $answer ) ) );

		$result = $drafting->collect_ideas( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e', [ '2026-12-24' ] );

		$this->assertSame( 'idea_unreadable', $result['error'] );
		$this->assertTrue( $result['settled'] );
	}

	public function test_collected_ideas_that_do_not_parse_are_unreadable_and_keep_their_credits(): void {
		Functions\when( 'get_terms' )->justReturn( [] );
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $this->succeeded( 'not json', 7 ) ) ) );

		$result = $drafting->collect_ideas( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e', [ '2026-12-24' ] );

		$this->assertSame( 'idea_unreadable', $result['error'] );
		$this->assertSame( 7, $result['credits'] );
		$this->assertTrue( $result['settled'] );
	}

	public function test_collected_ideas_are_read_against_the_days_that_were_asked_for(): void {
		Functions\when( 'get_terms' )->justReturn( [] );
		Functions\when( 'sanitize_text_field' )->returnArg();
		$reply    = (string) json_encode(
			[
				[ 'date' => '2026-12-24', 'title' => 'A wanted idea', 'reason' => 'Fits.' ],
				[ 'date' => '2026-12-25', 'title' => 'A day nobody asked for', 'reason' => '' ],
			]
		);
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, $this->collector( $this->succeeded( $reply, 2 ) ) ) );

		$result = $drafting->collect_ideas( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e', [ '2026-12-24' ] );

		$this->assertSame( [ [ 'day' => '2026-12-24', 'title' => 'A wanted idea', 'reason' => 'Fits.' ] ], $result['ideas'] );
		$this->assertSame( 2, $result['credits'] );
		$this->assertTrue( $result['settled'] );
	}

	public function test_a_lost_job_is_settled_and_any_other_trouble_leaves_it_outstanding(): void {
		$lost = Mockery::mock( ClaudeProvider::class );
		$lost->shouldReceive( 'collect_job' )->andThrow( new ProviderException( 'x', 'claude', 0, [], null, 'background_job_not_found' ) );
		$busy = Mockery::mock( ClaudeProvider::class );
		$busy->shouldReceive( 'collect_job' )->andThrow( new ProviderException( 'x', 'claude', 0, [], null, 'background_busy' ) );

		$lost_result = ( new BackgroundDrafting( $this->batch_route( null, false, false, $lost ) ) )->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );
		$busy_result = ( new BackgroundDrafting( $this->batch_route( null, false, false, $busy ) ) )->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );

		$this->assertSame( 'background_job_not_found', $lost_result['error'] );
		$this->assertTrue( $lost_result['settled'] );
		$this->assertArrayNotHasKey( 'settled', $busy_result );
	}

	public function test_a_site_that_lost_its_managed_route_sends_nothing_and_loses_the_job(): void {
		$drafting = new BackgroundDrafting( $this->batch_route( null, false, false, null ) );

		$result = $drafting->collect_draft( 1, 7, '0b9d3c1e-1f2a-4b3c-8d4e-5f6a7b8c9d0e' );

		$this->assertSame( 'background_job_not_found', $result['error'] );
		$this->assertTrue( $result['settled'] );
	}
}
