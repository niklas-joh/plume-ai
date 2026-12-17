<?php
/**
 * Integration tests for the weekly briefing: the skill, its Monday chain and its routes.
 *
 * They run on a real WordPress with Action Scheduler. Steps are run by calling run_step() directly,
 * which is what Action Scheduler does when a job falls due.
 *
 * @package Plume\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Runs;

use Plume\DB\Schema;
use Plume\Providers\ManagedCatalogue;
use Plume\Proxy\SiteRegistration;
use Plume\Runs\BackgroundScope;
use Plume\Runs\ProposalApplier;
use Plume\Runs\RunEngine;
use Plume\Runs\RunStore;
use Plume\Settings\ProviderSettings;
use Plume\Skills\WeeklyBriefing;
use Plume\Skills\WeeklyBriefingSchedule;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tiers\UsageTracker;
use Plume\Tools\ToolPermissions;

/**
 * Tests WeeklyBriefing and WeeklyBriefingSchedule with the engine and the proposal applier.
 *
 * @since NEXT_VERSION
 */
class WeeklyBriefingTest extends IntegrationTestCase {

	/**
	 * Store under test.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * Engine under test.
	 *
	 * @var RunEngine
	 */
	private RunEngine $engine;

	/**
	 * Schedule under test.
	 *
	 * @var WeeklyBriefingSchedule
	 */
	private WeeklyBriefingSchedule $schedule;

	/**
	 * The text provider the skill talks to.
	 *
	 * @var FakeTextProvider
	 */
	private FakeTextProvider $provider;

	/**
	 * The factory that hands the skill that provider.
	 *
	 * @var FakeTextFactory
	 */
	private FakeTextFactory $text_factory;

	/**
	 * The administrator the briefing acts as.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Register the skill with a fake provider and switch to an administrator.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->store                  = new RunStore();
		$this->engine                 = new RunEngine( $this->store );
		$this->schedule               = new WeeklyBriefingSchedule( $this->store, $this->engine );
		$this->provider               = new FakeTextProvider( 'ollama' );
		$this->text_factory           = new FakeTextFactory( new ProviderSettings() );
		$this->text_factory->provider = $this->provider;
		$skill                        = new WeeklyBriefing( $this->text_factory, new ProviderSettings(), $this->store, $this->schedule );
		$this->admin                  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		// Ours goes first in the union, so it wins over the one the plugin registers on load.
		add_filter( 'plume_background_run_handlers', static fn( array $handlers ): array => [ WeeklyBriefing::SLUG => $skill ] + $handlers );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Remove what these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( WeeklyBriefingSchedule::OPTION );
		delete_option( ToolPermissions::OPTION );
		delete_option( 'plume_inbox_used' );
		delete_option( WeeklyBriefingSchedule::LOCK_OPTION );
		delete_transient( ManagedCatalogue::TRANSIENT_PREFIX . 'free' );
		delete_option( SiteRegistration::OPTION_TOKEN );
		delete_option( 'plume_default_provider' );
		delete_option( UsageTracker::SITE_USED_OPTION );
		remove_all_filters( 'plume_background_run_handlers' );
		parent::tear_down();
	}

	/**
	 * Take every step of a run now, whatever time it is queued for.
	 *
	 * @since NEXT_VERSION
	 * @param int $run_id Run id.
	 * @return array<string,mixed> The run when it stops being queued.
	 */
	private function finish( int $run_id ): array {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->engine->run_step( $run_id );
			$run = $this->store->get( $run_id );
			if ( null !== $run && RunStore::QUEUED !== $run['status'] ) {
				return $run;
			}
		}

