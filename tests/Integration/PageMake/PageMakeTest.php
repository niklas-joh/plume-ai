<?php
/**
 * A page written in chat: kept as a list, made into a draft on the person's click.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\DB\ConversationStore;
use Plume\PageMake\PageCreation;
use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageTools;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * Nothing is made until asked, one click makes one draft, and only for someone who may.
 */
class PageMakeTest extends IntegrationTestCase {

	/**
	 * Sign in as someone who can write pages.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A contact page as a model might write it, with a gap left in square brackets.
	 *
	 * @return array<string, mixed> Arguments of plan_page.
	 */
	private static function contact_page(): array {
		return [
			'title'    => 'Contact & visit us',
			'analysis' => 'A contact page.',
			'sections' => [
				[
					'type'  => 'hero',
					'tone'  => 'plain',
					'title' => 'Get in touch',
					'text'  => 'We are happy to hear from you.',
				],
				[
					'type'  => 'facts',
					'tone'  => 'plain',
					'title' => 'Opening hours',
					'items' => [
						[
							'title' => 'Monday to Friday',
							'text'  => '[opening hours]',
						],
						[
							'title' => 'Saturday',
							'text'  => 'Your Saturday hours',
						],
					],
				],
				[
					'type'  => 'text',
					'tone'  => 'plain',
					'title' => 'What to expect',
					'text'  => 'We reply within [number] working days.',
				],
			],
			'to_check' => [
				[
					'label' => 'Saturday hours',
					'text'  => 'Your Saturday hours',
				],
				[
					// The page has this one in square brackets, which the model left off here.
					'label' => 'Days to reply',
					'text'  => 'number',
				],
				[
					'label' => 'Not on the page',
					'text'  => 'Your phone number',
				],
			],
		];
	}

	/**
	 * Keep a list as the chat tool does.
	 *
	 * @return string List ID.
	 */
	private function planned(): string {
		$result = ( new PageTools() )->plan( self::contact_page(), get_current_user_id() );
		$this->assertSame( 'page_ready', $result['status'] ?? $result['error'] );

		return $result['id'];
	}

