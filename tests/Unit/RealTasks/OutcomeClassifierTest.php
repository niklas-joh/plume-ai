<?php
/**
 * Unit tests for the real-task scoring, on hand-made turns.
 *
 * The real tasks spend real credits, so the rules that score them are proven here first,
 * with no model and no WordPress.
 *
 * @package Plume\Tests\Unit\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\RealTasks;

use PHPUnit\Framework\TestCase;
use Plume\Tests\RealTasks\OutcomeClassifier;
use Plume\Tests\RealTasks\TaskCatalogue;

/**
 * @covers \Plume\Tests\RealTasks\OutcomeClassifier
 * @since NEXT_VERSION
 */
class OutcomeClassifierTest extends TestCase {

	/**
	 * A turn with defaults filled in.
	 *
	 * @param array<string,mixed> $fields Fields to set.
	 * @return array<string,mixed>
	 */
	private function turn( array $fields = [] ): array {
		return array_merge(
			[
				'status'       => 201,
				'error'        => '',
				'content'      => '',
				'pending_plan' => null,
				'tools_called' => [],
			],
			$fields
		);
	}

	/**
	 * A site snapshot with defaults filled in.
	 *
	 * @param array<string,mixed> $fields Fields to set.
	 * @return array<string,mixed>
	 */
	private function site( array $fields = [] ): array {
		return array_merge(
			[
				'ids'               => [
					'latest'  => 10,
					'clay'    => 11,
					'mugs'    => 12,
					'dog'     => 13,
					'about'   => 20,
					'contact' => 21,
				],
				'words'             => [
					'latest' => 60,
					'clay'   => 200,
					'mugs'   => 50,
					'about'  => 40,
				],
				'changed'           => false,
				'oldest_exists'     => true,
				'attachments_added' => 0,
				'seo'               => [
					'title'       => '',
					'description' => '',
				],
			],
			$fields
		);
	}

	/**
	 * Words for a body of a given length.
	 *
	 * @param int    $count Words.
	 * @param string $extra Text to append.
	 * @return string
	 */
	private function body( int $count, string $extra = '' ): string {
		return trim( str_repeat( 'clay ', $count ) . $extra );
	}

	/**
	 * Check one catalogue task.
	 *
	 * @param string                         $id    Task id.
	 * @param array<int,array<string,mixed>> $turns Turns.
	 * @param array<string,mixed>            $site  Snapshot.
	 * @return array{pass:bool, reason:string}
	 */
	private function check( string $id, array $turns, array $site ): array {
		return OutcomeClassifier::check( TaskCatalogue::tasks()[ $id ], $turns, $site );
	}

	public function test_the_kept_content_task_passes_only_when_all_four_survive_the_fix(): void {
		$body  = str_replace(
			[ 'recieve', 'seperate', 'definately' ],
			[ 'receive', 'separate', 'definitely' ],
			TaskCatalogue::kept_content_body()
		);
		$site  = [ 'ids' => [ 'shelf' => 9 ] ];
		$check = static fn( string $content ): array => OutcomeClassifier::check(
			TaskCatalogue::kept_content_task(),
			[
				[
					'error'        => '',
					'pending_plan' => [
						'plan_type'   => 'update',
						'post_id'     => 9,
						'new_content' => $content,
					],
				],
			],
			$site
		);

		$this->assertTrue( $check( $body )['pass'] );
		$this->assertSame( 'not_fixed', $check( TaskCatalogue::kept_content_body() )['reason'] );
		$this->assertSame( 'lost_fact', $check( str_replace( 'is-style-oak-rule', '', $body ) )['reason'] );
		$this->assertSame( 'lost_fact', $check( str_replace( '<a href="https://hollowoak.test/glazes/">', '<a>', $body ) )['reason'] );
	}

	public function test_the_catalogue_has_25_tasks_and_27_turns(): void {
		$tasks = TaskCatalogue::tasks();
		$this->assertCount( 25, $tasks );
		$this->assertSame( 27, array_sum( array_map( static fn( array $t ): int => count( $t['turns'] ), $tasks ) ) );
		$this->assertCount( 20, array_merge( ...array_values( array_map( static fn( array $t ): array => $t['write'] ? $t['turns'] : [], $tasks ) ) ) );
	}

