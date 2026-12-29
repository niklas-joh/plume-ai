<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\StrictSchema;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

class ToolRegistryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The page tools are offered only with the block editor, which tests/Integration covers.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'use_block_editor_for_post_type' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Stub both get_option calls that ToolRegistry uses on construction-time and
	 * get_available-time so tests stay isolated.
	 */
	private function stub_write_tools( bool $enabled ): void {
		Functions\when( 'get_option' )
			->alias( static function ( string $key, $default = false ) use ( $enabled ) {
				if ( 'plume_enable_write_tools' === $key ) {
					return $enabled;
				}
				if ( 'plume_allowed_post_types' === $key ) {
					return $default; // Return default passthrough.
				}
				return $default;
			} );
	}

	private function stub_apply_filters_passthrough(): void {
		Functions\when( 'apply_filters' )
			->alias( static function ( string $tag, $value ) {
				return $value; // Just return the second argument unchanged.
			} );
	}

	// -------------------------------------------------------------------------
	// Canonical shape
	// -------------------------------------------------------------------------

	public function test_get_available_returns_the_canonical_shape(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$tools = ( new ToolRegistry() )->get_available();

		$this->assertNotEmpty( $tools );
		foreach ( $tools as $tool ) {
			$this->assertSame( [ 'name', 'description', 'parameters' ], array_keys( $tool ) );
			$this->assertSame( 'object', $tool['parameters']['type'] );
			$this->assertArrayHasKey( 'properties', $tool['parameters'] );
			$this->assertArrayHasKey( 'required', $tool['parameters'] );
		}
	}

	// -------------------------------------------------------------------------
	// Read from abilities
	// -------------------------------------------------------------------------

	public function test_every_tool_is_found_with_its_ability(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();

		$registrations = ToolAbilities::registrations();
		$this->assertCount( 11, $registrations );
		foreach ( $registrations as $name => $args ) {
			$this->assertSame( $name, $registry->ability( $args['meta']['plume']['tool'] )?->get_name() );
		}
		$this->assertNull( $registry->ability( 'delete_everything' ) );
	}

	public function test_capability_and_write_flag_come_from_the_ability(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();

		$site_info = $registry->ability( 'get_site_info' )->get_meta_item( 'plume' );
		$this->assertSame( 'read', $site_info['capability'] );
		$this->assertFalse( $site_info['writes'] );
		$this->assertTrue( $registry->ability( 'plan_post' )->get_meta_item( 'plume' )['writes'] );
	}

	public function test_is_available_follows_the_write_setting(): void {
		$this->stub_write_tools( false );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();

		$this->assertTrue( $registry->is_available( 'get_site_info' ) );
		$this->assertFalse( $registry->is_available( 'plan_post' ) );
		$this->assertFalse( $registry->is_available( 'delete_everything' ) );
	}

	public function test_the_model_still_sees_analysis_as_required_first(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$tools = array_column( ( new ToolRegistry() )->get_available(), null, 'name' );

		$this->assertSame( [ 'analysis', 'title', 'content' ], $tools['plan_post']['parameters']['required'] );
		$this->assertSame( [ 'analysis', 'base_version', 'new_title', 'post_id', 'changes', 'content' ], $tools['plan_update']['parameters']['required'] );
	}

	public function test_get_site_info_has_no_properties_and_encodes_as_an_object(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$tools = array_column( ( new ToolRegistry() )->get_available(), null, 'name' );

		$this->assertStringContainsString( '"properties":{}', (string) json_encode( $tools['get_site_info']['parameters'] ) );
	}

	// -------------------------------------------------------------------------
	// Write-tools filtering
	// -------------------------------------------------------------------------

	public function test_write_tools_omitted_when_disabled(): void {
		$this->stub_write_tools( false );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$tools    = $registry->get_available();

		$names = array_column( $tools, 'name' );
		$this->assertNotContains( 'create_post', $names );
		$this->assertNotContains( 'update_post', $names );
	}

	public function test_write_tools_present_when_enabled(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$tools    = $registry->get_available();

		$names = array_column( $tools, 'name' );
		// create_post and update_post are no longer registered at all — direct
		// writes live in PostWriter. plan_post and plan_update are the AI-facing tools.
		$this->assertNotContains( 'create_post', $names );
		$this->assertNotContains( 'update_post', $names );
		$this->assertContains( 'plan_post', $names );
		$this->assertContains( 'plan_update', $names );
		$this->assertNotContains( 'submit_post_content', $names, 'Chat edits carry the body in plan_update.' );
	}

	/**
	 * generate_seo_meta is offered while the SEO module is on (the default).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_seo_meta_offered_when_seo_module_enabled(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$names = array_column( ( new ToolRegistry() )->get_available(), 'name' );

		$this->assertContains( 'generate_seo_meta', $names );
	}

	/**
	 * The model may only send the featured image when the user asked for its alt text (#1155).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_seo_meta_has_an_optional_describe_image_flag(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$tools = array_column( ( new ToolRegistry() )->get_available(), null, 'name' );
		$props = $tools['generate_seo_meta']['parameters']['properties'];

		$this->assertSame( 'boolean', $props['describe_image']['type'] );
		$this->assertStringContainsString( 'Set to true only when the user asks', $props['describe_image']['description'] );
		$this->assertSame( [ 'post_id' ], $tools['generate_seo_meta']['parameters']['required'] );
	}

	/**
	 * With the SEO module off, the chat must not offer to write SEO metadata (#1106).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_seo_meta_omitted_when_seo_module_disabled(): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => match ( $key ) {
				'plume_enable_write_tools' => true,
				'plume_modules'            => [ 'seo' => false ],
				default                    => $default,
			}
		);
		$this->stub_apply_filters_passthrough();

		$names = array_column( ( new ToolRegistry() )->get_available(), 'name' );

		$this->assertNotContains( 'generate_seo_meta', $names );
		$this->assertContains( 'plan_post', $names );
	}

	public function test_plan_update_carries_the_post_body_as_its_last_argument(): void {
		// One call: the reply (analysis) streams first, the long body last. The spike on #1403
		// showed the split saved only about 150 words of output room, and the cap is the limit.
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$tools = array_column( ( new ToolRegistry() )->get_available(), null, 'name' );
		$props = array_keys( $tools['plan_update']['parameters']['properties'] );

		$this->assertContains( 'analysis', $props );
		$this->assertContains( 'content', $props );
		$this->assertSame( 'content', end( $props ) );
		$this->assertLessThan( array_search( 'content', $props, true ), array_search( 'analysis', $props, true ) );
		$this->assertStringContainsString( 'hyperlinks', $tools['plan_update']['parameters']['properties']['content']['description'] );
		$this->assertStringNotContainsString( 'submit_post_content', $tools['plan_update']['description'] );
	}

	public function test_the_model_must_state_the_read_arguments_and_the_ability_need_not(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$tools    = array_column( $registry->get_available(), null, 'name' );

		$this->assertContains( 'for_edit', $tools['get_post_content']['parameters']['required'] );
		$this->assertNotContains( 'for_edit', $registry->ability( 'get_post_content' )->get_input_schema()['required'] );
		// The tool refuses a missing version itself, after it has refused a designed page.
		$this->assertContains( 'base_version', $tools['plan_update']['parameters']['required'] );
		$this->assertNotContains( 'base_version', $registry->ability( 'plan_update' )->get_input_schema()['required'] );
		// Left optional, the model renames nothing while saying it has.
		$this->assertContains( 'new_title', $tools['plan_update']['parameters']['required'] );
		$this->assertNotContains( 'new_title', $registry->ability( 'plan_update' )->get_input_schema()['required'] );
	}

	public function test_the_offered_tools_stay_within_the_strict_limit_on_optional_parameters(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$optional = 0;
		foreach ( ( new ToolRegistry() )->get_available() as $tool ) {
			$strict = StrictSchema::derive( $tool['parameters'] );
			$this->assertNotNull( $strict, $tool['name'] . ' stays strict.' );
			$optional += $strict['optional'];
		}

		$this->assertLessThanOrEqual( StrictSchema::MAX_OPTIONAL, $optional );
	}

	public function test_plan_update_no_longer_accepts_new_content_directly(): void {
		// The body is `content`, as on plan_post. `new_content` is the stored plan's own field.
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$tools    = $registry->get_available();

		$by_name = [];
		foreach ( $tools as $tool ) {
			$by_name[ $tool['name'] ] = $tool;
		}

		$this->assertArrayNotHasKey( 'new_content', $by_name['plan_update']['parameters']['properties'] );
		$this->assertNotContains( 'new_content', $by_name['plan_update']['parameters']['required'] );
	}

	public function test_submit_post_content_stays_registered_but_chat_does_not_offer_it(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();

		$this->assertSame( [ 'submit_post_content' ], ToolRegistry::NOT_OFFERED_IN_CHAT );
		$this->assertNotContains( 'submit_post_content', array_column( $registry->get_available(), 'name' ) );
		$this->assertNotNull( $registry->ability( 'submit_post_content' ) );
		$this->assertTrue( $registry->is_available( 'submit_post_content' ), 'A run or another plugin can still use it.' );

		$schema = $registry->ability( 'submit_post_content' )->get_input_schema();
		$this->assertArrayHasKey( 'post_id', $schema['properties'] );
		$this->assertArrayHasKey( 'content', $schema['properties'] );
		$this->assertSame( [ 'post_id', 'content' ], $schema['required'] );
	}

	public function test_single_use_tools_includes_submit_post_content(): void {
		$this->assertContains( 'submit_post_content', ToolRegistry::SINGLE_USE_TOOLS );
	}

	// -------------------------------------------------------------------------
	// analysis parameter on plan tools
	// -------------------------------------------------------------------------

	public function test_plan_tools_require_analysis_parameter(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$tools    = $registry->get_available();

		$by_name = [];
		foreach ( $tools as $tool ) {
			$by_name[ $tool['name'] ] = $tool;
		}

		foreach ( [ 'plan_post', 'plan_update' ] as $name ) {
			$this->assertArrayHasKey( $name, $by_name );
			$schema = $by_name[ $name ]['parameters'];
			$this->assertArrayHasKey( 'analysis', $schema['properties'] );
			$this->assertContains( 'analysis', $schema['required'] );
		}
	}

	// -------------------------------------------------------------------------
	// No-default-links guidance on content-producing tool descriptions (#919)
	// -------------------------------------------------------------------------

	public function test_plan_post_content_description_warns_against_default_links(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$tools    = $registry->get_available();

		$by_name = [];
		foreach ( $tools as $tool ) {
			$by_name[ $tool['name'] ] = $tool;
		}

		$description = $by_name['plan_post']['parameters']['properties']['content']['description'];
		$this->assertStringContainsString( 'hyperlinks', $description );
		$this->assertStringContainsString( 'explicitly', $description );
	}

	public function test_submit_post_content_description_warns_against_default_links(): void {
		$this->stub_write_tools( true );
		$this->stub_apply_filters_passthrough();

		$description = ( new ToolRegistry() )->ability( 'submit_post_content' )->get_input_schema()['properties']['content']['description'];
		$this->assertStringContainsString( 'hyperlinks', $description );
		$this->assertStringContainsString( 'explicitly', $description );
	}

	// -------------------------------------------------------------------------
	// allowed_post_types()
	// -------------------------------------------------------------------------

	public function test_allowed_post_types_returns_default(): void {
		Functions\when( 'get_option' )
			->alias( static function ( string $key, $default = false ) {
				if ( 'plume_allowed_post_types' === $key ) {
					return $default; // Returns ['post', 'page'].
				}
				return false;
			} );

		$this->stub_apply_filters_passthrough();

		$registry = new ToolRegistry();
		$types    = $registry->allowed_post_types();

		$this->assertSame( [ 'post', 'page' ], $types );
	}

	public function test_allowed_post_types_honours_filter(): void {
		Functions\when( 'get_option' )
			->alias( static function ( string $key, $default = false ) {
				if ( 'plume_allowed_post_types' === $key ) {
					return $default;
				}
				return false;
			} );

		// Override the filter to append 'product'.
		Functions\when( 'apply_filters' )
			->alias( static function ( string $tag, $value ) {
				if ( 'plume_allowed_post_types' === $tag ) {
					return [ 'post', 'page', 'product' ];
				}
				return $value;
			} );

		$registry = new ToolRegistry();
		$types    = $registry->allowed_post_types();

		$this->assertContains( 'product', $types );
		$this->assertCount( 3, $types );
	}
}
