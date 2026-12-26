<?php
/**
 * The wordpress.org live preview fills its site through the plugin's own page making.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * No behaviour test reaches the blueprint, so this runs its PHP against the plugin as it is now.
 */
class PreviewBlueprintTest extends IntegrationTestCase {

	public function test_the_preview_site_gets_three_published_pages(): void {
		$blueprint = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/wp-org-assets/blueprints/blueprint.json' ), true );
		$steps     = array_column( $blueprint['steps'], null, 'step' );

		// The preview loads WordPress itself. The test run already has.
		$code = str_replace( "require '/wordpress/wp-load.php';", '', $steps['runPHP']['code'] );
		$this->assertStringNotContainsString( 'wp-load.php', $code );
		$file = get_temp_dir() . 'plume-preview-seed.php';
		file_put_contents( $file, $code );
		require $file;
		unlink( $file );

		$front = get_post( (int) get_option( 'page_on_front' ) );
		$this->assertSame( 'Home', $front->post_title );
		$this->assertSame( 'publish', $front->post_status );
		foreach ( [ 'About', 'Visit' ] as $title ) {
			$found = get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'publish',
					'title'       => $title,
				]
			);
			$this->assertCount( 1, $found, $title . ' was not made' );
		}
	}

	protected function tearDown(): void {
		parent::tearDown();
		remove_added_uploads();
	}
}
