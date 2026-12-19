<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\ProseDraft;
use PHPUnit\Framework\TestCase;

/**
 * Whether a reply is a post written as chat text, and how it splits into title and body.
 */
class ProseDraftTest extends TestCase {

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

	/** Exactly $count plain words. */
	private function words( int $count ): string {
		return trim( str_repeat( 'word ', $count ) );
	}

	/** A reply of $words words split into $paragraphs blank line separated blocks. */
	private function paragraphs( int $words, int $paragraphs, string $prefix = '' ): string {
		$per    = intdiv( $words, $paragraphs );
		$blocks = [];
		for ( $i = 0; $i < $paragraphs; $i++ ) {
			$count    = $i === $paragraphs - 1 ? $words - $per * ( $paragraphs - 1 ) : $per;
			$blocks[] = $this->words( $count );
		}
		return $prefix . implode( "\n\n", $blocks );
	}

	public function test_a_heading_no_longer_makes_a_short_reply_a_post(): void {
		// The measured topic idea replies had a heading and 232 to 275 words; a heading separates nothing.
		$this->assertFalse( ProseDraft::looks_like_article( "# Title\n\n" . $this->words( 39 ) ) );
		$this->assertFalse( ProseDraft::looks_like_article( "# Title\n\n" . $this->words( 100 ) ) );
	}

	public function test_heading_words_are_not_prose_words(): void {
		$this->assertTrue( ProseDraft::looks_like_article( $this->paragraphs( 150, 3, "# A long heading of many words\n\n" ) ) );
		$this->assertFalse( ProseDraft::looks_like_article( $this->paragraphs( 149, 3, "# A long heading of many words\n\n" ) ) );
	}

	public function test_150_words_and_three_paragraphs_without_a_heading_is_article_shaped(): void {
		$this->assertTrue( ProseDraft::looks_like_article( $this->paragraphs( 150, 3 ) ) );
	}

	public function test_149_words_and_three_paragraphs_without_a_heading_is_not(): void {
		$this->assertFalse( ProseDraft::looks_like_article( $this->paragraphs( 149, 3 ) ) );
	}

	public function test_150_words_and_two_paragraphs_without_a_heading_is_not(): void {
		$this->assertFalse( ProseDraft::looks_like_article( $this->paragraphs( 150, 2 ) ) );
	}

	public function test_three_paragraphs_at_150_words_is_the_boundary_for_paragraphs(): void {
		$this->assertFalse( ProseDraft::looks_like_article( $this->paragraphs( 150, 2 ) ) );
		$this->assertTrue( ProseDraft::looks_like_article( $this->paragraphs( 150, 3 ) ) );
	}

	public function test_200_words_without_a_heading_and_two_paragraphs_is_not_article_shaped(): void {
		$this->assertFalse( ProseDraft::looks_like_article( $this->fixture( 'prose-conversational-200' ) ) );
	}

	public function test_the_create_article_fixture_is_article_shaped(): void {
		$this->assertTrue( ProseDraft::looks_like_article( $this->fixture( 'prose-create-article' ) ) );
	}

	public function test_a_short_plain_reply_is_not(): void {
		$this->assertFalse( ProseDraft::looks_like_article( 'Sure, I can help with that.' ) );
		$this->assertFalse( ProseDraft::looks_like_article( '' ) );
	}

	public function test_a_run_of_prose_lines_needs_15_words_to_be_a_paragraph(): void {
		$block = fn( int $n ): string => $this->words( $n );
		$this->assertTrue( ProseDraft::looks_like_article( $block( 100 ) . "\n\n" . $block( 15 ) . "\n\n" . $block( 35 ) ) );
		$this->assertFalse( ProseDraft::looks_like_article( $block( 100 ) . "\n\n" . $block( 14 ) . "\n\n" . $block( 36 ) ) );
	}

	public function test_a_heading_a_rule_or_a_table_row_ends_a_paragraph_like_a_blank_line(): void {
		$text = $this->words( 50 ) . "\n# Heading\n" . $this->words( 50 ) . "\n---\n" . $this->words( 50 );
		$this->assertTrue( ProseDraft::looks_like_article( $text ) );
		$table = $this->words( 50 ) . "\n| a | b |\n" . $this->words( 50 ) . "\n| c | d |\n" . $this->words( 50 );
		$this->assertTrue( ProseDraft::looks_like_article( $table ) );
	}

	public function test_list_items_and_their_continuations_are_not_prose(): void {
		$tight = '';
		for ( $i = 1; $i <= 10; $i++ ) {
			$tight .= "{$i}. **Idea {$i}**\n   " . $this->words( 30 ) . "\n";
		}
		$this->assertFalse( ProseDraft::looks_like_article( $tight ), 'A tight list of ideas.' );

		$loose = '';
		for ( $i = 1; $i <= 10; $i++ ) {
			$loose .= "- **Idea {$i}**\n\n  " . $this->words( 30 ) . "\n\n";
		}
		$this->assertFalse( ProseDraft::looks_like_article( $loose ), 'A loose list: blank lines before the indented text.' );
	}

	public function test_a_lazy_continuation_line_after_a_list_item_counts_as_prose(): void {
		$text = "- item\n" . $this->words( 50 ) . "\n\n" . $this->words( 50 ) . "\n\n" . $this->words( 50 );
		$this->assertTrue( ProseDraft::looks_like_article( $text ) );
	}

