<?php
/**
 * Integration tests for which bundle each Plume screen loads.
 *
 * @package Plume\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Admin;

use Plume\Admin\ChatPage;
use Plume\Admin\SettingsPage;
use Plume\Core\Connection;
use Plume\Extension\Hooks;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A screen queues its own script and stylesheet, and no other screen's.
 *
 * @since NEXT_VERSION
 */
class ScreenAssetsTest extends IntegrationTestCase {

	/**
	 * Start each test with empty script and style queues.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->reset_queues();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Leave nothing queued for the next test class.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tearDown(): void {
		$this->reset_queues();
		parent::tearDown();
	}

	/**
	 * Settings loads its own bundle, not the chat one, with its translations.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_loads_only_its_own_bundle(): void {
		SettingsPage::enqueue_assets();

		$this->assertTrue( wp_script_is( 'plume-settings' ) );
		$this->assertTrue( wp_style_is( 'plume-settings' ) );
		$this->assertFalse( wp_script_is( 'plume-admin' ) );
		$this->assertFalse( wp_style_is( 'plume-admin' ) );
		$this->assertSame( 'plume', wp_scripts()->registered['plume-settings']->textdomain );
	}

	/**
	 * An add-on is asked to speak on Settings only where the connection can be changed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_announces_the_connection_choice_only_where_there_is_one(): void {
		$render = static function (): int {
			$before = did_action( Hooks::CONNECTION_CHOICE );
			ob_start();
			SettingsPage::render();
			ob_end_clean();
			return did_action( Hooks::CONNECTION_CHOICE ) - $before;
		};

		update_option( Connection::OPTION, Connection::MANAGED );
		$this->assertSame( 0, $render(), 'Nothing is connected in WordPress.' );

		update_option( Connection::OPTION, Connection::CONNECTED );
		$this->assertSame( 1, $render() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 0, $render(), 'Only an administrator can change it.' );
	}

	/**
	 * Chat loads the chat bundle and nothing of Settings.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_chat_does_not_load_the_settings_bundle(): void {
		ob_start();
		ChatPage::render();
		ob_end_clean();

		$this->assertTrue( wp_script_is( 'plume-admin' ) );
		$this->assertTrue( wp_style_is( 'plume-admin' ) );
		$this->assertFalse( wp_script_is( 'plume-settings' ) );
		$this->assertFalse( wp_style_is( 'plume-settings' ) );
	}

	/**
	 * Settings prints the plan sections for its Plan and usage tab: hidden, unless the
	 * address asks for that tab, and for administrators only.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_prints_the_plan_for_its_tab(): void {
		$render = static function (): string {
			ob_start();
			SettingsPage::render();
			return (string) ob_get_clean();
		};

		$html = $render();
		$this->assertStringContainsString( '<section id="plume-plan" tabindex="-1" hidden>', $html );
		$this->assertStringContainsString( 'Current plan', $html );

		$_GET['tab'] = 'usage';
		$open        = $render();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$editor = $render();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( '<section id="plume-plan" tabindex="-1">', $open );
		$this->assertStringNotContainsString( 'plume-plan', $editor );
	}

	/**
	 * The credit actions in Plan and usage get their addresses from the page data.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_settings_hands_the_script_what_plan_and_usage_needs(): void {
		SettingsPage::enqueue_assets();

		$data = (string) wp_scripts()->get_data( 'plume-settings', 'data' );
		foreach ( [ 'hasUsage', 'websiteUrl', 'settingsUrl', 'ownKeyEnding' ] as $key ) {
			$this->assertStringContainsString( '"' . $key . '":', $data );
		}
	}

	/**
	 * A screen's stylesheet is swapped for its mirrored copy in a right to left language.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_screen_stylesheet_has_a_right_to_left_copy(): void {
		SettingsPage::enqueue_assets();

		$this->assertSame( 'replace', wp_styles()->get_data( 'plume-settings', 'rtl' ) );
	}

	/**
	 * Empty the script and style queues.
	 *
	 * @return void
	 */
	private function reset_queues(): void {
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
	}
}
