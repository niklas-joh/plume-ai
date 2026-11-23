<?php
/**
 * Integration tests for the content gap counts service.
 *
 * Exercises the aggregate SQL, per-user scoping, cache invalidation and parity
 * with SeoModule against a real WordPress database.
 *
 * @package Plume\Tests\Integration\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Content;

use Plume\Content\ContentGaps;
use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Integration tests for Plume\Content\ContentGaps.
 *
 * @since NEXT_VERSION
 */
class ContentGapsTest extends IntegrationTestCase {

	/**
	 * Start every test with an empty cache, a reset request guard and no posts or pages.
	 *
	 * The guard is static and survives across tests in one PHP process, so the
	 * tests must not depend on their order.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		ContentGaps::reset_request_state();
		delete_transient( ContentGaps::TRANSIENT );

		global $wpdb;
		// Inside the per-test transaction, so the default install content comes back afterwards.
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type IN ( 'post', 'page' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Clear the cache and guard so the next call recomputes.
	 *
	 * @return void
	 */
	private function fresh(): void {
		ContentGaps::reset_request_state();
		delete_transient( ContentGaps::TRANSIENT );
	}

	/**
	 * Create a post with meta.
	 *
	 * @param array<string, mixed>  $args Post arguments.
	 * @param array<string, string> $meta Meta key => value.
	 * @return int Post ID.
	 */
	private function make( array $args, array $meta = [] ): int {
		$id = self::factory()->post->create( array_merge( [ 'post_status' => 'publish' ], $args ) );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return $id;
	}

	/**
	 * Create an attachment that set_post_thumbnail() accepts.
	 *
	 * @return int Attachment ID.
	 */
	private function make_image(): int {
		return self::factory()->attachment->create_object(
			'image.jpg',
			0,
			[
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			]
		);
	}

	/**
	 * Seed the definitions fixture.
	 *
	 * @return array<string, int> Label => post ID.
	 */
	private function seed_definitions(): array {
		$thumb = $this->make_image();

		return [
			'E' => $this->make( [ 'post_type' => 'page', 'post_date' => '2026-01-01 10:00:00' ] ),
			'F' => $this->make( [ 'post_date' => '2026-01-02 10:00:00' ], [ '_thumbnail_id' => '0' ] ),
			'A' => $this->make(
				[ 'post_date' => '2026-01-03 10:00:00' ],
				[
					'_yoast_wpseo_title'    => 'Title',
					'_yoast_wpseo_metadesc' => 'Description',
					'_thumbnail_id'         => (string) $thumb,
				]
			),
			'C' => $this->make( [ 'post_date' => '2026-01-04 10:00:00' ], [ '_yoast_wpseo_metadesc' => '0' ] ),
			'B' => $this->make(
				[ 'post_date' => '2026-01-05 10:00:00' ],
				[
					'rank_math_title' => 'Rank Math title',
					'_thumbnail_id'   => (string) $thumb,
				]
			),
			'D' => $this->make(
				[ 'post_date' => '2026-01-06 10:00:00' ],
				[
					'_yoast_wpseo_title'    => '',
					'rank_math_title'       => 'X',
					'rank_math_description' => 'Y',
				]
			),
		];
	}

	/**
	 * Gap definitions: exact counts, union counted once, newest first post.
	 *
	 * @return void
	 */
	public function test_gap_definitions(): void {
		$ids = $this->seed_definitions();

		$result = ContentGaps::get_for_user( self::$editor_user_id );

		$this->assertSame( 'site', $result['scope'] );
		$this->assertSame( 6, $result['total'] );
		// Title missing: C ('0' description only), E (nothing), F (thumbnail '0' only).
		$this->assertSame( [ 'count' => 3, 'first_post_id' => $ids['C'] ], $result['gaps']['seo_title'] );
		// Description missing: B, C ('0' is empty), E, F.
		$this->assertSame( [ 'count' => 4, 'first_post_id' => $ids['B'] ], $result['gaps']['meta_description'] );
		// Union of the two, once per post (3 + 4 would be 7).
		$this->assertSame( [ 'count' => 4, 'first_post_id' => $ids['B'] ], $result['gaps']['seo_fields'] );
		// Thumbnail missing: C, D, E, F ('0' is no thumbnail).
		$this->assertSame( [ 'count' => 4, 'first_post_id' => $ids['D'] ], $result['gaps']['featured_image'] );
	}

