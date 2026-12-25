<?php
/**
 * Changing a designed page from chat: the tools, the person's approval, the preview and the switch.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\Modules\Chat\ChatLookupsRestController;
use Plume\PageEdit\PageEditor;
use Plume\PageEdit\PagePreview;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Real WordPress, real capabilities and the real routes.
 *
 * @group integration
 */
class PageChatTest extends IntegrationTestCase {

	private const PAGE = <<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:heading -->
<h2 class="wp-block-heading">Our services</h2>
<!-- /wp:heading --></div>
<!-- /wp:group -->
HTML;

	private const CHANGE = [
		[
			'op'   => 'text',
			'part' => 2,
			'text' => 'What we do',
		],
	];

	private int $editor;

	private int $page;

	public function setUp(): void {
		parent::setUp();
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->editor );
		$this->page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Services &amp; prices',
				'post_content' => self::PAGE,
				'post_author'  => $this->editor,
			]
		);
	}

	public function test_the_tools_work_only_on_the_picked_page(): void {
		$read = $this->tool( 'read_page_parts', [], $this->page );
		$this->assertSame( 'Our services', $read['parts'][1]['text'] );

		$proposal = $this->tool(
			'propose_page_change',
			[
				'version' => $read['version'],
				'changes' => self::CHANGE,
				// A page the model names is not read: the person picked another or none.
				'post_id' => $this->page,
			],
			$this->page
		);
		$this->assertSame( 'pending_approval', $proposal['status'] );
		$this->assertSame( 'page', $proposal['plan_type'] );
		$this->assertSame( 'Services & prices', $proposal['title'] );
		$this->assertSame( self::PAGE, get_post( $this->page )->post_content, 'Proposing writes nothing.' );

		$this->assertStringContainsString( 'No page is picked', $this->tool( 'read_page_parts', [], 0 )['error'] );
		$article = self::factory()->post->create( [ 'post_content' => '<!-- wp:paragraph --><p>Words.</p><!-- /wp:paragraph -->' ] );
		$this->assertStringContainsString( 'plan_update', $this->tool( 'read_page_parts', [], $article )['error'] );
	}

	public function test_a_contributor_is_refused_by_the_tools_and_the_routes(): void {
		$proposal = $this->propose();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$this->assertArrayHasKey( 'error', $this->tool( 'read_page_parts', [], $this->page ) );
		$this->assertSame( 403, $this->rest_do( 'GET', "/plume/v1/pages/{$this->page}/page-copies" )->get_status() );
		// Another person's waiting change is not theirs to see or to save.
		$this->assertSame( 404, $this->rest_do( 'POST', "/plume/v1/page-edits/{$proposal}/apply" )->get_status() );
		$this->assertSame( self::PAGE, get_post( $this->page )->post_content );
	}

	public function test_a_person_sees_approves_and_undoes_a_change(): void {
		$proposal = $this->propose();

		$seen = $this->rest_do( 'GET', "/plume/v1/page-edits/{$proposal}" )->get_data();
		$this->assertSame( self::PAGE, $seen['current'] );
		$this->assertStringContainsString( 'What we do', $seen['proposed'] );
		$this->assertFalse( $seen['open_in_editor'] );

		update_post_meta( $this->page, '_edit_lock', time() . ':' . $this->editor );
		$this->assertTrue( $this->rest_do( 'GET', "/plume/v1/page-edits/{$proposal}" )->get_data()['open_in_editor'] );

		$applied = $this->rest_do( 'POST', "/plume/v1/page-edits/{$proposal}/apply" )->get_data();
		$this->assertStringContainsString( 'What we do', get_post( $this->page )->post_content );
		$this->assertSame( 404, $this->rest_do( 'GET', "/plume/v1/page-edits/{$proposal}" )->get_status() );

		$page = $this->rest_do( 'GET', "/plume/v1/pages/{$this->page}/page-copies" )->get_data();
		$this->assertSame( $applied['copy_id'], $page['copies'][0]['id'] );
		$this->assertTrue( $page['copies'][0]['can_undo'] );
		$this->assertSame( 'publish', $page['status'] );

		$this->assertSame( 200, $this->rest_do( 'POST', "/plume/v1/pages/{$this->page}/page-copies/{$applied['copy_id']}/undo" )->get_status() );
		$this->assertSame( self::PAGE, get_post( $this->page )->post_content );
	}

	public function test_a_discarded_change_is_gone(): void {
		$proposal = $this->propose();

		$this->rest_do( 'DELETE', "/plume/v1/page-edits/{$proposal}" );

		$this->assertNull( ( new PageEditor( new ToolRegistry() ) )->pending( $proposal ) );
		$this->assertSame( self::PAGE, get_post( $this->page )->post_content );
	}

	public function test_the_preview_shows_the_change_to_its_reviewer_only(): void {
		$proposal = $this->propose();

		$this->assertStringContainsString( 'What we do', $this->previewed( $proposal, wp_create_nonce( PagePreview::nonce_action( $proposal ) ) ) );
		$this->assertSame( self::PAGE, $this->previewed( $proposal, 'wrong' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( self::PAGE, $this->previewed( $proposal, wp_create_nonce( PagePreview::nonce_action( $proposal ) ) ) );
		$this->assertSame( self::PAGE, get_post( $this->page )->post_content );
	}

	public function test_a_page_too_long_for_one_message_is_not_handed_to_the_model(): void {
		$words = '<!-- wp:paragraph --><p>' . str_repeat( 'word ', 200 ) . '</p><!-- /wp:paragraph -->';
		wp_update_post(
			[
				'ID'           => $this->page,
				'post_content' => wp_slash( '<!-- wp:group --><div class="wp-block-group">' . str_repeat( $words, 40 ) . '</div><!-- /wp:group -->' ),
			]
		);

		$result = $this->tool( 'read_page_parts', [], $this->page );

		$this->assertStringContainsString( 'too long', $result['error'] );
		$this->assertArrayNotHasKey( 'parts', $result );
	}

	public function test_with_changes_switched_off_in_settings_the_person_is_told_that(): void {
		update_option( 'plume_enable_write_tools', 0 );

		$result = $this->tool( 'read_page_parts', [], $this->page );

		$this->assertStringContainsString( 'switched off in the Plume settings', $result['error'] );
		$this->assertStringNotContainsString( 'call read_page_parts', $this->tool( 'get_post_content', [ 'post_id' => $this->page ], $this->page )['editing_note'] );
	}

	public function test_switched_off_nothing_new_happens_and_an_undo_still_works(): void {
		$applied = $this->rest_do( 'POST', '/plume/v1/page-edits/' . $this->propose() . '/apply' )->get_data();
		$waiting = $this->propose( 'Something else' );
		add_filter( 'plume_page_editing_enabled', '__return_false' );

		$this->assertFalse( ( new PageEditor( new ToolRegistry() ) )->covers( $this->page ) );
		$this->assertArrayHasKey( 'error', $this->tool( 'read_page_parts', [], $this->page ) );
		$this->assertSame( 'plume_page_switched_off', $this->rest_do( 'POST', "/plume/v1/page-edits/{$waiting}/apply" )->get_data()['code'] );
		$this->assertStringContainsString( 'What we do', $this->previewed( $waiting, wp_create_nonce( PagePreview::nonce_action( $waiting ) ) ) );
		$this->assertStringNotContainsString( 'Something else', get_post( $this->page )->post_content );

		$this->assertSame( 200, $this->rest_do( 'POST', "/plume/v1/pages/{$this->page}/page-copies/{$applied['copy_id']}/undo" )->get_status() );
		$this->assertSame( self::PAGE, get_post( $this->page )->post_content );
	}

	public function test_only_pictures_the_person_may_add_are_offered(): void {
		$picture = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'post_title'     => 'Red bike',
			]
		);
		self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'application/pdf',
				'post_status'    => 'inherit',
				'post_title'     => 'Red bike manual',
			]
		);

		$this->assertSame( [ $picture ], array_column( $this->tool( 'find_pictures', [ 'words' => 'bike' ], $this->page )['pictures'], 'id' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$this->assertArrayHasKey( 'error', $this->tool( 'find_pictures', [ 'words' => 'bike' ], $this->page ) );
	}

	public function test_find_pictures_returns_newest_images_when_no_words_are_given(): void {
		$first = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'post_title'     => 'First image',
			]
		);
		$second = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
				'post_title'     => 'Second image',
			]
		);

		$ids = array_column( $this->tool( 'find_pictures', [ 'words' => '' ], $this->page )['pictures'], 'id' );
		$this->assertContains( $first, $ids );
		$this->assertContains( $second, $ids );
	}

	public function test_the_picker_offers_a_draft_only_to_someone_who_can_edit_it(): void {
		$draft = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'Services draft',
				'post_author' => $this->editor,
			]
		);
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( 'q', 'Services' );
		$found = static fn(): array => array_column( ( new ChatLookupsRestController() )->search_posts( $request )->get_data(), 'id' );

		$this->assertContains( $draft, $found() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$this->assertNotContains( $draft, $found() );
		$this->assertContains( $this->page, $found() );
		$own = self::factory()->post->create(
			[
				'post_status' => 'draft',
				'post_title'  => 'Services of my own',
				'post_author' => get_current_user_id(),
			]
		);
		$this->assertContains( $own, $found() );
	}

	/**
	 * Run a chat tool as the current user, with a page picked.
	 */
	private function tool( string $name, array $args, int $page_id ): array {
		return ( new ToolExecutor( new ToolRegistry() ) )->execute( $name, $args, get_current_user_id(), '', $page_id );
	}

	/**
	 * A waiting change to the heading, as chat would leave it.
	 */
	private function propose( string $text = 'What we do' ): string {
		$editor = new PageEditor( new ToolRegistry() );
		$change = [ [ 'text' => $text ] + self::CHANGE[0] ];

		return $editor->propose( $this->page, $change, $editor->read( $this->page )['version'] )['id'];
	}

	/**
	 * What the main query of the page's address would draw.
	 */
	private function previewed( string $proposal, string $nonce ): string {
		$_GET[ PagePreview::QUERY_PROPOSAL ] = $proposal;
		$_GET['_wpnonce']                    = $nonce;
		add_filter( 'the_posts', [ PagePreview::class, 'show' ], 10, 2 );
		$this->go_to( add_query_arg( [ PagePreview::QUERY_PROPOSAL => $proposal, '_wpnonce' => $nonce ], get_permalink( $this->page ) ) );
		$content = $GLOBALS['wp_query']->posts[0]->post_content;
		remove_filter( 'the_posts', [ PagePreview::class, 'show' ], 10 );
		unset( $_GET[ PagePreview::QUERY_PROPOSAL ], $_GET['_wpnonce'] );

		return $content;
	}
}
