<?php
/**
 * Which parts of a changed post can be marked in the theme.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Modules\Chat\ChangedParts;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Each case is a saved post and what a change would save.
 *
 * @since NEXT_VERSION
 */
class ChangedPartsTest extends IntegrationTestCase {

	/**
	 * A paragraph block.
	 *
	 * @param string $words Its HTML.
	 * @return string
	 */
	private static function p( string $words ): string {
		return "<!-- wp:paragraph -->\n<p>{$words}</p>\n<!-- /wp:paragraph -->\n\n";
	}

	/**
	 * What was found, without the content.
	 *
	 * @param array<string, mixed> $marked From ChangedParts::mark().
	 * @return array<string, mixed>
	 */
	private static function counts( array $marked ): array {
		unset( $marked['content'] );
		return $marked;
	}

	public function test_only_the_changed_block_is_marked(): void {
		$marked = ChangedParts::mark( self::p( 'One.' ) . self::p( 'Three days.' ), self::p( 'One.' ) . self::p( 'Five days.' ) );

		$this->assertSame(
			[
				'parts'      => 1,
				'formatting' => 0,
				'moved'      => 0,
				'removed'    => 0,
				'addresses'  => false,
			],
			self::counts( $marked )
		);
		$this->assertStringContainsString( '<p data-plume-part="0">Five days.</p>', $marked['content'] );
		$this->assertStringContainsString( '<p>One.</p>', $marked['content'] );
	}

	public function test_what_is_removed_moved_or_written_twice_is_counted(): void {
		$a = self::p( 'A.' );
		$b = self::p( 'B.' );
		$c = self::p( 'C.' );

		$this->assertSame( 1, ChangedParts::mark( $a . $b . $c, $a . $c )['removed'] );

		$moved = ChangedParts::mark( $a . $b . $c, $c . $a . $b );
		$this->assertSame( [ 1, 1, 0 ], [ $moved['parts'], $moved['moved'], $moved['removed'] ] );

		// The other way round, only the block sent to the end has moved.
		$last = ChangedParts::mark( $a . $b . $c, $b . $c . $a );
		$this->assertSame( [ 1, 1, 0 ], [ $last['parts'], $last['moved'], $last['removed'] ] );

		$twice = ChangedParts::mark( $a . $b, $a . $b . $b );
		$this->assertSame( [ 1, 1 ], [ $twice['parts'], $twice['moved'] ] );

		// B is dropped from the place A moves to, and is still counted as removed.
		$swapped = ChangedParts::mark( $a . $b . $c, $c . $a );
		$this->assertSame( [ 1, 1 ], [ $swapped['moved'], $swapped['removed'] ] );
	}

	public function test_a_lost_line_break_that_joins_two_words_is_a_change(): void {
		$this->assertSame( 1, ChangedParts::mark( self::p( "One\ntwo." ), self::p( 'Onetwo.' ) )['parts'] );
	}

	public function test_classic_text_turned_into_blocks_is_not_counted_as_removed(): void {
		$this->assertSame( 0, ChangedParts::mark( 'A classic post.', self::p( 'A classic post, longer.' ) )['removed'] );
		$compact = '<!-- wp:paragraph --><p>One.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Two.</p><!-- /wp:paragraph -->';
		$this->assertSame( 1, ChangedParts::mark( "One.\n\nTwo.", $compact )['formatting'] );
		$this->assertSame( 1, ChangedParts::mark( 'A <a href="https://example.com/">classic</a> post.', self::p( 'A classic post.' ) )['removed'] );
	}

	public function test_formatting_and_new_addresses_are_told_apart(): void {
		$this->assertSame( 1, ChangedParts::mark( self::p( 'Read this.' ), self::p( 'Read <strong>this</strong>.' ) )['formatting'] );
		$this->assertTrue( ChangedParts::mark( self::p( 'Read this.' ), self::p( 'Read <a href="https://example.com/">this</a>.' ) )['addresses'] );
	}

