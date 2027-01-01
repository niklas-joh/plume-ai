<?php
/**
 * A page written in chat: kept as a list, made into a draft on the person's click.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\PageMake\PageCreation;
use Plume\PageMake\PageList;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageTools;
use Plume\PageMake\ThemePages;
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
	 * The writing rules are not part of the tool sent with every message: a call without
	 * sections, which the tool's ability allows, is answered with them.
	 *
	 * @return void
	 */
	public function test_a_call_without_sections_is_answered_with_the_rules(): void {
		// A theme that shows page titles.
		add_filter( 'pre_option_stylesheet', static fn(): string => 'a-theme-with-titles' );
		add_filter( 'pre_option_template', static fn(): string => 'a-theme-with-titles' );

		$ability = ( new ToolRegistry() )->ability( 'plan_page' );
		$this->assertTrue( $ability->validate_input( [ 'title' => 'Contact us' ] ) );

		$result = ( new PageTools() )->plan( [ 'title' => 'Contact us' ], get_current_user_id() );

		$this->assertSame( 'page_rules', $result['status'] );
		$this->assertArrayNotHasKey( 'id', $result );
		$this->assertStringContainsString( SectionList::guide(), $result['rules'] );
		$this->assertStringContainsString( ThemePages::title_rule(), $result['rules'] );
		$this->assertStringNotContainsString( 'Never invent', $ability->get_description() );

		$offered = array_column( ( new ToolRegistry() )->get_available(), 'parameters', 'name' );
		$this->assertSame( [ 'title' ], $offered['plan_page']['required'] );
	}

	/**
	 * A page resting on another website waits for its address or words, both before and after the rules.
	 *
	 * @return void
	 */
	public function test_a_page_from_another_website_asks_for_its_words(): void {
		$offered = array_column( ( new ToolRegistry() )->get_available(), 'description', 'name' );
		$result  = ( new PageTools() )->plan( [ 'title' => 'Our bakery' ], get_current_user_id() );

		$this->assertStringContainsString( PageTools::words_first(), $offered['plan_page'] );
		$this->assertStringContainsString( PageTools::words_first(), $result['rules'] );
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
	 * The chat that planned a page is the one found when that page is opened.
	 *
	 * @return void
	 */
	public function test_a_made_page_links_the_chat_that_planned_it(): void {
		Schema::create_tables();
		$store = new ConversationStore();
		$chat  = $store->create( 'A page' );
		$id    = $this->planned();
		PageList::update( $id, [ 'conversation' => $chat ] );

		$this->assertNotWPError( ( new PageMaker() )->make( $id, self::$editor_user_id ) );

		$this->assertSame( (int) PageList::get( $id )['post_id'], (int) $store->get_conversation( $chat )['post_id'] );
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
	 * Themes that print the page title unless a page says otherwise, with the setting that says so.
	 *
	 * @return array<string, array{string, string, string|null, string}>
	 */
	public static function themes_with_a_title_setting(): array {
		return [
			'Blocksy' => [ 'blocksy', 'blocksy_post_meta_options', 'has_hero_section', 'disabled' ],
			'Neve'    => [ 'neve', 'neve_meta_disable_title', null, 'on' ],
			'Sydney'  => [ 'sydney', '_sydney_page_disable_title', null, '1' ],
			'Zakra'   => [ 'zakra', 'zakra_page_header', null, '' ],
		];
	}

	/**
	 * A page made on such a theme has the theme's title hidden, so its opening is the main heading.
	 *
	 * @dataProvider themes_with_a_title_setting
	 *
	 * @param string      $theme  Theme folder.
	 * @param string      $key    Page setting.
	 * @param string|null $inside Entry of the setting, where the theme keeps them all in one.
	 * @param string      $hidden The stored value that hides the title.
	 * @return void
	 */
	public function test_the_theme_title_is_hidden_on_a_made_page( string $theme, string $key, ?string $inside, string $hidden ): void {
		remove_all_filters( 'pre_option_template' );
		remove_all_filters( 'pre_option_stylesheet' );
		add_filter( 'pre_option_template', static fn(): string => $theme );
		add_filter( 'pre_option_stylesheet', static fn(): string => $theme );
		$id = $this->planned();

		$this->assertNotWPError( ( new PageMaker() )->make( $id, self::$editor_user_id ) );

		$post    = get_post( (int) PageList::get( $id )['post_id'] );
		$setting = get_post_meta( $post->ID, $key, true );
		$this->assertTrue( metadata_exists( 'post', $post->ID, $key ) );
		$this->assertSame( $hidden, null === $inside ? $setting : ( $setting[ $inside ] ?? null ) );
		$this->assertMatchesRegularExpression( '#<h1[^>]*>Get in touch</h1>#', $post->post_content );
	}

	/**
	 * A draft left by a request that died half way is binned, so anything on it can be had back.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_half_made_draft_goes_to_the_bin(): void {
		$id   = $this->planned();
		$left = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		PageList::update( $id, [ 'post_id' => $left ] );

		$made = ( new PageMaker() )->make( $id, self::$editor_user_id );

		$this->assertSame( 'made', $made['state'] );
		$this->assertSame( 'trash', get_post_status( $left ) );
		$this->assertNotSame( $left, (int) PageList::get( $id )['post_id'] );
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

			foreach ( SectionKit::LOOKS as $look ) {
				$result = ( new PageTools() )->plan(
					[
						'title'    => "Everything, {$name}, {$look}",
						'sections' => $sections,
						'to_check' => [],
					],
					self::$editor_user_id
				);
				$this->assertSame( 'page_ready', $result['status'] ?? $result['error'], $name );

				$made = ( new PageMaker() )->make( $result['id'], self::$editor_user_id, $look );

				$this->assertNotWPError( $made, "{$look}: {$name}" );
				$this->assertSame( 'made', $made['state'], "{$look}: {$name}" );
			}
		}
		kses_remove_filters();
	}

	/**
	 * Ask a page route something.
	 *
	 * @param string                $method HTTP method.
	 * @param string                $path   What follows the page's address.
	 * @param array<string, string> $params Query or body parameters.
	 * @return \WP_REST_Response
	 */
	private static function ask( string $method, string $path, array $params = [] ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, "/plume/v1/pages/{$path}" );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A page is made in the look picked, the next one starts in it, and an unknown look is refused.
	 *
	 * @return void
	 */
	public function test_a_page_is_made_in_the_look_picked_and_that_look_is_kept(): void {
		$id = $this->planned();

		$this->assertSame( 'clear', self::ask( 'GET', $id )->get_data()['look'] );
		$this->assertSame( 400, self::ask( 'GET', $id, [ 'look' => 'neon' ] )->get_status() );
		$previewed = self::ask( 'GET', $id, [ 'look' => 'mosaic' ] )->get_data();
		$this->assertSame( 'mosaic', $previewed['look'] );
		$this->assertNotSame( md5( self::ask( 'GET', $id )->get_data()['preview'] ), md5( $previewed['preview'] ) );

		self::ask( 'POST', $id, [ 'look' => 'mosaic' ] );

		$this->assertStringContainsString( 'plume-mosaic', get_post( (int) PageList::get( $id )['post_id'] )->post_content );
		$this->assertSame( 'mosaic', self::ask( 'GET', $this->planned() )->get_data()['look'] );
	}

	/**
	 * Another look replaces the draft's content and nothing else, and calls nobody.
	 *
	 * @return void
	 */
	public function test_an_untouched_page_can_be_drawn_in_another_look(): void {
		$id = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id  = (int) PageList::get( $id )['post_id'];
		$before   = get_post( $post_id );
		$check    = get_post_meta( $post_id, PageMaker::META, true );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $answer ) use ( &$requests ) {
				++$requests;
				return $answer;
			}
		);
		$this->assertTrue( self::ask( 'GET', $id )->get_data()['can_change'] );

		$response = self::ask( 'POST', "{$id}/look", [ 'look' => 'magazine' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'magazine', $response->get_data()['look'] );
		$this->assertTrue( $response->get_data()['can_change'] );
		$after = get_post( $post_id );
		$this->assertNotSame( md5( $before->post_content ), md5( $after->post_content ) );
		foreach ( [ 'post_title', 'post_name', 'post_status', 'post_author', 'post_excerpt' ] as $field ) {
			$this->assertSame( $before->$field, $after->$field, $field );
		}
		$now = get_post_meta( $post_id, PageMaker::META, true );
		$this->assertSame( $check['to_check'], $now['to_check'] );
		$this->assertSame( 'magazine', $now['look'] );
		$this->assertContains( $before->post_content, array_column( array_values( wp_get_post_revisions( $post_id ) ), 'post_content' ) );
		$this->assertSame( 0, $requests );
	}

	/**
	 * Things that happen to a page after which its look stays as it is.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public static function touched(): array {
		return [
			'edited'               => [
				static fn( int $post_id ) => wp_update_post(
					[
						'ID'           => $post_id,
						'post_content' => get_post( $post_id )->post_content . '<!-- wp:paragraph --><p>Mine.</p><!-- /wp:paragraph -->',
					]
				),
			],
			'published'            => [
				static function ( int $post_id ): void {
					wp_update_post(
						[
							'ID'          => $post_id,
							'post_status' => 'publish',
						]
					);
				},
			],
			'holding unsaved work' => [
				static function ( int $post_id ): void {
					require_once ABSPATH . 'wp-admin/includes/post.php';
					wp_update_post( [ 'ID' => $post_id ] );
					$autosave = wp_insert_post(
						[
							'post_type'    => 'revision',
							'post_status'  => 'inherit',
							'post_parent'  => $post_id,
							'post_name'    => "{$post_id}-autosave-v1",
							'post_content' => 'Half typed.',
							'post_date'    => gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS ),
						]
					);
					global $wpdb;
					$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS ) ], [ 'ID' => $autosave ] );
					clean_post_cache( $autosave );
				},
			],
			'open by someone else' => [
				static function ( int $post_id ): void {
					require_once ABSPATH . 'wp-admin/includes/post.php';
					$mine = get_current_user_id();
					wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
					wp_set_post_lock( $post_id );
					wp_set_current_user( $mine );
				},
			],
			'run by a page builder' => [
				static fn( int $post_id ) => update_post_meta( $post_id, '_elementor_edit_mode', 'builder' ),
			],
			'not to be changed'    => [
				static fn() => update_option( 'plume_tool_permissions', [ 'update_post' => 'never' ] ),
			],
		];
	}

	/**
	 * A page somebody has touched is never written over, and its card stops offering looks.
	 *
	 * @dataProvider touched
	 *
	 * @param callable $touch Does it.
	 * @return void
	 */
	public function test_a_touched_page_keeps_its_look( callable $touch ): void {
		$id = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];
		$touch( $post_id );
		$content = get_post( $post_id )->post_content;

		$response = self::ask( 'POST', "{$id}/look", [ 'look' => 'mosaic' ] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertArrayNotHasKey( 'can_change', self::ask( 'GET', $id )->get_data() );
	}

	/**
	 * A redraw would drop a picture that has since been deleted, so the page stays as it is.
	 *
	 * @return void
	 */
	public function test_a_page_that_lost_a_picture_keeps_its_look(): void {
		$picture = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $picture, '_wp_attached_file', '2026/12/door.jpg' );
		$page                           = self::contact_page();
		$page['sections'][0]['picture'] = [
			'id'  => $picture,
			'alt' => 'The door',
		];
		$id = ( new PageTools() )->plan( $page, self::$editor_user_id )['id'];
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];
		$content = get_post( $post_id )->post_content;
		$this->assertStringContainsString( 'door.jpg', $content );

		wp_delete_post( $picture, true );

		$this->assertSame( 409, self::ask( 'POST', "{$id}/look", [ 'look' => 'mosaic' ] )->get_status() );
		$this->assertSame( $content, get_post( $post_id )->post_content );
	}

	/**
	 * With the choice switched off, every page is drawn the first way and nothing is offered.
	 *
	 * @return void
	 */
	public function test_looks_can_be_switched_off(): void {
		update_option( 'plume_page_look', 'mosaic' );
		add_filter( 'plume_page_looks_enabled', '__return_false' );
		$id = $this->planned();

		$this->assertArrayNotHasKey( 'look', self::ask( 'GET', $id )->get_data() );
		self::ask( 'POST', $id, [ 'look' => 'mosaic' ] );

		$content = get_post( (int) PageList::get( $id )['post_id'] )->post_content;
		$this->assertStringNotContainsString( 'plume-mosaic', $content );
		$this->assertArrayNotHasKey( 'can_change', self::ask( 'GET', $id )->get_data() );
		$this->assertSame( 404, self::ask( 'POST', "{$id}/look", [ 'look' => 'mosaic' ] )->get_status() );
	}

	/**
	 * The line about Plume Pro waits for a second page, is for who manages the site, and stays closed.
	 *
	 * @return void
	 */
	public function test_the_line_about_pro_shows_from_the_second_page_until_closed(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$first  = $this->planned();
		$second = $this->planned();

		self::ask( 'POST', $first );
		$this->assertArrayNotHasKey( 'pro_hint', self::ask( 'GET', $first )->get_data() );
		self::ask( 'POST', $second );
		$this->assertStringContainsString( 'page=plume-settings', self::ask( 'GET', $first )->get_data()['pro_hint'] );
		$this->assertStringEndsWith( '#plume-plan', self::ask( 'GET', $first )->get_data()['pro_hint'], 'The offer, not the usage figures above it.' );

		$this->assertSame( 200, self::ask( 'POST', 'hint' )->get_status() );
		$this->assertArrayNotHasKey( 'pro_hint', self::ask( 'GET', $first )->get_data() );
	}

	/**
	 * Somebody who cannot manage the site is told nothing about Plume Pro.
	 *
	 * @return void
	 */
	public function test_an_editor_is_not_offered_pro_under_a_page(): void {
		$first = $this->planned();
		self::ask( 'POST', $first );
		self::ask( 'POST', $this->planned() );

		$this->assertArrayNotHasKey( 'pro_hint', self::ask( 'GET', $first )->get_data() );
		$this->assertSame( 403, self::ask( 'POST', 'hint' )->get_status() );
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

		// Nor redraw it once the owner has made it.
		wp_set_current_user( self::$editor_user_id );
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];
		$content = get_post( $post_id )->post_content;
		wp_set_current_user( $other );

		$this->assertSame( 404, self::ask( 'POST', "{$id}/look", [ 'look' => 'mosaic' ] )->get_status() );
		$this->assertSame( $content, get_post( $post_id )->post_content );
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
		// A style written inside a script is not one of the page's styles.
		add_action(
			'wp_head',
			static function (): void {
				echo '<script>var rule = "<style>.from-a-script{}</style>";</script>';
				// A plugin that opens a buffer and leaves it open.
				ob_start();
			}
		);
		$id    = $this->planned();
		$query = $GLOBALS['wp_query'];
		$post  = $GLOBALS['post'] ?? null;
		$done  = wp_styles()->done;
		$level = ob_get_level();

		// Twice, because WordPress prints a style once in a request.
		foreach ( [ 1, 2 ] as $time ) {
			$shown = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', "/plume/v1/pages/{$id}" ) )->get_data();

			$this->assertStringContainsString( '--brand:#123456', $shown['preview'], "Time {$time}" );
			$this->assertMatchesRegularExpression( '/class="[^"]*page-template-default/', $shown['preview'], "Time {$time}" );
		}
		$this->assertStringNotContainsString( 'from-a-script', $shown['preview'] );
		$this->assertSame( $query, $GLOBALS['wp_query'] );
		$this->assertSame( $post, $GLOBALS['post'] ?? null );
		$this->assertSame( $done, wp_styles()->done );
		$this->assertSame( $level, ob_get_level() );
		$this->assertNull( get_post( 1999999999 ) );
	}

	/**
	 * Late block-variation styles added after the head appear in the preview.
	 *
	 * @return void
	 */
	public function test_the_preview_includes_late_block_variation_styles(): void {
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				if ( is_page() ) {
					wp_register_style( 'block-style-variation-styles', false, [], false );
					wp_add_inline_style( 'block-style-variation-styles', '.late-variation{color:red}' );
				}
			}
		);
		$id    = $this->planned();
		$shown = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', "/plume/v1/pages/{$id}" ) )->get_data();
		$this->assertStringContainsString( '.late-variation', $shown['preview'] );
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
	 * A list planned in a chat goes when that chat is deleted, and other lists stay.
	 *
	 * @return void
	 */
	public function test_deleting_a_chat_drops_the_pages_planned_in_it(): void {
		Schema::create_tables();
		$conversation = ( new ConversationStore() )->create( 'A page' );
		$in_the_chat  = $this->planned();
		$elsewhere    = $this->planned();
		PageList::update( $in_the_chat, [ 'conversation' => $conversation ] );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'DELETE', "/plume/v1/conversations/{$conversation}" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( PageList::get( $in_the_chat ) );
		$this->assertNotNull( PageList::get( $elsewhere ) );
	}

	/**
	 * One person's lists do not pile up: the oldest goes once there are more than thirty.
	 *
	 * @return void
	 */
	public function test_only_the_newest_thirty_lists_are_kept_for_a_person(): void {
		wp_set_current_user( self::$editor_user_id );
		$user = get_current_user_id();
		$ids  = [];
		for ( $i = 0; $i < 31; $i++ ) {
			$ids[] = PageList::add( $user, "Page {$i}", [], [] );
		}

		$this->assertNull( PageList::get( $ids[0] ) );
		$this->assertNotNull( PageList::get( $ids[1] ) );
		$this->assertNotNull( PageList::get( $ids[30] ) );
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
