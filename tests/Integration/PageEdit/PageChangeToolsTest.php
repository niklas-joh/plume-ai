<?php
/**
 * The abilities that read a page as numbered parts and take changes to them.
 *
 * Run on a WordPress page. An Elementor page takes the same two abilities, and needs Elementor
 * itself, so it is tried on the try-out site instead.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\PageChangeTools;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolCall;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * @group integration
 */
class PageChangeToolsTest extends IntegrationTestCase {

	private const CONTENT = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Opening hours</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Monday to Friday.</p>\n<!-- /wp:paragraph -->";

	private int $editor;

	private int $page;

	public function set_up(): void {
		parent::set_up();
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->editor );
		$this->page = $this->saved( 'page' );
	}

	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_both_are_registered_with_their_input_and_stay_out_of_chat(): void {
		$registry = new ToolRegistry();

		foreach ( [ PageChangeTools::READ, PageChangeTools::PROPOSE ] as $name ) {
			$ability = wp_get_ability( 'plume/' . str_replace( '_', '-', $name ) );

			$this->assertNotNull( $ability, $name );
			$this->assertContains( 'post_id', $ability->get_input_schema()['required'] );
			$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
			$this->assertNull( $registry->ability( $name ) );
			$this->assertNotContains( $name, array_column( $registry->get_available(), 'name' ) );
			// Naming it, as a model could, gets the answer any unknown name gets.
			$this->assertSame(
				"Unknown tool: {$name}",
				( new ToolExecutor( $registry ) )->execute( $name, [ 'post_id' => $this->page ], $this->editor )['error']
			);
		}
	}

	public function test_reading_gives_the_parts_and_writes_nothing(): void {
		$before = get_post( $this->page, ARRAY_A );

		$read = $this->read( $this->page );

		$this->assertSame( [ 'Opening hours', 'Monday to Friday.' ], array_column( $read['parts'], 'text' ), (string) wp_json_encode( $read ) );
		$this->assertArrayHasKey( 'changes', $read['changes_format']['properties'] );
		$this->assertSame( $before, get_post( $this->page, ARRAY_A ) );
		$this->assertSame( [], wp_get_post_revisions( $this->page ) );
	}

	public function test_a_proposed_change_is_held_and_the_page_is_not_touched(): void {
		$read = $this->read( $this->page );

		$held = $this->propose( $this->page, $read['version'] );

		$this->assertArrayHasKey( 'change', $held, (string) wp_json_encode( $held ) );
		$this->assertSame( 'Monday to Friday.', $held['changes'][0]['before'] );
		$this->assertSame( self::CONTENT, get_post( $this->page )->post_content );
		// The editor applies it from where chat's own changes are kept.
		$applied = $this->rest_do(
			'POST',
			"/plume/v1/page-changes/{$this->page}/apply",
			[
				'change'   => $held['change'],
				'sections' => explode( "\n\n", self::CONTENT ),
				'title'    => get_post( $this->page )->post_title,
				'excerpt'  => get_post( $this->page )->post_excerpt,
			]
		);
		$this->assertSame( 200, $applied->get_status(), (string) wp_json_encode( $applied->get_data() ) );
		$this->assertStringContainsString( '<p>Every day.</p>', $applied->get_data()['sections'][1]['markup'] );
	}

	public function test_a_change_to_a_page_that_has_moved_on_is_refused(): void {
		$read = $this->read( $this->page );
		wp_update_post(
			[
				'ID'         => $this->page,
				'post_title' => 'Visit us',
			]
		);

		$this->assertSame( 'The page has changed since it was read. Read it again.', $this->propose( $this->page, $read['version'] )['error'] );
	}

	public function test_a_wordpress_page_refuses_what_only_an_elementor_page_takes(): void {
		$read = $this->read( $this->page );

		$result = $this->propose( $this->page, $read['version'], [ 'remove' => [ [ 'part' => 1 ] ] ] );

		$this->assertSame( 'Only an Elementor page takes parts to remove, move or add.', $result['error'] );
	}

	public function test_a_post_can_be_read_but_takes_no_list_of_changes(): void {
		$post = $this->saved( 'post' );
		$read = $this->read( $post );

		$this->assertArrayHasKey( 'parts', $read, (string) wp_json_encode( $read ) );
		$this->assertArrayNotHasKey( 'changes_format', $read );
		$this->assertArrayHasKey( 'error', $this->propose( $post, $read['version'] ) );
	}

	public function test_someone_who_may_not_edit_the_page_is_refused(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author );

		$result = ToolCall::as_user( $author, fn() => wp_get_ability( 'plume/get-page-parts' )->execute( [ 'post_id' => $this->page ] ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_updating_set_to_never_refuses_both(): void {
		$read = $this->read( $this->page );

		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_NEVER );

		$this->assertWPError( $this->propose( $this->page, $read['version'] ) );
		// A page is read this way only to change it, so the page rules answer here too.
		$this->assertArrayHasKey( 'error', $this->read( $this->page ) );
	}

	public function test_a_caller_outside_chat_is_told_why_it_is_refused(): void {
		$result = wp_get_ability( 'plume/get-page-parts' )->execute( [ 'post_id' => $this->page ] );

		$this->assertSame( 'This can only be used from Plume\'s chat.', $result['error'] );
	}

	private function saved( string $type ): int {
		return self::factory()->post->create(
			[
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_content' => wp_slash( self::CONTENT ),
				'post_author'  => get_current_user_id(),
			]
		);
	}

	private function read( int $post_id ): array {
		return ToolCall::as_user( $this->editor, static fn() => wp_get_ability( 'plume/get-page-parts' )->execute( [ 'post_id' => $post_id ] ) );
	}

	private function propose( int $post_id, string $version, array $more = [] ): array|\WP_Error {
		return ToolCall::as_user(
			$this->editor,
			static fn() => wp_get_ability( 'plume/propose-page-changes' )->execute(
				$more + [
					'post_id' => $post_id,
					'version' => $version,
					'changes' => [
						[
							'op'   => 'text',
							'part' => 2,
							'text' => 'Every day.',
						],
					],
					'answer'  => 'Done.',
				]
			)
		);
	}
}
