<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\PageHeader;

/**
 * Markup contract of the PHP page header (twin of src/shared/PageHeader.jsx).
 *
 * The logo paths and gradient stops are compared with the React source by
 * tests/js/designParity.test.js; this suite covers the rendered structure.
 */
class PageHeaderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->alias(
			fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Render the header and return its markup.
	 *
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @return string
	 */
	private function render( string $title, string $description = '' ): string {
		ob_start();
		PageHeader::render( $title, $description );
		return (string) ob_get_clean();
	}

	public function test_prints_exactly_one_h1_with_the_escaped_title(): void {
		$output = $this->render( 'Plan <b>& Usage</b>' );

		$this->assertSame( 1, substr_count( $output, '<h1' ) );
		$this->assertStringContainsString(
			'<h1 class="plume-page-header__title">Plan &lt;b&gt;&amp; Usage&lt;/b&gt;</h1>',
			$output
		);
	}

	public function test_brand_sits_outside_the_h1(): void {
		$output = $this->render( 'Upgrade' );

		$this->assertStringContainsString( '<span class="plume-page-header__brand">Plume</span>', $output );
		$this->assertLessThan(
			strpos( $output, '<h1' ),
			strpos( $output, 'plume-page-header__brand' )
		);
		$this->assertDoesNotMatchRegularExpression( '#<h1[^>]*>[^<]*Plume[^<]*</h1>#', $output );
	}

	public function test_logo_is_decorative(): void {
		$output = $this->render( 'Upgrade' );

		$this->assertStringContainsString( '<header class="plume-page-header">', $output );
		$this->assertStringContainsString( '<svg class="plume-logo"', $output );
		$this->assertStringContainsString( 'aria-hidden="true"', $output );
		$this->assertStringContainsString( 'focusable="false"', $output );
		$this->assertStringContainsString( PageHeader::BODY_PATH, $output );
		$this->assertStringContainsString( PageHeader::FACET_PATH, $output );
	}

	public function test_description_is_printed_only_when_given(): void {
		$without = $this->render( 'Upgrade' );
		$with    = $this->render( 'Upgrade', 'Your plan & credits.' );

		$this->assertStringNotContainsString( 'plume-page-header__description', $without );
		$this->assertStringContainsString(
			'<p class="plume-page-header__description">Your plan &amp; credits.</p>',
			$with
		);
	}

	public function test_two_headers_never_share_gradient_ids(): void {
		$first  = $this->render( 'One' );
		$second = $this->render( 'Two' );

		preg_match_all( '/id="([^"]+)"/', $first, $first_ids );
		preg_match_all( '/id="([^"]+)"/', $second, $second_ids );

		$this->assertCount( 2, $first_ids[1] );
		$this->assertCount( 2, $second_ids[1] );
		$this->assertSame( [], array_intersect( $first_ids[1], $second_ids[1] ) );

		// Every fill="url(#…)" points at a gradient of the same header.
		preg_match_all( '/fill="url\(#([^)]+)\)"/', $first, $refs );
		$this->assertSame( $first_ids[1], $refs[1] );
	}
}
