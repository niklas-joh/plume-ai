<?php
/**
 * A keep line that is not understood must never be stored as words.
 *
 * @package Plume\Tests\Unit\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Content\PostBlocks;

/**
 * Classic content is one block and needs no block parser, so these run without WordPress.
 *
 * @since NEXT_VERSION
 */
class PostBlocksKeepLineTest extends TestCase {

	/**
	 * Stub the two core functions a classic answer reaches.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'has_blocks' )->alias(
			static fn( $content ) => str_contains( (string) $content, '<!-- wp:' )
		);
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( '__' )->returnArg();
	}

	/**
	 * Tear down Brain Monkey.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Keep lines a model might get slightly wrong.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string}>
	 */
	public static function mistyped_keep_lines(): array {
		return [
			'two on one line' => [ '[[keep 1]] [[keep 1]]' ],
			'a list'          => [ '[[keep 1, 2]]' ],
			'an en dash'      => [ "[[keep 1\u{2013}1]]" ],
			'a full stop'     => [ '[[keep 1]].' ],
			'a capital'       => [ '[[Keep 1]]' ],
			'in a sentence'   => [ 'Then [[keep 1]] as before.' ],
			'spaces inside'   => [ '[[ keep 1 ]]' ],
			'one bracket'     => [ '[keep 1]' ],
			'braces'          => [ '{{keep 1}}' ],
			'a colon'         => [ '[[keep: 1]]' ],
			'the word block'  => [ '[[keep block 1]]' ],
			'no number'       => [ '[[keep]]' ],
			'all of them'     => [ '[[keep all]]' ],
			'a hash'          => [ '[[keep #1]]' ],
			'underscores'     => [ '[[keep_block_1]]' ],
		];
	}

	/**
	 * Each is refused, so the post it stands for is not replaced by the words.
	 *
	 * @dataProvider mistyped_keep_lines
	 * @since NEXT_VERSION
	 * @param string $line The line.
	 * @return void
	 */
	public function test_a_keep_line_that_is_not_read_is_refused( string $line ): void {
		$result = ( new PostBlocks() )->rebuild( "A new opening.\n\n" . $line, 'The whole old post.' );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'keep line was not understood', $result['error'] );
	}

	/**
	 * A post that already talks about keep lines may still be edited.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_post_that_holds_the_words_itself_is_not_refused(): void {
		$result = ( new PostBlocks() )->rebuild( 'Write [[keep 1]] in a sentence.', 'About the [[keep 1]] marker.' );

		$this->assertSame( [ 'content' => 'Write [[keep 1]] in a sentence.' ], $result );
	}

	/**
	 * Words in brackets that only start with "keep" are ordinary text.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_ordinary_bracketed_words_are_not_taken_for_a_keep_line(): void {
		$result = ( new PostBlocks() )->rebuild( 'Read on. [Keep reading]', 'The old post.' );

		$this->assertSame( [ 'content' => 'Read on. [Keep reading]' ], $result );
	}

	/**
	 * A keep line inside a block the model writes out would cut that block in two.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_keep_line_inside_a_block_is_refused(): void {
		$answer = "<!-- wp:group -->\n<div class=\"wp-block-group\">\n[[keep 1]]\n</div>\n<!-- /wp:group -->";
		$result = ( new PostBlocks() )->rebuild( $answer, 'The old post.' );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'not inside one', $result['error'] );
	}
}