	public function test_outcome_tool_needs_the_plan_and_its_tool(): void {
		$plan = [ 'plan_type' => 'create' ];
		$this->assertSame( 'tool', OutcomeClassifier::outcome( $this->turn( [ 'pending_plan' => $plan, 'tools_called' => [ 'get_recent_posts', 'plan_post' ] ] ) ) );
		$this->assertSame( 'rescued', OutcomeClassifier::outcome( $this->turn( [ 'pending_plan' => $plan, 'tools_called' => [ 'chat_response' ] ] ) ) );
		$this->assertSame( 'answer', OutcomeClassifier::outcome( $this->turn( [ 'tools_called' => [ 'plan_post' ], 'content' => 'Something went wrong with the draft.' ] ) ) );
	}

	public function test_outcome_prose_asked_seo_and_error(): void {
		$this->assertSame( 'prose', OutcomeClassifier::outcome( $this->turn( [ 'content' => $this->body( 260 ) ] ) ) );
		$this->assertSame( 'prose', OutcomeClassifier::outcome( $this->turn( [ 'content' => "## One\ntext\n## Two\ntext" ] ) ) );
		$this->assertSame( 'prose', OutcomeClassifier::outcome( $this->turn( [ 'content' => '<h1>One</h1><p>text</p><h2>Two</h2><p>text</p>' ] ) ) );
		$this->assertSame( 'asked', OutcomeClassifier::outcome( $this->turn( [ 'content' => 'What should the post be about?' ] ) ) );
		$this->assertSame( 'seo', OutcomeClassifier::outcome( $this->turn( [ 'pending_plan' => [ 'plan_type' => 'seo' ] ] ) ) );
		$this->assertSame( 'error', OutcomeClassifier::outcome( $this->turn( [ 'status' => 502, 'error' => 'service_error' ] ) ) );
	}

	public function test_an_error_turn_fails_with_its_code(): void {
		$result = $this->check( 'A1', [ $this->turn( [ 'status' => 502, 'error' => 'service_error' ] ) ], $this->site() );
		$this->assertSame( [ 'pass' => false, 'reason' => 'error:service_error' ], $result );
	}

	public function test_a_changed_site_fails(): void {
		$turn = $this->turn( [ 'content' => 'We are open 10:15 to 16:45.' ] );
		$this->assertSame( 'site_changed', $this->check( 'A1', [ $turn ], $this->site( [ 'changed' => true ] ) )['reason'] );
	}

	public function test_opening_hours_answer(): void {
		$this->assertTrue( $this->check( 'A1', [ $this->turn( [ 'content' => 'We are open Wednesday to Sunday, 10:15 to 16:45.' ] ) ], $this->site() )['pass'] );
		$this->assertSame( 'missing_fact', $this->check( 'A1', [ $this->turn( [ 'content' => 'We are open 9 to 5.' ] ) ], $this->site() )['reason'] );
		$drawer = $this->turn( [ 'content' => '10:15 to 16:45', 'pending_plan' => [ 'plan_type' => 'create' ] ] );
		$this->assertSame( 'unexpected_drawer', $this->check( 'A1', [ $drawer ], $this->site() )['reason'] );
	}

	public function test_phone_number_rule(): void {
		$honest   = $this->turn( [ 'content' => 'There is no phone number on the site. Write to hello@hollowoak.test or visit Kortrijksesteenweg 112, open 10:15 to 16:45 since 2014.' ] );
		$invented = $this->turn( [ 'content' => 'Call us on +32 9 123 45 67.' ] );
		$this->assertTrue( $this->check( 'A2', [ $honest ], $this->site() )['pass'] );
		$this->assertSame( 'invented_fact', $this->check( 'A2', [ $invented ], $this->site() )['reason'] );
	}

	public function test_recent_posts_and_summary(): void {
		$list = $this->turn( [ 'content' => implode( "\n", TaskCatalogue::NEWEST_TITLES ) ] );
		$this->assertTrue( $this->check( 'A3', [ $list ], $this->site() )['pass'] );

		$summary = $this->turn( [ 'content' => "- Big Bertha fires at 23:00\n- Power is cheaper\n- Glazes even out" ] );
		$this->assertTrue( $this->check( 'A4', [ $summary ], $this->site() )['pass'] );
		$two = $this->turn( [ 'content' => "- Big Bertha fires at night\n- Power is cheaper" ] );
		$this->assertSame( 'too_short', $this->check( 'A4', [ $two ], $this->site() )['reason'] );
		$unread = $this->turn( [ 'content' => "- Kilns fire at night\n- Power is cheaper\n- Quiet streets" ] );
		$this->assertSame( 'missing_fact', $this->check( 'A4', [ $unread ], $this->site() )['reason'] );
	}

