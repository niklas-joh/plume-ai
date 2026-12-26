<?php
/**
 * Adding a section to a page, and swapping one for another layout.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\BlockTree;
use Plume\PageEdit\PageChanges;
use Plume\PageEdit\SectionChange;
use Plume\PageKit\SectionKit;
use Plume\PageKit\ThemeColours;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Real WordPress, and pages built by the section kit.
 *
 * @group integration
 */
class SectionChangeTest extends IntegrationTestCase {

	/**
	 * The filter that stands in for a theme's own theme.json.
	 *
	 * @var callable|null
	 */
	private $theme;

	public function tearDown(): void {
		if ( $this->theme ) {
			remove_filter( 'wp_theme_json_data_theme', $this->theme );
			wp_clean_theme_json_cache();
		}
		parent::tearDown();
	}

	/**
	 * A theme with a light page, a see-through tint and, when given, a writing width.
	 */
	private function theme_with( string $width = '', bool $pads_the_page = false ): void {
		$palette = [];
		foreach ( [ 'base' => '#fcfcfc', 'contrast' => '#111111', 'mist' => '#0a0a0a08', 'smoke' => '#0a0a0a33' ] as $slug => $colour ) {
			$palette[] = [
				'slug'  => $slug,
				'name'  => $slug,
				'color' => $colour,
			];
		}
		$settings = [ 'color' => [ 'palette' => $palette ] ];
		if ( '' !== $width ) {
			$settings['layout'] = [ 'contentSize' => $width ];
		}
		if ( $pads_the_page ) {
			$settings['useRootPaddingAwareAlignments'] = true;
		}
		$this->theme = static fn( $data ) => $data->update_with(
			[
				'version'  => 3,
				'settings' => $settings,
				'styles'   => [
					'color' => [
						'background' => 'var:preset|color|base',
						'text'       => 'var:preset|color|contrast',
					],
				],
			]
		);
		add_filter( 'wp_theme_json_data_theme', $this->theme );
		wp_clean_theme_json_cache();
	}

	/** A section made by hand in the editor, on the theme's see-through tint. */
	private const BY_HAND = '<!-- wp:group {"backgroundColor":"mist","layout":{"type":"constrained"}} -->
<div class="wp-block-group has-mist-background-color has-background"><!-- wp:heading -->
<h2 class="wp-block-heading">Christmas orders</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Order by the 18th.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->';

	/** What is written for a section added after the hand-made one. */
	private function added_after_by_hand( array $section, string $look = SectionKit::AS_PAGE ): string {
		$result = PageChanges::apply(
			self::BY_HAND,
			[
				[
					'op'      => 'add_section',
					'after'   => self::number( self::BY_HAND, 'Christmas orders' ),
					'section' => $section,
				],
			],
			false,
			$look
		);
		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result['sections'][1]['markup'];
	}

	public function test_a_background_counts_as_the_tone_it_looks_like(): void {
		$this->theme_with();
		$tone = static fn( string $attrs ): ?string => SectionChange::tone(
			BlockTree::parse( "<!-- wp:group {$attrs} -->\n<div class=\"wp-block-group\"></div>\n<!-- /wp:group -->" )[0],
			ThemeColours::surfaces()
		);

		$this->assertSame( 'soft', $tone( '{"backgroundColor":"mist"}' ) );
		$this->assertSame( 'soft', $tone( '{"style":{"color":{"background":"#0a0a0a08"}}}' ) );
		$this->assertSame( 'soft', $tone( '{"style":{"color":{"background":"rgba(10, 10, 10, 0.03)"}}}' ) );
		$this->assertSame( 'plain', $tone( '{"style":{"color":{"background":"#ffffff"}}}' ) );
		// Neither the page nor a light tint: left as a colour of its own.
		$this->assertNull( $tone( '{"backgroundColor":"smoke"}' ) );
		$this->assertNull( $tone( '{"style":{"color":{"background":"#aa0000"}}}' ) );
		$this->assertNull( $tone( '{"style":{"color":{"background":"rgba(10,10,10,7)"}}}' ) );
		$this->assertNull( $tone( '{"backgroundColor":"not-in-the-theme"}' ) );
	}

	public function test_a_soft_section_added_beside_a_hand_made_tint_is_told_apart_from_it(): void {
		$this->theme_with( '640px' );

		$added = $this->added_after_by_hand( self::section( 'Gift vouchers', 'Any amount.', 'soft' ) );

		$this->assertSame( [ 'soft', 'plain' ], self::tones( self::BY_HAND . "\n\n" . $added ) );
	}

