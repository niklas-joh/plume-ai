<?php
/**
 * Sections in a layout of an add-on's own.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\Extension\Hooks;
use Plume\Extension\SectionCanvas;
use Plume\PageEdit\PageChanges;
use Plume\PageKit\SectionKit;
use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedraw;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * An add-on arranges a section's own parts; Plume draws each part in the page's design, and
 * only an add-on can ask for a layout.
 */
class LayoutTest extends IntegrationTestCase {

	/**
	 * Posts to delete afterwards.
	 *
	 * @var int[]
	 */
	private array $made = [];

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
		$this->made = [];
	}

	public function tearDown(): void {
		remove_all_filters( Hooks::PAGE_LAYOUT );
		remove_all_filters( Hooks::PAGE_LAYOUT_CHOICE );
		foreach ( $this->made as $id ) {
			wp_delete_post( $id, true );
		}
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function looks(): array {
		return SectionKitTest::looks();
	}

	/**
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 */
	public function test_a_layout_nothing_draws_looks_like_the_built_in_one( string $look ): void {
		$kit = SectionKit::for_look( $look );

		$this->assertSame(
			$kit->section( self::cards() ),
			$kit->section( [ 'variant' => 'not-a-layout' ] + self::cards() )
		);
	}

	/**
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 */
	public function test_a_layout_holds_the_sections_own_parts( string $look ): void {
		$this->draws_every_part();

		// Prices, which take a layout in every look.
		$plans  = [
			'type'  => 'pricing',
			'items' => array_map( static fn( array $item ): array => $item + [ 'detail' => '£4' ], self::cards()['items'] ),
		] + self::cards();
		$markup = (string) SectionKit::for_look( $look )->section( [ 'variant' => 'test-parts' ] + $plans );

		$words = html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $markup ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		foreach ( [ 'What we bake', 'Every morning.', 'Rye', 'Dark and close.', 'Wheat', 'Light and open.' ] as $given ) {
			$this->assertStringContainsString( $given, $words );
		}
		$this->assertStringContainsString( '"patternName":"plume/pricing"', $markup );
		$this->assertStringContainsString( self::MARK, $markup );
		$this->assertNotContains( 'core/html', self::block_names( $markup ) );
	}

	public function test_a_design_with_its_own_cards_leaves_the_layout_for_the_next_design(): void {
		$this->draws_every_part();
		$this->chooses( 'test-parts' );
		$id = PageList::add( self::$editor_user_id, 'Bread', [ self::cards() ], [] );

		$this->assertSame( 'test-parts', PageList::get( $id )['sections'][0]['variant'] );

		$made = ( new PageMaker() )->make( $id, self::$editor_user_id );
		$this->assertNotWPError( $made );
		$post_id      = (int) PageList::get( $id )['post_id'];
		$this->made[] = $post_id;
		$this->assertStringContainsString( self::MARK, get_post( $post_id )->post_content );

		$this->assertTrue( ( new PageRedraw() )->redraw( $id, self::$editor_user_id, 'mosaic' ) );
		$this->assertStringNotContainsString( self::MARK, get_post( $post_id )->post_content );
		$this->assertTrue( ( new PageRedraw() )->redraw( $id, self::$editor_user_id, 'clear' ) );

		$this->assertStringContainsString( self::MARK, get_post( $post_id )->post_content );
	}

	public function test_a_page_keeps_its_design_once_nothing_draws_its_layout(): void {
		$this->draws_every_part();
		$this->chooses( 'test-parts' );
		$id = PageList::add( self::$editor_user_id, 'Bread', [ self::cards() ], [] );
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$this->made[] = (int) PageList::get( $id )['post_id'];
		$this->assertNotWPError( PageRedraw::check( $id, self::$editor_user_id ) );

		remove_all_filters( Hooks::PAGE_LAYOUT );

		$this->assertWPError( PageRedraw::check( $id, self::$editor_user_id ) );
	}

	public function test_a_layout_sent_by_the_model_is_not_used(): void {
		$id = PageList::add( self::$editor_user_id, 'Bread', [ [ 'variant' => 'test-parts' ] + self::cards() ], [] );

		$this->assertArrayNotHasKey( 'variant', PageList::get( $id )['sections'][0] );
	}

	public function test_only_the_layout_name_is_taken_from_an_add_on(): void {
		add_filter(
			Hooks::PAGE_LAYOUT_CHOICE,
			static function ( array $sections ): array {
				$sections[0]['title']   = 'Something else';
				$sections[0]['variant'] = 'Not a name!';

				return $sections;
			}
		);

		$id = PageList::add( self::$editor_user_id, 'Bread', [ self::cards() ], [] );

		$this->assertSame( self::cards(), PageList::get( $id )['sections'][0] );
	}

	public function test_a_section_added_by_asking_never_takes_a_layout(): void {
		$this->draws_every_part();
		$page = (string) ( new SectionKit() )->section( self::cards() );

		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'add_section',
					'after'   => 1,
					'section' => [ 'variant' => 'test-parts' ] + self::cards(),
				],
			]
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertStringNotContainsString( self::MARK, $result['content'] );
	}

	public function test_words_kept_as_plain_text_are_escaped_in_a_layout(): void {
		$this->draws_every_part();
		$stats = [
			'type'  => 'stats',
			'tone'  => 'soft',
			'items' => [
				[
					'title' => '12',
					'text'  => 'Loaves <img src=x onerror=alert(1)>',
				],
				[
					'title' => '3',
					'text'  => 'Ovens.',
				],
			],
		];

		$page = (string) ( new SectionKit() )->section( [ 'variant' => 'test-parts' ] + $stats );

		$this->assertStringContainsString( self::MARK, $page );
		$this->assertStringNotContainsString( '<img', $page );
		$this->assertStringContainsString( '&lt;img', $page );
	}

	public function test_a_section_that_loses_its_picture_loses_the_layout_chosen_for_it(): void {
		[ $sections ] = PageMaker::still_usable(
			[
				[
					'picture' => [ 'id' => 999999 ],
					'variant' => 'test-parts',
				] + self::cards(),
			]
		);

		$this->assertArrayNotHasKey( 'variant', $sections[0] );
	}

	/** A class only the test layout puts on the page. */
	private const MARK = 'plume-test-layout';

	/**
	 * A cards section as a model might send it.
	 *
	 * @return array<string, mixed>
	 */
	private static function cards(): array {
		return [
			'type'  => 'cards',
			'tone'  => 'soft',
			'title' => 'What we bake',
			'text'  => 'Every morning.',
			'items' => [
				[
					'title' => 'Rye',
					'text'  => 'Dark and close.',
				],
				[
					'title' => 'Wheat',
					'text'  => 'Light and open.',
				],
			],
		];
	}

	/**
	 * A layout that uses a cards section's parts, as an add-on would.
	 */
	private function draws_every_part(): void {
		add_filter(
			Hooks::PAGE_LAYOUT,
			static function ( mixed $inner, string $variant, SectionCanvas $c ): mixed {
				if ( 'test-parts' !== $variant ) {
					return $inner;
				}
				$draws = [];
				for ( $i = 0; $i < $c->item_count(); $i++ ) {
					$draws[] = static fn(): string => $c->stack( [ $c->item_title( $i ), $c->item_words( $i ) ] );
				}
				$mark = '<!-- wp:group {"className":"' . self::MARK . '"} -->' . "\n" . '<div class="wp-block-group ' . self::MARK . '">';

				return $mark . $c->stack( [ $c->title(), $c->words(), $c->cards( $draws, 2 ) ] ) . '</div>' . "\n" . '<!-- /wp:group -->';
			},
			10,
			3
		);
	}

	/**
	 * Choose one layout for the first section of every new page.
	 *
	 * @param string $variant Layout name.
	 */
	private function chooses( string $variant ): void {
		add_filter(
			Hooks::PAGE_LAYOUT_CHOICE,
			static function ( array $sections ) use ( $variant ): array {
				$sections[0]['variant'] = $variant;

				return $sections;
			}
		);
	}

	/**
	 * The names of every block in some markup.
	 *
	 * @param string $markup Block markup.
	 * @return string[]
	 */
	private static function block_names( string $markup ): array {
		preg_match_all( '/<!-- wp:([a-z0-9\/-]+)/', $markup, $found );

		return array_map( static fn( string $name ): string => str_contains( $name, '/' ) ? $name : "core/{$name}", $found[1] );
	}
}