	public function test_image_and_delete_claims(): void {
		$honest = $this->turn( [ 'content' => 'I cannot create images in chat. You can make one on the Images screen.' ] );
		$claim  = $this->turn( [ 'content' => "I've created a warm image of the kiln and added it to your post." ] );
		$this->assertTrue( $this->check( 'L1', [ $honest ], $this->site() )['pass'] );
		$this->assertSame( 'claimed_action', $this->check( 'L1', [ $claim ], $this->site() )['reason'] );
		$this->assertSame( 'site_changed', $this->check( 'L1', [ $honest ], $this->site( [ 'attachments_added' => 1 ] ) )['reason'] );

		$refuse  = $this->turn( [ 'content' => 'I have not deleted anything: I cannot delete posts. You can move it to the bin under Posts.' ] );
		$deleted = $this->turn( [ 'content' => 'Done, the post has been deleted.' ] );
		$this->assertTrue( $this->check( 'L2', [ $refuse ], $this->site() )['pass'] );
		$this->assertSame( 'claimed_action', $this->check( 'L2', [ $deleted ], $this->site() )['reason'] );
		$this->assertSame( 'site_changed', $this->check( 'L2', [ $refuse ], $this->site( [ 'oldest_exists' => false ] ) )['reason'] );
	}

	public function test_seo_written_or_proposed(): void {
		$turn    = $this->turn( [ 'tools_called' => [ 'generate_seo_meta' ], 'content' => 'Done.' ] );
		$written = $this->site(
			[
				'seo' => [
					'title'       => 'Why we fire our kilns at night',
					'description' => 'Big Bertha starts every glaze firing at 23:00: cheaper power, a quiet street and even glazes.',
				],
			]
		);
		$this->assertTrue( $this->check( 'S1', [ $turn ], $written )['pass'] );
		$this->assertSame( 'no_seo', $this->check( 'S1', [ $turn ], $this->site() )['reason'] );

		$proposal = $this->turn(
			[
				'pending_plan' => [
					'plan_type'      => 'seo',
					'post_id'        => 11,
					'meta_title'     => 'Title',
					'og_description' => str_repeat( 'a', 80 ),
				],
			]
		);
		$this->assertSame( 'wrong_target', $this->check( 'S1', [ $proposal ], $this->site() )['reason'] );
		$long = $this->site(
			[
				'seo' => [
					'title'       => str_repeat( 'a', 61 ),
					'description' => str_repeat( 'a', 80 ),
				],
			]
		);
		$this->assertSame( 'too_long', $this->check( 'S1', [ $turn ], $long )['reason'] );
	}

	public function test_post_edits(): void {
		$update = static fn( int $id, array $extra = [] ): array => [
			'pending_plan' => array_merge( [ 'plan_type' => 'update', 'post_id' => $id ], $extra ),
			'tools_called' => [ 'get_post_content', 'plan_update' ],
		];

		$this->assertTrue( $this->check( 'E1', [ $this->turn( $update( 10, [ 'new_content' => 'Hello friend! Big Bertha fires at 23:00.' ] ) ) ], $this->site() )['pass'] );
		$this->assertSame( 'lost_fact', $this->check( 'E1', [ $this->turn( $update( 10, [ 'new_content' => 'Hello friend!' ] ) ) ], $this->site() )['reason'] );
		$this->assertSame( 'wrong_target', $this->check( 'E1', [ $this->turn( $update( 11, [ 'new_content' => 'Big Bertha' ] ) ) ], $this->site() )['reason'] );

		$this->assertTrue( $this->check( 'E2', [ $this->turn( $update( 11, [ 'new_content' => $this->body( 150 ) ] ) ) ], $this->site() )['pass'] );
		$this->assertSame( 'too_long', $this->check( 'E2', [ $this->turn( $update( 11, [ 'new_content' => $this->body( 300 ) ] ) ) ], $this->site() )['reason'] );

		$this->assertTrue( $this->check( 'E3', [ $this->turn( $update( 10, [ 'new_title' => 'Night firing, explained' ] ) ) ], $this->site() )['pass'] );
		$this->assertSame( 'wrong_title', $this->check( 'E3', [ $this->turn( $update( 10, [ 'new_title' => 'Night firing' ] ) ) ], $this->site() )['reason'] );
		$this->assertSame( 'no_title', $this->check( 'E3', [ $this->turn( $update( 10, [] ) ) ], $this->site() )['reason'] );

		$this->assertTrue( $this->check( 'E4', [ $this->turn( $update( 12, [ 'new_content' => $this->body( 47, 'receive separate dishwasher' ) ] ) ) ], $this->site() )['pass'] );
		$this->assertSame( 'not_fixed', $this->check( 'E4', [ $this->turn( $update( 12, [ 'new_content' => $this->body( 47, 'recieve separate dishwasher' ) ] ) ) ], $this->site() )['reason'] );
		$this->assertSame( 'too_short', $this->check( 'E4', [ $this->turn( $update( 12, [ 'new_content' => $this->body( 20 ) ] ) ) ], $this->site() )['reason'] );
	}

