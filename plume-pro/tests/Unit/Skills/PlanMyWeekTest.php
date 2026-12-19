<?php
/**
 * Unit tests for the Plan my week skill.
 *
 * @package Plume\Pro\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Skills;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Extension\Hooks;
use Plume\Pro\Skills\PlanMyWeek;
use Plume\Pro\Skills\PlanMyWeekSettings;
use Plume\Runs\StepResult;

/**
 * Walks the three steps with a context whose answers the test chooses.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekTest extends TestCase {

	private FakeSite $site;

	protected function setUp(): void {
		parent::setUp();
		FakeSite::skip_unless_contract();
		Monkey\setUp();
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		Functions\stubTranslationFunctions();
		Functions\when( '_n' )->alias( static fn( $one, $many, $count ) => 1 === (int) $count ? $one : $many );
		$this->site = new FakeSite();
		Functions\when( 'user_can' )->justReturn( true );
		PlanMyWeekSettings::set_enabled( true, 7 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function skill( bool $licensed = true ): PlanMyWeek {
		return new PlanMyWeek( static fn(): bool => $licensed );
	}

	/**
	 * Run one step with the given saved state.
	 *
	 * @param PlanMyWeek          $skill The skill.
	 * @param array<string,mixed> $state The state the last step kept.
	 * @return StepResult
	 */
	private function step( PlanMyWeek $skill, array $state = [] ): StepResult {
		$this->site->state = $state;
		return $skill->step( $this->site->context );
	}

	/**
	 * State of a run that has finished its ideas and is writing.
	 *
	 * @param array<string,mixed> $extra Values to add or replace.
	 * @return array<string,mixed>
	 */
	private function writing( array $extra = [] ): array {
		return array_merge(
			[
				'stage'   => 'write',
				'token'   => 'token123',
				'ideas'   => [
					[ 'day' => '2026-12-21', 'title' => 'First', 'reason' => 'Because one' ],
					[ 'day' => '2026-12-23', 'title' => 'Second', 'reason' => 'Because two' ],
				],
				'next'    => 0,
				'saved'   => 0,
				'manual'  => false,
				'retried' => false,
			],
			$extra
		);
	}

	public function test_it_needs_the_right_to_publish_and_has_its_own_slug(): void {
		$this->assertSame( 'plan-my-week', PlanMyWeek::SLUG );
		$this->assertSame( 'publish_posts', $this->skill()->capability() );
	}

	public function test_a_run_cannot_spend_less_than_a_full_week(): void {
		// Four posts at the Worker's flat 10 credits, and the ideas at about 3.
		$this->assertGreaterThanOrEqual( 4 * 10 + 3, PlanMyWeek::RUN_BUDGET );
	}

	public function test_register_adds_the_skill_and_keeps_the_others(): void {
		$added = [];
		Functions\when( 'add_filter' )->alias(
			static function ( string $name, callable $callback ) use ( &$added ) {
				$added[ $name ] = $callback;
				return true;
			}
		);

		PlanMyWeek::register();

		$this->assertArrayHasKey( Hooks::BACKGROUND_SKILLS, $added );
		$other    = new PlanMyWeek();
		$handlers = $added[ Hooks::BACKGROUND_SKILLS ]( [ 'other' => $other ] );
		$this->assertSame( $other, $handlers['other'] );
		$this->assertInstanceOf( PlanMyWeek::class, $handlers[ PlanMyWeek::SLUG ] );
		$this->assertInstanceOf( PlanMyWeek::class, $added[ Hooks::BACKGROUND_SKILLS ]( 'not an array' )[ PlanMyWeek::SLUG ] );
	}

	public function test_gather_stops_when_switched_off_and_spends_nothing(): void {
		PlanMyWeekSettings::set_enabled( false, 0 );

		$result = $this->step( $this->skill() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'switched off', $result->text );
		$this->assertSame( 0, $this->site->count( 'free_days' ) );
	}

	public function test_gather_stops_when_paused_unless_a_person_pressed_the_button(): void {
		PlanMyWeekSettings::set_paused( 'Planning is paused.' );

		$scheduled = $this->step( $this->skill() );
		$this->assertSame( StepResult::DONE, $scheduled->kind );
		$this->assertSame( 'Planning is paused.', $scheduled->text );
		$this->assertSame( 0, $this->site->count( 'free_days' ) );

		$this->site->transients[ PlanMyWeek::MANUAL ] = '1';
		$this->site->free_days                        = [ '2026-12-21' ];
		$manual                                       = $this->step( $this->skill() );
		$this->assertSame( StepResult::NEXT, $manual->kind );
		$this->assertTrue( $manual->state['manual'] );
		$this->assertSame( '', PlanMyWeekSettings::paused() );
	}

	public function test_gather_declines_without_a_paid_licence_before_any_call(): void {
		$result = $this->step( $this->skill( false ) );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'licence is not active', $result->text );
		$this->assertSame( 0, $this->site->count( 'free_days' ) );
		$this->assertArrayNotHasKey( PlanMyWeek::LOCK, $this->site->options );
	}

	public function test_the_licence_check_fails_closed_without_the_sdk(): void {
		// No product id in a test, so the SDK never starts.
		$result = $this->step( new PlanMyWeek() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'licence is not active', $result->text );
	}

	public function test_gather_stops_a_second_run_while_one_holds_the_lock(): void {
		$this->site->options[ PlanMyWeek::LOCK ] = 'someone else:' . time();

		$result = $this->step( $this->skill() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'already going', $result->text );
		$this->assertSame( 0, $this->site->count( 'free_days' ) );
		$this->assertStringStartsWith( 'someone else:', $this->site->options[ PlanMyWeek::LOCK ], 'The other run keeps its lock.' );
	}

	public function test_a_full_calendar_ends_the_run_and_releases_the_lock(): void {
		$this->site->free_days = [];

		$result = $this->step( $this->skill() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( 'Your calendar is full for the next week, so no posts were planned.', $result->text );
		$this->assertArrayNotHasKey( PlanMyWeek::LOCK, $this->site->options );
	}

	public function test_gather_asks_for_the_saved_number_of_days_and_keeps_the_flags(): void {
		PlanMyWeekSettings::set_per_week( 2 );
		$this->site->free_days                        = [ '2026-12-21', '2026-12-23' ];
		$this->site->transients[ PlanMyWeek::RETRY ] = '1';

		$result = $this->step( $this->skill() );

		$this->assertSame( [ 2 ], $this->site->args( 'free_days' ) );
		$this->assertSame( StepResult::NEXT, $result->kind );
		$this->assertSame( 'ideas', $result->state['stage'] );
		$this->assertSame( [ '2026-12-21', '2026-12-23' ], $result->state['days'] );
		$this->assertTrue( $result->state['retried'] );
		$this->assertFalse( $result->state['manual'] );
		$this->assertStringStartsWith( 'token123:', $this->site->options[ PlanMyWeek::LOCK ] );
		$this->assertArrayNotHasKey( PlanMyWeek::RETRY, $this->site->transients, 'A flag is read once.' );
	}

	public function test_ideas_become_the_posts_to_write(): void {
		$this->site->ideas = [
			'ideas' => [
				[ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ],
			],
		];

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ], 'manual' => true, 'retried' => false ] );

		$this->assertSame( StepResult::NEXT, $result->kind );
		$this->assertSame( 'write', $result->state['stage'] );
		$this->assertSame( 0, $result->state['next'] );
		$this->assertSame( 0, $result->state['saved'] );
		$this->assertTrue( $result->state['manual'] );
		$this->assertSame( 'A', $result->state['ideas'][0]['title'] );
		$this->assertSame( [ [ '2026-12-21' ] ], [ $this->site->args( 'ideas' )[0] ] );
	}

	public function test_no_readable_ideas_ends_the_run_with_a_sentence(): void {
		$this->site->ideas                       = [ 'ideas' => [] ];
		$this->site->options[ PlanMyWeek::LOCK ] = 'token123:' . time();

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ] ] );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'No post ideas', $result->text );
		$this->assertArrayNotHasKey( PlanMyWeek::LOCK, $this->site->options );
	}

	public function test_an_ideas_error_ends_the_run_and_releases_the_lock(): void {
		$this->site->ideas                          = [ 'error' => 'background_budget_exhausted', 'message' => 'Your background allowance is used up.' ];
		$this->site->options[ PlanMyWeek::LOCK ] = 'token123:' . time();

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ], 'manual' => false, 'retried' => false ] );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( 'No posts were planned. Your background allowance is used up.', $result->text );
		$this->assertArrayNotHasKey( PlanMyWeek::LOCK, $this->site->options );
	}

	public function test_a_busy_service_on_a_scheduled_run_queues_one_retry(): void {
		$this->site->ideas = [ 'error' => 'background_busy', 'message' => 'Busy.' ];
		$started           = [];
		\Patchwork\redefine(
			Api::class . '::start_background_run',
			static function ( string $skill, int $user, int $budget, int $delay = 0 ) use ( &$started ) {
				$started[] = [ $skill, $user, $budget, $delay ];
				return 55;
			}
		);

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ], 'manual' => false, 'retried' => false ] );

		$this->assertSame( [ [ 'plan-my-week', 7, PlanMyWeek::RUN_BUDGET, 1800 ] ], $started );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'try again in 30 minutes', $result->text );
		$this->assertSame( '1', $this->site->transients[ PlanMyWeek::RETRY ] );
	}

	/**
	 * @dataProvider busy_without_retry
	 *
	 * @param bool $manual  Whether a person pressed the button.
	 * @param bool $retried Whether this is already the retry.
	 */
	public function test_a_busy_service_is_not_retried_for_a_button_press_or_a_retry( bool $manual, bool $retried ): void {
		$this->site->ideas = [ 'error' => 'background_busy', 'message' => 'Busy.' ];
		\Patchwork\redefine( Api::class . '::start_background_run', static fn() => $this->fail( 'No retry expected.' ) );

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ], 'manual' => $manual, 'retried' => $retried ] );

		$this->assertSame( 'No posts were planned. Busy.', $result->text );
	}

	/**
	 * @return array<string,array{0:bool,1:bool}>
	 */
	public static function busy_without_retry(): array {
		return [
			'a person pressed the button' => [ true, false ],
			'this is the retry'           => [ false, true ],
		];
	}

	public function test_a_retry_that_cannot_be_queued_falls_back_to_the_plain_sentence(): void {
		$this->site->ideas = [ 'error' => 'background_busy', 'message' => 'Busy.' ];
		\Patchwork\redefine( Api::class . '::start_background_run', static fn() => new \WP_Error( 'queue_unavailable' ) );

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ], 'manual' => false, 'retried' => false ] );

		$this->assertSame( 'No posts were planned. Busy.', $result->text );
		$this->assertArrayNotHasKey( PlanMyWeek::RETRY, $this->site->transients );
	}

	public function test_a_charge_reported_by_the_ideas_call_switches_planning_off(): void {
		$this->site->ideas = [ 'error' => 'unexpected_charge', 'message' => 'Your provider charged.' ];

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ] ] );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertStringContainsString( 'switched off because your AI provider reported a cost Plume did not expect', $result->text );
	}

	public function test_write_saves_a_dated_proposal_and_moves_on(): void {
		$result = $this->step( $this->skill(), $this->writing() );

		$this->assertSame( [ 'First', 'Because one' ], $this->site->args( 'draft' ) );
		[ $tool, $args, $summary, $facts ] = $this->site->args( 'call' );
		$this->assertSame( 'plan_post', $tool );
		$this->assertSame( 'First', $args['title'] );
		$this->assertSame( 'Body', $args['content'] );
		$this->assertSame( 'Because one', $args['analysis'] );
		$this->assertSame( 'draft', $args['status'] );
		$this->assertStringContainsString( 'First', $summary );
		$this->assertSame( [ 'scheduled_for' => '2026-12-21T09:00' ], $facts, 'The date is the calendar\'s, never the model\'s.' );
		$this->assertSame( StepResult::NEXT, $result->kind );
		$this->assertSame( 1, $result->state['next'] );
		$this->assertSame( 1, $result->state['saved'] );
	}

	public function test_write_falls_back_to_the_title_when_the_idea_has_no_reason(): void {
		$state                    = $this->writing();
		$state['ideas'][0]['reason'] = '';

		$this->step( $this->skill(), $state );

		$this->assertSame( 'First', $this->site->args( 'call' )[1]['analysis'] );
	}

	public function test_the_last_post_ends_the_run_with_a_plain_summary_and_frees_the_lock(): void {
		$this->site->options[ PlanMyWeek::LOCK ] = 'token123:' . time();

		$result = $this->step( $this->skill(), $this->writing( [ 'next' => 2, 'saved' => 2 ] ) );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( 'Proposed 2 posts for the coming week. They are waiting for your review.', $result->text );
		$this->assertArrayNotHasKey( PlanMyWeek::LOCK, $this->site->options );
		$this->assertSame( 0, $this->site->count( 'draft' ), 'Nothing is written once the list is done.' );
	}

	public function test_a_single_post_is_worded_in_the_singular(): void {
		$state          = $this->writing( [ 'next' => 1, 'saved' => 1 ] );
		$state['ideas'] = [ $state['ideas'][0] ];

		$result = $this->step( $this->skill(), $state );

		$this->assertSame( 'Proposed 1 post for the coming week. It is waiting for your review.', $result->text );
	}

	public function test_a_failure_after_a_saved_post_keeps_it_and_says_so(): void {
		$this->site->drafts = [ [ 'error' => 'background_run_limit', 'message' => 'The allowance for this run is used up.' ] ];

		$result = $this->step( $this->skill(), $this->writing( [ 'next' => 1, 'saved' => 1 ] ) );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( 'Proposed 1 of 2 posts for the coming week. It then stopped. The allowance for this run is used up.', $result->text );
		$this->assertSame( 0, $this->site->count( 'call' ), 'Nothing is saved after a failed draft.' );
	}

	public function test_a_failed_first_draft_plans_nothing(): void {
		$this->site->drafts = [ [ 'error' => 'post_empty', 'message' => '' ] ];

		$result = $this->step( $this->skill(), $this->writing() );

		$this->assertStringStartsWith( 'No posts were planned.', $result->text );
		$this->assertStringContainsString( 'could not reach the text service', $result->text );
	}

	public function test_a_refused_first_save_pauses_the_weeks_that_follow(): void {
		$this->site->writes = [ [ 'error' => 'Scheduling posts is switched off in the Plume settings.' ] ];

		$result = $this->step( $this->skill(), $this->writing() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'Plume could not save a post for review: Scheduling posts is switched off', $result->text );
		$this->assertStringContainsString( 'Planning is paused.', PlanMyWeekSettings::paused() );
		$this->assertStringContainsString( 'press Plan now', PlanMyWeekSettings::paused() );
		$this->assertStringContainsString( 'Scheduling posts is switched off', PlanMyWeekSettings::paused() );
	}

	public function test_a_refused_later_save_does_not_pause(): void {
		$this->site->writes = [ [ 'error' => 'Refused.' ] ];

		$result = $this->step( $this->skill(), $this->writing( [ 'next' => 1, 'saved' => 1 ] ) );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( '', PlanMyWeekSettings::paused() );
	}

	public function test_a_charge_on_a_free_route_keeps_the_post_and_switches_planning_off(): void {
		$this->site->drafts = [ [ 'content' => 'Body', 'unexpected_charge' => true ] ];

		$result = $this->step( $this->skill(), $this->writing() );

		$this->assertSame( 1, $this->site->count( 'call' ), 'The post that was paid for is saved.' );
		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertStringContainsString( 'switched off because your AI provider reported a cost Plume did not expect', $result->text );
	}

	public function test_a_lock_that_belongs_to_another_run_is_never_released(): void {
		$this->site->options[ PlanMyWeek::LOCK ] = 'another token:' . time();

		$this->step( $this->skill(), $this->writing( [ 'next' => 2, 'saved' => 2 ] ) );

		$this->assertStringStartsWith( 'another token:', $this->site->options[ PlanMyWeek::LOCK ] );
	}

	public function test_ideas_for_days_that_were_not_free_or_repeated_are_dropped(): void {
		$this->site->ideas = [
			'ideas' => [
				[ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ],
				[ 'day' => '2026-12-21', 'title' => 'A again', 'reason' => 'R' ],
				[ 'day' => '2026-12-30', 'title' => 'Not a free day', 'reason' => 'R' ],
				[ 'day' => '2026-12-23', 'title' => 'B', 'reason' => 'R' ],
			],
		];

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21', '2026-12-23' ] ] );

		$this->assertSame( [ 'A', 'B' ], array_column( $result->state['ideas'], 'title' ) );
	}

	public function test_ideas_for_no_free_day_end_the_run(): void {
		$this->site->ideas = [ 'ideas' => [ [ 'day' => '2027-01-01', 'title' => 'X', 'reason' => 'R' ] ] ];

		$result = $this->step( $this->skill(), [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ] ] );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'No post ideas', $result->text );
	}

	public function test_a_refused_save_after_an_unexpected_charge_still_switches_planning_off(): void {
		$this->site->drafts = [ [ 'content' => 'Body', 'unexpected_charge' => true ] ];
		$this->site->writes = [ [ 'error' => 'Refused.' ] ];

		$result = $this->step( $this->skill(), $this->writing( [ 'next' => 1, 'saved' => 1 ] ) );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertStringContainsString( 'Plume could not save a post for review: Refused.', $result->text );
		$this->assertStringContainsString( 'cost Plume did not expect', $result->text );
	}

	public function test_the_lock_cannot_be_taken_twice_but_an_old_one_is_replaced(): void {
		$this->site->options[ PlanMyWeek::LOCK ] = 'dead run:' . ( time() - PlanMyWeek::LOCK_LIFETIME - 5 );
		$this->site->free_days                   = [ '2026-12-21' ];

		$first = $this->step( $this->skill() );
		$this->assertSame( StepResult::NEXT, $first->kind, 'A lock left by a dead run is replaced.' );
		$this->assertStringStartsWith( 'token123:', $this->site->options[ PlanMyWeek::LOCK ] );

		$second = $this->step( $this->skill() );
		$this->assertSame( StepResult::DONE, $second->kind );
		$this->assertStringContainsString( 'already going', $second->text );
	}

	public function test_the_lock_outlives_the_longest_wait_between_two_steps(): void {
		// An hour, and up to ten per cent more, with room for a late WP-Cron.
		$this->assertGreaterThan( (int) ( 3600 * 1.1 ) * 1.5, PlanMyWeek::LOCK_LIFETIME );
	}

	public function test_every_step_of_the_owning_run_refreshes_its_lock(): void {
		$this->site->options[ PlanMyWeek::LOCK ] = 'token123:' . ( time() - 5000 );
		$this->assertTrue( PlanMyWeek::is_planning(), 'A lock refreshed 5000 seconds ago still holds.' );

		$this->step( $this->skill(), $this->writing() );

		$this->assertGreaterThanOrEqual( time() - 2, (int) substr( $this->site->options[ PlanMyWeek::LOCK ], -10 ) );
		$this->assertStringStartsWith( 'token123:', $this->site->options[ PlanMyWeek::LOCK ] );
	}

	public function test_a_late_run_never_writes_over_another_runs_lock_and_stops(): void {
		$this->site->options[ PlanMyWeek::LOCK ] = 'newer:' . time();

		$result = $this->step( $this->skill(), $this->writing() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'took over', $result->text );
		$this->assertSame( 0, $this->site->count( 'draft' ) );
		$this->assertSame( 0, $this->site->count( 'submit_draft' ) );
		$this->assertStringStartsWith( 'newer:', $this->site->options[ PlanMyWeek::LOCK ] );
	}

	public function test_a_run_whose_lock_has_gone_takes_it_again(): void {
		$this->step( $this->skill(), $this->writing() );

		$this->assertStringStartsWith( 'token123:', $this->site->options[ PlanMyWeek::LOCK ] );
	}

	private function job(): string {
		return '123e4567-e89b-12d3-a456-426614174000';
	}

	/**
	 * State of a run that is ready to ask for its ideas.
	 *
	 * @param array<string,mixed> $extra Values to add or replace.
	 * @return array<string,mixed>
	 */
	private function ideating( array $extra = [] ): array {
		return array_merge( [ 'stage' => 'ideas', 'token' => 'token123', 'days' => [ '2026-12-21' ], 'manual' => false, 'retried' => false, 'sync' => false ], $extra );
	}

	public function test_gather_remembers_a_plan_now_press(): void {
		$this->site->free_days                       = [ '2026-12-21' ];
		$this->site->transients[ PlanMyWeek::MANUAL ] = 'now';

		$result = $this->step( $this->skill() );

		$this->assertTrue( $result->state['sync'] );
		$this->assertTrue( $result->state['manual'] );
	}

	public function test_the_overnight_press_and_the_schedule_are_not_sync_runs(): void {
		$this->site->free_days                       = [ '2026-12-21' ];
		$this->site->transients[ PlanMyWeek::MANUAL ] = '1';

		$this->assertFalse( $this->step( $this->skill() )->state['sync'] );
	}

	public function test_ideas_are_sent_as_a_batch_job_and_the_run_waits_with_the_job_kept(): void {
		FakeSite::skip_unless_batch();
		$this->site->submit_ideas = [ [ 'job' => $this->job(), 'retry_after' => 180 ] ];

		$result = $this->step( $this->skill(), $this->ideating() );

		$this->assertSame( StepResult::WAIT, $result->kind );
		$this->assertSame( 180, $result->delay );
		$this->assertSame( $this->job(), $result->state['job'] );
		$this->assertSame( 'ideas', $result->state['stage'] );
		$this->assertSame( 0, $this->site->count( 'ideas' ), 'Nothing is asked for twice.' );
	}

	public function test_a_job_that_is_not_ready_keeps_the_run_waiting_with_the_same_state(): void {
		FakeSite::skip_unless_batch();
		$this->site->collect_ideas = [ [ 'pending' => true, 'retry_after' => 900 ] ];
		$state                     = $this->ideating( [ 'job' => $this->job() ] );

		$result = $this->step( $this->skill(), $state );

		$this->assertSame( StepResult::WAIT, $result->kind );
		$this->assertSame( 900, $result->delay );
		$this->assertSame( $state['job'], $result->state['job'] );
		$this->assertSame( [ $this->job(), [ '2026-12-21' ] ], $this->site->args( 'collect_ideas' ) );
		$this->assertSame( 0, $this->site->count( 'submit_ideas' ) );
	}

	public function test_collected_ideas_go_on_as_before_and_the_job_is_dropped(): void {
		FakeSite::skip_unless_batch();
		$this->site->collect_ideas = [ [ 'ideas' => [ [ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ] ] ] ];

		$result = $this->step( $this->skill(), $this->ideating( [ 'job' => $this->job() ] ) );

		$this->assertSame( StepResult::NEXT, $result->kind );
		$this->assertSame( 'write', $result->state['stage'] );
		$this->assertArrayNotHasKey( 'job', $result->state );
		$this->assertSame( 0, $result->state['collects'] );
	}

	public function test_a_final_collect_error_stops_the_run_and_never_asks_again_the_synchronous_way(): void {
		FakeSite::skip_unless_batch();
		$this->site->collect_ideas = [ [ 'error' => 'background_job_refused', 'message' => 'The AI model declined this request.' ] ];

		$result = $this->step( $this->skill(), $this->ideating( [ 'job' => $this->job() ] ) );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'declined', $result->text );
		$this->assertSame( 0, $this->site->count( 'ideas' ) );
		$this->assertSame( 0, $this->site->count( 'draft' ) );
	}

	public function test_trouble_fetching_a_result_waits_again_then_stops_after_three(): void {
		FakeSite::skip_unless_batch();
		$this->site->collect_ideas = [ [ 'error' => 'background_unavailable', 'message' => 'Not now.' ] ];
		$state                     = $this->ideating( [ 'job' => $this->job() ] );

		for ( $i = 1; $i <= PlanMyWeek::MAX_COLLECT_ERRORS; $i++ ) {
			$result = $this->step( $this->skill(), $state );
			$this->assertSame( StepResult::WAIT, $result->kind, "Try $i waits." );
			$this->assertSame( $this->job(), $result->state['job'] );
			$state = $result->state;
		}
		$last = $this->step( $this->skill(), $state );

		$this->assertSame( StepResult::DONE, $last->kind );
		$this->assertStringContainsString( 'Not now.', $last->text );
		$this->assertSame( 0, $this->site->count( 'ideas' ) );
	}

	public function test_use_sync_asks_the_usual_way_in_the_same_step_and_stays_direct(): void {
		FakeSite::skip_unless_batch();
		$this->site->ideas = [ 'ideas' => [ [ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ] ] ];

		$result = $this->step( $this->skill(), $this->ideating() );

		$this->assertSame( 1, $this->site->count( 'submit_ideas' ) );
		$this->assertSame( 1, $this->site->count( 'ideas' ) );
		$this->assertSame( StepResult::NEXT, $result->kind );
		$this->assertTrue( $result->state['direct'] );

		$this->step( $this->skill(), $this->writing( [ 'direct' => true ] ) );
		$this->assertSame( 0, $this->site->count( 'submit_draft' ), 'A direct run does not try a batch again.' );
		$this->assertSame( 1, $this->site->count( 'draft' ) );
	}

	public function test_a_use_sync_answer_is_never_shown_to_the_person(): void {
		FakeSite::skip_unless_batch();
		$this->site->ideas = [ 'ideas' => [ [ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ] ] ];

		$result = $this->step( $this->skill(), $this->ideating() );

		$this->assertStringNotContainsString( 'use_sync', json_encode( [ $result->kind, $result->text, $result->state ] ) );
		$this->assertSame( '', $result->text );
	}

	public function test_without_background_batch_nothing_is_ever_submitted(): void {
		$this->site->batch = false;
		$this->site->ideas = [ 'ideas' => [ [ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ] ] ];

		$this->step( $this->skill(), $this->ideating() );
		$this->step( $this->skill(), $this->writing() );

		$this->assertSame( 0, $this->site->count( 'submit_ideas' ) );
		$this->assertSame( 0, $this->site->count( 'submit_draft' ) );
		$this->assertSame( 1, $this->site->count( 'ideas' ) );
		$this->assertSame( 1, $this->site->count( 'draft' ) );
	}

	public function test_plan_now_never_submits(): void {
		FakeSite::skip_unless_batch();
		$this->site->ideas = [ 'ideas' => [ [ 'day' => '2026-12-21', 'title' => 'A', 'reason' => 'R' ] ] ];

		$this->step( $this->skill(), $this->ideating( [ 'sync' => true ] ) );
		$this->step( $this->skill(), $this->writing( [ 'sync' => true ] ) );

		$this->assertSame( 0, $this->site->count( 'submit_ideas' ) );
		$this->assertSame( 0, $this->site->count( 'submit_draft' ) );
	}

	public function test_a_post_is_sent_waited_for_then_saved_before_the_next_is_sent(): void {
		FakeSite::skip_unless_batch();
		$this->site->submit_drafts  = [ [ 'job' => $this->job(), 'retry_after' => 180 ] ];
		$this->site->collect_drafts = [ [ 'pending' => true, 'retry_after' => 180 ], [ 'content' => 'Body' ] ];

		$sent = $this->step( $this->skill(), $this->writing() );
		$this->assertSame( StepResult::WAIT, $sent->kind );
		$this->assertSame( $this->job(), $sent->state['job'] );
		$this->assertSame( 0, $this->site->count( 'call' ), 'Nothing saved yet.' );

		$pending = $this->step( $this->skill(), $sent->state );
		$this->assertSame( StepResult::WAIT, $pending->kind );
		$this->assertSame( 0, $this->site->count( 'call' ) );

		$saved = $this->step( $this->skill(), $pending->state );
		$this->assertSame( StepResult::NEXT, $saved->kind );
		$this->assertSame( 1, $this->site->count( 'call' ) );
		$this->assertSame( 'Body', $this->site->args( 'call' )[1]['content'] );
		$this->assertSame( 1, $saved->state['saved'] );
		$this->assertSame( 1, $saved->state['next'] );
		$this->assertArrayNotHasKey( 'job', $saved->state );
		$this->assertSame( 0, $this->site->count( 'draft' ) );
		$this->assertSame( 1, $this->site->count( 'submit_draft' ), 'The next post is sent in the next step.' );
	}

	public function test_a_failed_collected_draft_keeps_the_posts_already_saved(): void {
		FakeSite::skip_unless_batch();
		$this->site->collect_drafts = [ [ 'error' => 'post_empty', 'message' => 'The model gave no text.' ] ];

		$result = $this->step( $this->skill(), $this->writing( [ 'job' => $this->job(), 'next' => 1, 'saved' => 1 ] ) );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertStringContainsString( 'Proposed 1 of 2 posts', $result->text );
		$this->assertSame( 0, $this->site->count( 'draft' ) );
	}

	public function test_three_waiting_jobs_wait_and_retry_three_times_then_stop_without_paying_full_price(): void {
		FakeSite::skip_unless_batch();
		$this->site->submit_ideas = [ [ 'error' => 'background_jobs_limit', 'message' => 'Too many.' ] ];
		$state                    = $this->ideating( [ 'manual' => true ] );

		for ( $i = 1; $i <= PlanMyWeek::MAX_SUBMITS; $i++ ) {
			$result = $this->step( $this->skill(), $state );
			$this->assertSame( StepResult::WAIT, $result->kind );
			$this->assertSame( $i, $result->state['submits'] );
			$state = $result->state;
		}
		$last = $this->step( $this->skill(), $state );

		$this->assertSame( StepResult::DONE, $last->kind );
		$this->assertStringContainsString( 'Too many.', $last->text );
		$this->assertSame( 0, $this->site->count( 'ideas' ), 'No silent fall back to the full price route.' );
	}

	public function test_a_scheduled_run_with_nothing_saved_is_retried_once_when_the_service_holds_three_jobs(): void {
		FakeSite::skip_unless_batch();
		$this->site->submit_ideas = [ [ 'error' => 'background_jobs_limit', 'message' => 'Too many.' ] ];
		$started                  = [];
		\Patchwork\redefine(
			Api::class . '::start_background_run',
			static function ( string $skill, int $user, int $budget, int $delay = 0 ) use ( &$started ) {
				$started[] = $delay;
				return 56;
			}
		);

		$result = $this->step( $this->skill(), $this->ideating( [ 'submits' => PlanMyWeek::MAX_SUBMITS ] ) );

		$this->assertSame( [ 1800 ], $started );
		$this->assertStringContainsString( 'try again in 30 minutes', $result->text );
	}

	public function test_any_other_submit_error_stops_the_run_and_never_asks_the_usual_way(): void {
		FakeSite::skip_unless_batch();
		$this->site->submit_ideas = [ [ 'error' => 'background_job_pending', 'message' => 'A request from this run was still waiting.' ] ];

		$result = $this->step( $this->skill(), $this->ideating() );

		$this->assertSame( StepResult::DONE, $result->kind );
		$this->assertSame( 0, $this->site->count( 'ideas' ) );
	}

	public function test_a_run_that_ends_leaves_a_note_unless_the_person_chose_plan_now(): void {
		$this->site->ideas                       = [ 'ideas' => [] ];
		$this->site->options[ PlanMyWeek::LOCK ] = 'token123:' . time();
		$this->step( $this->skill(), $this->ideating() );
		$this->assertSame( 'No post ideas could be read, so no posts were planned.', $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ]['text'] );

		unset( $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ] );
		$this->step( $this->skill(), $this->ideating( [ 'sync' => true ] ) );
		$this->assertArrayNotHasKey( \Plume\Pro\Admin\PlanMyWeekNotice::OPTION, $this->site->options );
	}

	public function test_a_full_calendar_leaves_a_note_for_a_person_who_pressed_plan_overnight_only(): void {
		$this->site->free_days = [];

		$this->site->transients[ PlanMyWeek::MANUAL ] = '1';
		$this->step( $this->skill() );
		$this->assertStringContainsString( 'calendar is full', $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ]['text'] );

		unset( $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ] );
		$this->site->transients[ PlanMyWeek::MANUAL ] = 'now';
		$this->step( $this->skill() );
		$this->assertArrayNotHasKey( \Plume\Pro\Admin\PlanMyWeekNotice::OPTION, $this->site->options, 'Plan now waits for its answer.' );

		$this->step( $this->skill() );
		$this->assertArrayNotHasKey( \Plume\Pro\Admin\PlanMyWeekNotice::OPTION, $this->site->options, 'The Sunday run does not nag when the calendar is full.' );
	}

	public function test_every_early_end_of_a_plan_overnight_press_leaves_a_note(): void {
		$this->site->transients[ PlanMyWeek::MANUAL ] = '1';
		$this->step( $this->skill( false ) );
		$this->assertStringContainsString( 'licence is not active', $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ]['text'] );

		unset( $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ] );
		$this->site->transients[ PlanMyWeek::MANUAL ] = '1';
		$this->site->options[ PlanMyWeek::LOCK ]      = 'other:' . time();
		$this->step( $this->skill() );
		$this->assertStringContainsString( 'already going', $this->site->options[ \Plume\Pro\Admin\PlanMyWeekNotice::OPTION ]['text'] );
	}

	public function test_a_job_that_was_sent_is_still_collected_if_batch_is_no_longer_offered(): void {
		FakeSite::skip_unless_batch();
		$this->site->batch          = false;
		$this->site->collect_drafts = [ [ 'content' => 'Body' ] ];

		$result = $this->step( $this->skill(), $this->writing( [ 'job' => $this->job() ] ) );

		$this->assertSame( 1, $this->site->count( 'collect_draft' ) );
		$this->assertSame( 0, $this->site->count( 'draft' ), 'Never paid twice.' );
		$this->assertSame( StepResult::NEXT, $result->kind );

		$this->site->collect_ideas = [ [ 'pending' => true, 'retry_after' => 180 ] ];
		$waiting                   = $this->step( $this->skill(), $this->ideating( [ 'job' => $this->job() ] ) );
		$this->assertSame( StepResult::WAIT, $waiting->kind );
		$this->assertSame( 0, $this->site->count( 'ideas' ) );
	}

	public function test_a_use_sync_answer_in_the_write_stage_writes_the_post_the_usual_way(): void {
		FakeSite::skip_unless_batch();

		$result = $this->step( $this->skill(), $this->writing() );

		$this->assertSame( 1, $this->site->count( 'submit_draft' ) );
		$this->assertSame( 1, $this->site->count( 'draft' ) );
		$this->assertSame( StepResult::NEXT, $result->kind );
		$this->assertTrue( $result->state['direct'] );
		$this->assertSame( 1, $result->state['saved'] );
	}

	public function test_trouble_fetching_a_post_waits_again_and_a_run_keeps_what_it_saved(): void {
		FakeSite::skip_unless_batch();
		$this->site->collect_drafts = [ [ 'error' => 'background_unavailable', 'message' => 'Not now.' ] ];

		$result = $this->step( $this->skill(), $this->writing( [ 'job' => $this->job(), 'next' => 1, 'saved' => 1 ] ) );

		$this->assertSame( StepResult::WAIT, $result->kind );
		$this->assertSame( $this->job(), $result->state['job'] );
		$this->assertSame( 1, $result->state['collects'] );
		$this->assertSame( 1, $result->state['saved'] );
		$this->assertSame( 0, $this->site->count( 'call' ) );
	}
}
