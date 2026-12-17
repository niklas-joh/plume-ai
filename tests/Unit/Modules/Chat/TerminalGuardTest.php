<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\PlanGuard;
use Plume\Modules\Chat\TerminalGuard;
use Plume\Modules\Chat\TurnResult;
use PHPUnit\Framework\TestCase;

/**
 * The decision table of the terminal state guard, one test per row.
 */
class TerminalGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function fixture( string $name ): string {
		return trim( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/chat-terminal-guard/' . $name . '.txt' ) );
	}

	/**
	 * Facts for a completed turn that ended in bare text, with every plan tool on offer.
	 *
	 * @param array<string, mixed> $over Named values from facts()'s signature to change.
	 * @return array<string, mixed>
	 */
	private function facts( array $over = [] ): array {
		$args = array_merge(
			[
				'status'             => TurnResult::COMPLETE,
				'draft_staged'       => false,
				'text'               => 'Hello.',
				'intent'             => '',
				'tools_called'       => [],
				'offered_tool_names' => [ 'plan_post', 'plan_update', 'chat_response' ],
				'has_pending_plan'   => false,
				'applied_plan'       => false,
				'live_pending_plan'  => false,
				'post_type_hint'     => 'post',
			],
			$over
		);
		return TerminalGuard::facts( ...array_values( $args ) );
	}

	private function decide( array $over = [] ): array {
		return TerminalGuard::decide( $this->facts( $over ) );
	}

	public function test_stopped_status_is_never_touched(): void {
		$result = $this->decide( [ 'status' => TurnResult::STOPPED, 'draft_staged' => true, 'text' => 'Partial' ] );
		$this->assertSame( [ 'action' => 'none', 'text' => 'Partial' ], $result );
	}

	public function test_facts_plan_tool_called_is_true_for_each_of_the_three_plan_tools(): void {
		foreach ( [ 'plan_post', 'plan_update', 'submit_post_content' ] as $tool ) {
			$this->assertTrue( $this->facts( [ 'tools_called' => [ 'get_post_content', $tool ] ] )['plan_tool_called'], $tool );
		}
		$this->assertFalse( $this->facts( [ 'tools_called' => [ 'get_post_content' ] ] )['plan_tool_called'] );
	}

	public function test_facts_plan_staged_is_true_for_a_pending_plan_or_an_applied_one_and_false_otherwise(): void {
		$this->assertTrue( $this->facts( [ 'has_pending_plan' => true ] )['plan_staged'] );
		$this->assertTrue( $this->facts( [ 'applied_plan' => true ] )['plan_staged'] );
		$this->assertFalse( $this->facts()['plan_staged'] );
	}

	public function test_facts_offered_flags_follow_the_tool_names(): void {
		$both = $this->facts();
		$this->assertTrue( $both['create_offered'] );
		$this->assertTrue( $both['update_offered'] );
		$none = $this->facts( [ 'offered_tool_names' => [ 'chat_response' ] ] );
		$this->assertFalse( $none['create_offered'] );
		$this->assertFalse( $none['update_offered'] );
		$this->assertFalse( $this->facts( [ 'offered_tool_names' => [ 'plan_post' ] ] )['update_offered'] );
	}

	public function test_facts_passes_status_text_intent_and_hint_through_unchanged(): void {
		$facts = $this->facts( [ 'status' => TurnResult::STEP_LIMIT, 'text' => 'T', 'intent' => 'create', 'post_type_hint' => 'page', 'live_pending_plan' => true, 'draft_staged' => true ] );
		$this->assertSame( 'step_limit', $facts['status'] );
		$this->assertSame( 'T', $facts['text'] );
		$this->assertSame( 'create', $facts['intent'] );
		$this->assertSame( 'page', $facts['post_type_hint'] );
		$this->assertTrue( $facts['live_pending_plan'] );
		$this->assertTrue( $facts['draft_staged'] );
	}

	public function test_1a_complete_replaces_text_with_the_notice(): void {
		$result = $this->decide( [ 'draft_staged' => true, 'text' => 'Here is my analysis.' ] );
		$this->assertSame( 'discard_draft', $result['action'] );
		$this->assertSame( PlanGuard::staged_unfinished_notice(), $result['text'] );
	}

	public function test_1a_step_limit_replaces_the_step_limit_sentence(): void {
		$result = $this->decide( [ 'status' => TurnResult::STEP_LIMIT, 'draft_staged' => true, 'text' => 'The assistant reached the maximum number of steps.' ] );
		$this->assertSame( 'discard_draft', $result['action'] );
		$this->assertSame( PlanGuard::staged_unfinished_notice(), $result['text'] );
	}

	public function test_1a_credit_limit_keeps_the_credit_sentence_and_appends_the_notice(): void {
		$result = $this->decide( [ 'status' => TurnResult::CREDIT_LIMIT, 'draft_staged' => true, 'text' => 'Usage limit reached.' ] );
		$this->assertSame( 'discard_draft', $result['action'] );
		$this->assertSame( "Usage limit reached.\n\n" . PlanGuard::staged_unfinished_notice(), $result['text'] );
	}

	public function test_1c_create_stages_and_keeps_the_text_with_the_create_line(): void {
		$article = $this->fixture( 'prose-create-article' );
		$result  = $this->decide( [ 'intent' => 'create', 'text' => $article ] );
		$this->assertSame( 'stage_prose', $result['action'] );
		$this->assertSame( $article . "\n\n" . PlanGuard::prose_staged_line(), $result['text'] );
	}

