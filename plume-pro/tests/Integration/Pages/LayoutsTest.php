<?php
/**
 * Integration tests: the extra page layouts in a real WordPress.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Pages;

use Plume\Extension\Hooks;
use Plume\PageKit\SectionKit;
use Plume\PageMake\PageList;
use Plume\PageMake\PageLooks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedesign;
use Plume\PageMake\PageSource;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Pages\LayoutPicker;
use Plume\Pro\Pages\Layouts;

/**
 * Every layout in every design keeps the section's words, links and pictures, and pages
 * made with one can still be changed and saved.
 */
class LayoutsTest extends \WP_UnitTestCase {

	/**
	 * Colours that no theme changes, so that what a layout draws can be compared over time.
	 */
	private const SURFACES = [
		'plain'  => [
			'bg'     => [ 'hex' => '#ffffff' ],
			'text'   => [ 'hex' => '#222222' ],
			'link'   => [ 'hex' => '#1f5fbf' ],
			'button' => [
				'bg'   => [ 'hex' => '#1f5fbf' ],
				'text' => [ 'hex' => '#ffffff' ],
			],
		],
		'soft'   => [
			'bg'     => [ 'hex' => '#f4f4f4' ],
			'text'   => [ 'hex' => '#222222' ],
			'link'   => [ 'hex' => '#1f5fbf' ],
			'button' => [
				'bg'   => [ 'hex' => '#1f5fbf' ],
				'text' => [ 'hex' => '#ffffff' ],
			],
		],
		'strong' => [
			'bg'     => [ 'hex' => '#222222' ],
			'text'   => [ 'hex' => '#ffffff' ],
			'link'   => [ 'hex' => '#ffffff' ],
			'button' => [
				'bg'   => [ 'hex' => '#ffffff' ],
				'text' => [ 'hex' => '#222222' ],
			],
		],
		'accent' => [
			'bg'     => [ 'hex' => '#1f5fbf' ],
			'text'   => [ 'hex' => '#ffffff' ],
			'link'   => [ 'hex' => '#ffffff' ],
			'button' => [
				'bg'   => [ 'hex' => '#ffffff' ],
				'text' => [ 'hex' => '#222222' ],
			],
		],
	];

	/**
	 * Posts to delete afterwards.
	 *
	 * @var int[]
	 */
	private array $made = [];

	/**
	 * A picture in the media library.
	 *
	 * @var int
	 */
	private int $picture = 0;

	public function set_up(): void {
		parent::set_up();
		add_theme_support( 'align-wide' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->made    = [];
		$this->picture = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $this->picture, '_wp_attached_file', '2026/12/bread.jpg' );
	}

