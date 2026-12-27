<?php
/**
 * Whether a visitor gets the words of a page.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\PublicWords;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * On real WordPress, with the site's answers to its own requests faked.
 *
 * @group integration
 */
class PublicWordsTest extends IntegrationTestCase {

	private const PAGE = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Our \"10x5\" beds</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Write to us at anna@mine.example or <a href=\"/visit/\">come &amp; see</a>.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:embed {\"url\":\"https://youtu.be/x\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nhttps://youtu.be/x\n</div></figure>\n<!-- /wp:embed -->";

	/**
	 * What a visitor is shown of the page.
	 */
	private const SHOWN = '<h2>Our &#8220;10&#215;5&#8221; beds</h2><p>Write to us at <span>[hidden]</span> or <a href="/visit/">come &amp; see</a>.</p><iframe></iframe>';

	private \WP_Post $page;

	/**
	 * What each address answers: `home`, `page` and `missing`, as [ code, body, final address ].
	 *
	 * @var array<string, array{0: int, 1: string, 2?: string}>
	 */
	private array $site = [];

	/**
	 * Addresses asked for.
	 *
	 * @var string[]
	 */
	private array $asked = [];

	/**
	 * Arguments of the last request.
	 *
	 * @var array<string, mixed>
	 */
	private array $args = [];