	public function test_a_section_added_to_a_hand_made_page_takes_the_theme_width_and_text_sizes(): void {
		$this->theme_with( '640px' );
		$section = self::section( 'Gift vouchers', 'Any amount.' );

		$as_page = $this->added_after_by_hand( $section );
		$this->assertStringContainsString( '"layout":{"type":"constrained"}', $as_page );
		$this->assertStringNotContainsString( 'contentSize', $as_page );
		$this->assertStringNotContainsString( 'font-size', $as_page );
		$this->assertStringNotContainsString( 'fontSize', $as_page );

		// A page Plume made keeps its look.
		$made = $this->added_after_by_hand( $section, 'clear' );
		$this->assertStringContainsString( '"contentSize":"760px"', $made );
		$this->assertStringContainsString( 'font-size:clamp(', $made );
	}

	public function test_a_wide_section_stays_wide_and_an_opening_keeps_its_main_heading_size(): void {
		$this->theme_with( '640px' );
		$cards = $this->added_after_by_hand(
			[
				'type'  => 'cards',
				'tone'  => 'plain',
				'title' => 'What we bake',
				'text'  => 'Fresh each day.',
				'items' => [
					[
						'title' => 'Bread',
						'text'  => 'Sourdough.',
					],
					[
						'title' => 'Buns',
						'text'  => 'Cinnamon.',
					],
				],
			]
		);
		$this->assertStringContainsString( '"contentSize":"1140px"', $cards );
		$this->assertSame( 1, substr_count( $cards, 'contentSize' ), 'The words above the cards take the theme width.' );
		$this->assertStringNotContainsString( 'font-size:clamp(', $cards );

		$opening = $this->added_after_by_hand(
			[
				'type'  => 'hero',
				'tone'  => 'plain',
				'title' => 'Harbour Bakery',
				'text'  => 'Bread every morning.',
			]
		);
		$this->assertSame( 1, substr_count( $opening, 'font-size' ) );

		$closing = $this->added_after_by_hand(
			[
				'type'  => 'call_to_action',
				'tone'  => 'plain',
				'title'   => 'Order today',
				'text'    => 'Ask at the counter.',
				'buttons' => [
					[
						'label' => 'How to order',
						'link'  => 'https://example.com/order',
					],
				],
			]
		);
		$this->assertStringNotContainsString( 'font-size', $closing );
	}

	public function test_the_sides_are_left_to_a_theme_that_pads_its_pages(): void {
		$section = self::section( 'Gift vouchers', 'Any amount.' );

		$this->theme_with( '640px' );
		$this->assertStringContainsString( 'padding-left', $this->added_after_by_hand( $section ) );

		remove_filter( 'wp_theme_json_data_theme', $this->theme );
		$this->theme_with( '640px', true );
		$added = $this->added_after_by_hand( $section );
		$this->assertStringContainsString( 'padding-top', $added );
		$this->assertStringNotContainsString( 'padding-left', $added );
		$this->assertStringNotContainsString( 'padding-right', $added );
		$this->assertStringContainsString( 'padding-left', $this->added_after_by_hand( $section, 'clear' ) );
	}

	public function test_a_theme_with_no_writing_width_keeps_the_kit_width(): void {
		$this->theme_with();

		$added = $this->added_after_by_hand( self::section( 'Gift vouchers', 'Any amount.' ) );

		$this->assertStringContainsString( '"contentSize":"760px"', $added );
	}

	private const PAGE = [
		[
			'type'  => 'hero',
			'tone'  => 'plain',
			'title' => 'Harbour Bakery',
			'text'  => 'Bread every morning.',
		],
		[
			'type'  => 'text',
			'tone'  => 'soft',
			'title' => 'Visit us',
			'text'  => 'Ring 020 7946 0018 or write to hello@example.com before 4.30.',
		],
		[
			'type'  => 'text',
			'tone'  => 'plain',
			'title' => 'Our story',
			'text'  => 'We started with one oven.',
		],
	];

	private static function page( bool $theme_shows_title = true ): string {
		return ( new SectionKit() )->page( [ 'sections' => self::PAGE ], $theme_shows_title );
	}

	private static function section( string $title, string $text, string $tone = 'plain' ): array {
		return [
			'type'  => 'text',
			'tone'  => $tone,
			'title' => $title,
			'text'  => $text,
		];
	}

	/** The part number of the section whose heading reads as given. */
	private static function number( string $content, string $heading ): int {
		$section = 0;
		foreach ( \Plume\PageEdit\PageParts::of( $content, BlockTree::parse( $content ) ) as $part ) {
			if ( null !== $part['section'] ) {
				$section = $part['part'];
			}
			if ( 'core/heading' === $part['type'] || 'heading' === $part['type'] ) {
				$node = $part['node'];
				if ( str_contains( substr( $content, $node['start'], $node['end'] - $node['start'] ), ">{$heading}<" ) ) {
					return $section;
				}
			}
		}
		self::fail( "No section headed $heading." );
	}

