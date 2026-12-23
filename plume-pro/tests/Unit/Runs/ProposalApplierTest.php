<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\ProposalApplier;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Tests\Helpers\RequiresEngine;

class ProposalApplierTest extends TestCase {

	use RequiresEngine;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function proposal( string $tool, array $args, array $context = [], string $status = 'waiting', string $run_status = 'done' ): array {
		return [
			'id'         => 7,
			'tool'       => $tool,
			'args'       => $args,
			'context'    => $context,
			'status'     => $status,
			'run_status' => $run_status,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * A time five days ahead, inside the 30 days a proposal waits.
	 */
	private function far(): string {
		return gmdate( 'Y-m-d\TH:i', time() + 5 * 86400 );
	}

	private function applier(): ProposalApplier {
		return new ProposalApplier( $this->createMock( RunStore::class ) );
	}

	public function test_a_plan_is_built_from_a_whitelist_of_the_arguments(): void {
		$plan = $this->applier()->plan(
			$this->proposal(
				'plan_post',
				[
					'title'       => ' <b>Hello</b> ',
					'content'     => '# Body',
					'status'      => 'publish',
					'post_type'   => 'Page',
					'meta_fields' => [ 'k' => 'v' ],
					'post_date'   => '2031-01-01 10:00:00',
					'plan_type'   => 'update',
					'post_id'     => 3,
					'base_hash'   => 'x',
				],
				[ 'scheduled_for' => '2026-12-24T09:30' ]
			)
		);

		$this->assertSame(
			[
				'title'       => 'Hello',
				'content'     => '# Body',
				'post_status' => 'future',
				'post_type'   => 'page',
				'meta_fields' => [ 'k' => 'v' ],
			],
			$plan
		);
	}

	public function test_a_plan_needs_a_title_and_content(): void {
		$this->assertNull( $this->applier()->plan( $this->proposal( 'plan_post', [ 'title' => '', 'content' => 'C' ] ) ) );
		$this->assertNull( $this->applier()->plan( $this->proposal( 'plan_post', [ 'title' => 'T', 'content' => '  ' ] ) ) );
	}

	public function test_any_other_tool_has_no_plan_and_is_not_applicable(): void {
		foreach ( [ 'submit_post_content', 'plan_update', 'generate_seo_meta' ] as $tool ) {
			$proposal = $this->proposal( $tool, [ 'post_id' => 5, 'title' => 'T', 'content' => 'C' ], [ 'scheduled_for' => '2026-12-24T09:30' ] );
			$this->assertNull( $this->applier()->plan( $proposal ), $tool );
			$this->assertSame( ProposalApplier::CODE_NOT_APPLICABLE, $this->applier()->blocker( $proposal, 1 )['code'], $tool );
		}
	}

	public function test_a_new_post_without_a_date_is_not_applicable(): void {
		$blocked = $this->applier()->blocker( $this->proposal( 'plan_post', [ 'title' => 'T', 'content' => 'C' ] ), 1 );

		$this->assertSame( ProposalApplier::CODE_NOT_APPLICABLE, $blocked['code'] );
	}

	public function test_a_proposal_that_is_not_waiting_is_blocked(): void {
		$blocked = $this->applier()->blocker( $this->proposal( 'plan_post', [], [], 'applied' ), 1 );
		$this->assertSame( ProposalApplier::CODE_NOT_WAITING, $blocked['code'] );
	}

	public function test_after_a_run_is_stopped_or_fails_what_it_had_saved_can_still_be_decided_and_later_saves_cannot(): void {
		foreach ( [ 'cancelled', 'failed' ] as $status ) {
			$saved_before                    = $this->proposal( 'plan_post', [], [], 'waiting', $status );
			$saved_before['created_at']      = '2026-12-20 10:00:00';
			$saved_before['run_finished_at'] = '2026-12-20 10:05:00';
			// No date, so the next check answers: the run no longer stands in the way.
			$this->assertSame( ProposalApplier::CODE_NOT_APPLICABLE, $this->applier()->blocker( $saved_before, 1 )['code'], $status );

			foreach ( [ '2026-12-20 10:05:00', '2026-12-20 10:06:00' ] as $saved_at ) {
				$late               = $saved_before;
				$late['created_at'] = $saved_at;
				$this->assertSame( ProposalApplier::CODE_RUN_ENDED, $this->applier()->blocker( $late, 1 )['code'], $status . ' ' . $saved_at );
			}
		}
	}

	public function test_a_proposal_whose_run_is_gone_is_blocked(): void {
		$blocked = $this->applier()->blocker( $this->proposal( 'plan_post', [ 'title' => 'T', 'content' => 'C' ], [], 'waiting', '' ), 1 );

		$this->assertSame( ProposalApplier::CODE_RUN_ENDED, $blocked['code'] );
	}

	/**
	 * Brain Monkey stand-ins for the site clock and a post type the person may publish.
	 *
	 * @param string $zone    Site time zone.
	 * @param bool   $publish Whether the person holds the publish capability.
	 */
	private function stub_clock_and_caps( string $zone = 'UTC', bool $publish = true ): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( $zone ) );
		Functions\when( '_n' )->returnArg();
		Functions\when( 'get_post_type_object' )->justReturn( (object) [ 'cap' => (object) [ 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ] ] );
		Functions\when( 'user_can' )->justReturn( $publish );
	}

