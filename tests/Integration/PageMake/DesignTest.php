<?php
/**
 * Choosing a page's design: kept for each person, and recorded with the page it drew.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageEdit\PageEditing;
use Plume\PageKit\SectionKit;
use Plume\PageMake\PageList;
use Plume\PageMake\PageLooks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedesign;
use Plume\PageMake\PageRedraw;
use Plume\PageMake\PageSource;
use Plume\PageMake\PageTools;
use Plume\PageMake\ThemePages;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Only someone who may make pages can choose, their choice affects nobody else, and a made page
 * keeps what it was drawn from.
 */
class DesignTest extends IntegrationTestCase {

	public function setUp(): void {
		parent::setUp();
		add_theme_support( 'align-wide' );
		wp_set_current_user( self::$editor_user_id );
	}

	public function tearDown(): void {
		remove_filter( 'wp_theme_json_data_theme', [ self::class, 'dark_theme' ] );
		wp_clean_theme_json_cache();
		remove_theme_support( 'align-wide' );
		parent::tearDown();
	}

	/**
	 * Keep a two section page as the chat tool does.
	 *
	 * @param array<string, mixed> $extra Further tool arguments.
	 * @return string List ID.
	 */
	private function planned( array $extra = [] ): string {
		$result = ( new PageTools() )->plan(
			$extra + [
				'title'    => 'Opening hours',
				'analysis' => 'A page.',
				'sections' => [
					[
						'type'  => 'hero',
						'tone'  => 'plain',
						'title' => 'Come and see us',
						'text'  => 'We are open every weekday.',
					],
					[
						'type'  => 'text',
						'tone'  => 'plain',
						'title' => 'What to expect',
						'text'  => 'A warm welcome.',
					],
				],
				'to_check' => [],
			],
			get_current_user_id()
		);

		return $result['id'];
	}

	/**
	 * Ask the design route.
	 *
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $params Body parameters.
	 * @return \WP_REST_Response
	 */
	private function ask( string $method, array $params = [] ): \WP_REST_Response {
		return $this->rest_do( $method, '/plume/v1/design-choice', $params );
	}

	public function test_a_persons_choice_is_theirs_alone_and_beats_the_old_site_setting(): void {
		// Answered by a filter, as a saved option would outlast this test: the table upgrade commits it.
		add_filter( 'pre_option_plume_page_look', static fn(): string => 'magazine' );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->assertSame( 'magazine', PageLooks::choose() );

		$this->assertSame( 200, $this->ask( 'POST', [ 'design' => 'mosaic' ] )->get_status() );

		$this->assertSame( 'mosaic', $this->ask( 'GET' )->get_data()['design'] );
		$this->assertSame( 'magazine', PageLooks::choose( null, $other ) );
		$this->assertSame( 'clear', PageLooks::choose( 'clear' ) );
	}

	public function test_only_someone_who_may_make_pages_can_choose(): void {
		foreach ( [ 0, self::$subscriber_user_id, self::factory()->user->create( [ 'role' => 'author' ] ) ] as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( [ 'GET', 'POST' ] as $method ) {
				$status = $this->ask( $method, [ 'design' => 'mosaic' ] )->get_status();
				$this->assertContains( $status, [ 401, 403 ], "User {$user_id}, {$method}" );
			}
			$this->assertEmpty( get_user_meta( $user_id, PageLooks::USER_META, true ) );
		}
	}

	public function test_the_choice_comes_with_a_preview_of_each_design(): void {
		$data = $this->ask( 'GET' )->get_data();

		$this->assertSame( SectionKit::LOOKS, array_keys( (array) $data['previews'] ) );
		$this->assertMatchesRegularExpression( '/^#[0-9a-f]{3,8}$/i', $data['swatch'] );
	}

	public function test_there_are_no_previews_where_a_theme_draws_sections_narrow(): void {
		add_filter( 'pre_option_template', static fn(): string => 'twentytwentyone' );

		$this->assertSame( '{}', wp_json_encode( $this->ask( 'GET' )->get_data()['previews'] ) );
	}