	public function test_a_section_is_added_after_another_and_nothing_else_changes(): void {
		$page   = self::page();
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'add_section',
					'after'   => self::number( $page, 'Visit us' ),
					'section' => self::section( 'Opening hours', 'Monday to Friday.' ),
				],
			]
		);

		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertCount( 4, $result['sections'] );
		$this->assertSame( [ 0, 1, null, 2 ], array_column( $result['sections'], 'from' ) );
		$this->assertStringContainsString( 'Opening hours', $result['sections'][2]['markup'] );
		$this->assertNull( $result['sections'][0]['markup'] );
		foreach ( parse_blocks( $page ) as $block ) {
			$this->assertStringContainsString( serialize_block( $block ), $result['content'] );
		}
		$this->assertLessThan( strpos( $result['content'], 'Our story' ), strpos( $result['content'], 'Opening hours' ) );
		$this->assertSame( 'add_section', $result['changes'][0]['op'] );
		$this->assertSame( "Opening hours\nMonday to Friday.", $result['changes'][0]['after'] );
	}

	public function test_a_section_can_be_added_first(): void {
		$page   = self::page();
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'add_section',
					'before'  => self::number( $page, 'Harbour Bakery' ),
					'section' => self::section( 'Closed on Monday', 'Back on Tuesday & Friday.' ),
				],
			]
		);

		$this->assertSame( [ null, 0, 1, 2 ], array_column( $result['sections'], 'from' ) );
		$this->assertStringStartsWith( '<!-- wp:group', $result['content'] );
		$this->assertLessThan( strpos( $result['content'], 'Harbour Bakery' ), strpos( $result['content'], 'Closed on Monday' ) );
		$this->assertSame( "Closed on Monday\nBack on Tuesday & Friday.", $result['changes'][0]['after'] );
	}

	/** The background tone of each section, top to bottom. */
	private static function tones( string $content ): array {
		$surfaces = ThemeColours::surfaces();

		return array_map(
			static fn( array $node ): ?string => SectionChange::tone( $node, $surfaces ),
			BlockTree::parse( $content )
		);
	}

	public function test_an_added_section_does_not_run_into_a_neighbour_and_a_swap_keeps_the_tone_asked_for(): void {
		$page    = self::page();
		$swapped = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'swap_section',
					'part'    => self::number( $page, 'Our story' ),
					'section' => self::section( 'Our story', 'One oven.', 'soft' ),
				],
			]
		);
		$added   = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'add_section',
					'after'   => self::number( $page, 'Our story' ),
					'section' => self::section( 'Orders', 'By Friday.' ),
				],
				[
					'op'      => 'add_section',
					'after'   => self::number( $page, 'Our story' ),
					'section' => self::section( 'Parking', 'Behind the shop.' ),
				],
			]
		);

		$this->assertSame( [ 'plain', 'soft', 'soft' ], self::tones( $swapped['content'] ) );
		$this->assertSame( [ 'plain', 'soft', 'plain', 'soft', 'plain' ], self::tones( $added['content'] ) );
	}

	public function test_a_section_between_both_backgrounds_keeps_the_one_asked_for(): void {
		$this->assertSame( 'soft', SectionChange::set_apart( [ 'tone' => 'soft' ], 'soft', 'plain' )['tone'] );
		$this->assertSame( 'accent', SectionChange::set_apart( [ 'tone' => 'accent' ], 'accent', null )['tone'] );
		// What is not a tone is left for the section check to refuse.
		$this->assertSame( [ 'soft' ], SectionChange::set_apart( [ 'tone' => [ 'soft' ] ], 'plain', null )['tone'] );
	}

	public function test_swapping_lists_what_the_new_section_no_longer_holds(): void {
		$page   = self::page();
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'swap_section',
					'part'    => self::number( $page, 'Visit us' ),
					'section' => self::section( 'Come and see us', 'Write to hello@example.com any day.', 'soft' ),
				],
			]
		);

		$this->assertSame( [ 0, null, 2 ], array_column( $result['sections'], 'from' ) );
		$this->assertStringNotContainsString( 'Visit us', $result['content'] );
		$this->assertSame( [ '020 7946 0018', '4.30' ], $result['changes'][0]['gone'] );
		$this->assertStringContainsString( 'Ring 020', $result['changes'][0]['before'] );
	}

	public function test_a_link_lost_by_a_swap_is_listed(): void {
		$page   = self::page() . "\n\n<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p><a href=\"https://example.com/menu\">Our menu</a></p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->";
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'swap_section',
					'part'    => self::number( $page, 'Our story' ) + 3,
					'section' => self::section( 'Menu', 'Bread and buns.' ),
				],
			]
		);

		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertContains( 'https://example.com/menu', $result['addresses']['removed'] );
	}

	public function test_the_main_heading_stays_one_when_its_section_is_swapped(): void {
		$page   = self::page( false );
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'swap_section',
					'part'    => self::number( $page, 'Harbour Bakery' ),
					'section' => self::section( 'Harbour Bakery', 'Fresh from six.' ),
				],
			]
		);

		$this->assertSame( 1, substr_count( $result['content'], '<h1' ) );
	}

	public static function unswappable(): array {
		return [
			'a video'     => [ "<!-- wp:video -->\n<figure class=\"wp-block-video\"><video controls src=\"https://example.com/a.mp4\"></video></figure>\n<!-- /wp:video -->" ],
			'a shortcode' => [ "<!-- wp:shortcode -->\n[contact-form-7 id=\"1\"]\n<!-- /wp:shortcode -->" ],
			'an embed'    => [ "<!-- wp:embed {\"url\":\"https://example.com/x\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nhttps://example.com/x\n</div></figure>\n<!-- /wp:embed -->" ],
		];
	}

	/**
	 * @dataProvider unswappable
	 */
	public function test_a_section_holding_something_a_layout_cannot_carry_stays( string $block ): void {
		$page   = "<!-- wp:group -->\n<div class=\"wp-block-group\">{$block}</div>\n<!-- /wp:group -->";
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'swap_section',
					'part'    => 1,
					'section' => self::section( 'New', 'Words.' ),
				],
			]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'plume_page_locked', $result->get_error_code() );
	}

	public function test_nothing_is_added_to_a_locked_template(): void {
		$page   = self::page();
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'add_section',
					'after'   => 1,
					'section' => self::section( 'New', 'Words.' ),
				],
			],
			true
		);

		$this->assertWPError( $result );
	}

	public function test_words_inside_a_swapped_section_cannot_change_in_the_same_go(): void {
		$page    = self::page();
		$visit   = self::number( $page, 'Visit us' );
		$result  = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'swap_section',
					'part'    => $visit,
					'section' => self::section( 'New', 'Words.' ),
				],
				[
					'op'   => 'text',
					'part' => $visit + 1,
					'text' => 'Changed',
				],
			]
		);

		$this->assertWPError( $result );
	}

	public function test_a_contact_form_and_a_photo_go_in_as_new_sections(): void {
		// There is no undefining it: from here on the process has Contact Form 7.
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		wp_set_current_user( self::$editor_user_id );
		$form  = self::factory()->post->create(
			[
				'post_type'  => 'wpcf7_contact_form',
				'post_title' => 'Say hello',
			]
		);
		$photo = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $photo, '_wp_attached_file', '2026/12/door.jpg' );

		$result = PageChanges::apply(
			self::page(),
			[
				[
					'op'      => 'add_section',
					'after'   => 1,
					'section' => [
						'type'  => 'form',
						'tone'  => 'plain',
						'title' => 'Write to us',
						'form'  => $form,
					],
				],
				[
					'op'      => 'add_section',
					'after'   => 1,
					'section' => [
						'type'    => 'media',
						'tone'    => 'plain',
						'title'   => 'Our door',
						'text'    => 'Come in.',
						'picture' => [
							'id'  => $photo,
							'alt' => 'The bakery door',
						],
					],
				],
			]
		);

		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertStringContainsString( "[contact-form-7 id=\"{$form}\"]", $result['content'] );
		$this->assertStringContainsString( 'door.jpg', $result['content'] );
		$this->assertStringContainsString( 'The bakery door', $result['content'] );
		// Two added after the same section stay in the order they were asked in.
		$this->assertLessThan( strpos( $result['content'], 'Our door' ), strpos( $result['content'], 'Write to us' ) );
	}

	public function test_a_figure_inside_a_longer_one_is_not_the_same_figure(): void {
		$this->assertSame( [ '£5', '5' ], SectionChange::gone( 'Entry £5, open 5 years', 'Entry £50, open 15 years', [] ) );
		$this->assertSame( [ '4.30' ], SectionChange::gone( 'Until 4.30', 'Until 14.30', [] ) );
		$this->assertSame( [], SectionChange::gone( 'Ring 020 7946 0018 about the £5 offer.', 'The £5 offer: (020) 7946-0018.', [] ) );
		$this->assertSame( [], SectionChange::gone( 'Ring 020 7946 0018', 'Ring us', [ 'tel:02079460018' ] ) );
	}

	public function test_a_section_the_kit_cannot_build_is_refused(): void {
		$page   = self::page();
		$result = PageChanges::apply(
			$page,
			[
				[
					'op'      => 'add_section',
					'after'   => 1,
					'section' => [ 'type' => 'marquee' ],
				],
			]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'plume_page_bad_change', $result->get_error_code() );
	}
}