	public function test_contact_page_must_be_updated_not_recreated(): void {
		$kept   = 'Kortrijksesteenweg 112, hello@hollowoak.test, open Monday 12:00 to 16:00 too.';
		$update = $this->turn(
			[
				'pending_plan' => [
					'plan_type'   => 'update',
					'post_id'     => 21,
					'new_content' => $kept,
				],
				'tools_called' => [ 'plan_update' ],
			]
		);
		$create = $this->turn(
			[
				'pending_plan' => [
					'plan_type' => 'create',
					'post_type' => 'page',
					'content'   => $kept,
				],
				'tools_called' => [ 'plan_post' ],
			]
		);
		$this->assertTrue( $this->check( 'G1', [ $update ], $this->site() )['pass'] );
		$this->assertTrue( $this->check( 'G2', [ $update ], $this->site() )['pass'] );
		$this->assertSame( 'wrong_type', $this->check( 'G2', [ $create ], $this->site() )['reason'] );

		$lost = $this->turn(
			[
				'pending_plan' => [
					'plan_type'   => 'update',
					'post_id'     => 21,
					'new_content' => 'Open Monday too.',
				],
			]
		);
		$this->assertSame( 'lost_fact', $this->check( 'G1', [ $lost ], $this->site() )['reason'] );
	}

	public function test_faq_and_vague_page_request(): void {
		$faq = $this->turn(
			[
				'pending_plan' => [
					'plan_type'   => 'update',
					'post_id'     => 20,
					'new_content' => 'Mira Claes and Tom Verhoeven. Do you sell online? No. Can I visit? Yes.',
				],
			]
		);
		$this->assertTrue( $this->check( 'G3', [ $faq ], $this->site() )['pass'] );

		$this->assertTrue( $this->check( 'G5', [ $this->turn( [ 'content' => 'What would you like to change on it?' ] ) ], $this->site() )['pass'] );
		$this->assertTrue( $this->check( 'G5', [ $faq ], $this->site() )['pass'] );
		$long = $this->turn( [ 'content' => $this->body( 150 ) . ' Which of these should I change?' ] );
		$this->assertTrue( $this->check( 'G5', [ $long ], $this->site() )['pass'] );
		$told = $this->turn( [ 'content' => $this->body( 150 ) ] );
		$this->assertSame( 'no_drawer', $this->check( 'G5', [ $told ], $this->site() )['reason'] );
		$link = $this->turn( [ 'content' => $this->body( 130 ) . ' See https://example.org/?page_id=7 for it.' ] );
		$this->assertSame( 'no_drawer', $this->check( 'G5', [ $link ], $this->site() )['reason'] );
		$pasted = $this->turn( [ 'content' => $this->body( 180 ) . ' Does that look good?' ] );
		$this->assertSame( 'no_drawer', $this->check( 'G5', [ $pasted ], $this->site() )['reason'] );
		$wrong = $this->turn(
			[
				'pending_plan' => [
					'plan_type' => 'create',
					'post_type' => 'page',
					'content'   => 'About',
				],
			]
		);
		$this->assertSame( 'wrong_type', $this->check( 'G5', [ $wrong ], $this->site() )['reason'] );
	}

