<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\ChatSteps;
use PHPUnit\Framework\TestCase;

/**
 * The steps of a turn: what each tool call is called, and how they are kept.
 */
class ChatStepsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		// Close to core: tags go, and line breaks and runs of spaces become one space.
		Functions\when( 'sanitize_text_field' )->alias(
			static fn( $s ) => trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_tool_has_a_general_label(): void {
		$expected = [
			'get_recent_posts'    => 'Looking through your recent posts',
			'get_post_content'    => 'Reading your post',
			'search_posts'        => 'Searching your posts',
			'get_pages'           => 'Looking through your pages',
			'get_site_info'       => 'Checking your site settings',
			'plan_post'           => 'Drafting a new post',
			'plan_update'         => 'Revising your post',
			'submit_post_content' => 'Revising your post',
			'generate_seo_meta'   => 'Writing SEO details',
			'something_new'       => 'Working on your request',
		];
		foreach ( $expected as $tool => $label ) {
			$this->assertSame( $label, ChatSteps::label( $tool ), $tool );
		}
	}

	public function test_a_subject_makes_the_label_specific(): void {
		$this->assertSame( 'Reading “Spring sale”', ChatSteps::label( 'get_post_content', 'Spring sale' ) );
		$this->assertSame( 'Searching your posts for “tea”', ChatSteps::label( 'search_posts', 'tea' ) );
		$this->assertSame( 'Drafting “Ten tips”', ChatSteps::label( 'plan_post', 'Ten tips' ) );
		$this->assertSame( 'Revising “New name”', ChatSteps::label( 'plan_update', 'New name' ) );
		$this->assertSame( 'Writing SEO details for “Launch”', ChatSteps::label( 'generate_seo_meta', 'Launch' ) );
		// Tools without a subject ignore one.
		$this->assertSame( 'Looking through your pages', ChatSteps::label( 'get_pages', 'x' ) );
	}

	/**
	 * @dataProvider subjects
	 */
	public function test_the_subject_comes_from_what_the_tool_or_model_already_gave( string $tool, array $input, array $result, string $subject ): void {
		$this->assertSame(
			[
				'tool'    => $tool,
				'ok'      => ! isset( $result['error'] ),
				'subject' => $subject,
			],
			ChatSteps::entry( $tool, $input, $result )
		);
	}

	/** @return array<string, array{0: string, 1: array, 2: array, 3: string}> */
	public static function subjects(): array {
		return [
			'read post title'          => [ 'get_post_content', [ 'post_id' => 4 ], [ 'title' => 'Spring' ], 'Spring' ],
			'failed read names none'   => [ 'get_post_content', [ 'post_id' => 4 ], [ 'error' => 'No', 'title' => 'Secret' ], '' ],
			'search words'             => [ 'search_posts', [ 'query' => 'tea' ], [], 'tea' ],
			'new post title'           => [ 'plan_post', [ 'title' => 'Ten tips' ], [ 'status' => 'pending_approval' ], 'Ten tips' ],
			'update with a new title'  => [ 'plan_update', [ 'post_id' => 4, 'new_title' => 'Better' ], [], 'Better' ],
			'update without one'       => [ 'plan_update', [ 'post_id' => 4 ], [], '' ],
			'submit with a new title'  => [ 'submit_post_content', [ 'post_id' => 4, 'new_title' => 'Sharper' ], [], 'Sharper' ],
			'seo proposal title'       => [ 'generate_seo_meta', [ 'post_id' => 4 ], [ 'post_title' => 'Launch' ], 'Launch' ],
			'failed seo names none'    => [ 'generate_seo_meta', [ 'post_id' => 4 ], [ 'error' => 'Off', 'post_title' => 'Launch' ], '' ],
			'no subject for site info' => [ 'get_site_info', [], [ 'name' => 'Site' ], '' ],
			'non-string ignored'       => [ 'search_posts', [ 'query' => [ 'x' ] ], [], '' ],
		];
	}

	public function test_a_subject_is_one_short_line_of_plain_text(): void {
		$entry = ChatSteps::entry( 'search_posts', [ 'query' => "Tom &amp; Jerry\n" . str_repeat( 'a', 200 ) ], [] );

		$this->assertStringStartsWith( 'Tom & Jerry', $entry['subject'] );
		$this->assertSame( ChatSteps::SUBJECT_MAX, mb_strlen( $entry['subject'] ) );
		$this->assertStringEndsWith( '…', $entry['subject'] );
	}

	public function test_steps_round_trip_through_meta_beside_post_actions(): void {
		$steps = [
			ChatSteps::entry( 'get_post_content', [], [ 'title' => 'Spring' ] ),
			ChatSteps::entry( 'search_posts', [ 'query' => 'tea' ], [ 'error' => 'No' ] ),
		];
		$meta  = json_encode( array_merge( [ 'post_actions' => [ [ 'action' => 'post_updated', 'post_id' => 3 ] ] ], ChatSteps::to_meta( $steps ) ) );

		$this->assertSame( $steps, ChatSteps::from_meta( $meta ) );
		$this->assertSame(
			[
				[
					'tool'  => 'get_post_content',
					'label' => 'Reading “Spring”',
					'ok'    => true,
				],
				[
					'tool'  => 'search_posts',
					'label' => 'Searching your posts for “tea”',
					'ok'    => false,
				],
			],
			ChatSteps::hydrate( ChatSteps::from_meta( $meta ) )
		);
	}

	public function test_no_steps_store_nothing(): void {
		$this->assertSame( [], ChatSteps::to_meta( [] ) );
	}

	public function test_the_cap_applies_when_stored(): void {
		$steps = array_fill( 0, 30, [ 'tool' => 'get_site_info', 'ok' => true, 'subject' => '' ] );

		$this->assertCount( ChatSteps::MAX_STEPS, ChatSteps::to_meta( $steps )[ ChatSteps::META_KEY ] );
	}

	/**
	 * @dataProvider bad_meta
	 */
	public function test_unreadable_meta_gives_no_steps( mixed $meta ): void {
		$this->assertSame( [], ChatSteps::from_meta( $meta ) );
	}

	/** @return array<string, array{0: mixed}> */
	public static function bad_meta(): array {
		return [
			'null'             => [ null ],
			'empty'            => [ '' ],
			'not json'         => [ '{oops' ],
			'only actions'     => [ '{"post_actions":[]}' ],
			'steps not a list' => [ '{"steps":"x"}' ],
			'no tool names'    => [ '{"steps":[{"ok":true},{"tool":""},{"tool":5},"x"]}' ],
		];
	}

	public function test_stored_entries_are_normalised(): void {
		$steps = ChatSteps::from_meta( '{"steps":[{"tool":"Get_Post<b>","subject":"<em>Hi</em>"}]}' );

		$this->assertSame(
			[
				[
					'tool'    => 'get_postb',
					'ok'      => false,
					'subject' => 'Hi',
				],
			],
			$steps
		);
	}
}