	public function tear_down(): void {
		self::licence( null );
		remove_all_filters( 'plume_pro_page_layouts_enabled' );
		remove_theme_support( 'align-wide' );
		foreach ( $this->made as $id ) {
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Clear draws every layout. The other designs open a page and arrange its cards and pictures
	 * in a way of their own.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function layouts_in_each_design(): array {
		$cases = [];
		foreach ( array_keys( Layouts::ALL ) as $layout ) {
			$looks = preg_match( '/^(pricing|quotes)-/', $layout ) ? SectionKit::LOOKS : [ 'clear' ];
			foreach ( $looks as $look ) {
				$cases[ "{$layout} in {$look}" ] = [ $layout, $look ];
			}
		}

		return $cases;
	}

	/**
	 * @dataProvider layouts_in_each_design
	 *
	 * @param string $layout Layout.
	 * @param string $look   Design.
	 */
	public function test_a_layout_holds_everything_the_section_holds( string $layout, string $look ): void {
		$kit     = SectionKit::for_look( $look );
		$section = $this->section( $layout );

		$built_in = (string) $kit->section( $section );
		$markup   = (string) $kit->section( [ 'variant' => $layout ] + $section );

		$this->assertContains( $layout, LayoutPicker::fitting( $section ), 'The picker offers it for this section.' );
		$this->assertNotSame( $built_in, $markup, 'It is drawn.' );
		$this->assertSame( self::holds( $built_in ), self::holds( $markup ) );
		$this->assertSame( [], preg_grep( '/^(?!core\/)/', self::block_names( $markup ) ) );
		$this->assertNotContains( 'core/html', self::block_names( $markup ) );
	}

	/**
	 * @dataProvider layouts_in_each_design
	 *
	 * @param string $layout Layout.
	 * @param string $look   Design.
	 */
	public function test_an_author_can_save_a_layout_unchanged( string $layout, string $look ): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$markup = (string) SectionKit::for_look( $look )->section( [ 'variant' => $layout ] + $this->section( $layout ) );
		wp_set_current_user( $author );

		$id           = wp_insert_post(
			wp_slash(
				[
					'post_title'   => $layout,
					'post_content' => $markup,
					'post_status'  => 'draft',
					'post_author'  => $author,
				]
			)
		);
		$this->made[] = $id;
		$saved        = get_post( $id )->post_content;

		$this->assertSame( self::block_names( $markup ), self::block_names( $saved ) );
		$this->assertSame( self::holds( $markup ), self::holds( $saved ) );
		$this->assertSame(
			array_column( parse_blocks( $markup ), 'attrs' ),
			array_column( parse_blocks( $saved ), 'attrs' )
		);
	}

	public function test_the_other_designs_arrange_openings_pictures_and_cards_their_own_way(): void {
		foreach ( [ 'hero-split', 'media-point-cards', 'cards-plain' ] as $layout ) {
			foreach ( [ 'magazine', 'mosaic' ] as $look ) {
				$kit = SectionKit::for_look( $look );
				$this->assertSame( $kit->section( $this->section( $layout ) ), $kit->section( [ 'variant' => $layout ] + $this->section( $layout ) ), "{$layout} {$look}" );
			}
		}
	}

	public function test_an_opening_in_a_layout_is_still_the_main_heading(): void {
		foreach ( [ 'hero-picture-over', 'hero-centred-over', 'hero-split' ] as $layout ) {
			$markup = (string) ( new SectionKit() )->page( [ 'sections' => [ [ 'variant' => $layout ] + $this->section( $layout ) ] ], false );

			$this->assertSame( 1, preg_match_all( '/<h1[\s>]/', $markup ), $layout );
		}
	}

	/**
	 * Every section the fixtures hold, in each layout the picker offers for it, is drawn.
	 */
	public function test_the_picker_only_offers_layouts_that_draw(): void {
		foreach ( [ 'every-section', 'pages' ] as $file ) {
			$lists = json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . "/tests/fixtures/page-kit/{$file}.json" ), true );
			array_walk_recursive(
				$lists,
				function ( &$value, $key ): void {
					$value = 'id' === $key ? $this->picture : $value;
				}
			);
			foreach ( $lists as $name => $list ) {
				foreach ( $list['sections'] as $index => $section ) {
					$kit      = new SectionKit();
					$built_in = $kit->section( $section );
					foreach ( LayoutPicker::fitting( $section ) as $layout ) {
						$markup = $kit->section( [ 'variant' => $layout ] + $section );
						$this->assertNotSame( $built_in, $markup, "{$file} {$name} section {$index}: {$layout}" );
					}
				}
			}
		}
	}

	public function test_a_made_page_changes_design_and_back_with_its_layouts(): void {
		$sections = [];
		foreach ( array_keys( Layouts::ALL ) as $layout ) {
			$sections[] = [ 'title' => "About {$layout}" ] + $this->section( $layout );
		}
		add_filter(
			Hooks::PAGE_LAYOUT_CHOICE,
			static function ( array $given ): array {
				foreach ( array_keys( Layouts::ALL ) as $index => $layout ) {
					$given[ $index ]['variant'] = $layout;
				}

				return $given;
			},
			20
		);
		$user = get_current_user_id();
		$id   = PageList::add( $user, 'Every layout', $sections, [] );
		remove_all_filters( Hooks::PAGE_LAYOUT_CHOICE, 20 );
		$this->assertSame( array_keys( Layouts::ALL ), array_column( PageList::get( $id )['sections'], 'variant' ) );

		( new PageMaker() )->make( $id, $user );
		$post_id      = (int) PageList::get( $id )['post_id'];
		$this->made[] = $post_id;
		$content      = get_post( $post_id )->post_content;
		$now          = self::blocks( $content );

		$mosaic = PageRedesign::apply( $now, PageSource::of( $post_id ), PageLooks::settings( 'mosaic' ) );

		$this->assertSame( [], $mosaic['left'] );
		$this->assertSame( count( Layouts::ALL ), $mosaic['plume'] );
		$drawn = self::after( $now, $mosaic );
		$this->assertSame( self::holds( $content ), self::holds( implode( "\n\n", $drawn ) ) );

		// As the editor's route does, so that the page can be read in the design it is now in.
		PageSource::add( $post_id, PageLooks::settings( 'mosaic' ) );
		$back = PageRedesign::apply( $drawn, PageSource::of( $post_id ), PageLooks::settings( 'clear' ) );

		$this->assertSame( [], $back['left'] );
		$this->assertSame( array_map( [ self::class, 'in_order' ], $now ), array_map( [ self::class, 'in_order' ], self::after( $drawn, $back ) ) );
	}

	public function test_a_new_page_gets_layouts_only_with_a_licence(): void {
		$sections = [ $this->section( 'quotes-lead' ), $this->section( 'cards-lead' ), $this->section( 'pricing-stacked' ), $this->section( 'hero-split' ) ];
		$user     = get_current_user_id();
		$variants = static fn( string $id ): array => array_column( PageList::get( $id )['sections'], 'variant' );

		$this->assertSame( [], $variants( PageList::add( $user, 'Bread', $sections, [] ) ), 'No licence.' );

		self::licence( true );
		$titles = [ 'Bread', 'Visit us', 'Prices', 'About', 'Shop', 'Contact' ];
		$chosen = [];
		foreach ( $titles as $title ) {
			$chosen = array_merge( $chosen, $variants( PageList::add( $user, $title, $sections, [] ) ) );
		}
		$this->assertNotEmpty( $chosen, 'Licensed.' );
		$this->assertSame( [], array_diff( $chosen, array_keys( Layouts::ALL ) ) );

		add_filter( 'plume_pro_page_layouts_enabled', '__return_false' );
		foreach ( $titles as $title ) {
			$this->assertSame( [], $variants( PageList::add( $user, $title, $sections, [] ) ), 'Switched off.' );
		}
		remove_all_filters( 'plume_pro_page_layouts_enabled' );

		self::licence( false );
		foreach ( $titles as $title ) {
			$this->assertSame( [], $variants( PageList::add( $user, $title, $sections, [] ) ), 'Licence ended.' );
		}
		$kept = (string) ( new SectionKit() )->section( [ 'variant' => 'quotes-lead' ] + $this->section( 'quotes-lead' ) );
		$this->assertNotSame( ( new SectionKit() )->section( $this->section( 'quotes-lead' ) ), $kept, 'A page made before keeps its layout.' );
	}

	/**
	 * Pages keep a layout's name, and a change of design draws it again to find the words. A
	 * layout that draws differently would leave those pages behind, so a change needs a new name.
	 */
	public function test_what_each_layout_draws_never_changes(): void {
		$drawn = [];
		foreach ( self::layouts_in_each_design() as [ $layout, $look ] ) {
			$markup = (string) SectionKit::for_look( $look )->with_surfaces( self::SURFACES )->section( [ 'variant' => $layout ] + $this->section( $layout ) );
			$markup = str_replace( [ (string) wp_get_attachment_image_url( $this->picture, 'large' ), "wp-image-{$this->picture}", "\"id\":{$this->picture}," ], [ 'PICTURE', 'wp-image-0', '"id":0,' ], $markup );

			$drawn[ "{$layout} {$look}" ] = md5( $markup );
		}

		$this->assertSame( self::fingerprints(), $drawn );
	}

	/**
	 * The fingerprint of what each layout draws in each design. Add to it; never change a line.
	 *
	 * @return array<string, string>
	 */
	private static function fingerprints(): array {
		return [
			'hero-picture-over clear'       => 'eef9462aeef9a3a48fd5fdc486434f08',
			'hero-centred-over clear'       => '8271d8afc7b8a70e70b49c3832f9343a',
			'hero-split clear'              => '9b39108f7bd44c8c60d5b3629616f7c3',
			'media-picture-over clear'      => '07bfb85e49c8cfed4ceecc48984191d9',
			'media-point-boxes clear'       => '20957cc6e5fd4a1877794b287e770279',
			'media-point-cards clear'       => 'f69887dbacb8a9df42dae0c9354395ac',
			'cards-rows clear'              => 'dbfd35227fd9a60f8453486827e558c5',
			'cards-side clear'              => '61289c4ad97d105bc70c4a53dba9b81d',
			'cards-plain clear'             => '5987b85563fe4590008a724b3f357e9c',
			'cards-lead clear'              => 'ef0765a31f75adc9501e20d3c4925194',
			'pricing-side clear'            => '2ab19c66fd0e451d290866a5ce59e70b',
			'pricing-side magazine'         => '048204ade8bc5c2196fef6e819c8132d',
			'pricing-side mosaic'           => '816571720b84258a48c832478802a627',
			'pricing-stacked clear'         => 'cb854b8c163a00d6c7b78e7979aaf8a3',
			'pricing-stacked magazine'      => '9e479bf7345e71dcb3a9e603fcb9c25f',
			'pricing-stacked mosaic'        => '6f4c7fa4d0165b27be8a4b7555292f77',
			'pricing-featured-top clear'    => 'eca7e313e7aea60d36d3648d03921b16',
			'pricing-featured-top magazine' => '1bf8f033711451aa723831d7f2a8a991',
			'pricing-featured-top mosaic'   => '6d44ba4100fde1931faeed732a5368e4',
			'quotes-large clear'            => '6a972406d52a5e875b3cbd20bd1a6fc2',
			'quotes-large magazine'         => 'dc0a8e16dd610885cf8f3996e9db32b3',
			'quotes-large mosaic'           => '798889eab91798d10cee648cada775f9',
			'quotes-grid clear'             => '95d68b01cd0e4ae67dad51e424314e28',
			'quotes-grid magazine'          => '57af558972bfe24771f228957a1b7569',
			'quotes-grid mosaic'            => '70064a7b6e5ca31d2e1e245b73b41c6a',
			'quotes-lead clear'             => 'a142e01950f65eafd18c738ef16e3415',
			'quotes-lead magazine'          => '6d4060717ea5c2351bd75f53cfafadad',
			'quotes-lead mosaic'            => '2cc95368cd19c90441b6af57699d437e',
		];
	}

	/**
	 * A section as a model might send it, one that suits the layout.
	 *
	 * @param string $layout Layout.
	 * @return array<string, mixed>
	 */
	private function section( string $layout ): array {
		$picture = [
			'id'  => $this->picture,
			'alt' => 'A loaf on a board',
		];
		$buttons = [
			[
				'label' => 'Order now',
				'link'  => '/order',
			],
			[
				'label' => 'See the shop',
				'link'  => '/shop',
			],
		];
		$items   = static fn( int $count ): array => array_map(
			static fn( int $i ): array => [
				'title' => "Name {$i}",
				'text'  => "Words about number {$i}, with [a link](/item-{$i}).",
			],
			range( 1, $count )
		);
		$hero    = [
			'type'    => 'hero',
			'tone'    => 'plain',
			'title'   => 'Fresh bread every morning',
			'detail'  => 'Fernhollow bakery',
			'text'    => 'Baked before six. See [our story](/story).',
			'buttons' => $buttons,
		];
		$media   = [
			'type'    => 'media',
			'tone'    => 'soft',
			'title'   => 'How we bake',
			'text'    => 'Slowly, with our own starter.',
			'points'  => [ 'A long rise', 'Stone oven', 'No [additives](/why)' ],
			'buttons' => $buttons,
		];
		$cards   = static fn( int $count ): array => [
			'type'  => 'cards',
			'tone'  => 'plain',
			'title' => 'What we bake',
			'text'  => 'Every day but Monday.',
			'items' => $items( $count ),
		];
		$plans   = static function ( int $count, ?int $featured ) use ( $buttons ): array {
			$plans = [];
			for ( $i = 0; $i < $count; $i++ ) {
				$plans[] = [
					'title'    => "Plan {$i}",
					'text'     => "For {$i} loaves a week.",
					'detail'   => "£{$i}5",
					'points'   => [ 'Collected', 'Or [delivered](/delivery)' ],
					'buttons'  => [ $buttons[0] ],
					'featured' => $featured === $i,
				];
			}

			return [
				'type'  => 'pricing',
				'tone'  => 'soft',
				'title' => 'Bread club',
				'text'  => 'Stop whenever you like.',
				'items' => $plans,
			];
		};
		$quotes  = static fn( int $count ): array => [
			'type'  => 'quotes',
			'tone'  => 'plain',
			'title' => 'What people say',
			'items' => array_map(
				static fn( int $i ): array => [
					'title'  => "Person {$i}",
					'text'   => "The best loaf number {$i} in town.",
					'detail' => 'Regular',
				],
				range( 1, $count )
			),
		];

		return match ( $layout ) {
			'hero-picture-over', 'hero-centred-over' => $hero + [
				'picture' => $picture,
				'layout'  => 'picture_right',
			],
			'hero-split'                             => $hero,
			'media-picture-over', 'media-point-boxes' => $media + [
				'picture' => $picture,
				'layout'  => 'picture_left',
			],
			'media-point-cards'                      => $media,
			'cards-rows'                             => [
				'items' => array_map( static fn( array $item ): array => $item + [ 'picture' => $picture ], $items( 3 ) ),
			] + $cards( 3 ),
			'cards-side'                             => $cards( 4 ),
			'cards-plain'                            => $cards( 3 ),
			'cards-lead'                             => $cards( 5 ),
			'pricing-side'                           => $plans( 1, 0 ),
			'pricing-stacked'                        => $plans( 2, 1 ),
			'pricing-featured-top'                   => $plans( 3, 1 ),
			'quotes-large'                           => $quotes( 1 ),
			'quotes-grid'                            => $quotes( 4 ),
			'quotes-lead'                            => $quotes( 3 ),
		};
	}

	/**
	 * Stand in for a licence, or take the stand-in away.
	 *
	 * @param bool|null $paying Whether it is paid for; null for no licence set up at all.
	 */
	private static function licence( ?bool $paying ): void {
		$sdk = null;
		if ( null !== $paying ) {
			$sdk         = ( new \ReflectionClass( LicenceStandIn::class ) )->newInstanceWithoutConstructor();
			$sdk->paying = $paying;
		}
		( new \ReflectionProperty( Freemius::class, 'instance' ) )->setValue( null, $sdk );
	}

	/**
	 * What a section holds whatever its layout: its words, the places it links to and its pictures.
	 *
	 * @param string $markup Block markup.
	 * @return array<string, string[]>
	 */
	private static function holds( string $markup ): array {
		$words = preg_split( '/\s+/u', html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $markup ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY );
		preg_match_all( '/\shref="([^"]*)"/', $markup, $links );
		preg_match_all( '/<img\b[^>]*?\ssrc="([^"]*)"/', $markup, $images );
		preg_match_all( '/<img\b[^>]*?\salt="([^"]*)"/', $markup, $alts );
		$lists = [
			'words'    => $words,
			'links'    => $links[1],
			'pictures' => array_merge( $images[1], $alts[1] ),
		];
		foreach ( $lists as &$list ) {
			sort( $list );
		}

		return $lists;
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

	/**
	 * A page's top-level blocks.
	 *
	 * @param string $content Page content.
	 * @return string[]
	 */
	private static function blocks( string $content ): array {
		return array_values(
			array_map(
				'serialize_block',
				array_filter( parse_blocks( $content ), static fn( array $block ): bool => null !== $block['blockName'] )
			)
		);
	}

	/**
	 * Markup with every block's settings in one order, which a change of design does not keep.
	 *
	 * @param string $markup Block markup.
	 * @return string
	 */
	private static function in_order( string $markup ): string {
		$sort = static function ( array $blocks ) use ( &$sort ): array {
			foreach ( $blocks as &$block ) {
				ksort( $block['attrs'] );
				$block['innerBlocks'] = $sort( $block['innerBlocks'] );
			}

			return $blocks;
		};

		return serialize_blocks( $sort( parse_blocks( $markup ) ) );
	}

	/**
	 * The page once a change of design is applied.
	 *
	 * @param string[]             $blocks Blocks.
	 * @param array<string, mixed> $answer From PageRedesign::apply().
	 * @return string[]
	 */
	private static function after( array $blocks, array $answer ): array {
		return array_map( static fn( array $one ): string => $one['markup'] ?? $blocks[ $one['from'] ], $answer['sections'] );
	}
}
