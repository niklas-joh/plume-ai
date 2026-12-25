<?php
/**
 * Unit tests for Plume Pro's compatibility check.
 *
 * @package Plume\Pro\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Core\Compat;
use Plume\Pro\Licensing\Freemius;

/**
 * Covers Compat.
 *
 * @since NEXT_VERSION
 */
class CompatTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The free plugin's manifest, from the copy under test.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function free_manifest(): ?array {
		$file = PLUME_PRO_TESTS_FREE_DIR . '/includes/Extension/manifest.json';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Compat::check() must agree with what the free plugin's manifest promises, for
	 * the working tree and for the released copy alike.
	 */
	public function test_check_agrees_with_the_free_manifest(): void {
		$manifest = self::free_manifest();
		$expected = null !== $manifest
			&& PLUME_PRO_REQUIRED_API_MAJOR === $manifest['api_major']
			&& [] === array_diff( Compat::REQUIRED_CAPABILITIES, $manifest['capabilities'] );

		$this->assertSame( $expected, Compat::check() );
	}

	public function test_loaded_hook_matches_the_free_hook_name(): void {
		$manifest = self::free_manifest();
		if ( null === $manifest ) {
			$this->markTestSkipped( 'This copy of Plume AI has no Extension API manifest.' );
		}
		$this->assertSame( $manifest['php']['hooks']['LOADED']['name'], Compat::LOADED_HOOK );
	}

	public function test_missing_notice_is_hooked_only_when_plume_did_not_load(): void {
		Functions\when( 'did_action' )->justReturn( 0 );
		Compat::maybe_notice();
		$this->assertNotFalse( has_action( 'admin_notices', [ Compat::class, 'render_missing_notice' ] ) );
	}

	public function test_no_notice_when_plume_loaded(): void {
		Functions\when( 'did_action' )->justReturn( 1 );
		Compat::maybe_notice();
		$this->assertFalse( has_action( 'admin_notices', [ Compat::class, 'render_missing_notice' ] ) );
	}

	/**
	 * In its own process, because it defines the constant Plume AI sets.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_old_wordpress_is_named_as_the_reason_with_a_link_to_the_licence(): void {
		define( 'PLUME_MIN_WP_VERSION', '7.0' );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'is_wp_version_compatible' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		\Patchwork\redefine( Freemius::class . '::licence_page_url', static fn(): string => 'https://example.test/licence' );
		Functions\expect( 'wp_admin_notice' )
			->once()
			->with(
				'Plume Pro needs WordPress 7.0. Update WordPress to go on. <a href="https://example.test/licence">Open your licence page</a>',
				[ 'type' => 'error' ]
			);

		Compat::maybe_notice();
		$this->assertNotFalse( has_action( 'admin_notices', [ Compat::class, 'render_wordpress_notice' ] ) );
		$this->assertFalse( has_action( 'admin_notices', [ Compat::class, 'render_missing_notice' ] ) );

		Compat::render_wordpress_notice();
	}

	/**
	 * In its own process, because it defines the constant Plume AI sets.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_link_in_wordpress_notice_when_licence_url_is_empty(): void {
		define( 'PLUME_MIN_WP_VERSION', '7.0' );
		Functions\when( 'current_user_can' )->justReturn( true );
		\Patchwork\redefine( Freemius::class . '::licence_page_url', static fn(): string => '' );
		Functions\expect( 'wp_admin_notice' )
			->once()
			->with(
				'Plume Pro needs WordPress 7.0. Update WordPress to go on.',
				[ 'type' => 'error' ]
			);

		Compat::render_wordpress_notice();
	}

	public function test_notice_is_shown_to_administrators_only(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_admin_notice' )->never();
		Compat::render_missing_notice();

		$this->addToAssertionCount( 1 );
	}

	public function test_missing_notice_text(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'wp_admin_notice' )
			->once()
			->with( 'Plume Pro needs Plume AI. Install or update Plume AI.', [ 'type' => 'error' ] );

		Compat::render_missing_notice();
		$this->addToAssertionCount( 1 );
	}

	public function test_update_notice_text(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'wp_admin_notice' )
			->once()
			->with( 'Plume Pro needs a newer version of Plume AI. Update Plume AI.', [ 'type' => 'error' ] );

		Compat::render_update_notice();
		$this->addToAssertionCount( 1 );
	}
}