	/**
	 * How many pages exist in any status.
	 *
	 * @return int
	 */
	private static function pages(): int {
		return count(
			get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				]
			)
		);
	}

	/**
	 * Writing the page saves no page; the details to fill in are those really on it, and
	 * anything left in square brackets is one of them.
	 *
	 * @return void
	 */
	public function test_planning_keeps_a_list_and_lists_every_gap(): void {
		$before = self::pages();
		$list   = PageList::get( $this->planned() );

		$this->assertSame( $before, self::pages() );
		$this->assertSame(
			[ 'Your Saturday hours', '[opening hours]', '[number]' ],
			array_column( $list['to_check'], 'text' )
		);
		$this->assertSame( 'Opening hours', $list['to_check'][1]['label'] );
		$this->assertSame( 'Days to reply', $list['to_check'][2]['label'] );
	}

	/**
	 * Making a page gives one draft, and asking again gives the same one.
	 *
	 * @return void
	 */
	public function test_making_twice_gives_one_draft(): void {
		$id     = $this->planned();
		$before = self::pages();

		$first  = ( new PageMaker() )->make( $id, self::$editor_user_id );
		$second = ( new PageMaker() )->make( $id, self::$editor_user_id );

		$this->assertNotWPError( $first );
		$this->assertSame( 'made', $first['state'] );
		$this->assertSame( $first, $second );
		$this->assertSame( $before + 1, self::pages() );

		$post = get_post( (int) PageList::get( $id )['post_id'] );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( 'contact-visit-us', $post->post_name );
		$this->assertStringContainsString( 'We are happy to hear from you.', $post->post_content );
		$this->assertStringContainsString( 'plume_page=1', $first['edit_url'] );
		$this->assertSame( 3, count( get_post_meta( $post->ID, PageMaker::META, true )['to_check'] ) );
	}

	/**
	 * Someone without unfiltered HTML gets the page exactly as built.
	 *
	 * @return void
	 */
	public function test_a_person_without_unfiltered_html_gets_every_section_as_built(): void {
		add_filter(
			'map_meta_cap',
			static fn( array $caps, string $cap ): array => 'unfiltered_html' === $cap ? [ 'do_not_allow' ] : $caps,
			10,
			2
		);
		kses_init();
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/page-kit/every-section.json' ), true );
		$picture = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $picture, '_wp_attached_file', '2026/12/door.jpg' );
		// Every fixture page, because WordPress rewrites different tags on different versions.
		foreach ( $fixture as $name => $page ) {
			$sections = $page['sections'];
			array_walk_recursive(
				$sections,
				static function ( &$value, $key ) use ( $picture ): void {
					$value = 'id' === $key ? $picture : $value;
				}
			);

			$result = ( new PageTools() )->plan(
				[
					'title'    => "Everything, {$name}",
					'sections' => $sections,
					'to_check' => [],
				],
				self::$editor_user_id
			);
			$this->assertSame( 'page_ready', $result['status'] ?? $result['error'], $name );

			$made = ( new PageMaker() )->make( $result['id'], self::$editor_user_id );

			$this->assertNotWPError( $made, $name );
			$this->assertSame( 'made', $made['state'], $name );
		}
		kses_remove_filters();
	}

	/**
	 * A list belongs to the person it was written for.
	 *
	 * @return void
	 */
	public function test_another_person_cannot_see_or_make_the_page(): void {
		$id    = $this->planned();
		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $other );

		foreach ( [ 'GET', 'POST' ] as $method ) {
			$response = rest_get_server()->dispatch( new \WP_REST_Request( $method, "/plume/v1/pages/{$id}" ) );
			$this->assertSame( 404, $response->get_status(), $method );
		}
	}

	/**
	 * The card shows a preview and makes nothing; a kept list expires after a week.
	 *
	 * @return void
	 */
	public function test_the_card_previews_without_making_and_expires(): void {
		$id     = $this->planned();
		$before = self::pages();

		$shown = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', "/plume/v1/pages/{$id}" ) )->get_data();

		$this->assertSame( 'ready', $shown['state'] );
		$this->assertSame( 3, $shown['sections'] );
		$this->assertStringContainsString( 'We are happy to hear from you.', $shown['preview'] );
		$this->assertSame( $before, self::pages() );

		$list            = get_option( "plume_page_{$id}" );
		$list['created'] = time() - ( PageList::DAYS * DAY_IN_SECONDS ) - 1;
		update_option( "plume_page_{$id}", $list );

		$gone = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', "/plume/v1/pages/{$id}" ) );
		$this->assertSame( 404, $gone->get_status() );
		$this->assertFalse( get_option( "plume_page_{$id}" ) );
	}

	/**
	 * A theme that prints its colours only on a page prints them for the preview too, and the
	 * request is left as it was.
	 *
	 * @return void
	 */
	public function test_the_preview_has_what_the_theme_prints_on_a_page(): void {
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				if ( is_page() ) {
					wp_register_style( 'a-theme', false, [], '1' );
					wp_enqueue_style( 'a-theme' );
					wp_add_inline_style( 'a-theme', ':root{--brand:#123456}' );
				}
			}
		);
		$id    = $this->planned();
		$query = $GLOBALS['wp_query'];

		// Twice, because WordPress prints a style once in a request.
		foreach ( [ 1, 2 ] as $time ) {
			$shown = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', "/plume/v1/pages/{$id}" ) )->get_data();

			$this->assertStringContainsString( '--brand:#123456', $shown['preview'], "Time {$time}" );
		}
		$this->assertSame( $query, $GLOBALS['wp_query'] );
	}

	/**
	 * A theme that fails while printing its styles still leaves a preview.
	 *
	 * @return void
	 */
	public function test_the_preview_survives_a_theme_that_fails(): void {
		add_action(
			'wp_head',
			static function (): void {
				throw new \Error( 'Only works on the front end.' );
			}
		);

		$shown = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', "/plume/v1/pages/{$this->planned()}" ) )->get_data();

		$this->assertSame( 'ready', $shown['state'] );
		$this->assertStringContainsString( 'We are happy to hear from you.', $shown['preview'] );
	}

	/**
	 * A page moved to the bin or deleted says so, and is not made again.
	 *
	 * @return void
	 */
	public function test_a_binned_or_deleted_page_is_not_made_again(): void {
		$id = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];

		wp_trash_post( $post_id );
		$this->assertSame( [ 'state' => 'binned' ], ( new PageMaker() )->make( $id, self::$editor_user_id ) );

		wp_delete_post( $post_id, true );
		$this->assertSame( [ 'state' => 'deleted' ], ( new PageMaker() )->make( $id, self::$editor_user_id ) );
	}

	/**
	 * A page that could not be stored as built leaves nothing behind.
	 *
	 * @return void
	 */
	public function test_a_page_changed_while_saving_is_removed(): void {
		$id     = $this->planned();
		$before = self::pages();
		add_filter(
			'wp_insert_post_data',
			static function ( array $data ): array {
				$data['post_content'] .= 'x';
				return $data;
			}
		);

		$made = ( new PageMaker() )->make( $id, self::$editor_user_id );

		$this->assertWPError( $made );
		$this->assertSame( $before, self::pages() );
		$this->assertFalse( PageList::get( $id )['made'] );
	}

	/**
	 * Each thing that stops a page being made, and what it is called.
	 *
	 * @return array<string, array{0: string, 1: callable}>
	 */
	public static function blocks(): array {
		return [
			'switched off'        => [
				PageCreation::SWITCHED_OFF,
				static fn() => add_filter( 'plume_page_creation_enabled', '__return_false' ),
			],
			'no block editor'     => [
				PageCreation::NO_BLOCK_EDITOR,
				static fn() => add_filter( 'use_block_editor_for_post_type', '__return_false' ),
			],
			'set to never'        => [
				ToolRegistry::UNAVAILABLE_PERMISSION_NEVER,
				static fn() => update_option( 'plume_tool_permissions', [ 'create_post' => 'never' ] ),
			],
			'not allowed to make' => [
				PageCreation::NOT_PERMITTED,
				static fn() => wp_set_current_user( self::$subscriber_user_id ),
			],
		];
	}

	/**
	 * Strict, this schema is too complex for Claude to compile beside the other tools, and the
	 * whole request is refused, so it goes as it is, on this plugin and on the Worker.
	 *
	 * @return void
	 */
	public function test_the_page_tool_is_never_sent_to_claude_as_strict(): void {
		$strict = [];
		foreach ( ToolWireFormat::claude( ( new ToolRegistry() )->get_available() ) as $tool ) {
			$strict[ $tool['name'] ] = ! empty( $tool['strict'] );
		}

		$this->assertFalse( $strict['plan_page'] );
		$this->assertTrue( $strict['plan_post'] );
	}

	/**
	 * Where a page cannot be made, the tool is not offered, a kept list is not made, and
	 * plan_post does not make a page instead.
	 *
	 * @dataProvider blocks
	 *
	 * @param string   $code  Why.
	 * @param callable $block Puts the site or person in that state.
	 * @return void
	 */
	public function test_a_blocked_site_or_person_gets_no_page( string $code, callable $block ): void {
		$id     = $this->planned();
		$before = self::pages();
		$block();
		$user_id = get_current_user_id();

		$this->assertSame( $code, PageCreation::refusal( $user_id ) );
		$offered = array_column( ( new ToolRegistry() )->get_available(), 'name' );
		$this->assertNotContains( 'plan_page', $offered );

		$this->assertWPError( ( new PageMaker() )->make( $id, $user_id ) );
		$this->assertSame( $before, self::pages() );

		$post = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			[
				'title'     => 'Contact',
				'post_type' => 'page',
				'analysis'  => '',
				'outline'   => [],
			],
			$user_id
		);
		$this->assertArrayHasKey( 'error', $post );
		$this->assertSame( $before, self::pages() );
	}

	/**
	 * Messages, and whether they plainly ask for a new page.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function messages(): array {
		return [
			'contact page'          => [ 'Make me a contact page', true ],
			'with a polite opening' => [ 'Can you please create a landing page for the choir?', true ],
			'a need'                => [ 'I need a new about page', true ],
			'changing a page'       => [ 'Make a change to my page', false ],
			'shortening a page'     => [ 'Make my contact page shorter', false ],
			'a post about a page'   => [ 'Create a blog post about our new page', false ],
			'a page builder'        => [ 'Create a page builder tutorial', false ],
			'one page of text'      => [ 'Make a one page summary', false ],
		];
	}

	/**
	 * Only a plain request for a new page counts, because it can be refused before it is paid for.
	 *
	 * @dataProvider messages
	 *
	 * @param string $message What was typed.
	 * @param bool   $asks    Whether it asks for a page.
	 * @return void
	 */
	public function test_only_a_plain_request_counts_as_asking_for_a_page( string $message, bool $asks ): void {
		$this->assertSame( $asks, PageCreation::asks_for_a_page( $message ) );
	}

	/**
	 * A site that cannot take a page says so before anything is stored or sent to a provider.
	 *
	 * @return void
	 */
	public function test_a_site_without_the_block_editor_refuses_before_anything_is_stored(): void {
		add_filter( 'use_block_editor_for_post_type', '__return_false' );
		$store        = new ConversationStore();
		$conversation = $store->create( 'A page' );
		$request      = new \WP_REST_Request( 'POST', "/plume/v1/conversations/{$conversation}/messages" );
		$request->set_body_params( [ 'content' => 'Make me a contact page' ] );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( PageCreation::NO_BLOCK_EDITOR, $response->get_data()['code'] );
		$this->assertSame( [], $store->get_messages( $conversation ) );
	}
}
