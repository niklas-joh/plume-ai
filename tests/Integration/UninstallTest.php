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
		// Earlier versions of a page changed from chat, and a change still waiting.
		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		add_post_meta( $page, '_plume_page_before', 'stored' );
		set_transient( 'plume_page_edit_' . self::$editor_user_id . '_abc12345', 'waiting', HOUR_IN_SECONDS );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'plume/plume.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		// The script deletes with SQL, so what WordPress has cached is stale.
		wp_cache_flush();

		foreach ( $kept as $name ) {
			$this->assertSame( 'stored', get_option( $name ), "Option {$name} must stay." );
			$this->assertSame( 'stored', get_user_meta( self::$editor_user_id, $name, true ), "User meta {$name} must stay." );
		}
		$this->assertSame( '', get_post_meta( $page, '_plume_page_before', true ), 'Earlier page versions must go.' );
		$this->assertFalse( get_transient( 'plume_page_edit_' . self::$editor_user_id . '_abc12345' ), 'Waiting page changes must go.' );
		foreach ( $removed as $name ) {
			$this->assertFalse( get_option( $name ), "Option {$name} must go." );
			$this->assertSame( '', get_user_meta( self::$editor_user_id, $name, true ), "User meta {$name} must go." );
		}
	}
}
