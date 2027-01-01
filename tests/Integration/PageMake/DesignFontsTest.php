<?php
/**
 * A design's own fonts, and a page without the theme's header and footer.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\DB\Schema;
use Plume\PageMake\DesignFonts;
use Plume\PageMake\PageDesigner;
use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageTools;
use Plume\PageMake\ThemePages;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * What a person leaves to the design is added through WordPress itself, so the page keeps it.
 */
class DesignFontsTest extends IntegrationTestCase {

	/**
	 * Who may add fonts and templates.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * The fake service's next answer.
	 *
	 * @var array<string, mixed>
	 */
	private array $reply = [];

	/**
	 * Requests the fake service was sent.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $calls = [];

	/**
	 * Font files asked for.
	 *
	 * @var string[]
	 */
	private array $fetched = [];

	/**
	 * What a font address gives back.
	 *
	 * @var string
	 */
	private string $file = 'wOF2 a font';

	/**
	 * The theme before a test switched it.
	 *
	 * @var string
	 */
	private string $theme = '';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Schema::create_tables();
	}

	public function setUp(): void {
		parent::setUp();
		if ( ! is_wp_version_compatible( '7.0' ) ) {
			$this->markTestSkipped( 'Blocks hold their own CSS from WordPress 7.0.' );
		}
		$this->theme = get_stylesheet();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$this->reply   = [];
		$this->calls   = [];
		$this->fetched = [];
		$this->file    = 'wOF2 a font';
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
		$this->collection(
			[
				self::family( 'Lora', 'lora', 'serif' ),
				self::family( 'Karla', 'karla', 'sans-serif' ),
				self::family( 'Elsewhere', 'elsewhere', 'serif', 'https://fonts.example.com/' ),
			]
		);
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		switch_theme( $this->theme );
		wp_unregister_font_collection( 'google-fonts' );
		_wp_register_default_font_collections();
		foreach ( (array) glob( wp_get_font_dir()['path'] . '/{lora,karla,elsewhere}-*', GLOB_BRACE ) as $file ) {
			wp_delete_file( $file );
		}
		parent::tearDown();
	}

	/**
	 * The managed service and Google Fonts.
	 *
	 * @param mixed                $preempt Unused.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Address.
	 * @return array<string, mixed>
	 */
	public function service( $preempt, array $args, string $url ): array {
		$body = '{}';
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			$this->calls[] = (array) json_decode( (string) $args['body'], true );
			$body          = (string) wp_json_encode( $this->reply );
		} elseif ( str_ends_with( $url, '.woff2' ) ) {
			$this->fetched[] = $url;
			file_put_contents( $args['filename'], $this->file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$body = '';
		}

		return [
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => $body,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * Stand a short list in for Google Fonts.
	 *
	 * @param array<int, array<string, mixed>> $families Families.
	 */
	private function collection( array $families ): void {
		wp_unregister_font_collection( 'google-fonts' );
		wp_register_font_collection(
			'google-fonts',
			[
				'name'          => 'Google Fonts',
				'font_families' => $families,
			]
		);
	}

	/**
	 * One family as the collection lists it.
	 *
	 * @param string $name Name.
	 * @param string $slug Slug.
	 * @param string $kind Fallback.
	 * @param string $host Where its files are.
	 * @return array<string, mixed>
	 */
	private static function family( string $name, string $slug, string $kind, string $host = 'https://fonts.gstatic.com/' ): array {
		$faces = [];
		foreach ( [ '400', '700', '900' ] as $weight ) {
			$faces[] = [
				'fontFamily' => $name,
				'fontStyle'  => 'normal',
				'fontWeight' => $weight,
				'src'        => "{$host}{$slug}-{$weight}.woff2",
			];
		}

		return [
			'font_family_settings' => [
				'name'       => $name,
				'slug'       => $slug,
				'fontFamily' => "\"{$name}\", {$kind}",
				'fontFace'   => $faces,
			],
		];
	}

	/**
	 * The person's own global styles as stored.
	 *
	 * @return array<string, mixed>
	 */
	private static function styles(): array {
		return (array) json_decode( (string) get_post_field( 'post_content', \WP_Theme_JSON_Resolver::get_user_global_styles_post_id(), 'raw' ), true );
	}

	/**
	 * The slugs of the fonts switched on.
	 *
	 * @return string[]
	 */
	private static function switched_on(): array {
		return array_column( self::styles()['settings']['typography']['fontFamilies']['custom'] ?? [], 'slug' );
	}

	/**
	 * Files kept for the faces in the library.
	 *
	 * @return string[]
	 */
	private static function kept_files(): array {
		return (array) glob( wp_get_font_dir()['path'] . '/{lora,karla,elsewhere}-*', GLOB_BRACE );
	}

	public function test_a_new_font_is_kept_on_the_site_and_switched_on_beside_what_was_there(): void {
		$id = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		wp_update_post(
			[
				'ID'           => $id,
				'post_content' => wp_slash(
					(string) wp_json_encode(
						[
							'version'                     => 3,
							'isGlobalStylesUserThemeJSON' => true,
							'settings'                    => [
								'typography' => [
									'fontFamilies' => [
										'custom' => [
											[
												'name'       => 'Mine',
												'slug'       => 'mine',
												'fontFamily' => 'serif',
											],
										],
									],
								],
							],
							'styles'                      => [
								'css'   => '.mine{color:red}',
								'color' => [ 'background' => '#fefefe' ],
							],
						]
					)
				),
			]
		);
		wp_clean_theme_json_cache();

		$slugs = DesignFonts::add(
			[
				'heading' => 'Lora',
				'body'    => 'karla',
			]
		);

		$this->assertSame(
			[
				'heading' => 'lora',
				'body'    => 'karla',
			],
			$slugs
		);
		$this->assertSame( [ 'mine', 'lora', 'karla' ], self::switched_on() );
		$this->assertSame( '.mine{color:red}', self::styles()['styles']['css'] );
		$this->assertSame( '#fefefe', self::styles()['styles']['color']['background'] );
		// Regular and bold only, each served from this site.
		$this->assertCount( 4, self::kept_files() );
		$faces = self::styles()['settings']['typography']['fontFamilies']['custom'][1]['fontFace'];
		$this->assertStringStartsWith( wp_get_font_dir()['baseurl'], $faces[0]['src'] );
	}

	public function test_removing_a_font_in_the_library_removes_its_files(): void {
		DesignFonts::add( [ 'heading' => 'Lora' ] );
		$family = get_posts(
			[
				'post_type' => 'wp_font_family',
				'name'      => 'lora',
				'fields'    => 'ids',
			]
		)[0];

		$this->rest_do( 'DELETE', "/wp/v2/font-families/{$family}", [ 'force' => true ] );

		$this->assertSame( [], self::kept_files() );
	}

	public function test_a_font_the_site_already_has_is_used_as_it_is(): void {
		DesignFonts::add( [ 'heading' => 'Lora' ] );
		$this->fetched = [];

		$this->assertSame( [ 'body' => 'lora' ], DesignFonts::add( [ 'body' => 'LORA' ] ) );
		$this->assertSame( [], $this->fetched );
		$this->assertSame( [ 'lora' ], self::switched_on() );
	}

	public function test_only_a_font_file_from_google_is_taken(): void {
		$this->assertSame( [], DesignFonts::add( [ 'heading' => 'Elsewhere' ] ) );
		$this->assertSame( [], $this->fetched );

		$this->file = '<?php echo 1;';
		$this->assertSame( [], DesignFonts::add( [ 'heading' => 'Lora' ] ) );

		$this->assertSame( [], self::kept_files() );
		$this->assertSame( [], self::switched_on() );
		$this->assertSame( [], get_posts( [ 'post_type' => 'wp_font_family' ] ) );
	}

	/**
	 * Keep a page and ask for its design.
	 *
	 * @param array<string, mixed> $flags REST flags.
	 * @param array<string, mixed> $extra Added to the design the AI gives.
	 * @return array{0: string, 1: \WP_REST_Response}
	 */
	private function designed( array $flags, array $extra = [] ): array {
		$id          = ( new PageTools() )->plan(
			[
				'title'    => 'Opening hours',
				'analysis' => 'A page.',
				'sections' => [
					[
						'type'  => 'hero',
						'tone'  => 'plain',
						'title' => 'Come and see us',
						'text'  => 'We are open every weekday.',
					],
				],
				'to_check' => [],
			],
			get_current_user_id()
		)['id'];
		$this->reply = [
			'tool_calls'      => [
				[
					'id'        => 'call_design',
					'name'      => 'design_page',
					'arguments' => $extra + [
						'every'    => [ 'all' => '& .pl-title{font-family:var(--pl-heading-font);letter-spacing:0}' ],
						'sections' => [ [ 'all' => 'font-family:var(--pl-body-font)' ] ],
					],
				],
			],
			'credits_charged' => 9,
		];

		return [
			$id,
			$this->rest_do(
				'POST',
				"/plume/v1/pages/{$id}/design",
				[ 'style' => PageDesigner::SURPRISE ] + $flags
			),
		];
	}

	/**
	 * A block comment writes `--` as an escape.
	 *
	 * @param \WP_Post $post The page.
	 * @return string
	 */
	private static function read( \WP_Post $post ): string {
		return str_replace( '\u002d\u002d', '--', $post->post_content );
	}

	/**
	 * Make the kept page.
	 *
	 * @param string $id List ID.
	 * @return \WP_Post
	 */
	private function made( string $id ): \WP_Post {
		( new PageMaker() )->make( $id, get_current_user_id() );

		return get_post( (int) PageList::get( $id )['post_id'] );
	}

	public function test_a_page_designed_with_new_fonts_uses_them_as_the_sites_own(): void {
		[ $id, $response ] = $this->designed(
			[ 'keep_fonts' => false ],
			[
				'fonts' => [
					'heading' => 'Lora',
					'body'    => 'Karla',
				],
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'notice', $response->get_data() );
		$content = self::read( $this->made( $id ) );
		$this->assertStringContainsString( 'var(--wp--preset--font-family--lora)', $content );
		$this->assertStringContainsString( '"fontFamily":"karla"', $content );
		$this->assertStringNotContainsString( '--pl-heading-font', $content );
	}

	public function test_a_font_that_cannot_be_added_leaves_the_themes_and_says_so(): void {
		[ $id, $response ] = $this->designed(
			[ 'keep_fonts' => false ],
			[
				'fonts' => [
					'heading' => 'Lora',
					'body'    => 'No Such Font',
				],
			]
		);

		$this->assertArrayHasKey( 'notice', $response->get_data() );
		$content = self::read( $this->made( $id ) );
		$this->assertStringContainsString( 'font-family--lora', $content );
		$this->assertStringNotContainsString( '--pl-body-font', $content );
	}

	public function test_a_look_brings_its_own_fonts_without_asking_the_ai(): void {
		// Painted is Caveat Brush over Karla, of which this collection lists the second.
		[ $id, $response ] = $this->designed(
			[
				'feel'       => 'painted',
				'keep_fonts' => false,
			],
			[ 'fonts' => [ 'heading' => 'Lora' ] ]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'body' => 'karla' ], PageList::get( $id )['design']['fonts'] );
		$this->assertStringNotContainsString( 'font-family--lora', self::read( $this->made( $id ) ) );
	}

	public function test_no_font_name_of_plumes_own_is_saved_when_no_font_can_be_added(): void {
		[ $id, $response ] = $this->designed(
			[ 'keep_fonts' => false ],
			[
				'fonts' => [
					'heading' => 'No Such Font',
					'body'    => 'Nor This One',
				],
			]
		);

		$this->assertArrayHasKey( 'notice', $response->get_data() );
		$content = self::read( $this->made( $id ) );
		$this->assertStringNotContainsString( '--pl-heading-font', $content );
		$this->assertStringNotContainsString( '--pl-body-font', $content );
		$this->assertStringContainsString( 'letter-spacing:0', $content );
	}

	public function test_new_fonts_are_refused_before_any_credit_to_someone_who_may_not_add_them(): void {
		wp_set_current_user( self::$editor_user_id );

		[ , $response ] = $this->designed( [ 'keep_fonts' => false ] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( [], $this->calls );
	}

	public function test_a_page_without_header_and_footer_uses_a_template_and_can_have_them_back(): void {
		switch_theme( 'twentytwentyfive' );

		[ $id, $response ] = $this->designed( [ 'keep_header' => false ] );
		$this->assertSame( 200, $response->get_status() );
		$post = $this->made( $id );

		$this->assertSame( ThemePages::BARE_TEMPLATE, get_page_template_slug( $post ) );
		$template = get_block_template( 'twentytwentyfive//' . ThemePages::BARE_TEMPLATE );
		$this->assertStringContainsString( 'wp:post-content', $template->content );
		$this->assertStringNotContainsString( 'template-part', $template->content );
		// The template prints no title, so the first section's is the page's heading.
		$this->assertStringContainsString( '<h1', $post->post_content );

		$this->rest_do( 'POST', "/plume/v1/pages/{$id}/design", [ 'style' => PageDesigner::SURPRISE ] );

		$this->assertSame( '', (string) get_page_template_slug( $post->ID ) );
	}

	public function test_a_classic_theme_keeps_its_header_and_footer(): void {
		add_filter( 'pre_option_stylesheet', static fn(): string => 'twentytwentyone' );
		add_filter( 'pre_option_template', static fn(): string => 'twentytwentyone' );

		[ , $response ] = $this->designed( [ 'keep_header' => false ] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( [], $this->calls );
	}
}
