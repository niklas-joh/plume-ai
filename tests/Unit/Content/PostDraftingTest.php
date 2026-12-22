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
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Tiers\WorkerConfig;

class PostDraftingTest extends TestCase {

	/**
	 * Option store.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * What the managed service reads of one message, in bytes.
	 */
	private static function limit(): int {
		return WorkerAnswers::contract()['limits']['generator']['user_bytes'];
	}

	private static function instructions(): string {
		return PostDrafting::starter_prompt( '' )['prompt'];
	}

	public function test_a_prompt_from_a_title_leaves_out_empty_keywords_and_defaults_to_medium(): void {
		$prompt = PostDrafting::build_prompt( 'Winter', '', 'warm', 'unknown' );

		$this->assertStringNotContainsString( 'Keywords to include', $prompt );
		$this->assertStringContainsString( "approximately 600\u{2013}900 words", $prompt );
	}

	public function test_the_brief_goes_last_after_the_instructions(): void {
		$prompt = PostDrafting::starter_prompt( "  Write a post about frost\n" )['prompt'];

		$this->assertStringContainsString( 'first line is "# "', $prompt );
		$this->assertStringContainsString( '600 to 900 words', $prompt );
		$this->assertStringEndsWith( 'Write a post about frost', $prompt );
		$this->assertStringStartsWith( self::instructions(), $prompt );
	}

	public function test_a_brief_that_just_fits_is_sent_whole(): void {
		$brief   = str_repeat( 'a', self::limit() - strlen( self::instructions() ) );
		$starter = PostDrafting::starter_prompt( $brief );

		$this->assertSame( self::limit(), strlen( $starter['prompt'] ) );
		$this->assertStringEndsWith( $brief, $starter['prompt'] );
		$this->assertFalse( $starter['cut'] );
	}

	public function test_a_brief_one_byte_over_is_cut_to_the_limit(): void {
		$brief   = str_repeat( 'a', self::limit() - strlen( self::instructions() ) + 1 );
		$starter = PostDrafting::starter_prompt( $brief );

		$this->assertSame( self::limit(), strlen( $starter['prompt'] ) );
		$this->assertStringEndsNotWith( $brief, $starter['prompt'] );
		$this->assertTrue( $starter['cut'] );
	}

	public function test_the_limit_is_the_one_the_service_last_sent(): void {
		$facts         = [ 'limits' => [ 'generator' => [ 'user_bytes' => 1000 ] ] ];
		$this->options = [ WorkerConfig::OPTION => WorkerAnswers::remembered( 'free', [], $facts ) ];

		$this->assertSame( 1000, strlen( PostDrafting::starter_prompt( str_repeat( 'a', 2000 ) )['prompt'] ) );
	}

	public function test_multibyte_text_is_never_cut_inside_a_character(): void {
		// Three bytes each, so some offset of the limit falls inside one whatever the instructions' length.
		foreach ( [ '', 'a', 'ab' ] as $shift ) {
			$prompt = PostDrafting::starter_prompt( $shift . str_repeat( '€', self::limit() ) )['prompt'];

			$this->assertLessThanOrEqual( self::limit(), strlen( $prompt ) );
			$this->assertGreaterThan( self::limit() - 7, strlen( $prompt ) );
			$this->assertSame( 1, preg_match( '//u', $prompt ), 'The prompt must stay valid UTF-8.' );
		}
	}

	public function test_the_first_hash_line_is_the_title_and_the_rest_is_the_body(): void {
		$read = PostDrafting::read( "Sure.\n# **Frost** in the garden #\n\n## Cover it\n\nText.\n" );

		$this->assertSame( 'Frost in the garden', $read['title'] );
		$this->assertSame( "## Cover it\n\nText.", $read['body'] );
	}

	public function test_a_short_single_line_lead_in_is_dropped_even_when_it_reads_like_a_sentence(): void {
		// A single-line lead-in of LEAD_IN_BYTES or fewer is treated as preamble and discarded, even when
		// it reads like a genuine opening sentence. The model is told to write no preamble, so any such short
		// text is assumed to be an artefact like "Here is your post:". A future change to the heuristic
		// (raising the threshold or allowing newlines) would need to reconsider this behaviour.
		$read = PostDrafting::read( "Frost arrived early this year.\n# What to do\n\nCover the beds." );

		$this->assertSame( 'What to do', $read['title'] );
		$this->assertSame( 'Cover the beds.', $read['body'] );
		$this->assertStringNotContainsString( 'Frost arrived', $read['title'] . $read['body'] );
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