	/**
	 * Trash, auto-drafts, revisions, attachments, menu items and other post types are not counted.
	 *
	 * @return void
	 */
	public function test_exclusions(): void {
		register_post_type( 'book', [ 'public' => true ] );

		$counted = $this->make( [] );
		$this->make( [ 'post_status' => 'trash' ] );
		$this->make( [ 'post_status' => 'auto-draft' ] );
		$this->make(
			[
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $counted,
			]
		);
		$this->make_image();
		$this->make( [ 'post_type' => 'nav_menu_item' ] );
		$this->make( [ 'post_type' => 'book' ] );

		$result = ContentGaps::get_for_user( self::$editor_user_id );

		unregister_post_type( 'book' );

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 1, $result['gaps']['seo_fields']['count'] );
		$this->assertSame( $counted, $result['gaps']['seo_fields']['first_post_id'] );
	}

	/**
	 * First post is the newest post_modified_gmt; exact ties go to the higher ID.
	 *
	 * @return void
	 */
	public function test_first_post_ordering(): void {
		global $wpdb;
		$older = $this->make( [] );
		$newer = $this->make( [] );

		foreach ( [ $older, $newer ] as $id ) {
			$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2026-06-01 12:00:00' ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->assertSame( max( $older, $newer ), ContentGaps::get_for_user( self::$editor_user_id )['gaps']['seo_title']['first_post_id'] );

		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => '2026-06-01 12:00:01' ], [ 'ID' => min( $older, $newer ) ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->fresh();
		$this->assertSame( min( $older, $newer ), ContentGaps::get_for_user( self::$editor_user_id )['gaps']['seo_title']['first_post_id'] );
	}

	/**
	 * Editors see everything; authors their own posts; contributors their own drafts and pending posts.
	 *
	 * @return void
	 */
	public function test_scope_by_role(): void {
		$author_a    = self::factory()->user->create( [ 'role' => 'author' ] );
		$author_b    = self::factory()->user->create( [ 'role' => 'author' ] );
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );

		$a_post   = $this->make( [ 'post_author' => $author_a ] );
		$a_draft  = $this->make( [ 'post_author' => $author_a, 'post_status' => 'draft' ] );
		$b_post   = $this->make( [ 'post_author' => $author_b ] );
		$c_draft  = $this->make( [ 'post_author' => $contributor, 'post_status' => 'draft' ] );
		$c_review = $this->make( [ 'post_author' => $contributor, 'post_status' => 'pending' ] );
		$this->make( [ 'post_author' => $contributor ] );
		$this->make( [ 'post_type' => 'page' ] );

		$editor = ContentGaps::get_for_user( self::$editor_user_id );
		$this->assertSame( 'site', $editor['scope'] );
		$this->assertSame( [ 'post', 'page' ], $editor['post_types'] );
		$this->assertSame( 7, $editor['total'] );

		$author = ContentGaps::get_for_user( $author_a );
		$this->assertSame( 'own', $author['scope'] );
		$this->assertSame( [ 'post' ], $author['post_types'] );
		$this->assertSame( 2, $author['total'] );
		$this->assertContains( $author['gaps']['seo_title']['first_post_id'], [ $a_post, $a_draft ] );
		$this->assertNotSame( $b_post, $author['gaps']['seo_title']['first_post_id'] );

		$contrib = ContentGaps::get_for_user( $contributor );
		$this->assertSame( 'own', $contrib['scope'] );
		$this->assertSame( 2, $contrib['total'] );
		$this->assertContains( $contrib['gaps']['seo_title']['first_post_id'], [ $c_draft, $c_review ] );

		add_role(
			'plume_posts_only',
			'Posts only',
			[
				'read'                 => true,
				'edit_posts'           => true,
				'edit_others_posts'    => true,
				'edit_published_posts' => true,
				'edit_private_posts'   => true,
			]
		);
		$posts_only = self::factory()->user->create( [ 'role' => 'plume_posts_only' ] );
		$restricted = ContentGaps::get_for_user( $posts_only );
		remove_role( 'plume_posts_only' );

		$this->assertSame( [ 'post' ], $restricted['post_types'] );
		$this->assertSame( 'site', $restricted['scope'] );
		$this->assertSame( 6, $restricted['total'] );
	}

	/**
	 * Every hooked write path is reflected on the next call; untracked meta keeps the cache.
	 *
	 * @return void
	 */
	public function test_invalidation_end_to_end(): void {
		$editor = self::$editor_user_id;
		$a      = $this->make( [], [ '_yoast_wpseo_title' => 'T', '_yoast_wpseo_metadesc' => 'D' ] );
		$b      = $this->make( [] );
		$c      = $this->make( [] );
		$image  = $this->make_image();

		$before = ContentGaps::get_for_user( $editor );
		$this->assertSame( 2, $before['gaps']['meta_description']['count'] );
		$this->assertSame( 3, $before['gaps']['featured_image']['count'] );

		update_post_meta( $a, '_edit_lock', time() . ':1' );
		update_post_meta( $a, '_edit_last', '1' );
		$this->assertNotFalse( get_transient( ContentGaps::TRANSIENT ), '_edit_lock and _edit_last must not clear the cache.' );

		update_post_meta( $c, '_yoast_wpseo_metadesc', 'Real' );
		$this->assertSame( 1, ContentGaps::get_for_user( $editor )['gaps']['meta_description']['count'] );

		$this->assertNotFalse( set_post_thumbnail( $c, $image ), 'Fixture attachment must be accepted as a thumbnail.' );
		$this->assertSame( 2, ContentGaps::get_for_user( $editor )['gaps']['featured_image']['count'] );
		delete_post_thumbnail( $c );
		$this->assertSame( 3, ContentGaps::get_for_user( $editor )['gaps']['featured_image']['count'] );

		// No trash hooks: save_post covers trash and untrash.
		wp_trash_post( $b );
		$this->assertSame( 2, ContentGaps::get_for_user( $editor )['total'] );
		wp_untrash_post( $b );
		$this->assertSame( 3, ContentGaps::get_for_user( $editor )['total'] );

		set_post_thumbnail( $a, $image );
		$this->assertSame( 2, ContentGaps::get_for_user( $editor )['gaps']['featured_image']['count'] );
		wp_delete_attachment( $image, true );
		$this->assertSame( 3, ContentGaps::get_for_user( $editor )['gaps']['featured_image']['count'] );

		wp_delete_post( $b, true );
		$this->assertSame( 2, ContentGaps::get_for_user( $editor )['total'] );
	}

	/**
	 * An entry exactly TTL old is recomputed even when no hook fired.
	 *
	 * @return void
	 */
	public function test_per_entry_expiry_with_a_real_transient(): void {
		global $wpdb;
		$editor = self::$editor_user_id;
		$id     = $this->make( [] );

		$this->assertSame( 1, ContentGaps::get_for_user( $editor )['gaps']['meta_description']['count'] );

		// Bypasses the meta hooks, like a direct write by another plugin.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->postmeta,
			[
				'post_id'    => $id,
				'meta_key'   => '_yoast_wpseo_metadesc', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => 'Written directly', // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);
		$this->assertSame( 1, ContentGaps::get_for_user( $editor )['gaps']['meta_description']['count'], 'A fresh entry is served from the cache.' );

		$map = get_transient( ContentGaps::TRANSIENT );
		$this->assertIsArray( $map );
		foreach ( $map as $key => $entry ) {
			$map[ $key ]['computed_at'] = time() - ContentGaps::TTL;
		}
		set_transient( ContentGaps::TRANSIENT, $map, ContentGaps::TTL );

		$this->assertSame( 0, ContentGaps::get_for_user( $editor )['gaps']['meta_description']['count'] );
	}

	/**
	 * Exactly one posts/postmeta query on a miss and none on a hit.
	 *
	 * @return void
	 */
	public function test_query_budget(): void {
		global $wpdb;
		$this->seed_definitions();

		$recorded = [];
		$pattern  = '/\b(' . preg_quote( $wpdb->posts, '/' ) . '|' . preg_quote( $wpdb->postmeta, '/' ) . ')\b/';
		$recorder = static function ( $sql ) use ( &$recorded, $pattern ) {
			if ( preg_match( $pattern, (string) $sql ) ) {
				$recorded[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $recorder );

		$total_before = $wpdb->num_queries;
		ContentGaps::get_for_user( self::$editor_user_id );
		$miss_queries = $recorded;
		$miss_total   = $wpdb->num_queries - $total_before;

		$recorded     = [];
		$total_before = $wpdb->num_queries;
		ContentGaps::get_for_user( self::$editor_user_id );
		$hit_queries = $recorded;
		$hit_total   = $wpdb->num_queries - $total_before;

		remove_filter( 'query', $recorder );

		// Informational only: transient I/O hits wp_options without a persistent object cache.
		fwrite( STDERR, sprintf( "\nContentGaps num_queries delta: miss %d, hit %d\n", $miss_total, $hit_total ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->assertCount( 1, $miss_queries, implode( "\n", $miss_queries ) );
		$this->assertCount( 0, $hit_queries, implode( "\n", $hit_queries ) );
	}

	/**
	 * Classification agrees with SeoModule::get_seo_status() for the seeded edge cases.
	 *
	 * Compared in aggregate: the number of posts SeoModule reports as empty must
	 * equal the service's count for the same field.
	 *
	 * @return void
	 */
	public function test_parity_with_seo_module(): void {
		$ids   = $this->seed_definitions();
		$ids[] = $this->make( [], [ 'rank_math_title' => '0.0' ] );
		$ids[] = $this->make( [], [ '_yoast_wpseo_metadesc' => '', 'rank_math_description' => 'RM' ] );

		wp_set_current_user( self::$editor_user_id );

		$empty_titles = 0;
		$empty_descs  = 0;
		foreach ( $ids as $id ) {
			wp_cache_flush();
			$status = SeoModule::get_seo_status(
				[
					'id'      => $id,
					'excerpt' => [ 'raw' => '' ],
				]
			);
			$this->assertNotEmpty( $status, 'get_seo_status() needs a user who can edit the post.' );
			$empty_titles += 'empty' === $status['meta_title']['status'] ? 1 : 0;
			$empty_descs  += 'empty' === $status['og_description']['status'] ? 1 : 0;
		}

		wp_cache_flush();
		$this->fresh();
		$result = ContentGaps::get_for_user( self::$editor_user_id );

		$this->assertSame( count( $ids ), $result['total'] );
		$this->assertSame( $empty_titles, $result['gaps']['seo_title']['count'] );
		$this->assertSame( $empty_descs, $result['gaps']['meta_description']['count'] );
	}
}
