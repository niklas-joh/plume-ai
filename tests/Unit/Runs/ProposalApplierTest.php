<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Runs\ProposalApplier;
use Plume\Runs\RunStore;

class ProposalApplierTest extends TestCase {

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

	public function test_a_create_plan_is_built_from_a_whitelist_and_never_carries_a_date(): void {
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
				]
			)
		);

		$this->assertSame(
			[
				'plan_type'   => 'create',
				'title'       => 'Hello',
				'content'     => '# Body',
				'post_status' => 'publish',
				'post_type'   => 'page',
				'meta_fields' => [ 'k' => 'v' ],
			],
			$plan
		);
	}

	public function test_meta_fields_sent_as_key_and_value_pairs_become_the_stored_map(): void {
		$plan = $this->applier()->plan(
			$this->proposal(
				'plan_post',
				[
					'title'       => 'Hello',
					'content'     => '# Body',
					'meta_fields' => [
						[ 'key' => '_price', 'value' => '9.99' ],
						[ 'key' => 'sku', 'value' => 'ABC' ],
					],
				]
			)
		);

		$this->assertSame( [ '_price' => '9.99', 'sku' => 'ABC' ], $plan['meta_fields'] );
	}

	public function test_a_status_outside_the_allowed_three_becomes_a_draft(): void {
		foreach ( [ 'future', 'private', 'trash', '' ] as $status ) {
			$plan = $this->applier()->plan( $this->proposal( 'plan_post', [ 'title' => 'T', 'content' => 'C', 'status' => $status ] ) );
			$this->assertSame( 'draft', $plan['post_status'], $status );
		}
	}

	public function test_a_create_plan_needs_a_title_and_content(): void {
		$this->assertNull( $this->applier()->plan( $this->proposal( 'plan_post', [ 'title' => '', 'content' => 'C' ] ) ) );
		$this->assertNull( $this->applier()->plan( $this->proposal( 'plan_post', [ 'title' => 'T', 'content' => '  ' ] ) ) );
	}

	public function test_an_update_plan_maps_content_to_new_content_and_takes_the_hash_from_the_context_only(): void {
		$plan = $this->applier()->plan(
			$this->proposal(
				'submit_post_content',
				[ 'post_id' => 5, 'content' => 'New', 'base_hash' => 'from-the-model', 'title' => 'Ignored', 'status' => 'publish' ],
				[ 'post_id' => 5, 'base_hash' => 'from-the-server' ]
			)
		);

		$this->assertSame(
			[
				'plan_type'   => 'update',
				'post_id'     => 5,
				'new_content' => 'New',
				'base_hash'   => 'from-the-server',
			],
			$plan
		);
	}

	public function test_an_update_with_no_stored_hash_or_a_different_post_has_no_plan(): void {
		$this->assertNull( $this->applier()->plan( $this->proposal( 'submit_post_content', [ 'post_id' => 5, 'content' => 'New' ], [ 'post_id' => 5 ] ) ) );
		$this->assertNull( $this->applier()->plan( $this->proposal( 'submit_post_content', [ 'post_id' => 5, 'content' => 'New' ], [ 'post_id' => 6, 'base_hash' => 'h' ] ) ) );
		$this->assertNull( $this->applier()->plan( $this->proposal( 'submit_post_content', [ 'post_id' => 5, 'content' => ' ' ], [ 'post_id' => 5, 'base_hash' => 'h' ] ) ) );
	}

	public function test_any_other_tool_has_no_plan(): void {
		$this->assertNull( $this->applier()->plan( $this->proposal( 'plan_update', [ 'post_id' => 5, 'changes' => 'x' ] ) ) );
		$this->assertNull( $this->applier()->plan( $this->proposal( 'generate_seo_meta', [ 'post_id' => 5 ] ) ) );
	}

	public function test_a_proposal_that_is_not_waiting_is_blocked(): void {
		$blocked = $this->applier()->blocker( $this->proposal( 'plan_post', [], [], 'applied' ), 1 );
		$this->assertSame( ProposalApplier::CODE_NOT_WAITING, $blocked['code'] );
	}

	public function test_the_proposal_of_a_cancelled_or_failed_run_is_blocked(): void {
		foreach ( [ 'cancelled', 'failed', '' ] as $status ) {
			$blocked = $this->applier()->blocker( $this->proposal( 'plan_post', [ 'title' => 'T', 'content' => 'C' ], [], 'waiting', $status ), 1 );
			$this->assertSame( ProposalApplier::CODE_RUN_ENDED, $blocked['code'], $status );
		}
	}

	public function test_an_unsupported_tool_is_blocked_as_not_applicable(): void {
		$blocked = $this->applier()->blocker( $this->proposal( 'plan_update', [ 'post_id' => 1 ] ), 1 );
		$this->assertSame( ProposalApplier::CODE_NOT_APPLICABLE, $blocked['code'] );
	}

	public function test_only_a_hash_the_step_supplied_counts_as_verified(): void {
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 5, 'post_title' => 'T', 'post_content' => 'C' ] );

		$given = ProposalApplier::context_for( 'submit_post_content', [ 'post_id' => 5 ], [ 'base_hash' => 'seen' ] );
		$this->assertSame( [ 'post_id' => 5, 'base_hash' => 'seen', 'unverified_base' => false ], $given );

		$own = ProposalApplier::context_for( 'submit_post_content', [ 'post_id' => 5 ] );
		$this->assertSame( md5( "T\0C" ), $own['base_hash'] );
		$this->assertTrue( $own['unverified_base'] );

		$this->assertSame( [], ProposalApplier::context_for( 'plan_post', [ 'title' => 'x' ], [ 'base_hash' => 'seen' ] ) );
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

	public function test_a_stored_date_makes_a_scheduled_plan_and_the_arguments_cannot_change_it(): void {
		$plan = $this->applier()->plan(
			$this->proposal(
				'plan_post',
				[
					'title'     => 'Title',
					'content'   => 'Body',
					'status'    => 'draft',
					'post_date' => '2031-01-01 10:00:00',
				],
				[ 'scheduled_for' => '2026-12-24T09:30' ]
			)
		);

		$this->assertSame( 'future', $plan['post_status'], 'A date makes it a scheduled post whatever status was asked for.' );
		$this->assertSame( '2026-12-24T09:30', $plan['post_date'], 'The date is the stored one, never the one in the arguments.' );
	}

	public function test_only_a_new_post_has_a_date(): void {
		$this->assertSame( '', ProposalApplier::scheduled_for( $this->proposal( 'submit_post_content', [], [ 'scheduled_for' => '2026-12-24T09:30' ] ) ) );
		$this->assertSame( '2026-12-24T09:30', ProposalApplier::scheduled_for( $this->proposal( 'plan_post', [], [ 'scheduled_for' => '2026-12-24T09:30' ] ) ) );
		$this->assertSame( '', ProposalApplier::scheduled_for( $this->proposal( 'plan_post', [] ) ) );
	}

	public function test_a_step_can_give_a_new_post_a_date_and_the_seconds_are_dropped(): void {
		$this->stub_clock_and_caps();

		$this->assertSame( [ 'scheduled_for' => '2026-12-24T09:30' ], ProposalApplier::context_for( 'plan_post', [ 'title' => 'x' ], [ 'scheduled_for' => '2026-12-24T09:30:45' ] ) );
		$this->assertSame( [], ProposalApplier::context_for( 'plan_post', [ 'title' => 'x' ], [ 'scheduled_for' => 'next week' ] ) );
		$this->assertSame( [], ProposalApplier::context_for( 'plan_post', [ 'title' => 'x' ], [ 'scheduled_for' => '2026-02-31T09:30' ] ) );
		$this->assertSame( [], ProposalApplier::context_for( 'plan_post', [ 'title' => 'x' ], [ 'scheduled_for' => [ 'x' ] ] ) );
	}

	public function test_an_edit_never_keeps_a_date(): void {
		$this->stub_clock_and_caps();
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 5, 'post_title' => 'T', 'post_content' => 'C' ] );

		$context = ProposalApplier::context_for( 'submit_post_content', [ 'post_id' => 5 ], [ 'scheduled_for' => '2026-12-24T09:30' ] );
		$this->assertArrayNotHasKey( 'scheduled_for', $context );
	}

	public function test_the_date_state_tells_a_passed_date_from_one_that_does_not_exist(): void {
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
		$this->stub_clock_and_caps();
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30', 'note' => 'kept' ] ) );
		$store->expects( $this->once() )->method( 'set_proposal_context' )->with( 7, [ 'scheduled_for' => $this->far(), 'note' => 'kept' ] )->willReturn( true );

		$this->assertSame( [ 'scheduled_for' => $this->far() ], ( new ProposalApplier( $store ) )->reschedule( 7, 1, $this->far() . ':30' ) );
	}

	public function test_a_move_that_loses_to_a_decision_is_not_reported_as_saved(): void {
		$this->stub_clock_and_caps();
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30' ] ) );
		$store->method( 'set_proposal_context' )->willReturn( false );

		$this->assertSame( ProposalApplier::CODE_NOT_WAITING, ( new ProposalApplier( $store ) )->reschedule( 7, 1, $this->far() )['code'] );
	}

	public function test_a_post_cannot_be_moved_past_the_day_its_proposal_expires(): void {
		$this->stub_clock_and_caps();
		$store = $this->createMock( RunStore::class );
		$store->method( 'proposal' )->willReturn( $this->proposal( 'plan_post', [ 'post_type' => 'post' ], [ 'scheduled_for' => '2026-12-24T09:30' ] ) );
		$store->expects( $this->never() )->method( 'set_proposal_context' );

		$moved = ( new ProposalApplier( $store ) )->reschedule( 7, 1, gmdate( 'Y-m-d\TH:i', time() + 40 * 86400 ) );
		$this->assertSame( ProposalApplier::CODE_DATE_INVALID, $moved['code'] );
	}
}
