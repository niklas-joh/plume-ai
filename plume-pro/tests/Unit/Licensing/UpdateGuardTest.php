<?php
/**
 * Unit tests for holding back a Plume Pro update that cannot be installed.
 *
 * @package Plume\Pro\Tests\Unit\Licensing
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Licensing;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Licensing\UpdateGuard;

/**
 * Covers UpdateGuard.
 *
 * @since NEXT_VERSION
 */
class UpdateGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		// This site runs WordPress 6.9.
		Functions\when( 'is_wp_version_compatible' )->alias(
			static fn( $required ): bool => '' === (string) $required || version_compare( '6.9', (string) $required, '>=' )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The update list as the Freemius SDK leaves it, with one other plugin in it.
	 *
	 * @param string $requires WordPress version the Plume Pro release needs.
	 * @return object
	 */
	private static function updates( string $requires ): object {
		return (object) [
			'response' => [
				'plume-pro/plume-pro.php' => (object) [ 'requires' => $requires ],
				'other/other.php'         => (object) [ 'requires' => '9.9' ],
			],
		];
	}

	/**
	 * Update list where the Plume Pro entry carries requires_platform_version instead of requires.
	 *
	 * @param string $requires WordPress version the Plume Pro release needs.
	 * @return object
	 */
	private static function updates_via_platform_version( string $requires ): object {
		return (object) [
			'response' => [
				'plume-pro/plume-pro.php' => (object) [ 'requires_platform_version' => $requires ],
				'other/other.php'         => (object) [ 'requires' => '9.9' ],
			],
		];
	}

	public function test_an_update_blocked_by_requires_platform_version_is_not_offered(): void {
		$updates = self::updates_via_platform_version( '7.0' );

		$filtered = UpdateGuard::remove_unusable_update( $updates );

		$this->assertSame( [ 'other/other.php' ], array_keys( $filtered->response ) );
	}

	public function test_an_update_this_wordpress_cannot_run_is_not_offered(): void {
		$updates = self::updates( '7.0' );

		$filtered = UpdateGuard::remove_unusable_update( $updates );

		$this->assertSame( [ 'other/other.php' ], array_keys( $filtered->response ) );
		$this->assertArrayHasKey( 'plume-pro/plume-pro.php', $updates->response, 'The stored list is left as it was.' );
	}

	public function test_an_update_this_wordpress_can_run_is_offered(): void {
		$updates = self::updates( '6.9' );

		$this->assertSame( $updates, UpdateGuard::remove_unusable_update( $updates ) );
	}

	public function test_an_empty_update_list_is_passed_through(): void {
		$this->assertFalse( UpdateGuard::remove_unusable_update( false ) );
	}

	public function test_the_licence_page_says_why_a_newer_release_is_not_offered(): void {
		$page = UpdateGuard::explain( '<div>page</div>', (object) [ 'requires_platform_version' => '7.0' ] );

		$this->assertStringContainsString( 'A newer Plume Pro needs WordPress 7.0. Update WordPress to get it.', $page );
		$this->assertStringEndsWith( '<div>page</div>', $page );
	}

	public function test_the_licence_page_is_unchanged_when_no_release_is_held_back(): void {
		$this->assertSame( 'page', UpdateGuard::explain( 'page', false ) );
		$this->assertSame( 'page', UpdateGuard::explain( 'page', (object) [ 'requires_platform_version' => '6.9' ] ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_without_an_active_licence_the_details_window_links_to_it_instead_of_updating(): void {
		$this->start_sdk( false );
		$details = self::details( [ 'changelog' => '<ul></ul>', 'description' => 'About' ] );

		$shown = UpdateGuard::explain_in_details( $details, 'plugin_information', (object) [ 'slug' => 'plume-pro' ] );

		$this->assertObjectNotHasProperty( 'download_link', $shown, 'WordPress draws the button only with a download.' );
		foreach ( $shown->sections as $section ) {
			$this->assertStringStartsWith( '<p><a href="https://example.test/licence">Activate or renew your Plume Pro licence', $section );
		}
		$this->assertStringEndsWith( '<ul></ul>', $shown->sections['changelog'] );
		$this->assertObjectHasProperty( 'download_link', $details, 'The answer passed in is left as it was.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_without_an_active_licence_a_release_with_no_readme_still_says_why(): void {
		$this->start_sdk( false );

		$shown = UpdateGuard::explain_in_details( self::details( [] ), 'plugin_information', (object) [ 'slug' => 'plume-pro' ] );

		$this->assertSame( [ 'description' ], array_keys( $shown->sections ) );
		$this->assertStringContainsString( 'Plume Pro licence', $shown->sections['description'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_with_an_active_licence_the_details_window_is_unchanged(): void {
		$this->start_sdk( true );
		$details = self::details( [ 'description' => 'About' ] );

		$this->assertSame( $details, UpdateGuard::explain_in_details( $details, 'plugin_information', (object) [ 'slug' => 'plume-pro' ] ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_other_answers_are_left_alone(): void {
		$this->start_sdk( false );
		$pro     = (object) [ 'slug' => 'plume-pro' ];
		$details = self::details( [ 'description' => 'About' ] );
		$current = self::details( [ 'description' => 'About' ], PLUME_PRO_VERSION );

		$this->assertSame( $details, UpdateGuard::explain_in_details( $details, 'plugin_information', (object) [ 'slug' => 'other' ] ) );
		$this->assertSame( $details, UpdateGuard::explain_in_details( $details, 'query_plugins', $pro ) );
		$this->assertSame( $current, UpdateGuard::explain_in_details( $current, 'plugin_information', $pro ), 'With nothing newer there is nothing to explain.' );
		$this->assertFalse( UpdateGuard::explain_in_details( false, 'plugin_information', $pro ) );
	}

	public function test_while_the_sdk_is_not_started_the_details_window_is_unchanged(): void {
		$details = self::details( [ 'description' => 'About' ] );

		$this->assertSame( $details, UpdateGuard::explain_in_details( $details, 'plugin_information', (object) [ 'slug' => 'plume-pro' ] ) );
	}

	/**
	 * The details window answer as the Freemius SDK leaves it.
	 *
	 * @param array<string, string> $sections Readme sections.
	 * @param string                $version  Offered version.
	 * @return object
	 */
	private static function details( array $sections, string $version = '99.0.0' ): object {
		return (object) [
			'version'       => $version,
			'download_link' => 'https://api.freemius.com/download.zip',
			'sections'      => $sections,
		];
	}

	/**
	 * Put a stand-in for the started SDK in place.
	 *
	 * Call it in a separate process: it declares the SDK's class.
	 *
	 * @param bool $licensed Whether the site has an active licence.
	 * @return void
	 */
	private function start_sdk( bool $licensed ): void {
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		eval( 'class Freemius { public static $licensed = false; public function has_any_active_valid_license() { return self::$licensed; } public function is_activation_mode() { return false; } public function get_account_url() { return "https://example.test/licence"; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the SDK class.
		\Freemius::$licensed = $licensed;
		( new \ReflectionProperty( Freemius::class, 'instance' ) )->setValue( null, new \Freemius() );
	}
}
