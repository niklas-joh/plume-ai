<?php
/**
 * Reading a published page, writing a new version of it and showing that in its place.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Extension;

use Plume\Extension\Api;
use Plume\Extension\Hooks;
use Plume\Extension\Pages;
use Plume\PageMake\PageMaker;
use Plume\PageMake\ThemePages;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tiers\TierManager;

/**
 * On real WordPress, with the managed service's replies and the site's own answers faked.
 *
 * @group integration
 */
class PageNewVersionTest extends IntegrationTestCase {

	private const OLD = '<!-- wp:paragraph --><p>Open since 1998. Ring <a href="tel:+441353000000">01353 000000</a> or see <a href="/our-gardens/">our gardens</a> and <a href="#prices">prices</a>.</p><!-- /wp:paragraph -->';

	/**
	 * Arguments of the plan_page calls the fake service gives, in order.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $replies = [];

	/**
	 * Bodies of the calls made to the service.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $calls = [];

	/**
	 * The page a visitor is shown.
	 */
	private int $shown = 0;

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
		$this->replies = [];
		$this->calls   = [];
		add_filter( 'pre_http_request', [ $this, 'answer' ], 10, 3 );
	}

	public function tearDown(): void {
		wp_suspend_cache_addition( false );
		remove_filter( 'pre_http_request', [ $this, 'answer' ], 10 );
		remove_all_filters( Hooks::PAGE_LAYOUT_CHOICE );
		parent::tearDown();
	}

	public function answer( $preempt, array $args, string $url ): array {
		$body = 'Page ' . md5( $url );
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			$this->calls[] = (array) json_decode( (string) $args['body'], true );
			$body          = (string) wp_json_encode(
				[
					'tool_calls'      => [
						[
							'id'        => 'call_' . count( $this->calls ),
							'name'      => 'plan_page',
							'arguments' => [ 'sections' => array_shift( $this->replies ) ?? [] ],
						],
					],
					'credits_charged' => 2,
				]
			);
		} elseif ( $this->shown && get_permalink( $this->shown ) === $url ) {
			$body = apply_filters( 'the_content', get_post( $this->shown )->post_content );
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

	private function published( string $content = self::OLD, bool $seen = true ): int {
		$id          = self::factory()->post->create(
			wp_slash(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'Gardens',
					'post_content' => $content,
					'post_author'  => self::$editor_user_id,
				]
			)
		);
		$this->shown = $seen ? $id : 0;

		return $id;
	}

	private static function text( string $text ): array {
		return [
			[
				'type'  => 'text',
				'tone'  => 'plain',
				'title' => 'Our gardens',
				'text'  => $text,
			],
		];
	}

	private function sent(): array {
		preg_match( '#<site_data>\n(.*)\n</site_data>#s', $this->calls[0]['messages'][0]['content'], $found );

		return (array) json_decode( $found[1], true );
	}

	public function test_the_capability_is_offered(): void {
		$this->assertTrue( Api::supports( 'pages.replace' ) );
	}

	public function test_a_page_is_told_to_an_add_on_without_link_addresses(): void {
		$id = $this->published();

		$this->assertSame(
			[
				'title'      => 'Gardens',
				'words'      => 'Open since 1998. Ring [01353 000000](tel:+441353000000) or see our gardens and prices.',
				'too_long'   => false,
				'links_lost' => [ 'prices' ],
			],
			Pages::page_words( $id )
		);
		$this->assertSame(
			[
				'title'    => 'Gardens',
				'hash'     => md5( self::OLD ),
				'as_built' => false,
			],
			Pages::page_state( $id )
		);
		$this->assertSame( [], $this->calls );
	}

	public function test_a_page_a_visitor_does_not_get_is_not_read(): void {
		$id = $this->published( self::OLD, false );

		$this->assertSame( 'not_public', Pages::page_words( $id )['code'] );
		$this->assertSame( 'not_public', Pages::write( [ 'post_id' => $id ] )['code'] );
		$this->assertSame( [], $this->calls );
	}

	public function test_a_draft_or_built_page_is_not_read(): void {
		$id = $this->published();
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		$built = Pages::page_words( $id );
		$this->assertSame( [ 'page_builder', 'Elementor' ], [ $built['code'], $built['builder'] ] );

		delete_post_meta( $id, '_elementor_edit_mode' );
		wp_update_post(
			[
				'ID'          => $id,
				'post_status' => 'draft',
			]
		);
		$this->assertSame( 'not_published', Pages::page_words( $id )['code'] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertSame( 'not_allowed', Pages::page_words( $id )['code'] );
	}

	public function test_an_add_ons_layout_is_chosen_for_a_written_page_under_the_title_it_has(): void {
		add_filter(
			Hooks::PAGE_LAYOUT_CHOICE,
			static function ( array $sections, string $title ): array {
				$sections[0]['variant'] = 'for-' . strtolower( $title );

				return $sections;
			},
			10,
			2
		);
		$id            = $this->published();
		$this->replies = [ self::text( 'We have planted gardens.' ), self::text( 'We have planted gardens.' ) ];

		$new   = Pages::write( [ 'title' => 'Home' ] );
		$again = Pages::write(
			[
				'post_id' => $id,
				'title'   => 'Another title',
			]
		);

		$this->assertSame( 'for-home', $new['sections'][0]['variant'] );
		$this->assertSame( 'for-gardens', $again['sections'][0]['variant'] );
	}

	public function test_a_new_version_is_written_from_the_page_itself(): void {
		// A theme that shows page titles, so the writer has to be told.
		add_filter( 'pre_option_stylesheet', static fn(): string => 'a-theme-with-titles' );
		add_filter( 'pre_option_template', static fn(): string => 'a-theme-with-titles' );
		$id            = $this->published();
		$this->replies = [ self::text( 'Since 1998 we have planted 250 gardens. Ring 01353 000000. [See them](/plume-page-k2/) or [ask](/plume-page-k9/).' ) ];
		$this->replies = [ $this->replies[0], $this->replies[0] ];

		$got = Pages::write(
			[
				'post_id' => $id,
				'title'   => 'Another title',
				'purpose' => 'Show the work.',
				'data'    => [ 'left_out' => [ 'Phone number' ] ],
				'links'   => [
					'k1' => 'Taken',
					'p2' => 'Contact',
				],
			]
		);

		$sent = $this->sent();
		$this->assertSame( 'Gardens', $sent['page']['title'] );
		$this->assertStringContainsString( '[our gardens](/plume-page-k2/)', $sent['page_today'] );
		$this->assertSame( [ '/plume-page-p2/', '/plume-page-k1/', '/plume-page-k2/' ], array_column( $sent['links'], 'address' ) );
		$this->assertSame( '01353 000000', $sent['links'][1]['title'], 'The page\'s own names are its alone.' );
		$this->assertArrayNotHasKey( 'left_out', $sent['site'] );
		$this->assertStringContainsString( 'page_today is the page as it is.', $this->calls[0]['system'] );
		$this->assertStringContainsString( 'or that page_today does not hold.', $this->calls[0]['system'] );
		$this->assertStringContainsString( ThemePages::title_rule(), $this->calls[0]['system'] );
		$this->assertSame( 4000, $this->calls[0]['max_tokens'] );

		$this->assertSame( md5( self::OLD ), $got['hash'] );
		$this->assertSame(
			[
				'k1' => 'tel:+441353000000',
				'k2' => '/our-gardens/',
			],
			$got['paths']
		);
		$this->assertSame( [ 'k1' => '01353 000000', 0 => 'prices' ], $got['links_left'] );
		$this->assertSame( [ '250' ], $got['figures'] );
		$this->assertStringContainsString( 'Ring 01353 000000.', $got['sections'][0]['text'] );
		$this->assertStringNotContainsString( 'k9', $got['sections'][0]['text'] );
	}

	public function test_a_link_that_cannot_be_kept_is_told_with_those_left_out(): void {
		$this->replies = [ self::text( 'Gardens.' ) ];
		$content       = '<!-- wp:paragraph --><p>We plant gardens. <a href="sms:+441353000000">Text us</a></p><!-- /wp:paragraph -->';

		$got = Pages::write( [ 'post_id' => $this->published( $content ) ] );

		$this->assertSame( [ 'Text us' ], array_values( $got['links_left'] ) );
	}

	public function test_a_long_page_gets_a_longer_answer_and_a_longer_one_is_refused(): void {
		TierManager::set_site_tier( 'pro_managed' );
		$long          = '<!-- wp:paragraph --><p>' . str_repeat( 'garden ', 700 ) . '</p><!-- /wp:paragraph -->';
		$this->replies = [ self::text( 'Gardens.' ) ];

		$this->assertArrayNotHasKey( 'code', Pages::write( [ 'post_id' => $this->published( $long ) ] ) );
		$this->assertSame( 8000, $this->calls[0]['max_tokens'] );

		$longer = '<!-- wp:paragraph --><p>' . str_repeat( 'garden ', 1400 ) . '</p><!-- /wp:paragraph -->';
		$id     = $this->published( $longer );
		$this->assertTrue( Pages::page_words( $id )['too_long'] );
		$this->assertSame( 'too_long', Pages::write( [ 'post_id' => $id ] )['code'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_form_left_out_is_asked_for_once_and_then_added_last(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		$form = self::factory()->post->create(
			[
				'post_type'  => 'wpcf7_contact_form',
				'post_title' => 'Say hello',
			]
		);
		$id            = $this->published( "<!-- wp:paragraph --><p>Write to us.</p><!-- /wp:paragraph -->\n<!-- wp:shortcode -->[contact-form-7 id=\"{$form}\"]<!-- /wp:shortcode -->" );
		$this->shown   = 0;
		$this->replies = [ self::text( 'Write to us.' ), self::text( 'Write to us.' ) ];
		add_filter(
			'pre_http_request',
			static fn( $got, array $args, string $url ) => get_permalink( $id ) === $url ? [ 'body' => '<p>Write to us.</p>' ] + $got : $got,
			11,
			3
		);

		$got = Pages::write( [ 'post_id' => $id ] );

		$this->assertCount( 2, $this->calls );
		$this->assertSame( $form, $this->sent()['contact_forms'][0]['id'] );
		$this->assertStringContainsString( "contact form {$form}.", (string) wp_json_encode( $this->calls[1]['messages'] ) );
		$this->assertSame( [ 'form', $form ], [ $got['sections'][1]['type'], $got['sections'][1]['form'] ] );
	}

	/**
	 * A page with a contact form, which the fake visitor is shown.
	 *
	 * @return array{0: int, 1: int} Page and form.
	 */
	private function with_form(): array {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		$form = self::factory()->post->create(
			[
				'post_type'  => 'wpcf7_contact_form',
				'post_title' => 'Say hello',
			]
		);
		$id          = $this->published( "<!-- wp:paragraph --><p>Write to us.</p><!-- /wp:paragraph -->\n<!-- wp:shortcode -->[contact-form-7 id=\"{$form}\"]<!-- /wp:shortcode -->" );
		$this->shown = 0;
		add_filter(
			'pre_http_request',
			static fn( $got, array $args, string $url ) => get_permalink( $id ) === $url ? [ 'body' => '<p>Write to us.</p>' ] + $got : $got,
			11,
			3
		);

		return [ $id, $form ];
	}

	public function test_an_answer_too_full_for_the_form_is_sent_back_with_the_room_there_is(): void {
		[ $id ]        = $this->with_form();
		$one           = self::text( 'Write to us.' )[0];
		$this->replies = [ array_fill( 0, 20, $one ), array_fill( 0, 19, $one ) ];

		$got = Pages::write( [ 'post_id' => $id ] );

		$this->assertStringContainsString( 'at most 19 sections', (string) wp_json_encode( $this->calls[1]['messages'] ) );
		$this->assertCount( 20, $got['sections'] );
	}

	public function test_text_too_long_once_links_have_their_addresses_is_sent_back(): void {
		$links = '';
		$named = '';
		foreach ( range( 1, 9 ) as $n ) {
			$links .= "<a href=\"https://elsewhere.example/{$n}?campaign=" . str_repeat( 'a', 200 ) . "\">link {$n}</a> ";
			$named .= "[link {$n}](/plume-page-k{$n}/) ";
		}
		$id            = $this->published( "<!-- wp:paragraph --><p>{$links}</p><!-- /wp:paragraph -->" );
		$this->replies = [ self::text( $named . str_repeat( 'garden ', 45 ) ), self::text( '[link 1](/plume-page-k1/)' ) ];

		$got = Pages::write( [ 'post_id' => $id ] );

		$this->assertCount( 2, $this->calls );
		$this->assertStringContainsString( '(/plume-page-k1/)', $got['sections'][0]['text'], 'The answer keeps the names.' );
	}

	public function test_brackets_kept_from_the_page_are_not_listed_to_fill_in(): void {
		$id            = $this->published( '<!-- wp:paragraph --><p>From 45 pounds [incl. VAT].</p><!-- /wp:paragraph -->' );
		$this->replies = [ self::text( 'From 45 pounds [incl. VAT].' ) ];

		$this->assertSame( [], Pages::write( [ 'post_id' => $id ] )['to_check'] );
	}

	public function test_a_page_too_large_to_read_is_refused_before_it_is_read(): void {
		$id = $this->published( '<!-- wp:paragraph --><p>Hello.</p><!-- /wp:paragraph -->' . str_repeat( '<script>', 30000 ) );

		$this->assertSame(
			[
				'title'      => 'Gardens',
				'words'      => '',
				'too_long'   => true,
				'links_lost' => [],
			],
			Pages::page_words( $id )
		);
		$this->assertSame( 'too_long', Pages::write( [ 'post_id' => $id ] )['code'] );
		$this->assertSame( [], $this->calls );
	}

	/**
	 * What the main query shows, with the settings the theme reads.
	 */
	private static function visit( array $query ): array {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_query'] = new \WP_Query();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		$GLOBALS['wp_query']->query( $query );
		$id = get_queried_object_id();

		$GLOBALS['wp_query']->the_post();
		ob_start();
		the_content();

		return [
			'content'  => preg_replace( '/wp-container-[a-z0-9-]+|wp-image-\d+/', '', (string) ob_get_clean() ),
			'id'       => $id,
			'template' => get_page_template_slug( $id ),
			'made'     => (bool) ( get_post_meta( $id, PageMaker::META, true )['shows_title'] ?? true ),
		];
	}

	public function test_a_page_shown_with_other_content_is_as_it_will_be_and_nothing_is_saved(): void {
		foreach ( [ 'pre_option_stylesheet', 'pre_option_template' ] as $hook ) {
			add_filter( $hook, static fn(): string => 'twentytwentyone' );
		}
		$id = $this->published();
		update_post_meta( $id, '_thumbnail_id', 77 );
		$page = [
			'post_id'  => $id,
			'sections' => self::text( 'A new look for [our gardens](/plume-page-k1/).' ),
			'links'    => [ 'k1' => '/our-gardens/' ],
			'design'   => 'clear',
			'to_check' => [],
			'seen'     => md5( self::OLD ),
		];
		$meta = get_post_meta( $id );
		$this->assertStringContainsString( 'A new look', Pages::preview( $page ) );

		$request = new \WP();
		$this->assertTrue( Pages::show( $request, $page ) );
		$framed = self::visit( $request->query_vars );
		$this->assertSame( '77', get_post_meta( $id, '_thumbnail_id', true ), 'Other settings answer as stored.' );
		$all = get_post_meta( $id );
		$this->assertSame( [ '77' ], $all['_thumbnail_id'] );
		$this->assertSame( get_post_meta( $id, PageMaker::META, true ), maybe_unserialize( $all[ PageMaker::META ][0] ?? '' ), 'All at once answers as one by one.' );

		remove_all_filters( 'get_post_metadata' );
		remove_all_filters( 'posts_pre_query' );
		wp_suspend_cache_addition( false );
		$this->assertSame( self::OLD, wp_cache_get( $id, 'posts' )->post_content );
		clean_post_cache( $id );
		$this->assertSame( self::OLD, get_post( $id )->post_content );
		$this->assertSame( $meta, get_post_meta( $id ) );

		$may = Pages::may_replace( $id, $page );
		Pages::replace( $id, $page, $may['before'] );
		$this->assertSame( self::visit( [ 'page_id' => $id ] ), $framed );
		$this->assertStringContainsString( 'href="/our-gardens/"', $framed['content'] );
		$this->assertFalse( $framed['made'] );
	}
}
