<?php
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
	 * @return array<string, array{string[], string[], string[]}> Active plugins, keys read, keys written.
	 */
	public static function sites(): array {
		$yoast = '_yoast_wpseo_title';
		$math  = 'rank_math_title';
		$own   = '_plume_seo_title';
		return [
			'no SEO plugin'          => [ [], [ $own ], [ $yoast, $math, $own ] ],
			'Yoast SEO'              => [ [ 'yoast' ], [ $yoast ], [ $yoast, $math, $own ] ],
			'All in One SEO'         => [ [ 'aioseo' ], [ '_aioseo_title' ], [ $yoast, $math, '_aioseo_title', $own ] ],
			'SEOPress'               => [ [ 'seopress' ], [ '_seopress_titles_title' ], [ $yoast, $math, '_seopress_titles_title', $own ] ],
			'The SEO Framework'      => [ [ 'seo-framework' ], [ '_genesis_title' ], [ $yoast, $math, '_genesis_title', $own ] ],
			'one Plume cannot write' => [ [ 'other' ], [ $yoast, $math ], [ $yoast, $math, $own ] ],
		];
	}

	/**
	 * @dataProvider sites
	 * @param string[] $active  Active plugins.
	 * @param string[] $read    Keys read.
	 * @param string[] $written Keys written.
	 */
	public function test_a_title_is_read_and_written_where_the_site_looks( array $active, array $read, array $written ): void {
		$this->site_runs( ...$active );

		$this->assertSame( $read, SeoPlugins::read_keys( 'meta_title' ) );
		$this->assertSame( $written, SeoPlugins::write_keys( 'meta_title' ) );
		$this->assertSame( [], array_diff( $written, SeoPlugins::all_keys() ) );
	}
}
