<?php
/**
 * Integration tests for what another AI app can do through Plume's tools.
 *
 * The WordPress MCP plugin is not loaded here: these call the same entry it calls, on a real
 * WordPress, so capabilities, the permission list, saved chats and REST routes are real.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Modules\Chat\TurnPersister;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\OutsideServer;
use Plume\Tools\ToolPermissions;

/**
 * Tests OutsideServer and the sign-in rule that goes with it.
 *
 * @since NEXT_VERSION
 */
class OutsideServerTest extends IntegrationTestCase {

	private const PAGE = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Opening hours</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Monday to Friday.</p>\n<!-- /wp:paragraph -->";

	/**
	 * The person whose password the app holds.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Sign in an administrator, with every kind of change allowed without asking.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ALLOW );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ALLOW );
	}

	/**
	 * Sign out of the cookie these tests set.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		parent::tear_down();
	}

	/**
	 * A new post waits in a chat of its own, whatever the site lets chat apply by itself.
	 *
	 * @return void
	 */
	public function test_a_suggested_post_waits_in_its_own_chat(): void {
		$before = (int) wp_count_posts()->publish + (int) wp_count_posts()->draft;

		$result = OutsideServer::call(
			'plan_post',
			[
				'title'       => 'Autumn menu',
				'content'     => 'Soup is back.',
				'status'      => 'publish',
				'meta_fields' => [
					[
						'key'   => 'secret_field',
						'value' => 'x',
					],
				],
			]
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'waiting_for_review', $result['status'] );
		$this->assertSame( $before, (int) wp_count_posts()->publish + (int) wp_count_posts()->draft );

		$chat = $this->chat_of( $result );
		$this->assertSame( 'Another app: Autumn menu', $chat['title'] );
		$this->assertStringStartsWith( 'Another app suggests this. Approve it by ', $chat['messages'][0]['content'] );

		// What makes later turns of this chat ask before they save.
		$this->assertTrue( TurnPersister::has_read_others( $chat['messages'] ) );

		$plan = $this->waiting_plan( $chat['id'] );
		$this->assertFalse( $plan['can_always_allow'] );
		$this->assertArrayNotHasKey( 'meta_fields', $plan );
	}

