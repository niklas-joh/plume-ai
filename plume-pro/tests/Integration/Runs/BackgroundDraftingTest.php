<?php
/**
 * Integration tests for the drafting methods of RunContext (capability 'background.text').
 *
 * They run on a real WordPress. The first group uses a fake provider and checks what a skill sees. The last two
 * send real requests through the Claude provider with the network mocked, to prove the lane's address is used.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Providers\ManagedCatalogue;
use Plume\Proxy\SiteRegistration;
use Plume\Pro\Runs\Drafting;
use Plume\Background\BackgroundRoute;
use Plume\Background\BackgroundScope;
use Plume\Extension\BackgroundText;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\StepHandler;
use Plume\Pro\Runs\StepResult;
use Plume\Settings\ProviderSettings;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tiers\UsageTracker;

/**
 * Tests RunContext::free_days(), ideas() and draft().
 *
 * @since NEXT_VERSION
 */
class BackgroundDraftingTest extends IntegrationTestCase {

	/**
	 * Store under test.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * The text provider the route hands out.
	 *
	 * @var FakeTextProvider
	 */
	private FakeTextProvider $provider;

	/**
	 * The factory that hands out that provider.
	 *
	 * @var FakeTextFactory
	 */
	private FakeTextFactory $text_factory;

	/**
	 * The administrator the runs act as.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Build the store, a fake provider and an administrator.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->store                  = new RunStore();
		$this->provider               = new FakeTextProvider( 'ollama' );
		$this->text_factory           = new FakeTextFactory( new ProviderSettings() );
		$this->text_factory->provider = $this->provider;
		$this->admin                  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Remove what these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		$this->use_route( null );
		delete_option( 'plume_inbox_used' );
		delete_transient( ManagedCatalogue::TRANSIENT_PREFIX . 'free' );
		delete_option( SiteRegistration::OPTION_TOKEN );
		delete_option( 'plume_default_provider' );
		delete_option( UsageTracker::SITE_USED_OPTION );
		RunEngine::reset_handlers();
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	/**
	 * A context for a new run, with the fake provider behind its drafting helpers.
	 *
	 * @since NEXT_VERSION
	 * @param int $budget Credits the run may spend.
	 * @return RunContext
	 */
	private function context( int $budget = 20 ): RunContext {
		$run_id = $this->store->create( 'drafting-probe', $this->admin, $budget, 'manual', '' );
		$this->use_route( new BackgroundRoute( $this->text_factory, new ProviderSettings() ) );

		return new RunContext( (array) $this->store->get( $run_id ), $this->store, new Drafting( $this->store ) );
	}

	/**
	 * Point Plume AI's background text at a route, or back at its own.
	 *
	 * @since NEXT_VERSION
	 * @param BackgroundRoute|null $route Route.
	 * @return void
	 */
	private function use_route( ?BackgroundRoute $route ): void {
		( new \ReflectionProperty( BackgroundText::class, 'route' ) )->setValue( null, $route );
	}