	public function test_1c_update_does_not_stage_and_appends_the_offer_line(): void {
		$article = $this->fixture( 'prose-create-article' );
		$result  = $this->decide( [ 'intent' => 'update', 'text' => $article ] );
		$this->assertSame( 'offer_update', $result['action'] );
		$this->assertSame( $article . "\n\n" . PlanGuard::offer_update_line(), $result['text'] );
	}

	public function test_1c_update_strips_a_claim_sentence_before_the_offer_line(): void {
		$article = $this->fixture( 'prose-create-article' );
		$result  = $this->decide( [ 'intent' => 'update', 'text' => $article . "\n\nI've submitted the plan for your review." ] );
		$this->assertSame( 'offer_update', $result['action'] );
		$this->assertSame( $article . "\n\n" . PlanGuard::offer_update_line(), $result['text'] );
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function rule_flip_provider(): array {
		return [
			'no intent'             => [ [ 'intent' => '' ] ],
			'plan tool called'      => [ [ 'tools_called' => [ 'plan_post' ] ] ],
			'plan staged'           => [ [ 'has_pending_plan' => true ] ],
			'live pending plan'     => [ [ 'live_pending_plan' => true ] ],
			'tool not offered'      => [ [ 'offered_tool_names' => [ 'chat_response' ] ] ],
			'not article shaped'    => [ [ 'text' => 'A short answer.' ] ],
			'status not complete'   => [ [ 'status' => TurnResult::STEP_LIMIT ] ],
			'draft staged'          => [ [ 'draft_staged' => true ] ],
		];
	}

	/**
	 * @dataProvider rule_flip_provider
	 * @param array<string, mixed> $flip One change to the facts of a case that would otherwise stage.
	 */
	public function test_1c_requires_every_rule( array $flip ): void {
		$base = [ 'intent' => 'create', 'text' => $this->fixture( 'prose-create-article' ) ];
		$this->assertSame( 'stage_prose', $this->decide( $base )['action'], 'The base case stages.' );
		$this->assertNotSame( 'stage_prose', $this->decide( array_merge( $base, $flip ) )['action'] );
	}

	public function test_1c_a_200_word_conversational_answer_is_none_even_with_a_create_intent(): void {
		$text   = $this->fixture( 'prose-conversational-200' );
		$result = $this->decide( [ 'intent' => 'create', 'text' => $text ] );
		$this->assertSame( [ 'action' => 'none', 'text' => $text ], $result );
	}

	public function test_1b_rewrites_a_claim_with_nothing_staged(): void {
		$result = $this->decide( [ 'intent' => 'update', 'text' => "I've submitted the plan for your review." ] );
		$this->assertSame( 'rewrite_claim', $result['action'] );
		$this->assertSame( PlanGuard::failure_notice(), $result['text'] );
	}

	public function test_1b_never_fires_with_a_live_pending_plan(): void {
		$this->assertSame( 'none', $this->decide( [ 'text' => "I've submitted the plan for your review.", 'live_pending_plan' => true ] )['action'] );
	}

	public function test_1b_never_fires_when_a_plan_tool_was_called(): void {
		$this->assertSame( 'none', $this->decide( [ 'text' => "I've submitted the plan for your review.", 'tools_called' => [ 'plan_update' ] ] )['action'] );
	}

	public function test_1b_never_fires_when_no_plan_tool_is_offered(): void {
		$this->assertSame( 'none', $this->decide( [ 'text' => "I've submitted the plan for your review.", 'offered_tool_names' => [ 'chat_response' ] ] )['action'] );
	}

	public function test_1b_tier_two_needs_intent(): void {
		$text = $this->fixture( 'text-offer-update' );
		$this->assertSame( 'none', $this->decide( [ 'text' => $text, 'intent' => '' ] )['action'] );
		$this->assertSame( 'rewrite_claim', $this->decide( [ 'text' => $text, 'intent' => 'update' ] )['action'] );
	}

	public function test_1b_long_answer_is_kept_with_the_notice_appended(): void {
		$answer = 'The introduction is clear and the second section could be shorter.';
		$result = $this->decide( [ 'text' => $answer . " I've submitted the plan for your review." ] );
		$this->assertSame( 'rewrite_claim', $result['action'] );
		$this->assertSame( $answer . "\n\n" . PlanGuard::failure_notice(), $result['text'] );
	}

	public function test_1b_never_runs_on_step_limit_or_credit_limit_text(): void {
		foreach ( [ TurnResult::STEP_LIMIT, TurnResult::CREDIT_LIMIT ] as $status ) {
			$result = $this->decide( [ 'status' => $status, 'text' => "I've submitted the plan for your review." ] );
			$this->assertSame( 'none', $result['action'], $status );
		}
	}

	public function test_precedence_1a_beats_1c_beats_1b(): void {
		$text = $this->fixture( 'prose-create-article' ) . "\n\nI've submitted the plan for your review.";
		$this->assertSame( 'discard_draft', $this->decide( [ 'draft_staged' => true, 'intent' => 'create', 'text' => $text ] )['action'] );
		$this->assertSame( 'stage_prose', $this->decide( [ 'intent' => 'create', 'text' => $text ] )['action'] );
		$this->assertSame( 'rewrite_claim', $this->decide( [ 'intent' => '', 'text' => $text ] )['action'] );
	}
}
