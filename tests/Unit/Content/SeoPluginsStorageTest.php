<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Plume\Content\SeoPlugins;
use PHPUnit\Framework\TestCase;

/**
 * SEO plugins that keep their details somewhere of their own, stood in by fakes, in a
 * process of their own so that the fakes do not outlive the test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SeoPluginsStorageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function site_runs( string ...$plugins ): void {
		\Patchwork\redefine( 'Plume\Content\SeoPlugins::active', static fn() => $plugins );
	}

	public function test_active_is_empty_without_known_seo_plugins(): void {
		$this->assertSame( [], SeoPlugins::active() );
	}

	public function test_jetpack_counts_only_while_its_seo_tools_print(): void {
		class_alias( get_class( new class() {} ), 'Jetpack_SEO' );

		$this->assertSame( [ 'jetpack' ], SeoPlugins::active() );
	}

	public function test_a_plugin_jetpack_stands_down_for_stops_plume_printing_its_own_tags(): void {
		Filters\expectApplied( 'jetpack_seo_conflicting_plugin' )->andReturn( 'SEOKEY' );

		$this->assertSame( [ SeoPlugins::OTHER ], SeoPlugins::active() );
	}

	public function test_squirrly_does_not_count_without_its_seo_metas(): void {
		$options = new class() {
			public static int $metas = 0;

			public static function getOption( string $name ): int {
				return 'sq_auto_metas' === $name ? self::$metas : 0;
			}
		};
		class_alias( get_class( $options ), 'SQ_Classes_Helpers_Tools' );
		define( 'SQ_VERSION', '14.2.20' );

		$this->assertSame( [], SeoPlugins::active() );
	}

	public function test_squirrly_counts_only_with_its_seo_metas_on(): void {
		$options = new class() {
			public static int $metas = 1;

			public static function getOption( string $name ): int {
				return 'sq_auto_metas' === $name ? self::$metas : 0;
			}
		};
		class_alias( get_class( $options ), 'SQ_Classes_Helpers_Tools' );
		define( 'SQ_VERSION', '14.2.20' );

		$this->assertSame( [ 'squirrly' ], SeoPlugins::active() );
	}

	public function test_permission_is_asked_for_every_place_a_save_reaches(): void {
		$this->site_runs( 'slim-seo', 'squirrly' );

		$this->assertContains( 'slim_seo', SeoPlugins::guarded_keys( 'meta_title' ) );
		$this->assertContains( '_sq_title', SeoPlugins::guarded_keys( 'meta_title' ) );
	}

	public function test_a_slim_seo_save_keeps_the_other_details_of_the_post(): void {
		$this->site_runs( 'slim-seo' );
		$stored = [
			'title'     => 'Old title',
			'canonical' => 'https://example.org/',
		];
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'get_post_meta' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $post_id, string $key, array $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		SeoPlugins::save_to_slim_seo( 12, [ 'og_description' => 'New description' ] );

		$this->assertSame(
			[
				'title'       => 'Old title',
				'canonical'   => 'https://example.org/',
				'description' => 'New description',
			],
			$stored
		);
		$this->assertSame( 'New description', SeoPlugins::value( 12, 'og_description' ) );
		$this->assertSame( 'Old title', SeoPlugins::value( 12, 'meta_title' ) );
	}

	public function test_squirrly_saves_through_its_own_service_and_a_refusal_is_reported(): void {
		$this->site_runs( 'squirrly' );
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => 'refused' === $thing );
		$service = new class() {
			/** @var mixed */
			public $result = [];
			public array $calls = [];

			/**
			 * @param array<string,int>    $target Which record.
			 * @param array<string,string> $fields What to change.
			 * @return mixed
			 */
			public function saveSeo( array $target, array $fields ) {
				$this->calls[] = [ $target, $fields ];
				return $this->result;
			}
		};
		$this->squirrly_offers( $service );

		$this->assertSame( [], SeoPlugins::save_to_squirrly( 12, [ 'meta_title' => 'New title' ] ) );
		$this->assertSame( [ [ [ 'post_id' => 12 ], [ 'title' => 'New title' ] ] ], $service->calls );

		$service->result = 'refused';
		$this->assertSame( [ 'meta_title' ], SeoPlugins::save_to_squirrly( 12, [ 'meta_title' => 'New title' ] ) );
	}

	public function test_a_squirrly_record_is_read_as_plain_text_and_beats_the_post_meta(): void {
		$this->site_runs( 'squirrly' );
		$db = $this->squirrly_record(
			[
				'title'       => 'Cakes &amp; bread &quot;daily&quot;',
				'description' => '',
			]
		);
		Functions\when( 'get_post_type' )->justReturn( 'page' );
		Functions\when( 'get_post_meta' )->justReturn( 'From the post meta' );

		$this->assertSame( 'Cakes & bread "daily"', SeoPlugins::value( 12, 'meta_title' ) );
		$this->assertSame( md5( '12' ), $db->hash );
		$this->assertSame( 'From the post meta', SeoPlugins::value( 12, 'og_description' ) );
	}

	public function test_a_custom_post_type_record_is_found_by_type_and_id(): void {
		$this->site_runs( 'squirrly' );
		$db = $this->squirrly_record( [ 'title' => 'A recipe' ] );
		Functions\when( 'get_post_type' )->justReturn( 'recipe' );

		$this->assertSame( 'A recipe', SeoPlugins::value( 12, 'meta_title' ) );
		$this->assertSame( md5( 'recipe12' ), $db->hash );
	}

	public function test_without_its_service_a_save_the_record_still_overrides_is_reported(): void {
		$this->site_runs( 'squirrly' );
		$this->squirrly_record( [ 'title' => 'Typed in Squirrly' ] );
		Functions\when( 'get_post_type' )->justReturn( 'page' );
		Functions\when( 'get_post_meta' )->justReturn( 'New description' );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'wp_slash' )->returnArg();

		$this->assertSame(
			[ 'meta_title' ],
			SeoPlugins::save_to_squirrly(
				12,
				[
					'meta_title'     => 'New title',
					'og_description' => 'New description',
				]
			)
		);
	}

	public function test_has_value_sql_with_slim_seo_uses_like_patterns_and_args_match_placeholders(): void {
		$this->site_runs( 'slim-seo' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		$this->fake_wpdb();

		[ $sql, $args ] = SeoPlugins::has_value_sql( 'meta_title' );

		$this->assertStringContainsString( 'LIKE', $sql );
		$this->assertContains( 'slim_seo', $args );
		$this->assertSame( $this->placeholder_count( $sql ), count( $args ) );
	}

	public function test_has_value_sql_with_squirrly_uses_qss_table_and_args_match_placeholders(): void {
		$this->site_runs( 'squirrly' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		$this->fake_wpdb();

		[ $sql, $args ] = SeoPlugins::has_value_sql( 'meta_title' );

		$this->assertStringContainsString( 'MD5( p.ID )', $sql );
		$this->assertNotEmpty( array_filter( $args, static fn( $a ) => is_string( $a ) && str_contains( $a, 'qss' ) ) );
		$this->assertSame( $this->placeholder_count( $sql ), count( $args ) );
	}

	public function test_has_value_sql_with_slim_seo_and_squirrly_includes_both_branches(): void {
		$this->site_runs( 'slim-seo', 'squirrly' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		$this->fake_wpdb();

		[ $sql, $args ] = SeoPlugins::has_value_sql( 'meta_title' );

		$this->assertStringContainsString( 'LIKE', $sql );
		$this->assertStringContainsString( 'MD5( p.ID )', $sql );
		$this->assertSame( $this->placeholder_count( $sql ), count( $args ) );
	}

	public function test_has_value_sql_with_standard_plugin_uses_only_meta_exists_branch(): void {
		$this->site_runs( 'smartcrawl' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		$this->fake_wpdb();

		[ $sql, $args ] = SeoPlugins::has_value_sql( 'meta_title' );

		$this->assertStringContainsString( 'meta_key IN', $sql );
		$this->assertStringNotContainsString( 'LIKE', $sql );
		$this->assertStringNotContainsString( 'MD5', $sql );
		$this->assertSame( $this->placeholder_count( $sql ), count( $args ) );
	}

	private function squirrly_offers( object $service ): void {
		$controller = new class() {
			public static object $service;

			public static function getClass( string $name ): object {
				return self::$service;
			}
		};
		$controller::$service = $service;
		class_alias( get_class( $controller ), 'SQ_Classes_ObjController' );
	}

	private function fake_wpdb(): void {
		$db           = new \stdClass();
		$db->postmeta = 'wp_postmeta';
		$db->prefix   = 'wp_';
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	private function placeholder_count( string $sql ): int {
		return substr_count( $sql, '%s' ) + substr_count( $sql, '%i' ) + substr_count( $sql, '%d' );
	}

	/**
	 * @param array<string,string> $record What Squirrly's table holds for the post.
	 */
	private function squirrly_record( array $record ): object {
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'is_serialized' )->justReturn( true );

		$db = new class() {
			public string $prefix = 'wp_';
			public string $stored = '';
			public string $hash   = '';

			public function prepare( string $sql, ...$args ): string {
				$this->hash = (string) end( $args );
				return $sql;
			}

			public function get_var( string $sql ): string {
				return $this->stored;
			}
		};
		$db->stored      = serialize( $record ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		return $db;
	}
}