	public function test_fenced_code_blockquotes_and_indented_code_are_not_prose(): void {
		$fenced = "```\n" . $this->words( 200 ) . "\n```\n\n" . $this->words( 50 );
		$this->assertFalse( ProseDraft::looks_like_article( $fenced ) );
		$quote = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$quote .= '> ' . $this->words( 50 ) . "\n\n";
		}
		$this->assertFalse( ProseDraft::looks_like_article( $quote ) );
		$indented = '';
		for ( $i = 0; $i < 4; $i++ ) {
			$indented .= '    ' . $this->words( 50 ) . "\n\n";
		}
		$this->assertFalse( ProseDraft::looks_like_article( $indented ) );
	}

	public function test_an_unclosed_fence_ignores_the_rest(): void {
		$this->assertFalse( ProseDraft::looks_like_article( $this->words( 50 ) . "\n\n```\n" . $this->paragraphs( 300, 6 ) ) );
	}

	public function test_inline_html_is_removed_before_counting_and_invalid_utf8_is_not_a_post(): void {
		$tags = str_repeat( '<strong class="a b c d e f"></strong> ', 60 ) . $this->words( 10 );
		$this->assertFalse( ProseDraft::looks_like_article( $tags ), 'Tag text is not words.' );

		$bad = $this->paragraphs( 150, 3 ) . "\xFF\xFE";
		$this->assertFalse( ProseDraft::looks_like_article( $bad ), 'Invalid UTF-8 fails closed.' );
	}

	public function test_a_very_long_run_of_blank_lines_and_unclosed_tags_still_gives_an_answer(): void {
		$this->assertFalse( ProseDraft::looks_like_article( $this->words( 20 ) . str_repeat( "\n \n", 40000 ) . $this->words( 20 ) ) );
		$this->assertFalse( ProseDraft::looks_like_article( str_repeat( '<a ', 30000 ) ) );
	}

	public function test_a_reply_longer_than_the_cap_is_judged_on_its_first_part(): void {
		// 149 prose words before the MAX_INPUT_CHARS cap and a whole extra paragraph after it: only the cap keeps this false.
		$long = $this->paragraphs( 149, 3 ) . str_repeat( "\n", 60000 ) . $this->words( 50 );
		$this->assertFalse( ProseDraft::looks_like_article( $long ) );
		$this->assertTrue( ProseDraft::looks_like_article( $this->paragraphs( 150, 3 ) . str_repeat( "\n", 60000 ) . $this->words( 50 ) ) );
	}

	/**
	 * @dataProvider measured_replies
	 */
	public function test_measured_replies( string $fixture, bool $expected ): void {
		$this->assertSame( $expected, ProseDraft::looks_like_article( $this->fixture( $fixture ) ), $fixture );
	}

	/**
	 * Real replies from Claude Sonnet 4.6 (see the fixtures README). The explanation and the review
	 * are article shaped because no structure separates them from a post: the intent test on the
	 * user's message is what keeps them from being staged.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function measured_replies(): array {
		return [
			'post, English'                     => [ 'measured-post-en-short', true ],
			'post, German'                      => [ 'measured-post-de-short', true ],
			'topic ideas, English'              => [ 'measured-create-topic-ideas', false ],
			'topic ideas, German'               => [ 'measured-create-topic-ideas-de', false ],
			'topic ideas, Swedish'              => [ 'measured-create-topic-ideas-sv', false ],
			'clarifying questions'              => [ 'measured-create-clarifying-questions', false ],
			'loose list of ideas (authored)'    => [ 'measured-loose-list', false ],
			'explanation, German'               => [ 'measured-explanation-de', true ],
			'review of a post'                  => [ 'measured-update-review-analysis', true ],
		];
	}

	public function test_blank_line_separated_blocks_with_no_words_are_not_paragraphs(): void {
		$text = $this->words( 75 ) . "\n\n---\n\n***\n\n" . $this->words( 75 );
		$this->assertFalse( ProseDraft::looks_like_article( $text ) );
	}

	public function test_split_takes_the_heading_as_title_and_removes_it_from_the_body(): void {
		$parts = ProseDraft::split( "# **Why speed matters**\n\nFirst paragraph.\n\nSecond paragraph." );
		$this->assertSame( 'Why speed matters', $parts['title'] );
		$this->assertSame( "First paragraph.\n\nSecond paragraph.", $parts['body'] );
	}

	public function test_split_drops_a_lead_in_ending_in_colon(): void {
		$parts = ProseDraft::split( "Here is your post:\n\n# Title\n\nBody text here." );
		$this->assertSame( 'Title', $parts['title'] );
		$this->assertSame( 'Body text here.', $parts['body'] );
	}

	public function test_split_drops_a_trailing_question(): void {
		$parts = ProseDraft::split( "# Title\n\nBody text here.\n\nWould you like me to adjust the tone?" );
		$this->assertSame( 'Body text here.', $parts['body'] );
	}

	public function test_split_falls_back_to_the_first_sentence_cut_to_60_characters(): void {
		$sentence = 'This opening sentence is far too long to serve as a tidy title for any post at all, and it ends here.';
		$parts    = ProseDraft::split( $sentence . "\n\nSecond block." );
		$this->assertSame( rtrim( mb_substr( $sentence, 0, 60 ) ) . '…', $parts['title'] );
		$this->assertStringStartsWith( $sentence, $parts['body'], 'The sentence stays in the body.' );
	}

	public function test_split_uses_a_short_first_line_as_the_title(): void {
		$parts = ProseDraft::split( "Why speed matters\n\nBody text here." );
		$this->assertSame( 'Why speed matters', $parts['title'] );
		$this->assertSame( 'Body text here.', $parts['body'] );
	}

	public function test_split_never_returns_an_empty_title(): void {
		$this->assertSame( 'Untitled post', ProseDraft::split( '' )['title'] );
	}
}
