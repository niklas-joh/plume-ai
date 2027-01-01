<?php
/**
 * Integration test for uninstall.php against a real database.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration;

/**
 * Deleting Plume AI removes its own stored data and leaves Plume Pro's.
 *
 * The test suite turns DROP TABLE into DROP TEMPORARY TABLE and rolls the deletes back,
 * so later tests still find the plugin's tables and data.
 *
 * @since NEXT_VERSION
 */
class UninstallTest extends IntegrationTestCase {

	/**
	 * Plume Pro's rows stay; everything else starting plume_ goes, including names that only
	 * look like Plume Pro's when the underscore in a LIKE pattern is left unescaped.
	 *
	 * @return void
	 */
	public function test_uninstall_removes_plume_data_and_keeps_plume_pro_data(): void {
		$kept    = [ 'plume_pro_plan_week_enabled', 'plume_pro_link_status' ];
		$removed = [ 'plume_provider_keys', 'plume_prompt_setting', 'plume_modules_test' ];
		foreach ( array_merge( $kept, $removed ) as $name ) {
			update_option( $name, 'stored' );
			update_user_meta( self::$editor_user_id, $name, 'stored' );
		}

		set_transient( 'plume_plan_1_abc', [ 'content' => 'A waiting draft.' ], WEEK_IN_SECONDS );
		set_transient( 'plume_oauth_code_abc', [ 'user' => self::$editor_user_id ], MINUTE_IN_SECONDS );
		\WP_Application_Passwords::create_new_application_password(
			self::$editor_user_id,
			[
				'name'   => 'Claude',
				'app_id' => \Plume\Tools\OutsideKeys::APP_ID,
			]
		);
		\WP_Application_Passwords::create_new_application_password( self::$editor_user_id, [ 'name' => 'Made by hand' ] );

		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_post_meta( $page_id, '_plume_page_sections', [ 'post_id' => $page_id ] );
		update_post_meta( $page_id, '_plume_page_replaced', [ 'post_id' => $page_id ] );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'plume/plume.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		// The script deletes with SQL, so what WordPress has cached is stale.
		wp_cache_flush();

		$this->assertSame( '', get_post_meta( $page_id, '_plume_page_sections', true ) );
		$this->assertSame( '', get_post_meta( $page_id, '_plume_page_replaced', true ) );
		$this->assertNotNull( get_post( $page_id ), 'The page itself must stay.' );
		$this->assertFalse( get_transient( 'plume_plan_1_abc' ), 'A waiting draft must go.' );
		$this->assertFalse( get_transient( 'plume_oauth_code_abc' ), 'A waiting sign-in must go.' );
		$this->assertSame( [ 'Made by hand' ], array_column( \WP_Application_Passwords::get_user_application_passwords( self::$editor_user_id ), 'name' ) );
		foreach ( $kept as $name ) {
			$this->assertSame( 'stored', get_option( $name ), "Option {$name} must stay." );
			$this->assertSame( 'stored', get_user_meta( self::$editor_user_id, $name, true ), "User meta {$name} must stay." );
		}
		foreach ( $removed as $name ) {
			$this->assertFalse( get_option( $name ), "Option {$name} must go." );
			$this->assertSame( '', get_user_meta( self::$editor_user_id, $name, true ), "User meta {$name} must go." );
		}
	}
}
