<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\PlanGuard;
use PHPUnit\Framework\TestCase;

/**
 * The request classifier and the claim guard behind the terminal state guard.
 */
class PlanGuardTest extends TestCase {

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

	/** @return array<string, array{0: string, 1: int, 2: string}> */
	public static function intent_provider(): array {
		return [
			'step 1 with a context post'  => [ 'Make a plan with two steps: rename the post ... and create a second draft post ...', 224, 'update' ],
			'step 1 without a context'    => [ 'Make a plan with two steps: rename the post ... and create a second draft post ...', 0, 'create' ],
			'step 2'                      => [ 'Skip the second post. Just revise the existing post ... Propose it as an update for me to review.', 224, 'update' ],
			'step 3'                      => [ 'Yes, go ahead: call your update-plan tool now for post ID 224', 224, 'update' ],
			'step 4'                      => [ 'Improve the wording of post ID 224.', 224, 'update' ],
			'review chip with a post'     => [ 'Review this content and suggest readability improvements.', 224, 'update' ],
			'review chip without a post'  => [ 'Review this content and suggest readability improvements.', 0, '' ],
			'new post chip'               => [ 'Help me write a new blog post. What topic should we start with?', 0, 'create' ],
			'write a post'                => [ 'Write a post', 0, 'create' ],
			'make this post better'       => [ 'Make this post better', 0, 'update' ],
		];
	}

	/** @dataProvider intent_provider */
	public function test_intent_table( string $message, int $context_post_id, string $expected ): void {
		$this->assertSame( $expected, PlanGuard::intent( $message, $context_post_id ) );
	}

	public function test_documented_false_negatives_are_empty(): void {
		$false_negatives = [
			'Yes, go ahead',
			'Do it',
			'Make me a post',
			'Turn this into a post',
			'Could this intro be tighter?',
			'Write a post about images',
		];
		foreach ( $false_negatives as $message ) {
			$this->assertSame( '', PlanGuard::intent( $message, 0 ), $message );
		}
	}

	public function test_exclusions_return_empty(): void {
		$messages = [
			'Is the introduction of this post good enough to publish?',
			'Improve the SEO of this post',
			'Update the featured image of this post',
			'Rewrite the alt text of this post',
			'Summarise this post for me',
			'Tell me if the conclusion is correct',
			'Can you explain how to fix a leaking tap in this post?',
		];
		foreach ( $messages as $message ) {
			$this->assertSame( '', PlanGuard::intent( $message, 5 ), $message );
		}
	}

	public function test_negation_returns_empty(): void {
		$this->assertSame( '', PlanGuard::intent( "Don't rewrite the post, just tell me what you think", 5 ) );
		$this->assertSame( '', PlanGuard::intent( "Don't rewrite the post, I like it", 5 ) );
		$this->assertSame( '', PlanGuard::intent( "Don't make this post better", 5 ) );
	}

	public function test_context_post_alone_is_not_a_request(): void {
		$this->assertSame( '', PlanGuard::intent( 'Thanks, that looks good', 5 ) );
	}

	public function test_only_the_first_300_characters_are_scanned(): void {
		$late_verb = str_repeat( 'x', 350 ) . ' rewrite the post';
		$this->assertSame( '', PlanGuard::intent( $late_verb, 5 ) );

		$pasted = 'Thanks. ' . str_repeat( 'The quick brown fox jumps over the lazy dog. ', 40 );
		$this->assertSame( '', PlanGuard::intent( $pasted . ' and then improve it', 5 ) );
	}

	public function test_both_match_prefers_update_when_post_known(): void {
		$message = 'Rewrite the post and then write a new post about herons';
		$this->assertSame( 'update', PlanGuard::intent( $message, 9 ) );
		$this->assertSame( 'create', PlanGuard::intent( $message, 0 ) );
	}

	public function test_post_type_hint(): void {
		$this->assertSame( 'page', PlanGuard::post_type_hint( 'write a new page about our team' ) );
		$this->assertSame( 'post', PlanGuard::post_type_hint( 'write a post' ) );
		$this->assertSame( 'post', PlanGuard::post_type_hint( '' ) );
	}

	/** @return array<string, array{0: string}> */
	public static function tier_one_provider(): array {
		return [
			'awaiting in the panel'      => [ 'Your changes are awaiting your approval in the review panel.' ],
			'panel then waiting'         => [ 'The review drawer has your plan waiting.' ],
			'now open'                   => [ 'The review panel is now open with your update.' ],
			'has been submitted'         => [ 'The update plan has been submitted.' ],
			'changes have been staged'   => [ 'Your changes have been staged for approval.' ],
			"I've submitted"             => [ "I've submitted the plan for you." ],
			'I have just staged'         => [ 'I have just staged the changes.' ],
			'submitted for your review'  => [ "I've submitted the plan for your review." ],
		];
	}

	/** @dataProvider tier_one_provider */
	public function test_claims_staged_positives( string $text ): void {
		$this->assertTrue( PlanGuard::claims_staged( $text, false ), $text );
		$this->assertTrue( PlanGuard::claims_staged( $text, true ), $text );
	}

	public function test_claims_staged_fixtures(): void {
		foreach ( [ 'text-claims-staged', 'text-update-plan-in-prose', 'text-review-panel-claim', 'chat-response-claims-staged' ] as $name ) {
			$this->assertTrue( PlanGuard::claims_staged( $this->fixture( $name ), false ), $name );
		}
	}

