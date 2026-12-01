<?php
/**
 * Integration tests: Plume Pro boots next to Plume AI.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration;

use Plume\Pro\Core\Compat;
use Plume\Pro\Core\Plugin;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Licensing\PrivacyPolicy;

/**
 * Covers the boot order from plan section 1.4 in a real WordPress.
 *
 * @since NEXT_VERSION
 */
class ActivationTest extends \WP_UnitTestCase {

	public function test_pro_loads_before_plume_and_starts_on_plume_loaded(): void {
		$this->assertSame( 1, did_action( 'plume_loaded' ) );
		$this->assertTrue( Compat::check() );
		$this->assertTrue( Plugin::is_loaded() );
	}

	public function test_no_missing_plume_notice_when_plume_is_active(): void {
		$this->assertFalse( has_action( 'admin_notices', [ Compat::class, 'render_missing_notice' ] ) );
		$this->assertFalse( has_action( 'admin_notices', [ Compat::class, 'render_update_notice' ] ) );
	}

	public function test_privacy_text_and_translations_are_hooked(): void {
		$this->assertNotFalse( has_action( 'admin_init', [ PrivacyPolicy::class, 'add_content' ] ) );
		$this->assertNotFalse( has_action( 'init', [ Plugin::class, 'load_textdomain' ] ) );
	}

	public function test_without_freemius_settings_the_sdk_stays_off(): void {
		if ( Freemius::is_configured() ) {
			$this->markTestSkipped( 'Freemius settings are defined on this site.' );
		}
		$this->assertNull( plume_pro_fs() );
	}

	public function test_plugin_headers(): void {
		$data = get_plugin_data( WP_PLUGIN_DIR . '/plume-pro/plume-pro.php', false, false );

		$this->assertSame( 'plume', $data['RequiresPlugins'] );
		$this->assertSame( 'https://api.freemius.com', $data['UpdateURI'] );
		$this->assertSame( 'plume-pro', $data['TextDomain'] );
		$this->assertSame( '8.1', $data['RequiresPHP'] );
	}
}
