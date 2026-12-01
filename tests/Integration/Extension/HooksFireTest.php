<?php
/**
 * Integration tests for the Extension API hooks.
 *
 * @package Plume\Tests\Integration\Extension
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Extension;

use Plume\Core\Plugin;
use Plume\Extension\Api;
use Plume\Extension\Hooks;

/**
 * Covers the hooks add-ons rely on, in a real WordPress.
 *
 * @since NEXT_VERSION
 */
class HooksFireTest extends \WP_UnitTestCase {

	public function test_plume_loaded_fired_once_with_the_version(): void {
		$this->assertSame( 1, did_action( Hooks::LOADED ) );

		$seen = [];
		add_action(
			Hooks::LOADED,
			static function ( string $version ) use ( &$seen ): void {
				$seen[] = $version;
			}
		);
		Plugin::instance();
		Plugin::instance();

		$this->assertSame( [], $seen, 'Calling instance() again must not fire plume_loaded again.' );
		$this->assertSame( 1, did_action( Hooks::LOADED ) );
	}

	public function test_api_is_available_once_plume_loaded(): void {
		$this->assertSame( 1, Api::VERSION_MAJOR );
		$this->assertTrue( Api::supports( 'tier.sync' ) );
	}

	public function test_tier_sync_is_hooked_to_screens_and_not_init(): void {
		$this->assertNotFalse( has_action( 'current_screen', [ \Plume\Tiers\TierSync::class, 'on_current_screen' ] ) );
		$this->assertFalse( has_action( 'init', [ \Plume\Tiers\TierSync::class, 'on_current_screen' ] ) );
	}
}
