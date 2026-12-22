<?php
/**
 * Unit tests for the Plume Pro bootstrap.
 *
 * @package Plume\Pro\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Core\Compat;
use Plume\Pro\Core\Plugin;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Licensing\PrivacyPolicy;
use Plume\Pro\Skills\PlanMyWeekSchedule;

/**
 * Covers boot order and uninstall.
 *
 * @since NEXT_VERSION
 */
class PluginTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Plugin::reset();
	}

	protected function tearDown(): void {
		Plugin::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_boot_listens_for_plume_loaded_and_registers_the_fallback_notice(): void {
		Functions\when( 'did_action' )->justReturn( 0 );

		Plugin::boot();

		$this->assertNotFalse( has_action( 'plume_loaded', [ Plugin::class, 'on_plume_loaded' ] ) );
		$this->assertSame( 20, has_action( 'plugins_loaded', [ Compat::class, 'maybe_notice' ] ) );
		$this->assertNotFalse( has_action( 'init', [ Plugin::class, 'load_textdomain' ] ) );
		$this->assertFalse( has_action( 'admin_init', [ PrivacyPolicy::class, 'add_content' ] ) );
	}

	/**
	 * The licence page must stay reachable when Plume AI is old or missing, so the filter is
	 * registered by boot() itself, not when the compatibility check passes.
	 */
	public function test_boot_offers_the_licence_page_to_plume_ai_whatever_the_compatibility_check_says(): void {
		Functions\when( 'did_action' )->justReturn( 0 );

		Plugin::boot();

		$this->assertNotFalse( has_filter( Compat::LICENCE_ACCOUNT_URL_HOOK, [ Freemius::class, 'licence_page_url' ] ) );
	}

	/**
	 * Deactivating Plume Pro must remove the weekly event whatever Plume AI is doing, so the hook is added by boot().
	 */
	public function test_boot_removes_the_weekly_event_when_plume_pro_is_deactivated(): void {
		Functions\when( 'did_action' )->justReturn( 0 );

		Plugin::boot();

		$this->assertNotFalse( has_action( 'deactivate_' . PLUME_PRO_BASENAME, [ PlanMyWeekSchedule::class, 'disarm' ] ) );
	}

	public function test_plan_my_week_starts_with_the_other_features_once_plume_has_loaded(): void {
		if ( ! Compat::check() ) {
			$this->markTestSkipped( 'This copy of Plume AI is not compatible, so features never start.' );
		}
		if ( ! \Plume\Pro\Skills\Skills::plan_my_week_available() ) {
			$this->markTestSkipped( 'This copy of Plume AI predates the background capabilities.' );
		}

		Plugin::on_plume_loaded();

		$this->assertNotFalse( has_action( PlanMyWeekSchedule::HOOK, [ PlanMyWeekSchedule::class, 'fire' ] ) );
		$this->assertNotFalse( has_action( 'admin_menu', [ \Plume\Pro\Admin\PlanMyWeekPage::class, 'add_menu' ] ) );
	}

	public function test_boot_starts_at_once_when_plume_already_loaded(): void {
		if ( ! Compat::check() ) {
			$this->markTestSkipped( 'This copy of Plume AI is not compatible, so features never start.' );
		}
		Functions\when( 'did_action' )->justReturn( 1 );

		Plugin::boot();

		$this->assertTrue( Plugin::is_loaded() );
		$this->assertNotFalse( has_action( 'admin_init', [ PrivacyPolicy::class, 'add_content' ] ) );
	}

	public function test_incompatible_plume_shows_the_update_notice_and_starts_nothing(): void {
		if ( Compat::check() ) {
			$this->markTestSkipped( 'Needs a Plume AI copy without the Extension API.' );
		}

		Plugin::on_plume_loaded();

		$this->assertNotFalse( has_action( 'admin_notices', [ Compat::class, 'render_update_notice' ] ) );
		$this->assertFalse( has_action( 'admin_init', [ PrivacyPolicy::class, 'add_content' ] ) );
		$this->assertFalse( Plugin::is_loaded() );
	}

	public function test_on_plume_loaded_runs_once(): void {
		if ( ! Compat::check() ) {
			$this->markTestSkipped( 'This copy of Plume AI is not compatible, so features never start.' );
		}
		Monkey\Actions\expectAdded( 'admin_init' )->once();

		Plugin::on_plume_loaded();
		Plugin::on_plume_loaded();

		$this->addToAssertionCount( 1 );
	}

	public function test_load_textdomain_uses_the_pro_domain_and_languages_folder(): void {
		Functions\expect( 'load_plugin_textdomain' )->once()->with( 'plume-pro', false, 'plume-pro/languages' );

		Plugin::load_textdomain();
		$this->addToAssertionCount( 1 );
	}

	public function test_uninstall_removes_only_pro_data(): void {
		global $wpdb;
		$wpdb = new class() {
			public string $options = 'wp_options';
			/** @var string[] */
			public array $likes = [];
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, ...$args ): string {
				$this->likes = $args;
				return $query;
			}
			/** @return string[] */
			public function get_col( string $query ): array {
				return [ 'plume_pro_bulk_lock_7', '_transient_plume_pro_link_backoff' ];
			}
		};

		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\expect( 'switch_to_blog' )->never();
		Functions\expect( 'get_posts' )->once()->andReturn( [ 11, 12 ] );
		Functions\expect( 'wp_delete_post' )->twice();
		Functions\when( '_get_cron_array' )->justReturn(
			[
				1700000000 => [
					'plume_pro_bulk_seo_batch' => [],
					'plume_tier_sync'          => [],
				],
			]
		);
		Functions\expect( 'wp_unschedule_hook' )->once()->with( 'plume_pro_bulk_seo_batch' );
		Functions\expect( 'delete_option' )->twice();

		Plugin::uninstall();

		foreach ( $wpdb->likes as $like ) {
			$this->assertStringContainsString( 'plume\_pro\_', $like );
		}
	}

	public function test_uninstall_on_multisite_cleans_every_site(): void {
		global $wpdb;
		$wpdb = new class() {
			public string $options = 'wp_options';
			/** @var string[] */
			public array $cleaned = [];
			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( string $query, ...$args ): string {
				return $query;
			}
			/** @return string[] */
			public function get_col( string $query ): array {
				$this->cleaned[] = $this->options;
				return [];
			}
		};

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\expect( 'get_sites' )->once()->with(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		)->andReturn( [ 1, 4 ] );
		Functions\expect( 'switch_to_blog' )->twice()->andReturnUsing(
			static function ( int $id ) use ( $wpdb ): bool {
				$wpdb->options = 1 === $id ? 'wp_options' : "wp_{$id}_options";
				return true;
			}
		);
		Functions\expect( 'restore_current_blog' )->twice();
		Functions\when( 'get_posts' )->justReturn( [] );
		Functions\when( '_get_cron_array' )->justReturn( [] );

		Plugin::uninstall();

		$this->assertSame( [ 'wp_options', 'wp_4_options' ], $wpdb->cleaned );
	}
}
