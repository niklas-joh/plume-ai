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
		];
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
}
