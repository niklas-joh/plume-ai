<?php
/**
 * Integration tests for how a Plume Pro screen's bundle is loaded.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Pro\Admin\ScreenBundle;
use WP_UnitTestCase;

/**
 * The script and style of a screen, with a folder that was never built so the version is known.
 */
class ScreenBundleTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_script( 'plume-bundle-test' );
		wp_deregister_script( 'plume-bundle-test' );
		wp_dequeue_style( 'plume-bundle-test' );
		wp_deregister_style( 'plume-bundle-test' );
		parent::tear_down();
	}

	public function test_a_screen_gets_its_script_style_and_data(): void {
		ScreenBundle::enqueue( 'plume-bundle-test', 'never-built', [ 'screen' => [ 'count' => 3 ] ], [ 'wp-date' ] );

		$script = wp_scripts()->registered['plume-bundle-test'];
		$style  = wp_styles()->registered['plume-bundle-test'];

		$this->assertTrue( wp_script_is( 'plume-bundle-test', 'enqueued' ) );
		$this->assertStringEndsWith( '/assets/build/never-built/index.js', $script->src );
		$this->assertContains( 'wp-date', $script->deps );
		$this->assertSame( PLUME_PRO_VERSION, $script->ver );
		$this->assertSame( 'plume-pro', $script->textdomain );
		$this->assertStringContainsString( 'var plumeData = {"screen":{"count":3}}', (string) wp_scripts()->get_data( 'plume-bundle-test', 'data' ) );
		$this->assertTrue( wp_style_is( 'plume-bundle-test', 'enqueued' ) );
		$this->assertStringEndsWith( '/assets/build/never-built/index.css', $style->src );
		$this->assertSame( [ 'wp-components' ], $style->deps );
		$this->assertSame( 'replace', wp_styles()->get_data( 'plume-bundle-test', 'rtl' ) );
	}

	public function test_a_screen_without_data_prints_none(): void {
		ScreenBundle::enqueue( 'plume-bundle-test', 'never-built' );

		$this->assertEmpty( wp_scripts()->get_data( 'plume-bundle-test', 'data' ) );
	}
}
