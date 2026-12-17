<?php
/**
 * Tests for the content type the Generator writes: the form list, the route's checks and the prompt.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Generator;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Generator\GeneratorModule;
use PHPUnit\Framework\TestCase;

/**
 * The Generator can write a page, or any type the site owner allows, and never obeys the chat write-tools switch.
 *
 * @since NEXT_VERSION
 */
class GeneratorPostTypeTest extends TestCase {

	/**
	 * Option reads, by key. Anything not set returns the default.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Option keys that were read.
	 *
	 * @var list<string>
	 */
	private array $options_read = [];

	/**
	 * Capabilities the current user holds.
	 *
	 * @var list<string>
	 */
	private array $caps = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options      = [];
		$this->options_read = [];
		$this->caps         = [ 'edit_posts', 'publish_posts', 'edit_pages', 'publish_pages' ];

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'get_option' )->alias(
			function ( string $key, $default = false ) {
				$this->options_read[] = $key;
				return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_post_type_object' )->alias(
			static function ( string $slug ) {
				$types = [
					'post'       => [ 'Post', 'posts', 'edit_posts', 'publish_posts', true ],
					'page'       => [ 'Page', 'pages', 'edit_pages', 'publish_pages', true ],
					'attachment' => [ 'Media', 'media', 'upload_files', 'publish_posts', true ],
					'product'    => [ 'Product', 'products', 'edit_products', 'publish_products', true ],
					'hidden'     => [ 'Hidden', '', 'edit_posts', 'publish_posts', false ],
				];
				if ( ! isset( $types[ $slug ] ) ) {
					return null;
				}
				[ $label, $base, $create, $publish, $rest ] = $types[ $slug ];
				$obj               = new \WP_Post_Type();
				$obj->cap          = (object) [
					'create_posts'  => $create,
					'publish_posts' => $publish,
				];
				$obj->labels       = (object) [ 'singular_name' => $label ];
				$obj->show_in_rest = $rest;
				$obj->rest_base    = $base;
				return $obj;
			}
		);
		// Everything supports the editor except media, as in core.
		Functions\when( 'post_type_supports' )->alias( static fn( string $slug, string $feature ): bool => ! ( 'attachment' === $slug && 'editor' === $feature ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a /generate request for a type.
	 *
	 * @param string|null $post_type Type to ask for, or null to send none.
	 * @return \WP_REST_Request
	 */
	private function request( ?string $post_type ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'title', 'About us' );
		$request->set_param( 'keywords', '' );
		$request->set_param( 'tone', 'professional' );
		$request->set_param( 'length', 'short' );
		if ( null !== $post_type ) {
			$request->set_param( 'post_type', $post_type );
		}
		return $request;
	}

	// ── the form list ─────────────────────────────────────────────────────────

	public function test_the_form_offers_the_post_first_then_the_allowed_page(): void {
		$list = GeneratorModule::form_post_types();

		$this->assertSame( [ 'post', 'page' ], array_column( $list, 'slug' ), 'The default allowed types are post and page.' );
		$this->assertSame(
			[
				'slug'        => 'page',
				'label'       => 'Page',
				'restBase'    => 'pages',
				'canSchedule' => true,
			],
			$list[1]
		);
		$this->assertSame( 'Post', $list[0]['label'] );
		$this->assertSame( 'posts', $list[0]['restBase'] );
	}

	public function test_the_post_is_offered_even_when_the_site_owner_did_not_allow_it(): void {
		$this->options['plume_allowed_post_types'] = [ 'page' ];

		$this->assertSame( [ 'post', 'page' ], array_column( GeneratorModule::form_post_types(), 'slug' ) );
	}

	public function test_a_type_the_owner_did_not_allow_is_not_offered(): void {
		$this->options['plume_allowed_post_types'] = [ 'post' ];

		$this->assertSame( [ 'post' ], array_column( GeneratorModule::form_post_types(), 'slug' ) );
	}

	public function test_media_and_types_without_an_editor_or_the_rest_api_are_not_offered(): void {
		$this->options['plume_allowed_post_types'] = [ 'post', 'page', 'attachment', 'hidden', 'unknown', 7 ];
		$this->caps[]                             = 'upload_files';

		$this->assertSame( [ 'post', 'page' ], array_column( GeneratorModule::form_post_types(), 'slug' ) );
	}

	public function test_a_person_who_may_not_create_pages_is_not_offered_them(): void {
		$this->caps = [ 'edit_posts' ];

		$this->assertSame( [ 'post' ], array_column( GeneratorModule::form_post_types(), 'slug' ) );
	}

	public function test_scheduling_is_judged_per_type(): void {
		$this->caps = [ 'edit_posts', 'publish_posts', 'edit_pages' ];

		$list = GeneratorModule::form_post_types();

		$this->assertTrue( $list[0]['canSchedule'] );
		$this->assertFalse( $list[1]['canSchedule'], 'May create pages but not publish them.' );
		$this->assertTrue( GeneratorModule::can_schedule() );
		$this->assertFalse( GeneratorModule::can_schedule( 'page' ) );
	}

	public function test_the_form_list_does_not_read_the_chat_write_tools_switch(): void {
		$this->options['plume_enable_write_tools'] = false;

		$list = GeneratorModule::form_post_types();

		$this->assertSame( [ 'post', 'page' ], array_column( $list, 'slug' ), 'Pages stay offered with the chat switch off.' );
		$this->assertNotContains( 'plume_enable_write_tools', $this->options_read );
	}

	// ── the route's checks ────────────────────────────────────────────────────

	/**
	 * The refusals that must come before the provider, so no credits are spent.
	 *
	 * @return array<string, array{0: string, 1: int, 2: string}>
	 */
	public static function refused_types(): array {
		return [
			'not in the allowed list'            => [ 'product', 400, 'rest_invalid_param' ],
			'media, which has no editor'         => [ 'attachment', 400, 'rest_invalid_param' ],
			'a type that is not in the REST API' => [ 'hidden', 400, 'rest_invalid_param' ],
			'a type that does not exist'         => [ 'nope', 400, 'rest_invalid_param' ],
		];
	}

	/**
	 * @dataProvider refused_types
	 *
	 * @param string $type   Requested type.
	 * @param int    $status Expected HTTP status.
	 * @param string $code   Expected error code.
	 */
	public function test_a_type_that_cannot_be_written_is_refused_before_any_provider_call( string $type, int $status, string $code ): void {
		$this->options['plume_allowed_post_types'] = [ 'post', 'page', 'attachment', 'hidden', 'nope' ];
		$this->caps[]                             = 'upload_files';
		Functions\expect( 'wp_remote_post' )->never();

		$response = GeneratorModule::handle_generate( $this->request( $type ) );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $code, $response->data['code'] );
	}

	public function test_a_page_is_refused_when_the_person_may_not_create_pages(): void {
		$this->caps = [ 'edit_posts' ];
		Functions\expect( 'wp_remote_post' )->never();

		$response = GeneratorModule::handle_generate( $this->request( 'page' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_cannot_create', $response->data['code'] );
	}

	public function test_a_schedule_for_a_page_needs_the_page_publish_capability(): void {
		// May publish posts, may create pages, may not publish pages.
		$this->caps = [ 'edit_posts', 'publish_posts', 'edit_pages' ];
		Functions\expect( 'wp_remote_post' )->never();

		$request = $this->request( 'page' );
		$request->set_param( 'schedule_at', '2030-01-01T09:00' );
		$response = GeneratorModule::handle_generate( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_cannot_publish', $response->data['code'] );
	}

	public function test_the_route_declares_the_type_argument_with_a_post_default(): void {
		$registered = null;
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $ns, string $route, array $args ) use ( &$registered ): void {
				$registered = $args;
			}
		);

		GeneratorModule::register_routes();

		$arg = $registered['args']['post_type'];
		$this->assertSame( 'post', $arg['default'] );
		$this->assertFalse( $arg['required'] );
		$this->assertSame( 'sanitize_key', $arg['sanitize_callback'] );
		$this->assertArrayNotHasKey( 'enum', $arg, 'The allowed list is an option, so it is checked at request time.' );
	}

	public function test_a_page_is_saved_as_a_page_on_the_one_shot_path(): void {
		$this->options['plume_default_provider']   = 'claude';
		$this->options['plume_site_token']         = 'site-token';
		$this->options['plume_allowed_post_types'] = [ 'post', 'page' ];

		$inserted = [];
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $h, $v ) => $v );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );
		Functions\when( 'wp_remote_post' )->justReturn(
			[
				'response' => [ 'code' => 200 ],
				'body'     => json_encode(
					[
						'content'         => 'Page body.',
						'credits_charged' => 1,
						'model'           => 'claude-sonnet-4-6',
						'usage'           => [ 'input_tokens' => 10, 'output_tokens' => 20 ],
					]
				),
			]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		Functions\when( 'has_blocks' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $data ) use ( &$inserted ) {
				$inserted[] = $data;
				return 99;
			}
		);
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://localhost/wp-admin/post.php?post=99&action=edit' );

		$response = GeneratorModule::handle_generate( $this->request( 'page' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'page', $response->data['post_type'] );
		$this->assertSame( 'page', $inserted[0]['post_type'] );
	}

	// ── the prompt ────────────────────────────────────────────────────────────

	public function test_the_post_prompt_is_the_same_with_or_without_the_type_argument(): void {
		$this->assertSame(
			GeneratorModule::build_prompt( 'Winter', 'soil', 'warm', 'short' ),
			GeneratorModule::build_prompt( 'Winter', 'soil', 'warm', 'short', 'post' )
		);
	}

	public function test_the_page_prompt_asks_for_a_standing_page(): void {
		$expected = "Write a complete web page for a website, with the following specifications:\n\n"
			. "Title: About us\n"
			. "Keywords to include: team\n"
			. "Tone: warm\n"
			. "Length: approximately 300 to 500 words\n\n"
			. 'Write it in Markdown. Use ## for main section headings and ### for sub-headings. '
			. 'This is a standing page of the website, not a dated blog entry. '
			. 'Return only the body, with no title, no preamble and no code fence around it.';

		$this->assertSame( $expected, GeneratorModule::build_prompt( 'About us', 'team', 'warm', 'short', 'page' ) );
		$this->assertDoesNotMatchRegularExpression( '/[–—]/u', $expected, 'No dashes in the page wording.' );
	}

	public function test_another_type_is_asked_for_as_site_content_without_the_page_sentence(): void {
		$prompt = GeneratorModule::build_prompt( 'Mug', '', 'warm', 'long', 'product' );

		$this->assertStringStartsWith( 'Write a complete piece of website content for a website,', $prompt );
		$this->assertStringNotContainsString( 'standing page', $prompt );
		$this->assertStringNotContainsString( 'Keywords to include', $prompt );
		$this->assertStringContainsString( 'approximately 1200 to 1800 words', $prompt );
		$this->assertStringNotContainsString( 'product', $prompt, 'The slug is not put in the prompt.' );
	}
}
