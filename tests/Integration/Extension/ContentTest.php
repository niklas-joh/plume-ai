<?php
/**
 * The site's words read, changed, asked about and shown for an add-on.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Extension;

use Plume\Settings\ProviderSettings;
use Plume\Extension\Content;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolPermissions;

/**
 * On real WordPress, with the managed service's replies faked.
 *
 * @group integration
 */
class ContentTest extends IntegrationTestCase {

	private const OLD = '14 Mill Lane';

	private const NEW = '3 Station Road';

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		delete_option( 'plume_enable_write_tools' );
		parent::tear_down();
	}

	/**
	 * A post that says the old address in its title, content and excerpt.
	 *
	 * @param array<string, mixed> $args Anything else about it.
	 * @return \WP_Post
	 */
	private function post( array $args = [] ): \WP_Post {
		$id = self::factory()->post->create(
			$args + [
				'post_title'   => 'Find us at ' . self::OLD,
				'post_content' => '<!-- wp:paragraph --><p>We are at ' . self::OLD . '.</p><!-- /wp:paragraph -->',
				'post_excerpt' => 'At ' . self::OLD,
				'post_status'  => 'publish',
				'post_author'  => $this->admin,
			]
		);

		return get_post( $id );
	}

	/**
	 * The same three fields with the new address.
	 *
	 * @param array<string, mixed> $state From Content::state().
	 * @return array<string, string>
	 */
	private static function moved( array $state ): array {
		return str_replace( self::OLD, self::NEW, array_intersect_key( $state, array_flip( [ 'title', 'content', 'excerpt' ] ) ) );
	}

	public function test_words_are_saved_without_moving_the_post_and_saving_the_earlier_ones_puts_it_back(): void {
		$post   = $this->post( [ 'post_date' => '2020-01-02 03:04:05' ] );
		$before = Content::state( $post->ID );

		$saved = Content::save( $post->ID, self::moved( $before ), $before['hash'] );

		$this->assertArrayNotHasKey( 'code', $saved, $saved['message'] ?? '' );
		$after = get_post( $post->ID );
		$this->assertSame( 'Find us at ' . self::NEW, $after->post_title );
		$this->assertStringContainsString( self::NEW, $after->post_content );
		$this->assertSame( 'At ' . self::NEW, $after->post_excerpt );
		$this->assertSame( [ $post->post_name, 'publish', $post->post_date ], [ $after->post_name, $after->post_status, $after->post_date ] );
		$this->assertNotEmpty( wp_get_post_revisions( $post->ID ) );
		$this->assertSame( Content::state( $post->ID )['hash'], $saved['hash'] );

		Content::save( $post->ID, $before, $saved['hash'] );

		$this->assertSame( $before, Content::state( $post->ID ) );
	}

	public function test_a_draft_that_was_never_dated_stays_without_a_date(): void {
		$post = $this->post( [ 'post_status' => 'draft' ] );
		$this->assertSame( '0000-00-00 00:00:00', $post->post_date_gmt );
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_date' => '2020-01-02 03:04:05' ], [ 'ID' => $post->ID ] );
		clean_post_cache( $post->ID );
		$before = Content::state( $post->ID );

		$saved = Content::save( $post->ID, self::moved( $before ), $before['hash'] );

		$this->assertArrayNotHasKey( 'code', $saved, $saved['message'] ?? '' );
		$after = get_post( $post->ID );
		$this->assertSame( [ 'draft', '2020-01-02 03:04:05', '0000-00-00 00:00:00' ], [ $after->post_status, $after->post_date, $after->post_date_gmt ] );
	}

	public function test_words_changed_since_they_were_read_are_left_alone(): void {
		$post   = $this->post();
		$before = Content::state( $post->ID );
		wp_update_post(
			[
				'ID'         => $post->ID,
				'post_title' => 'Someone else wrote this',
			]
		);

		$result = Content::save( $post->ID, self::moved( $before ), $before['hash'] );

		$this->assertSame( 'changed', $result['code'] );
		$this->assertSame( 'Someone else wrote this', get_post( $post->ID )->post_title );
	}

	public function test_words_something_else_changes_as_they_are_saved_are_put_back(): void {
		$post   = $this->post();
		$before = Content::state( $post->ID );
		$spoil  = static function ( array $data ): array {
			if ( str_contains( $data['post_title'], self::NEW ) ) {
				$data['post_title'] .= ' (spoilt)';
				$data['post_status'] = 'pending';
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $spoil );

		$result = Content::save( $post->ID, self::moved( $before ), $before['hash'] );
		remove_filter( 'wp_insert_post_data', $spoil );

		$this->assertSame( 'altered', $result['code'] );
		$this->assertSame( $before, Content::state( $post->ID ) );
	}

	public function test_seo_details_are_all_put_back_when_one_cannot_be_saved(): void {
		$post = $this->post();
		update_post_meta( $post->ID, '_plume_seo_title', 'Title at ' . self::OLD );
		update_post_meta( $post->ID, '_plume_seo_description', 'About ' . self::OLD );
		// Left behind by a plugin that is off, and already saying the new words.
		update_post_meta( $post->ID, '_yoast_wpseo_title', 'Title at ' . self::NEW );
		$seen  = Content::seo( $post->ID );
		$spoil = static function ( mixed $check, int $id, string $key, mixed $value ): mixed {
			// Says it saved the new description, and did not.
			return '_plume_seo_description' === $key && str_contains( (string) $value, self::NEW ) ? true : $check;
		};
		add_filter( 'update_post_metadata', $spoil, 10, 4 );

		$result = Content::save_seo( $post->ID, str_replace( self::OLD, self::NEW, $seen ), $seen );
		remove_filter( 'update_post_metadata', $spoil, 10 );

		$this->assertSame( 'altered', $result['code'] );
		$this->assertSame( $seen, Content::seo( $post->ID ) );
		$this->assertSame( 'Title at ' . self::NEW, get_post_meta( $post->ID, '_yoast_wpseo_title', true ) );
	}

	/**
	 * @dataProvider theme_types
	 * @param string $type Post type.
	 */
	public function test_what_a_theme_or_menu_is_made_of_is_saved_by_an_administrator_only( string $type ): void {
		$post   = $this->post( [ 'post_type' => $type ] );
		$before = Content::state( $post->ID );

		$saved = Content::save( $post->ID, [ 'content' => str_replace( self::OLD, self::NEW, $before['content'] ) ], $before['hash'] );

		$this->assertArrayNotHasKey( 'code', $saved, $saved['message'] ?? '' );
		$this->assertStringContainsString( self::NEW, get_post( $post->ID )->post_content );

		if ( 'wp_block' !== $type ) {
			wp_set_current_user( self::$editor_user_id );
			$this->assertSame( 'not_allowed', Content::refusal( $post->ID )['code'] );
			$this->assertSame( 'not_allowed', Content::state( $post->ID )['code'] );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function theme_types(): array {
		return [
			'a synced pattern' => [ 'wp_block' ],
			'a menu'           => [ 'wp_navigation' ],
			'a template part'  => [ 'wp_template_part' ],
			'a template'       => [ 'wp_template' ],
		];
	}

	public function test_changes_switched_off_stop_every_change(): void {
		$post = $this->post( [ 'post_status' => 'draft' ] );
		update_option( 'plume_enable_write_tools', 0 );

		$this->assertSame( 'writes_off', Content::refusal()['code'] );
		$this->assertSame( 'writes_off', Content::refusal( $post->ID )['code'] );
		$this->assertSame( 'writes_off', Content::refusal( Content::TAGLINE )['code'] );
		$this->assertSame(
			'writes_off',
			Content::ask(
				[
					'task'   => 'x',
					'data'   => [],
					'schema' => [],
					'check'  => static fn( array $answer ): array => $answer,
				]
			)['code']
		);
		$this->assertArrayHasKey( 'hash', Content::state( $post->ID ), 'Reading goes on.' );
	}

	public function test_publishing_switched_off_leaves_what_visitors_see_alone(): void {
		$live  = $this->post();
		$draft = $this->post( [ 'post_status' => 'draft' ] );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertNull( Content::refusal() );
		$this->assertSame( 'writes_off', Content::refusal( $live->ID )['code'] );
		$this->assertNull( Content::refusal( $draft->ID ) );
		foreach ( [ Content::SITE_TITLE, Content::TAGLINE, Content::WIDGETS ] as $setting ) {
			$this->assertSame( 'writes_off', Content::refusal( $setting )['code'], $setting );
		}
	}

	public function test_the_title_tagline_and_widgets_need_the_rights_to_change_them(): void {
		$this->assertNull( Content::refusal( Content::TAGLINE ) );
		$this->assertSame( 'not_allowed', Content::refusal( 'admin_email' )['code'] );

		wp_set_current_user( self::$editor_user_id );
		$this->assertSame( 'not_allowed', Content::refusal( Content::TAGLINE )['code'] );
		$this->assertSame( 'not_allowed', Content::refusal( Content::WIDGETS )['code'] );

		wp_set_current_user( self::$subscriber_user_id );
		$this->assertSame( 'not_allowed', Content::refusal()['code'] );
	}

	public function test_a_page_builder_page_is_named_and_left_alone(): void {
		$post = $this->post( [ 'post_type' => 'page' ] );
		update_post_meta( $post->ID, '_elementor_edit_mode', 'builder' );

		$refusal = Content::refusal( $post->ID );

		$this->assertSame( [ 'page_builder', 'Elementor' ], [ $refusal['code'], $refusal['builder'] ] );
		$this->assertArrayHasKey( 'hash', Content::state( $post->ID ) );
	}

	public function test_a_kind_of_content_the_site_left_out_is_refused(): void {
		register_post_type( 'plume_test_event', [ 'public' => true ] );
		$post = $this->post( [ 'post_type' => 'plume_test_event' ] );

		$refusal = Content::refusal( $post->ID );

		unregister_post_type( 'plume_test_event' );
		$this->assertSame( 'writes_off', $refusal['code'] );
	}

	public function test_a_page_someone_else_has_open_or_has_not_saved_is_left_alone(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$post  = $this->post( [ 'post_type' => 'page' ] );
		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $other );
		wp_set_post_lock( $post->ID );
		wp_set_current_user( $this->admin );

		$this->assertSame( 'locked', Content::refusal( $post->ID )['code'] );

		delete_post_meta( $post->ID, '_edit_lock' );
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2020-01-01 00:00:00' ], [ 'ID' => $post->ID ] );
		clean_post_cache( $post->ID );
		_wp_put_post_revision(
			[
				'ID'           => $post->ID,
				'post_content' => 'Typed but not saved.',
			],
			true
		);

		$this->assertSame( 'unsaved', Content::refusal( $post->ID )['code'] );
	}

	public function test_a_post_about_to_publish_is_not_saved_over(): void {
		$post = $this->post(
			[
				'post_status' => 'future',
				'post_date'   => wp_date( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			]
		);
		$this->assertNull( Content::refusal( $post->ID ) );

		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 20 ) ], [ 'ID' => $post->ID ] );
		clean_post_cache( $post->ID );

		$this->assertSame( 'due', Content::refusal( $post->ID )['code'] );
	}

	public function test_code_the_person_may_not_save_stops_the_save(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		kses_remove_filters();
		$post = $this->post(
			[
				'post_author'  => $author,
				'post_content' => '<p>' . self::OLD . '</p><script>map()</script>',
			]
		);
		wp_set_current_user( $author );
		kses_init();

		$this->assertSame( 'would_alter', Content::refusal( $post->ID )['code'] );
		$this->assertStringContainsString( '<script>', get_post( $post->ID )->post_content );
	}

	public function test_seo_details_change_only_where_the_old_text_is_kept_and_swap_back(): void {
		$post = $this->post();
		update_post_meta( $post->ID, '_yoast_wpseo_title', 'Bakery at ' . self::OLD );
		update_post_meta( $post->ID, '_plume_seo_title', 'Bakery at ' . self::OLD );
		update_post_meta( $post->ID, 'rank_math_title', 'Written some other way' );
		$seen = Content::seo( $post->ID );
		$this->assertSame( 'Bakery at ' . self::OLD, $seen['meta_title'] );

		$saved = Content::save_seo( $post->ID, [ 'meta_title' => 'Bakery at ' . self::NEW ], $seen );

		$this->assertSame( 'Bakery at ' . self::NEW, $saved['meta_title'] );
		$this->assertSame( 'Bakery at ' . self::NEW, get_post_meta( $post->ID, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'Written some other way', get_post_meta( $post->ID, 'rank_math_title', true ) );
		$this->assertSame( '', get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ), 'No new copy is made.' );

		$back = Content::save_seo( $post->ID, [ 'meta_title' => $seen['meta_title'] ], $saved );

		$this->assertSame( $seen, $back );
	}

	public function test_seo_details_that_moved_on_or_are_switched_off_are_left_alone(): void {
		$post = $this->post();
		update_post_meta( $post->ID, '_plume_seo_title', 'Now' );

		$this->assertSame( 'changed', Content::save_seo( $post->ID, [ 'meta_title' => 'New' ], [ 'meta_title' => 'Then' ] )['code'] );

		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_NEVER );
		$this->assertSame( 'writes_off', Content::save_seo( $post->ID, [ 'meta_title' => 'New' ], [ 'meta_title' => 'Now' ] )['code'] );
		$this->assertSame( 'Now', get_post_meta( $post->ID, '_plume_seo_title', true ) );
	}

	public function test_a_first_description_can_be_saved_and_taken_away_again(): void {
		$post = $this->post();
		// A plugin that is not running kept this one, so it is nobody's to change.
		update_post_meta( $post->ID, '_seopress_titles_desc', 'Fresh bread daily.' );
		$seen = Content::seo( $post->ID );
		$this->assertSame( '', $seen['og_description'] );

		$saved = Content::save_seo( $post->ID, [ 'og_description' => 'Fresh bread daily.' ], $seen );

		$this->assertSame( 'Fresh bread daily.', $saved['og_description'] );
		$this->assertSame( 'Fresh bread daily.', get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ) );

		$back = Content::save_seo( $post->ID, [ 'og_description' => '' ], $saved );

		$this->assertSame( $seen, $back );
		foreach ( [ '_plume_seo_description', '_yoast_wpseo_metadesc', 'rank_math_description', '_plume_seo_added' ] as $key ) {
			$this->assertFalse( metadata_exists( 'post', $post->ID, $key ), $key );
		}
		$this->assertSame( 'Fresh bread daily.', get_post_meta( $post->ID, '_seopress_titles_desc', true ) );
	}

	public function test_a_description_someone_else_saved_cannot_be_emptied(): void {
		$post = $this->post();
		update_post_meta( $post->ID, '_plume_seo_description', 'Theirs' );

		$refused = Content::save_seo( $post->ID, [ 'og_description' => '' ], Content::seo( $post->ID ) );

		$this->assertSame( 'would_alter', $refused['code'] );
		$this->assertSame( 'Theirs', get_post_meta( $post->ID, '_plume_seo_description', true ) );
	}

	public function test_no_description_is_written_where_it_could_not_be_saved(): void {
		$post  = $this->post();
		$calls = 0;
		$count = static function ( $preempt ) use ( &$calls ) {
			++$calls;
			return $preempt;
		};
		add_filter( 'pre_http_request', $count );
		ToolPermissions::set( ToolPermissions::SEO_META, ToolPermissions::MODE_NEVER );

		$refused = Content::write_description( $post->ID );
		$status  = Content::description_status();
		remove_filter( 'pre_http_request', $count );

		$this->assertSame( 'writes_off', $refused['code'] );
		$this->assertSame( 'writes', $status['off'] );
		$this->assertSame( 0, $calls );
	}

	public function test_a_description_has_a_price_only_where_it_uses_plume_credits(): void {
		$this->assertGreaterThan( 0, Content::description_status()['credits'] );

		( new ProviderSettings() )->set_api_key( 'claude', 'not-a-real-key' );

		$this->assertSame( 0, Content::description_status()['credits'] );
	}

	public function test_a_question_is_asked_only_for_someone_who_may_change_words(): void {
		$question = [
			'task'   => 'Say whether this address is current.',
			'data'   => [ 'sentence' => 'We moved from ' . self::OLD ],
			'schema' => [ 'type' => 'object' ],
			'check'  => static fn( array $answer ): array => $answer,
		];
		$calls    = 0;
		$service  = static function ( $preempt, array $args, string $url ) use ( &$calls ): array {
			$reply = [];
			if ( str_ends_with( $url, '/v1/chat' ) ) {
				++$calls;
				$reply = [
					'tool_calls'      => [
						[
							'id'        => 'call_1',
							'name'      => 'answer',
							'arguments' => [ 'current' => false ],
						],
					],
					'credits_charged' => 2,
				];
			}

			return [
				'headers'  => [ 'content-type' => 'application/json' ],
				'body'     => (string) wp_json_encode( $reply ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
			];
		};
		add_filter( 'pre_http_request', $service, 10, 3 );

		$answer = Content::ask( $question );
		wp_set_current_user( self::$subscriber_user_id );
		$refused = Content::ask( $question );
		remove_filter( 'pre_http_request', $service, 10 );

		$this->assertSame( [ 'current' => false ], $answer['answer'] );
		$this->assertSame( 2, $answer['credits'] );
		$this->assertSame( 'not_allowed', $refused['code'] );
		$this->assertSame( 1, $calls );
	}

	/**
	 * A front page with a header holding a menu and a synced pattern, and the words to show in place
	 * of what each of them says.
	 *
	 * @return array{page: \WP_Post, items: array<int, array<string, string>>}
	 */
	private function site(): array {
		$menu    = $this->post(
			[
				'post_type'    => 'wp_navigation',
				'post_content' => '<!-- wp:navigation-link {"label":"Visit ' . self::OLD . '","url":"/visit/"} /-->',
			]
		);
		$pattern = $this->post(
			[
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:paragraph --><p>Post to ' . self::OLD . '</p><!-- /wp:paragraph -->',
			]
		);
		$part    = $this->post(
			[
				'post_type'    => 'wp_template_part',
				'post_name'    => 'plume-test-footer',
				'post_content' => '<!-- wp:paragraph --><p>Footer ' . self::OLD . '</p><!-- /wp:paragraph -->'
					. '<!-- wp:group --><div class="wp-block-group"><!-- wp:navigation {"ref":' . $menu->ID . ',"overlayMenu":"never"} /--></div><!-- /wp:group -->'
					. '<!-- wp:block {"ref":' . $pattern->ID . '} /-->',
			]
		);
		wp_set_object_terms( $part->ID, get_stylesheet(), 'wp_theme' );
		$page = $this->post( [ 'post_type' => 'page' ] );

		$items = [];
		foreach ( [ $page, $menu, $pattern, $part ] as $post ) {
			$items[ $post->ID ] = [
				'content' => str_replace( self::OLD, self::NEW, $post->post_content ),
			];
		}
		$items[ $page->ID ]['title']   = 'Find us at ' . self::NEW;
		$items[ $page->ID ]['excerpt'] = 'At ' . self::NEW;

		return [
			'page'  => $page,
			'items' => $items,
		];
	}

	public function test_a_page_is_shown_with_new_words_everywhere_around_it_and_nothing_is_saved(): void {
		$site = $this->site();
		update_option( 'blogdescription', 'Bread from ' . self::OLD );
		update_option(
			'widget_block',
			[ 2 => [ 'content' => '<p>' . self::OLD . '</p>' ] ]
		);
		$request = new \WP();

		$this->assertTrue(
			Content::show(
				$request,
				[
					'post_id' => $site['page']->ID,
					'items'   => $site['items'],
					'tagline' => 'Bread from ' . self::NEW,
					'widgets' => [ 2 => '<p>' . self::NEW . '</p>' ],
				]
			)
		);
		$request->query_posts();

		$this->assertTrue( have_posts() );
		the_post();
		$drawn = get_the_title() . get_the_excerpt() . apply_filters( 'the_content', get_the_content() )
			. get_the_title( $site['page']->ID )
			. do_blocks( '<!-- wp:template-part {"slug":"plume-test-footer","theme":"' . get_stylesheet() . '"} /-->' )
			. get_bloginfo( 'description' ) . get_option( 'widget_block' )[2]['content'];

		update_option( 'blogdescription', 'Written back while shown' );
		update_option( 'widget_block', get_option( 'widget_block' ) );
		$this->assertStringNotContainsString( self::OLD, $drawn );
		foreach ( [ 'Find us at', 'At ', 'We are at', 'Footer', 'Visit', 'Post to', 'Bread from' ] as $words ) {
			$this->assertStringContainsString( $words, $drawn );
		}
		remove_all_filters( 'pre_option_blogdescription' );
		remove_all_filters( 'option_widget_block' );
		wp_cache_flush();
		$this->assertSame( 'Bread from ' . self::OLD, get_option( 'blogdescription' ) );
		$this->assertSame( '<p>' . self::OLD . '</p>', get_option( 'widget_block' )[2]['content'] );
		foreach ( array_keys( $site['items'] ) as $post_id ) {
			$this->assertStringNotContainsString( self::NEW, get_post( $post_id )->post_content );
		}
		wp_reset_postdata();
	}

	public function test_a_post_is_shown_as_a_post(): void {
		$post    = $this->post( [ 'post_status' => 'draft' ] );
		$request = new \WP();

		$this->assertTrue( Content::show( $request, [ 'post_id' => $post->ID ] ) );

		$this->assertSame(
			[
				'p'         => $post->ID,
				'post_type' => 'post',
			],
			$request->query_vars
		);
		$request->query_posts();
		$this->assertTrue( have_posts() );
		the_post();
		$this->assertSame( $post->ID, get_the_ID() );
		wp_reset_postdata();
	}

	public function test_nothing_is_shown_to_someone_who_could_not_save_all_of_it(): void {
		$site = $this->site();
		wp_set_current_user( self::$editor_user_id );

		$this->assertFalse(
			Content::show(
				new \WP(),
				[
					'post_id' => $site['page']->ID,
					'items'   => $site['items'],
				]
			)
		);
		$this->assertFalse(
			Content::show(
				new \WP(),
				[
					'post_id' => $site['page']->ID,
					'tagline' => 'x',
				]
			)
		);
		wp_set_current_user( 0 );
		$this->assertFalse( Content::show( new \WP(), [ 'post_id' => $site['page']->ID ] ) );
	}
}
