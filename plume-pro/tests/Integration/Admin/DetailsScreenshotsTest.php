<?php
/**
 * Integration tests for the pictures in Plume Pro's details window.
 *
 * @package Plume\Pro\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Admin;

use Plume\Pro\Admin\DetailsScreenshots;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Covers what the window's content holds after the plugins_api filter.
 *
 * @since NEXT_VERSION
 */
class DetailsScreenshotsTest extends IntegrationTestCase {

	/**
	 * The plugin information the Freemius SDK would hand on, run through the filters.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, string> $sections The window's sections.
	 * @param string                $slug     The plugin asked about.
	 * @return object
	 */
	private function details( array $sections, string $slug = 'plume-pro' ): object {
		return apply_filters(
			'plugins_api',
			(object) [ 'sections' => $sections ],
			'plugin_information',
			(object) [ 'slug' => $slug ]
		);
	}

	/**
	 * The pictures sit in their own tab after the Description.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_plume_pro_gets_a_screenshots_tab_after_the_description(): void {
		$details = $this->details(
			[
				'description' => 'About',
				'faq'         => 'Questions',
			]
		);

		$this->assertSame( [ 'description', 'screenshots', 'faq' ], array_keys( $details->sections ) );
		$this->assertStringContainsString( 'plume-pro/assets/img/screenshots/calendar.webp', $details->sections['screenshots'] );
	}

	/**
	 * A site with no newer release gets only a description from the SDK, and still sees the pictures.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_tab_is_added_when_there_is_only_a_description(): void {
		$details = $this->details( [ 'description' => 'Upgrade Plume Pro to latest.' ] );

		$this->assertSame( [ 'description', 'screenshots' ], array_keys( $details->sections ) );
	}

	/**
	 * Captions from a readme come without pictures, so they are replaced.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_captions_without_pictures_are_replaced(): void {
		$details = $this->details(
			[
				'screenshots' => '<ol><li>Caption only</li></ol>',
				'description' => 'About',
			]
		);

		$this->assertSame( [ 'description', 'screenshots' ], array_keys( $details->sections ) );
		$this->assertStringNotContainsString( 'Caption only', $details->sections['screenshots'] );
	}

	/**
	 * When there is no description section, screenshots are appended at the end.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_screenshots_are_appended_when_there_is_no_description(): void {
		$details = $this->details(
			[
				'faq'       => 'Questions',
				'changelog' => 'Changes',
			]
		);

		$this->assertSame( [ 'faq', 'changelog', 'screenshots' ], array_keys( $details->sections ) );
	}

	/**
	 * Other plugins' windows are left alone.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_other_plugins_are_left_alone(): void {
		$this->assertSame( [ 'description' => 'About' ], $this->details( [ 'description' => 'About' ], 'akismet' )->sections );
		$this->assertFalse( DetailsScreenshots::add( false, 'plugin_information', (object) [ 'slug' => 'plume-pro' ] ) );
		$other = (object) [ 'sections' => [] ];
		$this->assertSame( $other, DetailsScreenshots::add( $other, 'query_plugins', (object) [ 'slug' => 'plume-pro' ] ) );
	}

	/**
	 * Every listed picture ships with the plugin.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_every_listed_picture_exists(): void {
		foreach ( array_keys( DetailsScreenshots::pictures() ) as $file ) {
			$this->assertFileExists( PLUME_PRO_DIR . DetailsScreenshots::DIR . $file );
		}
	}
}
