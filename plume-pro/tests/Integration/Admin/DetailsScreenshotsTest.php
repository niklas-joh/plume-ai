<?php
/**
 * Integration tests for Plume Pro's details window.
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
	 * @param string                $name     The plugin name; omit to leave the property unset.
	 * @return object
	 */
	private function details( array $sections, string $slug = 'plume-pro', string $name = '' ): object {
		$plugin = (object) [ 'sections' => $sections ];
		if ( '' !== $name ) {
			$plugin->name = $name;
		}
		return apply_filters(
			'plugins_api',
			$plugin,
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
	 * When the SDK sends only its stand-in description, the installed readme fills the tabs and the pictures tab is added.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_tab_is_added_when_there_is_only_a_description(): void {
		$details = $this->details( [ 'description' => 'Upgrade Plume Pro to latest.' ], 'plume-pro', 'Plume Pro' );

		$this->assertSame( [ 'description', 'screenshots', 'faq', 'changelog' ], array_keys( $details->sections ) );
	}

	/**
	 * The SDK's stand-in line gives way to what the installed readme says.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_up_to_date_site_reads_the_installed_readme(): void {
		$details = apply_filters(
			'plugins_api',
			(object) [
				'name'     => 'Plume Pro',
				'sections' => [ 'description' => 'Upgrade Plume Pro to latest.' ],
			],
			'plugin_information',
			(object) [ 'slug' => 'plume-pro' ]
		);

		$this->assertSame( [ 'description', 'screenshots', 'faq', 'changelog' ], array_keys( $details->sections ) );
		$this->assertStringContainsString( 'Plume Pro is an add-on for Plume AI', $details->sections['description'] );
		$this->assertStringNotContainsString( 'to latest', $details->sections['description'] );
	}

	/**
	 * A newer release's readme, which the SDK passes on, is not replaced by the installed one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_newer_releases_description_is_kept(): void {
		$details = $this->details( [ 'description' => 'What the next release does' ] );

		$this->assertSame( 'What the next release does', $details->sections['description'] );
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
