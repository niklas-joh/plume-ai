<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * The canonical tool list is the only shape the controller handles, and each
 * provider formats it at the moment it sends. These tests pin that every
 * provider still sends exactly what it sent before the list became canonical.
 */
class ToolWireFormatTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = false ) => 'plume_enable_write_tools' === $key ? true : $default );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, $value ) => $value );
		// The page tools are offered only with the block editor, which tests/Integration covers.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'use_block_editor_for_post_type' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Reference: the wire shapes ToolRegistry produced before the canonical list.
	// -------------------------------------------------------------------------

	/**
	 * @param array<int, array<string, mixed>> $canonical Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private function legacy_claude( array $canonical ): array {
		return array_map(
			static fn( array $t ): array => [
				'name'         => $t['name'],
				'description'  => $t['description'],
				'input_schema' => [
					'type'       => 'object',
					'properties' => ! empty( $t['parameters']['properties'] ) ? $t['parameters']['properties'] : new \stdClass(),
					'required'   => $t['parameters']['required'] ?? [],
				],
			],
			$canonical
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $canonical Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private function legacy_openai( array $canonical ): array {
		return array_map(
			static fn( array $t ): array => [
				'type'     => 'function',
				'function' => [
					'name'        => $t['name'],
					'description' => $t['description'],
					'parameters'  => [
						'type'       => 'object',
						'properties' => ! empty( $t['parameters']['properties'] ) ? $t['parameters']['properties'] : new \stdClass(),
						'required'   => $t['parameters']['required'] ?? [],
					],
				],
			],
			$canonical
		);
	}

	/**
	 * The previous shape minus `additionalProperties`, which Gemini rejects with a 400.
	 *
	 * @param array<int, array<string, mixed>> $canonical Canonical tools.
	 * @return array<int, array<string, mixed>>
	 */
	private function legacy_gemini( array $canonical ): array {
		return [
			[
				'functionDeclarations' => array_map(
					static function ( array $t ): array {
						$parameters = self::without_additional_properties( $t['parameters'] );
						$properties = $parameters['properties'] ?? [];
						return [
							'name'        => $t['name'],
							'description' => $t['description'],
							'parameters'  => [
								'type'       => 'OBJECT',
								'properties' => ! empty( $properties ) ? $properties : new \stdClass(),
								'required'   => $t['parameters']['required'] ?? [],
							],
						];
					},
					$canonical
				),
			],
		];
	}

	/**
	 * @param array<int|string, mixed> $schema
	 * @return array<int|string, mixed>
	 */
	private static function without_additional_properties( array $schema ): array {
		unset( $schema['additionalProperties'] );
		return array_map(
			static fn( $value ) => is_array( $value ) ? self::without_additional_properties( $value ) : $value,
			$schema
		);
	}

	/**
	 * The full set, one tool and none.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function tool_sets(): array {
		return [
			'full set' => [ 'full' ],
			'one tool' => [ 'one' ],
			'no tools' => [ 'none' ],
		];
	}

	/**
	 * @param string $which One of full, one, none.
	 * @return array<int, array<string, mixed>>
	 */
	private function canonical( string $which ): array {
		$all = ( new ToolRegistry() )->get_available();
		return match ( $which ) {
			'full'  => $all,
			'one'   => [ $all[0] ],
			default => [],
		};
	}

	private function same_json( $expected, $actual ): void {
		$this->assertSame( json_encode( $expected ), json_encode( $actual ) );
	}

	// -------------------------------------------------------------------------
	// Formatters
	// -------------------------------------------------------------------------

	/**
	 * Switch the strict tool definitions off, as a site owner can with the `plume_strict_tools` filter.
	 */
	private function strict_tools_off(): void {
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, $value ) => 'plume_strict_tools' === $tag ? false : $value );
	}

	/** @dataProvider tool_sets */
	public function test_claude_format_matches_the_previous_wire_shape_with_strict_off( string $which ): void {
		$this->strict_tools_off();
		$canonical = $this->canonical( $which );
		$this->same_json( $this->legacy_claude( $canonical ), ToolWireFormat::claude( $canonical ) );
	}

	/**
	 * Every key anywhere in a value.
	 *
	 * @param mixed $value Decoded JSON.
	 * @return string[]
	 */
	private function all_keys( $value ): array {
		$keys = [];
		foreach ( (array) $value as $key => $inner ) {
			$keys[] = (string) $key;
			if ( is_array( $inner ) || is_object( $inner ) ) {
				$keys = array_merge( $keys, $this->all_keys( $inner ) );
			}
		}
		return $keys;
	}

	public function test_every_tool_plume_offers_is_sent_to_claude_as_strict(): void {
		$canonical = $this->canonical( 'full' );
		$wire      = json_decode( json_encode( ToolWireFormat::claude( $canonical ) ), true );

		$this->assertCount( count( $canonical ), $wire );
		foreach ( $wire as $i => $tool ) {
			$this->assertTrue( $tool['strict'] ?? false, $tool['name'] . ' is strict' );
			$this->assertSame( $canonical[ $i ]['name'], $tool['name'] );
			$this->assertSame( $canonical[ $i ]['description'], $tool['description'] );
			$this->assertFalse( $tool['input_schema']['additionalProperties'], $tool['name'] . ' is closed' );

			$keys = $this->all_keys( $tool['input_schema'] );
			foreach ( [ 'minimum', 'maximum', 'default', 'minItems', 'maxItems', 'oneOf', 'anyOf' ] as $keyword ) {
				$this->assertNotContains( $keyword, $keys, $tool['name'] . ' carries no ' . $keyword );
			}
		}
	}

	public function test_a_strict_object_is_closed_at_every_depth(): void {
		$wire = json_decode( json_encode( ToolWireFormat::claude( $this->canonical( 'full' ) ) ), true );
		$plan = array_values( array_filter( $wire, static fn( array $t ): bool => 'plan_post' === $t['name'] ) )[0];

		$this->assertFalse( $plan['input_schema']['properties']['meta_fields']['items']['additionalProperties'] );
		$this->assertSame( [ 'key', 'value' ], $plan['input_schema']['properties']['meta_fields']['items']['required'] );
	}

	public function test_the_range_and_default_of_an_argument_move_into_its_description(): void {
		$wire  = json_decode( json_encode( ToolWireFormat::claude( $this->canonical( 'full' ) ) ), true );
		$posts = array_values( array_filter( $wire, static fn( array $t ): bool => 'get_recent_posts' === $t['name'] ) )[0];

		$this->assertStringContainsString( '(1–20)', $posts['input_schema']['properties']['count']['description'] );
		$this->assertStringContainsString( 'Defaults to 5.', $posts['input_schema']['properties']['count']['description'] );
	}

	public function test_the_canonical_schema_keeps_its_ranges_for_the_gate(): void {
		$canonical = $this->canonical( 'full' );
		ToolWireFormat::claude( $canonical );
		$posts = array_values( array_filter( $canonical, static fn( array $t ): bool => 'get_recent_posts' === $t['name'] ) )[0];

		$this->assertSame( 20, $posts['parameters']['properties']['count']['maximum'] );
	}

	public function test_the_filter_turns_strict_off_for_every_tool(): void {
		$this->strict_tools_off();
		$wire = json_decode( json_encode( ToolWireFormat::claude( $this->canonical( 'full' ) ) ), true );

		foreach ( $wire as $tool ) {
			$this->assertArrayNotHasKey( 'strict', $tool );
			$this->assertArrayNotHasKey( 'additionalProperties', $tool['input_schema'] );
		}
	}

	public function test_a_tool_outside_the_strict_subset_is_sent_plain_beside_strict_ones(): void {
		$open = [
			'name'        => 'open_map',
			'description' => 'Takes any keys.',
			'parameters'  => [ 'properties' => [ 'map' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ] ] ], 'required' => [] ],
		];
		$wire = ToolWireFormat::claude( array_merge( $this->canonical( 'one' ), [ $open ] ) );

		$this->assertTrue( $wire[0]['strict'] );
		$this->assertArrayNotHasKey( 'strict', $wire[1] );
		$this->assertSame( [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ] ], json_decode( json_encode( $wire[1]['input_schema']['properties']['map'] ), true ) );
	}

	public function test_strict_tool_definitions_keep_eager_input_streaming_on_the_offered_streaming_tools(): void {
		$provider = new ClaudeProvider( 'sk-ant-test' );
		$method   = new \ReflectionMethod( $provider, 'build_body' );
		$request  = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $this->canonical( 'full' ) );

		$body   = json_decode( json_encode( $method->invoke( $provider, $request, true ) ), true );
		$eager  = array_column( array_filter( $body['tools'], static fn( array $t ): bool => ! empty( $t['eager_input_streaming'] ) ), 'name' );
		$strict = array_column( array_filter( $body['tools'], static fn( array $t ): bool => ! empty( $t['strict'] ) ), 'name' );

		sort( $eager );
		// submit_post_content is on the provider's list but chat no longer offers it, so it is not in the body.
		$this->assertSame( [ 'plan_post', 'plan_update' ], $eager );
		$this->assertSame( array_column( $body['tools'], 'name' ), $strict, 'Every tool is strict as well.' );
	}

	/** @dataProvider tool_sets */
	public function test_openai_format_matches_the_previous_wire_shape( string $which ): void {
		$canonical = $this->canonical( $which );
		$this->same_json( $this->legacy_openai( $canonical ), ToolWireFormat::openai( $canonical ) );
	}

	/** @dataProvider tool_sets */
	public function test_gemini_format_matches_the_previous_wire_shape( string $which ): void {
		$canonical = $this->canonical( $which );
		$this->same_json( $this->legacy_gemini( $canonical ), ToolWireFormat::gemini( $canonical ) );
	}

	/**
	 * Gemini answers 400 to the whole request when a schema holds a keyword it does not know,
	 * which stopped every chat turn that offered plan_post or plan_update (issue #1507).
	 */
	public function test_gemini_format_sends_no_additional_properties_at_any_depth(): void {
		$nested = [
			'name'        => 'nested',
			'description' => 'Nested maps.',
			'parameters'  => ToolWireFormat::schema(
				[
					'properties' => [
						'rows' => [
							'type'  => 'array',
							'items' => [
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => [ 'map' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ] ] ],
							],
						],
					],
				]
			),
		];
		$canonical = array_merge( $this->canonical( 'full' ), [ $nested ] );

		$this->assertStringContainsString( '"additionalProperties"', json_encode( $canonical ), 'The fixture must exercise the keyword.' );

		$wire = json_encode( ToolWireFormat::gemini( $canonical ) );
		$this->assertStringNotContainsString( '"additionalProperties"', $wire );
		$this->assertStringContainsString( '"map":{"type":"object"}', $wire );
	}

	public function test_a_tool_without_properties_encodes_an_empty_object_not_a_list(): void {
		$no_args = [ 'name' => 'ping', 'description' => 'No arguments.', 'parameters' => ToolWireFormat::schema( [] ) ];

		$this->assertStringContainsString( '"properties":{}', json_encode( $no_args ) );
		$this->assertStringContainsString( '"properties":{}', json_encode( ToolWireFormat::claude( [ $no_args ] ) ) );
		$this->assertStringContainsString( '"properties":{}', json_encode( ToolWireFormat::openai( [ $no_args ] ) ) );
		$this->assertStringContainsString( '"properties":{}', json_encode( ToolWireFormat::gemini( [ $no_args ] ) ) );
	}

	// -------------------------------------------------------------------------
	// What each provider sends
	// -------------------------------------------------------------------------

	/** @dataProvider tool_sets */
	public function test_claude_own_key_body_matches_the_previous_body_with_strict_off( string $which ): void {
		$this->strict_tools_off();
		$canonical = $this->canonical( $which );
		$provider  = new ClaudeProvider( 'sk-ant-test' );
		$method    = new \ReflectionMethod( $provider, 'build_body' );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		foreach ( [ false, true ] as $streaming ) {
			$expected = $this->legacy_claude( $canonical );
			if ( $streaming ) {
				foreach ( $expected as $i => $tool ) {
					if ( in_array( $tool['name'], [ 'plan_post', 'plan_update', 'submit_post_content' ], true ) ) {
						$expected[ $i ]['eager_input_streaming'] = true;
					}
				}
			}
			if ( $expected ) {
				$expected[ array_key_last( $expected ) ]['cache_control'] = [ 'type' => 'ephemeral' ];
			}

			$body = $method->invoke( $provider, $request, $streaming );

			if ( $expected ) {
				$this->same_json( $expected, $body['tools'] );
			} else {
				$this->assertArrayNotHasKey( 'tools', $body );
			}
		}
	}

	/** @dataProvider tool_sets */
	public function test_openai_own_key_body_matches_the_previous_body( string $which ): void {
		$canonical = $this->canonical( $which );
		$provider  = new OpenAIProvider( 'sk-test' );
		$method    = new \ReflectionMethod( $provider, 'build_body' );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		$body = $method->invoke( $provider, $request, 'gpt-test' );

		if ( $canonical ) {
			$this->same_json( $this->legacy_openai( $canonical ), $body['tools'] );
		} else {
			$this->assertArrayNotHasKey( 'tools', $body );
		}
	}

	/** @dataProvider tool_sets */
	public function test_gemini_own_key_body_matches_the_previous_body( string $which ): void {
		$canonical = $this->canonical( $which );
		$provider  = new GeminiProvider( 'gm-test' );
		$method    = new \ReflectionMethod( $provider, 'build_body' );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		$body = $method->invoke( $provider, $request );

		if ( $canonical ) {
			$this->same_json( $this->legacy_gemini( $canonical ), $body['tools'] );
		} else {
			$this->assertArrayNotHasKey( 'tools', $body );
		}
	}

	/** @dataProvider tool_sets */
	public function test_every_managed_route_sends_the_controllers_list_unchanged( string $which ): void {
		$canonical = $this->canonical( $which );
		$request   = new CompletionRequest( [ [ 'role' => 'user', 'content' => 'hi' ] ], tools: $canonical );

		$claude = new ClaudeProvider( '' );
		$openai = new OpenAIProvider( '' );
		$gemini = new GeminiProvider( '' );

		$options = [
			( new \ReflectionMethod( $claude, 'proxy_options' ) )->invoke( $claude, $request ),
			( new \ReflectionMethod( $openai, 'proxy_options' ) )->invoke( $openai, $request, 'gpt-test' ),
			( new \ReflectionMethod( $gemini, 'proxy_options' ) )->invoke( $gemini, $request, 'gemini-test' ),
		];

		foreach ( $options as $sent ) {
			if ( $canonical ) {
				$this->same_json( $canonical, $sent['tools'] );
			} else {
				$this->assertArrayNotHasKey( 'tools', $sent );
			}
		}
	}
}
