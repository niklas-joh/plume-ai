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
		$this->assertStringStartsWith( 'Another app suggests this. Nothing is saved until you say so. It waits until ', $chat['messages'][0]['content'] );

		$plan = $this->waiting_plan( $chat['id'] );
		$this->assertFalse( $plan['can_always_allow'] );
		$this->assertArrayNotHasKey( 'meta_fields', $plan );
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
