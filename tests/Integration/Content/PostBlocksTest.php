<?php
/**
 * Integration tests for reading a post as blocks and saving an edit of it.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Content\PostBlocks;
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
		// Chat leaves designed pages alone. A site can switch that off, and then what these
		// tests hold in a post has to come through a rewrite too.
		add_filter( 'plume_protect_page_layout', '__return_false' );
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

	/**
	 * One post holding the kinds of block an edit must not lose.
	 *
	 * @since NEXT_VERSION
	 * @return string[] One entry per top-level block.
	 */
	private function rich_blocks(): array {
		return [
			"<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery has-nested-images\"><!-- wp:image {\"id\":11} -->\n<figure class=\"wp-block-image\"><img src=\"https://example.test/a.jpg\" alt=\"A\" class=\"wp-image-11\"/></figure>\n<!-- /wp:image --></figure>\n<!-- /wp:gallery -->",
			"<!-- wp:image {\"id\":12} -->\n<figure class=\"wp-block-image\"><img src=\"https://example.test/b.jpg\" alt=\"B\" class=\"wp-image-12\"/></figure>\n<!-- /wp:image -->",
			"<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=abc\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=abc\n</div></figure>\n<!-- /wp:embed -->",
			"<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph -->\n<p>Left.</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->",
			'<!-- wp:block {"ref":123} /-->',
			self::MAP,
			self::PARAGRAPH,
		];
	}

	/**
	 * Rebuild an answer against a post and return the content.
	 *
	 * @since NEXT_VERSION
	 * @param string $answer  What the model wrote.
	 * @param string $content Stored content.
	 * @return string
	 */
	private function rebuild( string $answer, string $content ): string {
		$result = ( new PostBlocks() )->rebuild( $answer, $content );
		$this->assertArrayNotHasKey( 'error', $result, $result['error'] ?? '' );
		return $result['content'];
	}

	/**
	 * Keeping every block gives the post back.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_keeping_every_block_returns_the_post(): void {
		$content = implode( "\n\n", $this->rich_blocks() );

		$rebuilt = $this->rebuild( '[[keep 1-7]]', $content );

		$this->assertSame( $content, $rebuilt );
		$this->assertSame( serialize_blocks( parse_blocks( $content ) ), $rebuilt );
	}

	/**
	 * The numbered reading lists every block with its own markup.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_post_is_read_as_numbered_blocks(): void {
		$blocks = $this->rich_blocks();

		$result = ( new PostBlocks() )->numbered( implode( "\n\n", $blocks ) );

		$this->assertStringStartsWith( "=== block 1 ===\n" . $blocks[0] . "\n\n=== block 2 ===\n", $result['content'] );
		$this->assertStringEndsWith( "=== block 7 ===\n" . self::PARAGRAPH, $result['content'] );
		$this->assertStringNotContainsString( 'not shown', $result['content'] );
	}

	/**
	 * A paragraph changed in Markdown is the only block that differs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_only_the_changed_block_differs(): void {
		$blocks = $this->rich_blocks();

		$rebuilt = $this->rebuild( "[[keep 1-6]]\n\nA new ending.", implode( "\n\n", $blocks ) );

		$kept = implode( "\n\n", array_slice( $blocks, 0, 6 ) );
		$this->assertStringStartsWith( $kept . "\n\n<!-- wp:paragraph", $rebuilt );
		$this->assertStringContainsString( '<p>A new ending.</p>', $rebuilt );
		$this->assertStringNotContainsString( 'guide', $rebuilt );
	}

	/**
	 * Blocks can be moved, dropped and added between keep lines.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_blocks_can_be_reordered_removed_and_inserted(): void {
		$blocks = $this->rich_blocks();

		$rebuilt = $this->rebuild( "[[keep 7]]\n## Inserted\n[[keep 1-2]]", implode( "\n\n", $blocks ) );

		$this->assertStringStartsWith( self::PARAGRAPH . "\n\n<!-- wp:heading", $rebuilt );
		$this->assertStringEndsWith( $blocks[0] . "\n\n" . $blocks[1], $rebuilt );
		$this->assertStringNotContainsString( 'youtube', $rebuilt );
	}

	/**
	 * Markdown beside block markup is converted, so none of it is saved raw.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_mixed_markdown_and_block_markup_leaves_no_markdown(): void {
		$answer = "## Before\n\n<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">Middle.</p>\n<!-- /wp:paragraph -->\n\nAfter with **bold**.\n\n[[keep 1]]";

		$rebuilt = $this->rebuild( $answer, self::PARAGRAPH );

		$this->assertStringNotContainsString( '## Before', $rebuilt );
		$this->assertStringNotContainsString( '**bold**', $rebuilt );
		$this->assertStringContainsString( '{"align":"center"}', $rebuilt );
		foreach ( parse_blocks( $rebuilt ) as $block ) {
			$this->assertTrue( null !== $block['blockName'] || '' === trim( $block['innerHTML'] ), 'No loose text.' );
		}
	}

	/**
	 * A block number that does not exist, or one kept twice, is refused by number.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_bad_block_numbers_are_refused_by_number(): void {
		$content = self::MAP . "\n\n" . self::PARAGRAPH;

		$missing = ( new PostBlocks() )->rebuild( '[[keep 1-3]]', $content );
		$zero    = ( new PostBlocks() )->rebuild( '[[keep 0]]', $content );
		$twice   = ( new PostBlocks() )->rebuild( "[[keep 1-2]]\n[[keep 2]]", $content );

		$this->assertStringContainsString( 'block 3', $missing['error'] );
		$this->assertStringContainsString( 'block 0', $zero['error'] );
		$this->assertStringContainsString( 'Block 2', $twice['error'] );
	}

	/**
	 * A copied heading with text under it is that block rewritten; with nothing under it, the block is kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_copied_heading_lines_are_read_as_intended(): void {
		$content = self::MAP . "\n\n" . self::PARAGRAPH;

		$rebuilt = $this->rebuild( "=== block 1 ===\n=== block 2 ===\nA new ending.", $content );

		$this->assertStringStartsWith( self::MAP . "\n\n<!-- wp:paragraph", $rebuilt );
		$this->assertStringNotContainsString( '===', $rebuilt );
		$this->assertStringNotContainsString( 'guide', $rebuilt );
		$this->assertSame( $content, $this->rebuild( "=== block 1 ===\n[[keep 1]]\n=== block 2 ===", $content ) );
	}

	/**
	 * A block written out again unchanged keeps what filtering would take from it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_block_written_out_unchanged_is_not_filtered(): void {
		$content = self::MAP . "\n\n" . self::PARAGRAPH;

		$this->assertSame( $content, $this->rebuild( $content, $content ) );
	}

	/**
	 * A long post shows one window, and what it did not show must be kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_long_post_is_read_in_one_window_and_the_rest_must_be_kept(): void {
		$blocks = [];
		for ( $i = 1; $i <= 100; $i++ ) {
			$blocks[] = "<!-- wp:paragraph -->\n<p>" . $i . ' ' . str_repeat( 'word ', 120 ) . "</p>\n<!-- /wp:paragraph -->";
		}
		$content = implode( "\n\n", $blocks );
		$reader  = new PostBlocks();

		$read = $reader->numbered( $content )['content'];

		$this->assertSame( 1, preg_match( '/\n\n=== blocks (\d+) to 100 not shown: keep them with \[\[keep \1-100\]\]; to change text there, use the editor ===$/', $read, $found ) );
		$first_unshown = (int) $found[1];
		$this->assertLessThanOrEqual( PostBlocks::MAX_BYTES, strlen( substr( $read, 0, -strlen( $found[0] ) ) ) );
		$this->assertStringContainsString( '=== block ' . ( $first_unshown - 1 ) . " ===\n", $read );
		$this->assertStringNotContainsString( '=== block ' . $first_unshown . " ===\n", $read );

		$rest = "[[keep {$first_unshown}-100]]";
		$this->assertStringContainsString( '<p>100 ', $this->rebuild( "Changed start.\n\n" . $rest, $content ) );
		$this->assertStringNotContainsString( '<p>1 word', $this->rebuild( "Changed start.\n\n" . $rest, $content ) );

		foreach ( [ 'A whole new post.', '[[keep 1-' . ( $first_unshown - 1 ) . ']]', '[[keep 1-99]]', "=== block 100 ===\nRewritten.", self::PARAGRAPH ] as $answer ) {
			$result = $reader->rebuild( $answer, $content );
			$this->assertStringContainsString( 'were not shown', $result['error'] ?? '', $answer );
		}
	}

	/**
	 * When not even the first block fits, the post cannot be edited in chat.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_first_block_over_the_cap_is_refused(): void {
		$content = '<p>' . str_repeat( 'word ', 9000 ) . '</p>';

		$result = ( new PostBlocks() )->numbered( $content );

		$this->assertSame( 'This post is too long to edit in chat. Open it in the editor to change it.', $result['error'] );
	}

	/**
	 * A classic post is one block, shown whole with its links and embeds, and kept byte for byte.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_classic_post_is_one_block_and_is_kept_whole(): void {
		$content = self::CLASSIC . "\n";
		$post_id = $this->create_post( $content );

		$read = ( new PostBlocks() )->numbered( $content )['content'];

		$this->assertSame( "=== block 1 ===\n" . self::CLASSIC, $read );
		$this->assertSame( $content, $this->save( $post_id, $this->rebuild( '[[keep 1]]', $content ) ) );

		$stored = $this->save( $post_id, $this->rebuild( "[[keep 1]]\n\nOne more.", $content ) );
		$this->assertStringContainsString( '<iframe src="https://maps.example.test/embed"></iframe>', $stored );
		$this->assertStringContainsString( '<p>Second paragraph.</p>', $stored );
		$this->assertStringContainsString( '<p>One more.</p>', $stored );
	}

	/**
	 * A setting holding an empty object keeps its stored bytes, which serialising again would change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_empty_nested_object_keeps_its_bytes(): void {
		$group   = '<!-- wp:group {"style":{"border":{}}} -->' . "\n" . '<div class="wp-block-group"></div>' . "\n" . '<!-- /wp:group -->';
		$content = $group . "\n\n" . self::PARAGRAPH;
		$post_id = $this->create_post( $content );

		$stored = $this->save( $post_id, $this->rebuild( "[[keep 1]]\n\nNew.", $content ) );

		$this->assertStringStartsWith( $group, $stored );
	}
}
