<?php
/**
 * Changes to tables and questions, the addresses a change moves, and the limits.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\BlockTree;
use Plume\PageEdit\PageChanges;
use Plume\PageEdit\PageParts;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Real WordPress, so the markup is read by core's own tag and block processors.
 *
 * @group integration
 */
class PageChangesTest extends IntegrationTestCase {

	private const HOURS = '<tr><th class="has-text-align-left" data-align="left">Monday</th><td>9 to 5</td></tr>'
		. '<tr><th class="has-text-align-left" data-align="left">Saturday</th><td><strong>10</strong> to 2</td></tr>'
		. '<tr><th class="has-text-align-left" data-align="left">Sunday</th><td>Closed</td></tr>';

	private static function table( string $rows ): string {
		return "<!-- wp:table {\"hasFixedLayout\":false} -->\n<figure class=\"wp-block-table\"><table><tbody>{$rows}</tbody></table><figcaption class=\"wp-element-caption\">When we are open</figcaption></figure>\n<!-- /wp:table -->";
	}

	private static function page( string $rows = self::HOURS ): string {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Visit us</h2>\n<!-- /wp:heading -->\n\n" . self::table( $rows );
	}

	private static function part( string $content, string $type ): array {
		foreach ( PageParts::of( $content, BlockTree::parse( $content ) ) as $part ) {
			if ( $part['type'] === $type ) {
				return PageParts::describe( $part );
			}
		}
		self::fail( "No part of type $type." );
	}

	private static function change_table( string $content, array $rows ): array|\WP_Error {
		return PageChanges::apply(
			$content,
			[
				[
					'op'   => 'table',
					'part' => self::part( $content, 'table' )['part'],
					'rows' => $rows,
				],
			]
		);
	}

	public function test_a_table_is_read_as_rows_of_words(): void {
		$this->assertSame(
			[ [ 'Monday', '9 to 5' ], [ 'Saturday', '**10** to 2' ], [ 'Sunday', 'Closed' ] ],
			self::part( self::page(), 'table' )['table']
		);
	}

	public function test_changing_opening_hours_leaves_every_other_byte_alone(): void {
		$result = self::change_table( self::page(), [ [ 'Monday', '9 to 5' ], [ 'Saturday', '9 to 3' ], [ 'Sunday', 'Closed' ] ] );

		$this->assertSame( str_replace( '<strong>10</strong> to 2', '9 to 3', self::page() ), $result['content'] );
		$this->assertSame( [ [ 'Saturday', '**10** to 2' ] ], $result['changes'][0]['before'] );
		$this->assertSame( [ [ 'Saturday', '9 to 3' ] ], $result['changes'][0]['after'] );
		$this->assertNull( $result['sections'][0]['markup'] );
		$this->assertStringContainsString( '<td>9 to 3</td>', $result['sections'][1]['markup'] );
	}

	public function test_rows_can_be_added_and_taken_away_keeping_the_look_of_a_column(): void {
		$result = self::change_table( self::page(), [ [ 'Monday', '9 to 5' ], [ 'Tuesday', '' ], [ 'Sunday', 'Closed' ] ] );

		$this->assertStringContainsString( '<tr><th class="has-text-align-left" data-align="left">Tuesday</th><td></td></tr>', $result['content'] );
		$this->assertStringNotContainsString( 'Saturday', $result['content'] );
		$this->assertStringContainsString( 'When we are open', $result['content'] );
		$this->assertSame( [ [ 'Saturday', '**10** to 2' ] ], $result['changes'][0]['before'] );
		$this->assertSame( [ [ 'Tuesday', '' ] ], $result['changes'][0]['after'] );
	}

	public function test_rows_that_only_change_places_are_listed_as_a_change(): void {
		$result = self::change_table( self::page(), [ [ 'Sunday', 'Closed' ], [ 'Monday', '9 to 5' ], [ 'Saturday', '**10** to 2' ] ] );

		$this->assertCount( 3, $result['changes'][0]['after'] );
		$this->assertLessThan( strpos( $result['content'], 'Monday' ), strpos( $result['content'], 'Sunday' ) );
	}

	public function test_the_same_rows_again_are_no_change(): void {
		$result = self::change_table( self::page(), self::part( self::page(), 'table' )['table'] );

		$this->assertSame( 'plume_page_no_change', $result->get_error_code() );
	}

	public static function unreadable_tables(): array {
		return [
			'merged across'  => [ '<tr><td colspan="2">Closed all week</td></tr>' ],
			'merged down'    => [ '<tr><td rowspan="2">Closed</td><td>a</td></tr><tr><td>b</td><td>c</td></tr>' ],
			'uneven rows'    => [ '<tr><td>a</td><td>b</td></tr><tr><td>c</td></tr>' ],
			'colour on text' => [ '<tr><td><mark style="color:red">Closed</mark></td></tr>' ],
			'stray words'    => [ 'Note <tr><td>a</td></tr>' ],
			'too many rows'  => [ str_repeat( '<tr><td>a</td></tr>', 31 ) ],
		];
	}

	/**
	 * @dataProvider unreadable_tables
	 */
	public function test_a_table_that_could_not_be_kept_is_locked( string $rows ): void {
		$content = self::page( $rows );

		$this->assertArrayNotHasKey( 'table', self::part( $content, 'table' ) );
		$this->assertArrayHasKey( 'table_locked', self::part( $content, 'table' ) );
		$this->assertSame( 'plume_page_locked', self::change_table( $content, [ [ 'x' ] ] )->get_error_code() );
	}