	public function test_a_change_inside_a_box_is_marked_on_the_part_that_changed(): void {
		$box = static fn( string $inner ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">" . $inner . "</div>\n<!-- /wp:group -->";

		$marked = ChangedParts::mark( $box( self::p( 'Kept.' ) . self::p( 'Old.' ) ), $box( self::p( 'Kept.' ) . self::p( 'New.' ) . self::p( 'More.' ) ) );

		$this->assertSame( 2, $marked['parts'] );
		$this->assertStringContainsString( '<p data-plume-part="0">New.</p>', $marked['content'] );
		$this->assertStringContainsString( '<p data-plume-part="1">More.</p>', $marked['content'] );
		$this->assertStringNotContainsString( 'data-plume-part="0">Kept', $marked['content'] );
	}

	public function test_anything_that_could_keep_words_off_the_screen_is_not_drawn(): void {
		$saved = self::p( 'Kept.' );

		foreach ( [
			'<span style="display:none">Hidden.</span>',
			'<span class="screen-reader-text">Hidden.</span>',
			'<template>Hidden.</template>',
			'<svg><text>Hidden.</text></svg>',
		] as $words ) {
			$this->assertNull( ChangedParts::mark( $saved, $saved . self::p( $words ) )['content'], $words );
		}
		$this->assertNull( ChangedParts::mark( $saved, $saved . "<!-- wp:latest-posts /-->\n" )['content'] );
		$classic = ChangedParts::mark( 'A classic post.', 'A changed classic post.' );
		$this->assertSame( [ null, 0 ], [ $classic['content'], $classic['formatting'] ] );
	}

	public function test_styling_the_post_already_has_does_not_stop_its_new_words_being_drawn(): void {
		$styled = static fn( string $style, string $words ): string => "<!-- wp:paragraph {\"style\":{\"color\":{\"text\":\"#111111\"}}} -->\n<p class=\"has-text-color\" style=\"{$style}\">{$words}</p>\n<!-- /wp:paragraph -->";

		$this->assertNotNull( ChangedParts::mark( $styled( 'color:#111111', 'Old.' ), $styled( 'color:#111111', 'New.' ) )['content'] );
		$this->assertNull( ChangedParts::mark( $styled( 'color:#111111', 'Old.' ), $styled( 'display:none', 'New.' ) )['content'] );
	}

	public function test_a_shortcode_in_a_changed_block_does_not_run(): void {
		$marked = ChangedParts::mark( self::p( 'Old.' ), self::p( 'New [gallery].' ) );

		$this->assertStringContainsString( 'New &#91;gallery].', $marked['content'] );
	}

	public function test_a_block_that_carries_the_mark_already_is_not_the_one_counted(): void {
		$marked = ChangedParts::mark( self::p( 'Old.' ), self::p( '<span data-plume-part="0">New.</span>' ) );

		$this->assertNull( $marked['content'] );
	}

	public function test_formatting_that_cannot_be_drawn_is_still_named(): void {
		$saved = self::p( 'Kept words.' );

		foreach ( [
			'centred'   => "<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">Kept words.</p>\n<!-- /wp:paragraph -->",
			'white'     => "<!-- wp:paragraph -->\n<p style=\"color:#ffffff\">Kept words.</p>\n<!-- /wp:paragraph -->",
			'hidden'    => "<!-- wp:paragraph -->\n<p style=\"display:none\">Kept words.</p>\n<!-- /wp:paragraph -->",
			'switched'  => "<!-- wp:paragraph {\"metadata\":{\"blockVisibility\":false}} -->\n<p>Kept words.</p>\n<!-- /wp:paragraph -->",
			'new words' => "<!-- wp:paragraph -->\n<p style=\"display:none\">Other words.</p>\n<!-- /wp:paragraph -->",
		] as $case => $proposed ) {
			$this->assertSame( 1, ChangedParts::mark( $saved, $proposed )['formatting'], $case );
		}
	}
}