	public function setUp(): void {
		parent::setUp();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::$editor_user_id );
		$this->page  = self::factory()->post->create_and_get(
			[
				'post_type'    => 'page',
				'post_title'   => 'Beds',
				'post_content' => wp_slash( self::PAGE ),
			]
		);
		$this->asked = [];
		$this->site  = [
			'home'    => [ 200, '<p>Welcome</p>' ],
			'page'    => [ 200, '<nav>Home</nav>' . self::SHOWN ],
			'missing' => [ 404, '<p>Nothing here</p>' ],
		];
		add_filter( 'pre_http_request', [ $this, 'answer' ], 10, 3 );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', [ $this, 'answer' ], 10 );
		parent::tearDown();
	}

	public function answer( $preempt, array $args, string $url ): array|\WP_Error {
		$this->asked[] = $url;
		$this->args    = $args;
		$which         = 'page';
		if ( home_url( '/' ) === $url ) {
			$which = 'home';
		} elseif ( str_contains( $url, 'plume-no-such-page' ) || str_contains( $url, 'page_id=2147483000' ) ) {
			$which = 'missing';
		}
		if ( ! isset( $this->site[ $which ] ) ) {
			return new \WP_Error( 'http_request_failed', 'No answer.' );
		}
		[ $code, $body ] = $this->site[ $which ];
		$end             = new \WpOrg\Requests\Response();
		$end->url        = $this->site[ $which ][2] ?? $url;

		return [
			'headers'       => [],
			'body'          => '<html><head><script>var a = "Members beds";</script></head><body>' . $body . '</body></html>',
			'response'      => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'       => [],
			'http_response' => new \WP_HTTP_Requests_Response( $end ),
		];
	}

	public function test_a_page_a_visitor_reads_is_seen_without_asking_for_more(): void {
		$this->assertTrue( PublicWords::seen( $this->page ) );
		$this->assertSame( [ get_permalink( $this->page ) ], $this->asked );
	}

	public function test_a_page_for_members_on_an_open_site_is_not_seen(): void {
		$this->site['page'] = [ 200, '<p>Members only</p>' ];

		$this->assertFalse( PublicWords::seen( $this->page ) );
		$this->assertFalse( PublicWords::closed( $this->page ) );
		// Each address once, whatever is asked about it.
		$this->assertCount( 3, $this->asked );
	}

	public function test_behind_a_password_the_page_is_judged_from_inside(): void {
		$this->site = [
			'home' => [ 401, 'Sign in' ],
			'page' => [ 401, 'Sign in' ],
		];

		$this->assertTrue( PublicWords::seen( $this->page ) );
		$this->assertSame( self::$editor_user_id, get_current_user_id() );
	}

	public function test_coming_soon_everywhere_is_a_closed_site(): void {
		$this->site = array_fill_keys( [ 'home', 'page', 'missing' ], [ 200, '<h1>Coming soon</h1>' ] );

		$this->assertTrue( PublicWords::closed( $this->page ) );
		$this->assertTrue( PublicWords::seen( $this->page ) );
	}

	public function test_unknown_addresses_sent_home_do_not_make_a_site_closed(): void {
		$this->site = [
			'home'    => [ 200, '<p>Welcome</p>' ],
			'page'    => [ 200, '<p>Welcome</p>' ],
			'missing' => [ 200, '<p>Welcome</p>', home_url( '/' ) ],
		];

		$this->assertFalse( PublicWords::seen( $this->page ) );
	}

	public function test_a_redirect_to_www_is_no_sign_of_a_closed_site(): void {
		$www        = 'http://www.example.org';
		$this->site = [
			'home'    => [ 200, '<p>Welcome</p>', "{$www}/" ],
			'page'    => [ 200, self::SHOWN, "{$www}/beds/" ],
			'missing' => [ 404, '<p>Nothing</p>', "{$www}/plume-no-such-page-7f3a9c/" ],
		];
		$this->assertTrue( PublicWords::seen( $this->page ) );
		wp_cache_flush();

		$this->site['page'] = [ 200, '<p>Members only</p>', "{$www}/beds/" ];
		$this->assertFalse( PublicWords::seen( $this->page ) );
	}

	public function test_a_site_that_cannot_reach_itself_is_waited_for_once(): void {
		$this->site = [];
		$other      = self::factory()->post->create_and_get(
			[
				'post_type'    => 'page',
				'post_content' => wp_slash( self::PAGE ),
			]
		);

		$this->assertTrue( PublicWords::seen( $this->page ) );
		$this->assertTrue( PublicWords::seen( $other ) );
		// Drawing the page from inside fetches its embed, as any view would.
		$own = array_filter( $this->asked, static fn( string $url ): bool => str_starts_with( $url, home_url( '/' ) ) );
		$this->assertSame( [ get_permalink( $this->page ), home_url( '/' ) ], array_values( $own ) );
	}

	public function test_on_a_closed_site_what_a_plugin_keeps_from_nobody_is_not_seen(): void {
		$this->site = [];
		$before     = $GLOBALS['post'] ?? null;
		$seen_ids   = [];
		$spy        = function ( string $content ) use ( &$seen_ids ): string {
			$seen_ids[] = [ get_the_ID(), get_current_user_id() ];

			return get_current_user_id() || get_the_ID() !== $this->page->ID ? $content : '<p>For members.</p>';
		};
		add_filter( 'the_content', $spy, 99 );

		$seen = PublicWords::seen( $this->page );
		remove_filter( 'the_content', $spy, 99 );

		$this->assertFalse( $seen );
		$this->assertSame( [ [ $this->page->ID, 0 ] ], $seen_ids );
		$this->assertSame( $before, $GLOBALS['post'] ?? null );
		$this->assertSame( self::$editor_user_id, get_current_user_id() );
	}

	public function test_the_person_and_the_post_are_put_back_after_an_exception(): void {
		$this->site      = [];
		$other           = self::factory()->post->create_and_get();
		$GLOBALS['post'] = $other; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$break           = static function (): string {
			throw new \RuntimeException( 'broken filter' );
		};
		add_filter( 'the_content', $break );

		try {
			PublicWords::seen( $this->page );
			$this->fail( 'The exception was swallowed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( $other, $GLOBALS['post'] );
			$this->assertSame( self::$editor_user_id, get_current_user_id() );
		} finally {
			remove_filter( 'the_content', $break );
		}
	}

	public function test_requests_are_safe_ones_of_a_limited_size(): void {
		PublicWords::seen( $this->page );

		$this->assertTrue( $this->args['reject_unsafe_urls'] );
		$this->assertGreaterThan( 0, (int) $this->args['limit_response_size'] );
	}

	public function test_a_page_pointed_at_another_host_is_not_asked_for(): void {
		$elsewhere = 'http://169.254.169.254/latest/meta-data/';
		add_filter( 'page_link', static fn(): string => $elsewhere );

		$this->assertFalse( PublicWords::seen( $this->page ) );
		$this->assertNotContains( $elsewhere, $this->asked );
	}

	public function test_a_page_address_with_www_is_the_same_site(): void {
		// Before the option is read, as a WP_HOME constant would win over the option.
		add_filter( 'pre_option_home', static fn(): string => 'http://example.org' );
		add_filter( 'page_link', static fn(): string => 'http://www.example.org/beds/' );

		$this->assertTrue( PublicWords::seen( $this->page ) );
	}

	public function test_after_a_page_gives_no_answer_the_next_is_not_asked_for(): void {
		unset( $this->site['page'] );
		$other = self::factory()->post->create_and_get(
			[
				'post_type'    => 'page',
				'post_title'   => 'More beds',
				'post_content' => wp_slash( self::PAGE ),
			]
		);

		$this->assertFalse( PublicWords::seen( $this->page ) );
		$this->assertFalse( PublicWords::seen( $other ) );
		$this->assertContains( get_permalink( $this->page ), $this->asked );
		$this->assertNotContains( get_permalink( $other ), $this->asked );
	}

	/**
	 * The page with a picture from the library.
	 */
	private function pictured(): void {
		$this->page->post_content .= "\n\n<!-- wp:image {\"id\":55} -->\n<figure class=\"wp-block-image\"><img src=\"http://example.org/wp-content/uploads/the-vault-300x200.jpg\" alt=\"\" class=\"wp-image-55\"/></figure>\n<!-- /wp:image -->";
	}

	public function test_a_picture_a_visitor_does_not_get_stops_the_page(): void {
		$this->pictured();
		// Another picture, whose class and name only begin or end the same.
		$this->site['page'][1] .= '<img class="wp-image-555" src="/uploads/open-the-vault.jpg">';

		$this->assertFalse( PublicWords::seen( $this->page ) );
	}

	public function test_a_picture_is_known_by_its_class_or_its_file_name(): void {
		$this->pictured();
		foreach ( [ '<img class="size-full wp-image-55" src="/x.png">', '<img data-src="https://cdn.example/uploads/the-vault-1024x683.webp">' ] as $shown ) {
			$this->site['page'] = [ 200, self::SHOWN . $shown ];
			wp_cache_flush();

			$this->assertTrue( PublicWords::seen( $this->page ), $shown );
		}
	}

	public function test_on_a_closed_site_a_hidden_picture_is_not_seen_either(): void {
		$this->pictured();
		$this->site = [];
		$hide       = static fn( string $content ): string => (string) preg_replace( '#<img[^>]*>#', '', $content );
		add_filter( 'the_content', $hide, 99 );

		$this->assertFalse( PublicWords::seen( $this->page ) );
		remove_filter( 'the_content', $hide, 99 );
		$this->assertTrue( PublicWords::seen( $this->page ) );
	}

	public function test_a_page_without_words_is_not_seen(): void {
		$this->page->post_content = '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->';

		$this->assertFalse( PublicWords::seen( $this->page ) );
		$this->assertSame( [], $this->asked );
	}

	public function test_titles_alone_do_not_make_a_closed_site_look_open(): void {
		foreach ( [ 'home', 'page', 'missing' ] as $which ) {
			$this->site[ $which ] = [ 200, "<head><title>{$which}</title></head><h1>Coming soon</h1>" ];
		}

		$this->assertTrue( PublicWords::closed( $this->page ) );
	}

	public function test_a_page_is_not_asked_for_once_a_slow_site_has_used_the_time(): void {
		wp_cache_add_non_persistent_groups( 'plume_public_words' );
		wp_cache_set( 'seconds-spent', 20.0, 'plume_public_words' );

		$this->assertFalse( PublicWords::seen( $this->page ) );
		$this->assertFalse( PublicWords::closed( $this->page ) );
		$this->assertSame( [], $this->asked );
	}
}