	public function test_a_table_holding_a_shortcode_is_locked(): void {
		add_shortcode( 'plume_test_code', '__return_empty_string' );
		$content = self::page( '<tr><td>[plume_test_code]</td></tr>' );

		$this->assertArrayHasKey( 'table_locked', self::part( $content, 'table' ) );
	}

	public static function refused_rows(): array {
		return [
			'none'          => [ [] ],
			'another width' => [ [ [ 'Monday', '9 to 5', 'extra' ] ] ],
			'not words'     => [ [ [ 'Monday', 9 ] ] ],
			'too many'      => [ array_fill( 0, 31, [ 'a', 'b' ] ) ],
			'too long'      => [ [ [ 'Monday', str_repeat( 'a', 5001 ) ] ] ],
			'unsafe link'   => [ [ [ 'Monday', '[here](javascript:alert)' ] ] ],
		];
	}

	/**
	 * @dataProvider refused_rows
	 */
	public function test_rows_a_table_cannot_take_are_refused( array $rows ): void {
		$this->assertWPError( self::change_table( self::page(), $rows ) );
	}

	public function test_a_question_can_be_reworded_but_holds_no_link(): void {
		$content = "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Do you deliver?</summary><!-- wp:paragraph -->\n<p>Yes.</p>\n<!-- /wp:paragraph --></details>\n<!-- /wp:details -->";
		$part    = self::part( $content, 'details' );
		$this->assertSame( 'Do you deliver?', $part['text'] );

		$change = static fn( string $text ): array => [
			[
				'op'   => 'text',
				'part' => $part['part'],
				'text' => $text,
			],
		];
		$result = PageChanges::apply( $content, $change( 'Do you deliver on Sundays?' ) );

		$this->assertSame( str_replace( 'Do you deliver?', 'Do you deliver on Sundays?', $content ), $result['content'] );
		$this->assertWPError( PageChanges::apply( $content, $change( '[Do you deliver?](/delivery)' ) ) );
	}

	private static function buttons( string $first, string $second ): string {
		$button = static fn( string $url ): string => "<!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"{$url}\">Go</a></div>\n<!-- /wp:button -->";

		return "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\">" . $button( $first ) . "\n\n" . $button( $second ) . "</div>\n<!-- /wp:buttons -->";
	}

	private static function link( int $part, string $url ): array {
		return [
			'op'   => 'link',
			'part' => $part,
			'url'  => $url,
		];
	}

	public function test_pointing_a_button_at_an_address_already_on_the_page_is_listed(): void {
		$result = PageChanges::apply( self::buttons( '/book', '/prices' ), [ self::link( 3, '/book' ) ] );

		$this->assertSame(
			[
				'added'   => [ '/book' ],
				'removed' => [ '/prices' ],
			],
			$result['addresses']
		);
	}

	public function test_swapping_two_links_lists_both(): void {
		$result = PageChanges::apply( self::buttons( '/book', '/prices' ), [ self::link( 2, '/prices' ), self::link( 3, '/book' ) ] );

		$this->assertSame( [ '/prices', '/book' ], $result['addresses']['added'] );
		$this->assertSame( [ '/book', '/prices' ], $result['addresses']['removed'] );
	}

	public function test_a_new_link_in_words_and_a_removed_section_are_listed(): void {
		$content = "<!-- wp:paragraph -->\n<p>Old <a href=\"/a\">a</a></p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p><a href=\"/gone\">gone</a></p>\n<!-- /wp:paragraph -->";

		$result = PageChanges::apply(
			$content,
			[
				[
					'op'   => 'text',
					'part' => 1,
					'text' => 'New [b](/b) and [a](/a)',
				],
				[
					'op'   => 'remove',
					'part' => 2,
				],
			]
		);

		$this->assertSame( [ '/b' ], $result['addresses']['added'] );
		$this->assertSame( [ '/gone' ], $result['addresses']['removed'] );
		$this->assertSame( [ 0 ], array_column( $result['sections'], 'from' ) );
	}

	public function test_a_move_says_where_it_went_and_gives_the_new_order(): void {
		$content = self::page();

		$result = PageChanges::apply(
			$content,
			[
				[
					'op'     => 'move',
					'part'   => 2,
					'before' => 1,
				],
			]
		);

		$this->assertSame( 'before', $result['changes'][0]['side'] );
		$this->assertSame( 1, $result['changes'][0]['target'] );
		$this->assertSame( 'Visit us', $result['changes'][0]['target_words'] );
		$this->assertStringContainsString( 'Monday', $result['changes'][0]['before'] );
		$this->assertSame(
			[
				[
					'from'   => 1,
					'markup' => null,
				],
				[
					'from'   => 0,
					'markup' => null,
				],
			],
			$result['sections']
		);
	}

	public function test_too_many_changes_or_too_many_words_are_refused(): void {
		$content = self::page();
		$text    = [
			'op'   => 'text',
			'part' => 1,
			'text' => str_repeat( 'a', PageChanges::MAX_TEXT_LENGTH + 1 ),
		];

		$this->assertWPError( PageChanges::apply( $content, [ $text ] ) );
		$this->assertWPError(
			PageChanges::apply(
				$content,
				array_fill(
					0,
					PageChanges::MAX_CHANGES + 1,
					[
						'op'   => 'remove',
						'part' => 1,
					]
				)
			)
		);
	}

	public function test_nothing_is_added_to_content_whose_layout_is_locked(): void {
		$content = "<!-- wp:paragraph -->\n<p>Hello.</p>\n<!-- /wp:paragraph -->";

		$result = PageChanges::apply( $content, [ [ 'op' => 'add_text', 'after' => 1, 'text' => 'More.' ] ], true, 'clear', [], true );

		$this->assertStringContainsString( 'locked', $result->get_error_message() );
	}
}
