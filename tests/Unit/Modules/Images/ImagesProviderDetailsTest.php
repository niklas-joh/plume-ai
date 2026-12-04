<?php
/**
 * Tests for `ImagesModule::image_provider_details()` key-gate logic.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Images\ImagesModule;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use PHPUnit\Framework\TestCase;

/**
 * image_provider_details() is private static, so these go through reflection.
 *
 * Reaching for reflection is worth it here because the method's return value is what
 * stands between a site and the "add an API key" error. The WordPress AI Client needs
 * no key of Plume's, so getting this wrong would block the one route that is supposed
 * to work without one, and the failure would read as a missing key rather than as a
 * routing bug.
 *
 * @since NEXT_VERSION
 */
class ImagesProviderDetailsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// No keys stored in the database. Environment keys are set per test.
		Functions\when( 'get_option' )->justReturn( [] );
		putenv( 'GEMINI_API_KEY' );
	}

	protected function tearDown(): void {
		putenv( 'GEMINI_API_KEY' );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Call the private static method under test, with the real settings class.
	 *
	 * The real ProviderSettings is used on purpose, so these tests keep following
	 * has_key() if it changes rather than asserting against a stand-in.
	 *
	 * @param string $slug Provider slug to describe.
	 * @return array{slug: string, label: string, hasKey: bool}
	 */
	private function call_image_provider_details( string $slug ): array {
		$settings = new ProviderSettings();

		$method = new \ReflectionMethod( ImagesModule::class, 'image_provider_details' );

		return $method->invoke( null, $settings, new ProviderFactory( $settings ), $slug );
	}

	/**
	 * The AI Client passes the gate with no key, and is named properly.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_ai_client_needs_no_plume_key(): void {
		$details = $this->call_image_provider_details( ProviderFactory::AI_CLIENT_SLUG );

		$this->assertTrue( $details['hasKey'], 'The AI Client authenticates through core Connectors.' );
		$this->assertSame( 'WordPress AI', $details['label'] );
		$this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $details['slug'] );
	}

	/**
	 * A native provider with its own key still passes, unchanged.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_native_provider_with_a_key_passes(): void {
		putenv( 'GEMINI_API_KEY=test-key' );

		$details = $this->call_image_provider_details( 'gemini' );

		$this->assertTrue( $details['hasKey'] );
		$this->assertSame( 'Gemini', $details['label'] );
	}

	/**
	 * A native provider without a key still fails, unchanged.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_native_provider_without_a_key_fails(): void {
		$this->assertFalse( $this->call_image_provider_details( 'gemini' )['hasKey'] );
	}

	/**
	 * Ollama can never pass the gate today, which is pre-existing and not fixed here.
	 *
	 * ProviderSettings::ENV_VARS has no 'ollama' entry, so a site with no stored key
	 * for it is told to add an API key it does not need. That is issue #1273. This
	 * test runs the real has_key(), so it pins today's behaviour rather than a
	 * stand-in, and it will fail when #1273 is fixed, which is the point.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_ollama_cannot_pass_the_key_gate_today(): void {
		$this->assertFalse(
			$this->call_image_provider_details( 'ollama' )['hasKey'],
			'Pre-existing: see issue #1273. Change this only with that fix.'
		);
	}
}
