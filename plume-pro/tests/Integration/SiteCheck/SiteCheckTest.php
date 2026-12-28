<?php
/**
 * Integration tests: the site check, from the first request to putting everything back.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteCheck;

use Plume\Core\Connection;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\SiteCheck\Address;
use Plume\Pro\SiteCheck\AddressGuard;
use Plume\Pro\SiteCheck\CheckRun;
use Plume\Pro\SiteCheck\CheckStore;
use Plume\Pro\SiteCheck\DescriptionReader;
use Plume\Pro\SiteCheck\LinkChecker;
use Plume\Pro\SiteCheck\SiteCheck;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\WorkerConfig;

/**
 * Against real WordPress, with the outside world and the AI faked.
 *
 * @group integration
 */
class SiteCheckTest extends \WP_UnitTestCase {

	private const OUTSIDE = 'shop.example.net';

	/**
	 * Every address asked for, without the AI service.
	 *
	 * @var string[]
	 */
	private array $asked = [];

	/**
	 * How many descriptions the AI was asked for.
	 */
	private int $written = 0;

	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = null;
		WorkerConfig::reset_memo();
		update_option( Connection::OPTION, Connection::MANAGED );
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		$this->set_permalink_structure( '/%postname%/' );
		SiteCheck::check_licence_with( static fn(): bool => true );
		RunEngine::reset_handlers();
		RunEngine::add_handler( CheckRun::SKILL, new CheckRun() );
		AddressGuard::resolve_with(
			static fn( string $host ): array => [
				'shop.example.net'   => [ '93.184.215.14' ],
				'inside.example.net' => [ '10.0.0.5' ],
				'both.example.net'   => [ '93.184.215.14', '127.0.0.1' ],
			][ $host ] ?? []
		);
		foreach ( get_posts(
			[
				'post_type'   => [ 'post', 'page' ],
				'post_status' => 'any',
				'numberposts' => -1,
			]
		) as $post ) {
			wp_delete_post( $post->ID, true );
		}
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$this->asked   = [];
		$this->written = 0;
		add_filter( 'pre_http_request', [ $this, 'world' ], 10, 3 );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		SiteCheck::check_licence_with( null );
		AddressGuard::resolve_with( null );
		RunEngine::reset_handlers();
		parent::tear_down();
	}

	/**
	 * The web: `/missing` and the site's own unknown pages are not found, everything else answers.
	 */
	public function world( $preempt, array $args, string $url ): array {
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			++$this->written;

			return self::reply(
				200,
				(string) wp_json_encode(
					[
						'content' => (string) wp_json_encode( [ 'og_description' => "Bread and cakes, baked daily {$this->written}." ] ),
						'usage'   => [
							'input_tokens'  => 10,
							'output_tokens' => 10,
						],
					]
				)
			);
		}
		$this->asked[] = $url;
		if ( str_contains( $url, '/missing' ) || str_contains( $url, '/gone-page/' ) ) {
			return self::reply( 404 );
		}

		return self::reply( 200, '<html><head><title>Page</title></head><body><main>Page</main></body></html>' );
	}

	private static function reply( int $code, string $body = '' ): array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
		];
	}

	private function page( string $title, string $content, array $fields = [] ): int {
		return (int) wp_insert_post(
			wp_slash(
				$fields + [
					'post_title'   => $title,
					'post_content' => "<!-- wp:paragraph -->\n<p>{$content}</p>\n<!-- /wp:paragraph -->",
					'post_status'  => 'publish',
					'post_type'    => 'page',
				]
			),
			true
		);
	}

	private function rest( string $method, string $path = '', array $params = [] ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/plume-pro/v1/site-check' . $path );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Start a check and run its steps, as Action Scheduler would.
	 */
	private function check(): array {
		$this->assertSame( 200, $this->rest( 'POST', '/start' )->get_status() );
		$run = CheckStore::get()['run'];
		for ( $i = 0; $i < 30; $i++ ) {
			( new RunEngine() )->run_step( $run );
			$status = ( new RunStore() )->get( $run )['status'];
			if ( ! in_array( $status, [ RunStore::QUEUED, RunStore::RUNNING ], true ) ) {
				break;
			}
		}
		$this->assertSame( RunStore::DONE, ( new RunStore() )->get( $run )['status'] );

		return $this->rest( 'GET' )->get_data();
	}

	/**
	 * The findings by the words of their link.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function by_words( array $view ): array {
		return array_column( $view['links'], null, 'words' );
	}

	private function planted(): int {
		return $this->page(
			'Our cakes',
			'See our <a href="/gone-page/">wedding cakes</a>, our <a href="http://' . self::OUTSIDE . '/missing">shop</a>, '
			. 'our <a href="http://' . self::OUTSIDE . '/open">other shop</a>, <a href="http://10.0.0.1/">the till</a>, '
			. '<a href="http://inside.example.net/">the back office</a>, <a href="http://both.example.net/">the oven</a> '
			. 'and <a href="http://nowhere.example.net/">the old blog</a>.'
		);
	}

	public function test_lists_what_is_dead_and_never_asks_a_private_address(): void {
		$this->planted();

		$view = $this->check();

		$this->assertSame( 'ready', $view['status'] );
		$links = self::by_words( $view );
		$this->assertEqualsCanonicalizing( [ 'wedding cakes', 'shop', 'the till', 'the old blog' ], array_keys( $links ) );
		$this->assertSame( 'full', $links['shop']['fix'] );
		$this->assertSame( 'local', $links['the till']['why'] );
		foreach ( $this->asked as $url ) {
			$this->assertDoesNotMatchRegularExpression( '#//(10\.0\.0\.\d|inside\.example\.net|both\.example\.net)#', $url );
		}
		$unchecked = array_column( $view['unchecked'], 'url' );
		$this->assertContains( 'http://inside.example.net/', $unchecked );
		$this->assertContains( 'http://both.example.net/', $unchecked );
	}

	public function test_a_redirect_to_a_private_address_is_not_followed(): void {
		remove_filter( 'pre_http_request', [ $this, 'world' ] );
		$asked = [];
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args, string $url ) use ( &$asked ): array {
				$asked[] = $url;
				$reply   = self::reply( 301 );

				$reply['headers'] = [ 'location' => 'http://inside.example.net/admin' ];

				return $reply;
			},
			10,
			3
		);

		$answer = LinkChecker::check( 'http://' . self::OUTSIDE . '/moved' );

		$this->assertSame( LinkChecker::UNKNOWN, $answer['verdict'] );
		foreach ( $asked as $url ) {
			$this->assertStringContainsString( self::OUTSIDE, $url );
		}
	}

	public function test_saves_the_chosen_changes_and_puts_them_back_exactly(): void {
		$cakes  = $this->planted();
		$new    = $this->page( 'Celebration cakes', 'Cakes for every day.' );
		$before = get_post( $cakes )->post_content;
		$links  = self::by_words( $this->check() );

		$saved = $this->rest(
			'POST',
			'/save',
			[
				'choices'      => [
					$links['wedding cakes']['key'] => [
						'choice'  => 'new',
						'address' => get_permalink( $new ),
					],
					$links['shop']['key']          => [ 'choice' => 'remove' ],
					$links['the till']['key']      => [
						'choice'  => 'new',
						'address' => 'javascript:alert(1)',
					],
				],
				'descriptions' => [ $cakes => 'Cakes baked to order.' ],
			]
		)->get_data();

		$content = get_post( $cakes )->post_content;
		$this->assertStringContainsString( 'href="' . get_permalink( $new ) . '">wedding cakes</a>', $content );
		$this->assertStringContainsString( 'our shop,', $content );
		$this->assertStringContainsString( 'href="http://10.0.0.1/"', $content );
		$this->assertSame( 'address', ( (array) $saved['refused'] )[ $links['the till']['key'] ] );
		$this->assertNotContains( $cakes, array_column( $saved['pages'], 'id' ) );
		$this->assertTrue( $saved['changed']['back'] );

		$back = $this->rest( 'POST', '/put-back' )->get_data();

		$this->assertSame( $before, get_post( $cakes )->post_content );
		$this->assertContains( $cakes, array_column( $back['pages'], 'id' ) );
		$this->assertArrayHasKey( 'wedding cakes', self::by_words( $back ) );
	}

	public function test_a_page_is_written_once_however_often_it_is_asked(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();

		$first  = $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_data();
		$second = $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_data();

		$this->assertSame( 'Bread and cakes, baked daily 1.', $first['text'] );
		$this->assertSame( $first['text'], $second['text'] );
		$this->assertSame( 1, $this->written );

		$again = $this->rest(
			'POST',
			'/write',
			[
				'id'    => $cakes,
				'again' => true,
			]
		)->get_data();
		$this->assertSame( 'Bread and cakes, baked daily 2.', $again['text'] );
	}

	public function test_a_link_left_alone_is_not_listed_again(): void {
		$this->planted();
		$links = self::by_words( $this->check() );

		$this->rest( 'POST', '/leave', [ 'key' => $links['shop']['key'] ] );

		$this->assertArrayNotHasKey( 'shop', self::by_words( $this->rest( 'GET' )->get_data() ) );
	}

	public function test_an_author_reaches_nothing(): void {
		$this->planted();
		$this->check();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$this->assertSame( 403, $this->rest( 'GET' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/start' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/put-back' )->get_status() );
	}

	public function test_without_a_licence_nothing_new_starts_but_changes_can_be_put_back(): void {
		$cakes  = $this->planted();
		$before = get_post( $cakes )->post_content;
		$links  = self::by_words( $this->check() );
		$this->rest( 'POST', '/save', [ 'choices' => [ $links['shop']['key'] => [ 'choice' => 'remove' ] ] ] );
		SiteCheck::check_licence_with( static fn(): bool => false );

		$this->assertSame( 403, $this->rest( 'POST', '/start' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_status() );
		$this->assertSame( 200, $this->rest( 'POST', '/put-back' )->get_status() );
		$this->assertSame( $before, get_post( $cakes )->post_content );
	}

	/**
	 * @return array<string,array{string}>
	 */
	private static function never_opened(): array {
		return [
			'adds to a basket'  => [ 'https://example.com/shop/?add-to-cart=12' ],
			'signs out'         => [ 'https://example.com/wp-login.php?action=logout' ],
			'unsubscribes'      => [ 'https://example.com/unsubscribe/abc' ],
			'signed action'     => [ 'https://example.com/?_wpnonce=abc' ],
			'the admin'         => [ 'https://example.com/wp-admin/post.php' ],
			'holds a password'  => [ 'https://user:pass@example.com/' ],
			'not a web address' => [ 'ftp://example.com/' ],
		];
	}

	public function test_an_address_that_does_something_is_never_opened(): void {
		foreach ( self::never_opened() as $case => [ $url ] ) {
			$this->assertTrue( Address::skipped( $url ), $case );
		}
	}

	public function test_an_ordinary_page_is_opened(): void {
		$this->assertFalse( Address::skipped( 'https://example.com/cakes/?page=2' ) );
	}

	public function test_pages_capped_is_set_when_description_visit_limit_is_reached(): void {
		for ( $i = 0; $i < DescriptionReader::MAX_VISITS + 1; $i++ ) {
			$this->page( "Page $i", 'Content.' );
		}

		$view = $this->check();

		$this->assertTrue( $view['pagesCapped'] );
	}
}
