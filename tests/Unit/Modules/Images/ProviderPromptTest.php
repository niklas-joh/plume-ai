<?php
/**
 * Tests: when the Images and Settings screens offer a link to WordPress's Connectors screen.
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
 * `ProviderFactory` is subclassed rather than the global `wp_ai_client_prompt` defined,
 * so nothing here leaks into a later test. `resolve_image_slug()` and
 * `ai_client_present()` are the two inputs, and both are public.
 *
 * @since NEXT_VERSION
 */
class ProviderPromptTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'admin_url' )->alias(
			static fn( string $path = '' ) => 'https://example.test/wp-admin/' . $path
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A factory that answers the two questions the prompt asks, and counts the second.
	 *
	 * @param bool   $present Whether the site has the AI Client.
	 * @param string $slug    Slug the image route resolves to.
	 * @return ProviderFactory
	 */
	private function factory( bool $present, string $slug ): ProviderFactory {
		return new class( new ProviderSettings(), $present, $slug ) extends ProviderFactory {
			public int $resolved = 0;

			public function __construct( ProviderSettings $settings, private readonly bool $present, private readonly string $slug ) {
				parent::__construct( $settings );
			}

			public function ai_client_present(): bool {
				return $this->present;
			}

			public function resolve_image_slug(): string {
				++$this->resolved;
				return $this->slug;
			}
		};
	}

	/**
	 * Without the AI Client (WordPress 6.9) there is nothing to offer, and nothing is asked.
	 */
	public function test_nothing_is_offered_without_the_ai_client(): void {
		Functions\expect( 'current_user_can' )->never();
		$factory = $this->factory( false, 'gemini' );

		$this->assertSame(
			[
				'automatic' => false,
				'show'      => false,
				'url'       => '',
			],
			ProviderPrompt::data( $factory )
		);
		$this->assertSame( 0, $factory->resolved );
	}

	/**
	 * An administrator whose route is not served by a provider gets the Connectors link.
	 */
	public function test_an_administrator_is_offered_the_connectors_screen(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'manage_options' )->andReturn( true );

		$this->assertSame(
			[
				'automatic' => true,
				'show'      => true,
				'url'       => 'https://example.test/wp-admin/options-connectors.php',
			],
			ProviderPrompt::data( $this->factory( true, 'gemini' ) )
		);
	}

	/**
	 * Once a provider serves the route there is nothing left to set up.
	 */
	public function test_nothing_is_shown_when_the_ai_client_already_serves_images(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$data = ProviderPrompt::data( $this->factory( true, ProviderFactory::AI_CLIENT_SLUG ) );

		$this->assertTrue( $data['automatic'] );
		$this->assertFalse( $data['show'] );
		$this->assertSame( '', $data['url'] );
	}

	/**
	 * A person who cannot open the Connectors screen gets no link, and the check that can
	 * cost a provider request is never made for them.
	 */
	public function test_a_person_without_manage_options_gets_no_link_and_no_probe(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$factory = $this->factory( true, 'gemini' );

		$data = ProviderPrompt::data( $factory );

		$this->assertTrue( $data['automatic'] );
		$this->assertFalse( $data['show'] );
		$this->assertSame( '', $data['url'] );
		$this->assertSame( 0, $factory->resolved );
	}
}
