<?php
/**
 * The pages built from a section list.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\PageKit\Blocks;
use Plume\PageKit\SectionKit;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Built pages are core blocks that survive saving, with the words exactly as given.
 */
class SectionKitTest extends IntegrationTestCase {

	/**
	 * Sign in as someone who can write pages.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * The example lists, with their picture ids swapped for one that exists here.
	 *
	 * @param string $file Fixture file name.
	 * @return array<string, array<string, mixed>>
	 */
	private static function lists( string $file ): array {
		$id = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $id, '_wp_attached_file', '2026/12/door.jpg' );

		$lists = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . "/fixtures/page-kit/{$file}.json" ), true );
		array_walk_recursive(
			$lists,
			static function ( &$value, $key ) use ( $id ): void {
				$value = 'id' === $key ? $id : $value;
			}
		);

		return $lists;
	}

	/**
	 * Every block in some markup, inner ones included.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private static function flatten( array $blocks ): array {
		$all = [];
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] && '' === trim( $block['innerHTML'] ) ) {
				continue;
			}
			$all[] = $block;
			$all   = array_merge( $all, self::flatten( $block['innerBlocks'] ) );
		}

		return $all;
	}

	/**
	 * What a reader reads.
	 *
	 * @param string $markup Block markup.
	 * @return string
	 */
	private static function words( string $markup ): string {
		return html_entity_decode( wp_strip_all_tags( $markup ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The looks a page can be drawn in.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function looks(): array {
		return array_combine( SectionKit::LOOKS, array_map( static fn( string $look ): array => [ $look ], SectionKit::LOOKS ) );
	}

	/**
	 * What a page holds whatever it looks like: its words, the places it links to and its pictures.
	 *
	 * @param string $markup Block markup.
	 * @return array{words: string[], links: string[], pictures: string[]}
	 */
	private static function holds( string $markup ): array {
		$words = preg_split( '/\s+/u', self::words( str_replace( '<', ' <', $markup ) ), -1, PREG_SPLIT_NO_EMPTY );
		preg_match_all( '/\shref="([^"]*)"/', $markup, $links );
		preg_match_all( '/<img\b[^>]*?\ssrc="([^"]*)"/', $markup, $images );
		preg_match_all( '/<img\b[^>]*?\salt="([^"]*)"/', $markup, $alts );
		$lists = [
			'words'    => $words,
			'links'    => $links[1],
			// As a tile describes them, which some looks draw.
			'pictures' => array_merge( $images[1], array_map( static fn( string $alt ): string => esc_attr( Blocks::tile_alt( self::words( $alt ) ) ), $alts[1] ) ),
		];
		// A look may put a section's parts in another order.
		foreach ( $lists as &$list ) {
			sort( $list, SORT_STRING );
		}

		return $lists;
	}

	/**
	 * Changing the look keeps every word, link and picture, and does change the look.
	 *
	 * @return void
	 */
	public function test_every_look_holds_the_same_words_links_and_pictures(): void {
		foreach ( self::lists( 'every-section' ) + self::lists( 'pages' ) as $name => $list ) {
			$clear = ( new SectionKit() )->page( $list, false );
			foreach ( array_diff( SectionKit::LOOKS, [ 'clear' ] ) as $look ) {
				$markup = SectionKit::for_look( $look )->page( $list, false );
				$this->assertNotSame( md5( $clear ), md5( $markup ), "{$look}: {$name}" );
				$this->assertSame( self::holds( $clear ), self::holds( $markup ), "{$look}: {$name}" );
			}
		}
	}

	/**
	 * Every section type in every tone builds from registered core blocks only.
	 *
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 * @return void
	 */
	public function test_every_section_builds_from_core_blocks( string $look ): void {
		$registry = \WP_Block_Type_Registry::get_instance();

		foreach ( self::lists( 'every-section' ) + self::lists( 'pages' ) as $name => $list ) {
			$markup = SectionKit::for_look( $look )->page( $list, true );
			$this->assertIsString( $markup, $name );
			$this->assertDoesNotMatchRegularExpression( '~<div[^>]*>\s+</div>~', $markup, 'The editor saves an empty column without a space, and the section would not be known again.' );

			foreach ( self::flatten( parse_blocks( $markup ) ) as $block ) {
				$this->assertStringStartsWith( 'core/', (string) $block['blockName'], $name );
				$this->assertTrue( $registry->is_registered( $block['blockName'] ), $block['blockName'] );
				$this->assertNotContains( $block['blockName'], [ 'core/html', 'core/freeform', 'core/shortcode' ] );
			}
		}
	}

	/**
	 * A page has one main heading: the theme's title, or the first section's.
	 *
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 * @return void
	 */
	public function test_a_page_has_one_main_heading( string $look ): void {
		foreach ( self::lists( 'pages' ) as $name => $list ) {
			$this->assertSame( 0, substr_count( SectionKit::for_look( $look )->page( $list, true ), '<h1' ), $name );
			$this->assertSame( 1, substr_count( SectionKit::for_look( $look )->page( $list, false ), '<h1' ), $name );
		}
	}

	/**
	 * Without a theme title, a first section that has no title cannot open the page.
	 *
	 * @return void
	 */
	public function test_a_page_that_would_have_no_main_heading_is_refused(): void {
		$quotes = [
			'type'  => 'quotes',
			'tone'  => 'plain',
			'items' => [
				[
					'title' => 'Ann',
					'text'  => 'Lovely.',
				],
			],
		];

		$this->assertWPError( ( new SectionKit() )->page( [ 'sections' => [ $quotes ] ], false ) );
		$this->assertWPError( ( new SectionKit() )->section( $quotes, [ 'level' => 1 ] ) );
		$this->assertIsString( ( new SectionKit() )->section( $quotes ) );
	}

	/**
	 * Words come out as typed, and nothing in them becomes mark-up.
	 *
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 * @return void
	 */
	public function test_words_stay_words( string $look ): void {
		$title = 'Tom\'s "best" & <script>alert(1)</script> --> <!-- wp:html --> \\ café 🌷 שלום';
		$text  = 'A <b>mosaic</b> claim & <!-- wp:html --> "><script>x</script> C:\\temp\\new';

		$markup = SectionKit::for_look( $look )->page(
			[
				'sections' => [
					[
						'type'  => 'text',
						'tone'  => 'soft',
						'title' => $title,
						'text'  => $text,
					],
				],
			],
			false
		);

		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringNotContainsString( '<b>', $markup );
		$this->assertNotContains( 'core/html', array_column( self::flatten( parse_blocks( $markup ) ), 'blockName' ) );
		$this->assertStringContainsString( $title, self::words( $markup ) );
		$this->assertStringContainsString( $text, self::words( $markup ) );
	}

	/**
	 * A page saved by an Author, who cannot post unfiltered HTML, keeps its blocks, settings
	 * and words.
	 *
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 * @return void
	 */
	public function test_an_author_can_save_a_built_page_unchanged( string $look ): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$lists  = self::lists( 'every-section' );
		wp_set_current_user( $author );

		foreach ( $lists as $name => $list ) {
			$markup = SectionKit::for_look( $look )->page( $list, true );
			$id     = wp_insert_post(
				wp_slash(
					[
						'post_title'   => $name,
						'post_content' => $markup,
						'post_status'  => 'draft',
						'post_author'  => $author,
					]
				)
			);
			$saved  = get_post( $id )->post_content;

			$before = self::flatten( parse_blocks( $markup ) );
			$after  = self::flatten( parse_blocks( $saved ) );
			$this->assertSame( array_column( $before, 'blockName' ), array_column( $after, 'blockName' ), $name );
			$this->assertSame( array_column( $before, 'attrs' ), array_column( $after, 'attrs' ), $name );
			$this->assertSame( self::words( $markup ), self::words( $saved ), $name );
		}
	}

	/**
	 * Building saves nothing and calls nobody.
	 *
	 * @return void
	 */
	public function test_building_writes_nothing_and_calls_nobody(): void {
		$lists    = self::lists( 'pages' );
		$requests = 0;
		$writes   = [];
		add_filter(
			'pre_http_request',
			static function ( $answer ) use ( &$requests ) {
				++$requests;
				return $answer;
			}
		);
		$watch = static function ( string $query ) use ( &$writes ): string {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $watch );

		foreach ( $lists as $list ) {
			( new SectionKit() )->page( $list, true );
		}
		remove_filter( 'query', $watch );

		$this->assertSame( 0, $requests );
		$this->assertSame( [], $writes );
	}

	/**
	 * Text written with Windows line breaks is split into paragraphs like any other.
	 *
	 * @return void
	 */
	public function test_windows_line_breaks_make_paragraphs(): void {
		$markup = ( new SectionKit() )->section(
			[
				'type'  => 'text',
				'tone'  => 'plain',
				'title' => 'Title',
				'text'  => "One.\r\n\r\nTwo.",
			]
		);

		$this->assertIsString( $markup );
		$this->assertStringContainsString( '>One.</p>', $markup );
		$this->assertStringContainsString( '>Two.</p>', $markup );
	}

	/**
	 * A section whose title contains a word of 16+ characters is wrapped in a column so the
	 * word can break on a phone; one without such a word is not.
	 *
	 * @return void
	 */
	public function test_a_long_word_is_wrapped_in_a_column(): void {
		$with_long = [
			'type'  => 'text',
			'tone'  => 'plain',
			'title' => 'Superlongwordtst', // exactly 16 non-whitespace chars
			'text'  => 'Short text.',
		];
		$without_long = [
			'type'  => 'text',
			'tone'  => 'plain',
			'title' => 'Short title',
			'text'  => 'Short text.',
		];

		$this->assertStringContainsString( 'wp:column', ( new SectionKit() )->section( $with_long ) );
		$this->assertStringNotContainsString( 'wp:column', ( new SectionKit() )->section( $without_long ) );
	}

	/**
	 * A table only cuts words in half when they are too long to sit side by side, so it never scrolls.
	 *
	 * @return void
	 */
	public function test_a_table_has_a_fixed_layout_only_for_very_long_words(): void {
		$facts = static fn( string $value ): array => [
			'type'  => 'facts',
			'tone'  => 'plain',
			'title' => 'Find us',
			'items' => [
				[
					'title' => 'Email',
					'text'  => $value,
				],
			],
		];

		$this->assertStringNotContainsString( 'has-fixed-layout', ( new SectionKit() )->section( $facts( 'hello@example.org' ) ) );
		$this->assertStringContainsString( 'has-fixed-layout', ( new SectionKit() )->section( $facts( str_repeat( 'long', 10 ) ) ) );
	}

	/**
	 * A section on its own halves its space where it meets the same tone.
	 *
	 * @return void
	 */
	public function test_a_single_section_takes_its_neighbours_into_account(): void {
		$section = [
			'type'  => 'text',
			'tone'  => 'soft',
			'title' => 'Title',
			'text'  => 'Words.',
		];

		$alone   = ( new SectionKit() )->section( $section );
		$between = ( new SectionKit() )->section(
			$section,
			[
				'before' => 'soft',
				'after'  => 'soft',
			]
		);

		$this->assertNotSame( $alone, $between );
		$this->assertSame( self::words( $alone ), self::words( $between ) );
	}

	/**
	 * How blocks sit in and beside each other, with colours, corners, lines and sizes left out.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<int, mixed>>
	 */
	private static function shape( array $blocks ): array {
		$shape = [];
		foreach ( $blocks as $block ) {
			if ( null !== $block['blockName'] ) {
				$shape[] = [ $block['blockName'], $block['attrs']['width'] ?? '', self::shape( $block['innerBlocks'] ) ];
			}
		}

		return $shape;
	}

	/**
	 * Each look lays a page out in its own way. One that differs only in its finish is an
	 * adjustment, not a look.
	 *
	 * @return void
	 */
	public function test_no_two_looks_lay_out_a_section_alike(): void {
		$picture = [ 'picture' => self::lists( 'every-section' )['all-plain']['sections'][0]['picture'] ];
		$items   = static fn( array $more = [] ): array => array_map(
			static fn( string $title ): array => [
				'title' => $title,
				'text'  => 'Words.',
			] + $more,
			[ 'One', 'Two', 'Three' ]
		);
		$hero    = [
			'type'    => 'hero',
			'title'   => 'Get in touch',
			'text'    => 'Words.',
			'buttons' => [
				[
					'label' => 'Write',
					'link'  => '/write/',
				],
			],
		];
		foreach ( [
			'opening'                  => $hero,
			'opening beside a picture' => [ 'layout' => 'picture_right' ] + $picture + $hero,
			'opening over a picture'   => [ 'layout' => 'picture_behind' ] + $picture + $hero,
			'cards'                    => [
				'type'  => 'cards',
				'items' => $items(),
			],
			'cards with pictures'      => [
				'type'  => 'cards',
				'items' => $items( $picture ),
			],
			'steps'                    => [
				'type'  => 'steps',
				'items' => $items(),
			],
			'figures'                  => [
				'type'  => 'stats',
				'items' => $items(),
			],
		] as $name => $section ) {
			$shapes = [];
			foreach ( SectionKit::LOOKS as $look ) {
				$markup = SectionKit::for_look( $look )->section( $section + [ 'tone' => 'plain' ] );
				$this->assertIsString( $markup, $name );
				$shapes[] = wp_json_encode( self::shape( parse_blocks( $markup ) ) );
			}
			$this->assertSame( $shapes, array_unique( $shapes ), $name );
		}
	}

	/**
	 * A picture beside words goes on the side the section asks for, in every look.
	 *
	 * @dataProvider looks
	 *
	 * @param string $look Look.
	 * @return void
	 */
	public function test_a_picture_goes_on_the_side_asked_for( string $look ): void {
		$section = [
			'type'    => 'media',
			'tone'    => 'plain',
			'title'   => 'Our workshop',
			'text'    => 'Words here.',
			'picture' => self::lists( 'every-section' )['all-plain']['sections'][0]['picture'],
			// points and buttons default to [] via SectionList::check_section().
		];

		foreach ( [ 'picture_left', 'picture_right' ] as $layout ) {
			$markup = SectionKit::for_look( $look )->section( [ 'layout' => $layout ] + $section );
			if ( is_wp_error( $markup ) ) {
				$this->fail( $markup->get_error_message() );
			}

			$this->assertNotFalse( strpos( $markup, '<img' ), "$layout: image missing from markup" );
			$this->assertNotFalse( strpos( $markup, 'Words here.' ), "$layout: text missing from markup" );
			$this->assertSame(
				'picture_left' === $layout,
				strpos( $markup, '<img' ) < strpos( $markup, 'Words here.' ),
				$layout
			);
		}
	}
}
