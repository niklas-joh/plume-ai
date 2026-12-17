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

	public function test_a_markdown_heading_with_40_words_is_article_shaped(): void {
		// The heading words count: "# Title" adds one word, so 39 body words make 40.
		$this->assertTrue( ProseDraft::looks_like_article( "# Title\n\n" . $this->words( 39 ) ) );
	}

	public function test_a_markdown_heading_with_39_words_is_not(): void {
		$this->assertFalse( ProseDraft::looks_like_article( "# Title\n\n" . $this->words( 38 ) ) );
	}

	public function test_a_heading_with_150_words_is_article_shaped(): void {
		$this->assertTrue( ProseDraft::looks_like_article( "## Title\n\n" . $this->words( 149 ) ) );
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

	public function test_a_bare_hash_or_dash_is_not_counted_as_a_word(): void {
		// Forty tokens, but only 38 of them are words: the heading mark and the rule are not.
		$text = "# Title\n\n---\n\n" . $this->words( 37 );
		$this->assertFalse( ProseDraft::looks_like_article( $text ) );
		$this->assertTrue( ProseDraft::looks_like_article( $text . ' extra extra' ) );
	}

	public function test_inline_html_is_removed_before_counting_and_invalid_utf8_counts_as_zero_words(): void {
		$tags = "# Title\n\n" . str_repeat( '<strong class="a b c d e f"></strong> ', 60 ) . $this->words( 10 );
		$this->assertFalse( ProseDraft::looks_like_article( $tags ), 'Tag text is not words.' );

		$bad = "# Title\n\n" . $this->words( 60 ) . "\xFF\xFE";
		$this->assertFalse( ProseDraft::looks_like_article( $bad ) );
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
