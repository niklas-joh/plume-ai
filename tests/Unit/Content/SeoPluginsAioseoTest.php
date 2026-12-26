<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Content\SeoPlugins;
use PHPUnit\Framework\TestCase;

/**
 * All in One SEO stood in by a fake, in a process of its own so it does not outlive the test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SeoPluginsAioseoTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_its_own_capability_decides_who_may_change_seo_details(): void {
		$access = new class() {
			public bool $allow = false;

			public function hasCapability( string $capability ): bool {
				return $this->allow && 'aioseo_page_general_settings' === $capability;
			}
		};
		Functions\when( 'aioseo' )->justReturn( (object) [ 'access' => $access ] );

		$this->assertFalse( SeoPlugins::aioseo_allows() );
		$access->allow = true;
		$this->assertTrue( SeoPlugins::aioseo_allows() );
	}

	public function test_nothing_is_refused_without_it_or_its_capability_check(): void {
		$this->assertTrue( SeoPlugins::aioseo_allows() );

		Functions\when( 'aioseo' )->justReturn( (object) [ 'access' => new \stdClass() ] );

		$this->assertTrue( SeoPlugins::aioseo_allows() );
	}

	public function test_only_the_fields_given_change_in_its_record(): void {
		$record = new class() {
			public static object $record;
			public int $post_id        = 0;
			public string $title       = 'Old title';
			public string $description = 'Old description';
			public string $canonical   = 'https://example.org/';
			public int $saves          = 0;

			public static function getPost( int $post_id ): object {
				return self::$record;
			}

			public function save(): void {
				++$this->saves;
			}
		};
		$record::$record = $record;
		class_alias( get_class( $record ), 'AIOSEO\\Plugin\\Common\\Models\\Post' );

		SeoPlugins::save_to_aioseo( 12, [] );
		$this->assertSame( 0, $record->saves );

		SeoPlugins::save_to_aioseo( 12, [ 'meta_title' => 'New title' ] );
		$this->assertSame(
			[ 12, 'New title', 'Old description', 'https://example.org/', 1 ],
			[ $record->post_id, $record->title, $record->description, $record->canonical, $record->saves ]
		);
	}
}
