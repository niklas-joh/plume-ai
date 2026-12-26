<?php
/**
 * Integration tests for the gate every AI tool call passes through.
 *
 * These run on a real WordPress, so core's own schema validator and capability
 * system decide the outcome. The unit tests stub those, which means they could
 * not tell a working gate from one that never validates anything.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolAbilities;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolGate;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

/**
 * Tests ToolGate on its own and through ToolExecutor::execute().
 *
 * @since NEXT_VERSION
 */
class ToolGateTest extends IntegrationTestCase {

	/**
	 * Registry under test.
	 *
	 * @since NEXT_VERSION
	 * @var ToolRegistry
	 */
	private ToolRegistry $registry;

	/**
	 * Gate under test.
	 *
	 * @since NEXT_VERSION
	 * @var ToolGate
	 */
	private ToolGate $gate;

	/**
	 * Build a fresh registry and gate for each test.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->registry = new ToolRegistry();
		$this->gate     = new ToolGate( $this->registry );
	}

	/**
	 * Restore the options these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		if ( wp_has_ability( 'other-plugin/lookup' ) ) {
			wp_unregister_ability( 'other-plugin/lookup' );
		}
		delete_option( 'plume_enable_write_tools' );
		delete_option( 'plume_modules' );
		parent::tear_down();
	}

	/**
	 * Switch the write setting off the way the settings screen leaves it.
	 *
	 * update_option() with false does nothing when the option does not exist yet
	 * (core compares the new value with the "not found" false), so the option is
	 * recreated instead and the test cannot pass for the wrong reason.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function switch_write_tools_off(): void {
		delete_option( 'plume_enable_write_tools' );
		add_option( 'plume_enable_write_tools', false );
		$this->assertFalse( ToolPermissions::writes_are_on() );
	}

	/**
	 * A tool nobody registered is refused with a stable code.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_unknown_tool_is_refused(): void {
		$result = $this->gate->check( 'delete_everything', [], self::$editor_user_id );

		$this->assertSame( ToolGate::CODE_UNKNOWN_TOOL, $result['code'] );
		$this->assertStringContainsString( 'delete_everything', $result['error'] );
	}

	/**
	 * The removed reply tool is just another unknown name, so a model that still calls it is refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_removed_reply_tool_is_unknown(): void {
		$result = $this->gate->check( 'chat_response', [ 'message' => 'Hello' ], self::$editor_user_id );

		$this->assertSame( ToolGate::CODE_UNKNOWN_TOOL, $result['code'] );
	}

	/**
	 * A user without the declared capability cannot run the tool.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_user_without_the_capability_is_refused(): void {
		$result = $this->gate->check( 'get_recent_posts', [], self::$subscriber_user_id );

		$this->assertSame( ToolGate::CODE_FORBIDDEN, $result['code'] );
	}

	/**
	 * Through the executor, a subscriber is refused by every tool that needs more than `read`.
	 *
	 * The tools no longer check their own entry capability, so this is the proof that the
	 * gate alone keeps a user without it out, with the same message the tools used to give.
	 * It walks the abilities, so a tool added later with a weaker capability than it needs
	 * is caught only if it declares more than `read`; a tool declaring `read` is open to
	 * every logged-in user by design.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_executor_refuses_a_subscriber_on_every_tool_that_needs_more_than_read(): void {
		$executor = new ToolExecutor( $this->registry );
		$refused  = 0;

		foreach ( ToolAbilities::registrations() as $args ) {
			$name       = $args['meta']['plume']['tool'];
			$capability = $args['meta']['plume']['capability'];
			$this->assertNotSame( '', $capability, $name . ' declares no capability.' );

			if ( 'read' === $capability ) {
				continue;
			}

			$result = $executor->execute( $name, [], self::$subscriber_user_id );

			$this->assertSame( [ 'error' ], array_keys( $result ), $name );
			$this->assertSame( 'Insufficient permissions.', $result['error'], $name );
			++$refused;
		}

		$this->assertGreaterThan( 0, $refused );
	}

	/**
	 * A tool that only needs `read` stays open to a subscriber.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_read_capability_tool_runs_for_a_subscriber(): void {
		$result = $this->gate->check( 'get_site_info', [], self::$subscriber_user_id );

		$this->assertArrayHasKey( 'args', $result );
	}

	/**
	 * A write tool the model names while writing is off is refused, even though it was never offered.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_write_tool_is_refused_while_write_tools_are_off(): void {
		$this->switch_write_tools_off();

		foreach ( [ 'plan_post', 'plan_update', 'submit_post_content', 'generate_seo_meta' ] as $tool ) {
			$result = $this->gate->check( $tool, [ 'post_id' => 1 ], self::$editor_user_id );
			$this->assertSame( ToolGate::CODE_TOOL_UNAVAILABLE, $result['code'], $tool );
		}
	}

	/**
	 * The gate and the offer list agree on which tools exist while writing is off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_offered_tools_are_exactly_the_tools_the_gate_lets_through(): void {
		$this->switch_write_tools_off();

		$offered = array_column( $this->registry->get_available(), 'name' );

		foreach ( ToolAbilities::registrations() as $registration ) {
			$name = $registration['meta']['plume']['tool'];
			$args    = [
				'post_id' => 1,
				'query'   => 'x',
				'title'   => 't',
				'content' => 'c',
				'changes' => 'c',
			];
			$result  = $this->gate->check( $name, $args, self::$editor_user_id );
			$allowed = ! isset( $result['error'] ) || ToolGate::CODE_TOOL_UNAVAILABLE !== $result['code'];
			$this->assertSame( in_array( $name, $offered, true ), $allowed, $name );
		}
	}

	/**
	 * A tool chat does not offer can still run, for a background run or another plugin.
	 *
	 * This is the one place the offer list and the gate differ on purpose (NOT_OFFERED_IN_CHAT).
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_tool_chat_does_not_offer_still_passes_the_gate_with_writing_on(): void {
		update_option( 'plume_enable_write_tools', true );

		$offered = array_column( $this->registry->get_available(), 'name' );
		$this->assertContains( 'plan_update', $offered );
		$this->assertNotContains( 'submit_post_content', $offered );
		$this->assertTrue( $this->registry->is_available( 'submit_post_content' ) );

		$result = $this->gate->check( 'submit_post_content', [ 'post_id' => 1, 'content' => 'C' ], self::$editor_user_id );
		$this->assertArrayHasKey( 'args', $result, $result['error'] ?? '' );
	}

	/**
	 * SEO written from chat is refused while writing is off, and the post is left alone.
	 *
	 * This is the gap in #1392: generate_seo_meta wrote with no write-setting check.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_generate_seo_meta_does_not_write_while_write_tools_are_off(): void {
		$this->switch_write_tools_off();
		$post_id = self::factory()->post->create( [ 'post_excerpt' => 'Original excerpt' ] );

		$result = ( new ToolExecutor( $this->registry ) )->execute( 'generate_seo_meta', [ 'post_id' => $post_id ], self::$editor_user_id );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'Original excerpt', get_post( $post_id )->post_excerpt );
	}

	/**
	 * A tool in a module that is switched off is refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_module_tool_is_refused_while_its_module_is_off(): void {
		( new \Plume\Core\ModuleRegistry() )->set( 'seo', false );

		$result = $this->gate->check( 'generate_seo_meta', [ 'post_id' => 1 ], self::$editor_user_id );

		$this->assertSame( ToolGate::CODE_TOOL_UNAVAILABLE, $result['code'] );
	}

	/**
	 * A missing required argument is refused with a message naming it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_missing_required_argument_is_refused(): void {
		$result = $this->gate->check( 'get_post_content', [], self::$editor_user_id );

		$this->assertSame( ToolGate::CODE_INVALID_ARGUMENTS, $result['code'] );
		$this->assertStringContainsString( 'post_id', $result['error'] );
	}

	/**
	 * A value of the wrong type is refused.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_wrong_type_is_refused(): void {
		$result = $this->gate->check( 'get_post_content', [ 'post_id' => 'the first one' ], self::$editor_user_id );

		$this->assertSame( ToolGate::CODE_INVALID_ARGUMENTS, $result['code'] );
	}

	/**
	 * A value outside an enum is refused instead of being quietly turned into a draft.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_value_outside_an_enum_is_refused(): void {
		$result = $this->gate->check(
			'plan_post',
			[
				'title'   => 'T',
				'content' => 'C',
				'status'  => 'scheduled',
			],
			self::$editor_user_id
		);

		$this->assertSame( ToolGate::CODE_INVALID_ARGUMENTS, $result['code'] );
		$this->assertStringContainsString( 'status', $result['error'] );
	}

	/**
	 * Numbers arrive as strings from some providers and are accepted and typed.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_numeric_string_is_accepted_and_typed(): void {
		$result = $this->gate->check( 'get_post_content', [ 'post_id' => '224' ], self::$editor_user_id );

		$this->assertSame( 224, $result['args']['post_id'] );
	}

	/**
	 * A count above the declared maximum is brought back into range, as the tool always did.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_count_above_the_maximum_is_clamped_not_refused(): void {
		$result = $this->gate->check( 'get_recent_posts', [ 'count' => 50 ], self::$editor_user_id );

		$this->assertSame( 20, $result['args']['count'] );
	}

	/**
	 * Optional arguments sent as null or empty are treated as not sent.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_optional_arguments_sent_empty_are_dropped(): void {
		$result = $this->gate->check(
			'plan_update',
			[
				'post_id'      => 5,
				'changes'      => 'Tighten the intro',
				'base_version' => 'abcd1234',
				'content'      => 'The tightened post.',
				'new_title'   => null,
				'status'      => '',
				'meta_fields' => null,
			],
			self::$editor_user_id
		);

		$this->assertArrayHasKey( 'args', $result );
		$this->assertArrayNotHasKey( 'new_title', $result['args'] );
		$this->assertArrayNotHasKey( 'status', $result['args'] );
		$this->assertArrayNotHasKey( 'meta_fields', $result['args'] );
	}

	/**
	 * Post meta arrives as a list of key and value pairs and passes the gate.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_meta_fields_as_key_and_value_pairs_pass_the_gate(): void {
		$result = $this->gate->check(
			'plan_post',
			[
				'title'       => 'T',
				'content'     => 'C',
				'meta_fields' => [ [ 'key' => '_price', 'value' => '9.99' ] ],
			],
			self::$editor_user_id
		);

		$this->assertArrayHasKey( 'args', $result );
		$this->assertSame( [ [ 'key' => '_price', 'value' => '9.99' ] ], $result['args']['meta_fields'] );
	}

	/**
	 * A pair with no value is refused, so the model can correct it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_meta_pair_without_a_value_is_refused(): void {
		$result = $this->gate->check(
			'plan_post',
			[
				'title'       => 'T',
				'content'     => 'C',
				'meta_fields' => [ [ 'key' => '_price' ] ],
			],
			self::$editor_user_id
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( ToolGate::CODE_INVALID_ARGUMENTS, $result['code'] );
	}

	/**
	 * A plan call without the chat-bubble sentence is still accepted.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_missing_analysis_is_not_a_reason_to_refuse(): void {
		$result = $this->gate->check( 'plan_post', [ 'title' => 'T', 'content' => 'C' ], self::$editor_user_id );

		$this->assertArrayHasKey( 'args', $result );
	}

	/**
	 * The tool with an empty stdClass `properties` still validates.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_tool_with_no_parameters_validates(): void {
		$result = $this->gate->check( 'get_site_info', [], self::$editor_user_id );

		$this->assertSame( [], $result['args'] );
	}

	/**
	 * Every registered tool accepts its own required arguments, so the gate never blocks a well formed call.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_every_registered_tool_accepts_a_well_formed_call(): void {
		$calls = [
			'get_recent_posts'    => [],
			'get_post_content'    => [ 'post_id' => 1 ],
			'search_posts'        => [ 'query' => 'seo' ],
			'get_pages'           => [],
			'get_site_info'       => [],
			'plan_post'           => [
				'analysis' => 'A',
				'title'    => 'T',
				'content'  => 'C',
			],
			'plan_update'         => [
				'analysis'     => 'A',
				'post_id'      => 1,
				'changes'      => 'C',
				'base_version' => 'abcd1234',
				'content'      => 'C',
			],
			'submit_post_content' => [
				'post_id' => 1,
				'content' => 'C',
			],
			'generate_seo_meta'   => [ 'post_id' => 1 ],
		];

		foreach ( $calls as $name => $args ) {
			$result = $this->gate->check( $name, $args, self::$editor_user_id );
			$this->assertArrayHasKey( 'args', $result, $name . ': ' . ( $result['error'] ?? '' ) );
		}
	}

	/**
	 * A refused call never reaches the tool: the executor returns only the error.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_executor_returns_the_gate_error_and_runs_nothing(): void {
		$result = ( new ToolExecutor( $this->registry ) )->execute( 'get_post_content', [ 'post_id' => 'x' ], self::$editor_user_id );

		$this->assertSame( [ 'error' ], array_keys( $result ) );
		$this->assertStringContainsString( 'post_id', $result['error'] );
	}

	/**
	 * A well formed read call still returns real content through the executor.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_executor_still_reads_a_post_when_the_call_is_valid(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Hello gate' ] );

		$result = ( new ToolExecutor( $this->registry ) )->execute( 'get_post_content', [ 'post_id' => (string) $post_id ], self::$editor_user_id );

		$this->assertSame( 'Hello gate', $result['title'] );
	}

	/**
	 * Another plugin's tool that declares nothing but its name is offered and runs with writing off.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_outside_tool_without_flags_runs_while_writing_is_off(): void {
		$this->switch_write_tools_off();
		$this->register_outside_tool( [] );
		$registry = new ToolRegistry();

		$this->assertContains( 'lookup', array_column( $registry->get_available(), 'name' ) );
		$this->assertSame( [ 'ran' => true ], ( new ToolExecutor( $registry ) )->execute( 'lookup', [], self::$editor_user_id ) );
	}

	/**
	 * Another plugin's tool that names a module which is off is neither offered nor run.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_an_outside_tool_of_a_switched_off_module_is_not_offered_or_run(): void {
		update_option( 'plume_modules', [ 'seo' => false ] );
		$this->register_outside_tool( [ 'module' => 'seo' ] );
		$registry = new ToolRegistry();

		$this->assertNotContains( 'lookup', array_column( $registry->get_available(), 'name' ) );
		$this->assertSame( ToolGate::CODE_TOOL_UNAVAILABLE, ( new ToolGate( $registry ) )->check( 'lookup', [], self::$editor_user_id )['code'] );
	}

	/**
	 * Register a `lookup` tool the way another plugin would.
	 *
	 * @param array<string,mixed> $flags `meta.plume` keys beside the tool name.
	 * @return void
	 */
	private function register_outside_tool( array $flags ): void {
		$this->during_abilities_init(
			function () use ( $flags ) {
				wp_register_ability(
					'other-plugin/lookup',
					[
						'label'               => 'Lookup',
						'description'         => 'Looks something up.',
						'category'            => 'plume-content',
						'input_schema'        => [ 'type' => 'object' ],
						'execute_callback'    => static fn() => [ 'ran' => true ],
						'permission_callback' => '__return_true',
						'meta'                => [ 'plume' => [ 'tool' => 'lookup' ] + $flags ],
					]
				);
			}
		);
	}
}
