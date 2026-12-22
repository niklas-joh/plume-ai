<?php
/**
 * Unit tests for the starter's prompt and for reading its answer.
 *
 * @package Plume\Tests\Unit\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Content\PostDrafting;

class PostDraftingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function instructions(): string {
		return PostDrafting::starter_prompt( '' );
	}

	public function test_the_brief_goes_last_after_the_instructions(): void {
		$prompt = PostDrafting::starter_prompt( "  Write a post about frost\n" );

		$this->assertStringContainsString( 'first line is "# "', $prompt );
		$this->assertStringContainsString( '600 to 900 words', $prompt );
		$this->assertStringEndsWith( 'Write a post about frost', $prompt );
		$this->assertStringStartsWith( self::instructions(), $prompt );
	}

	public function test_a_brief_that_just_fits_is_sent_whole(): void {
		$brief  = str_repeat( 'a', PostDrafting::MAX_PROMPT_BYTES - strlen( self::instructions() ) );
		$prompt = PostDrafting::starter_prompt( $brief );

		$this->assertSame( PostDrafting::MAX_PROMPT_BYTES, strlen( $prompt ) );
		$this->assertStringEndsWith( $brief, $prompt );
	}

	public function test_a_brief_one_byte_over_is_cut_to_the_limit(): void {
		$brief  = str_repeat( 'a', PostDrafting::MAX_PROMPT_BYTES - strlen( self::instructions() ) + 1 );
		$prompt = PostDrafting::starter_prompt( $brief );

		$this->assertSame( PostDrafting::MAX_PROMPT_BYTES, strlen( $prompt ) );
		$this->assertStringEndsNotWith( $brief, $prompt );
	}

	public function test_multibyte_text_is_never_cut_inside_a_character(): void {
		// Three bytes each, so some offset of the limit falls inside one whatever the instructions' length.
		foreach ( [ '', 'a', 'ab' ] as $shift ) {
			$prompt = PostDrafting::starter_prompt( $shift . str_repeat( '€', PostDrafting::MAX_PROMPT_BYTES ) );

			$this->assertLessThanOrEqual( PostDrafting::MAX_PROMPT_BYTES, strlen( $prompt ) );
			$this->assertGreaterThan( PostDrafting::MAX_PROMPT_BYTES - 7, strlen( $prompt ) );
			$this->assertSame( 1, preg_match( '//u', $prompt ), 'The prompt must stay valid UTF-8.' );
		}
	}

	public function test_the_first_hash_line_is_the_title_and_the_rest_is_the_body(): void {
		$read = PostDrafting::read( "Sure.\n# **Frost** in the garden #\n\n## Cover it\n\nText.\n" );

		$this->assertSame( 'Frost in the garden', $read['title'] );
		$this->assertSame( "## Cover it\n\nText.", $read['body'] );
	}

	public function test_a_later_hash_line_is_not_the_title_so_the_text_above_it_is_kept(): void {
		$read = PostDrafting::read( "Frost in the garden\n\nCover the beds.\n\n# Tools\n\nA fleece." );

		$this->assertSame( 'Frost in the garden', $read['title'] );
		$this->assertStringContainsString( 'Cover the beds.', $read['body'] );
		$this->assertStringContainsString( 'A fleece.', $read['body'] );
	}

	public function test_an_opening_paragraph_above_a_hash_line_is_kept(): void {
		$opening = 'Frost arrives quietly, often a week before anyone has thought about covering the beds at the end of the garden.';
		$read    = PostDrafting::read( $opening . "\n\n# What to cover\n\nA fleece." );

		$this->assertStringContainsString( 'often a week before', $read['title'] . $read['body'] );
		$this->assertStringContainsString( 'What to cover', $read['body'] );
	}

	public function test_without_a_hash_line_the_prose_split_reads_the_title(): void {
		$read = PostDrafting::read( "## Frost in the garden\n\nCover it." );

		$this->assertSame( 'Frost in the garden', $read['title'] );
		$this->assertSame( 'Cover it.', $read['body'] );
	}
}
