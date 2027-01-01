<?php
/**
 * Integration tests for reading a readme as plugin details tabs.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Pro\Admin\ReadmeSections;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Covers the HTML made from a readme.
 *
 * @since NEXT_VERSION
 */
class ReadmeSectionsTest extends IntegrationTestCase {

	/**
	 * Headings, lists and links become HTML, raw HTML is escaped and other sections stay out.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_readme_becomes_the_three_tabs(): void {
		$path = wp_tempnam( 'readme.txt' );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture.
			$path,
			"=== Name ===\n\nIntro\n\n== Description ==\n\nText <script>alert(1)</script>\n\n= Why =\n\n* **One**: [a link](https://example.com)\n* [bad](javascript:alert(1))\n\n== Frequently Asked Questions ==\n\n= Why? =\n\nBecause.\n\n== Bundled software ==\n\nA library.\n\n== Changelog ==\n\n= 1.0.0 =\n\n* New\n\n== External services ==\n\nA service.\n"
		);

		$sections = ReadmeSections::from_file( $path );
		wp_delete_file( $path );

		$this->assertSame( [ 'description', 'faq', 'changelog' ], array_keys( $sections ) );
		$this->assertStringContainsString( '<h4>Why</h4>', $sections['description'] );
		$this->assertStringContainsString( '<li><strong>One</strong>: <a href="https://example.com">a link</a></li>', $sections['description'] );
		$this->assertStringNotContainsString( '<script>', $sections['description'] );
		$this->assertStringNotContainsString( 'javascript:', $sections['description'] );
		$this->assertStringContainsString( 'A service.', $sections['faq'] );
		$this->assertStringNotContainsString( 'A library.', implode( '', $sections ) );
		$this->assertStringContainsString( '<h4>1.0.0</h4>', $sections['changelog'] );
	}

	/**
	 * A missing file leaves the window as it was.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_missing_file_gives_nothing(): void {
		$this->assertSame( [], ReadmeSections::from_file( PLUME_PRO_DIR . 'no-such-readme.txt' ) );
	}
}