	public function test_an_unknown_design_is_refused_and_the_switch_turns_the_route_off(): void {
		$this->assertSame( 400, $this->ask( 'POST', [ 'design' => 'neon' ] )->get_status() );

		add_filter( 'plume_page_looks_enabled', '__return_false' );

		$this->assertSame( 404, $this->ask( 'GET' )->get_status() );
		$this->assertSame( 404, $this->ask( 'POST', [ 'design' => 'mosaic' ] )->get_status() );
		$this->assertSame( '', get_user_meta( self::$editor_user_id, PageLooks::USER_META, true ) );
	}

	public function test_a_design_picked_on_a_card_stays_on_that_card(): void {
		$mine = $this->planned();

		$this->ask(
			'POST',
			[
				'design' => 'mosaic',
				'page'   => $mine,
			]
		);
		PageLooks::remember( 'magazine' );

		$this->assertSame( 'mosaic', $this->rest_do( 'GET', "/plume/v1/pages/{$mine}" )->get_data()['look'] );
		( new PageMaker() )->make( $mine, self::$editor_user_id );
		$this->assertSame( [ 'mosaic' ], $this->drawn( (int) PageList::get( $mine )['post_id'] ) );
	}

	public function test_nobody_can_change_the_design_on_another_persons_card(): void {
		$theirs = $this->planned();
		$before = PageList::get( $theirs );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->ask(
			'POST',
			[
				'design' => 'mosaic',
				'page'   => $theirs,
			]
		);

		$this->assertSame( $before, PageList::get( $theirs ) );
	}

	public function test_opening_an_older_card_leaves_the_persons_later_choice_alone(): void {
		$id = $this->planned();
		PageLooks::remember( 'mosaic' );

		// The card still shows, and so sends, the design it was written in.
		( new PageMaker() )->make( $id, self::$editor_user_id, 'clear' );

		$this->assertSame( 'mosaic', PageLooks::choose() );
	}

	public function test_a_design_picked_late_or_with_a_padded_id_leaves_the_list_alone(): void {
		$id     = $this->planned();
		$before = PageList::get( $id );
		$this->ask(
			'POST',
			[
				'design' => 'mosaic',
				'page'   => $id . "\n",
			]
		);
		$this->assertSame( $before, PageList::get( $id ) );

		( new PageMaker() )->make( $id, self::$editor_user_id );
		$made = PageList::get( $id );
		$this->ask(
			'POST',
			[
				'design' => 'magazine',
				'page'   => $id,
			]
		);
		$this->assertSame( $made, PageList::get( $id ) );
	}

	public function test_a_made_page_keeps_what_it_was_drawn_from_and_the_design(): void {
		$id = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];

		$source = PageSource::of( $post_id );
		$this->assertSame( [ 'hero', 'text' ], array_column( $source['sections'], 'type' ) );
		$this->assertSame( [ 'clear' ], $this->drawn( $post_id ) );
		$this->assertSame( PLUME_VERSION, $source['kit'] );

		( new PageRedraw() )->redraw( $id, self::$editor_user_id, 'mosaic' );

