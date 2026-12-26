<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Seo\SeoModule;
use PHPUnit\Framework\TestCase;

class SeoStatusFieldTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// These tests are about a site running Yoast SEO and Rank Math.
		\Patchwork\redefine( 'Plume\Content\SeoPlugins::active', static fn() => [ 'yoast', 'rank-math' ] );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_field' )->justReturn( '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_all_empty_when_no_meta_set(): void {
		$post_id = 42;

		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = SeoModule::get_seo_status( [ 'id' => $post_id, 'excerpt' => [ 'raw' => '' ] ] );

		$this->assertSame( 'empty', $result['meta_title']['status'] );
		$this->assertSame( 'empty', $result['og_description']['status'] );
		$this->assertSame( 'empty', $result['excerpt']['status'] );
		$this->assertSame( 'empty', $result['alt_text']['status'] );
	}

	public function test_yoast_meta_title_detected_as_filled(): void {
		Functions\expect( 'get_post_meta' )
			->with( 42, '_yoast_wpseo_title', true )
			->andReturn( 'My Yoast Title' );
		Functions\expect( 'get_post_meta' )
			->with( 42, '_yoast_wpseo_metadesc', true )
			->andReturn( '' );
		Functions\expect( 'get_post_meta' )
			->with( 42, 'rank_math_description', true )
			->andReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = SeoModule::get_seo_status( [ 'id' => 42, 'excerpt' => [ 'raw' => '' ] ] );

		$this->assertSame( 'filled', $result['meta_title']['status'] );
		$this->assertSame( 'My Yoast Title', $result['meta_title']['value'] );
	}

	public function test_rank_math_title_detected_as_filled_when_yoast_empty(): void {
		Functions\when( 'get_post_meta' )
			->alias( function( $id, $key, $single ) {
				if ( $key === 'rank_math_title' ) return 'My RankMath Title';
				return '';
			} );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = SeoModule::get_seo_status( [ 'id' => 42, 'excerpt' => [ 'raw' => '' ] ] );

		$this->assertSame( 'filled', $result['meta_title']['status'] );
		$this->assertSame( 'My RankMath Title', $result['meta_title']['value'] );
	}

	public function test_excerpt_detected_as_filled(): void {
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		// The list asks for no excerpt, so the callback has to read it from the post itself.
		Functions\when( 'get_post_field' )->alias(
			static fn( $field, $id ) => 'post_excerpt' === $field && 42 === $id ? 'A nice summary.' : ''
		);

		$result = SeoModule::get_seo_status( [ 'id' => 42 ] );

		$this->assertSame( 'filled', $result['excerpt']['status'] );
		$this->assertSame( 'A nice summary.', $result['excerpt']['value'] );
	}

	public function test_alt_text_filled_when_featured_image_has_alt(): void {
		Functions\when( 'get_post_meta' )
			->alias( function( $id, $key, $single ) {
				if ( $key === '_wp_attachment_image_alt' ) return 'A descriptive alt text';
				return '';
			} );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 99 );

		$result = SeoModule::get_seo_status( [ 'id' => 42, 'excerpt' => [ 'raw' => '' ] ] );

		$this->assertSame( 'filled', $result['alt_text']['status'] );
		$this->assertSame( 'A descriptive alt text', $result['alt_text']['value'] );
	}

	public function test_alt_text_brief_is_shown_when_no_featured_image(): void {
		Functions\when( 'get_post_meta' )
			->alias( function( $id, $key, $single ) {
				return '_plume_image_alt_brief' === $key ? 'A lake at dawn' : '';
			} );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = SeoModule::get_seo_status( [ 'id' => 42, 'excerpt' => [ 'raw' => '' ] ] );

		$this->assertSame( 'filled', $result['alt_text']['status'] );
		$this->assertSame( 'A lake at dawn', $result['alt_text']['value'] );
	}

	public function test_alt_text_empty_when_no_featured_image(): void {
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$result = SeoModule::get_seo_status( [ 'id' => 42, 'excerpt' => [ 'raw' => '' ] ] );

		$this->assertSame( 'empty', $result['alt_text']['status'] );
	}

	/**
	 * Regression for #1105: under a persistent object cache, a meta update between
	 * two requests must be reflected straight away, and no plugin-level cache entry
	 * may be written that could serve the stale values.
	 */
	public function test_reflects_meta_changes_under_persistent_object_cache(): void {
		$cache = [];

		Functions\when( 'wp_cache_get' )->alias(
			function ( $key, $group = '' ) use ( &$cache ) {
				return $cache[ $group ][ $key ] ?? false;
			}
		);
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $data, $group = '' ) use ( &$cache ) {
				$cache[ $group ][ $key ] = $data;
				return true;
			}
		);

		$meta = [
			42 => [
				'_yoast_wpseo_title'    => 'Old Title',
				'_yoast_wpseo_metadesc' => 'Old description',
			],
			99 => [
				'_wp_attachment_image_alt' => 'Old alt',
			],
		];

		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key, $single ) use ( &$meta ) {
				return $meta[ $id ][ $key ] ?? '';
			}
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 99 );

		$post_data = [ 'id' => 42, 'excerpt' => [ 'raw' => '' ] ];

		$first = SeoModule::get_seo_status( $post_data );

		$this->assertSame( 'Old Title', $first['meta_title']['value'] );
		$this->assertSame( 'Old description', $first['og_description']['value'] );
		$this->assertSame( 'Old alt', $first['alt_text']['value'] );

		$meta[42]['_yoast_wpseo_title']       = 'New Title';
		$meta[42]['_yoast_wpseo_metadesc']    = 'New description';
		$meta[99]['_wp_attachment_image_alt'] = 'New alt';

		$second = SeoModule::get_seo_status( $post_data );

		$this->assertSame( 'New Title', $second['meta_title']['value'] );
		$this->assertSame( 'New description', $second['og_description']['value'] );
		$this->assertSame( 'New alt', $second['alt_text']['value'] );

		// Guards against regressing to a plugin-side cache: production writes nothing to
		// wp_cache_set, so $cache stays empty and this loop body never runs today. It fails
		// only if a future change starts persisting a stale seo_status_meta_ entry (#1105).
		foreach ( $cache as $group => $entries ) {
			foreach ( array_keys( $entries ) as $key ) {
				$this->assertStringStartsNotWith( 'seo_status_meta_', (string) $key, "Unexpected cache write in group '{$group}'." );
			}
		}
	}
}
