<?php
/**
 * Base class for all real integration tests.
 *
 * Extends IntegrationTestCase so every test has a real WordPress environment,
 * including a live database and functional REST server. Adds skip-if-no-key
 * helpers and tier-configuration shortcuts needed for real API calls.
 *
 * @package Plume\Tests\RealIntegration
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration;

use Plume\Core\Connection;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * @since 1.8.0
 */
abstract class RealIntegrationTestCase extends IntegrationTestCase {

	/**
	 * The cheapest Claude model, for tests whose result does not depend on the model.
	 *
	 * Use it wherever a test only needs "a real reply came back". Keep a production
	 * model only in a test that is about that model.
	 *
	 * @since NEXT_VERSION
	 */
	protected const CHEAP_MODEL = 'claude-haiku-5-5';

	/**
	 * Provider key environment variables hidden for one test, to put back afterwards.
	 *
	 * @var array<string,string>
	 */
	private array $hidden_keys = [];

	/**
	 * Which live tests this run pays for, from the PLUME_LIVE_SET env var.
	 *
	 * `core` (the default, and what a pull request runs) holds the cheap checks. `full`
	 * runs before a release. `measure` adds the measurements, which assert very little
	 * and cost the most.
	 *
	 * @since NEXT_VERSION
	 * @return string One of core, full or measure.
	 */
	protected static function live_set(): string {
		$set = (string) getenv( 'PLUME_LIVE_SET' );
		return in_array( $set, [ 'full', 'measure' ], true ) ? $set : 'core';
	}

	/**
	 * Skip in the core set.
	 *
	 * @since NEXT_VERSION
	 */
	protected static function skip_in_core_set(): void {
		if ( 'core' === self::live_set() ) {
			self::markTestSkipped( 'Runs before a release (PLUME_LIVE_SET=full).' );
		}
	}

	/**
	 * Skip unless measurements were asked for.
	 *
	 * @since NEXT_VERSION
	 */
	protected static function skip_unless_measuring(): void {
		if ( 'measure' !== self::live_set() ) {
			self::markTestSkipped( 'Measurement, run on request (PLUME_LIVE_SET=measure).' );
		}
	}

	/**
	 * Skip if CLAUDE_API_KEY env var is absent.
	 *
	 * Call from setUpBeforeClass() in test classes that need real Anthropic calls.
	 *
	 * @since 1.8.0
	 */
	protected static function skip_without_api_key(): void {
		if ( '' === ( getenv( 'CLAUDE_API_KEY' ) ?: '' ) ) {
			self::markTestSkipped( 'CLAUDE_API_KEY not set — skipping real API tests.' );
		}
	}

	/**
	 * Skip if PLUME_CI_SITE_TOKEN env var is absent.
	 *
	 * @since 1.8.0
	 */
	protected static function skip_without_proxy_token(): void {
		if ( '' === ( getenv( 'PLUME_CI_SITE_TOKEN' ) ?: '' ) ) {
			self::markTestSkipped( 'PLUME_CI_SITE_TOKEN not set — skipping real proxy tests.' );
		}
	}

	/**
	 * Skip if the key that Claude connected in WordPress reads is absent.
	 *
	 * @since NEXT_VERSION
	 */
	protected static function skip_without_connected_key(): void {
		if ( '' === ( getenv( 'ANTHROPIC_API_KEY' ) ?: '' ) ) {
			self::markTestSkipped( 'ANTHROPIC_API_KEY not set, skipping the tests on Claude connected in WordPress.' );
		}
	}

	/**
	 * Put the site on Plume credits, with no key of its own, so writing goes through the Worker.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id WordPress user ID.
	 */
	protected function activate_plume_credits( int $user_id ): void {
		$this->use_no_own_key( $user_id, Connection::MANAGED );

		// With no own key, one-shot text would otherwise go to the provider plugin that the live
		// run loads for the connected tests, not to the Worker.
		update_option( ProviderFactory::TEXT_ROUTE_OPTION, 'native' );
	}

	/**
	 * Put the site on Claude connected in WordPress, with no key of Plume's own.
	 *
	 * The key is the one the provider plugin reads from ANTHROPIC_API_KEY. The test fails
	 * here rather than run on any other route.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id WordPress user ID.
	 */
	protected function activate_connected_claude( int $user_id ): void {
		$this->use_no_own_key( $user_id, Connection::CONNECTED );

		$factory = new ProviderFactory( new ProviderSettings() );
		$this->assertTrue(
			$factory->uses_connected_provider() && $factory->check_connected_provider(),
			'Claude, connected in WordPress, cannot write text here. PLUME_REAL_TASKS_PLUGIN must name the Anthropic provider plugin.'
		);
	}

	/**
	 * Give a post a small featured picture: a red circle on white.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post ID.
	 * @return int Attachment ID.
	 */
	protected function give_post_a_picture( int $post_id ): int {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$canvas = imagecreatetruecolor( 600, 400 );
		imagefill( $canvas, 0, 0, (int) imagecolorallocate( $canvas, 255, 255, 255 ) );
		imagefilledellipse( $canvas, 300, 200, 260, 260, (int) imagecolorallocate( $canvas, 204, 24, 24 ) );
		$file = wp_upload_dir()['path'] . '/live-test-picture.jpg';
		imagejpeg( $canvas, $file, 80 );
		imagedestroy( $canvas );

		$picture_id = self::factory()->attachment->create(
			[
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
				'post_author'    => self::$editor_user_id,
			]
		);
		wp_update_attachment_metadata( $picture_id, wp_generate_attachment_metadata( $picture_id, $file ) );
		set_post_thumbnail( $post_id, $picture_id );

		return $picture_id;
	}

	/**
	 * Take the run's own provider keys out of the site's reach and choose a connection.
	 *
	 * @param int    $user_id    WordPress user ID.
	 * @param string $connection One of the Connection constants.
	 */
	private function use_no_own_key( int $user_id, string $connection ): void {
		$this->activate_free_tier( $user_id );

		// A provider key in the environment counts as the site's own key, which would be used instead.
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY' ] as $name ) {
			$value = getenv( $name );
			if ( false !== $value ) {
				$this->hidden_keys[ $name ] = $value;
				putenv( $name );
			}
		}

		// The environment key was there when WordPress loaded, so the site was noted as writing
		// with it, and would now wait for a choice. Choosing a connection ends that.
		Connection::stop_own_route();
		Connection::set( $connection );
	}

	/**
	 * Put back any key hidden for the test.
	 *
	 * @since NEXT_VERSION
	 */
	public function tearDown(): void {
		foreach ( $this->hidden_keys as $name => $value ) {
			putenv( $name . '=' . $value );
		}
		$this->hidden_keys = [];
		parent::tearDown();
	}

	/**
	 * Configure a user for the free tier (chat only; all other features blocked).
	 *
	 * @since 1.8.0
	 * @param int $user_id WordPress user ID.
	 */
	protected function activate_free_tier( int $user_id ): void {
		$this->set_user_tier( $user_id, 'free' );
	}
}
