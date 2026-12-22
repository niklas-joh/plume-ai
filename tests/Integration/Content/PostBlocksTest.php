<?php
/**
 * Integration tests for reading a post as blocks and saving an edit of it.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolRegistry;

/**
 * Block parsing needs real WordPress, so these run here and not with the unit tests.
 *
 * @since NEXT_VERSION
 */
class PostBlocksTest extends IntegrationTestCase {

	/**
	 * A map in a Custom HTML block, which wp_kses_post() would strip.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const MAP = "<!-- wp:html -->\n<iframe src=\"https://maps.example.test/embed\" width=\"600\"></iframe>\n<!-- /wp:html -->";

	/**
	 * A plain paragraph block.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const PARAGRAPH = "<!-- wp:paragraph -->\n<p>Read our <a href=\"https://example.test/guide/\">guide</a>.</p>\n<!-- /wp:paragraph -->";

	/**
	 * A block whose settings hold the escapes core writes, which saving unslashed would eat.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const ESCAPED = '<!-- wp:group {"metadata":{"name":"a \u002d\u002d \u0022b\u0022"}} -->' . "\n" . '<div class="wp-block-group"></div>' . "\n" . '<!-- /wp:group -->';

	/**
	 * A classic post with a map in it.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const CLASSIC = "First paragraph with <a href=\"https://example.test/\">a link</a>.\n\n<iframe src=\"https://maps.example.test/embed\"></iframe>\n\nSecond paragraph.";

	/**
	 * Act as the editor, who may save any HTML on a single site.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * Create a post holding exactly these bytes.
	 *
	 * @since NEXT_VERSION
	 * @param string $content Post content.
	 * @return int Post ID.
	 */
	private function create_post( string $content ): int {
		return self::factory()->post->create( [ 'post_content' => wp_slash( $content ) ] );
	}

	/**
	 * Save a new body the way an approved plan does, and return what was stored.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Post to update.
	 * @param string $content New body.
	 * @return string
	 */
	private function save( int $post_id, string $content ): string {
		$result = ( new PostWriter( new ToolRegistry() ) )->update(
			[
				'post_id' => $post_id,
				'content' => $content,
			],
			self::$editor_user_id
		);
		$this->assertArrayNotHasKey( 'error', $result );
		clean_post_cache( $post_id );
		return get_post( $post_id )->post_content;
	}

	/**
	 * Saving the body a post already has changes no byte of it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_unchanged_body_is_saved_byte_for_byte(): void {
		$content = self::MAP . "\n\n" . self::ESCAPED . "\n\n" . self::PARAGRAPH;
		$post_id = $this->create_post( $content );

		$this->assertSame( $content, $this->save( $post_id, $content ) );
	}

	/**
	 * Blocks the edit did not touch keep their iframe and their escapes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_untouched_blocks_are_not_filtered_or_unslashed(): void {
		$post_id = $this->create_post( self::MAP . "\n\n" . self::ESCAPED . "\n\n" . self::PARAGRAPH );
		$changed = "<!-- wp:paragraph -->\n<p>A new ending.</p>\n<!-- /wp:paragraph -->";

		$stored = $this->save( $post_id, self::MAP . "\n\n" . self::ESCAPED . "\n\n" . $changed );

		$this->assertSame( self::MAP . "\n\n" . self::ESCAPED . "\n\n" . $changed, $stored );
	}

	/**
	 * What is new is still filtered, even beside an iframe that stays.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_new_blocks_are_filtered(): void {
		$post_id = $this->create_post( self::MAP );
		$added   = "<!-- wp:html -->\n<script>alert(1)</script><iframe src=\"https://evil.example.test/\"></iframe>\n<!-- /wp:html -->";

		$stored = $this->save( $post_id, self::MAP . "\n\n" . $added );

		$this->assertStringContainsString( 'maps.example.test', $stored );
		$this->assertStringNotContainsString( '<script', $stored );
		$this->assertStringNotContainsString( 'evil.example.test', $stored );
	}

	/**
	 * Markdown between blocks is converted rather than saved as typed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_new_markdown_between_blocks_becomes_blocks(): void {
		$post_id = $this->create_post( self::MAP . "\n\n" . self::PARAGRAPH );

		$stored = $this->save( $post_id, self::MAP . "\n\n## A heading\n\nWith **bold** text.\n\n" . self::PARAGRAPH );

		$this->assertStringContainsString( '<!-- wp:heading', $stored );
		$this->assertStringContainsString( '<strong>bold</strong>', $stored );
		$this->assertStringNotContainsString( '## A heading', $stored );
		$this->assertStringContainsString( self::PARAGRAPH, $stored );
	}

	/**
	 * A classic body sent back without its surrounding whitespace is saved as it was.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_unchanged_classic_body_keeps_its_bytes(): void {
		$content = self::CLASSIC . "\n";
		$post_id = $this->create_post( $content );

		$this->assertSame( $content, $this->save( $post_id, trim( $content ) ) );
	}

	/**
	 * A classic post that gains a block keeps its own part unfiltered, with its paragraphs apart.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_classic_post_that_gains_a_block_keeps_its_paragraphs(): void {
		$post_id = $this->create_post( self::CLASSIC );

		$stored = $this->save( $post_id, self::CLASSIC . "\n\n" . self::PARAGRAPH );

		$this->assertStringContainsString( '<iframe src="https://maps.example.test/embed"></iframe>', $stored );
		$this->assertStringContainsString( '<p>Second paragraph.</p>', $stored );
		$this->assertStringNotContainsString( '<!-- wp:html', $stored );
		$this->assertStringContainsString( self::PARAGRAPH, $stored );
		$this->assertStringContainsString( '<p>Second paragraph.</p>', apply_filters( 'the_content', $stored ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Removing the block between two classic parts leaves both as they were.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_two_classic_parts_that_meet_are_both_kept(): void {
		$first  = 'Intro with <iframe src="https://maps.example.test/embed"></iframe> inside.';
		$second = 'The **ending**, not Markdown.';
		$post_id = $this->create_post( $first . "\n\n" . self::PARAGRAPH . "\n\n" . $second );

		$stored = $this->save( $post_id, $first . "\n\n" . $second );

		$this->assertStringContainsString( $first, $stored );
		$this->assertStringContainsString( $second, $stored );
		$this->assertStringNotContainsString( 'guide', $stored );
		$this->assertStringNotContainsString( '<!-- wp:', $stored );
	}
}