	public function test_may_publish_defaults_post_type_to_post(): void {
		$this->stub_clock_and_caps();

		$this->assertTrue( ProposalApplier::may_publish( [], 1 ) );
	}

	public function test_may_publish_accepts_explicit_post_type(): void {
		$this->stub_clock_and_caps();

		$this->assertTrue( ProposalApplier::may_publish( [ 'post_type' => 'page' ], 1 ) );
	}

	public function test_may_publish_is_false_for_someone_who_cannot_publish(): void {
		$this->stub_clock_and_caps( 'UTC', false );

		$this->assertFalse( ProposalApplier::may_publish( [ 'post_type' => 'post' ], 1 ) );
	}

	public function test_may_publish_asks_about_the_named_post_type_and_refuses_an_unknown_one(): void {
		Functions\when( 'user_can' )->justReturn( true );
		Functions\expect( 'get_post_type_object' )
			->once()
			->with( 'nonsense' )
			->andReturn( null );

		$this->assertFalse( ProposalApplier::may_publish( [ 'post_type' => 'Nonsense!' ], 1 ) );
	}

	public function test_only_a_new_post_has_a_date(): void {
		$this->assertSame( '', ProposalApplier::scheduled_for( $this->proposal( 'submit_post_content', [], [ 'scheduled_for' => '2026-12-24T09:30' ] ) ) );
		$this->assertSame( '2026-12-24T09:30', ProposalApplier::scheduled_for( $this->proposal( 'plan_post', [], [ 'scheduled_for' => '2026-12-24T09:30' ] ) ) );
		$this->assertSame( '', ProposalApplier::scheduled_for( $this->proposal( 'plan_post', [] ) ) );
	}

	public function test_the_date_state_tells_a_passed_date_from_one_that_does_not_exist(): void {
		$this->require_engine();
		$this->stub_clock_and_caps( 'Europe/Luxembourg' );
		$now      = ( new \DateTimeImmutable( '2027-03-20 12:00', new \DateTimeZone( 'Europe/Luxembourg' ) ) )->getTimestamp();
		$dated    = fn( string $date ): array => $this->proposal( 'plan_post', [], [ 'scheduled_for' => $date ] );

		$this->assertSame( '', ProposalApplier::date_state( $this->proposal( 'plan_post', [] ), $now ), 'No date, nothing to say.' );
		$this->assertSame( '', ProposalApplier::date_state( $dated( '2027-03-21T09:00' ), $now ) );
		$this->assertSame( 'passed', ProposalApplier::date_state( $dated( '2027-03-19T09:00' ), $now ) );
		$this->assertSame( 'passed', ProposalApplier::date_state( $dated( '2027-03-20T12:03' ), $now ), 'Closer than the five minutes a post needs.' );
		$this->assertSame( '', ProposalApplier::date_state( $dated( '2027-03-20T12:06' ), $now ) );
		$this->assertSame( 'invalid', ProposalApplier::date_state( $dated( '2027-03-28T02:30' ), $now ), 'The hour the clocks skip does not exist.' );
	}

