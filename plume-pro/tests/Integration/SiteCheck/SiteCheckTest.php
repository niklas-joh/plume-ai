<?php
/**
 * Integration tests: the site check, from the first request to putting everything back.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteCheck;

use Plume\Core\Connection;
use Plume\Pro\Admin\Menu;
use Plume\Pro\Runs\LongRun;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\Runs\StepResult;
use Plume\Pro\SiteCheck\Address;
use Plume\Pro\SiteCheck\AddressGuard;
use Plume\Pro\SiteCheck\Certain;
use Plume\Pro\SiteCheck\CheckNews;
use Plume\Pro\SiteCheck\CheckPrivacy;
use Plume\Pro\SiteCheck\CheckRun;
use Plume\Pro\SiteCheck\CheckSchedule;
use Plume\Pro\SiteCheck\CheckStore;
use Plume\Pro\SiteCheck\DescriptionReader;
use Plume\Pro\SiteCheck\LinkChecker;
use Plume\Pro\SiteCheck\LinkReader;
use Plume\Pro\SiteCheck\SiteCheck;
use Plume\Pro\SiteCheck\Sources;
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

	/**
	 * Whether the AI turns every request down.
	 */
	private bool $refuses = false;

	/**
	 * Whether the pages found missing have come back.
	 */
	private bool $mended = false;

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
		// A test site at localhost has no sender address PHPMailer accepts.
		add_filter( 'wp_mail_from', static fn(): string => 'wordpress@example.org' );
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
		$this->refuses = false;
		$this->mended  = false;
		reset_phpmailer_instance();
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
			if ( $this->refuses ) {
				return self::reply( 400, '{"error":"no"}' );
			}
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
		if ( ! $this->mended && ( str_contains( $url, '/missing' ) || str_contains( $url, '/gone-page/' ) ) ) {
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
		$this->assertSame( 'Cakes baked to order.', get_post_meta( $cakes, '_plume_seo_description', true ) );
		$this->assertTrue( $saved['changed']['back'] );

		$back = $this->rest( 'POST', '/put-back' )->get_data();

		$this->assertSame( $before, get_post( $cakes )->post_content );
		$this->assertSame( '', get_post_meta( $cakes, '_plume_seo_description', true ) );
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

	public function test_everything_is_put_back_however_often_save_was_pressed(): void {
		$pages = [];
		for ( $i = 1; $i <= 12; $i++ ) {
			$pages[] = $this->page( "Cake {$i}", 'We bake celebration cakes to order, with three days notice.' );
		}
		$this->check();

		foreach ( $pages as $page ) {
			$saved = $this->rest( 'POST', '/save', [ 'descriptions' => [ $page => "About page {$page}." ] ] )->get_data();
		}
		$this->assertCount( 12, $saved['changed']['items'] );

		$this->rest( 'POST', '/put-back' );

		foreach ( $pages as $page ) {
			$this->assertSame( '', get_post_meta( $page, '_plume_seo_description', true ), (string) $page );
		}
	}

	public function test_a_description_written_while_a_check_finishes_is_kept(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();
		$this->age( 700 );
		$while_finishing = static function ( \WP_Query $query ) use ( $cakes ): void {
			// The last thing a check reads before it keeps what it found.
			if ( 500 === (int) $query->get( 'posts_per_page' ) && 'ids' === $query->get( 'fields' ) ) {
				CheckStore::update(
					static function ( array $check ) use ( $cakes ): array {
						$check['result']['pages'][ $cakes ]['draft'] = 'Written just now.';
						$check['result']['pages'][ $cakes ]['claim'] = 1234;

						return $check;
					}
				);
			}
		};
		add_action( 'pre_get_posts', $while_finishing );

		$this->check();
		remove_action( 'pre_get_posts', $while_finishing );

		$entry = CheckStore::get()['result']['pages'][ $cakes ];
		$this->assertSame( 'Written just now.', $entry['draft'] );
		$this->assertSame( 1234, $entry['claim'] );
	}

	/**
	 * Make the last check this many seconds older.
	 */
	private function age( int $seconds ): void {
		CheckStore::update(
			static function ( array $check ) use ( $seconds ): array {
				$check['started']           -= $seconds;
				$check['result']['checked'] -= $seconds;

				return $check;
			}
		);
	}

	public function test_findings_too_old_to_keep_read_as_never_checked(): void {
		$this->planted();
		$this->check();
		$this->age( ( CheckStore::KEEP_DAYS + 1 ) * DAY_IN_SECONDS );

		$this->assertSame( 'none', $this->rest( 'GET' )->get_data()['status'] );
	}

	public function test_nothing_is_paid_for_a_page_that_cannot_take_it_or_is_being_written(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();

		$this->refuses = true;
		$this->assertSame( 400, $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_status() );
		$this->refuses = false;
		$this->assertSame( 0, CheckStore::get()['result']['pages'][ $cakes ]['claim'], 'A failed request lets go of the page.' );

		CheckStore::update(
			static function ( array $check ) use ( $cakes ): array {
				$check['result']['pages'][ $cakes ]['claim'] = time();

				return $check;
			}
		);
		$this->assertSame( 'writing', $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_data()['code'] );

		update_post_meta( $cakes, '_plume_seo_description', 'Written in the editor.' );
		$this->assertSame( 'changed', $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_data()['code'] );
		$this->assertSame( 0, $this->written );
	}

	public function test_switched_off_nothing_starts_but_changes_can_be_put_back(): void {
		$cakes  = $this->planted();
		$before = get_post( $cakes )->post_content;
		$links  = self::by_words( $this->check() );
		$this->rest( 'POST', '/save', [ 'choices' => [ $links['shop']['key'] => [ 'choice' => 'remove' ] ] ] );
		$this->assertNotSame( $before, get_post( $cakes )->post_content );
		add_filter( 'plume_pro_site_check_enabled', '__return_false' );

		$this->assertSame( 403, $this->rest( 'POST', '/start' )->get_status() );
		$this->assertSame( 200, $this->rest( 'POST', '/put-back' )->get_status() );
		$this->assertSame( $before, get_post( $cakes )->post_content );
		$this->assertSame( [], $this->asked_outside_after( fn() => $this->rest( 'POST', '/address', [ 'address' => 'https://' . self::OUTSIDE . '/x' ] ) ) );
	}

	/**
	 * The addresses asked while doing something.
	 *
	 * @return string[]
	 */
	private function asked_outside_after( callable $work ): array {
		$this->asked = [];
		$work();

		return $this->asked;
	}

	public function test_an_editor_is_not_offered_what_only_an_administrator_may_change(): void {
		update_option(
			'widget_block',
			[
				2              => [ 'content' => '<!-- wp:paragraph --><p><a href="http://' . self::OUTSIDE . '/missing">our old shop</a> <a href="http://inside.example.net/">the back office</a></p><!-- /wp:paragraph -->' ],
				'_multiwidget' => 1,
			]
		);
		wp_set_sidebars_widgets( [ 'sidebar-1' => [ 'block-2' ] ] );
		$admins = $this->check();
		$this->assertArrayHasKey( 'our old shop', self::by_words( $admins ) );
		$this->assertContains( 'http://inside.example.net/', array_column( $admins['unchecked'], 'url' ) );
		$before = get_option( 'widget_block' );
		$key    = self::by_words( $this->rest( 'GET' )->get_data() )['our old shop']['key'];

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$view = $this->rest( 'GET' )->get_data();
		$this->rest( 'POST', '/save', [ 'choices' => [ $key => [ 'choice' => 'remove' ] ] ] );
		$this->rest( 'POST', '/leave', [ 'key' => $key ] );

		$this->assertSame( [], $view['links'] );
		$this->assertSame( [], $view['unchecked'] );
		$this->assertTrue( $view['footer'] );
		$this->assertSame( $before, get_option( 'widget_block' ) );
		$this->assertArrayNotHasKey( $key, CheckStore::get()['left'] );
	}

	public function test_a_footer_change_is_not_named_to_someone_who_may_not_make_it(): void {
		update_option(
			'widget_block',
			[
				2              => [ 'content' => '<!-- wp:paragraph --><p><a href="http://' . self::OUTSIDE . '/missing">our old shop</a></p><!-- /wp:paragraph -->' ],
				'_multiwidget' => 1,
			]
		);
		wp_set_sidebars_widgets( [ 'sidebar-1' => [ 'block-2' ] ] );
		$key = self::by_words( $this->check() )['our old shop']['key'];
		$this->rest( 'POST', '/save', [ 'choices' => [ $key => [ 'choice' => 'remove' ] ] ] );
		$this->assertCount( 1, $this->rest( 'GET' )->get_data()['changed']['items'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$changed = $this->rest( 'GET' )->get_data()['changed'];

		$this->assertSame( [], $changed['items'] );
		$this->assertTrue( $changed['footer'] );
	}

	public function test_a_change_on_a_page_deleted_since_is_still_listed(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();
		$this->rest( 'POST', '/save', [ 'descriptions' => [ $cakes => 'Cakes made to order.' ] ] );
		wp_delete_post( $cakes, true );

		$this->assertCount( 1, $this->rest( 'GET' )->get_data()['changed']['items'] );
	}

	public function test_a_check_that_cannot_start_keeps_what_was_changed_as_its_own(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();
		$this->rest( 'POST', '/save', [ 'descriptions' => [ $cakes => 'Cakes made to order.' ] ] );
		$this->age( 700 );
		RunEngine::reset_handlers();

		$this->assertNotSame( 200, $this->rest( 'POST', '/start' )->get_status() );
		$this->assertTrue( $this->rest( 'GET' )->get_data()['changed']['items'][0]['current'] );
	}

	public function test_no_more_builder_pages_are_loaded_than_the_limit(): void {
		for ( $i = 0; $i <= 50; $i++ ) {
			update_post_meta( $this->page( "Built {$i}", '' ), '_elementor_edit_mode', 'builder' );
		}

		$this->assertTrue( $this->check()['capped'] );
	}

	public function test_links_are_read_as_a_visitor_would_follow_them(): void {
		$links = LinkReader::links(
			'<!-- wp:paragraph --><p><a href="soon/">a</a> <a href="//' . self::OUTSIDE . '/b">b</a> '
			. '<a href="/c?x=1&amp;y=2">c</a> <a href="mailto:a@example.com">d</a> <a href="#e">e</a></p><!-- /wp:paragraph -->'
			. "\n\n<!-- wp:code --><pre class=\"wp-block-code\"><code><a href=\"/in-code/\">f</a></code></pre><!-- /wp:code -->",
			home_url( '/about/' )
		);

		$this->assertSame(
			[
				home_url( '/about/soon/' ),
				'https://' . self::OUTSIDE . '/b',
				home_url( '/c?x=1&y=2' ),
			],
			array_column( $links, 'url' )
		);
	}

	public function test_only_a_plain_slip_has_a_certain_fix(): void {
		$menu = $this->page( 'Menu', 'Bread and cakes.' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$this->assertSame( [ 'http://example.com/x' ], Certain::candidates( 'http://http://example.com/x', [] ) );
		$this->assertSame( [ home_url( '/about/' ) ], Certain::candidates( "http://staging.{$host}/about/", [] ) );
		$this->assertSame( [ home_url( '/contact/' ) ], Certain::candidates( home_url( '/contact-2/' ), [] ) );
		$this->assertSame( [ get_permalink( $menu ) ], Certain::candidates( home_url( '/our-menu/' ), [ $menu => '/our-menu/' ] ) );
		$this->assertSame( [], Certain::candidates( 'http://' . self::OUTSIDE . '/contact-2/', [] ) );
	}

	public function test_a_long_run_waits_when_asked_and_takes_more_steps_than_a_short_one(): void {
		RunEngine::reset_handlers();
		RunEngine::add_handler(
			CheckRun::SKILL,
			new class() implements LongRun {
				public function capability(): string {
					return 'edit_others_pages';
				}
				public function max_steps(): int {
					return 200;
				}
				public function step( RunContext $context ): StepResult {
					return StepResult::next( [], 60 );
				}
			}
		);
		$engine = new RunEngine();
		$run    = $engine->start( CheckRun::SKILL, $this->admin, 0 );

		for ( $i = 0; $i < 30; $i++ ) {
			as_unschedule_all_actions( RunEngine::STEP_HOOK, [ $run ] );
			$engine->run_step( $run );
		}

		$this->assertSame( RunStore::QUEUED, ( new RunStore() )->get( $run )['status'] );
		$this->assertGreaterThan( time() + 30, as_next_scheduled_action( RunEngine::STEP_HOOK, [ $run ] ) );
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

	public function test_the_request_is_tied_to_the_checked_address_even_when_wordpress_rewrites_it(): void {
		remove_filter( 'pre_http_request', [ $this, 'world' ], 10 );
		add_filter( 'http_request_args', static fn( array $args ): array => [ 'timeout' => 1 ] + $args );
		$server = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port   = (int) substr( strrchr( (string) stream_socket_get_name( $server, false ), ':' ), 1 );
		$ask    = new \ReflectionMethod( LinkChecker::class, 'ask' );
		$ask->setAccessible( true );

		// The name has no address of its own, so only the pin can bring the request here.
		$ask->invoke( null, 'HEAD', "HTTP://pin.plume.invalid:{$port}/a", '127.0.0.1', false );
		$reached = @stream_socket_accept( $server, 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Nothing waiting is a result, not a fault.
		fclose( $server );

		$this->assertNotFalse( $reached );
	}

	public function test_an_address_wordpress_would_change_is_not_asked(): void {
		$this->assertSame( [ 'http://' . self::OUTSIDE . '/x' ], $this->asked_outside_after( static fn() => LinkChecker::check( Address::resolve( 'HTTP://' . self::OUTSIDE . '/x' ) ) ) );
		$this->assertSame( [], $this->asked_outside_after( static fn() => LinkChecker::check( 'http://' . self::OUTSIDE . '/a\0' ) ) );
	}

	public function test_an_address_with_an_odd_port_is_not_asked(): void {
		foreach ( [ ':443a', ':+443', ':443\\' ] as $port ) {
			$this->assertSame( [], $this->asked_outside_after( static fn() => LinkChecker::check( 'http://' . self::OUTSIDE . $port . '/x' ) ), $port );
		}
	}

	public function test_a_redirect_to_an_odd_port_is_not_followed(): void {
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args, string $url ): array {
				$reply            = self::reply( 301 );
				$reply['headers'] = [ 'location' => 'http://' . self::OUTSIDE . ':443a/' ];

				return $reply;
			},
			11,
			3
		);

		$this->assertSame( [ 'http://' . self::OUTSIDE . '/moved' ], $this->asked_outside_after( static fn() => LinkChecker::check( 'http://' . self::OUTSIDE . '/moved' ) ) );
	}

	public function test_a_commenters_own_website_is_not_followed(): void {
		$links = LinkReader::page_links(
			'<ol class="wp-block-latest-comments"><li class="wp-block-latest-comments__comment"><a class="wp-block-latest-comments__comment-author" href="http://' . self::OUTSIDE . '/them">Sam</a> on '
			. '<a class="wp-block-latest-comments__comment-link" href="/cakes/">Cakes</a></li></ol>'
			. '<a href="http://' . self::OUTSIDE . '/them" class="wp-block-avatar__link"><img src="a.png" alt=""></a>',
			home_url( '/' )
		);

		$this->assertSame( [ home_url( '/cakes/' ) ], array_column( $links, 'url' ) );
	}

	public function test_a_site_with_more_texts_than_one_check_reads_is_told_so(): void {
		$many = static function ( $posts, \WP_Query $query ) {
			return [ 'post' ] === (array) $query->get( 'post_type' ) && Sources::MAX_TEXTS + 1 === (int) $query->get( 'posts_per_page' )
				? range( 900000, 900000 + Sources::MAX_TEXTS )
				: $posts;
		};
		add_filter( 'posts_pre_query', $many, 10, 2 );

		$this->assertTrue( $this->check()['capped'] );
	}

	public function test_with_changes_switched_off_the_check_runs_and_says_nothing_can_be_saved(): void {
		$cakes = $this->page( 'Our cakes', 'We bake <a href="/gone-page/">celebration cakes</a> to order.' );
		update_option( 'plume_enable_write_tools', 0 );

		$view = $this->check();

		$this->assertSame( 'writes_off', $view['readOnly']['code'] );
		$this->assertNull( $view['blocked'] );
		$this->assertSame( 403, $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_status() );
		$this->assertSame( 0, $this->written );
	}

	public function test_a_written_description_survives_the_next_check_after_the_page_was_edited(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();
		wp_update_post(
			[
				'ID'         => $cakes,
				'post_title' => 'Our celebration cakes',
			]
		);
		$written = $this->rest( 'POST', '/write', [ 'id' => $cakes ] )->get_data()['text'];
		$this->age( 700 );

		$view = $this->check();

		$this->assertSame( $written, $view['pages'][0]['draft'] );
	}

	public function test_the_search_preview_has_the_saved_search_title(): void {
		$cakes = $this->page( 'Home', 'We bake celebration cakes to order, with three days notice.' );
		update_post_meta( $cakes, '_plume_seo_title', 'Cakes made to order in town' );

		$this->assertSame( 'Cakes made to order in town', $this->check()['pages'][0]['search'] );

		update_post_meta( $cakes, '_plume_seo_title', '50% off cakes' );
		$this->assertSame( '50% off cakes', $this->rest( 'GET' )->get_data()['pages'][0]['search'] );

		update_post_meta( $cakes, '_plume_seo_title', '%%title%% %%sep%% %%sitename%%' );
		$this->assertSame( '', $this->rest( 'GET' )->get_data()['pages'][0]['search'] );
	}

	public function test_text_too_long_to_save_is_refused_with_its_reason(): void {
		$cakes = $this->page( 'Our cakes', 'We bake celebration cakes to order, with three days notice.' );
		$this->check();

		$saved = $this->rest( 'POST', '/save', [ 'descriptions' => [ $cakes => str_repeat( 'a', 501 ) ] ] )->get_data();

		$this->assertSame( 'long', ( (array) $saved['refused'] )[ 'd_' . $cakes ] );
		$this->assertSame( '', get_post_meta( $cakes, '_plume_seo_description', true ) );
	}

	public function test_the_export_names_who_ran_the_last_check(): void {
		$this->check();

		$export = CheckPrivacy::export( get_userdata( $this->admin )->user_email );

		$this->assertSame( [ 'Last check started', 'Every month' ], array_column( array_column( array_column( $export['data'], 'data' ), 0 ), 'name' ) );
	}

	public function test_pages_capped_is_set_when_description_visit_limit_is_reached(): void {
		for ( $i = 0; $i < DescriptionReader::MAX_VISITS + 1; $i++ ) {
			$this->page( "Page $i", 'Content.' );
		}

		$view = $this->check();

		$this->assertTrue( $view['pagesCapped'] );
	}

	/**
	 * Run the month's action and its steps, as Action Scheduler would.
	 */
	private function month(): void {
		$before = CheckStore::get()['run'];
		do_action( CheckSchedule::HOOK );
		$run = CheckStore::get()['run'];
		$this->assertNotSame( $before, $run, 'The month started no run.' );
		for ( $i = 0; $i < 30; $i++ ) {
			( new RunEngine() )->run_step( $run );
			if ( ! in_array( ( new RunStore() )->get( $run )['status'], [ RunStore::QUEUED, RunStore::RUNNING ], true ) ) {
				break;
			}
		}
		$this->assertSame( RunStore::DONE, ( new RunStore() )->get( $run )['status'] );
		wp_set_current_user( $this->admin );
	}

	/**
	 * A first check, shown to the administrator, and then a link that has died since.
	 *
	 * @param string $title  The new page's title.
	 * @param int    $author Who wrote it, or 0 for the administrator.
	 */
	private function seen_then_broken( string $title = 'Our bread', int $author = 0 ): int {
		$this->page( 'Old news', 'Read <a href="/gone-page/">last year</a>.' );
		$this->check();

		return $this->page(
			$title,
			'Closed Good Friday, and open again on Saturday morning. Order our <a href="http://' . self::OUTSIDE . '/missing-loaves">loaves at www.elsewhere.example</a> today.',
			[ 'post_author' => $author ? $author : $this->admin ]
		);
	}

	/**
	 * @return object[]
	 */
	private static function mail(): array {
		return array_map(
			// As a mail program would show it.
			static fn( array $mail ): array => [ 'body' => quoted_printable_decode( $mail['body'] ) ] + $mail,
			tests_retrieve_phpmailer_instance()->mock_sent
		);
	}

	public function test_a_month_tells_only_what_is_new_and_tells_it_once(): void {
		$this->seen_then_broken();
		$this->assertSame(
			[
				'monthly' => true,
				'email'   => true,
			],
			CheckSchedule::view()
		);
		$this->assertTrue( as_has_scheduled_action( CheckSchedule::HOOK ) );

		$this->month();

		$this->assertTrue( as_has_scheduled_action( CheckNews::HOOK ), 'The dead link is asked again a day later.' );
		$this->assertSame( [], self::mail() );
		$this->assertNull( CheckNews::card() );

		do_action( CheckNews::HOOK );
		do_action( CheckNews::HOOK );

		$this->assertCount( 1, self::mail() );
		$mail = self::mail()[0];
		$this->assertSame( get_userdata( $this->admin )->user_email, $mail['to'][0][0] );
		// The link and the page to describe that are new, and not the ones seen before.
		$this->assertSame( '1 dead link and 1 page to describe', $mail['subject'] );
		$this->assertStringContainsString( 'text/html', $mail['header'] );
		$this->assertStringContainsString( 'Our bread', $mail['body'] );
		// The sentence before the link starts at a whole word.
		$this->assertStringContainsString( '<br>…again on Saturday morning. Order our <span', $mail['body'] );
		$this->assertStringContainsString( 'loaves at a link', $mail['body'] );
		$this->assertStringNotContainsString( 'missing-loaves', $mail['body'] );
		$this->assertStringNotContainsString( 'last year', $mail['body'] );
		$this->assertStringContainsString( 'page=plume-site-check', $mail['body'] );
		$this->assertSame( '1 dead link, 1 page without a description', CheckNews::card()['text'] );
		$this->assertSame( $this->admin, get_current_user_id() );

		$this->month();
		do_action( CheckNews::HOOK );

		$this->assertCount( 1, self::mail() );
		$this->assertNull( CheckNews::card() );
	}

	public function test_a_link_that_answers_a_day_later_is_not_told(): void {
		$this->seen_then_broken();
		$this->month();
		$this->mended = true;

		do_action( CheckNews::HOOK );

		$this->assertSame( '1 page to describe', self::mail()[0]['subject'] );
		$this->assertSame( [], preg_grep( '/loaves/', array_column( CheckStore::get()['result']['rows'], 'url' ) ) );
	}

	public function test_what_was_left_alone_is_not_news(): void {
		$this->planted();
		$links = self::by_words( $this->check() );
		$this->rest( 'POST', '/leave', [ 'key' => $links['shop']['key'] ] );
		// As after a month in which the finding was not there.
		CheckStore::update(
			static function ( array $check ): array {
				$check['result']['rows']  = [];
				$check['result']['pages'] = [];

				return $check;
			}
		);

		$this->month();

		$news = CheckStore::get()['news'];
		$this->assertNotContains( $links['shop']['key'], $news['rows'] );
		$this->assertContains( $links['wedding cakes']['key'], $news['rows'] );
	}

	/**
	 * @dataProvider endings
	 *
	 * @param string $ending What happens before the month comes round.
	 */
	public function test_nothing_runs_once_it_may_not( string $ending ): void {
		$this->seen_then_broken();
		$run = CheckStore::get()['run'];
		if ( 'switched off' === $ending ) {
			$this->assertSame( 200, $this->rest( 'POST', '/settings', [ 'monthly' => false ] )->get_status() );
		} elseif ( 'licence ended' === $ending ) {
			SiteCheck::check_licence_with( static fn(): bool => false );
		} else {
			( new \WP_User( $this->admin ) )->set_role( 'editor' );
		}

		do_action( CheckSchedule::HOOK );

		$this->assertSame( $run, CheckStore::get()['run'] );
		$this->assertFalse( CheckSchedule::switches()['monthly'] );
		$this->assertFalse( as_has_scheduled_action( CheckSchedule::HOOK ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function endings(): array {
		return [
			'switched off'  => [ 'switched off' ],
			'licence ended' => [ 'licence ended' ],
			'no longer an administrator' => [ 'demoted' ],
		];
	}

	public function test_switching_off_stops_the_second_look_and_the_email(): void {
		$this->seen_then_broken();
		$this->month();

		$this->rest( 'POST', '/settings', [ 'monthly' => false ] );
		do_action( CheckNews::HOOK );

		$this->assertFalse( as_has_scheduled_action( CheckNews::HOOK ) );
		$this->assertNull( CheckStore::get()['news'] );
		$this->assertSame( [], self::mail() );
	}

	public function test_switched_off_during_the_months_run_the_last_findings_stay(): void {
		$this->seen_then_broken();
		do_action( CheckSchedule::HOOK );
		$run = CheckStore::get()['run'];
		wp_set_current_user( $this->admin );
		$this->rest( 'POST', '/settings', [ 'monthly' => false ] );

		( new RunEngine() )->run_step( $run );

		$this->assertSame( RunStore::FAILED, ( new RunStore() )->get( $run )['status'] );
		$this->assertSame( 'ready', $this->rest( 'GET' )->get_data()['status'] );
	}

	public function test_email_off_still_leaves_the_card(): void {
		$this->seen_then_broken();
		$this->rest( 'POST', '/settings', [ 'email' => false ] );
		$this->month();

		do_action( CheckNews::HOOK );

		$this->assertSame( [], self::mail() );
		$this->assertNotNull( CheckNews::card() );
		$this->assertContains( 'Site check', array_column( [ Menu::home_links( [] )['card'] ?? [] ], 'title' ) );
	}

	public function test_only_an_administrator_sees_or_changes_the_switches(): void {
		$this->seen_then_broken();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertArrayNotHasKey( 'switches', $this->rest( 'GET' )->get_data() );
		$this->assertSame( 403, $this->rest( 'POST', '/settings', [ 'monthly' => false ] )->get_status() );
		$this->assertTrue( CheckSchedule::switches()['monthly'] );

		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $other );
		$view = $this->rest( 'GET' )->get_data();
		// The email goes to somebody else, so theirs reads off.
		$this->assertSame(
			[
				'monthly' => true,
				'email'   => false,
			],
			$view['switches']
		);
		// Taking over the month does not sign them up for the email.
		$this->rest( 'POST', '/settings', [ 'monthly' => true ] );
		$this->assertSame( $other, CheckSchedule::switches()['user'] );
		$this->assertFalse( CheckSchedule::switches()['email'] );
		$this->rest( 'POST', '/settings', [ 'email' => true ] );
		$this->assertTrue( CheckSchedule::switches()['email'] );
	}

	public function test_changing_a_switch_does_not_move_the_waiting_month(): void {
		$this->seen_then_broken();
		as_unschedule_all_actions( CheckSchedule::HOOK );
		$soon = time() + HOUR_IN_SECONDS;
		as_schedule_single_action( $soon, CheckSchedule::HOOK, [], RunEngine::GROUP );

		$this->rest( 'POST', '/settings', [ 'email' => false ] );

		$this->assertSame( $soon, as_next_scheduled_action( CheckSchedule::HOOK ) );
	}

	public function test_a_switch_turned_off_stays_off(): void {
		$this->seen_then_broken();
		$this->rest( 'POST', '/settings', [ 'monthly' => false ] );

		$view = $this->rest( 'GET' )->get_data();

		$this->assertFalse( $view['switches']['monthly'] );
		$this->assertFalse( as_has_scheduled_action( CheckSchedule::HOOK ) );
	}

	public function test_without_a_licence_the_switches_cannot_be_turned_on(): void {
		SiteCheck::check_licence_with( static fn(): bool => false );

		$this->assertSame( 403, $this->rest( 'POST', '/settings', [ 'monthly' => true ] )->get_status() );
		$this->assertSame( 200, $this->rest( 'POST', '/settings', [ 'monthly' => false ] )->get_status() );
		$this->assertFalse( as_has_scheduled_action( CheckSchedule::HOOK ) );
	}

	public function test_link_words_and_what_follows_them_do_not_join_into_an_address(): void {
		$this->page( 'Old news', 'Read <a href="/gone-page/">last year</a>.' );
		$this->check();
		$this->page( 'Our bread', 'Order our <a href="http://' . self::OUTSIDE . '/missing-loaves">evil</a>.com/offer today.', [ 'post_author' => $this->admin ] );
		$this->month();

		do_action( CheckNews::HOOK );

		$this->assertStringContainsString( 'evil .com/offer', wp_strip_all_tags( self::mail()[0]['body'] ) );
	}

	public function test_a_run_that_starts_late_is_followed_by_a_full_gap(): void {
		$this->seen_then_broken();
		// The chosen day is two days off, as when a run for last month only starts now.
		CheckSchedule::change( static fn( array $now ): array => [ 'day' => (int) wp_date( 'j', time() + 2 * DAY_IN_SECONDS ) ] + $now );

		$this->month();

		$this->assertGreaterThan( time() + 19 * DAY_IN_SECONDS, as_next_scheduled_action( CheckSchedule::HOOK ) );
	}

	public function test_a_second_look_that_cannot_run_gives_up_after_a_week(): void {
		$this->seen_then_broken();
		$this->month();
		CheckStore::update(
			static function ( array $check ): array {
				$check['news']['at'] = time() - WEEK_IN_SECONDS - 60;

				return $check;
			}
		);
		add_filter( 'plume_background_runs_enabled', '__return_false' );

		do_action( CheckNews::HOOK );

		$this->assertNull( CheckStore::get()['news'] );
		$this->assertFalse( as_has_scheduled_action( CheckNews::HOOK ) );
	}

	public function test_a_second_look_that_went_missing_is_put_back_by_cron(): void {
		$this->seen_then_broken();
		$this->month();
		as_unschedule_all_actions( CheckNews::HOOK );
		add_filter( 'wp_doing_cron', '__return_true' );

		CheckSchedule::heal();

		$this->assertTrue( as_has_scheduled_action( CheckNews::HOOK ) );
	}

	public function test_the_email_quotes_nobody_who_may_not_edit(): void {
		$this->seen_then_broken( 'Spam at evil.example', self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->month();

		do_action( CheckNews::HOOK );

		$this->assertStringNotContainsString( 'Spam', self::mail()[0]['body'] );
		$this->assertStringNotContainsString( 'loaves', self::mail()[0]['body'] );
	}

	public function test_without_the_person_it_runs_as_the_month_stops(): void {
		$this->check();

		CheckPrivacy::erase( get_userdata( $this->admin )->user_email );

		$this->assertSame( 0, CheckSchedule::switches()['user'] );
		$this->assertFalse( CheckSchedule::switches()['monthly'] );
		$this->assertFalse( as_has_scheduled_action( CheckSchedule::HOOK ) );
	}
}