	public function test_claims_staged_tier_two_needs_intent(): void {
		$text = $this->fixture( 'text-offer-update' );
		$this->assertTrue( PlanGuard::claims_staged( $text, true ) );
		$this->assertFalse( PlanGuard::claims_staged( $text, false ) );
	}

	public function test_claims_staged_negatives_are_untouched(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$name = sprintf( 'negative-%02d', $i );
			$this->assertFalse( PlanGuard::claims_staged( $this->fixture( $name ), true ), $name );
		}
		$this->assertFalse( PlanGuard::claims_staged( $this->fixture( 'text-clarifying-question' ), true ) );
		$this->assertFalse( PlanGuard::claims_staged( $this->fixture( 'text-topic-question' ), true ) );
	}

	public function test_a_lead_in_after_the_claim_still_matches(): void {
		$this->assertTrue( PlanGuard::claims_staged( "I've submitted the plan, and you can approve it in the review panel", false ) );
	}

	public function test_strip_claims_keeps_a_long_answer_and_empties_a_claim_only_reply(): void {
		$long = 'The introduction is clear and the second section could be shorter. I have submitted the plan for your review.';
		$this->assertSame( 'The introduction is clear and the second section could be shorter.', PlanGuard::strip_claims( $long, false ) );
		$this->assertSame( '', PlanGuard::strip_claims( "I've submitted the plan for your review.", false ) );
		$this->assertSame( 'Nothing to strip here.', PlanGuard::strip_claims( 'Nothing to strip here.', true ) );
	}

	/** @return array<string, array{0: string}> */
	public static function other_language_positive_provider(): array {
		return [
			'German, the measured prompt'  => [ 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.' ],
			'German, verb last'            => [ 'Kannst du einen Artikel über Caching schreiben?' ],
			'German, formal verb'          => [ 'Verfasse einen neuen Beitrag über Gartenarbeit' ],
			'Swedish, post'                => [ 'Skriv ett blogginlägg om varför laddningstid spelar roll' ],
			'Swedish, polite'              => [ 'Kan du skriva en artikel om cachning?' ],
			'Swedish, new'                 => [ 'Skriv ett nytt inlägg om trädgård' ],
		];
	}

	/** @dataProvider other_language_positive_provider */
	public function test_intent_other_language_reads_a_german_or_swedish_request_for_a_new_post( string $message ): void {
		$this->assertSame( 'create', PlanGuard::intent_other_language( $message ) );
	}

	/** @return array<string, array{0: string}> */
	public static function other_language_negative_provider(): array {
		$messages = [
			// German.
			'Ich schreibe gerade einen Artikel, kannst du Feedback geben?',
			'Ich schreibe einen Artikel',
			'Schreib mir eine Zusammenfassung des Artikels',
			'Schreibe diesen Beitrag um',
			'Schreib einen Artikel um',
			'Schreib einen Artikel neu',
			'Schreib einen Beitrag um und kürze ihn',
			'Übersetze den Artikel ins Englische',
			'Artikel anlegen für den Shop',
			'Erkläre mir, wie man einen Blogbeitrag schreibt',
			'Schreib keinen Beitrag',
			'Schreib einen Beitrag nicht',
			'Erstelle eine neue Seite',
			'Schreib mir ein Bild für meinen Artikel',
			// Swedish.
			'Jag skriver ett inlägg just nu, ge mig feedback',
			'Jag skriver en artikel',
			'Sammanfatta artikeln',
			'Skriv om ett inlägg',
			'Skriv inte ett inlägg',
			'Hur skriver jag ett blogginlägg?',
			'Översätt inlägget',
			'Skapa en ny sida',
			'Skriv en ny sida',
			// Not these languages, or no request.
			'Write a post about caching',
			'',
		];
		return array_combine( array_map( static fn( string $m ): string => '' === $m ? '(empty)' : $m, $messages ), array_map( static fn( string $m ): array => [ $m ], $messages ) );
	}

	/** @dataProvider other_language_negative_provider */
	public function test_intent_other_language_ignores_everything_else( string $message ): void {
		$this->assertSame( '', PlanGuard::intent_other_language( $message ) );
	}

	public function test_intent_other_language_reads_only_the_first_300_characters(): void {
		$this->assertSame( '', PlanGuard::intent_other_language( str_repeat( 'x', 300 ) . ' Schreib einen Blogbeitrag über Ladezeit.' ) );
		$this->assertSame( '', PlanGuard::intent_other_language( "Hier ist mein Text:\n" . str_repeat( 'Das ist ein langer Satz. ', 40 ) . 'Schreib einen Blogbeitrag.' ) );
	}

	public function test_intent_other_language_keeps_the_english_exclusions(): void {
		// The English image and SEO exclusions run first.
		$this->assertSame( '', PlanGuard::intent_other_language( 'Schreib einen Beitrag mit images und SEO' ) );
	}

	public function test_the_english_intent_is_unchanged_for_a_german_request(): void {
		$this->assertSame( '', PlanGuard::intent( 'Schreib einen Blogbeitrag darüber, warum Ladezeit wichtig ist.', 0 ) );
	}

	public function test_strings_are_the_agreed_wording(): void {
		$this->assertSame( 'I could not prepare the changes for your review this time, so nothing has been staged. Please try again, or name the post and tell me what to change.', PlanGuard::failure_notice() );
		$this->assertSame( 'The post came back as plain text, so I have put it in the review panel for you to check. Nothing has been saved to your site yet.', PlanGuard::prose_staged_line() );
		$this->assertSame( 'I have not changed your post. If you would like this as an update to review, say so and I will prepare it.', PlanGuard::offer_update_line() );
	}
}