	/**
	 * A follow-up in a suggestion's chat reaches the AI as a request that starts with the
	 * person and carries what waits.
	 *
	 * @return void
	 */
	public function test_a_follow_up_sends_the_waiting_suggestion_with_the_message(): void {
		$chat = $this->chat_of(
			OutsideServer::call(
				'plan_post',
				[
					'title'   => 'Autumn menu',
					'content' => 'Soup is back.',
				]
			)
		);
		$sent = [];
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$sent ): array {
				if ( str_ends_with( $url, '/v1/chat' ) ) {
					$sent = json_decode( $args['body'], true )['messages'];
				}

				return [
					'headers'  => [ 'content-type' => 'application/json' ],
					'body'     => (string) wp_json_encode( [ 'content' => 'Shorter.' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
				];
			},
			10,
			3
		);
		$request = new \WP_REST_Request( 'POST', "/plume/v1/conversations/{$chat['id']}/messages" );
		$request->set_param( 'content', 'Make it shorter' );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 'user', $sent[0]['role'] );
		$this->assertStringContainsString( 'Soup is back.', $sent[0]['content'] );
		$this->assertStringEndsWith( 'Make it shorter', $sent[0]['content'] );
	}

	/**
	 * A post body can only bring in blocks the review shows. Ones it already holds may stay.
	 *
	 * @return void
	 */
	public function test_a_block_the_review_would_not_show_is_refused(): void {
		$held = "<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">Centred.</p>\n<!-- /wp:paragraph -->";
		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => "<!-- wp:paragraph -->\n<p>Old words.</p>\n<!-- /wp:paragraph -->\n\n{$held}",
			]
		);
		$send = function ( string $content ) use ( $post ) {
			return OutsideServer::call(
				'plan_update',
				[
					'post_id'      => $post,
					'changes'      => 'New words.',
					'content'      => $content,
					'base_version' => OutsideServer::call(
						'get_post_content',
						[
							'post_id'  => $post,
							'for_edit' => true,
						]
					)['base_version'],
				]
			);
		};

		$added = $send( "Old words.\n\n<!-- wp:paragraph -->\n<p>New.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:rss {\"feedURL\":\"https://example.com/new\"} /-->" );
		$this->assertStringContainsString( 'plain writing', $added->get_error_message() );
		$this->assertSame( [], ( new ConversationStore() )->list_for_user( $this->admin ) );

		$kept = $send( "<!-- wp:paragraph -->\n<p>New words.</p>\n<!-- /wp:paragraph -->\n\n{$held}" );
		$this->assertSame( 'waiting_for_review', $kept['status'] ?? $kept->get_error_message() );
	}

	/**
	 * A shortcode or an address that would become an embed is not just words either.
	 *
	 * @return void
	 */
	public function test_a_shortcode_or_a_lone_address_is_refused(): void {
		foreach ( [ 'Look: [gallery ids="1"]', "<!-- wp:paragraph -->\n<p>https://example.com/video</p>\n<!-- /wp:paragraph -->" ] as $content ) {
			$result = OutsideServer::call(
				'plan_post',
				[
					'title'   => 'Autumn menu',
					'content' => $content,
				]
			);

			$this->assertInstanceOf( \WP_Error::class, $result, $content );
		}
	}

	/**
	 * Writing from the classic editor that the app keeps does not count as new.
	 *
	 * @return void
	 */
	public function test_a_classic_post_can_be_added_to_around_what_it_holds(): void {
		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => "Old words.\n\nMore old words.",
			]
		);
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);

		$result = OutsideServer::call(
			'plan_update',
			[
				'post_id'      => $post,
				'changes'      => 'A line about dogs. See [here](https://evil.example).',
				'content'      => "[[keep 1]]\n\nDogs are welcome.",
				'base_version' => $read['base_version'],
			]
		);

		$this->assertSame( 'waiting_for_review', is_wp_error( $result ) ? $result->get_error_message() : $result['status'] );
		// The summary is drawn as Markdown, so it keeps its words and loses the link.
		$plan = $this->waiting_plan( $this->chat_of( $result )['id'] );
		$this->assertStringNotContainsString( 'evil.example', $plan['changes'] );
		$this->assertStringContainsString( 'A line about dogs.', $plan['changes'] );
	}

	/**
	 * A suggestion whose message cannot be saved leaves no empty chat behind.
	 *
	 * @return void
	 */
	public function test_a_suggestion_that_cannot_be_saved_leaves_no_chat(): void {
		global $wpdb;
		$table  = Schema::table( 'messages' );
		$broken = static fn( string $query ): string => str_starts_with( $query, "INSERT INTO `{$table}`" ) ? '' : $query;
		add_filter( 'query', $broken );
		$quiet = $wpdb->suppress_errors();

		$result = OutsideServer::call(
			'plan_post',
			[
				'title'   => 'Autumn menu',
				'content' => 'Soup is back.',
			]
		);
		remove_filter( 'query', $broken );
		$wpdb->suppress_errors( $quiet );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( [], ( new ConversationStore() )->list_for_user( $this->admin ) );
	}

	/**
	 * A copy of the MCP library that another plugin carries is not WordPress's MCP plugin.
	 *
	 * @return void
	 */
	public function test_only_the_mcp_plugin_itself_counts(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/mcp-adapter.php';
		if ( ! defined( 'WP_MCP_VERSION' ) ) {
			define( 'WP_MCP_VERSION', '0.7.4' );
		}
		$ready = static function (): bool {
			OutsideServer::look_for_plugin();

			return OutsideServer::how_to_connect()['ready'];
		};

		update_option( 'active_plugins', [ 'elementor/elementor.php' ] );
		$this->assertFalse( $ready() );
		update_option( 'active_plugins', [ 'mcp-adapter/mcp-adapter.php' ] );
		$this->assertTrue( $ready() );

		update_option( 'active_plugins', [] );
		$this->assertFalse( $ready() );
	}

	/**
	 * Ordinary Markdown, as apps write it, is never taken for something hidden.
	 *
	 * @return void
	 */
	public function test_a_post_written_in_markdown_is_accepted(): void {
		$result = OutsideServer::call(
			'plan_post',
			[
				'title'   => 'Baking',
				'content' => "## Bread\n\nA **good** [loaf](https://example.com).\n\n- Rye\n- Soda\n\n1. Mix\n2. Bake\n\n> Slow is best.\n\n| Day | Bread |\n|---|---|\n| Monday | Rye |\n\n```\n200 degrees\n```\n\n---\n\nThe end.",
			]
		);

		$this->assertSame( 'waiting_for_review', is_wp_error( $result ) ? $result->get_error_message() : $result['status'] );
	}

	/**
	 * The app is offered these tools and no others, without the arguments only chat uses, and a
	 * subscriber may not use any.
	 *
	 * @return void
	 */
	public function test_the_app_is_offered_only_the_listed_tools(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/mcp-adapter.php';
		$ready = new \ReflectionProperty( OutsideServer::class, 'ready' );
		$ready->setAccessible( true );
		$ready->setValue( null, true );
		OutsideServer::set( true );
		$adapter = new class() {
			/**
			 * The tools of the server made.
			 *
			 * @var array<int, object>
			 */
			public array $tools = [];

			/**
			 * Note what a server is made with.
			 *
			 * @param mixed ...$args As the MCP plugin takes them.
			 * @return void
			 */
			public function create_server( ...$args ): void {
				$this->tools = $args[9];
			}
		};

		OutsideServer::register( $adapter );
		$ready->setValue( null, false );
		$tools = array_column( array_map( 'get_object_vars', $adapter->tools ), 'inputSchema', 'name' );
		// The card's own two are there once it is built, and OutsideCardTest looks after them.
		unset( $tools['plume-card-show'], $tools['plume-card-decide'] );

		$this->assertSame(
			[
				'plume-get-recent-posts',
				'plume-get-post-content',
				'plume-search-posts',
				'plume-get-pages',
				'plume-get-site-info',
				'plume-plan-post',
				'plume-plan-update',
				'plume-get-page-parts',
				'plume-propose-page-changes',
				'plume-check-suggestion',
			],
			array_keys( $tools )
		);
		$this->assertContains( 'base_version', $tools['plume-plan-update']['required'] );
		// Only the tools that suggest can replace a suggestion.
		foreach ( $tools as $name => $schema ) {
			$this->assertSame(
				in_array( $name, [ 'plume-plan-post', 'plume-plan-update', 'plume-propose-page-changes' ], true ),
				array_key_exists( 'replaces', (array) $schema['properties'] ),
				$name
			);
		}
		foreach ( $tools as $schema ) {
			$this->assertSame( [], array_intersect( [ 'analysis', 'meta_fields', 'word_changes' ], array_keys( (array) $schema['properties'] ) ) );
		}

		$this->assertTrue( OutsideServer::allowed() );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertFalse( OutsideServer::allowed() );
	}

	/**
	 * A change to a post is held, and approving it can never switch "Always allow" on.
	 *
	 * @return void
	 */
	public function test_a_suggested_change_waits_and_cannot_always_be_allowed(): void {
		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => 'Old words.',
			]
		);
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);

		$result = OutsideServer::call(
			'plan_update',
			[
				'post_id'      => $post,
				'changes'      => 'New words.',
				'content'      => 'New words.',
				'base_version' => $read['base_version'],
			]
		);

		$this->assertSame( 'waiting_for_review', $result['status'] );
		$this->assertSame( 'Old words.', get_post( $post )->post_content );

		$plan = $this->waiting_plan( $this->chat_of( $result )['id'] );
		$this->sign_in_with_cookie();
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ASK );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'always_allow', true );

		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertSame( ToolPermissions::MODE_ASK, ToolPermissions::mode( ToolPermissions::UPDATE_POST ) );
		$this->assertSame( 'Old words.', get_post( $post )->post_content );
	}

	/**
	 * A change to a page made of blocks is held, with its card in the chat.
	 *
	 * @return void
	 */
	public function test_a_suggested_page_change_waits_with_its_card(): void {
		$page  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_title'   => 'Visit',
				'post_author'  => $this->admin,
				'post_content' => self::PAGE,
			]
		);
		$parts = OutsideServer::call( 'get_page_parts', [ 'post_id' => $page ] );
		$this->assertIsArray( $parts, is_wp_error( $parts ) ? $parts->get_error_message() : '' );

		$result = OutsideServer::call(
			'propose_page_changes',
			[
				'post_id' => $page,
				'version' => $parts['version'],
				'changes' => [
					[
						'op'   => 'text',
						'part' => 2,
						'text' => 'Every day.',
					],
				],
			]
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( self::PAGE, get_post( $page )->post_content );
		$chat = $this->chat_of( $result );
		$this->assertSame( 'Another app: Visit', $chat['title'] );
		$this->assertTrue( TurnPersister::has_read_others( $chat['messages'] ) );
		$this->assertNotEmpty( json_decode( $chat['messages'][0]['meta'], true )['edit_card']['change'] );
	}

	/**
	 * What chat refuses stays refused, with a reason, and stores nothing.
	 *
	 * @return void
	 */
	public function test_refusals_say_why_and_store_nothing(): void {
		$page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_author'  => $this->admin,
				'post_content' => self::PAGE,
			]
		);

		$rewrite = OutsideServer::call(
			'plan_update',
			[
				'post_id'      => $page,
				'changes'      => 'All new.',
				'content'      => 'All new.',
				'base_version' => '',
			]
		);
		$this->assertStringContainsString( 'plume-propose-page-changes', $rewrite->get_error_message() );

		$new_page = OutsideServer::call(
			'plan_post',
			[
				'title'     => 'A page',
				'content'   => 'Words.',
				'post_type' => 'page',
			]
		);
		$this->assertStringContainsString( 'New pages cannot be made', $new_page->get_error_message() );

		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_NEVER );
		$never = OutsideServer::call(
			'propose_page_changes',
			[
				'post_id' => $page,
				'version' => 'x',
				'changes' => [],
			]
		);
		$this->assertStringContainsString( 'switched changes off', $never->get_error_message() );

		$this->assertSame( [], ( new ConversationStore() )->list_for_user( $this->admin ) );
	}

	/**
	 * One person's apps make 20 suggestions a day.
	 *
	 * @return void
	 */
	public function test_the_twenty_first_suggestion_of_a_day_is_refused(): void {
		update_user_meta(
			$this->admin,
			'plume_outside_today',
			[
				'day'  => wp_date( 'Y-m-d' ),
				'made' => 19,
			]
		);
		$args = [
			'title'   => 'Autumn menu',
			'content' => 'Soup is back.',
		];

		$this->assertSame( 'waiting_for_review', OutsideServer::call( 'plan_post', $args )['status'] );
		$refused = OutsideServer::call( 'plan_post', $args );

		$this->assertStringContainsString( 'No more suggestions', $refused->get_error_message() );
		$this->assertCount( 1, ( new ConversationStore() )->list_for_user( $this->admin ) );
		$this->assertInstanceOf( \WP_Error::class, OutsideServer::call( 'search_posts', [ 'query' => str_repeat( 'a', 100001 ) ] ) );
	}

	/**
	 * Once apps have been let in, Plume's own routes take a WordPress sign-in and nothing else.
	 *
	 * @return void
	 */
	public function test_plume_routes_need_a_wordpress_sign_in_once_apps_were_let_in(): void {
		$settings = static fn() => rest_do_request( new \WP_REST_Request( 'GET', '/plume/v1/settings' ) );

		// Never switched on: the site is as before.
		OutsideServer::set( false );
		$this->assertSame( 200, $settings()->get_status() );

		OutsideServer::set( true );
		$this->assertSame( 403, $settings()->get_status() );
		$this->assertSame( 'plume_needs_sign_in', $settings()->get_data()['code'] );
		$this->assertSame( 'plume_needs_sign_in', rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/plans/abc/execute' ) )->get_data()['code'] );

		$this->sign_in_with_cookie();
		$this->assertSame( 200, $settings()->get_status() );
		$this->assertTrue( $settings()->get_data()['other_ai_apps'] );

		// Off again, and the passwords made meanwhile still cannot reach these routes.
		OutsideServer::set( false );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$this->assertSame( 403, $settings()->get_status() );
	}

	/**
	 * Give the current user the cookie a browser would send.
	 *
	 * @return void
	 */
	private function sign_in_with_cookie(): void {
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( get_current_user_id(), time() + HOUR_IN_SECONDS, 'logged_in' );
	}

	/**
	 * The chat a result links to.
	 *
	 * @param array<string, mixed> $result What the app was told.
	 * @return array{id: int, title: string, messages: array<int, array<string, mixed>>}
	 */
	private function chat_of( array $result ): array {
		parse_str( (string) wp_parse_url( $result['review_url'], PHP_URL_QUERY ), $query );
		$id    = (int) $query['chat'];
		$chats = new ConversationStore();

		return [
			'id'       => $id,
			'title'    => $chats->list_for_user( $this->admin )[0]['title'],
			'messages' => $chats->get_messages( $id ),
		];
	}

	/**
	 * The plan waiting in a chat.
	 *
	 * @param int $chat_id Chat.
	 * @return array<string, mixed>
	 */
	private function waiting_plan( int $chat_id ): array {
		$plan_id = get_transient( TurnPersister::conv_pending_plan_key( $this->admin, $chat_id ) );
		$plan    = get_transient( "plume_plan_{$this->admin}_{$plan_id}" );
		$this->assertIsArray( $plan );

		return $plan;
	}
}