		$this->assertSame( [ 'clear', 'mosaic' ], $this->drawn( $post_id ) );
		$this->assertSame( $source['sections'], PageSource::of( $post_id )['sections'] );
	}

	/**
	 * The looks a page has been drawn in, the newest last.
	 *
	 * @param int $post_id Page.
	 * @return string[]
	 */
	private function drawn( int $post_id ): array {
		return array_column( array_column( PageSource::designs( PageSource::of( $post_id ) ), 'design' ), 'style' );
	}

	public function test_what_a_page_was_drawn_from_stays_private_to_the_page(): void {
		$id = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];
		$copy    = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_post_meta( $copy, PageSource::META_KEY, get_post_meta( $post_id, PageSource::META_KEY, true ) );

		// A copy of the page made by another plugin is not taken for the page it drew.
		$this->assertNull( PageSource::of( $copy ) );
		$this->assertTrue( apply_filters( 'wxr_export_skip_postmeta', false, PageSource::META_KEY ) );
		$this->assertArrayNotHasKey(
			PageSource::META_KEY,
			(array) $this->rest_do( 'GET', "/wp/v2/pages/{$post_id}" )->get_data()['meta']
		);
	}

	/**
	 * Give the theme a dark page.
	 *
	 * @param \WP_Theme_JSON_Data $data The theme's own settings.
	 * @return \WP_Theme_JSON_Data
	 */
	public static function dark_theme( $data ) {
		return $data->update_with(
			[
				'version' => 3,
				'styles'  => [
					'color' => [
						'background' => '#0f172a',
						'text'       => '#f1f5f9',
					],
				],
			]
		);
	}

	public function test_a_light_page_on_a_dark_theme_stays_light_when_its_design_changes(): void {
		add_filter( 'wp_theme_json_data_theme', [ self::class, 'dark_theme' ] );
		wp_clean_theme_json_cache();

		$id = $this->planned( [ 'background' => 'light' ] );
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];
		( new PageRedraw() )->redraw( $id, self::$editor_user_id, 'mosaic' );

		$this->assertTrue( PageSource::light( $post_id ) );
		$this->assertStringNotContainsString( 'background-color:#0f172a', get_post( $post_id )->post_content );
		$this->assertStringContainsString( '.entry-content){background:#ffffff', $this->front_css( $post_id ) );
		$this->assertStringContainsString( 'body.editor-styles-wrapper{background:#ffffff', $this->editor_css( $post_id ) );
		$this->assertStringContainsString( 'never say you made it dark', PageEditing::chat_rules( get_post( $post_id ), self::$editor_user_id ) );
		// The design is still the one picked, not a different one for being light.
		$this->assertSame( 'mosaic', PageRedesign::label( end( PageSource::of( $post_id )['designs'] )['design'] )['design'] );
	}

	public function test_a_page_nobody_asked_to_be_light_keeps_the_theme_s_colours(): void {
		add_filter( 'wp_theme_json_data_theme', [ self::class, 'dark_theme' ] );
		wp_clean_theme_json_cache();

		$rules = ( new PageTools() )->plan( [], get_current_user_id() )['rules'];
		$id    = $this->planned();
		( new PageMaker() )->make( $id, self::$editor_user_id );
		$post_id = (int) PageList::get( $id )['post_id'];

		$this->assertStringContainsString( 'This theme is dark', $rules );
		$this->assertFalse( PageSource::light( $post_id ) );
		$this->assertStringNotContainsString( '.entry-content){background', $this->front_css( $post_id ) );
		$this->assertStringNotContainsString( 'body.editor-styles-wrapper{background', $this->editor_css( $post_id ) );

		// A change to the page cannot turn it light, and the model is told so.
		$change = PageEditing::chat_rules( get_post( $post_id ), self::$editor_user_id );
		$this->assertStringContainsString( 'cannot make its background light', $change );
		$this->assertStringContainsString( 'call plan_page with from_page set to ' . $post_id . ', background "light"', $change );
	}

	private function front_css( int $post_id ): string {
		wp_publish_post( $post_id );
		$GLOBALS['wp_styles'] = null;
		$this->go_to( get_permalink( $post_id ) );
		ThemePages::keep_readable();
		do_action( 'wp_enqueue_scripts' );

		return implode( '', (array) wp_styles()->get_data( 'plume-made-page', 'after' ) );
	}

	private function editor_css( int $post_id ): string {
		$settings = ThemePages::keep_readable_in_editor( [ 'styles' => [] ], new \WP_Block_Editor_Context( [ 'post' => get_post( $post_id ) ] ) );

		return implode( '', array_column( $settings['styles'], 'css' ) );
	}
}
