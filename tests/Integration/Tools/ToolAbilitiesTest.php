<?php
/**
 * Integration tests for Plume's tools as WordPress abilities.
 *
 * These run on a real WordPress, so core's Abilities API decides what is registered,
 * what input is accepted, who may run an ability and whether the output fits.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Tests the registration and the permission, input and output handling around each ability.
 *
 * @since NEXT_VERSION
 */
class ToolAbilitiesTest extends IntegrationTestCase {

	/**
	 * Restore the options these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( 'plume_enable_write_tools' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Every Plume ability is registered with core, in a category core knows.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_every_ability_is_registered_with_core(): void {
		foreach ( array_keys( ToolAbilities::registrations() ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertTrue( wp_has_ability_category( $ability->get_category() ), $name );
			$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ), $name );
		}
	}

	/**
	 * The registry offers exactly the nine tools the abilities carry.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_registry_lists_the_nine_tools(): void {
		$names = array_map( static fn( $tool ) => $tool->name, ( new ToolRegistry() )->get_all() );

		$this->assertCount( 9, $names );
		$this->assertContains( 'get_recent_posts', $names );
		$this->assertContains( 'generate_seo_meta', $names );
	}

	/**
	 * An ability from another plugin, without Plume's metadata, is not offered to the model.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_other_abilities_are_not_tools(): void {
		$names = array_map( static fn( $tool ) => $tool->name, ( new ToolRegistry() )->get_all() );

		foreach ( wp_get_abilities() as $ability ) {
			if ( null === $ability->get_meta_item( 'plume' ) ) {
				$this->assertNotContains( $ability->get_name(), $names );
			}
		}
	}

	/**
	 * Running an ability directly, with no chat around it, still refuses a user without the capability.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_ability_run_on_its_own_refuses_a_subscriber(): void {
		wp_set_current_user( self::$subscriber_user_id );

		$result = wp_get_ability( 'plume/get-recent-posts' )->execute( [] );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * Running a write ability on its own is refused while writing is off, even for an editor.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_write_ability_run_on_its_own_is_refused_while_writing_is_off(): void {
		delete_option( 'plume_enable_write_tools' );
		add_option( 'plume_enable_write_tools', false );
		wp_set_current_user( self::$editor_user_id );

		$result = wp_get_ability( 'plume/plan-post' )->execute(
			[
				'title'   => 'T',
				'content' => 'C',
			]
		);

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * Core checks the input of an ability run on its own.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_core_rejects_input_that_does_not_fit_the_schema(): void {
		wp_set_current_user( self::$editor_user_id );

		$result = wp_get_ability( 'plume/get-post-content' )->execute( [ 'post_id' => 'x' ] );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
	}

	/**
	 * The tool with no arguments runs through its ability and its output passes core's check.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_get_site_info_runs_through_its_ability(): void {
		$result = ( new ToolExecutor( new ToolRegistry() ) )->execute( 'get_site_info', [], self::$subscriber_user_id );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( get_bloginfo( 'name' ), $result['name'] );
	}

	/**
	 * A post tool run through the executor returns real data and passes the output schema.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_post_tools_run_through_their_abilities(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Ability post' ] );
		$tools   = new ToolExecutor( new ToolRegistry() );

		$recent = $tools->execute( 'get_recent_posts', [ 'count' => 50 ], self::$editor_user_id );
		$read   = $tools->execute( 'get_post_content', [ 'post_id' => $post_id ], self::$editor_user_id );
		$found  = $tools->execute( 'search_posts', [ 'query' => 'Ability' ], self::$editor_user_id );
		$pages  = $tools->execute( 'get_pages', [], self::$editor_user_id );

		$this->assertArrayNotHasKey( 'error', $recent );
		$this->assertSame( 'Ability post', $read['title'] );
		$this->assertArrayNotHasKey( 'error', $found );
		$this->assertArrayHasKey( 'pages', $pages );
	}

	/**
	 * A plan staged through the executor passes the output schema, and a call without `analysis` still runs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_plan_post_runs_without_analysis(): void {
		$result = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			[
				'title'   => 'No analysis',
				'content' => 'Body',
			],
			self::$editor_user_id
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( 'pending_approval', $result['status'] );
	}
}
