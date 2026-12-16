<?php
/**
 * Image routing under PLUME_FORCE_LOCAL_KEY_STORAGE.
 *
 * A separate file, run in separate processes, on purpose. A PHP constant cannot be
 * undefined once it is defined, and `phpunit tests/Unit/` runs every unit test in one
 * process, so a define() that leaked out of this file would quietly send 'auto' to
 * Gemini in every test that ran after it, including the AI Client routing cases in
 * ProviderFactoryTest. `@runTestsInSeparateProcesses` gives each test here its own
 * process, the same mechanism StreamingCapabilityTest uses for PLUME_DISABLE_STREAMING.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\ProviderFactory;
use Plume\Settings\ProviderSettings;
use PHPUnit\Framework\TestCase;

/**
 * The constant is read with defined() alone, so its value is irrelevant.
 *
 * @since NEXT_VERSION
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ProviderFactoryForceLocalTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Deliberately false, to pin that defined() and not truthiness is the test:
		// FL1 would fail if the code tested the value, because availability is forced on.
		// A site owner who writes `define( 'PLUME_FORCE_LOCAL_KEY_STORAGE', false )`
		// has still asked for local-only routing, which is how this repository already
		// treats PLUME_PROXY_URL.
		if ( ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) ) {
			define( 'PLUME_FORCE_LOCAL_KEY_STORAGE', false );
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a factory whose AI Client is reported available, over a stored option.
	 *
	 * Availability is forced on so these cases prove the constant wins over it. With
	 * the production `false` they would pass for the wrong reason.
	 *
	 * @param string|bool $image Stored plume_image_provider.
	 */
	private function make_factory( $image ): ProviderFactory {
		Functions\when( 'get_option' )->alias(
			fn( $k, $d = null ) => match ( $k ) {
				'plume_image_provider' => $image,
				'plume_site_tier'      => 'free',
				default                => ( is_array( $d ) ? $d : '' ),
			}
		);
		Functions\when( 'get_transient' )->justReturn(
			[
				'enabled_providers' => [ 'claude' ],
				'models'            => [],
				'default_models'    => [],
			]
		);
		$settings = new class() extends ProviderSettings {
			public function __construct() {}
			public function has_key( string $provider ): bool {
				return false;
			}
			public function has_any_key(): bool {
				return false;
			}
			public function get_api_key( string $provider ): string {
				return '';
			}
		};

		return new class( $settings ) extends ProviderFactory {
			protected function ai_client_available( string $capability ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return true;
			}
		};
	}

	/**
	 * FL1: the constant keeps Automatic on a native provider, beating availability.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_keeps_auto_native_even_when_the_ai_client_is_available(): void {
		$this->assertSame( 'gemini', $this->make_factory( 'auto' )->resolve_image_slug() );
	}

	/**
	 * FL2: a stored native slug is unaffected.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_leaves_a_stored_native_slug_alone(): void {
		$this->assertSame( 'openai', $this->make_factory( 'openai' )->resolve_image_slug() );
	}

	/**
	 * FL3: an unset option still means Gemini.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_leaves_the_unset_default_alone(): void {
		$this->assertSame( 'gemini', $this->make_factory( false )->resolve_image_slug() );
	}

	/**
	 * FL4: the constant does not stop an unrecognised value failing closed.
	 *
	 * This is the case the row exists in its narrowed form for. Worded as "native" and
	 * applied to every stored value, the row would return garbage unchanged **and** stop
	 * it reaching make(), so the sites that asked for the strictest behaviour would be
	 * the only ones where a typo silently generated an image. Narrowing the row to
	 * 'auto' keeps the throw, and this test is what holds that line.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_does_not_make_an_unknown_value_fail_open(): void {
		$factory = $this->make_factory( 'banana' );

		$this->assertSame( 'banana', $factory->resolve_image_slug() );
		$this->expectException( \InvalidArgumentException::class );
		$factory->make_image_provider();
	}

	/**
	 * FL5: reading an image is unaffected, because it is already native.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_does_not_change_the_vision_route(): void {
		$this->assertSame( 'gemini', $this->make_factory( 'auto' )->resolve_vision_slug() );
	}

	/**
	 * FL5: the constant keeps text native too, beating availability.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_keeps_text_native_even_when_the_ai_client_is_available(): void {
		// Built first: make_factory() stubs get_option for the image tests, and the stub below must win.
		$factory = $this->make_factory( false );

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			fn( $k, $d = null ) => match ( $k ) {
				'plume_default_provider' => 'claude',
				'plume_site_tier'        => 'pro_byok',
				'plume_text_route'       => 'auto',
				default                  => ( is_array( $d ) ? $d : '' ),
			}
		);

		$this->assertNotInstanceOf( \Plume\Providers\WordPressAiProvider::class, $factory->make_default() );
	}
}
