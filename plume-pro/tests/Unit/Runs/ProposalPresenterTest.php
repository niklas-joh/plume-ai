<?php
/**
 * Unit tests for how a proposal is presented to the calendar and the review screen.
 *
 * @package Plume\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\ProposalPresenter;
use Plume\Pro\Tests\Helpers\RequiresEngine;

/**
 * Covers the fields the calendar reads: title, date and who may schedule it.
 *
 * @since NEXT_VERSION
 */
class ProposalPresenterTest extends TestCase {

	use RequiresEngine;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'get_post_type_object' )->justReturn( (object) [ 'cap' => (object) [ 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ] ] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A decided proposal, so no tool gate is needed to present it.
	 *
	 * @param array<string,mixed> $context Stored context.
	 * @return array<string,mixed>
	 */
	private function proposal( array $context ): array {
		return [
			'id'          => 7,
			'run_id'      => 3,
			'tool'        => 'plan_post',
			'args'        => [
				'title'     => ' <b>A title</b> ',
				'content'   => 'Body',
				'post_type' => 'post',
			],
			'summary'     => 'Add a post',
			'context'     => $context,
			'status'      => 'applied',
			'result'      => [],
			'error_code'  => '',
			'decided_by'  => 1,
			'decided_at'  => '2026-12-16 10:00:00',
			'created_at'  => '2026-12-16 09:00:00',
			'run_user_id' => 1,
			'run_skill'   => 'weekly-briefing',
			'run_status'  => 'done',
			'run_tainted' => false,
			'run_spent'   => 0,
			'run_summary' => 'Why',
		];
	}

	public function test_a_dated_proposal_carries_its_title_and_local_date(): void {
		Functions\when( 'user_can' )->justReturn( true );
		$item = ( new ProposalPresenter() )->present( $this->proposal( [ 'scheduled_for' => '2026-12-24T09:30' ] ), 1, false );

		$this->assertSame( 'A title', $item['title'] );
		$this->assertSame( '2026-12-24T09:30', $item['scheduledFor'] );
		$this->assertTrue( $item['canSchedule'] );
		$this->assertFalse( $item['datePassed'], 'Only a waiting proposal can ask for a new date.' );
	}

	public function test_a_waiting_proposal_whose_date_has_passed_asks_for_a_new_one(): void {
		$this->require_engine();
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_get_abilities' )->justReturn( [] );
		$proposal               = $this->proposal( [ 'scheduled_for' => '2020-01-01T09:30' ] );
		$proposal['status']     = 'waiting';
		$proposal['run_status'] = 'done';

		$item = ( new ProposalPresenter() )->present( $proposal, 1, false );
		$this->assertTrue( $item['datePassed'] );
	}

	public function test_a_proposal_without_a_date_has_none_and_is_never_held_back_for_scheduling(): void {
		Functions\when( 'user_can' )->justReturn( false );
		$item = ( new ProposalPresenter() )->present( $this->proposal( [] ), 1, false );

		$this->assertSame( '', $item['scheduledFor'] );
		$this->assertTrue( $item['canSchedule'] );
	}

	public function test_someone_who_may_not_publish_that_post_type_cannot_schedule_it(): void {
		Functions\when( 'user_can' )->justReturn( false );
		$item = ( new ProposalPresenter() )->present( $this->proposal( [ 'scheduled_for' => '2026-12-24T09:30' ] ), 1, false );

		$this->assertFalse( $item['canSchedule'] );
	}

	public function test_the_full_preview_names_the_date(): void {
		Functions\when( 'user_can' )->justReturn( true );
		$item = ( new ProposalPresenter() )->present( $this->proposal( [ 'scheduled_for' => '2026-12-24T09:30' ] ), 1, true );

		$this->assertSame( 'future', $item['preview']['status'] );
		$this->assertSame( '2026-12-24T09:30', $item['preview']['scheduledFor'] );
	}
}