	public function test_a_post_can_be_moved_only_while_it_waits_and_belongs_to_a_live_run(): void {
		$this->stub_clock_and_caps();
		$dated = [ 'scheduled_for' => '2026-12-24T09:30' ];
		$cases = [
			'decided'   => [ $this->proposal( 'plan_post', [], $dated, 'applied' ), ProposalApplier::CODE_NOT_WAITING ],
			'cancelled' => [ $this->proposal( 'plan_post', [], $dated, 'waiting', 'cancelled' ), ProposalApplier::CODE_RUN_ENDED ],
			'no run'    => [ $this->proposal( 'plan_post', [], $dated, 'waiting', '' ), ProposalApplier::CODE_RUN_ENDED ],
			'no date'   => [ $this->proposal( 'plan_post', [] ), ProposalApplier::CODE_NOT_APPLICABLE ],
			'an edit'   => [ $this->proposal( 'submit_post_content', [], $dated ), ProposalApplier::CODE_NOT_APPLICABLE ],
		];
		foreach ( $cases as $label => [ $proposal, $code ] ) {
			$store = $this->createMock( RunStore::class );
			$store->method( 'proposal' )->willReturn( $proposal );
			$store->expects( $this->never() )->method( 'set_proposal_context' );
			$moved = ( new ProposalApplier( $store ) )->reschedule( 7, 1, $this->far() );
			$this->assertSame( $code, $moved['code'], $label );
		}
	}

	public function test_a_post_cannot_be_moved_by_someone_who_may_not_schedule_it_or_to_a_date_too_close(): void {
		$this->require_engine();
		$this->stub_clock_and_caps( 'UTC', false );
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30' ] ) );
		$store->expects( $this->never() )->method( 'set_proposal_context' );

		$this->assertSame( ProposalApplier::CODE_FORBIDDEN, ( new ProposalApplier( $store ) )->reschedule( 7, 1, $this->far() )['code'] );

		$this->stub_clock_and_caps();
		$this->assertSame( ProposalApplier::CODE_DATE_INVALID, ( new ProposalApplier( $store ) )->reschedule( 7, 1, gmdate( 'Y-m-d\TH:i', time() + 60 ) )['code'] );
		$this->assertSame( ProposalApplier::CODE_DATE_INVALID, ( new ProposalApplier( $store ) )->reschedule( 7, 1, 'soon' )['code'] );
	}

	public function test_moving_a_post_saves_the_new_date_and_keeps_the_rest_of_the_context(): void {
		$this->require_engine();
		$this->stub_clock_and_caps();
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30', 'note' => 'kept' ] ) );
		$store->expects( $this->once() )->method( 'set_proposal_context' )->with( 7, [ 'scheduled_for' => $this->far(), 'note' => 'kept' ] )->willReturn( true );

		$this->assertSame( [ 'scheduled_for' => $this->far() ], ( new ProposalApplier( $store ) )->reschedule( 7, 1, $this->far() . ':30' ) );
	}

	public function test_a_move_that_loses_to_a_decision_is_not_reported_as_saved(): void {
		$this->require_engine();
		$this->stub_clock_and_caps();
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30' ] ) );
		$store->method( 'set_proposal_context' )->willReturn( false );

		$this->assertSame( ProposalApplier::CODE_NOT_WAITING, ( new ProposalApplier( $store ) )->reschedule( 7, 1, $this->far() )['code'] );
	}

	public function test_a_post_cannot_be_moved_past_the_day_its_proposal_expires(): void {
		$this->require_engine();
		$this->stub_clock_and_caps();
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30' ] ) );
		$store->expects( $this->never() )->method( 'set_proposal_context' );

		$moved = ( new ProposalApplier( $store ) )->reschedule( 7, 1, gmdate( 'Y-m-d\TH:i', time() + 40 * 86400 ) );
		$this->assertSame( ProposalApplier::CODE_DATE_INVALID, $moved['code'] );
	}
}