	/**
	 * Make the cached catalogue say the Worker's background lane is on, as `/v1/config` does.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function lane_on(): void {
		set_transient(
			ManagedCatalogue::TRANSIENT_PREFIX . 'free',
			[
				'enabled_providers' => [ 'claude' ],
				'models'            => [],
				'default_models'    => [],
				'streaming'         => false,
				'background'        => true,
			],
			HOUR_IN_SECONDS
		);
	}

	/**
	 * The civil date a number of days from today on the site clock.
	 *
	 * @since NEXT_VERSION
	 * @param int $days Days ahead.
	 * @return string
	 */
	private function day( int $days ): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( "+{$days} days" )->format( 'Y-m-d' );
	}

	/**
	 * Free days start two days ahead and skip a day with a calendar post and a day with a waiting dated proposal.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_free_days_skip_a_calendar_post_and_a_waiting_dated_proposal(): void {
		$context = $this->context();
		$this->assertSame( [ $this->day( 2 ), $this->day( 3 ) ], $context->free_days( 2 ) );

		self::factory()->post->create(
			[
				'post_status' => 'future',
				'post_date'   => $this->day( 2 ) . ' 09:00:00',
			]
		);
		$other = $this->store->create( 'drafting-probe', $this->admin, 0, 'manual', '' );
		$this->store->add_proposal( $other, 'plan_post', [ 'title' => 'Waiting' ], 'Publish', [ 'scheduled_for' => $this->day( 3 ) . 'T09:00' ] );

		$this->assertSame( [ $this->day( 4 ), $this->day( 5 ) ], $this->context()->free_days( 2 ) );
		$this->assertCount( 5, $this->context()->free_days( 99 ), 'at most the five free days left in the week' );
		$this->assertCount( 1, $this->context()->free_days( 0 ), 'at least one is asked for' );
	}

	/**
	 * On an own route a skill gets plain arrays, the run is charged nothing and the provider never leaves the helpers.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_own_route_returns_plain_arrays_and_charges_the_run_nothing(): void {
		$context = $this->context();

		$ideas = $context->ideas( [ $this->day( 2 ) ] );
		$post  = $context->draft( 'Winter gardening tips', 'Soil first' );

		$this->assertSame( [ [ 'day' => $this->day( 2 ), 'title' => 'Winter gardening tips', 'reason' => 'Fits your garden posts.' ] ], $ideas['ideas'] );
		$this->assertStringContainsString( '## Start with the soil', $post['content'] );
		$this->assertFalse( $post['unexpected_charge'] );
		foreach ( [ $ideas, $post ] as $result ) {
			$this->assertArrayNotHasKey( 'credits', $result );
			$this->assertArrayNotHasKey( 'managed', $result );
			$this->assertArrayNotHasKey( 'error', $result );
		}
		$this->assertSame( [ 'chat', 'generator' ], $this->provider->calls );
		$this->assertSame( 0, $context->charged() );
	}

	/**
	 * A charge on a route that should cost Plume nothing is not counted against the run's allowance and is reported.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_charge_on_an_own_route_is_reported_and_not_counted(): void {
		$this->provider->credits = 3;
		$context                 = $this->context();

		$ideas = $context->ideas( [ $this->day( 2 ) ] );
		$this->assertSame( 'unexpected_charge', $ideas['error'] );
		$this->assertSame( [ 'chat' ], $this->provider->calls, 'it stops before the dearer call' );

		$this->provider->mode = 'empty';
		$this->assertSame( 'unexpected_charge', $context->ideas( [ $this->day( 2 ) ] )['error'], 'an empty reply was charged too' );
		$this->provider->mode = 'ok';

		$this->provider->charge_on = 'generator';
		$post                      = $context->draft( 'Winter gardening tips' );
		$this->assertTrue( $post['unexpected_charge'] );
		$this->assertNotSame( '', $post['content'], 'the paid post is still returned' );
		$this->assertSame( 0, $context->charged() );
	}

	/**
	 * On Plume's service every charge is counted against the run, and a post is refused with no request when the run cannot pay for it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_managed_route_counts_charges_and_refuses_a_post_the_run_cannot_pay_for(): void {
		$this->lane_on();
		$claude                       = new FakeTextProvider( 'claude' );
		$claude->credits              = 3;
		$this->text_factory->provider = $claude;
		$context                      = $this->context( 14 );

		$context->ideas( [ $this->day( 2 ) ] );
		$this->assertSame( 3, $context->charged() );
		$this->assertSame( 11, $context->remaining() );

		$context->draft( 'Winter gardening tips' );
		$this->assertSame( 6, $context->charged() );
		$this->assertSame( 8, $context->remaining() );

		$refused = $context->draft( 'Another post' );
		$this->assertSame( 'background_run_limit', $refused['error'] );
		$this->assertSame( [ 'chat', 'generator' ], $claude->calls, 'no third request was made' );
	}

	/**
	 * A site with no usable route gets one sentence and nothing is sent.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_site_with_no_route_gets_a_sentence_and_nothing_is_sent(): void {
		$this->text_factory->key_missing = true;
		$context                         = $this->context();

		$result = $context->ideas( [ $this->day( 2 ) ] );

		$this->assertSame( 'background_unavailable', $result['error'] );
		$this->assertStringContainsString( 'an AI key of your own', $result['message'] );
		$this->assertSame( [], $this->provider->calls );
	}

	/**
	 * The real path: the Claude provider with no key calls the lane's address inside a step, sends the run number,
	 * counts the charge against the run and never writes the site-wide credit figure.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_real_managed_path_posts_to_the_lane_and_leaves_the_meters_alone(): void {
		$this->lane_on();
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		update_option( 'plume_default_provider', 'claude' );
		$sent = [];
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$sent ) {
				if ( ! str_contains( (string) $url, '/v1/chat/background' ) ) {
					return $pre;
				}
				$body   = json_decode( (string) $args['body'], true );
				$sent[] = [ $url, $body ];
				$text   = "## Start with the soil\n\nWrite about soil.";
				if ( 'chat' === $body['feature'] ) {
					preg_match( '/\d{4}-\d{2}-\d{2}/', (string) ( $body['messages'][0]['content'] ?? '' ), $day );
					$text = (string) wp_json_encode( [ [ 'date' => $day[0] ?? '', 'title' => 'Winter gardening tips', 'category' => '', 'reason' => 'Fits.' ] ] );
				}
				return [
					'headers'  => [],
					'body'     => (string) wp_json_encode(
						[
							'content'         => $text,
							'model'           => 'claude-sonnet-4-6',
							'usage'           => [ 'input_tokens' => 10, 'output_tokens' => 10 ],
							'credits_charged' => 4,
							'credits_used'    => 999,
							'credits_month'   => gmdate( 'Y-m' ),
						]
					),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
		$probe = new DraftingProbe();
		RunEngine::add_handler( DraftingProbe::SLUG, $probe );
		$engine = new RunEngine( $this->store );
		$run_id = $engine->start( DraftingProbe::SLUG, $this->admin, 20 );
		$this->assertIsInt( $run_id );
		for ( $i = 0; $i < 4; $i++ ) {
			$engine->run_step( $run_id );
		}
		$run = (array) $this->store->get( $run_id );

		$this->assertSame( 'done', $run['status'], (string) $run['summary'] );
		$this->assertCount( 2, $sent, 'exactly two calls, both to the lane' );
		foreach ( $sent as [ $url, $body ] ) {
			$this->assertStringEndsWith( '/v1/chat/background', (string) $url );
			$this->assertSame( (string) $run_id, $body['run_id'] );
			$this->assertArrayNotHasKey( 'stream', $body );
		}
		$this->assertSame( 8, $run['spent'] );
		$this->assertSame( [], get_option( UsageTracker::SITE_USED_OPTION, [] ), 'the site-wide credit figure was never written' );
		$this->assertFalse( BackgroundScope::active() );
	}

	/**
	 * An old Worker answers 404 on the lane's address: nothing is spent, and the skill is told in a sentence.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_old_worker_spends_nothing_and_the_skill_gets_a_sentence(): void {
		$this->lane_on();
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		update_option( 'plume_default_provider', 'claude' );
		add_filter(
			'pre_http_request',
			static fn( $pre, $args, $url ) => str_contains( (string) $url, '/v1/chat/background' )
				? [
					'headers'  => [],
					'body'     => '{"error":"Not found"}',
					'response' => [ 'code' => 404, 'message' => 'Not Found' ],
					'cookies'  => [],
					'filename' => null,
				]
				: $pre,
			10,
			3
		);
		$engine = new RunEngine( $this->store );
		$probe  = new DraftingProbe();
		RunEngine::add_handler( DraftingProbe::SLUG, $probe );
		$run_id = $engine->start( DraftingProbe::SLUG, $this->admin, 20 );
		for ( $i = 0; $i < 4; $i++ ) {
			$engine->run_step( (int) $run_id );
		}
		$run = (array) $this->store->get( (int) $run_id );

		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( 'background_unavailable', $run['error_code'] );
		$this->assertSame( 0, $run['spent'] );
		$this->assertSame( [], get_option( UsageTracker::SITE_USED_OPTION, [] ) );
	}
}

/**
 * A skill that asks for a free day, an idea and a post, the way an add-on would.
 *
 * @since NEXT_VERSION
 */
final class DraftingProbe implements StepHandler {

	/**
	 * Skill slug.
	 *
	 * @since NEXT_VERSION
	 */
	public const SLUG = 'drafting-probe';

	/**
	 * Who may run it.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function capability(): string {
		return 'edit_posts';
	}

	/**
	 * Free day, then idea, then post.
	 *
	 * @since NEXT_VERSION
	 * @param RunContext $context The run.
	 * @return StepResult
	 */
	public function step( RunContext $context ): StepResult {
		$stage = (string) ( $context->state()['stage'] ?? 'days' );
		if ( 'days' === $stage ) {
			return StepResult::next( [ 'stage' => 'idea', 'days' => $context->free_days( 1 ) ] );
		}
		if ( 'idea' === $stage ) {
			$ideas = $context->ideas( (array) $context->state()['days'] );
			return isset( $ideas['error'] ) ? StepResult::fail( $ideas['error'] ) : StepResult::next( [ 'stage' => 'post', 'title' => $ideas['ideas'][0]['title'] ] );
		}
		$post = $context->draft( (string) $context->state()['title'] );

		return isset( $post['error'] ) ? StepResult::fail( $post['error'] ) : StepResult::done( 'Drafted.' );
	}
}
