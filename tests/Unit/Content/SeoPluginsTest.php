<?php
/**
 * Tests for SeoPlugins.
 *
 * @package Plume\Tests\Unit
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Plume\Content\SeoPlugins;
use PHPUnit\Framework\TestCase;

class SeoPluginsTest extends TestCase {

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

	/**
	 * @return array<string, array{string[], string[], string[], string[], string[]}> Active plugins, title keys read, title keys written, description keys read, description keys written.
	 */
	public static function sites(): array {
		$yoast      = '_yoast_wpseo_title';
		$math       = 'rank_math_title';
		$own        = '_plume_seo_title';
		$yoast_desc = '_yoast_wpseo_metadesc';
		$math_desc  = 'rank_math_description';
		$own_desc   = '_plume_seo_description';
		return [
			'no SEO plugin'          => [
				[],
				[ $own ],
				[ $yoast, $math, $own ],
				[ $own_desc ],
				[ $yoast_desc, $math_desc, $own_desc ],
			],
			'Yoast SEO'              => [
				[ 'yoast' ],
				[ $yoast ],
				[ $yoast, $math, $own ],
				[ $yoast_desc ],
				[ $yoast_desc, $math_desc, $own_desc ],
			],
			'All in One SEO'         => [
				[ 'aioseo' ],
				[ '_aioseo_title' ],
				[ $yoast, $math, '_aioseo_title', $own ],
				[ '_aioseo_description' ],
				[ $yoast_desc, $math_desc, '_aioseo_description', $own_desc ],
			],
			'SEOPress'               => [
				[ 'seopress' ],
				[ '_seopress_titles_title' ],
				[ $yoast, $math, '_seopress_titles_title', $own ],
				[ '_seopress_titles_desc' ],
				[ $yoast_desc, $math_desc, '_seopress_titles_desc', $own_desc ],
			],
			'The SEO Framework'      => [
				[ 'seo-framework' ],
				[ '_genesis_title' ],
				[ $yoast, $math, '_genesis_title', $own ],
				[ '_genesis_description' ],
				[ $yoast_desc, $math_desc, '_genesis_description', $own_desc ],
			],
			'one Plume cannot write' => [
				[ 'other' ],
				[ $yoast, $math ],
				[ $yoast, $math, $own ],
				[ $yoast_desc, $math_desc ],
				[ $yoast_desc, $math_desc, $own_desc ],
			],
		];
	}

	/**
	 * @dataProvider sites
	 * @param string[] $active     Active plugins.
	 * @param string[] $read       Title keys read.
	 * @param string[] $written    Title keys written.
	 * @param string[] $read_desc  Description keys read.
	 * @param string[] $write_desc Description keys written.
	 */
	public function test_a_title_is_read_and_written_where_the_site_looks( array $active, array $read, array $written, array $read_desc, array $write_desc ): void {
		$this->site_runs( ...$active );

		$this->assertSame( $read, SeoPlugins::read_keys( 'meta_title' ) );
		$this->assertSame( $written, SeoPlugins::write_keys( 'meta_title' ) );
		$this->assertSame( [], array_diff( $written, SeoPlugins::all_keys() ) );
		$this->assertSame( $read_desc, SeoPlugins::read_keys( 'og_description' ) );
		$this->assertSame( $write_desc, SeoPlugins::write_keys( 'og_description' ) );
		$this->assertSame( [], array_diff( $write_desc, SeoPlugins::all_keys() ) );
	}

	public function test_aioseo_allows_when_function_not_defined(): void {
		$this->assertTrue( SeoPlugins::aioseo_allows() );
	}

	public function test_aioseo_allows_when_access_lacks_capability_method(): void {
		$plugin         = new \stdClass();
		$plugin->access = new \stdClass();
		Monkey\Functions\when( 'aioseo' )->justReturn( $plugin );

		$this->assertTrue( SeoPlugins::aioseo_allows() );
	}

	public function test_aioseo_allows_delegates_to_has_capability(): void {
		$access = new class {
			public function hasCapability( string $cap ): bool {
				return 'aioseo_page_general_settings' === $cap;
			}
		};
		$plugin         = new \stdClass();
		$plugin->access = $access;
		Monkey\Functions\when( 'aioseo' )->justReturn( $plugin );

		$this->assertTrue( SeoPlugins::aioseo_allows() );
	}

	public function test_save_to_aioseo_returns_early_without_aioseo_version(): void {
		// AIOSEO_VERSION is not defined in unit tests; the method returns before calling the model.
		SeoPlugins::save_to_aioseo( 1, [ 'meta_title' => 'T' ] );
		$this->addToAssertionCount( 1 );
	}
}
