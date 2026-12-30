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
	 * Abilities a test registered as another plugin would.
	 *
	 * @var string[]
	 */
	private array $outside_abilities = [];

	/**
	 * Restore the options these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->outside_abilities as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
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
	 * The registry offers exactly the tools the abilities carry.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_registry_lists_every_tool(): void {
		$registry = new ToolRegistry();
		$names    = $this->tool_names();

		$this->assertCount( 11, $names );
		$this->assertContains( 'get_recent_posts', $names );
		$this->assertContains( 'generate_seo_meta', $names );
		foreach ( $names as $name ) {
			$this->assertSame( ToolAbilities::ability_name( $name ), $registry->ability( $name )?->get_name() );
		}
	}

	/**
	 * The Worker keeps the tool list warm only up to MAX_LIST_CHARS (plume-proxy/src/toolListKeeper.ts),
	 * so the full list an editor is offered has to stay under it. The bound here is lower, so that
	 * rules which belong in a tool's answer do not come back into the list sent with every message.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_tool_list_stays_short_enough_to_be_kept(): void {
		wp_set_current_user( self::$editor_user_id );

		$sent = \Plume\Tools\ToolWireFormat::claude( ( new ToolRegistry() )->get_available() );

		$this->assertLessThan( 14000, strlen( (string) wp_json_encode( $sent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
	}

	/**
	 * An ability from another plugin, without Plume's metadata, is not offered to the model.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_other_abilities_are_not_tools(): void {
		$this->register_outside_ability( 'other-plugin/not-a-tool', null );
		$registry = new ToolRegistry();

		$this->assertNull( $registry->ability( 'not_a_tool' ) );
		$this->assertNotContains( 'not_a_tool', array_column( $registry->get_available(), 'name' ) );
	}

	/**
	 * Another plugin that registers before Plume does not take over one of Plume's tool names.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_plumes_ability_keeps_its_tool_name_when_another_registers_first(): void {
		// Take Plume's abilities out, let the other plugin in first, then register Plume's again.
		foreach ( array_keys( ToolAbilities::registrations() + ToolAbilities::page_registrations() ) as $name ) {
			wp_unregister_ability( $name );
		}
		$this->register_outside_ability( 'other-plugin/plan-post', 'plan_post' );
		$this->during_abilities_init( [ ToolAbilities::class, 'register' ] );

		$registry = new ToolRegistry();

		$this->assertSame( 'plume/plan-post', $registry->ability( 'plan_post' )->get_name() );
		$this->assertCount( 1, array_keys( array_column( $registry->get_available(), 'name' ), 'plan_post', true ) );
	}

	/**
	 * Two other plugins with one tool name: it is offered once, and the first one runs.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_first_outside_ability_keeps_a_tool_name(): void {
		$this->register_outside_ability( 'first-plugin/lookup', 'lookup' );
		$this->register_outside_ability( 'second-plugin/lookup', 'lookup' );

		$registry = new ToolRegistry();
		$result   = ( new ToolExecutor( $registry ) )->execute( 'lookup', [], self::$editor_user_id );

		$this->assertCount( 1, array_keys( array_column( $registry->get_available(), 'name' ), 'lookup', true ) );
		$this->assertSame( 'first-plugin/lookup', $result['ran'] );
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
	 * A draft page can be found by name, and comes without a link.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_get_pages_lists_drafts_apart_from_published_pages(): void {
		$live  = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Live page',
			]
		);
		$draft = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'Draft page',
				'post_status' => 'draft',
				'post_author' => self::$editor_user_id,
			]
		);
		$tools = new ToolExecutor( new ToolRegistry() );

		\wp_set_current_user( self::$editor_user_id );
		$pages = $tools->execute( 'get_pages', [ 'count' => 20 ], self::$editor_user_id );

		$this->assertContains( $live, array_column( $pages['pages'], 'id' ) );
		$this->assertNotContains( $draft, array_column( $pages['pages'], 'id' ) );
		$unpublished = array_column( $pages['unpublished'], null, 'id' );
		$this->assertSame( 'Draft page', $unpublished[ $draft ]['title'] );
		$this->assertArrayNotHasKey( 'permalink', $unpublished[ $draft ] );

		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$own    = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_author' => $author,
			]
		);
		// Their own, but behind a password, which an author may not open on a page.
		$locked = self::factory()->post->create(
			[
				'post_type'     => 'page',
				'post_status'   => 'draft',
				'post_author'   => $author,
				'post_password' => 'door',
			]
		);
		$secret = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'private',
				'post_author' => self::$editor_user_id,
			]
		);
		\wp_set_current_user( $author );
		$theirs = array_column( $tools->execute( 'get_pages', [], $author )['unpublished'], 'id' );

		$this->assertContains( $own, $theirs );
		$this->assertNotContains( $draft, $theirs );
		$this->assertNotContains( $secret, $theirs );
		$this->assertNotContains( $locked, $theirs );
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

	/**
	 * The tool names Plume's abilities carry.
	 *
	 * @return string[]
	 */
	private function tool_names(): array {
		return array_values( array_map( static fn( array $args ): string => $args['meta']['plume']['tool'], ToolAbilities::registrations() ) );
	}

	/**
	 * Register an ability the way another plugin would.
	 *
	 * @param string      $name Ability name.
	 * @param string|null $tool Tool name it claims, or null for an ability that is not a tool.
	 * @return void
	 */
	private function register_outside_ability( string $name, ?string $tool ): void {
		$this->outside_abilities[] = $name;
		$this->during_abilities_init(
			static fn() => wp_register_ability(
				$name,
				[
					'label'               => $name,
					'description'         => $name,
					'category'            => 'plume-content',
					'input_schema'        => [ 'type' => 'object' ],
					'execute_callback'    => static fn() => [ 'ran' => $name ],
					'permission_callback' => '__return_true',
					'meta'                => null === $tool ? [] : [ 'plume' => [ 'tool' => $tool ] ],
				]
			)
		);
	}
}
