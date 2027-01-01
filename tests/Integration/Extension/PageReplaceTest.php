<?php
/**
 * A new version of a page that exists: written over it, and put back.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Extension;

use Plume\Extension\Pages;
use Plume\PageEdit\BeforeCopies;
use Plume\PageMake\ThemePages;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageSource;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolPermissions;

/**
 * On real WordPress. The active theme is one that needs settings on a page.
 *
 * @group integration
 */
class PageReplaceTest extends IntegrationTestCase {

	private const OLD = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Our garden shop</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>We sell seeds and pots. A \\ stays.</p>\n<!-- /wp:paragraph -->";

	private const NOTE = '_plume_page_replaced';

	private const SETTINGS = [ 'site-post-title', 'ast-site-content-layout', 'site-sidebar-layout', '_wp_page_template', PageMaker::META, PageSource::META_KEY ];

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
		$this->use_theme( 'astra' );
	}

	/**
	 * Only the name matters for the settings a page gets.
	 */
	private function use_theme( string $name ): void {
		foreach ( [ 'pre_option_stylesheet', 'pre_option_template' ] as $hook ) {
			remove_all_filters( $hook );
			add_filter( $hook, static fn(): string => $name );
		}
	}

	private function published( array $fields = [] ): int {
		return self::factory()->post->create(
			wp_slash(
				$fields + [
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'Shop',
					'post_content' => self::OLD,
					'post_author'  => self::$editor_user_id,
				]
			)
		);
	}

	/**
	 * What a caller passes to may_replace() and replace().
	 */
	private static function version( int $id, array $with = [] ): array {
		return $with + [
			'sections' => [
				[
					'type'  => 'text',
					'tone'  => 'plain',
					'title' => 'A new look',
					'text'  => 'We sell seeds, pots and more.',
				],
			],
			'links'    => [],
			'design'   => 'clear',
			'to_check' => [],
			'seen'     => md5( get_post( $id )->post_content ),
		];
	}

	/**
	 * Everything a page is, without dates and Plume's kept copies.
	 */
	private static function snapshot( int $id ): array {
		clean_post_cache( $id );
		$post = get_post( $id, ARRAY_A );
		$meta = [];
		foreach ( self::SETTINGS as $key ) {
			$meta[ $key ] = get_metadata_raw( 'post', $id, $key );
		}

		return [
			'row'  => array_intersect_key( $post, array_flip( [ 'post_title', 'post_name', 'post_content', 'post_status', 'post_author', 'post_parent', 'menu_order', 'post_excerpt', 'comment_status', 'post_date' ] ) ),
			'meta' => $meta,
			'note' => get_post_meta( $id, self::NOTE, true ),
		];
	}

	private function replaced( int $id ): array {
		$page = self::version( $id );
		$may  = Pages::may_replace( $id, $page );
		$this->assertArrayNotHasKey( 'code', $may, $may['message'] ?? '' );
		$done = Pages::replace( $id, $page, $may['before'] );
		$this->assertArrayNotHasKey( 'code', $done, $done['message'] ?? '' );

		return [ $page, $may, $done ];
	}

	public function test_a_page_without_header_and_footer_can_be_replaced_and_stays_so(): void {
		switch_theme( 'twentytwentyfive' );
		$id = $this->published();
		update_post_meta( $id, '_wp_page_template', ThemePages::BARE_TEMPLATE );

		$this->replaced( $id );

		$this->assertSame( ThemePages::BARE_TEMPLATE, get_post_meta( $id, '_wp_page_template', true ) );
		$this->assertStringContainsString( '<h1', get_post( $id )->post_content );
	}

	/**
	 * Blocksy and Lightning keep every choice for a page in one setting.
	 */
	public function test_the_owners_other_choices_in_a_themes_one_setting_are_kept(): void {
		$this->use_theme( 'blocksy' );
		$id     = $this->published();
		$theirs = [
			'has_hero_section'       => 'enabled',
			'has_transparent_header' => 'yes',
			'disable_footer'         => 'yes',
		];
		update_post_meta( $id, 'blocksy_post_meta_options', $theirs );

		$page = self::version( $id );
		$this->assertTrue( Pages::show( new \WP(), $page + [ 'post_id' => $id ] ) );
		$framed = get_post_meta( $id, 'blocksy_post_meta_options', true );
		remove_all_filters( 'get_post_metadata' );
		remove_all_filters( 'posts_pre_query' );
		wp_suspend_cache_addition( false );
		clean_post_cache( $id );

		[ , $may ] = $this->replaced( $id );
		$now       = get_post_meta( $id, 'blocksy_post_meta_options', true );

		$this->assertSame( 'yes', $now['has_transparent_header'] );
		$this->assertSame( 'yes', $now['disable_footer'] );
		$this->assertSame( 'disabled', $now['has_hero_section'], 'What the new look needs is set.' );
		$this->assertSame( $now, $framed, 'The page is shown with what it will be given.' );

		$this->assertArrayNotHasKey( 'code', Pages::put_back( $id, $may['before'] ) );
		$this->assertSame( $theirs, get_post_meta( $id, 'blocksy_post_meta_options', true ) );
	}

	// ── may_replace() ─────────────────────────────────────────────────────────

	public function test_asking_whether_a_page_may_be_replaced_saves_nothing(): void {
		$id     = $this->published();
		$before = self::snapshot( $id );
		$may    = Pages::may_replace( $id, self::version( $id ) );

		$this->assertSame( $before, self::snapshot( $id ) );
		$this->assertSame( [], BeforeCopies::all( $id ) );
		$this->assertSame( self::OLD, $may['before']['content'] );
		$this->assertSame( self::SETTINGS, array_values( array_intersect( self::SETTINGS, array_keys( $may['before']['settings'] ) ) ) );
		$this->assertNull( $may['before']['settings']['site-post-title'] );
		$this->assertNotSame( md5( self::OLD ), $may['hash'] );
	}

	/**
	 * Every reason a page cannot get a new version, whatever is asked: a setup and the code.
	 */
	public static function refusals(): array {
		$meta = static fn( string $key, mixed $value ): \Closure => static function ( int $id ) use ( $key, $value ): void {
			update_post_meta( $id, $key, $value );
		};
		$row  = static fn( array $fields ): \Closure => static function ( int $id ) use ( $fields ): void {
			wp_update_post( [ 'ID' => $id ] + $fields );
		};

		return [
			'a visitor'            => [ static fn() => wp_set_current_user( 0 ), 'not_allowed' ],
			'an author'            => [ static fn() => wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) ), 'not_allowed' ],
			'may not publish'      => [
				static function (): void {
					wp_get_current_user()->add_cap( 'publish_pages', false );
				},
				'not_allowed',
			],
			'changes switched off' => [ static fn() => update_option( 'plume_enable_write_tools', '0' ), 'writes_off' ],
			'never publish'        => [ static fn() => ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER ), 'writes_off' ],
			'never change'         => [ static fn() => ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_NEVER ), 'writes_off' ],
			'a draft'              => [ $row( [ 'post_status' => 'draft' ] ), 'not_published' ],
			'a password'           => [ $row( [ 'post_password' => 'x' ] ), 'not_public' ],
			'the posts page'       => [
				static function ( int $id ): void {
					update_option( 'show_on_front', 'page' );
					update_option( 'page_for_posts', $id );
				},
				'in_use',
			],
			'a page builder'       => [ $meta( '_elementor_edit_mode', 'builder' ), 'page_builder' ],
			'its own template'     => [ $meta( '_wp_page_template', 'templates/landing.php' ), 'template' ],
			'would be altered'     => [
				static function (): void {
					add_filter( 'content_save_pre', static fn( string $content ): string => $content . 'x' );
				},
				'would_alter',
			],
		];
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_a_page_that_may_not_be_replaced_is_refused_by_every_way_in( \Closure $setup, string $code ): void {
		$id    = $this->published();
		$page  = self::version( $id );
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $preempt ) use ( &$calls ) {
				++$calls;
				return new \WP_Error( 'http_request_failed', 'No.' );
			}
		);
		$setup( $id );
		clean_post_cache( $id );
		$before = self::snapshot( $id );

		$this->assertSame( $code, Pages::may_replace( $id, $page )['code'] );
		$this->assertSame( $code, Pages::replace( $id, $page, [] )['code'] );
		$this->assertSame( $code, Pages::page_state( $id )['code'] );
		$this->assertSame( $code, Pages::write( [ 'post_id' => $id ] )['code'] );
		$this->assertSame( $before, self::snapshot( $id ) );
		$this->assertSame( 0, $calls, 'Refused before any request.' );
	}

	public function test_a_template_plume_sets_itself_is_no_template_of_the_page(): void {
		$this->use_theme( 'storefront' );
		$id = $this->published();
		update_post_meta( $id, '_wp_page_template', 'template-fullwidth.php' );

		$this->assertArrayNotHasKey( 'code', Pages::page_state( $id ) );
		$this->assertArrayNotHasKey( 'code', Pages::may_replace( $id, self::version( $id ) ) );
	}

	public function test_somebody_at_work_on_the_page_stops_it(): void {
		$id    = $this->published();
		$page  = self::version( $id );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		update_post_meta( $id, '_edit_lock', time() . ':' . $other );
		$this->assertSame( 'locked', Pages::may_replace( $id, $page )['code'] );
		$this->assertSame( 'locked', Pages::write( [ 'post_id' => $id ] )['code'] );
		delete_post_meta( $id, '_edit_lock' );

		_wp_put_post_revision(
			[
				'ID'           => $id,
				'post_type'    => 'page',
				'post_content' => 'Half written.',
				'post_title'   => 'Shop',
			],
			true
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2000-01-01 00:00:00' ], [ 'ID' => $id ] );
		clean_post_cache( $id );
		$this->assertSame( 'unsaved', Pages::may_replace( $id, $page )['code'] );
		$this->assertSame( 'unsaved', Pages::write( [ 'post_id' => $id ] )['code'] );
	}

	public function test_a_page_changed_since_it_was_read_or_with_a_gap_is_refused(): void {
		$id  = $this->published();
		$old = self::version( $id, [ 'seen' => md5( 'Something else' ) ] );
		$this->assertSame( 'changed', Pages::may_replace( $id, $old )['code'] );
		$this->assertSame( 'changed', Pages::write( [ 'post_id' => $id, 'seen' => md5( 'x' ) ] )['code'] );

		$gap = self::version( $id );
		$gap['sections'][0]['text'] = 'Ring [phone number].';
		$this->assertSame( 'gaps', Pages::may_replace( $id, $gap )['code'] );
		$this->assertSame( self::OLD, get_post( $id )->post_content );
	}

	// ── replace() and put_back() ──────────────────────────────────────────────

	public function test_replacing_changes_the_content_and_settings_and_nothing_else(): void {
		$id = $this->published( [ 'menu_order' => 3, 'post_excerpt' => 'Short.' ] );
		update_post_meta( $id, '_yoast_wpseo_title', 'Kept' );
		$was = self::snapshot( $id );

		[ , $may, $done ] = $this->replaced( $id );
		$now              = self::snapshot( $id );

		$this->assertStringContainsString( 'A new look', $now['row']['post_content'] );
		$this->assertSame( $may['hash'], $done['hash'] );
		$this->assertSame( md5( $now['row']['post_content'] ), $done['hash'] );
		$this->assertSame( get_permalink( $id ), $done['url'] );
		$this->assertSame( array_diff_key( $was['row'], [ 'post_content' => 1 ] ), array_diff_key( $now['row'], [ 'post_content' => 1 ] ) );
		$this->assertSame( 'Kept', get_post_meta( $id, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'disabled', get_post_meta( $id, 'site-post-title', true ) );
		$this->assertSame( $done['hash'], get_post_meta( $id, PageMaker::META, true )['built'] );
		$this->assertNotNull( PageSource::of( $id ) );
		$this->assertTrue( Pages::page_state( $id )['as_built'] );
		$this->assertSame( self::OLD, BeforeCopies::all( $id )[0]['before'], 'The content itself, never a pointer.' );
	}

	public function test_putting_back_returns_the_page_and_may_be_done_twice(): void {
		$id  = $this->published();
		$was = self::snapshot( $id );

		[ , $may ] = $this->replaced( $id );
		$done      = Pages::put_back( $id, $may['before'] );

		$this->assertSame( md5( self::OLD ), $done['hash'] );
		$this->assertSame( $was, self::snapshot( $id ) );
		$this->assertSame( $done, Pages::put_back( $id, $may['before'] ) );
		$this->assertSame( $was, self::snapshot( $id ) );
	}

	public function test_a_setting_the_theme_only_answers_by_default_stays_unstored(): void {
		register_post_meta(
			'page',
			'site-post-title',
			[
				'single'  => true,
				'type'    => 'string',
				'default' => 'from-the-theme',
			]
		);
		$id = $this->published();
		$this->assertSame( 'from-the-theme', get_post_meta( $id, 'site-post-title', true ) );

		[ , $may ] = $this->replaced( $id );
		Pages::put_back( $id, $may['before'] );
		unregister_post_meta( 'page', 'site-post-title' );

		$this->assertNull( get_metadata_raw( 'post', $id, 'site-post-title' ) );
	}

	/**
	 * Stop, as a request that dies does, right after the given write to a page.
	 *
	 * @return \Closure Takes the hooks off again.
	 */
	private static function stop_after( int $id, int $write ): \Closure {
		$count = 0;
		$hit   = static function ( int $post_id ) use ( $id, $write, &$count ): void {
			if ( $post_id === $id && ++$count === $write ) {
				throw new \Error( 'stopped' );
			}
		};
		$meta  = static function ( $meta_id, $post_id ) use ( $hit ): void {
			$hit( (int) $post_id );
		};
		$hooks = [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ];
		foreach ( $hooks as $hook ) {
			add_action( $hook, $meta, PHP_INT_MIN, 2 );
		}
		add_action( 'post_updated', $hit, PHP_INT_MIN, 1 );

		return static function () use ( $hooks, $meta, $hit ): void {
			foreach ( $hooks as $hook ) {
				remove_action( $hook, $meta, PHP_INT_MIN );
			}
			remove_action( 'post_updated', $hit, PHP_INT_MIN );
		};
	}

	private static function stopped( callable $call ): bool {
		try {
			$call();
		} catch ( \Error $e ) {
			if ( 'stopped' !== $e->getMessage() ) {
				throw $e;
			}
			return true;
		}

		return false;
	}

	public function test_a_stop_after_any_write_of_replacing_can_be_finished_or_put_back(): void {
		$write = 0;
		do {
			++$write;
			foreach ( [ 'again', 'back' ] as $then ) {
				$id   = $this->published();
				$was  = self::snapshot( $id );
				$page = self::version( $id );
				$may  = Pages::may_replace( $id, $page );
				$off  = self::stop_after( $id, $write );
				$cut  = self::stopped( static fn() => Pages::replace( $id, $page, $may['before'] ) );
				$off();
				clean_post_cache( $id );

				if ( 'again' === $then ) {
					$done = Pages::replace( $id, $page, $may['before'] );
					$this->assertSame( $may['hash'], $done['hash'] ?? $done, "Write {$write}" );
					$this->assertSame( 'disabled', get_post_meta( $id, 'site-post-title', true ), "Write {$write}" );
					$this->assertSame( $may['hash'], get_post_meta( $id, PageMaker::META, true )['built'], "Write {$write}" );
					$this->assertNotNull( PageSource::of( $id ), "Write {$write}" );
					$this->assertSame( [ self::OLD ], array_column( BeforeCopies::all( $id ), 'before' ), "Write {$write}" );
				}
				$back = Pages::put_back( $id, $may['before'] );
				$this->assertArrayNotHasKey( 'code', $back, "Write {$write}, {$then}" );
				$this->assertSame( $was, self::snapshot( $id ), "Write {$write}, {$then}" );
			}
		} while ( $cut );

		$this->assertGreaterThan( 8, $write, 'Copy, note, content and every setting are writes.' );
	}

	public function test_a_stop_after_any_write_of_putting_back_can_be_finished_or_published_again(): void {
		$write = 0;
		do {
			++$write;
			foreach ( [ 'again', 'publish' ] as $then ) {
				$id               = $this->published();
				$was              = self::snapshot( $id );
				[ $page, $may ]   = $this->replaced( $id );
				$off              = self::stop_after( $id, $write );
				$cut              = self::stopped( static fn() => Pages::put_back( $id, $may['before'] ) );
				$off();
				clean_post_cache( $id );

				if ( 'publish' === $then ) {
					$done = Pages::replace( $id, $page, $may['before'] );
					$this->assertSame( $may['hash'], $done['hash'] ?? $done, "Write {$write}" );
					$this->assertSame( 'disabled', get_post_meta( $id, 'site-post-title', true ), "Write {$write}" );
					$this->assertNotNull( PageSource::of( $id ), "Write {$write}" );
				}
				$back = Pages::put_back( $id, $may['before'] );
				$this->assertArrayNotHasKey( 'code', $back, "Write {$write}, {$then}" );
				$this->assertSame( $was, self::snapshot( $id ), "Write {$write}, {$then}" );
			}
		} while ( $cut );

		$this->assertGreaterThan( 7, $write );
	}

	public function test_a_page_changed_by_hand_is_left_and_its_old_content_kept_as_the_newest_copy(): void {
		$id        = $this->published();
		[ , $may ] = $this->replaced( $id );
		foreach ( range( 1, BeforeCopies::KEEP + 1 ) as $n ) {
			BeforeCopies::add( $id, "Later {$n}", true );
			BeforeCopies::prune( $id );
		}
		wp_update_post(
			[
				'ID'           => $id,
				'post_content' => 'Mine now.',
			]
		);
		$mine = self::snapshot( $id );

		$this->assertSame( 'edited', Pages::put_back( $id, $may['before'] )['code'] );
		$this->assertSame( 'edited', Pages::put_back( $id, $may['before'] )['code'] );
		$this->assertSame( $mine, self::snapshot( $id ) );
		$copies = array_column( BeforeCopies::all( $id ), 'before' );
		$this->assertSame( self::OLD, end( $copies ) );
		$this->assertCount( BeforeCopies::KEEP, $copies );
		$this->assertSame( 1, count( array_keys( $copies, self::OLD, true ) ) );
	}

	public function test_a_setting_changed_by_hand_counts_as_edited(): void {
		foreach ( [ 'site-post-title', '_wp_page_template' ] as $key ) {
			$id        = $this->published();
			[ , $may ] = $this->replaced( $id );
			update_post_meta( $id, $key, 'changed' );
			$now = self::snapshot( $id );

			$this->assertSame( 'edited', Pages::put_back( $id, $may['before'] )['code'], $key );
			$this->assertSame( $now, self::snapshot( $id ), $key );
		}
	}

	public function test_a_design_tried_and_not_saved_does_not_stop_putting_back(): void {
		$id        = $this->published();
		$was       = self::snapshot( $id );
		[ , $may ] = $this->replaced( $id );
		// The design and page change calls note these, though the page may never be saved.
		update_post_meta( $id, PageMaker::META, [ 'look' => 'mosaic' ] );
		update_post_meta( $id, PageSource::META_KEY, [ 'sections' => [] ] );

		$this->assertArrayNotHasKey( 'code', Pages::put_back( $id, $may['before'] ) );
		$this->assertSame( $was, self::snapshot( $id ) );
	}

	public function test_replacing_again_leaves_a_theme_setting_changed_by_hand(): void {
		$id            = $this->published();
		[ $page, $may ] = $this->replaced( $id );
		update_post_meta( $id, 'site-sidebar-layout', 'left-sidebar' );
		$now = self::snapshot( $id );

		$this->assertSame( 'changed', Pages::replace( $id, $page, $may['before'] )['code'] );
		$this->assertSame( $now, self::snapshot( $id ) );
	}

	/**
	 * Change a page's row as another request does, behind this one's cache.
	 */
	private static function saved_elsewhere( int $id, string $content ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_content' => $content ], [ 'ID' => $id ] );
	}

	public function test_what_somebody_saved_or_locked_since_the_page_was_read_is_seen(): void {
		global $wpdb;
		$id   = $this->published();
		$page = self::version( $id );
		$may  = Pages::may_replace( $id, $page );
		self::saved_elsewhere( $id, 'Theirs.' );
		$this->assertSame( 'changed', Pages::replace( $id, $page, $may['before'] )['code'] );
		clean_post_cache( $id );
		$this->assertSame( 'Theirs.', get_post( $id )->post_content );

		$id            = $this->published();
		[ $page, $may ] = $this->replaced( $id );
		get_post( $id );
		self::saved_elsewhere( $id, 'Theirs.' );
		$this->assertSame( 'edited', Pages::put_back( $id, $may['before'] )['code'] );
		clean_post_cache( $id );
		$this->assertSame( 'Theirs.', get_post( $id )->post_content );

		$id    = $this->published();
		$page  = self::version( $id );
		$may   = Pages::may_replace( $id, $page );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		$wpdb->insert(
			$wpdb->postmeta,
			[
				'post_id'    => $id,
				'meta_key'   => '_edit_lock',
				'meta_value' => time() . ':' . $other,
			]
		);
		$this->assertSame( 'locked', Pages::replace( $id, $page, $may['before'] )['code'] );
		$this->assertSame( 'locked', Pages::put_back( $id, $may['before'] )['code'] );
	}

	public function test_brackets_that_stand_on_the_page_are_no_gap_unless_plume_wrote_them(): void {
		$old  = '<!-- wp:paragraph --><p>From 45 pounds [incl. VAT]. Ring [phone number].</p><!-- /wp:paragraph -->';
		$id   = $this->published( [ 'post_content' => $old ] );
		$page = self::version( $id, [ 'to_check' => [ [ 'label' => 'incl. VAT', 'text' => '[incl. VAT]' ] ] ] );

		$page['sections'][0]['text'] = 'From 45 pounds [incl. VAT].';
		$this->assertArrayNotHasKey( 'code', Pages::may_replace( $id, $page ) );

		foreach ( [ 'Ring [phone number].', 'Open [opening hours].' ] as $text ) {
			$page['sections'][0]['text'] = $text;
			$this->assertSame( 'gaps', Pages::may_replace( $id, $page )['code'], $text );
		}
	}

	public function test_only_what_replace_found_can_be_put_back(): void {
		$id        = $this->published();
		[ , $may ] = $this->replaced( $id );
		$now       = self::snapshot( $id );

		foreach ( [
			[ 'content' => 'Anything.' ] + $may['before'],
			[ 'settings' => [ '_thumbnail_id' => 5 ] + $may['before']['settings'] ] + $may['before'],
		] as $other ) {
			$this->assertSame( 'changed', Pages::put_back( $id, $other )['code'] );
			$this->assertSame( 'changed', Pages::replace( $id, self::version( $id, [ 'seen' => md5( self::OLD ) ] ), $other )['code'] );
		}
		$this->assertSame( $now, self::snapshot( $id ) );
		$this->assertSame( 'edited', Pages::put_back( $this->published( [ 'post_content' => 'Another.' ] ), $may['before'] )['code'] );
	}

	public function test_putting_back_works_after_a_theme_change_and_where_publishing_is_off(): void {
		$id        = $this->published();
		$was       = self::snapshot( $id );
		[ , $may ] = $this->replaced( $id );
		$this->use_theme( 'kadence' );
		update_option( 'plume_enable_write_tools', '0' );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );

		$this->assertArrayNotHasKey( 'code', Pages::put_back( $id, $may['before'] ) );
		$this->assertSame( $was, self::snapshot( $id ) );
	}

	public function test_a_page_made_a_draft_or_binned_is_put_back_and_stays_so(): void {
		foreach ( [ 'draft', 'trash' ] as $status ) {
			$id        = $this->published();
			[ , $may ] = $this->replaced( $id );
			'trash' === $status ? wp_trash_post( $id ) : wp_update_post(
				[
					'ID'          => $id,
					'post_status' => 'draft',
				]
			);

			$this->assertArrayNotHasKey( 'code', Pages::put_back( $id, $may['before'] ), $status );
			$this->assertSame( self::OLD, get_post( $id )->post_content, $status );
			$this->assertSame( $status, get_post_status( $id ), $status );
		}
	}

	public function test_putting_back_keeps_the_persons_own_rights_and_waits_for_others(): void {
		$id        = $this->published();
		[ , $may ] = $this->replaced( $id );
		$now       = self::snapshot( $id );

		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		update_post_meta( $id, '_edit_lock', time() . ':' . $other );
		$this->assertSame( 'locked', Pages::put_back( $id, $may['before'] )['code'] );
		delete_post_meta( $id, '_edit_lock' );

		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		$this->assertSame( 'page_builder', Pages::put_back( $id, $may['before'] )['code'] );
		delete_post_meta( $id, '_elementor_edit_mode' );

		foreach ( [ 0, self::factory()->user->create( [ 'role' => 'author' ] ) ] as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( 'not_allowed', Pages::put_back( $id, $may['before'] )['code'] );
		}
		wp_set_current_user( self::$editor_user_id );
		wp_get_current_user()->add_cap( 'publish_pages', false );
		$this->assertSame( 'not_allowed', Pages::put_back( $id, $may['before'] )['code'] );
		wp_get_current_user()->remove_cap( 'publish_pages' );

		$alter = static fn( string $content ): string => $content . 'x';
		add_filter( 'content_save_pre', $alter );
		$this->assertSame( 'would_alter', Pages::put_back( $id, $may['before'] )['code'] );
		remove_filter( 'content_save_pre', $alter );
		$this->assertSame( $now, self::snapshot( $id ) );
	}

	public function test_a_setting_that_will_not_save_puts_everything_back(): void {
		$id    = $this->published();
		$was   = self::snapshot( $id );
		$page  = self::version( $id );
		$may   = Pages::may_replace( $id, $page );
		$block = static fn( $check, int $post_id, string $key ) => PageSource::META_KEY === $key ? false : $check;
		add_filter( 'update_post_metadata', $block, 10, 3 );
		add_filter( 'add_post_metadata', $block, 10, 3 );

		$this->assertSame( 'would_alter', Pages::replace( $id, $page, $may['before'] )['code'] );
		$this->assertSame( $was, self::snapshot( $id ) );
	}

	public function test_content_altered_on_the_way_in_puts_everything_back(): void {
		$id    = $this->published();
		$was   = self::snapshot( $id );
		$page  = self::version( $id );
		$may   = Pages::may_replace( $id, $page );
		$spoil = static function ( array $data ): array {
			if ( str_contains( $data['post_content'], 'A new look' ) ) {
				$data['post_content'] .= 'x';
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $spoil );

		$this->assertSame( 'would_alter', Pages::replace( $id, $page, $may['before'] )['code'] );
		$this->assertSame( $was, self::snapshot( $id ) );
	}
}
