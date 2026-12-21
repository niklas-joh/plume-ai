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
				'text'               => 'Hello.',
				'intent'             => '',
				'tools_called'       => [],
				'offered_tool_names' => [ 'plan_post', 'plan_update', 'get_post_content' ],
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
		$result = $this->decide( [ 'status' => TurnResult::STOPPED, 'text' => 'Partial' ] );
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
		$none = $this->facts( [ 'offered_tool_names' => [ 'get_post_content' ] ] );
		$this->assertFalse( $none['create_offered'] );
		$this->assertFalse( $none['update_offered'] );
		$this->assertFalse( $this->facts( [ 'offered_tool_names' => [ 'plan_post' ] ] )['update_offered'] );
	}

	public function test_facts_passes_status_text_intent_and_hint_through_unchanged(): void {
		$facts = $this->facts( [ 'status' => TurnResult::STEP_LIMIT, 'text' => 'T', 'intent' => 'create', 'post_type_hint' => 'page', 'live_pending_plan' => true ] );
		$this->assertSame( 'step_limit', $facts['status'] );
		$this->assertSame( 'T', $facts['text'] );
		$this->assertSame( 'create', $facts['intent'] );
		$this->assertSame( 'page', $facts['post_type_hint'] );
		$this->assertTrue( $facts['live_pending_plan'] );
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

	/**
	 * The intent as the controller computes it for a message with no post attached.
	 */
	private function intent_for( string $message ): string {
		$intent = PlanGuard::intent( $message, 0 );
		return '' === $intent ? PlanGuard::intent_other_language( $message ) : $intent;
	}

	public function test_measured_topic_ideas_for_the_first_prompt_are_not_staged_as_a_post(): void {
		$prompt = 'Help me write a new blog post. What topic should we start with?';
		foreach ( [ 'measured-create-topic-ideas', 'measured-create-clarifying-questions', 'measured-loose-list' ] as $name ) {
			$result = $this->decide( [ 'intent' => $this->intent_for( $prompt ), 'text' => $this->fixture( $name ) ] );
			$this->assertNotSame( 'stage_prose', $result['action'], $name );
		}
	}

	public function test_measured_topic_ideas_in_german_and_swedish_are_not_staged_even_with_a_create_intent(): void {
		// The strongest case: the request was recognised, so only the shape of the reply can stop a draft.
		foreach ( [ 'measured-create-topic-ideas-de', 'measured-create-topic-ideas-sv' ] as $name ) {
			$result = $this->decide( [ 'intent' => 'create', 'text' => $this->fixture( $name ) ] );
			$this->assertNotSame( 'stage_prose', $result['action'], $name );
		}
	}

	public function test_a_german_post_written_as_chat_text_is_staged(): void {
		$intent = $this->intent_for( 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.' );
		$this->assertSame( 'create', $intent );
		$result = $this->decide( [ 'intent' => $intent, 'text' => $this->fixture( 'measured-post-de-short' ) ] );
		$this->assertSame( 'stage_prose', $result['action'] );
	}

	public function test_an_explanation_and_a_review_are_shaped_like_posts_but_the_intent_keeps_them_out(): void {
		$explain = $this->decide( [ 'intent' => $this->intent_for( 'Erkläre mir, wie Caching funktioniert' ), 'text' => $this->fixture( 'measured-explanation-de' ) ] );
		$this->assertSame( 'none', $explain['action'] );
		$review = $this->decide( [ 'intent' => $this->intent_for( 'Review post ID 22 and suggest readability improvements' ), 'text' => $this->fixture( 'measured-update-review-analysis' ) ] );
		// An update request only ever gets the offer line and is never staged.
		$this->assertSame( 'offer_update', $review['action'] );
	}

	public function test_a_german_create_request_switches_on_the_weaker_claim_rewrite(): void {
		$intent = $this->intent_for( 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.' );
		$text   = 'Ich habe etwas vorbereitet. It is awaiting your review.';
		$this->assertNotSame( 'none', $this->decide( [ 'intent' => $intent, 'text' => $text ] )['action'] );
		$this->assertSame( 'none', $this->decide( [ 'intent' => '', 'text' => $text ] )['action'] );
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function rule_flip_provider(): array {
		return [
			'no intent'             => [ [ 'intent' => '' ] ],
			'plan tool called'      => [ [ 'tools_called' => [ 'plan_post' ] ] ],
			'plan staged'           => [ [ 'has_pending_plan' => true ] ],
			'live pending plan'     => [ [ 'live_pending_plan' => true ] ],
			'tool not offered'      => [ [ 'offered_tool_names' => [ 'get_post_content' ] ] ],
			'not article shaped'    => [ [ 'text' => 'A short answer.' ] ],
			'status not complete'   => [ [ 'status' => TurnResult::STEP_LIMIT ] ],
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
		$this->assertSame( 'none', $this->decide( [ 'text' => "I've submitted the plan for your review.", 'offered_tool_names' => [ 'get_post_content' ] ] )['action'] );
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

	public function test_precedence_1c_beats_1b(): void {
		$text = $this->fixture( 'prose-create-article' ) . "\n\nI've submitted the plan for your review.";
		$this->assertSame( 'stage_prose', $this->decide( [ 'intent' => 'create', 'text' => $text ] )['action'] );
		$this->assertSame( 'rewrite_claim', $this->decide( [ 'intent' => '', 'text' => $text ] )['action'] );
	}
}
