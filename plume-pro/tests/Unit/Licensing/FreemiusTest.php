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

	/**
	 * Freemius rejects a zip whose init call is not given its settings array in place
	 * ("fs_dynamic_init must be used with associative array with SDK params").
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_init_call_gets_its_settings_array_written_in_place(): void {
		$source = (string) file_get_contents( PLUME_PRO_DIR . 'includes/Licensing/Freemius.php' );

		$this->assertSame( 1, preg_match_all( '/fs_dynamic_init\(\s*(\[|array\()/', $source ) );
		$this->assertDoesNotMatchRegularExpression( '/fs_dynamic_init\(\s*\$/', $source, 'The settings must not be passed as a variable.' );
		$this->assertDoesNotMatchRegularExpression( '/fs_dynamic_init\(\s*self::/', $source, 'The settings must not come from a method.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_sdk_is_started_as_a_premium_only_product_that_is_not_org_compliant(): void {
		$params = $this->start_sdk();

		$this->assertSame( '98765', $params['id'] );
		$this->assertSame( 'pk_unit_test_value', $params['public_key'] );
		$this->assertSame( 'plume-pro', $params['slug'] );
		$this->assertSame( 'plume-pro', $params['premium_slug'] );
		$this->assertSame( 'plugin', $params['type'] );
		$this->assertTrue( $params['is_premium'] );
		$this->assertTrue( $params['is_premium_only'] );
		$this->assertTrue( $params['has_paid_plans'] );
		$this->assertFalse( $params['is_org_compliant'] );
		$this->assertFalse( $params['has_addons'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_menu_shows_only_the_account_page_under_plume(): void {
		$menu = $this->start_sdk()['menu'];

		$this->assertTrue( $menu['account'] );
		foreach ( [ 'contact', 'support', 'pricing', 'addons', 'affiliation' ] as $item ) {
			$this->assertFalse( $menu[ $item ], "Menu item {$item} must be hidden." );
		}
		$this->assertSame( 'plume', $menu['parent']['slug'] );
		// With a slug but no such admin page, the SDK's licence pages return 403.
		$this->assertArrayNotHasKey( 'slug', $menu, 'Plume Pro has no page of its own, so the SDK must add the hidden activation page.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_no_secret_key_is_put_in_the_settings_without_the_constant(): void {
		$this->assertArrayNotHasKey( 'secret_key', $this->start_sdk() );
		$this->assertFalse( defined( 'WP_FS__plume-pro_SECRET_KEY' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_a_developers_secret_key_reaches_the_sdk_through_its_own_constant_not_the_settings(): void {
		define( 'PLUME_PRO_FS_SECRET_KEY', 'sk_unit_test_value' );

		$params = $this->start_sdk();

		$this->assertArrayNotHasKey( 'secret_key', $params );
		$this->assertSame( 'sk_unit_test_value', constant( 'WP_FS__plume-pro_SECRET_KEY' ) );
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

	public function test_the_licence_page_is_empty_while_the_sdk_is_not_started_and_keeps_an_earlier_answer(): void {
		$this->assertSame( '', Freemius::licence_page_url() );
		$this->assertSame( 'https://example.test/other', Freemius::licence_page_url( 'https://example.test/other' ) );
		$this->assertSame( '', Freemius::licence_page_url( null ) );
	}

	/**
	 * Before activation there is no Account page, so the address must lead to the screen where
	 * the key is entered; afterwards it is the Account page.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_the_licence_page_is_the_activation_screen_until_a_licence_is_active(): void {
		eval( 'class Freemius { public static $activation = true; public function add_filter( $tag, $callback ) {} public function add_action( $tag, $callback ) {} public function is_activation_mode() { return self::$activation; } public function get_activation_url() { return "https://example.test/wp-admin/admin.php?page=plume-pro"; } public function get_account_url() { return "https://example.test/wp-admin/admin.php?page=plume-pro-account"; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the SDK class.
		$this->start_sdk();

		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-pro', Freemius::licence_page_url() );

		\Freemius::$activation = false;
		$this->assertSame( 'https://example.test/wp-admin/admin.php?page=plume-pro-account', Freemius::licence_page_url() );
	}

	/**
	 * In its own process, because it declares stand-ins for WordPress functions.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @since NEXT_VERSION
	 */
	public function test_the_account_page_gets_a_parent_only_when_plume_has_no_menu(): void {
		$GLOBALS['plume_pro_pages'] = [];
		eval( 'function add_submenu_page( $parent ) { $GLOBALS["plume_pro_pages"][] = $parent; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the WordPress function.
		\Brain\Monkey\Functions\when( '__' )->returnArg();
		$GLOBALS['submenu'] = [];

		Freemius::keep_account_page_reachable();
		$this->assertSame( [ 'plume' ], $GLOBALS['plume_pro_pages'] );

		$GLOBALS['submenu'] = [ 'plume' => [ [ 'Dashboard', 'manage_options', 'plume' ] ] ];
		Freemius::keep_account_page_reachable();
		$this->assertSame( [ 'plume' ], $GLOBALS['plume_pro_pages'], 'With the Plume AI menu there, nothing is added.' );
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
		$this->assertSame( [ Freemius::class, 'account_page' ], $fs->filters['templates/account.php'] );
		$this->assertSame( [ \Plume\Pro\Core\Plugin::class, 'uninstall' ], $fs->actions['after_uninstall'] );
	}

	public function test_the_account_page_starts_with_a_way_back_to_the_plan(): void {
		\Brain\Monkey\setUp();
		\Brain\Monkey\Functions\stubTranslationFunctions();
		\Brain\Monkey\Functions\stubEscapeFunctions();
		\Brain\Monkey\Functions\when( 'admin_url' )->alias( static fn( string $path ) => 'https://example.test/wp-admin/' . $path );
		\Brain\Monkey\Functions\expect( 'menu_page_url' )->twice()->andReturn( 'https://example.test/wp-admin/admin.php?page=plume-usage', '' );

		$html    = Freemius::account_page( '<div>The SDK page</div>' );
		$without = Freemius::account_page( '<div>The SDK page</div>' );
		\Brain\Monkey\tearDown();

		$this->assertSame( '<div>The SDK page</div>', $without, 'Without Plume AI there is nowhere to go back to.' );

		$this->assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=plume-usage"', $html );
		$this->assertStringEndsWith( '<div>The SDK page</div>', $html );
	}

	/**
	 * Start the SDK against stand-ins and return the settings it was given.
	 *
	 * Call it in a separate process: it defines constants, a global function and a class.
	 *
	 * @return array<string, mixed>
	 */
	private function start_sdk(): array {
		if ( ! defined( 'PLUME_PRO_FS_ID' ) ) {
			define( 'PLUME_PRO_FS_ID', '98765' );
			define( 'PLUME_PRO_FS_PUBLIC_KEY', 'pk_unit_test_value' );
		}
		if ( ! class_exists( 'Freemius', false ) ) {
			eval( 'class Freemius { public function add_filter( $tag, $callback ) {} public function add_action( $tag, $callback ) {} }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the SDK class.
		}
		if ( ! function_exists( 'add_action' ) ) {
			eval( 'function add_action( $tag, $callback ) {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the WordPress function.
		}
		$GLOBALS['plume_pro_fs_params'] = null;
		eval( 'function fs_dynamic_init( $params ) { $GLOBALS["plume_pro_fs_params"] = $params; return new Freemius(); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in for the SDK function.

		$this->assertNotNull( Freemius::instance() );
		$this->assertIsArray( $GLOBALS['plume_pro_fs_params'] );

		return $GLOBALS['plume_pro_fs_params'];
	}
}