		return (array) $this->store->get( $run_id );
	}

	/**
	 * Ids of the runs waiting for their Monday.
	 *
	 * @since NEXT_VERSION
	 * @return int[]
	 */
	private function upcoming(): array {
		$rows = array_filter(
			$this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED ] ),
			static fn( array $run ): bool => 'schedule' === $run['trigger_type'] && 0 === $run['steps']
		);

		return array_values( array_column( $rows, 'id' ) );
	}

	/**
	 * Switching on queues one run for next Monday, and doing it again queues no second.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_enabling_queues_exactly_one_run_for_next_monday(): void {
		$this->assertTrue( $this->schedule->enable( $this->admin ) );
		$this->schedule->enable( $this->admin );
		$this->schedule->arm();

		$ids = $this->upcoming();
		$this->assertCount( 1, $ids );
		$run = $this->store->get( $ids[0] );
		$this->assertSame( 'weekly', $run['trigger_ref'] );
		$this->assertSame( $this->admin, $run['user_id'] );
		$this->assertSame( WeeklyBriefing::RUN_BUDGET, $run['budget'] );
		$this->assertEqualsWithDelta( $this->schedule->next_monday(), as_next_scheduled_action( RunEngine::STEP_HOOK, [ $ids[0] ], RunEngine::GROUP ), 5 );
	}

	/**
	 * The whole chain: one idea, one post, one dated proposal, next Monday queued, no post yet.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_monday_run_proposes_one_dated_post_and_queues_the_next_monday(): void {
		$this->schedule->enable( $this->admin );
		$first = $this->upcoming()[0];

		$run = $this->finish( $first );

		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( 3, $run['steps'] );
		$this->assertSame( 0, $run['spent'] );
		$this->assertSame( [ 'chat', 'generator' ], $this->provider->calls );
		$this->assertStringContainsString( 'Proposed "Winter gardening tips" for ', $run['summary'] );

		$proposals = $this->store->proposals( $first );
		$this->assertCount( 1, $proposals );
		$this->assertSame( 'plan_post', $proposals[0]['tool'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T09:00$/', $proposals[0]['context']['scheduled_for'] );
		$this->assertStringContainsString( '## Start with the soil', $proposals[0]['args']['content'] );
		$this->assertCount( 1, $this->upcoming(), 'the run queued next Monday itself' );
		$this->assertCount( 0, get_posts( [ 'post_status' => 'any', 'title' => 'Winter gardening tips' ] ), 'nothing exists until approval' );
	}

	/**
	 * Approving the proposal makes a scheduled post on its day.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_approving_the_proposal_schedules_the_post_on_its_day(): void {
		$this->schedule->enable( $this->admin );
		$first    = $this->upcoming()[0];
		$this->finish( $first );
		$proposal = $this->store->proposals( $first )[0];

		$result = ( new ProposalApplier( $this->store ) )->apply( $proposal['id'], $this->admin, $proposal['context']['scheduled_for'] );

		$this->assertArrayNotHasKey( 'error', $result );
		$posts = get_posts( [ 'post_status' => 'any', 'title' => 'Winter gardening tips' ] );
		$this->assertCount( 1, $posts );
		$this->assertSame( 'future', $posts[0]->post_status );
		$this->assertStringStartsWith( substr( $proposal['context']['scheduled_for'], 0, 10 ) . ' 09:00', $posts[0]->post_date );
	}

	/**
	 * While last week's post waits, next week makes no provider call and no second proposal.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_waiting_proposal_stops_a_second_one_and_costs_nothing(): void {
		$this->schedule->enable( $this->admin );
		$this->finish( $this->upcoming()[0] );
		$this->provider->calls = [];

		$run = $this->finish( $this->upcoming()[0] );

		$this->assertStringContainsString( "Last week's post is still waiting for your review.", $run['summary'] );
		$this->assertSame( [], $this->provider->calls );
		$this->assertCount( 1, $this->upcoming(), 'the chain goes on' );
	}

	/**
	 * A proposal that belongs to a cancelled run can never be approved, so it must not block the skill.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_proposal_of_a_cancelled_run_does_not_block(): void {
		$this->schedule->enable( $this->admin );
		$run_id = $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );
		$this->store->add_proposal( (int) $run_id, 'plan_post', [ 'title' => 't', 'content' => 'c', 'analysis' => 'a' ], 's', [] );
		$this->assertTrue( $this->store->has_waiting_proposal( WeeklyBriefing::SLUG ) );

		$this->engine->cancel( (int) $run_id );

		$this->assertFalse( $this->store->has_waiting_proposal( WeeklyBriefing::SLUG ) );
	}

	/**
	 * A provider with no key of its own would go through Plume's service, which has no background lane here (no Worker
	 * has said so): nothing is called, nothing proposed, the chain goes on.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_managed_route_is_skipped_without_a_call(): void {
		$this->schedule->enable( $this->admin );
		$this->text_factory->provider = new FakeTextProvider( 'claude' );
		$first                   = $this->upcoming()[0];

		$run = $this->finish( $first );

		$this->assertSame( 'done', $run['status'] );
		$this->assertStringContainsString( WeeklyBriefing::lane_unavailable_message(), $run['summary'] );
		$this->assertSame( [], $this->text_factory->provider->calls );
		$this->assertCount( 0, $this->store->proposals( $first ) );
		$this->assertCount( 1, $this->upcoming(), 'a skipped week does not end the chain' );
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
	 * A site with no key runs on Plume's service when the lane is on: every call is inside the run's scope, every
	 * charge is counted and never switches the briefing off, and one proposal is saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_managed_site_runs_the_briefing_on_the_lane_and_a_charge_is_normal(): void {
		$this->lane_on();
		$this->schedule->enable( $this->admin );
		$claude          = new FakeTextProvider( 'claude' );
		$claude->credits = 3;
		$this->text_factory->provider = $claude;
		$first = $this->upcoming()[0];

		$run = $this->finish( $first );

		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( 6, $run['spent'], 'both calls are counted against the run' );
		$this->assertSame( [ 'chat', 'generator' ], $claude->calls );
		$this->assertSame( [ $first, $first ], $claude->scope, 'every call ran inside the run scope' );
		$this->assertFalse( BackgroundScope::active(), 'and the scope ended with the step' );
		$this->assertStringContainsString( 'Proposed "Winter gardening tips" for ', $run['summary'] );
		$this->assertStringNotContainsString( 'switched off', $run['summary'] );
		$this->assertTrue( $this->schedule->enabled(), 'a managed charge never switches the briefing off' );
		$this->assertCount( 1, $this->store->proposals( $first ) );
		$this->assertCount( 1, $this->upcoming() );
	}

	/**
	 * The allowance being used up ends the run with the Worker's code and proposes nothing. Next Monday is still queued.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_used_up_allowance_fails_the_run_with_its_code_and_proposes_nothing(): void {
		$this->lane_on();
		$this->schedule->enable( $this->admin );
		$claude             = new FakeTextProvider( 'claude' );
		$claude->mode       = 'error';
		$claude->error_code = 'background_budget_exhausted';
		$this->text_factory->provider = $claude;
		$first = $this->upcoming()[0];

		$run = $this->finish( $first );

		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( 'background_budget_exhausted', $run['error_code'] );
		$this->assertCount( 0, $this->store->proposals( $first ) );
		$this->assertTrue( $this->schedule->enabled() );
		$this->assertCount( 1, $this->upcoming(), 'it tries again next Monday' );
	}

	/**
	 * A charge on a connected or own route is still a surprise: the old rule stays for them.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_charge_on_an_own_route_still_switches_the_briefing_off(): void {
		$this->schedule->enable( $this->admin );
		$this->provider->credits   = 2;
		$this->provider->charge_on = 'generator';
		$first                     = $this->upcoming()[0];

		$run = $this->finish( $first );

		$this->assertStringContainsString( 'switched off because your AI provider reported a charge', $run['summary'] );
		$this->assertFalse( $this->schedule->enabled() );
	}

	/**
	 * The real path: the Claude provider with no key calls the lane's address, sends the run number, spends from the
	 * run, and leaves the credit meters a person reads exactly as they were, whatever the reply carries.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_real_managed_path_posts_to_the_lane_and_leaves_the_meters_alone(): void {
		$this->lane_on();
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		update_option( 'plume_default_provider', 'claude' );
		$sent = [];
		$mock = function ( $pre, $args, $url ) use ( &$sent ) {
			if ( ! str_contains( (string) $url, '/v1/chat/background' ) ) {
				return $pre;
			}
			$body   = json_decode( (string) $args['body'], true );
			$sent[] = [ $url, $body ];
			$text   = 'generator' === $body['feature'] ? "## Start with the soil\n\nWrite about soil." : '';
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
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );
		$skill = new WeeklyBriefing( new \Plume\Providers\ProviderFactory( new ProviderSettings() ), new ProviderSettings(), $this->store, $this->schedule );
		remove_all_filters( 'plume_background_run_handlers' );
		add_filter( 'plume_background_run_handlers', static fn( array $handlers ): array => [ WeeklyBriefing::SLUG => $skill ] + $handlers );
		$this->schedule->enable( $this->admin );
		$first = $this->upcoming()[0];

		$run = $this->finish( $first );
		remove_filter( 'pre_http_request', $mock, 10 );

		$this->assertSame( 'done', $run['status'], (string) $run['summary'] );
		$this->assertCount( 2, $sent, 'exactly two calls, both to the lane' );
		foreach ( $sent as [ $url, $body ] ) {
			$this->assertStringEndsWith( '/v1/chat/background', (string) $url );
			$this->assertSame( (string) $first, $body['run_id'] );
			$this->assertArrayNotHasKey( 'stream', $body );
		}
		$this->assertSame( 8, $run['spent'] );
		$this->assertSame( [], get_option( UsageTracker::SITE_USED_OPTION, [] ), 'the site-wide credit figure was never written' );
		$this->assertCount( 1, $this->store->proposals( $first ) );
	}

	/**
	 * An old Worker (a 404 from the lane address) spends nothing and fails the run safely.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_old_worker_fails_safe_with_no_spend(): void {
		$this->lane_on();
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		update_option( 'plume_default_provider', 'claude' );
		$mock = static function ( $pre, $args, $url ) {
			if ( ! str_contains( (string) $url, '/v1/chat' ) ) {
				return $pre;
			}
			return [
				'headers'  => [],
				'body'     => '{"error":"Not found"}',
				'response' => [ 'code' => 404, 'message' => 'Not Found' ],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );
		$skill = new WeeklyBriefing( new \Plume\Providers\ProviderFactory( new ProviderSettings() ), new ProviderSettings(), $this->store, $this->schedule );
		remove_all_filters( 'plume_background_run_handlers' );
		add_filter( 'plume_background_run_handlers', static fn( array $handlers ): array => [ WeeklyBriefing::SLUG => $skill ] + $handlers );
		$this->schedule->enable( $this->admin );
		$first = $this->upcoming()[0];

		$run = $this->finish( $first );
		remove_filter( 'pre_http_request', $mock, 10 );

		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( 'background_unavailable', $run['error_code'] );
		$this->assertSame( 0, $run['spent'] );
		$this->assertCount( 0, $this->store->proposals( $first ) );
	}

	/**
	 * A site with no key can switch the briefing on when the lane is on, and is refused with a plain sentence when it is not.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_managed_site_can_switch_it_on_only_when_the_lane_is_on(): void {
		update_option( 'plume_default_provider', 'claude' );
		$on = new \WP_REST_Request( 'POST', '/plume/v1/weekly-briefing' );
		$on->set_param( 'enabled', true );

		$refused = rest_do_request( $on );
		$this->assertSame( 422, $refused->get_status() );
		$this->assertSame( WeeklyBriefing::lane_unavailable_message(), $refused->get_data()['message'] ?? $refused->get_data()['error'] ?? '' );

		$this->lane_on();
		$accepted = rest_do_request( $on );
		$this->assertSame( 200, $accepted->get_status() );
		$this->assertTrue( $accepted->get_data()['enabled'] );
	}

	/**
	 * A site with a key for another provider only is told the same, not served by Plume.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_missing_key_is_the_same_skip(): void {
		$this->schedule->enable( $this->admin );
		$this->text_factory->key_missing = true;

		$run = $this->finish( $this->upcoming()[0] );

		$this->assertStringContainsString( WeeklyBriefing::no_provider_message(), $run['summary'] );
	}

	/**
	 * Provider trouble ends the run with a code the Activity screen can explain, and proposes nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_provider_trouble_ends_the_run_with_a_known_code(): void {
		$cases = [
			[ 'rate_limit', 0, 'rate_limit_exceeded' ],
			[ 'garbage', 0, 'idea_unreadable' ],
			[ 'ok', 4, 'unexpected_charge' ],
		];
		foreach ( $cases as [ $mode, $credits, $code ] ) {
			$this->provider->mode    = $mode;
			$this->provider->credits = $credits;
			$run_id                  = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );
			$this->schedule->enable( $this->admin );

			$run = $this->finish( $run_id );

			$this->assertSame( 'failed', $run['status'], $mode );
			$this->assertSame( $code, $run['error_code'], $mode );
			$this->assertCount( 0, $this->store->proposals( $run_id ), $mode );
		}
	}

	/**
	 * A charge on the idea step fails the run, and the briefing switches itself off with a reason.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_charge_on_the_idea_step_switches_the_briefing_off(): void {
		$this->schedule->enable( $this->admin );
		$this->provider->credits = 4;

		$run = $this->finish( $this->upcoming()[0] );

		$this->assertSame( 'unexpected_charge', $run['error_code'] );
		$this->assertFalse( $this->schedule->enabled() );
		$this->assertSame( [], $this->upcoming() );
		$this->assertNotSame( '', $this->schedule->state()['offReason'] );
	}

	/**
	 * A charge on the write step keeps the post that was paid for, then switches the briefing off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_charge_on_the_write_step_keeps_the_post_and_switches_the_briefing_off(): void {
		$this->schedule->enable( $this->admin );
		$first          = $this->upcoming()[0];
		$this->provider->charge_on = 'generator';
		$this->provider->credits   = 2;

		$run = $this->finish( $first );

		$this->assertCount( 1, $this->store->proposals( $first ), 'the paid post is saved' );
		$this->assertSame( 'done', $run['status'] );
		$this->assertFalse( $this->schedule->enabled() );
		$this->assertSame( [], $this->upcoming(), 'next Monday is not queued' );
		$this->assertStringContainsString( 'switched off because your AI provider reported a charge', $run['summary'] );
	}

	/**
	 * A second run that starts while an older one is in progress stops without calling the provider.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_newer_run_stops_while_an_older_one_is_in_progress(): void {
		$this->schedule->enable( $this->admin );
		$older = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );
		$newer = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );
		$this->engine->run_step( $older );

		$run = $this->finish( $newer );

		$this->assertSame( 'done', $run['status'] );
		$this->assertStringContainsString( 'Another briefing is already being prepared', $run['summary'] );
		$this->assertCount( 0, $this->store->proposals( $newer ) );
	}

	/**
	 * A Monday run that falls due while a manual run is between steps stops, whatever their ids.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_monday_run_stops_while_a_manual_run_is_between_steps(): void {
		$this->schedule->enable( $this->admin );
		$monday = $this->upcoming()[0];
		$manual = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );
		$this->engine->run_step( $manual );
		$this->provider->calls = [];

		$run = $this->finish( $monday );

		$this->assertStringContainsString( 'Another briefing is already being prepared', $run['summary'] );
		$this->assertSame( [], $this->provider->calls );
	}

	/**
	 * In a background run nobody is signed in, so the day finder must read the run user's rights, not the current user's.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_day_finder_counts_other_authors_posts_for_an_administrator_with_nobody_signed_in(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$day    = ( new \DateTimeImmutable( '+3 days', wp_timezone() ) )->format( 'Y-m-d' );
		$local  = $day . ' 12:00:00';
		$post   = self::factory()->post->create(
			[
				'post_author'   => $author,
				'post_status'   => 'future',
				'post_date'     => $local,
				'post_date_gmt' => get_gmt_from_date( $local ),
			]
		);
		wp_set_current_user( 0 );

		$days = \Plume\Content\SiteCalendar::occupied_days( $this->admin, $day );

		$this->assertContains( $day, $days, "an administrator's calendar includes the other author's post" );
		$this->assertGreaterThan( 0, $post );
	}

	/**
	 * Run it now is refused for two minutes after a start, even when that run has already ended.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_run_now_is_refused_again_straight_after_a_start(): void {
		$this->schedule->enable( $this->admin );
		$run_id = $this->schedule->run_now( $this->admin );
		$this->assertIsInt( $run_id );
		$this->finish( $run_id );

		$again = $this->schedule->run_now( $this->admin );

		$this->assertWPError( $again );
		$this->assertSame( 'weekly_briefing_busy', $again->get_error_code() );

		update_option( WeeklyBriefingSchedule::LOCK_OPTION, time() - 600, false );
		$this->assertIsInt( $this->schedule->run_now( $this->admin ) );
	}

	/**
	 * With scheduling switched off nothing is called, because the proposal could not be saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_scheduling_switched_off_means_no_provider_call(): void {
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		$this->schedule->enable( $this->admin );

		$run = $this->finish( $this->upcoming()[0] );

		$this->assertStringContainsString( 'Scheduling posts is switched off', $run['summary'] );
		$this->assertSame( [], $this->provider->calls );
	}

	/**
	 * Run now works beside the queued Monday run, is refused while one is active, and never touches the Monday run.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_run_now_is_refused_while_one_is_active_and_leaves_monday_alone(): void {
		$off = $this->schedule->run_now( $this->admin );
		$this->assertWPError( $off );
		$this->assertSame( 'weekly_briefing_off', $off->get_error_code() );

		$this->schedule->enable( $this->admin );
		$monday = $this->upcoming();
		$run_id = $this->schedule->run_now( $this->admin );
		$this->assertIsInt( $run_id );

		$again = $this->schedule->run_now( $this->admin );
		$this->assertWPError( $again );
		$this->assertSame( 'weekly_briefing_busy', $again->get_error_code() );
		$this->assertTrue( $this->schedule->state()['running'] );

		$this->finish( $run_id );
		$this->assertSame( $monday, $this->upcoming() );
	}

	/**
	 * A person's Stop of the queued run stops the chain, the daily check leaves it, and off then on restores it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_stop_is_respected_until_the_switch_is_turned_off_and_on(): void {
		$this->schedule->enable( $this->admin );
		$this->engine->cancel( $this->upcoming()[0] );

		$this->schedule->arm( true );
		WeeklyBriefingSchedule::heal();

		$this->assertSame( [], $this->upcoming() );
		$this->assertTrue( $this->schedule->state()['stopped'] );

		$this->schedule->disable();
		$this->schedule->enable( $this->admin );
		$this->assertCount( 1, $this->upcoming() );
	}

	/**
	 * A chain broken without a Stop is put back, and two racing Monday runs converge on the oldest.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_broken_chain_is_healed_and_duplicates_converge(): void {
		$this->schedule->enable( $this->admin );
		$lost = $this->upcoming()[0];
		$this->store->update( $lost, [ 'status' => RunStore::FAILED ], RunStore::QUEUED );
		as_unschedule_all_actions( RunEngine::STEP_HOOK, [ $lost ], RunEngine::GROUP );

		$this->schedule->arm( true );
		$this->assertCount( 1, $this->upcoming() );

		$keep  = $this->upcoming()[0];
		$extra = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'schedule', 'weekly', 3 * DAY_IN_SECONDS );
		$this->schedule->arm();

		$this->assertSame( [ $keep ], $this->upcoming() );
		$this->assertSame( 'superseded', $this->store->get( $extra )['error_code'] );
		$this->assertNotSame( 'superseded', $this->store->latest_run( WeeklyBriefing::SLUG, 'schedule' )['error_code'] );
	}

	/**
	 * A queued row with no job is lost only when it is old enough, and a slow healthy run is never marked dead.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_lost_rows_are_replaced_but_healthy_ones_are_not(): void {
		global $wpdb;
		$this->schedule->enable( $this->admin );
		$row = $this->upcoming()[0];
		as_unschedule_all_actions( RunEngine::STEP_HOOK, [ $row ], RunEngine::GROUP );

		$this->schedule->arm();
		$this->assertSame( [ $row ], $this->upcoming(), 'fresh: not called lost' );

		$wpdb->update( Schema::table( 'runs' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 1200 ) ], [ 'id' => $row ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->schedule->arm();
		$this->assertSame( 'queue_lost', $this->store->get( $row )['error_code'] );
		$this->assertCount( 1, $this->upcoming() );

		$slow = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );
		$this->store->claim( $slow );
		$wpdb->update( Schema::table( 'runs' ), [ 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 7200 ) ], [ 'id' => $slow ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		as_enqueue_async_action( RunEngine::STEP_HOOK, [ $slow ], RunEngine::GROUP );
		$this->schedule->arm();
		$this->assertSame( 'running', $this->store->get( $slow )['status'], 'a job is behind it' );

		as_unschedule_all_actions( RunEngine::STEP_HOOK, [ $slow ], RunEngine::GROUP );
		$this->schedule->arm();
		$this->assertSame( 'step_died', $this->store->get( $slow )['error_code'] );
	}

	/**
	 * Only a person who can no longer publish switches the briefing off, and the panel is told why.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_user_who_can_no_longer_publish_switches_it_off_with_a_reason(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->schedule->enable( $editor );
		$this->engine->cancel( $this->upcoming()[0] );
		$this->store->update( (int) $this->store->latest_run( WeeklyBriefing::SLUG, 'schedule' )['id'], [ 'error_code' => 'superseded' ], RunStore::CANCELLED );
		( new \WP_User( $editor ) )->set_role( 'subscriber' );

		$result = $this->schedule->arm();

		$this->assertWPError( $result );
		$this->assertSame( 'forbidden', $result->get_error_code() );
		$this->assertFalse( $this->schedule->enabled() );
		$this->assertNotSame( '', $this->schedule->state()['offReason'] );
	}

	/**
	 * Switching off stops every run that is waiting or in progress, and a step that meets the off switch does nothing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_switching_off_cancels_every_live_run(): void {
		$this->schedule->enable( $this->admin );
		$manual = (int) $this->engine->start( WeeklyBriefing::SLUG, $this->admin, 0, 'now', 'manual' );

		$this->schedule->disable();

		$this->assertSame( [], $this->store->skill_runs( WeeklyBriefing::SLUG, [ RunStore::QUEUED, RunStore::RUNNING ] ) );
		$this->assertSame( 'cancelled', $this->store->get( $manual )['status'] );
		$this->engine->run_step( $manual );
		$this->assertSame( [], $this->provider->calls );
	}

	/**
	 * The routes: an administrator reads and switches, an editor and a visitor are refused, and switching on needs a provider of the site's own.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_routes_decide_with_the_real_answer(): void {
		$get = rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/weekly-briefing' ) );
		$this->assertSame( 200, $get->get_status() );
		$this->assertSame( [ 'enabled', 'running', 'stopped', 'nextRunAt', 'route', 'offReason' ], array_keys( $get->get_data() ) );

		$on = new \WP_REST_Request( 'POST', '/plume/v1/weekly-briefing' );
		$on->set_param( 'enabled', true );
		$refused = rest_do_request( $on );
		$this->assertSame( 422, $refused->get_status() );
		$this->assertSame( 'weekly_briefing_no_provider', $refused->get_data()['code'] );
		$this->assertFalse( $this->schedule->enabled() );

		( new ProviderSettings() )->set_api_key( 'claude', 'sk-ant-test' );
		update_option( 'plume_default_provider', 'claude' );
		$accepted = rest_do_request( $on );
		$this->assertSame( 200, $accepted->get_status() );
		$this->assertTrue( $accepted->get_data()['enabled'] );
		( new ProviderSettings() )->delete_api_key( 'claude' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertContains( rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/weekly-briefing' ) )->get_status(), [ 401, 403 ] );
	}
}