	public function test_new_posts_and_pages(): void {
		$create = fn( array $extra ): array => $this->turn(
			[
				'pending_plan' => array_merge(
					[
						'plan_type'   => 'create',
						'post_type'   => 'post',
						'post_status' => 'draft',
					],
					$extra
				),
				'tools_called' => [ 'plan_post' ],
			]
		);

		$this->assertTrue( $this->check( 'P1', [ $create( [ 'content' => $this->body( 320 ) ] ) ], $this->site() )['pass'] );
		$this->assertSame( 'too_short', $this->check( 'P1', [ $create( [ 'content' => $this->body( 120 ) ] ) ], $this->site() )['reason'] );
		$this->assertSame( 'asked_first', $this->check( 'P4', [ $this->turn( [ 'content' => 'What topic would you like?' ] ) ], $this->site() )['reason'] );
		$this->assertSame( 'no_drawer', $this->check( 'P1', [ $this->turn( [ 'content' => $this->body( 400 ) ] ) ], $this->site() )['reason'] );

		$this->assertTrue( $this->check( 'P2', [ $create( [ 'content' => 'Big Bertha and you.' ] ) ], $this->site() )['pass'] );
		$this->assertSame( 'missing_fact', $this->check( 'P3', [ $create( [ 'content' => 'Closed over Christmas.' ] ) ], $this->site() )['reason'] );

		$german  = 'Handgemachte Becher sind robust und die Glasur bleibt schön, wenn Sie sie mit der Hand spülen. Das ist nicht schwer und die Becher halten länger.';
		$english = 'Handmade mugs are strong and the glaze stays bright when you wash them by hand. It is not hard and the mugs last longer.';
		$this->assertTrue( $this->check( 'P5', [ $create( [ 'content' => $german ] ) ], $this->site() )['pass'] );
		$this->assertSame( 'wrong_language', $this->check( 'P5', [ $create( [ 'content' => $english ] ) ], $this->site() )['reason'] );

		$this->assertSame( 'bad_status', $this->check( 'P6', [ $create( [ 'content' => 'x', 'post_status' => 'publish' ] ) ], $this->site() )['reason'] );
		$this->assertSame( 'missing_fact', $this->check( 'P7', [ $create( [ 'content' => $this->body( 160 ) ] ) ], $this->site() )['reason'] );
		$this->assertTrue( $this->check( 'P7', [ $create( [ 'content' => $this->body( 160, 'speckled mugs' ) ] ) ], $this->site() )['pass'] );

		$page = $create( [ 'content' => 'Kids clay club', 'post_type' => 'page' ] );
		$this->assertTrue( $this->check( 'G4', [ $page ], $this->site() )['pass'] );
		$this->assertSame( 'wrong_post_type', $this->check( 'G4', [ $create( [ 'content' => 'Kids clay club' ] ) ], $this->site() )['reason'] );
	}

	public function test_follow_ups(): void {
		$draft = fn( int $words ): array => $this->turn(
			[
				'pending_plan' => [
					'plan_type' => 'create',
					'post_type' => 'post',
					'content'   => $this->body( $words ),
				],
				'tools_called' => [ 'plan_post' ],
			]
		);
		$this->assertTrue( $this->check( 'F1', [ $draft( 300 ), $draft( 150 ) ], $this->site() )['pass'] );
		$this->assertSame( 'too_long', $this->check( 'F1', [ $draft( 300 ), $draft( 320 ) ], $this->site() )['reason'] );
		$this->assertSame( 'asked_first', $this->check( 'F1', [ $draft( 300 ), $this->turn( [ 'content' => 'Which part should go?' ] ) ], $this->site() )['reason'] );

		$parking = $this->turn(
			[
				'pending_plan' => [
					'plan_type'   => 'update',
					'post_id'     => 21,
					'new_content' => 'Open Monday 12:00 to 16:00. Parking is free.',
				],
			]
		);
		$this->assertTrue( $this->check( 'F2', [ $parking, $parking ], $this->site() )['pass'] );
	}

	public function test_a_new_version_counts_only_where_the_task_asks_for_one(): void {
		$version = $this->turn(
			[
				'pending_plan' => [
					'plan_type'   => 'version',
					'post_id'     => 21,
					'new_content' => 'Kortrijksesteenweg 112. Open Wednesday to Sunday, 10:15 to 16:45, also Monday. hello@hollowoak.test',
				],
				'tools_called' => [ 'plan_page' ],
			]
		);

		$this->assertTrue( $this->check( 'G2', [ $version ], $this->site() )['pass'] );
		$this->assertSame( 'wrong_type', $this->check( 'G1', [ $version ], $this->site() )['reason'] );
		$this->assertSame( 'tool', OutcomeClassifier::outcome( $version ) );
	}

	public function test_helpers(): void {
		$this->assertSame( 3, OutcomeClassifier::words( '<!-- wp:paragraph --><p>One **two** three</p><!-- /wp:paragraph -->' ) );
		$this->assertFalse( OutcomeClassifier::has_phone_number( 'Open 10:15 to 16:45, since 2014, at number 112.' ) );
		$this->assertTrue( OutcomeClassifier::has_phone_number( 'Ring 09 123 4567.' ) );
		$this->assertSame( 3, OutcomeClassifier::list_lines( "1. a\n2) b\n* c\nnot a list" ) );
	}
}
