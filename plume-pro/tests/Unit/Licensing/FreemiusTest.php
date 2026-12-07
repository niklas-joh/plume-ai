<?php
/**
 * Unit tests for the Freemius SDK settings.
 *
 * @package Plume\Pro\Tests\Unit\Licensing
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Licensing;

use PHPUnit\Framework\TestCase;
use Plume\Pro\Licensing\Freemius;

/**
 * Covers the SDK configuration from plan section 1.5.
 *
 * @since NEXT_VERSION
 */
class FreemiusTest extends TestCase {

	public function test_without_product_settings_the_sdk_does_not_start(): void {
		$this->assertFalse( defined( 'PLUME_PRO_FS_ID' ), 'Unit tests must not define Freemius settings.' );
		$this->assertFalse( Freemius::is_configured() );
		$this->assertNull( Freemius::instance() );
	}

	public function test_config_is_premium_only_and_not_org_compliant(): void {
		$config = Freemius::config();

		$this->assertSame( 'plume-pro', $config['slug'] );
		$this->assertSame( 'plume-pro', $config['premium_slug'] );
		$this->assertSame( 'plugin', $config['type'] );
		$this->assertTrue( $config['is_premium'] );
		$this->assertTrue( $config['is_premium_only'] );
		$this->assertTrue( $config['has_paid_plans'] );
		$this->assertFalse( $config['is_org_compliant'] );
		$this->assertFalse( $config['has_addons'] );
	}

	public function test_menu_shows_only_the_account_page_under_plume(): void {
		$menu = Freemius::config()['menu'];

		$this->assertTrue( $menu['account'] );
		foreach ( [ 'contact', 'support', 'pricing', 'addons', 'affiliation' ] as $item ) {
			$this->assertFalse( $menu[ $item ], "Menu item {$item} must be hidden." );
		}
		$this->assertSame( 'plume', $menu['parent']['slug'] );
		// With a slug but no such admin page, the SDK's licence pages return 403.
		$this->assertArrayNotHasKey( 'slug', $menu, 'Plume Pro has no page of its own, so the SDK must add the hidden activation page.' );
	}

	public function test_no_secret_key_without_the_constant(): void {
		$this->assertArrayNotHasKey( 'secret_key', Freemius::config() );
	}

	public function test_no_secret_is_committed_in_code(): void {
		$source = (string) file_get_contents( PLUME_PRO_DIR . 'includes/Licensing/Freemius.php' );

		$this->assertDoesNotMatchRegularExpression( "/'sk_[A-Za-z0-9]{8,}/", $source );
	}

	/**
	 * The release build stamps these two lines in the zip copy (bin/build-pro.sh).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_source_keeps_the_product_id_and_public_key_empty_for_the_build_to_stamp(): void {
		$source = (string) file_get_contents( PLUME_PRO_DIR . 'includes/Licensing/Freemius.php' );

		// Anchored to whole lines, so comments that mention the constants do not count.
		$this->assertSame( 1, preg_match_all( "/^[ \t]*public const PRODUCT_ID = '';[ \t]*$/m", $source ) );
		$this->assertSame( 1, preg_match_all( "/^[ \t]*public const PUBLIC_KEY = '';[ \t]*$/m", $source ) );
		// Stamped by bin/build-pro.sh, never committed.
		$this->assertDoesNotMatchRegularExpression( '/pk_[A-Za-z0-9]{10,}/', $source );
		$this->assertDoesNotMatchRegularExpression( '/sk_[A-Za-z0-9]{10,}/', $source );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_defined_constants_configure_the_sdk_without_a_secret_key(): void {
		define( 'PLUME_PRO_FS_ID', '98765' );
		define( 'PLUME_PRO_FS_PUBLIC_KEY', 'pk_unit_test_value' );

		$config = Freemius::config();

		$this->assertTrue( Freemius::is_configured() );
		$this->assertSame( '98765', $config['id'] );
		$this->assertSame( 'pk_unit_test_value', $config['public_key'] );
		$this->assertArrayNotHasKey( 'secret_key', $config );
	}

	public function test_privacy_defaults_and_uninstall_are_applied_to_the_sdk(): void {
		$fs = new class() {
			/** @var array<string, mixed> */
			public array $filters = [];
			/** @var array<string, mixed> */
			public array $actions = [];
			public function add_filter( string $tag, $callback ): void {
				$this->filters[ $tag ] = $callback;
			}
			public function add_action( string $tag, $callback ): void {
				$this->actions[ $tag ] = $callback;
			}
		};
		if ( ! class_exists( 'Freemius' ) ) {
			class_alias( get_class( $fs ), 'Freemius' );
		}
		if ( ! $fs instanceof \Freemius ) {
			$this->markTestSkipped( 'The real Freemius class is loaded.' );
		}

		Freemius::configure( $fs );

		foreach ( [ 'diagnostic', 'extensions', 'newsletter' ] as $permission ) {
			$this->assertSame( '__return_false', $fs->filters[ "permission_{$permission}_default" ] );
		}
		$this->assertSame( '__return_false', $fs->filters['show_deactivation_feedback_form'] );
		$this->assertSame( [ Freemius::class, 'icon_path' ], $fs->filters['plugin_icon'] );
		$this->assertFileExists( Freemius::icon_path() );
		$this->assertSame( [ \Plume\Pro\Core\Plugin::class, 'uninstall' ], $fs->actions['after_uninstall'] );
	}
}
