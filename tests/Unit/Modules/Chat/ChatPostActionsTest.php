<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatPostActions;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Plume\Modules\Chat\ChatPostActions
 * @since NEXT_VERSION
 */
class ChatPostActionsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The post's state has its own integration tests.
		\Patchwork\redefine( 'Plume\\Content\\PostState::of', fn() => [] );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function post( int $id, string $type = 'post', string $status = 'publish' ): \WP_Post {
		$post              = new \WP_Post();
		$post->ID          = $id;
		$post->post_type   = $type;
		$post->post_status = $status;
		return $post;
	}

	// ── from_tool_result ────────────────────────────────────────────────────

	public function test_a_successful_seo_call_is_recorded(): void {
		$this->assertSame(
			[ 'action' => 'seo_applied', 'post_id' => 7 ],
			ChatPostActions::from_tool_result( 'generate_seo_meta', [ 'post_id' => 7, 'applied' => [ 'meta_title' ] ] )
		);
	}

	public function test_a_plan_the_assistant_applied_itself_is_recorded(): void {
		$this->assertSame(
			[ 'action' => 'post_created', 'post_id' => 9 ],
			ChatPostActions::from_tool_result( 'plan_post', [ 'id' => 'abc', 'status' => 'applied', 'plan_type' => 'create', 'post_id' => 9 ] )
		);
		$this->assertSame(
			[ 'action' => 'post_updated', 'post_id' => 9 ],
			ChatPostActions::from_tool_result( 'plan_update', [ 'id' => 'abc', 'status' => 'applied', 'plan_type' => 'update', 'post_id' => 9 ] )
		);
	}

	public function test_an_applied_status_from_a_tool_that_is_not_a_plan_tool_is_ignored(): void {
		$this->assertNull( ChatPostActions::from_tool_result( 'get_post_content', [ 'status' => 'applied', 'plan_type' => 'create', 'post_id' => 9 ] ) );
	}

	/**
	 * @dataProvider unchanged_results
	 */
	public function test_a_call_that_changed_no_post_records_nothing( string $tool, array $result ): void {
		$this->assertNull( ChatPostActions::from_tool_result( $tool, $result ) );
	}

	public static function unchanged_results(): array {
		return [
			'error'           => [ 'generate_seo_meta', [ 'error' => 'Insufficient permissions.' ] ],
			'nothing applied' => [ 'generate_seo_meta', [ 'post_id' => 7, 'applied' => [] ] ],
			'no post id'      => [ 'generate_seo_meta', [ 'applied' => [ 'meta_title' ] ] ],
			'plan tool'       => [ 'plan_post', [ 'id' => 'abc', 'status' => 'pending_approval', 'post_id' => 7 ] ],
			'read tool'       => [ 'get_post_content', [ 'post_id' => 7 ] ],
		];
	}

	// ── dedupe / meta ───────────────────────────────────────────────────────

	public function test_dedupe_keeps_the_newest_per_post_and_caps_the_list(): void {
		$actions = [
			[ 'action' => 'seo_applied', 'post_id' => 1 ],
			[ 'action' => 'seo_applied', 'post_id' => 2 ],
			[ 'action' => 'seo_applied', 'post_id' => 1 ],
			[ 'action' => 'post_created', 'post_id' => 3 ],
			[ 'action' => 'seo_applied', 'post_id' => 4 ],
			[ 'action' => 'image_set', 'post_id' => 5 ],
			[ 'action' => 'seo_applied', 'post_id' => 0 ],
			'not an array',
		];

		$this->assertSame(
			[
				[ 'action' => 'seo_applied', 'post_id' => 1 ],
				[ 'action' => 'post_created', 'post_id' => 3 ],
				[ 'action' => 'seo_applied', 'post_id' => 4 ],
			],
			ChatPostActions::dedupe( $actions )
		);
	}

	public function test_a_read_post_is_noted(): void {
		$this->assertSame(
			[ 'action' => 'post_read', 'post_id' => 7 ],
			ChatPostActions::read_from_tool_result( 'get_post_content', [ 'id' => 7, 'title' => 'Hi' ] )
		);
		$this->assertNull( ChatPostActions::read_from_tool_result( 'get_post_content', [ 'error' => 'Post not found.' ] ) );
		$this->assertNull( ChatPostActions::read_from_tool_result( 'search_site', [ 'id' => 7 ] ) );
	}

	public function test_a_read_post_gets_next_steps_only_when_it_is_the_one_thing_that_happened(): void {
		$read = [ 'action' => 'post_read', 'post_id' => 1 ];

		$this->assertSame( [ $read ], ChatPostActions::dedupe( [ $read, $read ] ), 'Read twice is still one post.' );
		$this->assertSame( [], ChatPostActions::dedupe( [ $read, [ 'action' => 'post_read', 'post_id' => 2 ] ] ), 'Several reads are a search, not a subject.' );
		$this->assertSame(
			[ [ 'action' => 'post_updated', 'post_id' => 3 ] ],
			ChatPostActions::dedupe( [ $read, [ 'action' => 'post_updated', 'post_id' => 3 ] ] ),
			'A change outranks a read.'
		);
	}

	public function test_meta_round_trips_and_ignores_bad_values(): void {
		$actions = [ [ 'action' => 'seo_applied', 'post_id' => 9 ] ];

		$this->assertSame( [], ChatPostActions::to_meta( [] ) );
		$this->assertSame( $actions, ChatPostActions::from_meta( json_encode( ChatPostActions::to_meta( $actions ) ) ) );
		$this->assertSame( [], ChatPostActions::from_meta( null ) );
		$this->assertSame( [], ChatPostActions::from_meta( '{not json' ) );
		$this->assertSame( [], ChatPostActions::from_meta( '{"post_actions":"x"}' ) );
	}

	public function test_only_an_update_keeps_the_revisions_of_its_change(): void {
		$pair = [ 'before' => 11, 'after' => 12 ];

		$updated = [ 'action' => 'post_updated', 'post_id' => 9, 'revisions' => $pair ];
		$this->assertSame(
			$updated,
			ChatPostActions::from_tool_result( 'plan_update', [ 'status' => 'applied', 'plan_type' => 'update', 'post_id' => 9, 'revisions' => $pair ] )
		);
		$this->assertSame( [ $updated ], ChatPostActions::from_meta( json_encode( ChatPostActions::to_meta( [ $updated ] ) ) ) );
		$this->assertSame(
			[ [ 'action' => 'post_updated', 'post_id' => 9 ], [ 'action' => 'post_created', 'post_id' => 8 ] ],
			ChatPostActions::dedupe(
				[
					[ 'action' => 'post_updated', 'post_id' => 9, 'revisions' => [ 'before' => 11 ] ],
					[ 'action' => 'post_created', 'post_id' => 8, 'revisions' => $pair ],
				]
			)
		);
	}

	public function test_only_an_update_remembers_that_it_swapped_a_contact_detail(): void {
		$result = [ 'status' => 'applied', 'post_id' => 9, 'contact_changed' => true ];

		$updated = ChatPostActions::from_tool_result( 'plan_update', $result + [ 'plan_type' => 'update' ] );
		$this->assertTrue( $updated['contact'] );
		$this->assertSame( [ $updated ], ChatPostActions::from_meta( json_encode( ChatPostActions::to_meta( [ $updated ] ) ) ) );
		// A later change of the same post does not put the old detail back.
		$this->assertSame( [ $updated ], ChatPostActions::dedupe( [ $updated, [ 'action' => 'post_updated', 'post_id' => 9 ] ] ) );

		$created = ChatPostActions::from_tool_result( 'plan_post', $result + [ 'plan_type' => 'create' ] );
		$this->assertArrayNotHasKey( 'contact', $created );
	}

	public function test_the_revisions_of_a_whole_chat_are_listed_once(): void {
		$meta = json_encode( ChatPostActions::to_meta( [ [ 'action' => 'post_updated', 'post_id' => 9, 'revisions' => [ 'before' => 11, 'after' => 12 ] ] ] ) );

		$this->assertSame( [ 11, 12 ], ChatPostActions::revision_ids( [ [ 'meta' => $meta ], [ 'meta' => null ], [], [ 'meta' => $meta ] ] ) );
	}

	// ── hydrate ─────────────────────────────────────────────────────────────

	public function test_hydrate_adds_the_decoded_title_type_and_editor_link(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( $this->post( 9, 'page' ) );
		Functions\when( 'user_can' )->justReturn( true );
		// the_title filters (wptexturize) return entities; React would print them literally.
		Functions\when( 'get_the_title' )->justReturn( 'Don&#8217;t <em>stop</em> &amp; go' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( $v ) );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/wp-admin/post.php?post=9&action=edit' );

		$this->assertSame(
			[
				[
					'action'    => 'seo_applied',
					'post_id'   => 9,
					'post_type' => 'page',
					'title'     => "Don\u{2019}t stop & go",
					'edit_url'  => 'https://example.test/wp-admin/post.php?post=9&action=edit',
				],
			],
			ChatPostActions::hydrate( [ [ 'action' => 'seo_applied', 'post_id' => 9 ] ], 1 )
		);
	}

	public function test_hydrate_gives_an_empty_editor_link_when_core_returns_none(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( $this->post( 9 ) );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_the_title' )->justReturn( 'Title' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_edit_post_link' )->justReturn( null );

		$rows = ChatPostActions::hydrate( [ [ 'action' => 'post_created', 'post_id' => 9 ] ], 1 );

		$this->assertSame( '', $rows[0]['edit_url'] );
	}

	public function test_hydrate_drops_posts_the_user_cannot_edit(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( $this->post( 9 ) );
		Functions\expect( 'user_can' )->once()->with( 3, 'edit_post', 9 )->andReturn( false );
		Functions\expect( 'get_edit_post_link' )->never();

		$this->assertSame( [], ChatPostActions::hydrate( [ [ 'action' => 'seo_applied', 'post_id' => 9 ] ], 3 ) );
	}

	public function test_hydrate_drops_deleted_and_trashed_posts(): void {
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->alias( fn( $id ) => 1 === $id ? null : $this->post( $id, 'post', 'trash' ) );
		Functions\expect( 'user_can' )->never();

		$this->assertSame(
			[],
			ChatPostActions::hydrate(
				[
					[ 'action' => 'seo_applied', 'post_id' => 1 ],
					[ 'action' => 'seo_applied', 'post_id' => 2 ],
				],
				1
			)
		);
	}

	// ── saved_line ──────────────────────────────────────────────────────────

	/** @param array<int, string> $titles Post id to title, as get_the_title() returns it. */
	private function saved_line( array $titles ): string {
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_the_title' )->alias( static fn( $id ) => $titles[ $id ] ?? '' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( $v ) );
		Functions\when( 'wp_get_list_item_separator' )->justReturn( ', ' );

		return ChatPostActions::saved_line(
			array_map( static fn( int $id ): array => [ 'action' => 'seo_applied', 'post_id' => $id ], array_keys( $titles ) )
		);
	}

	private const ENDING  = ' Those changes are kept, so ask me for the rest instead of sending the same request again.';
	private const GENERIC = 'I saved changes to your site, but the AI service stopped before I could finish.' . self::ENDING;

	public function test_saved_line_names_the_post_with_its_decoded_title(): void {
		$this->assertSame(
			"I saved the SEO details for “Don\u{2019}t stop”, but the AI service stopped before I could finish." . self::ENDING,
			$this->saved_line( [ 9 => 'Don&#8217;t <em>stop</em>' ] )
		);
	}

	/** Every post is named, not only the three a message keeps links for, and each once. */
	public function test_saved_line_names_every_post_once(): void {
		$line = $this->saved_line( [ 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four' ] );
		$this->assertStringContainsString( 'for “One”, “Two”, “Three”, “Four”, but', $line );

		$twice = ChatPostActions::saved_line(
			[
				[ 'action' => 'seo_applied', 'post_id' => 1 ],
				[ 'action' => 'seo_applied', 'post_id' => 1 ],
			]
		);
		$this->assertStringContainsString( 'for “One”, but', $twice );
	}

	public function test_saved_line_without_a_title_is_generic(): void {
		$this->assertSame( self::GENERIC, $this->saved_line( [ 9 => '' ] ) );
	}

	/**
	 * The reply is Markdown with autolinks, so such a title is not repeated in it.
	 *
	 * @dataProvider unsafe_titles
	 */
	public function test_saved_line_leaves_out_a_title_that_would_be_formatted_or_linked( string $title ): void {
		$this->assertSame( self::GENERIC, $this->saved_line( [ 1 => 'Fine', 2 => $title ] ) );
	}

	public static function unsafe_titles(): array {
		return [
			'link'           => [ '[Click](there)' ],
			'closing square' => [ 'a] b' ],
			'code'           => [ 'Use `this`' ],
			'emphasis'       => [ '**Sale**' ],
			'underscore'     => [ '_Important_' ],
			'encoded tag'    => [ '&lt;img src=x' ],
			'email'          => [ 'Write to a@example.test' ],
			'http'           => [ 'See http://example.test' ],
			'https capitals' => [ 'See HTTPS://EXAMPLE.TEST' ],
			'www'            => [ 'See Www.example.test' ],
			'ftp'            => [ 'See ftp://example.test' ],
			'strikethrough'  => [ '~~gone~~' ],
		];
	}

	public function test_saved_line_keeps_a_title_on_one_line(): void {
		$line = $this->saved_line( [ 1 => "Sale\n\n# Now" ] );

		$this->assertStringContainsString( '“Sale # Now”', $line );
		$this->assertStringNotContainsString( "\n", $line );
	}

	// ── plan link ───────────────────────────────────────────────────────────

	public function test_an_executed_plan_is_recorded_on_the_message_that_carried_it(): void {
		$stored = [];
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( &$stored ) {
				return $stored[ $key ] ?? false;
			}
		);

		ChatPostActions::remember_plan_message( 4, 'abc123', 42, 17 );

		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->with( 42 )->willReturn( [ 'user_id' => 4 ] );
		$store->method( 'get_message' )->with( 42, 17 )->willReturn(
			[ 'meta' => '{"post_actions":[{"action":"seo_applied","post_id":2}],"other":1}' ]
		);
		$store->expects( $this->once() )->method( 'update_message_meta' )->with(
			42,
			17,
			[
				'post_actions' => [
					[ 'action' => 'seo_applied', 'post_id' => 2 ],
					[ 'action' => 'post_created', 'post_id' => 8 ],
				],
				'other'        => 1,
			]
		);

		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_message_4_abc123' );

		ChatPostActions::record_plan_executed( $store, 4, 'abc123', 'post_created', 8 );
	}

	public function test_nothing_is_recorded_without_a_link_or_for_another_users_conversation(): void {
		$store = $this->createMock( ConversationStore::class );
		$store->expects( $this->never() )->method( 'update_message_meta' );

		// No link (a plan from before this feature, or expired).
		Functions\when( 'get_transient' )->justReturn( false );
		ChatPostActions::record_plan_executed( $store, 4, 'abc123', 'post_created', 8 );

		// A link whose conversation belongs to someone else.
		Functions\when( 'get_transient' )->justReturn( [ 'conversation_id' => 42, 'message_id' => 17 ] );
		Functions\when( 'delete_transient' )->justReturn( true );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => 5 ] );
		ChatPostActions::record_plan_executed( $store, 4, 'abc123', 'post_created', 8 );
	}

	public function test_a_failed_message_insert_links_nothing(): void {
		Functions\expect( 'set_transient' )->never();

		ChatPostActions::remember_plan_message( 4, 'abc123', 42, 0 );
		$this->addToAssertionCount( 1 );
	}

	public function test_hydrate_primes_the_post_cache_once_for_all_posts(): void {
		Functions\expect( '_prime_post_caches' )->once()->with( [ 1, 2 ], false, true );
		Functions\when( 'get_post' )->justReturn( null );

		ChatPostActions::hydrate(
			[
				[ 'action' => 'seo_applied', 'post_id' => 1 ],
				[ 'action' => 'seo_applied', 'post_id' => 2 ],
			],
			1
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_hydrate_queries_nothing_without_actions(): void {
		Functions\expect( '_prime_post_caches' )->never();

		$this->assertSame( [], ChatPostActions::hydrate( [], 1 ) );
	}

	public function test_forgetting_a_plan_deletes_its_link(): void {
		Functions\expect( 'delete_transient' )->once()->with( 'plume_plan_message_4_abc123' );

		ChatPostActions::forget_plan_message( 4, 'abc123' );
		$this->addToAssertionCount( 1 );
	}
}
