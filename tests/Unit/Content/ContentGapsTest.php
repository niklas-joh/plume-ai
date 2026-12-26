<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Content\ContentGaps;
use PHPUnit\Framework\TestCase;

/**
 * Minimal $wpdb double that records prepare() and get_row() calls.
 */
class ContentGapsFakeWpdb {
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $last_error = '';
	public ?array $row        = null;
	public int $prepare_calls = 0;
	public int $get_row_calls = 0;

	public function prepare( string $sql, ...$args ): string {
		++$this->prepare_calls;
		return $sql;
	}

	public function get_row( $query = null, $output = OBJECT ) {
		++$this->get_row_calls;
		return $this->row;
	}
}

class ContentGapsTest extends TestCase {

	private const ALL_CAPS = [
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'edit_private_posts',
		'edit_pages',
		'edit_others_pages',
		'edit_published_pages',
		'edit_private_pages',
	];

	private ContentGapsFakeWpdb $wpdb;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// These tests are about a site running Yoast SEO and Rank Math.
		\Patchwork\redefine( 'Plume\Content\SeoPlugins::active', static fn() => [ 'yoast', 'rank-math' ] );
		ContentGaps::reset_request_state();

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$this->wpdb          = new ContentGapsFakeWpdb();
		$wpdb                = $this->wpdb;

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'post_type_exists' )->alias( fn( $type ) => in_array( $type, [ 'post', 'page' ], true ) );
		Functions\when( 'get_post_type_object' )->alias(
			static function ( string $type ) {
				$plural = 'page' === $type ? 'pages' : 'posts';
				return (object) [
					'cap' => (object) [
						'edit_posts'           => "edit_{$plural}",
						'edit_others_posts'    => "edit_others_{$plural}",
						'edit_published_posts' => "edit_published_{$plural}",
						'edit_private_posts'   => "edit_private_{$plural}",
					],
				];
			}
		);
		$this->grant( self::ALL_CAPS );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		ContentGaps::reset_request_state();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param string[] $caps Capabilities every user has.
	 */
	private function grant( array $caps ): void {
		Functions\when( 'user_can' )->alias( fn( $user, $cap ) => in_array( $cap, $caps, true ) );
	}

	private function key_for( int $user_id ): string {
		return md5( (string) json_encode( [ ContentGaps::build_scope( $user_id ), [ '_yoast_wpseo_title', 'rank_math_title' ] ] ) );
	}

	private function entry( int $computed_at ): array {
		return [
			'scope'       => 'site',
			'post_types'  => [ 'post', 'page' ],
			'total'       => 3,
			'gaps'        => ContentGaps::parse_row( null )['gaps'],
			'computed_at' => $computed_at,
		];
	}

	private function sample_row(): array {
		return [
			'total'                  => '10',
			'seo_title'              => '4',
			'meta_description'       => '3',
			'seo_fields'             => '5',
			'featured_image'         => '0',
			'seo_title_first'        => '2026-11-20 10:00:00' . str_pad( '812', 20, '0', STR_PAD_LEFT ),
			'meta_description_first' => '2026-11-19 10:00:00' . str_pad( '790', 20, '0', STR_PAD_LEFT ),
			'seo_fields_first'       => '2026-11-20 10:00:00' . str_pad( '812', 20, '0', STR_PAD_LEFT ),
			'featured_image_first'   => null,
		];
	}

	/**
	 * Capture the map written by set_transient().
	 *
	 * @param array|false ...$reads Values returned by successive get_transient() calls.
	 */
	private function capture_write( &$written, ...$reads ): void {
		Functions\when( 'get_transient' )->alias(
			static function () use ( &$reads ) {
				return count( $reads ) > 1 ? array_shift( $reads ) : $reads[0];
			}
		);
		Functions\expect( 'set_transient' )
			->once()
			->with( ContentGaps::TRANSIENT, \Mockery::type( 'array' ), ContentGaps::TTL )
			->andReturnUsing(
				static function ( $name, $value ) use ( &$written ) {
					$written = $value;
					return true;
				}
			);
	}

	// ── Scope ────────────────────────────────────────────────────────────────

	public function test_administrator_scope_is_site_wide_and_shared(): void {
		$scope = ContentGaps::build_scope( 1 );

		$this->assertSame( 'site', $scope['scope'] );
		$this->assertSame( [ 'post', 'page' ], $scope['post_types'] );
		$this->assertCount( 2, $scope['clauses'] );
		$this->assertTrue( $scope['clauses'][0]['full'] );
		$this->assertTrue( $scope['clauses'][1]['full'] );
		$this->assertSame( $this->key_for( 1 ), $this->key_for( 2 ) );
	}

	public function test_author_scope_is_own_posts_in_all_statuses(): void {
		$this->grant( [ 'edit_posts', 'edit_published_posts' ] );

		$scope = ContentGaps::build_scope( 7 );

		$this->assertSame( 'own', $scope['scope'] );
		$this->assertSame( [ 'post' ], $scope['post_types'] );
		$this->assertCount( 1, $scope['clauses'] );
		$this->assertFalse( $scope['clauses'][0]['full'] );
		$this->assertSame( 7, $scope['clauses'][0]['author'] );
		$this->assertSame( ContentGaps::STATUSES, $scope['clauses'][0]['own'] );
		$this->assertSame( [], $scope['clauses'][0]['others'] );
		$this->assertNotSame( $this->key_for( 7 ), $this->key_for( 8 ) );
	}

	public function test_contributor_scope_is_own_drafts_pending_and_private(): void {
		$this->grant( [ 'edit_posts' ] );

		$clause = ContentGaps::build_scope( 9 )['clauses'][0];

		$this->assertSame( [ 'draft', 'pending', 'private' ], $clause['own'] );
		$this->assertSame( [], $clause['others'] );
	}

	public function test_editor_without_private_cap_excludes_others_private_posts(): void {
		$this->grant( [ 'edit_posts', 'edit_others_posts', 'edit_published_posts' ] );

		$scope  = ContentGaps::build_scope( 3 );
		$clause = $scope['clauses'][0];

		$this->assertSame( 'own', $scope['scope'] );
		$this->assertSame( ContentGaps::STATUSES, $clause['own'] );
		$this->assertSame( [ 'publish', 'draft', 'pending', 'future' ], $clause['others'] );
	}

	public function test_user_without_edit_pages_only_counts_posts(): void {
		$this->grant( [ 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts' ] );

		$scope = ContentGaps::build_scope( 4 );

		$this->assertSame( [ 'post' ], $scope['post_types'] );
		$this->assertCount( 1, $scope['clauses'] );
		$this->assertSame( 'site', $scope['scope'] );
	}

	public function test_user_who_can_edit_nothing_gets_zeros_without_a_query(): void {
		$this->grant( [] );
		Functions\expect( 'get_transient' )->never();
		Functions\expect( 'set_transient' )->never();

		$result = ContentGaps::get_for_user( 5 );

		$this->assertSame( 0, $this->wpdb->get_row_calls );
		$this->assertSame( 0, $this->wpdb->prepare_calls );
		$this->assertSame( [], $result['post_types'] );
		$this->assertSame( 0, $result['total'] );
		$this->assertSame( ContentGaps::GAP_TYPES, array_keys( $result['gaps'] ) );
	}

	public function test_missing_page_type_is_skipped(): void {
		Functions\when( 'post_type_exists' )->alias( fn( $type ) => 'post' === $type );

		$scope = ContentGaps::build_scope( 1 );

		$this->assertSame( [ 'post' ], $scope['post_types'] );
		$this->assertCount( 1, $scope['clauses'] );
	}

	// ── Query and parse ──────────────────────────────────────────────────────

	public function test_build_query_args_are_in_placeholder_order(): void {
		[ $sql, $args ] = ContentGaps::build_query( ContentGaps::build_scope( 1 ) );

		$this->assertSame( 4, substr_count( $sql, '%i' ) );
		$this->assertSame( 17, substr_count( $sql, '%s' ) );
		$this->assertSame( 0, substr_count( $sql, '%d' ) );
		$this->assertSame( preg_match_all( '/%[isd]/', $sql ), count( $args ) );
		// Keeps MariaDB from merging the derived table and re-running the subqueries.
		$this->assertStringEndsWith( ' LIMIT 18446744073709551615 ) g', $sql );
		$this->assertSame(
			array_merge(
				[ 'wp_postmeta', '_yoast_wpseo_title', 'rank_math_title' ],
				[ 'wp_postmeta', '_yoast_wpseo_metadesc', 'rank_math_description' ],
				[ 'wp_postmeta', '_thumbnail_id', 'wp_posts' ],
				[ 'post' ],
				ContentGaps::STATUSES,
				[ 'page' ],
				ContentGaps::STATUSES
			),
			$args
		);
		foreach ( [ 'publish', '_thumbnail_id', 'rank_math', 'wp_posts', 'wp_postmeta' ] as $literal ) {
			$this->assertStringNotContainsString( $literal, $sql );
		}
	}

	public function test_build_query_restricted_scope_uses_int_placeholders_for_the_author(): void {
		$this->grant( [ 'edit_posts', 'edit_others_posts', 'edit_published_posts' ] );

		[ $sql, $args ] = ContentGaps::build_query( ContentGaps::build_scope( 98765 ) );

		$this->assertStringNotContainsString( '98765', $sql );
		$this->assertSame( 2, substr_count( $sql, '%d' ) );
		$this->assertSame( preg_match_all( '/%[isd]/', $sql ), count( $args ) );
		$this->assertSame(
			array_merge( [ 'post', 98765 ], ContentGaps::STATUSES, [ 98765, 'publish', 'draft', 'pending', 'future' ] ),
			array_slice( $args, 9 )
		);
	}

	public function test_parse_row_casts_counts_and_decodes_first_ids(): void {
		$parsed = ContentGaps::parse_row( $this->sample_row() );

		$this->assertSame( 10, $parsed['total'] );
		$this->assertSame( ContentGaps::GAP_TYPES, array_keys( $parsed['gaps'] ) );
		$this->assertSame( [ 'count' => 5, 'first_post_id' => 812 ], $parsed['gaps']['seo_fields'] );
		$this->assertSame( [ 'count' => 3, 'first_post_id' => 790 ], $parsed['gaps']['meta_description'] );
		$this->assertSame( [ 'count' => 4, 'first_post_id' => 812 ], $parsed['gaps']['seo_title'] );
		$this->assertSame( [ 'count' => 0, 'first_post_id' => null ], $parsed['gaps']['featured_image'] );
	}

	public function test_parse_row_null_gives_all_zeros(): void {
		$parsed = ContentGaps::parse_row( null );

		$this->assertSame( 0, $parsed['total'] );
		$this->assertSame( ContentGaps::GAP_TYPES, array_keys( $parsed['gaps'] ) );
		foreach ( $parsed['gaps'] as $gap ) {
			$this->assertSame( [ 'count' => 0, 'first_post_id' => null ], $gap );
		}
	}

	// ── Cache ────────────────────────────────────────────────────────────────

	public function test_miss_queries_once_and_writes_the_transient(): void {
		$this->wpdb->row = $this->sample_row();
		$written         = null;
		$this->capture_write( $written, false );

		$result = ContentGaps::get_for_user( 1 );

		$this->assertSame( 1, $this->wpdb->prepare_calls );
		$this->assertSame( 1, $this->wpdb->get_row_calls );
		$this->assertSame( 5, $result['gaps']['seo_fields']['count'] );
		$this->assertSame( 'site', $result['scope'] );
		$this->assertSame( [ $this->key_for( 1 ) => $result ], $written );
	}

	public function test_fresh_hit_does_not_query(): void {
		$entry = $this->entry( time() - 10 );
		Functions\when( 'get_transient' )->justReturn( [ $this->key_for( 1 ) => $entry ] );
		Functions\expect( 'set_transient' )->never();

		$this->assertSame( $entry, ContentGaps::get_for_user( 1 ) );
		$this->assertSame( 0, $this->wpdb->get_row_calls );
	}

	public function test_entry_exactly_ttl_old_is_a_miss(): void {
		$key             = $this->key_for( 1 );
		$this->wpdb->row = $this->sample_row();
		$written         = null;
		$this->capture_write( $written, [ $key => $this->entry( time() - ContentGaps::TTL ) ] );

		$result = ContentGaps::get_for_user( 1 );

		$this->assertSame( 1, $this->wpdb->get_row_calls );
		$this->assertSame( [ $key ], array_keys( $written ) );
		$this->assertSame( $result, $written[ $key ] );
		$this->assertGreaterThan( time() - ContentGaps::TTL, $written[ $key ]['computed_at'] );
	}

	public function test_write_prunes_expired_entries(): void {
		$this->wpdb->row = $this->sample_row();
		$written         = null;
		$this->capture_write(
			$written,
			[
				'fresh'    => $this->entry( time() - 30 ),
				'expired1' => $this->entry( time() - ContentGaps::TTL - 1 ),
				'expired2' => $this->entry( time() - ContentGaps::TTL - 100 ),
			]
		);

		ContentGaps::get_for_user( 1 );

		$this->assertSame( [ 'fresh', $this->key_for( 1 ) ], array_keys( $written ) );
	}

	public function test_write_caps_the_map_and_evicts_the_oldest(): void {
		$this->wpdb->row = $this->sample_row();
		$map             = [];
		for ( $i = 0; $i < ContentGaps::MAX_SCOPES; $i++ ) {
			$map[ "scope{$i}" ] = $this->entry( time() - 100 + $i );
		}
		$written = null;
		$this->capture_write( $written, $map );

		ContentGaps::get_for_user( 1 );

		$this->assertCount( ContentGaps::MAX_SCOPES, $written );
		$this->assertArrayNotHasKey( 'scope0', $written );
		$this->assertArrayHasKey( 'scope1', $written );
		$this->assertArrayHasKey( $this->key_for( 1 ), $written );
	}

	public function test_write_merges_an_entry_that_appeared_on_the_re_read(): void {
		$this->wpdb->row = $this->sample_row();
		$written         = null;
		$this->capture_write( $written, false, [ 'other' => $this->entry( time() - 5 ) ] );

		ContentGaps::get_for_user( 1 );

		$this->assertSame( [ 'other', $this->key_for( 1 ) ], array_keys( $written ) );
	}

	public function test_database_error_returns_zeros_and_is_not_cached(): void {
		$this->wpdb->row        = $this->sample_row();
		$this->wpdb->last_error = 'x';
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'set_transient' )->never();

		$result = ContentGaps::get_for_user( 1 );

		$this->assertSame( 0, $result['total'] );
		$this->assertSame( 0, $result['gaps']['seo_fields']['count'] );
		$this->assertNull( $result['gaps']['seo_fields']['first_post_id'] );
	}

	// ── Invalidation ─────────────────────────────────────────────────────────

	private function post( string $type = 'post', string $status = 'publish' ): \WP_Post {
		$post              = new \WP_Post();
		$post->ID          = 11;
		$post->post_type   = $type;
		$post->post_status = $status;
		return $post;
	}

	private function count_deletes(): \ArrayObject {
		$deletes = new \ArrayObject();
		Functions\when( 'delete_transient' )->alias(
			static function ( $name ) use ( $deletes ) {
				$deletes->append( $name );
				return true;
			}
		);
		return $deletes;
	}

	public function test_save_post_invalidates_once_per_request_until_the_next_write(): void {
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		$deletes = $this->count_deletes();

		ContentGaps::on_save_post( 11, $this->post() );
		ContentGaps::on_save_post( 11, $this->post() );
		$this->assertSame( [ ContentGaps::TRANSIENT ], $deletes->getArrayCopy() );

		$this->wpdb->row = $this->sample_row();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		ContentGaps::get_for_user( 1 );

		ContentGaps::on_save_post( 11, $this->post() );
		$this->assertCount( 2, $deletes );
	}

	public function test_save_post_ignores_revisions_autosaves_auto_drafts_and_other_types(): void {
		Functions\expect( 'delete_transient' )->never();

		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'wp_is_post_revision' )->justReturn( 5 );
		ContentGaps::on_save_post( 11, $this->post() );

		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( 5 );
		ContentGaps::on_save_post( 11, $this->post() );

		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		ContentGaps::on_save_post( 11, $this->post( 'post', 'auto-draft' ) );
		ContentGaps::on_save_post( 11, $this->post( 'nav_menu_item' ) );

		$this->addToAssertionCount( 1 );
	}

	public function test_meta_change_invalidates_only_for_tracked_keys(): void {
		$deletes = $this->count_deletes();
		$tracked = [ '_yoast_wpseo_title', 'rank_math_title', '_yoast_wpseo_metadesc', 'rank_math_description', '_thumbnail_id' ];

		foreach ( $tracked as $key ) {
			ContentGaps::reset_request_state();
			ContentGaps::on_meta_change( [ 1 ], 11, $key );
		}
		$this->assertCount( 5, $deletes );

		foreach ( [ '_edit_lock', '_edit_last', '_wp_page_template' ] as $key ) {
			ContentGaps::reset_request_state();
			ContentGaps::on_meta_change( [ 1 ], 11, $key );
		}
		$this->assertCount( 5, $deletes );

		// wp_delete_attachment() deletes _thumbnail_id across all posts with object ID 0.
		ContentGaps::reset_request_state();
		ContentGaps::on_meta_change( [ 1, 2 ], 0, '_thumbnail_id' );
		$this->assertCount( 6, $deletes );
	}

	public function test_deleted_post_invalidates_for_null_but_not_attachments(): void {
		$deletes = $this->count_deletes();

		ContentGaps::on_deleted_post( 11, $this->post( 'attachment' ) );
		$this->assertCount( 0, $deletes );

		ContentGaps::on_deleted_post( 11, null );
		$this->assertCount( 1, $deletes );

		ContentGaps::reset_request_state();
		ContentGaps::on_deleted_post( 11, $this->post( 'page' ) );
		$this->assertCount( 2, $deletes );
	}

	public function test_register_adds_the_invalidation_hooks_and_no_trash_hooks(): void {
		ContentGaps::register();

		$this->assertSame( 10, has_action( 'save_post', [ ContentGaps::class, 'on_save_post' ] ) );
		$this->assertSame( 10, has_action( 'deleted_post', [ ContentGaps::class, 'on_deleted_post' ] ) );
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
			$this->assertSame( 10, has_action( $hook, [ ContentGaps::class, 'on_meta_change' ] ) );
		}
		$this->assertFalse( has_action( 'trashed_post' ) );
		$this->assertFalse( has_action( 'untrashed_post' ) );
	}
}
