<?php
/**
 * Tests: the Connectors link under PLUME_FORCE_LOCAL_KEY_STORAGE.
 *
 * @package Plume\Tests\Unit\Modules\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ProviderPrompt;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;

/**
 * A constant cannot be undefined, so this is its own class and every test runs in a
 * separate process. With the constant set, Automatic always resolves to Gemini, so
 * offering it, or a link to set up a provider it would never use, would mislead.
 *
 * @since NEXT_VERSION
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ProviderPromptForceLocalTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( [] );
		define( 'PLUME_FORCE_LOCAL_KEY_STORAGE', true );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_automatic_and_the_link_are_withheld_when_image_keys_are_pinned_local(): void {
		Functions\expect( 'current_user_can' )->never();
		Functions\expect( 'admin_url' )->never();

		$factory = new class( new ProviderSettings() ) extends ProviderFactory {
			public function ai_client_present(): bool {
				return true;
			}
		};

		$this->assertSame(
			[
				'automatic' => false,
				'show'      => false,
				'url'       => '',
			],
			ProviderPrompt::data( $factory )
		);
	}
}
