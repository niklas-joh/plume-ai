<?php
/**
 * The wordpress.org live preview fills its site through the plugin's own page making.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\Proxy\ProxyClient;
use Plume\Rest\StreamingCapability;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * No behaviour test reaches the blueprint, so this runs its PHP against the plugin as it is now.
 */
class PreviewBlueprintTest extends IntegrationTestCase {

	public function test_the_preview_site_gets_three_published_pages(): void {
		$this->run_blueprint_php( 'runPHP', "require '/wordpress/wp-load.php';" );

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

	public function test_a_message_in_the_preview_is_answered_on_the_site(): void {
		// The preview also moves the service address, which would outlast this test if defined here.
		$this->run_blueprint_php( 'writeFile', "defined( 'PLUME_PROXY_URL' ) || define( 'PLUME_PROXY_URL', 'https://plume-preview.invalid' );" );

		$result = ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'Hello' ] ], 'chat' );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'This is a preview', $result->get_error_message() );
		$this->assertFalse( StreamingCapability::enabled() );
	}

	/**
	 * Run the PHP of one blueprint step, less the line that only makes sense in the preview.
	 *
	 * @param string $step Step name.
	 * @param string $left_out The line to leave out.
	 * @return void
	 */
	private function run_blueprint_php( string $step, string $left_out ): void {
		$blueprint = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/wp-org-assets/blueprints/blueprint.json' ), true );
		$steps     = array_column( $blueprint['steps'], null, 'step' );
		$code      = $steps[ $step ]['code'] ?? $steps[ $step ]['data'];
		$this->assertStringContainsString( $left_out, $code );

		$file = get_temp_dir() . 'plume-preview-' . $step . '.php';
		file_put_contents( $file, str_replace( $left_out, '', $code ) );
		require $file;
		unlink( $file );
	}

	protected function tearDown(): void {
		parent::tearDown();
		$this->remove_added_uploads();
	}
}
