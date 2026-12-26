<?php
/**
 * Image routing under PLUME_FORCE_LOCAL_KEY_STORAGE.
 *
 * A separate file, run in separate processes, on purpose. A PHP constant cannot be
 * undefined once it is defined, and `phpunit tests/Unit/` runs every unit test in one
 * process, so a define() that leaked out of this file would quietly keep pictures off every
 * connection in every test that ran after it, including the AI Client routing cases in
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
	 * Build a factory with text and every connection reported ready, over a stored option.
	 *
	 * Readiness is forced on so these cases prove the constant wins over it. With the
	 * production answers they would pass for the wrong reason.
	 *
	 * @param string|bool $image Stored plume_image_provider.
	 * @param string[]    $keys  Providers the site has its own key for.
	 */
	private function make_factory( $image, array $keys = [] ): ProviderFactory {
		Functions\when( 'get_option' )->alias(
			fn( $k, $d = null ) => match ( $k ) {
				'plume_image_provider' => $image,
				'plume_site_tier'      => 'free',
				default                => ( is_array( $d ) ? $d : '' ),
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		$settings = new class( $keys ) extends ProviderSettings {
			public function __construct( private array $keys ) {}
			public function has_key( string $provider ): bool {
				return in_array( $provider, $this->keys, true );
			}
			public function has_any_key(): bool {
				return [] !== $this->keys;
			}
			public function get_api_key( string $provider ): string {
				return $this->has_key( $provider ) ? 'key' : '';
			}
		};

		return new class( $settings ) extends ProviderFactory {
			protected function ai_client_available( string $capability ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return true;
			}
			protected function image_connector_ready( string $connector_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return true;
			}
			protected function probe_connector_image( string $connector_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
				return true;
			}
		};
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function company_choices(): array {
		return [
			'gemini' => [ 'gemini', 'gemini' ],
			'openai' => [ 'openai', 'openai' ],
		];
	}

	/** @return array<string, array{0: string}> */
	public static function former_automatic_values(): array {
		return [
			'former auto'  => [ 'auto' ],
			'former wp_ai' => [ 'wp_ai' ],
		];
	}

	/**
	 * With connections off, only a Gemini key can stand for what used to be automatic.
	 *
	 * @dataProvider former_automatic_values
	 * @param string $stored Stored value.
	 */
	public function test_force_local_reads_a_former_automatic_choice_from_the_own_key_only( string $stored ): void {
		$this->assertSame( '', $this->make_factory( $stored )->resolve_image_slug() );
		$this->assertSame( 'gemini', $this->make_factory( $stored, [ 'gemini' ] )->resolve_image_slug() );
	}

	/**
	 * A choice of company never reaches its connection in WordPress, with or without an own key.
	 *
	 * @dataProvider company_choices
	 * @param string $stored   Stored value.
	 * @param string $expected Native provider it must stay on.
	 */
	public function test_force_local_never_falls_back_to_a_connection( string $stored, string $expected ): void {
		$this->assertSame( $expected, $this->make_factory( $stored )->resolve_image_slug() );
		$this->assertSame( $expected, $this->make_factory( $stored, [ $expected ] )->resolve_image_slug() );
	}

	public function test_force_local_leaves_nothing_chosen_without_a_choice(): void {
		$this->assertSame( '', $this->make_factory( false )->resolve_image_slug() );
	}

	public function test_force_local_refuses_an_ai_reached_only_through_wordpress(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		$factory = $this->make_factory( 'wp:openrouter', [ 'gemini' ] );

		$this->assertFalse( $factory->image_ready() );
		$this->assertFalse( $factory->image_set_up() );
		$this->expectException( \Plume\Providers\ProviderException::class );
		$factory->make_image_provider();
	}

	/**
	 * The constant does not stop an unrecognised value failing closed: it reaches make() and
	 * throws, so a typo never makes a picture.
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
	 * FL5: the constant keeps text off the AI Client too, even on the connected route.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_force_local_keeps_text_off_the_ai_client_on_the_connected_route(): void {
		// Built first: make_factory() stubs get_option for the image tests, and the stub below must win.
		$factory = $this->make_factory( false );

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			fn( $k, $d = null ) => match ( $k ) {
				'plume_default_provider' => 'claude',
				'plume_site_tier'        => 'pro_byok',
				'plume_connection'       => 'connected',
				default                  => ( is_array( $d ) ? $d : '' ),
			}
		);
		Functions\when( 'delete_option' )->justReturn( true );

		$this->expectException( \Plume\Providers\ProviderException::class );
		$factory->make_default();
	}
}
